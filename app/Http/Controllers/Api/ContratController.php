<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CodeSuppression;
use App\Models\Contrat;
use App\Models\Logement;
use App\Models\Media;
use App\Models\Paiement;
use App\Models\Reclamation;
use App\Models\SignatureAgence;
use App\Models\User;
use App\Notifications\BienvenueLocataire;
use App\Notifications\ContratSigneCopieAgence;
use App\Notifications\InvitationSignatureLocataire;
use Illuminate\Http\Request;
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

    // bloque la creation si ce locataire (meme piece, meme email de contact, ou meme
    // nom+prenom) a deja un contrat non archive ailleurs dans l'application
    private function verifierDoublon(array $data): void
    {
        $nom    = mb_strtolower(trim($data['preneur_nom'] ?? ''));
        $prenom = mb_strtolower(trim($data['preneur_prenom'] ?? ''));
        $email  = mb_strtolower(trim($data['preneur_email'] ?? ''));
        $piece  = mb_strtolower(trim($data['preneur_piece_numero'] ?? ''));

        $base = Contrat::whereNull('archived_at');

        if ($piece !== '') {
            $existant = (clone $base)->whereRaw('LOWER(preneur_piece_numero) = ?', [$piece])->first();
            abort_if($existant !== null, 422, "Ce numero de piece d'identite est deja utilise par un autre locataire (contrat #{$existant?->id} — {$existant?->preneur_prenom} {$existant?->preneur_nom}).");
        }

        if ($email !== '') {
            $existant = (clone $base)->whereRaw('LOWER(preneur_email) = ?', [$email])->first();
            abort_if($existant !== null, 422, "Cet email de contact est deja utilise par un autre locataire (contrat #{$existant?->id} — {$existant?->preneur_prenom} {$existant?->preneur_nom}).");
        }

        // nom + prenom seuls ne suffisent pas (homonymes reels), on exige aussi la meme
        // annee de naissance pour eviter de bloquer deux personnes differentes du meme nom
        $naissance = trim($data['preneur_date_naissance'] ?? '');
        if ($nom !== '' && $prenom !== '' && $naissance !== '') {
            $annee = substr($naissance, 0, 4);
            $existant = (clone $base)
                ->whereRaw('LOWER(preneur_nom) = ?', [$nom])
                ->whereRaw('LOWER(preneur_prenom) = ?', [$prenom])
                ->whereBetween('preneur_date_naissance', ["{$annee}-01-01", "{$annee}-12-31"])
                ->first();
            abort_if($existant !== null, 422, "Un locataire avec le meme nom, prenom et annee de naissance a deja un contrat (contrat #{$existant?->id}).");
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
        $contrat->load('locataire', 'logement.immeuble', 'paiements', 'medias');
        return response()->json($contrat);
    }

    public function store(Request $request)
    {
        abort_unless($this->peutGerer($request, 'create'), 403);

        $data = $request->validate([
            'preneur_nom'            => ['required', 'string', 'max:255'],
            'preneur_prenom'         => ['nullable', 'string', 'max:255'],
            'preneur_civilite'       => ['nullable', 'string', 'max:50'],
            'preneur_telephone'      => ['nullable', 'string', 'max:255'],
            'preneur_email'          => ['required', 'email'], // contact reel, pas l'identifiant de connexion
            'preneur_adresse'        => ['nullable', 'string', 'max:255'],
            'preneur_profession'     => ['nullable', 'string', 'max:255'],
            'preneur_nationalite'    => ['nullable', 'string', 'max:255'],
            'preneur_date_naissance' => ['nullable', 'date'],
            'preneur_lieu_naissance' => ['nullable', 'string', 'max:255'],
            'preneur_piece_type'     => ['nullable', 'in:cni,passeport,permis,autre'],
            'preneur_piece_numero'   => ['nullable', 'string', 'max:255'],
            'composition'            => ['nullable', 'string', 'max:255'],
            'usage'                  => ['nullable', 'string', 'max:100'],
            'password'               => ['nullable', 'string', 'min:6'],
            'logement_id'            => ['required', 'exists:logements,id'],
            'date_debut'             => ['required', 'date'],
            'date_fin'               => ['required', 'date', 'after:date_debut'],
            'montant_loyer'          => ['required', 'numeric', 'min:0'],
            'caution'                => ['nullable', 'numeric', 'min:0'],
            'jour_echeance'          => ['nullable', 'integer', 'between:1,31'],
        ]);

        $this->verifierDoublon($data);
        $this->verifierLogementLibre((int) $data['logement_id']);

        $plain = $request->filled('password') ? $data['password'] : User::genererMotDePasse();
        $nomComplet = trim(($data['preneur_prenom'] ?? '') . ' ' . $data['preneur_nom']);
        $emailConnexion = User::genererEmailConnexion($nomComplet);

        $res = DB::transaction(function () use ($data, $plain, $nomComplet, $emailConnexion) {
            $user = User::create([
                'name'      => $nomComplet,
                'email'     => $emailConnexion,
                'telephone' => $data['preneur_telephone'] ?? null,
                'password'  => Hash::make($plain),
                'role'      => 'locataire',
                'is_active' => true,
            ]);

            $contrat = Contrat::create([
                'logement_id'            => $data['logement_id'],
                'user_id'                => $user->id,
                'preneur_nom'            => $data['preneur_nom'],
                'preneur_prenom'         => $data['preneur_prenom'] ?? null,
                'preneur_civilite'       => $data['preneur_civilite'] ?? null,
                'preneur_telephone'      => $data['preneur_telephone'] ?? null,
                'preneur_email'          => $data['preneur_email'],
                'preneur_adresse'        => $data['preneur_adresse'] ?? null,
                'preneur_profession'     => $data['preneur_profession'] ?? null,
                'preneur_nationalite'    => $data['preneur_nationalite'] ?? null,
                'preneur_date_naissance' => $data['preneur_date_naissance'] ?? null,
                'preneur_lieu_naissance' => $data['preneur_lieu_naissance'] ?? null,
                'preneur_piece_type'     => $data['preneur_piece_type'] ?? null,
                'preneur_piece_numero'   => $data['preneur_piece_numero'] ?? null,
                'composition'            => $data['composition'] ?? null,
                'usage'                  => $data['usage'] ?? null,
                'date_debut'             => $data['date_debut'],
                'date_fin'               => $data['date_fin'],
                'montant_loyer'          => $data['montant_loyer'],
                'caution'                => $data['caution'] ?? 0,
                'jour_echeance'          => $data['jour_echeance'] ?? 5,
                'statut'                 => 'actif',
            ]);

            Logement::where('id', $data['logement_id'])->update(['statut' => 'loue']);
            return [$user, $contrat];
        });

        $contrat = $res[1];
        // conserve le mot de passe le temps que les deux signatures soient posees ;
        // le mail (qui le rappelle) ne part qu'a ce moment-la, voir envoyerMailSiEntierementSigne()
        $contrat->update(['mot_de_passe_initial' => $plain]);

        // si une signature d'agence par defaut est enregistree, le contrat est signe
        // cote bailleur tout de suite, sans repasser par le pave de signature
        $signatureParDefaut = SignatureAgence::actuelle();
        if ($signatureParDefaut) {
            $this->signerCommeBailleur($contrat, $signatureParDefaut->signature);
        }

        return response()->json([
            'contrat'         => $contrat->fresh()->load('logement.immeuble'),
            'email_connexion' => $emailConnexion,
            'mot_de_passe'    => $plain,
            'email_envoye'    => false, // ne peut jamais l'etre a la creation : il faut aussi la signature du preneur
        ], 201);
    }

    private function signerCommeBailleur(Contrat $contrat, string $signature): void
    {
        $contrat->update([
            'signature_bailleur' => $signature,
            'signe_bailleur_le'  => now(),
        ]);
    }

    // envoie le mail de bienvenue (contrat signe en piece jointe + identifiants) une fois
    // que le bailleur ET le preneur ont tous les deux signe ; sans effet sinon, ou si deja envoye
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
            $contratCharge = $contrat->load('logement.immeuble');
            $contratPdfBrut = Pdf::loadView('contrats.bail', $this->construireDonneesBail($contratCharge))
                ->setPaper('a4')->output();
            // base64 : le binaire brut n'est pas forcement de l'UTF-8 valide, et le job
            // (ShouldQueue) doit pouvoir etre serialise en JSON pour la table jobs
            $contratPdf = base64_encode($contratPdfBrut);
            $nomComplet = trim(($contrat->preneur_prenom ?? '') . ' ' . $contrat->preneur_nom);

            Notification::route('mail', $contrat->preneur_email)
                ->notify(new BienvenueLocataire(
                    $nomComplet,
                    $contrat->locataire?->email ?? '',
                    $contrat->mot_de_passe_initial ?? 'passer',
                    $contratPdf,
                ));

            // l'agence recoit le meme exemplaire, pour archive
            if ($agenceEmail = config('app.agence_email')) {
                Notification::route('mail', $agenceEmail)
                    ->notify(new ContratSigneCopieAgence($nomComplet, $contratPdf));
            }

            $contrat->update(['email_bienvenue_envoye_le' => now(), 'mot_de_passe_initial' => null]);
            return true;
        } catch (\Throwable $e) {
            Log::warning("Echec envoi email de bienvenue (contrat entierement signe) pour le contrat {$contrat->id}: " . $e->getMessage());
            return false;
        }
    }

    // pour un locataire absent au moment de la signature de l'agence : lui envoie ses
    // identifiants par mail, pour qu'il puisse se connecter et signer depuis chez lui.
    // Action explicite (pas automatique) pour ne pas spammer quand la signature se fait sur place.
    public function envoyerInvitationSignature(Request $request, Contrat $contrat)
    {
        abort_unless($this->peutGerer($request, 'create'), 403);
        abort_if(! $contrat->signature_bailleur, 422, "L'agence n'a pas encore signe ce contrat.");
        abort_if($contrat->signature_preneur, 422, 'Le locataire a deja signe ce contrat.');

        $emailEnvoye = true;
        try {
            $nomComplet = trim(($contrat->preneur_prenom ?? '') . ' ' . $contrat->preneur_nom);
            Notification::route('mail', $contrat->preneur_email)
                ->notify(new InvitationSignatureLocataire(
                    $nomComplet,
                    $contrat->locataire?->email ?? '',
                    $contrat->mot_de_passe_initial ?? 'passer',
                ));
            $contrat->update(['email_invitation_envoye_le' => now()]);
        } catch (\Throwable $e) {
            $emailEnvoye = false;
            Log::warning("Echec envoi invitation a signer pour le contrat {$contrat->id}: " . $e->getMessage());
        }

        return response()->json(['email_envoye' => $emailEnvoye]);
    }

    // signature electronique (image dessinee a la main, capturee cote front en base64).
    // Le mail de bienvenue (contrat signe + identifiants) ne part qu'une fois le bailleur
    // ET le preneur signes tous les deux — pratique pour une signature sur place, ensemble,
    // a l'agence : le mail final contient alors directement le contrat entierement signe.
    public function signer(Request $request, Contrat $contrat)
    {
        $data = $request->validate([
            'role'                => ['required', 'in:bailleur,preneur'],
            'signature'           => ['required', 'string', 'max:400000', 'regex:/^data:image\/png;base64,/'],
            'enregistrer_defaut'  => ['nullable', 'boolean'], // sauvegarder comme signature d'agence reutilisable
        ]);

        if ($data['role'] === 'bailleur') {
            abort_unless($this->peutGerer($request, 'create'), 403);

            $this->signerCommeBailleur($contrat, $data['signature']);

            if ($request->boolean('enregistrer_defaut')) {
                SignatureAgence::enregistrer($data['signature'], $request->user()->name);
            }
        } else {
            // le locataire signe lui-meme depuis son espace, ou un membre du personnel recueille
            // sa signature en direct (meme appareil, signature sur place a l'agence)
            $estLeLocataire = $contrat->user_id === $request->user()->id;
            abort_unless($estLeLocataire || $this->peutGerer($request, 'create'), 403);
            abort_if(! $contrat->signature_bailleur, 422, "L'agence n'a pas encore signe ce contrat.");

            $contrat->update([
                'signature_preneur' => $data['signature'],
                'signe_preneur_le'  => now(),
            ]);
        }

        $emailEnvoye = $this->envoyerMailSiEntierementSigne($contrat);

        return response()->json([...$contrat->fresh()->toArray(), 'email_envoye' => $emailEnvoye]);
    }

    // enregistre un locataire qui occupe deja son logement avant l'application :
    // formulaire court, pas de contrat PDF joint, email different (pas "bienvenue, nouveau contrat")
    public function storeExistant(Request $request)
    {
        abort_unless($this->peutGerer($request, 'create'), 403);

        $data = $request->validate([
            'preneur_nom'    => ['required', 'string', 'max:255'],
            'preneur_prenom' => ['nullable', 'string', 'max:255'],
            'preneur_email'  => ['required', 'email'],
            'preneur_telephone' => ['nullable', 'string', 'max:255'],
            'logement_id'    => ['required', 'exists:logements,id'],
            'date_debut'     => ['required', 'date'],
            'date_fin'       => ['required', 'date', 'after:date_debut'],
            'montant_loyer'  => ['required', 'numeric', 'min:0'],
            'caution'        => ['nullable', 'numeric', 'min:0'],
            'jour_echeance'  => ['nullable', 'integer', 'between:1,31'],
        ]);

        $this->verifierDoublon($data);
        $this->verifierLogementLibre((int) $data['logement_id']);

        $plain = User::genererMotDePasse();
        $nomComplet = trim(($data['preneur_prenom'] ?? '') . ' ' . $data['preneur_nom']);
        $emailConnexion = User::genererEmailConnexion($nomComplet);

        $res = DB::transaction(function () use ($data, $plain, $nomComplet, $emailConnexion) {
            $user = User::create([
                'name'      => $nomComplet,
                'email'     => $emailConnexion,
                'telephone' => $data['preneur_telephone'] ?? null,
                'password'  => Hash::make($plain),
                'role'      => 'locataire',
                'is_active' => true,
            ]);

            $contrat = Contrat::create([
                'logement_id'   => $data['logement_id'],
                'user_id'       => $user->id,
                'preneur_nom'   => $data['preneur_nom'],
                'preneur_prenom'=> $data['preneur_prenom'] ?? null,
                'preneur_email' => $data['preneur_email'],
                'preneur_telephone' => $data['preneur_telephone'] ?? null,
                'date_debut'    => $data['date_debut'],
                'date_fin'      => $data['date_fin'],
                'montant_loyer' => $data['montant_loyer'],
                'caution'       => $data['caution'] ?? 0,
                'jour_echeance' => $data['jour_echeance'] ?? 5,
                'statut'        => 'actif',
            ]);

            Logement::where('id', $data['logement_id'])->update(['statut' => 'loue']);
            return [$user, $contrat];
        });

        $emailEnvoye = true;
        try {
            Notification::route('mail', $data['preneur_email'])
                ->notify(new BienvenueLocataire($nomComplet, $emailConnexion, $plain, null, dejaLocataire: true));
        } catch (\Throwable $e) {
            $emailEnvoye = false;
            Log::warning("Echec envoi email (locataire deja present) pour le contrat {$res[1]->id}: " . $e->getMessage());
        }

        return response()->json([
            'contrat'         => $res[1]->load('logement.immeuble'),
            'email_connexion' => $emailConnexion,
            'mot_de_passe'    => $plain,
            'email_envoye'    => $emailEnvoye,
        ], 201);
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
        $debut = $contrat->date_debut?->translatedFormat('d F Y') ?? '__________';
        $fin   = $contrat->date_fin?->translatedFormat('d F Y') ?? '__________';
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

{$civ} {$nom}, ci-apres denomme le preneur,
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

    public function pdf(Request $request, Contrat $contrat)
    {
        $this->autoriserLecture($request, $contrat);
        $contrat->load('logement.immeuble');
        $data = $this->construireDonneesBail($contrat);

        return Pdf::loadView('contrats.bail', $data)->setPaper('a4')->stream('contrat_' . $contrat->id . '.pdf');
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

    // garde le meme compte/login, juste date_fin (et loyer/caution si besoin) qui bougent
    public function renouveler(Request $request, Contrat $contrat)
    {
        abort_unless($this->peutGerer($request, 'update'), 403);
        abort_if($contrat->archived_at, 422, 'Ce contrat est archive.');
        abort_unless($contrat->statut === 'actif', 422, 'Seul un contrat actif peut etre renouvele.');

        $data = $request->validate([
            'date_fin'      => ['required', 'date', 'after:' . $contrat->date_fin->toDateString()],
            'montant_loyer' => ['nullable', 'numeric', 'min:0'],
            'caution'       => ['nullable', 'numeric', 'min:0'],
        ]);

        $contrat->update([
            'date_fin'      => $data['date_fin'],
            'montant_loyer' => $data['montant_loyer'] ?? $contrat->montant_loyer,
            'caution'       => $data['caution'] ?? $contrat->caution,
        ]);

        return response()->json($contrat->fresh());
    }

    // regenere identifiant + mot de passe aleatoire, ne touche pas au contrat ni aux paiements.
    // Les anciennes sessions du locataire sont fermees (acces peut-etre compromis).
    public function reinitialiserAcces(Request $request, Contrat $contrat)
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $data = $request->validate([
            'nouvel_email_contact' => ['nullable', 'email'],
        ]);

        $locataire = $contrat->locataire;
        abort_if(! $locataire, 404, "Ce contrat n'a pas de compte locataire associe.");

        $plain = User::genererMotDePasse();
        $nom = trim(($contrat->preneur_prenom ?? '') . ' ' . ($contrat->preneur_nom ?? '')) ?: $locataire->name;
        $emailConnexion = User::genererEmailConnexion($nom, excludeUserId: $locataire->id);

        DB::transaction(function () use ($contrat, $locataire, $plain, $emailConnexion, $data) {
            $locataire->update(['password' => Hash::make($plain), 'email' => $emailConnexion]);
            $locataire->tokens()->delete();
            if (! empty($data['nouvel_email_contact'])) {
                $contrat->update(['preneur_email' => $data['nouvel_email_contact']]);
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

    // ---------- Helpers ----------
    // partage entre le PDF telechargeable et la piece jointe email ; suppose logement.immeuble deja charge
    private function construireDonneesBail(Contrat $contrat): array
    {
        $l  = $contrat->logement;
        $im = $l?->immeuble;

        $nom = trim(($contrat->preneur_prenom ?? '') . ' ' . ($contrat->preneur_nom ?? ''));
        if ($nom === '') $nom = '__________';
        $loyer   = (int) round($contrat->montant_loyer);
        $caution = (int) round($contrat->caution);

        return [
            'logo'           => public_path('logo-toursen.jpeg'),
            'civ'            => $contrat->preneur_civilite ?: 'Monsieur/Madame',
            'nom'            => $nom,
            'villeImm'       => $im?->ville ?: 'Dakar',
            'adresseImm'     => $im?->adresse ?: ($im?->nom ?? '__________'),
            'etage'          => $this->labelEtage($l?->etage ?? 0),
            'typeLog'        => $l?->type ? str_replace('_', ' ', $l->type) : 'logement',
            'usage'          => $contrat->usage ?: 'domestique',
            'compo'          => $contrat->composition ?: '__________',
            'loyer'          => $loyer,
            'loyerLettres'   => $this->enLettres($loyer),
            'jourTxt'        => str_pad((string) (int) ($contrat->jour_echeance ?? 5), 2, '0', STR_PAD_LEFT),
            'debut'          => $contrat->date_debut?->locale('fr')->translatedFormat('d F Y') ?? '__________',
            'fin'            => $contrat->date_fin?->locale('fr')->translatedFormat('d F Y') ?? '__________',
            'caution'        => $caution,
            'cautionLettres' => $this->enLettres($caution),
            'moisCaution'    => $loyer > 0 ? max(1, (int) round($caution / $loyer)) : 2,
            'nbMois'         => ($contrat->date_debut && $contrat->date_fin) ? max(1, $contrat->date_debut->diffInMonths($contrat->date_fin)) : 12,
            'signatureBailleur' => $contrat->signature_bailleur,
            'signaturePreneur'  => $contrat->signature_preneur,
        ];
    }

    private function labelEtage(int $e): string
    {
        if ($e === 0) return 'rez-de-chaussee';
        if ($e === 1) return '1er etage';
        return $e . 'e etage';
    }

    // Nombre entier -> lettres (francais), pour les montants
    private function enLettres(int $n): string
    {
        if ($n === 0) return 'zero';
        $unites = ['', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf',
            'dix', 'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];
        $dizaines = ['', '', 'vingt', 'trente', 'quarante', 'cinquante', 'soixante', 'soixante', 'quatre-vingt', 'quatre-vingt'];

        $convertirCent = function (int $c) use (&$convertirCent, $unites, $dizaines): string {
            if ($c < 20) return $unites[$c];
            if ($c < 100) {
                $d = intdiv($c, 10); $u = $c % 10;
                if ($d === 7 || $d === 9) {
                    $base = $dizaines[$d];
                    $reste = 10 + $u;
                    return trim($base . '-' . $unites[$reste]);
                }
                $mot = $dizaines[$d];
                if ($u === 1 && $d !== 8) return $mot . ' et un';
                if ($u === 0) return ($d === 8) ? $mot . 's' : $mot;
                return $mot . '-' . $unites[$u];
            }
            $cent = intdiv($c, 100); $reste = $c % 100;
            $prefix = ($cent === 1) ? 'cent' : $unites[$cent] . ' cent';
            if ($reste === 0) return ($cent > 1) ? $prefix . 's' : $prefix;
            return $prefix . ' ' . $convertirCent($reste);
        };

        $parts = [];
        $millions = intdiv($n, 1000000); $n %= 1000000;
        $milliers = intdiv($n, 1000);     $n %= 1000;
        $reste    = $n;

        if ($millions > 0) {
            $parts[] = ($millions === 1 ? 'un million' : $convertirCent($millions) . ' millions');
        }
        if ($milliers > 0) {
            $parts[] = ($milliers === 1 ? 'mille' : $convertirCent($milliers) . ' mille');
        }
        if ($reste > 0) {
            $parts[] = $convertirCent($reste);
        }
        return ucfirst(implode(' ', $parts));
    }
}