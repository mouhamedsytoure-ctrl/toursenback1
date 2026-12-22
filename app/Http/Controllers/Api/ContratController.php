<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Avenant;
use App\Models\CodeSuppression;
use App\Models\Contrat;
use App\Models\Document;
use App\Models\Logement;
use App\Models\Media;
use App\Models\Paiement;
use App\Models\Reclamation;
use App\Models\SignatureAgence;
use App\Models\User;
use App\Notifications\BienvenueLocataire;
use App\Notifications\ContratSigneCopieAgence;
use App\Notifications\DocumentASigner;
use App\Notifications\DocumentSigneLocataire;
use App\Notifications\InvitationSignatureLocataire;
use App\Services\BailPdf;
use App\Services\Signatures;
use App\Support\Identite;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Barryvdh\DomPDF\Facade\Pdf;

class ContratController extends Controller
{
    private function peutGerer(Request $request, string $action): bool
    {
        return $request->user()->hasPermission('contrats', $action)
            || $request->user()->hasPermission('locataires', $action);
    }

    // Regles communes aux deux formulaires (nouveau locataire / deja en place) : une
    // identite complete et verifiable, sinon pas de controle de doublon possible.
    private function reglesIdentite(): array
    {
        $dataUrl = 'regex:#^data:(image/(jpeg|png|webp)|application/pdf);base64,#';
        return [
            'preneur_nom'              => ['required', 'string', 'max:255'],
            'preneur_prenom'           => ['required', 'string', 'max:255'],
            'preneur_civilite'         => ['nullable', 'string', 'max:50'],
            'preneur_telephone'        => ['required', 'string', 'max:30', function ($attr, $valeur, $fail) {
                if (Identite::telephone($valeur) === null) {
                    $fail('Numéro de téléphone invalide (ex : 77 123 45 67 ou +221 77 123 45 67).');
                }
            }],
            'preneur_email'            => ['required', 'email', 'max:255'], // contact reel, pas l'identifiant de connexion
            'preneur_adresse'          => ['nullable', 'string', 'max:255'],
            'preneur_profession'       => ['nullable', 'string', 'max:255'],
            'preneur_nationalite'      => ['nullable', 'string', 'max:255'],
            'preneur_date_naissance'   => ['required', 'date', 'after:1900-01-01', 'before_or_equal:' . now()->subYears(18)->toDateString()],
            'preneur_lieu_naissance'   => ['nullable', 'string', 'max:255'],
            'preneur_piece_type'       => ['required', 'in:cni,passeport,permis,carte_sejour,autre'],
            'preneur_piece_numero'     => ['required', 'string', 'max:40', function ($attr, $valeur, $fail) {
                $n = Identite::piece($valeur);
                if ($n === null || strlen($n) < 5 || strlen($n) > 30) {
                    $fail("Numéro de pièce d'identité invalide (5 à 30 lettres ou chiffres).");
                }
            }],
            'preneur_piece_expiration' => ['required', 'date', 'after_or_equal:today'],
            // ~6 Mo une fois decode : largement assez pour une photo compressee ou un PDF
            'piece_recto'              => ['required', 'string', 'max:8000000', $dataUrl],
            'piece_verso'              => ['nullable', 'required_if:preneur_piece_type,cni', 'string', 'max:8000000', $dataUrl],
        ];
    }

    private function messagesIdentite(): array
    {
        return [
            'preneur_nom.required'                    => 'Le nom est obligatoire.',
            'preneur_prenom.required'                 => 'Le prénom est obligatoire.',
            'preneur_telephone.required'              => 'Le téléphone est obligatoire.',
            'preneur_email.required'                  => "L'email de contact est obligatoire.",
            'preneur_email.email'                     => "L'email de contact n'est pas valide.",
            'preneur_date_naissance.required'         => 'La date de naissance est obligatoire.',
            'preneur_date_naissance.before_or_equal'  => 'Le locataire doit être majeur (18 ans au moins).',
            'preneur_date_naissance.after'            => 'Date de naissance invalide.',
            'preneur_piece_type.required'             => "Le type de pièce d'identité est obligatoire.",
            'preneur_piece_numero.required'           => "Le numéro de pièce d'identité est obligatoire.",
            'preneur_piece_expiration.required'       => "La date d'expiration de la pièce est obligatoire.",
            'preneur_piece_expiration.after_or_equal' => "La pièce d'identité est expirée : demandez une pièce en cours de validité.",
            'piece_recto.required'                    => "Le scan (ou la photo) du recto de la pièce d'identité est obligatoire.",
            'piece_recto.regex'                       => 'Le recto doit être une image (JPG, PNG, WEBP) ou un PDF.',
            'piece_recto.max'                         => 'Le fichier du recto est trop lourd (6 Mo maximum).',
            'piece_verso.required_if'                 => "Le verso de la carte nationale d'identité est obligatoire.",
            'piece_verso.regex'                       => 'Le verso doit être une image (JPG, PNG, WEBP) ou un PDF.',
            'piece_verso.max'                         => 'Le fichier du verso est trop lourd (6 Mo maximum).',
            'date_fin.after'                          => 'La date de fin doit être après la date de début.',
        ];
    }

    // Recherche, parmi les contrats non archives, une personne deja enregistree avec la
    // meme piece, le meme email, le meme telephone, ou le meme nom + prenom + annee de
    // naissance. Comparaison sur les valeurs normalisees : "77 123 45 67" = "+221771234567".
    private function trouverDoublons(array $data, ?int $exclureContratId = null): array
    {
        $base = Contrat::whereNull('archived_at')
            ->when($exclureContratId, fn ($q) => $q->where('id', '!=', $exclureContratId));
        $qui = fn (Contrat $c) => "contrat n°{$c->id} — " . $c->nomComplet();
        $doublons = [];

        if ($piece = Identite::piece($data['preneur_piece_numero'] ?? null)) {
            if ($c = (clone $base)->where('preneur_piece_norm', $piece)->first()) {
                $doublons[] = ['champ' => 'preneur_piece_numero', 'message' => "Ce numéro de pièce d'identité est déjà utilisé ({$qui($c)})."];
            }
        }
        if ($email = Identite::email($data['preneur_email'] ?? null)) {
            if ($c = (clone $base)->whereRaw('LOWER(TRIM(preneur_email)) = ?', [$email])->first()) {
                $doublons[] = ['champ' => 'preneur_email', 'message' => "Cet email de contact est déjà utilisé ({$qui($c)})."];
            }
        }
        if ($tel = Identite::telephone($data['preneur_telephone'] ?? null)) {
            if ($c = (clone $base)->where('preneur_telephone_norm', $tel)->first()) {
                $doublons[] = ['champ' => 'preneur_telephone', 'message' => "Ce numéro de téléphone est déjà utilisé ({$qui($c)})."];
            }
        }

        // nom + prenom seuls ne suffisent pas (homonymes reels) : il faut aussi la meme
        // annee de naissance pour ne pas bloquer deux personnes differentes du meme nom
        $nom = mb_strtolower(trim($data['preneur_nom'] ?? ''));
        $prenom = mb_strtolower(trim($data['preneur_prenom'] ?? ''));
        $naissance = trim($data['preneur_date_naissance'] ?? '');
        if ($nom !== '' && $prenom !== '' && $naissance !== '') {
            $annee = substr($naissance, 0, 4);
            $c = (clone $base)
                ->whereRaw('LOWER(preneur_nom) = ?', [$nom])
                ->whereRaw('LOWER(preneur_prenom) = ?', [$prenom])
                ->whereBetween('preneur_date_naissance', ["{$annee}-01-01", "{$annee}-12-31 23:59:59"])
                ->first();
            if ($c) {
                $doublons[] = ['champ' => 'preneur_nom', 'message' => "Une personne avec le même nom, prénom et année de naissance a déjà un contrat ({$qui($c)})."];
            }
        }

        return $doublons;
    }

    private function verifierDoublon(array $data, ?int $exclureContratId = null): void
    {
        $doublons = $this->trouverDoublons($data, $exclureContratId);
        abort_if($doublons !== [], 422, implode(' ', array_column($doublons, 'message')));
    }

    // verification a la volee pendant la saisie, avant meme d'envoyer le formulaire
    public function verifierDoublonSaisie(Request $request)
    {
        abort_unless($this->peutGerer($request, 'create'), 403);
        $data = $request->only(['preneur_nom', 'preneur_prenom', 'preneur_email', 'preneur_telephone', 'preneur_piece_numero', 'preneur_date_naissance']);
        return response()->json(['doublons' => $this->trouverDoublons($data)]);
    }

    // verification + creation sous un verrou : deux agents qui enregistrent la meme
    // personne en meme temps ne peuvent pas passer tous les deux le controle
    private function sousVerrou(callable $fn)
    {
        try {
            return Cache::lock('creation-locataire', 20)->block(10, $fn);
        } catch (LockTimeoutException) {
            abort(503, 'Une autre création de locataire est en cours. Réessayez dans quelques secondes.');
        }
    }

    private function enregistrerPieces(Contrat $contrat, array $data, ?int $par): void
    {
        foreach (['piece_recto', 'piece_verso'] as $type) {
            if (empty($data[$type])) continue;
            $decode = Document::decoderDataUrl($data[$type]);
            abort_if($decode === null, 422, "Fichier de pièce d'identité illisible ({$type}).");
            Document::enregistrer($contrat, $type, $decode[0], $decode[1], $par);
        }
    }

    // signature d'agence enregistree : apposee tout de suite, avec sa trace
    private function appliquerSignatureParDefaut(Contrat $contrat, Request $request): void
    {
        if ($defaut = SignatureAgence::actuelle()) {
            $contrat->update([
                'signature_bailleur' => $defaut->signature,
                'signe_bailleur_le'  => now(),
                'preuve_bailleur'    => Signatures::preuve($request, 'signature_par_defaut'),
            ]);
        }
    }

    // un logement = un seul contrat actif ; sinon deux locataires "payent" la meme chambre,
    // le tableau de bord compte deux loyers attendus et la resiliation de l'un libere la
    // chambre de l'autre
    private function verifierLogementLibre(int $logementId): void
    {
        $actif = Contrat::where('logement_id', $logementId)
            ->where('statut', 'actif')->whereNull('archived_at')->first();
        abort_if(
            $actif !== null,
            422,
            "Ce logement a deja un locataire en place (contrat #{$actif?->id} — {$actif?->preneur_prenom} {$actif?->preneur_nom}). Resiliez d'abord son contrat."
        );
    }

    public function index(Request $request)
    {
        abort_unless($this->peutGerer($request, 'view') || $request->user()->isSuperAdmin(), 403);

        $query = Contrat::with('locataire', 'logement.immeuble');
        if ($request->boolean('archive')) {
            $query->whereNotNull('archived_at');
        } else {
            $query->whereNull('archived_at');
        }
        return response()->json($query->latest()->get());
    }

    // le personnel lit tout ; un locataire uniquement SON contrat (sinon n'importe quel
    // locataire pouvait lire piece d'identite, date de naissance, signatures des autres
    // en changeant l'id dans l'URL)
    private function autoriserLecture(Request $request, Contrat $contrat): void
    {
        $user = $request->user();
        abort_unless($user->isPersonnel() || $contrat->user_id === $user->id, 403);
    }

    public function show(Request $request, Contrat $contrat)
    {
        $this->autoriserLecture($request, $contrat);
        $contrat->load([
            'locataire', 'logement.immeuble', 'paiements', 'medias', 'avenants',
            // metadonnees seulement : le contenu (lourd) est servi par documentFichier()
            'documents' => fn ($q) => $q->select('id', 'documentable_type', 'documentable_id', 'type', 'mime', 'taille', 'sha256', 'created_at'),
        ]);
        // historique complet du dossier, y compris apres le depart (contrat archive)
        $contrat->setAttribute('reclamations', $contrat->user_id
            ? Reclamation::where('user_id', $contrat->user_id)->latest()->get(['id', 'objet', 'description', 'statut', 'priorite', 'created_at', 'updated_at'])
            : []);
        $contrat->setAttribute('depart_par', $contrat->depart_enregistre_par ? User::find($contrat->depart_enregistre_par)?->name : null);
        return response()->json($contrat);
    }

    // compte locataire + contrat, dans une transaction ; identite normalisee pour les doublons
    private function creerContrat(array $data, string $plain, array $extra, ?int $par): Contrat
    {
        $nomComplet = trim(($data['preneur_prenom'] ?? '') . ' ' . $data['preneur_nom']);

        return DB::transaction(function () use ($data, $plain, $nomComplet, $extra, $par) {
            $user = User::create([
                'name'      => $nomComplet,
                'email'     => User::genererEmailConnexion($nomComplet),
                'telephone' => $data['preneur_telephone'] ?? null,
                'password'  => Hash::make($plain),
                'role'      => 'locataire',
                'is_active' => true,
            ]);

            $contrat = Contrat::create([
                'logement_id'              => $data['logement_id'],
                'user_id'                  => $user->id,
                'preneur_nom'              => trim($data['preneur_nom']),
                'preneur_prenom'           => trim($data['preneur_prenom'] ?? '') ?: null,
                'preneur_civilite'         => $data['preneur_civilite'] ?? null,
                'preneur_telephone'        => $data['preneur_telephone'] ?? null,
                'preneur_telephone_norm'   => Identite::telephone($data['preneur_telephone'] ?? null),
                'preneur_email'            => Identite::email($data['preneur_email']),
                'preneur_adresse'          => $data['preneur_adresse'] ?? null,
                'preneur_profession'       => $data['preneur_profession'] ?? null,
                'preneur_nationalite'      => $data['preneur_nationalite'] ?? null,
                'preneur_date_naissance'   => $data['preneur_date_naissance'] ?? null,
                'preneur_lieu_naissance'   => $data['preneur_lieu_naissance'] ?? null,
                'preneur_piece_type'       => $data['preneur_piece_type'] ?? null,
                'preneur_piece_numero'     => isset($data['preneur_piece_numero']) ? strtoupper(trim($data['preneur_piece_numero'])) : null,
                'preneur_piece_norm'       => Identite::piece($data['preneur_piece_numero'] ?? null),
                'preneur_piece_expiration' => $data['preneur_piece_expiration'] ?? null,
                'composition'              => $data['composition'] ?? null,
                'usage'                    => $data['usage'] ?? null,
                'date_debut'               => $data['date_debut'],
                'date_fin'                 => $data['date_fin'],
                'montant_loyer'            => $data['montant_loyer'],
                'caution'                  => $data['caution'] ?? 0,
                'jour_echeance'            => $data['jour_echeance'] ?? 5,
                'statut'                   => 'actif',
            ] + $extra);

            $this->enregistrerPieces($contrat, $data, $par);
            Logement::where('id', $data['logement_id'])->update(['statut' => 'loue']);
            return $contrat;
        });
    }

    public function store(Request $request)
    {
        abort_unless($this->peutGerer($request, 'create'), 403);

        $data = $request->validate($this->reglesIdentite() + [
            'composition'   => ['nullable', 'string', 'max:255'],
            'usage'         => ['nullable', 'string', 'max:100'],
            'password'      => ['nullable', 'string', 'min:8'],
            'logement_id'   => ['required', 'exists:logements,id'],
            'date_debut'    => ['required', 'date'],
            'date_fin'      => ['required', 'date', 'after:date_debut'],
            'montant_loyer' => ['required', 'numeric', 'min:0'],
            'caution'       => ['nullable', 'numeric', 'min:0'],
            'jour_echeance' => ['nullable', 'integer', 'between:1,31'],
        ], $this->messagesIdentite());

        $plain = $request->filled('password') ? $data['password'] : User::genererMotDePasse();

        $contrat = $this->sousVerrou(function () use ($data, $plain, $request) {
            $this->verifierDoublon($data);
            $this->verifierLogementLibre((int) $data['logement_id']);
            return $this->creerContrat($data, $plain, [], $request->user()->id);
        });
        $emailConnexion = $contrat->locataire->email;

        // conserve le mot de passe le temps que les deux signatures soient posees ;
        // le mail (qui le rappelle) ne part qu'a ce moment-la, voir envoyerMailSiEntierementSigne()
        $contrat->update(['mot_de_passe_initial' => $plain]);

        // si une signature d'agence par defaut est enregistree, le contrat est signe
        // cote bailleur tout de suite, sans repasser par le pave de signature
        $this->appliquerSignatureParDefaut($contrat, $request);

        return response()->json([
            'contrat'         => $contrat->fresh()->load('logement.immeuble'),
            'email_connexion' => $emailConnexion,
            'mot_de_passe'    => $plain,
            'email_envoye'    => false, // ne peut jamais l'etre a la creation : il faut aussi la signature du preneur
        ], 201);
    }

    // Une fois les deux signatures posees : fige le PDF definitif (avec certificat) puis
    // l'envoie au locataire et a l'agence. Sans effet si deja envoye ou pas encore signe.
    private function envoyerMailSiEntierementSigne(Contrat $contrat): bool
    {
        $contrat = $contrat->fresh();
        if ($contrat->email_bienvenue_envoye_le) {
            return true; // deja envoye
        }
        if (! $contrat->signature_bailleur || ! $contrat->signature_preneur) {
            return false; // pas encore entierement signe
        }

        try {
            // base64 : le binaire brut n'est pas forcement de l'UTF-8 valide, et le job
            // (ShouldQueue) doit pouvoir etre serialise en JSON pour la table jobs
            $pdf = Signatures::figerContrat($contrat)->contenu;
            $nomComplet = $contrat->nomComplet();

            if ($contrat->deja_en_place) {
                // il a deja recu ses identifiants a la creation de son espace
                Notification::route('mail', $contrat->preneur_email)
                    ->notify(new DocumentSigneLocataire($nomComplet, $pdf, 'contrat'));
            } else {
                Notification::route('mail', $contrat->preneur_email)
                    ->notify(new BienvenueLocataire(
                        $nomComplet,
                        $contrat->locataire?->email ?? '',
                        $contrat->mot_de_passe_initial,
                        $pdf,
                    ));
            }

            // l'agence recoit le meme exemplaire, pour archive
            if ($agenceEmail = config('app.agence_email')) {
                Notification::route('mail', $agenceEmail)
                    ->notify(new ContratSigneCopieAgence($nomComplet, $pdf));
            }

            $contrat->update(['email_bienvenue_envoye_le' => now(), 'mot_de_passe_initial' => null]);
            return true;
        } catch (\Throwable $e) {
            Log::warning("Echec envoi email (contrat entierement signe) pour le contrat {$contrat->id}: " . $e->getMessage());
            return false;
        }
    }

    // pour un locataire absent au moment de la signature de l'agence : lui envoie ses
    // identifiants par mail, pour qu'il puisse se connecter et signer depuis chez lui.
    // Action explicite (pas automatique) pour ne pas spammer quand la signature se fait sur place.
    public function envoyerInvitationSignature(Request $request, Contrat $contrat)
    {
        abort_unless($this->peutGerer($request, 'create'), 403);
        abort_if($contrat->mode_signature === 'papier', 422, 'Ce contrat est un bail papier déjà signé.');
        abort_if(! $contrat->signature_bailleur, 422, "L'agence n'a pas encore signé ce contrat.");
        abort_if($contrat->signature_preneur, 422, 'Le locataire a déjà signé ce contrat.');

        $emailEnvoye = true;
        try {
            Notification::route('mail', $contrat->preneur_email)
                ->notify(new InvitationSignatureLocataire(
                    $contrat->nomComplet(),
                    $contrat->locataire?->email ?? '',
                    $contrat->mot_de_passe_initial, // null si deja communique : jamais un mot de passe invente
                ));
            $contrat->update(['email_invitation_envoye_le' => now()]);
        } catch (\Throwable $e) {
            $emailEnvoye = false;
            Log::warning("Echec envoi invitation a signer pour le contrat {$contrat->id}: " . $e->getMessage());
        }

        return response()->json(['email_envoye' => $emailEnvoye]);
    }

    private function verifierSignable(Contrat $contrat): void
    {
        abort_if($contrat->mode_signature === 'papier', 422, 'Ce contrat est un bail papier déjà signé : pas de signature électronique.');
        abort_if($contrat->archived_at !== null, 422, 'Ce contrat est archivé.');
        abort_if($contrat->statut !== 'actif', 422, "Ce contrat n'est plus actif.");
    }

    // code a usage unique envoye a l'email de contact du locataire, a saisir pour signer.
    // Demande par le locataire lui-meme, ou par l'agence quand il signe sur place (le code
    // arrive alors sur SON telephone : l'agent ne peut pas signer a sa place).
    public function codeSignature(Request $request, Contrat $contrat)
    {
        $estLeLocataire = $contrat->user_id === $request->user()->id;
        abort_unless($estLeLocataire || $this->peutGerer($request, 'create'), 403);
        $this->verifierSignable($contrat);
        abort_if(! $contrat->signature_bailleur, 422, "L'agence n'a pas encore signé ce contrat.");
        abort_if($contrat->signature_preneur, 422, 'Ce contrat est déjà signé par le locataire.');

        $envoyeA = Signatures::envoyerCode($contrat, $contrat, 'votre contrat de location n°' . $contrat->id, $request->user());
        return response()->json(['envoye_a' => $envoyeA, 'valable_minutes' => Signatures::VALIDITE_MINUTES]);
    }

    // signature electronique (image dessinee a la main, capturee cote front en base64).
    // Bailleur : un membre habilite de l'agence. Preneur : le locataire, qui doit avoir coche
    // "j'ai lu et j'accepte" ET saisi le code recu par email — depuis chez lui ou sur place.
    // Une fois le preneur signe, le document est fige : plus aucune signature modifiable.
    public function signer(Request $request, Contrat $contrat)
    {
        $data = $request->validate([
            'role'               => ['required', 'in:bailleur,preneur'],
            'signature'          => ['required', 'string', 'max:400000', 'regex:/^data:image\/png;base64,/'],
            'enregistrer_defaut' => ['nullable', 'boolean'], // sauvegarder comme signature d'agence reutilisable
            'code'               => ['nullable', 'string', 'max:10'],
            'consentement'       => ['nullable', 'boolean'],
        ], [
            'signature.regex' => 'La signature doit être une image PNG.',
        ]);
        $this->verifierSignable($contrat);
        abort_if($contrat->signature_preneur, 422, 'Ce contrat est déjà signé par les deux parties : il ne peut plus être modifié.');

        if ($data['role'] === 'bailleur') {
            abort_unless($this->peutGerer($request, 'create'), 403);

            $contrat->update([
                'signature_bailleur' => $data['signature'],
                'signe_bailleur_le'  => now(),
                'preuve_bailleur'    => Signatures::preuve($request, 'agence'),
            ]);

            if ($request->boolean('enregistrer_defaut') && $request->user()->isSuperAdmin()) {
                SignatureAgence::enregistrer($data['signature'], $request->user()->name);
            }
        } else {
            $estLeLocataire = $contrat->user_id === $request->user()->id;
            abort_unless($estLeLocataire || $this->peutGerer($request, 'create'), 403);
            abort_if(! $contrat->signature_bailleur, 422, "L'agence n'a pas encore signé ce contrat.");
            abort_unless($request->boolean('consentement'), 422, "Le locataire doit cocher « J'ai lu l'intégralité du contrat et je l'accepte ».");
            abort_if(empty($data['code']), 422, 'Saisissez le code de signature reçu par email.');

            $code = Signatures::verifierCode($contrat, $data['code']);

            $contrat->update([
                'signature_preneur' => $data['signature'],
                'signe_preneur_le'  => now(),
                'preuve_preneur'    => Signatures::preuve($request, $estLeLocataire ? 'a_distance' : 'sur_place', $code, true),
            ]);
        }

        $emailEnvoye = $this->envoyerMailSiEntierementSigne($contrat);

        return response()->json([...$contrat->fresh()->toArray(), 'email_envoye' => $emailEnvoye]);
    }

    // Locataire qui occupait deja son logement avant l'application. Meme exigence d'identite
    // qu'un nouveau locataire, et son bail doit etre signe dans tous les cas :
    //  - "electronique" : il signe le bail a l'ecran a sa premiere connexion (espace bloque d'ici la)
    //  - "papier"       : le bail papier deja signe a la main est scanne et joint, il fait foi
    public function storeExistant(Request $request)
    {
        abort_unless($this->peutGerer($request, 'create'), 403);

        $data = $request->validate($this->reglesIdentite() + [
            'logement_id'    => ['required', 'exists:logements,id'],
            'date_debut'     => ['required', 'date'],
            'date_fin'       => ['required', 'date', 'after:date_debut'],
            'montant_loyer'  => ['required', 'numeric', 'min:0'],
            'caution'        => ['nullable', 'numeric', 'min:0'],
            'jour_echeance'  => ['nullable', 'integer', 'between:1,31'],
            'composition'    => ['nullable', 'string', 'max:255'],
            'usage'          => ['nullable', 'string', 'max:100'],
            'mode_signature' => ['required', 'in:electronique,papier'],
            'bail_papier'    => ['required_if:mode_signature,papier', 'nullable', 'string', 'max:16000000', 'regex:#^data:(image/(jpeg|png|webp)|application/pdf);base64,#'],
        ], $this->messagesIdentite() + [
            'mode_signature.required' => 'Choisissez comment le bail est signé (électronique ou papier).',
            'bail_papier.required_if' => 'Joignez le scan du bail papier signé.',
            'bail_papier.regex'       => 'Le bail papier doit être un PDF ou une image (JPG, PNG, WEBP).',
            'bail_papier.max'         => 'Le scan du bail est trop lourd (12 Mo maximum).',
        ]);

        $plain = User::genererMotDePasse();
        $papier = $data['mode_signature'] === 'papier';

        $contrat = $this->sousVerrou(function () use ($data, $plain, $request, $papier) {
            $this->verifierDoublon($data);
            $this->verifierLogementLibre((int) $data['logement_id']);
            $contrat = $this->creerContrat($data, $plain, [
                'deja_en_place'  => true,
                'mode_signature' => $data['mode_signature'],
            ], $request->user()->id);

            if ($papier) {
                $decode = Document::decoderDataUrl($data['bail_papier']);
                abort_if($decode === null, 422, 'Le fichier du bail papier est illisible.');
                Document::enregistrer($contrat, 'bail_papier', $decode[0], $decode[1], $request->user()->id);
            }
            return $contrat;
        });
        $emailConnexion = $contrat->locataire->email;

        if (! $papier) {
            $this->appliquerSignatureParDefaut($contrat, $request);
        }

        $emailEnvoye = true;
        try {
            Notification::route('mail', $contrat->preneur_email)
                ->notify(new BienvenueLocataire($contrat->nomComplet(), $emailConnexion, $plain, null, dejaLocataire: true, doitSigner: ! $papier));
        } catch (\Throwable $e) {
            $emailEnvoye = false;
            Log::warning("Echec envoi email (locataire deja present) pour le contrat {$contrat->id}: " . $e->getMessage());
        }

        return response()->json([
            'contrat'         => $contrat->fresh()->load('logement.immeuble'),
            'email_connexion' => $emailConnexion,
            'mot_de_passe'    => $plain,
            'email_envoye'    => $emailEnvoye,
        ], 201);
    }

    // fichiers du dossier : pieces d'identite (personnel uniquement), bail papier et PDF
    // signe (personnel + le locataire concerne)
    public function documentFichier(Request $request, Contrat $contrat, string $type)
    {
        abort_unless(in_array($type, ['piece_recto', 'piece_verso', 'bail_papier', 'pdf_signe'], true), 404);
        if (str_starts_with($type, 'piece_')) {
            abort_unless($request->user()->isPersonnel(), 403);
        } else {
            $this->autoriserLecture($request, $contrat);
        }
        $doc = $contrat->document($type);
        abort_if(! $doc, 404, 'Document introuvable.');

        return response($doc->octets(), 200, [
            'Content-Type'        => $doc->mime,
            'Content-Disposition' => 'inline; filename="' . $type . '_contrat_' . $contrat->id . '"',
            'X-Content-SHA256'    => $doc->sha256,
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    // completer le dossier d'un ancien contrat (scan de piece manquant ou illisible)
    public function ajouterDocument(Request $request, Contrat $contrat)
    {
        abort_unless($this->peutGerer($request, 'update') || $this->peutGerer($request, 'create'), 403);
        $data = $request->validate([
            'type'    => ['required', 'in:piece_recto,piece_verso,bail_papier'],
            'fichier' => ['required', 'string', 'max:16000000', 'regex:#^data:(image/(jpeg|png|webp)|application/pdf);base64,#'],
        ], ['fichier.regex' => 'Le fichier doit être une image (JPG, PNG, WEBP) ou un PDF.']);

        if ($data['type'] === 'bail_papier') {
            // un bail papier remplace la signature electronique : seulement si le locataire
            // n'a pas deja signe a l'ecran (sinon le document signe ferait doublon)
            abort_if($contrat->signature_preneur, 422, 'Ce contrat est déjà signé électroniquement.');
        }

        $decode = Document::decoderDataUrl($data['fichier']);
        abort_if($decode === null, 422, 'Fichier illisible.');
        $doc = Document::enregistrer($contrat, $data['type'], $decode[0], $decode[1], $request->user()->id);

        if ($data['type'] === 'bail_papier') {
            $contrat->update(['mode_signature' => 'papier']);
        }

        return response()->json(['id' => $doc->id, 'type' => $doc->type, 'sha256' => $doc->sha256], 201);
    }

    public function texte(Request $request, Contrat $contrat)
    {
        $this->autoriserLecture($request, $contrat);
        $contrat->load('logement.immeuble');
        $l  = $contrat->logement;
        $im = $l?->immeuble;

        $civ = $contrat->preneur_civilite ?: 'Monsieur/Madame';
        $nom = trim(($contrat->preneur_prenom ?? '') . ' ' . ($contrat->preneur_nom ?? ''));
        if ($nom === '') $nom = '__________';
        $identite = BailPdf::identite($contrat);
        $identite = $identite !== '' ? ', ' . $identite : '';

        $adresseImm = $im?->adresse ?: ($im?->nom ?? '__________');
        $villeImm   = $im?->ville ?: 'Dakar';
        $etage      = $this->labelEtage($l?->etage ?? 0);
        $typeLog    = $l?->type ? str_replace('_', ' ', $l->type) : 'logement';
        $usage      = $contrat->usage ?: 'domestique';
        $compo      = $contrat->composition ?: '__________';

        $loyer   = (int) round($contrat->montant_loyer);
        $caution = (int) round($contrat->caution);
        $loyerLettres   = $this->enLettres($loyer);
        $cautionLettres = $this->enLettres($caution);
        $moisCaution    = $loyer > 0 ? max(1, (int) round($caution / $loyer)) : 2;

        $jour  = (int) ($contrat->jour_echeance ?? 5);
        $jourTxt = str_pad((string) $jour, 2, '0', STR_PAD_LEFT);
        $debut = $contrat->date_debut?->locale('fr')->translatedFormat('d F Y') ?? '__________';
        $fin   = $contrat->date_fin?->locale('fr')->translatedFormat('d F Y') ?? '__________';
        $nbMois = ($contrat->date_debut && $contrat->date_fin)
            ? max(1, $contrat->date_debut->diffInMonths($contrat->date_fin)) : 12;

        $texte = <<<TXT
SITS SUARL
Rue 13x12 Medina, Dakar, Senegal
Tel : 33 882 27 28 / 77 566 03 77   -   Email : sitssuarl@gmail.com

CONTRAT DE LOCATION

ENTRE LES SOUSSIGNES :

SITS SUARL, represente par Daouda Sikhou TIMERA, ci-apres denomme le bailleur,
D'une part,

ET

{$civ} {$nom}{$identite}, ci-apres denomme le preneur,
D'autre part,

Il a ete arrete et convenu ce qui suit :
Le Bailleur SITS SUARL donne en location,
Le Preneur {$nom} qui accepte,
Les locaux dont la designation suit :

DESIGNATION
Dans un Immeuble sis a {$villeImm}, {$adresseImm}, un {$typeLog} situe au {$etage},
a usage {$usage}, dont la designation suit :
{$compo}.
Tel que tout se poursuit, s'etend et se comporte sans qu'il en soit besoin d'en etablir une
description plus detaillee, le preneur declarant connaitre parfaitement le lieu pour l'avoir visite.

LOYER
La presente location est acceptee et consentie moyennant un loyer mensuel de
{$loyerLettres} ({$loyer} FCFA), payable avant le {$jourTxt} de chaque mois.
Le montant du loyer pourra etre revise en fonction de la reglementation en vigueur.

CHARGES
Les factures d'eau et d'electricite sont a la charge du preneur, l'entree etant fixee au {$debut}.
Le preneur assurera la charge des entretiens a caractere locatif des locaux et participera a
l'entretien de l'Immeuble pendant toute la duree du bail et remettra les locaux tel qu'ils etaient
a la fin de l'occupation. Un etat des lieux sera dresse contradictoirement avec le preneur lors de
la prise de possession des lieux et a la fin du bail.

GARANTIE
Une somme de {$cautionLettres} ({$caution} FCFA) representant {$moisCaution} mois de loyer sera
versee a titre de caution et d'avance sur loyer. La caution ne sera restituee qu'apres remise en
etat des lieux en parfait etat locatif, quelle qu'ait ete la duree d'occupation. A defaut, il sera
preleve sur ladite caution les sommes correspondantes aux frais de remise en etat des lieux, ainsi
que le montant des factures d'electricite et d'eau non reglees par le preneur.

DUREE DU BAIL
Le bail est consenti pour une duree de {$nbMois} mois prenant effet a la date du {$debut} pour se
terminer le {$fin}. Il est renouvelable par tacite reconduction, le preneur ayant la faculte de
denoncer a l'expiration de chaque periode par exploit d'huissier avec un preavis de deux (02) mois.
Le bailleur aura la faculte de denoncer le present contrat dans les memes conditions avec un preavis
de six (06) mois, en respectant les termes de la loi 85-37 du 23 Juillet 1985 et l'article 574 du
code des obligations civiles et commerciales.
Si le preneur veut resilier son contrat avant la fin du bail, il est tenu d'avertir le bailleur
02 mois avant, sous peine d'avoir a payer une indemnite egale a un terme de loyer.

DESIGNATION DES LIEUX LOUES
Les lieux sont loues a usage {$usage}.

CHARGES ET CONDITIONS
- Le preneur garnira les lieux et les tiendra constamment pourvus de mobilier et materiel en quantite
  suffisante pour garantir le paiement des loyers et charges.
- Le preneur entretiendra les lieux en bon etat et les restituera de meme. Il sera tenu aux reparations
  locatives, le bailleur etant tenu aux grosses reparations.
- Le preneur s'interdit d'encombrer les parties communes ou les sorties de secours.
- Il ne devra rien placer aux fenetres ou balcons qui puisse representer un danger pour les passants
  ou nuire a l'aspect exterieur de l'immeuble. Les climatiseurs devront avoir une plaque de
  recuperation et un tuyau d'evacuation d'eau.
- Le preneur ne pourra faire aucun amenagement ni transformation des locaux sans l'autorisation
  prealable et ecrite du bailleur. Tout embellissement ou amelioration appartiendra de plein droit
  au bailleur a la fin du bail, sauf si celui-ci prefere exiger la remise en etat.
- Le preneur ne pourra sous-louer tout ou partie des locaux ni changer leur destination sans l'accord
  ecrit du bailleur et un avenant au present bail.
- Le preneur satisfera a toutes les prescriptions des services de police, de voirie et d'hygiene.
- Le preneur acquittera la taxe d'enlevement des ordures menageres et ses consommations d'eau et
  d'electricite.
- Le preneur s'engage a assurer contre l'incendie son mobilier et les risques locatifs aupres d'une
  compagnie d'assurance accreditee au Senegal.
- Le preneur devra prendre toutes les precautions pour le gardiennage des lieux, le bailleur n'etant
  pas responsable des vols pouvant y survenir.
- Le preneur ne doit pas depasser le nombre de personnes declare, sous peine de resiliation immediate.
- Le preneur s'engage a effectuer son amenagement et son demenagement avec le plus grand soin.
- Le preneur est tenu de ne faire aucun bruit pouvant nuire au calme des autres locataires, sous peine
  de resiliation immediate du contrat.

CLAUSE RESOLUTOIRE
En cas de defaillance du preneur, le contrat sera resilie selon les dispositions de l'article 571 du
code des Obligations Civiles et Commerciales.

ENREGISTREMENT
Les frais des presentes, ainsi que les droits de timbre et d'enregistrement, sont a la charge
exclusive du preneur.

ELECTION DE DOMICILE
Pour l'execution des presentes, les parties font election de domicile aux adresses indiquees.

Fait a Dakar, le {$debut}.
(Precede de la mention "lu et approuve")


LE BAILLEUR                                                  LE PRENEUR
SITS SUARL                                                   {$nom}
Daouda Sikhou TIMERA
TXT;

        return response()->json(['contrat_id' => $contrat->id, 'texte' => $texte]);
    }

    // - bail papier : le scan signe, tel quel
    // - entierement signe : le PDF fige au moment de la signature (genere une fois pour les
    //   contrats signes avant cette version), jamais regenere a partir des donnees actuelles
    // - sinon : un projet, avec filigrane "PROJET — NON SIGNE"
    public function pdf(Request $request, Contrat $contrat)
    {
        $this->autoriserLecture($request, $contrat);
        $nom = 'contrat_' . $contrat->id;

        if ($contrat->mode_signature === 'papier' && ($scan = $contrat->document('bail_papier'))) {
            return response($scan->octets(), 200, [
                'Content-Type'        => $scan->mime,
                'Content-Disposition' => 'inline; filename="' . $nom . '_papier"',
                'Cache-Control'       => 'private, no-store',
            ]);
        }

        if ($contrat->signature_bailleur && $contrat->signature_preneur) {
            $doc = Signatures::figerContrat($contrat);
            return response($doc->octets(), 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'inline; filename="' . $nom . '_signe.pdf"',
                'X-Content-SHA256'    => $doc->sha256,
                'Cache-Control'       => 'private, no-store',
            ]);
        }

        return response(BailPdf::pdfContrat($contrat, true), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $nom . '_projet.pdf"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    public const MOTIFS_DEPART = [
        'depart_anticipe' => 'Départ anticipé (le locataire part avant la fin du bail)',
        'fin_de_bail'     => 'Fin de bail',
        'non_paiement'    => 'Résiliation pour loyers impayés',
        'autre'           => 'Autre motif',
    ];

    // Depart d'un locataire, y compris avant la fin du bail : le contrat est resilie a la
    // date reelle de depart puis archive avec tout son dossier (paiements, documents,
    // reclamations, avenants), le logement redevient libre et le compte est ferme.
    // Rien n'est supprime : le dossier reste consultable dans Contrats > Archivés.
    public function depart(Request $request, Contrat $contrat)
    {
        abort_unless($this->peutGerer($request, 'update'), 403);
        abort_if($contrat->archived_at !== null, 422, 'Ce contrat est déjà archivé.');

        $data = $request->validate([
            'date_depart'        => ['required', 'date', 'before_or_equal:today'],
            'motif'              => ['required', 'in:' . implode(',', array_keys(self::MOTIFS_DEPART))],
            'commentaire'        => ['nullable', 'string', 'max:2000'],
            'caution_restituee'  => ['nullable', 'numeric', 'min:0'],
        ], [
            'date_depart.before_or_equal' => "La date de départ ne peut pas être dans le futur : enregistrez le départ le jour où le locataire quitte le logement.",
        ]);
        if ($contrat->date_debut && $data['date_depart'] < $contrat->date_debut->format('Y-m-d')) {
            abort(422, "La date de départ est antérieure à l'entrée du locataire (" . $contrat->date_debut->format('d/m/Y') . ').');
        }
        if (isset($data['caution_restituee']) && (float) $data['caution_restituee'] > (float) $contrat->caution) {
            abort(422, 'La caution rendue dépasse la caution versée (' . number_format((float) $contrat->caution, 0, ',', ' ') . ' F).');
        }

        DB::transaction(function () use ($contrat, $data, $request) {
            $contrat->update([
                'statut'                => 'resilie',
                'date_depart'           => $data['date_depart'],
                'motif_fin'             => self::MOTIFS_DEPART[$data['motif']],
                'commentaire_depart'    => $data['commentaire'] ?? null,
                'caution_restituee'     => $data['caution_restituee'] ?? null,
                'depart_enregistre_par' => $request->user()->id,
                'archived_at'           => now(),
            ]);
            // un avenant non signe n'a plus d'objet, et aucun code de signature ne doit rester valable
            Avenant::where('contrat_id', $contrat->id)->where('statut', 'en_attente')->update(['statut' => 'annule']);
            \App\Models\CodeSignature::where('signable_type', Contrat::class)->where('signable_id', $contrat->id)->delete();

            $autreActif = Contrat::where('logement_id', $contrat->logement_id)->where('id', '!=', $contrat->id)
                ->where('statut', 'actif')->whereNull('archived_at')->exists();
            if (! $autreActif) {
                Logement::where('id', $contrat->logement_id)->update(['statut' => 'disponible']);
            }
            // compte ferme seulement s'il n'a pas d'autre bail en cours (meme personne, autre logement)
            $autreBail = Contrat::where('user_id', $contrat->user_id)->where('id', '!=', $contrat->id)
                ->whereNull('archived_at')->whereIn('statut', ['actif', 'a_renouveler'])->exists();
            if ($contrat->user_id && ! $autreBail) {
                User::where('id', $contrat->user_id)->where('role', 'locataire')->update(['is_active' => false]);
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                    ->where('tokenable_id', $contrat->user_id)->delete();
            }
        });

        return response()->json($contrat->fresh());
    }

    public function resilier(Request $request, Contrat $contrat)
    {
        abort_unless($this->peutGerer($request, 'update'), 403);
        $data = $request->validate(['motif_fin' => ['nullable', 'string', 'max:255']]);

        $contrat->update([
            'statut'    => 'resilie',
            'date_fin'  => now(),
            'motif_fin' => $data['motif_fin'] ?? 'Resiliation',
        ]);
        Logement::where('id', $contrat->logement_id)->update(['statut' => 'disponible']);

        return response()->json($contrat->fresh());
    }

    public function bloquer(Request $request, Contrat $contrat)
    {
        abort_unless($this->peutGerer($request, 'update'), 403);
        $contrat->update(['est_bloque' => true]);
        User::where('id', $contrat->user_id)->update(['is_active' => false]);
        // coupe aussi les sessions deja ouvertes, pas seulement les prochaines connexions
        $contrat->locataire?->tokens()->delete();
        return response()->json($contrat->fresh());
    }

    public function archiver(Request $request, Contrat $contrat)
    {
        abort_unless($this->peutGerer($request, 'update'), 403);
        $contrat->update(['archived_at' => now()]);
        return response()->json($contrat->fresh());
    }

    // suppression definitive : reserve a une erreur de saisie / contrat de test,
    // jamais pour un vrai contrat qui a deja des loyers payes (utiliser archiver() a la place).
    // "avec_paiements" force la suppression malgre des paiements existants : reserve au
    // nettoyage de donnees de test avant mise en production, jamais pour un vrai contrat
    public function destroy(Request $request, Contrat $contrat)
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        CodeSuppression::verifierOuAbort($request->input('code_suppression'));

        $forcerAvecPaiements = $request->boolean('avec_paiements');
        $aDesPaiements = Paiement::where('contrat_id', $contrat->id)->exists();

        abort_if(
            $aDesPaiements && ! $forcerAvecPaiements,
            422,
            'Ce contrat a des paiements enregistres, impossible de le supprimer. Archivez-le plutot.'
        );

        DB::transaction(function () use ($contrat, $forcerAvecPaiements) {
            if ($forcerAvecPaiements) {
                Paiement::where('contrat_id', $contrat->id)->delete();
            }
            Media::where('mediable_type', Contrat::class)->where('mediable_id', $contrat->id)->delete();
            // scans de pieces d'identite, bail papier, PDF signes : donnees personnelles a
            // ne pas laisser orphelines en base
            $avenantIds = Avenant::where('contrat_id', $contrat->id)->pluck('id');
            Document::where('documentable_type', Contrat::class)->where('documentable_id', $contrat->id)->delete();
            Document::where('documentable_type', Avenant::class)->whereIn('documentable_id', $avenantIds)->delete();
            \App\Models\CodeSignature::where('signable_type', Contrat::class)->where('signable_id', $contrat->id)->delete();
            \App\Models\CodeSignature::where('signable_type', Avenant::class)->whereIn('signable_id', $avenantIds)->delete();
            if ($contrat->logement_id) {
                Logement::where('id', $contrat->logement_id)->where('statut', 'loue')->update(['statut' => 'disponible']);
            }
            $userId = $contrat->user_id;
            $contrat->delete();
            if ($userId) {
                Reclamation::where('user_id', $userId)->delete();
                User::where('id', $userId)->where('role', 'locataire')->delete();
            }
        });

        return response()->json(['message' => 'Contrat supprime.']);
    }

    // Un contrat signe ne se modifie plus en silence : le renouvellement cree un AVENANT
    // (nouvelle date de fin, loyer, caution), signe par l'agence puis par le locataire avec
    // le meme parcours que le contrat. Il n'est applique au contrat qu'une fois signe.
    public function renouveler(Request $request, Contrat $contrat)
    {
        abort_unless($this->peutGerer($request, 'update'), 403);
        abort_if($contrat->archived_at, 422, 'Ce contrat est archivé.');
        abort_unless($contrat->statut === 'actif', 422, 'Seul un contrat actif peut être renouvelé.');
        abort_unless($contrat->est_entierement_signe, 422, "Le contrat doit d'abord être signé par les deux parties avant d'être renouvelé.");
        abort_if($contrat->avenantEnAttente(), 422, 'Un avenant est déjà en attente de signature pour ce contrat. Faites-le signer ou annulez-le.');

        $data = $request->validate([
            'date_fin'      => ['required', 'date', 'after:' . $contrat->date_fin->toDateString()],
            'montant_loyer' => ['nullable', 'numeric', 'min:0'],
            'caution'       => ['nullable', 'numeric', 'min:0'],
        ], ['date_fin.after' => 'La nouvelle date de fin doit être après la date de fin actuelle.']);

        $avenant = Avenant::create([
            'contrat_id'        => $contrat->id,
            'type'              => 'renouvellement',
            'ancienne_date_fin' => $contrat->date_fin,
            'nouvelle_date_fin' => $data['date_fin'],
            'ancien_loyer'      => $contrat->montant_loyer,
            'nouveau_loyer'     => $data['montant_loyer'] ?? $contrat->montant_loyer,
            'ancienne_caution'  => $contrat->caution ?? 0,
            'nouvelle_caution'  => $data['caution'] ?? $contrat->caution ?? 0,
            'statut'            => 'en_attente',
            'cree_par'          => $request->user()->id,
        ]);

        if ($defaut = SignatureAgence::actuelle()) {
            $avenant->update([
                'signature_bailleur' => $defaut->signature,
                'signe_bailleur_le'  => now(),
                'preuve_bailleur'    => Signatures::preuve($request, 'signature_par_defaut'),
            ]);
            AvenantController::inviterLocataire($avenant->fresh());
        }

        return response()->json($avenant->fresh(), 201);
    }

    // regenere identifiant + mot de passe aleatoire, ne touche pas au contrat ni aux paiements.
    // Les anciennes sessions du locataire sont fermees (acces peut-etre compromis).
    public function reinitialiserAcces(Request $request, Contrat $contrat)
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        abort_if($contrat->archived_at !== null, 422, "Ce locataire est parti (contrat archivé) : son accès reste fermé.");

        $data = $request->validate([
            'nouvel_email_contact' => ['nullable', 'email'],
        ]);

        $locataire = $contrat->locataire;
        abort_if(! $locataire, 404, "Ce contrat n'a pas de compte locataire associe.");

        // le nouvel email de contact ne doit pas appartenir a un autre locataire
        if (! empty($data['nouvel_email_contact'])) {
            $this->verifierDoublon(['preneur_email' => $data['nouvel_email_contact']], $contrat->id);
        }

        $plain = User::genererMotDePasse();
        $nom = trim(($contrat->preneur_prenom ?? '') . ' ' . ($contrat->preneur_nom ?? '')) ?: $locataire->name;
        $emailConnexion = User::genererEmailConnexion($nom, excludeUserId: $locataire->id);

        DB::transaction(function () use ($contrat, $locataire, $plain, $emailConnexion, $data) {
            $locataire->update(['password' => Hash::make($plain), 'email' => $emailConnexion]);
            $locataire->tokens()->delete();
            // l'ancien mot de passe provisoire ne doit plus jamais etre renvoye (il ne marche plus)
            $contrat->update(['mot_de_passe_initial' => null]);
            if (! empty($data['nouvel_email_contact'])) {
                $contrat->update(['preneur_email' => Identite::email($data['nouvel_email_contact'])]);
            }
        });

        $emailContact = $data['nouvel_email_contact'] ?? $contrat->preneur_email;
        $emailEnvoye = false;

        if ($emailContact) {
            try {
                Notification::route('mail', $emailContact)
                    ->notify(new BienvenueLocataire($nom, $emailConnexion, $plain));
                $emailEnvoye = true;
            } catch (\Throwable $e) {
                Log::warning("Echec envoi email de reinitialisation pour le contrat {$contrat->id}: " . $e->getMessage());
            }
        }

        return response()->json([
            'email_connexion' => $emailConnexion,
            'mot_de_passe'    => $plain,
            'email_contact'   => $emailContact,
            'email_envoye'    => $emailEnvoye,
        ]);
    }

    // ---------- Helpers (implementation unique dans BailPdf) ----------
    private function labelEtage(int $e): string
    {
        return BailPdf::labelEtage($e);
    }

    private function enLettres(int $n): string
    {
        return BailPdf::enLettres($n);
    }
}
