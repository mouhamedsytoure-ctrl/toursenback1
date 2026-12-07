<?php

namespace Tests\Feature;

use App\Models\Avenant;
use App\Models\CodeSignature;
use App\Models\Contrat;
use App\Models\Document;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\SignatureAgence;
use App\Models\User;
use App\Notifications\BienvenueLocataire;
use App\Notifications\CodeSignature as CodeSignatureMail;
use App\Notifications\DocumentASigner;
use App\Notifications\DocumentSigneLocataire;
use App\Notifications\InvitationSignatureLocataire;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SignatureProbanteTest extends TestCase
{
    use RefreshDatabase;

    private const SIG = self::PNG;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::factory()->create(['role' => 'super_admin']);
    }

    private function logement(): Logement
    {
        $im = Immeuble::create(['nom' => 'Résidence Test', 'ville' => 'Dakar', 'adresse' => 'Rue 10']);
        return Logement::create([
            'immeuble_id' => $im->id, 'reference' => 'A' . uniqid(), 'etage' => 1,
            'type' => 'appartement', 'loyer' => 150000, 'statut' => 'disponible',
        ]);
    }

    private function bail(array $s = []): array
    {
        return $this->identite(array_merge([
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 150000, 'caution' => 300000,
        ], $s));
    }

    // contrat cree et signe par l'agence, en attente du locataire
    private function contratSigneParAgence(): Contrat
    {
        $id = $this->actingAs($this->admin)->postJson('/api/contrats', $this->bail(['preneur_email' => 'awa@example.com']))->assertCreated()->json('contrat.id');
        $this->actingAs($this->admin)->postJson("/api/contrats/{$id}/signer", ['role' => 'bailleur', 'signature' => self::SIG])->assertOk();
        return Contrat::findOrFail($id);
    }

    private function contratEntierementSigne(): Contrat
    {
        $c = $this->contratSigneParAgence();
        $this->signerCommePreneur($c->locataire, '/api/contrats', $c->id, self::SIG)->assertOk();
        return $c->fresh();
    }

    // ---------- code a usage unique ----------

    public function test_le_code_part_sur_lemail_de_contact_du_locataire(): void
    {
        $c = $this->contratSigneParAgence();
        $res = $this->actingAs($c->locataire)->postJson("/api/contrats/{$c->id}/code-signature")->assertOk();

        $this->assertSame('aw***@example.com', $res->json('envoye_a'));
        Notification::assertSentOnDemand(CodeSignatureMail::class, function ($n, $canaux, AnonymousNotifiable $dest) {
            return $dest->routes['mail'] === 'awa@example.com' && preg_match('/^\d{6}$/', $n->code);
        });
        // jamais stocke en clair
        $this->assertDoesNotMatchRegularExpression('/^\d{6}$/', CodeSignature::first()->code_hash);
    }

    public function test_signer_sans_code_est_refuse(): void
    {
        $c = $this->contratSigneParAgence();
        $this->actingAs($c->locataire)->postJson("/api/contrats/{$c->id}/signer", [
            'role' => 'preneur', 'signature' => self::SIG, 'consentement' => true,
        ])->assertStatus(422);
        $this->assertNull($c->fresh()->signature_preneur);
    }

    public function test_signer_sans_consentement_est_refuse(): void
    {
        $c = $this->contratSigneParAgence();
        $this->signerCommePreneur($c->locataire, '/api/contrats', $c->id, self::SIG, ['consentement' => false])->assertStatus(422);
        $this->assertNull($c->fresh()->signature_preneur);
    }

    public function test_un_mauvais_code_est_refuse_et_bloque_apres_5_essais(): void
    {
        $c = $this->contratSigneParAgence();
        $loc = $c->locataire;
        $this->actingAs($loc)->postJson("/api/contrats/{$c->id}/code-signature")->assertOk();
        CodeSignature::first()->update(['code_hash' => \Illuminate\Support\Facades\Hash::make('123456')]);

        $corps = ['role' => 'preneur', 'signature' => self::SIG, 'code' => '000000', 'consentement' => true];
        $r = $this->actingAs($loc)->postJson("/api/contrats/{$c->id}/signer", $corps)->assertStatus(422);
        $this->assertStringContainsString('4 essai', $r->json('message'));
        for ($i = 0; $i < 4; $i++) {
            $this->actingAs($loc)->postJson("/api/contrats/{$c->id}/signer", $corps)->assertStatus(422);
        }
        // meme le bon code ne passe plus : il faut en redemander un
        $this->actingAs($loc)->postJson("/api/contrats/{$c->id}/signer", [...$corps, 'code' => '123456'])->assertStatus(422);
        $this->assertNull($c->fresh()->signature_preneur);
    }

    public function test_un_code_expire_est_refuse(): void
    {
        $c = $this->contratSigneParAgence();
        $this->actingAs($c->locataire)->postJson("/api/contrats/{$c->id}/code-signature")->assertOk();
        CodeSignature::first()->update(['code_hash' => \Illuminate\Support\Facades\Hash::make('123456'), 'expire_le' => now()->subMinute()]);

        $this->actingAs($c->locataire)->postJson("/api/contrats/{$c->id}/signer", [
            'role' => 'preneur', 'signature' => self::SIG, 'code' => '123456', 'consentement' => true,
        ])->assertStatus(422);
    }

    public function test_on_ne_peut_pas_redemander_un_code_dans_la_minute(): void
    {
        $c = $this->contratSigneParAgence();
        $this->actingAs($c->locataire)->postJson("/api/contrats/{$c->id}/code-signature")->assertOk();
        $this->actingAs($c->locataire)->postJson("/api/contrats/{$c->id}/code-signature")->assertStatus(429);
    }

    // ---------- dossier de preuve ----------

    public function test_la_preuve_de_signature_est_enregistree(): void
    {
        $c = $this->contratEntierementSigne();

        $this->assertSame('agence', $c->preuve_bailleur['methode']);
        $this->assertSame('a_distance', $c->preuve_preneur['methode']);
        $this->assertTrue($c->preuve_preneur['consentement']);
        $this->assertSame('aw***@example.com', $c->preuve_preneur['code_envoye_a']);
        $this->assertArrayHasKey('ip', $c->preuve_preneur);
        $this->assertArrayHasKey('horodatage', $c->preuve_preneur);
    }

    public function test_signature_sur_place_tracee_comme_telle_avec_lagent(): void
    {
        $c = $this->contratSigneParAgence();
        $this->signerCommePreneur($this->admin, '/api/contrats', $c->id, self::SIG)->assertOk();

        $preuve = $c->fresh()->preuve_preneur;
        $this->assertSame('sur_place', $preuve['methode']);
        $this->assertSame($this->admin->id, $preuve['compte_id']);
    }

    // ---------- PDF fige ----------

    public function test_le_pdf_signe_est_fige_et_ne_change_plus(): void
    {
        $c = $this->contratEntierementSigne();
        $doc = Document::where('type', 'pdf_signe')->first();
        $this->assertNotNull($doc, 'le PDF doit etre fige a la derniere signature');

        // on modifie l'immeuble apres coup : le contrat signe ne doit pas bouger
        $c->logement->immeuble->update(['adresse' => 'Nouvelle adresse']);
        $res = $this->actingAs($c->locataire)->get("/api/contrats/{$c->id}/pdf")->assertOk();

        $this->assertSame($doc->sha256, $res->headers->get('X-Content-SHA256'));
        $this->assertSame($doc->sha256, hash('sha256', $res->getContent()));
        $this->assertSame(1, Document::where('type', 'pdf_signe')->count());
    }

    public function test_le_mail_final_contient_le_pdf_fige(): void
    {
        $c = $this->contratEntierementSigne();
        $doc = Document::where('type', 'pdf_signe')->first();
        Notification::assertSentOnDemand(BienvenueLocataire::class, fn ($n) => $n->contratPdf === $doc->contenu);
    }

    public function test_un_contrat_non_signe_est_servi_comme_projet(): void
    {
        $c = $this->contratSigneParAgence();
        $res = $this->actingAs($this->admin)->get("/api/contrats/{$c->id}/pdf")->assertOk();
        $this->assertStringContainsString('projet', $res->headers->get('Content-Disposition'));
        $this->assertSame(0, Document::where('type', 'pdf_signe')->count());
    }

    public function test_lagence_ne_peut_plus_resigner_un_contrat_complet(): void
    {
        $c = $this->contratEntierementSigne();
        $this->actingAs($this->admin)->postJson("/api/contrats/{$c->id}/signer", ['role' => 'bailleur', 'signature' => self::SIG])
            ->assertStatus(422);
    }

    // ---------- pieces d'identite ----------

    public function test_le_scan_de_la_piece_est_reserve_au_personnel(): void
    {
        $c = $this->contratSigneParAgence();
        $this->actingAs($this->admin)->get("/api/contrats/{$c->id}/documents/piece_recto")
            ->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($c->locataire)->get("/api/contrats/{$c->id}/documents/piece_recto")->assertForbidden();
    }

    // un gros fichier est decoupe en morceaux (limite max_allowed_packet de MySQL) et
    // reconstitue a l'identique
    public function test_un_gros_document_est_decoupe_et_reconstitue_a_lidentique(): void
    {
        $c = $this->contratSigneParAgence();
        $octets = random_bytes(1_500_000);
        $doc = Document::enregistrer($c, 'bail_papier', 'application/pdf', $octets);

        $this->assertGreaterThanOrEqual(4, \App\Models\DocumentMorceau::where('document_id', $doc->id)->count());
        $this->assertSame($octets, $doc->fresh()->octets());
        $this->assertSame(hash('sha256', $octets), $doc->sha256);

        // remplacer le document efface bien l'ancien contenu
        Document::enregistrer($c, 'bail_papier', 'application/pdf', 'nouveau');
        $this->assertSame(1, \App\Models\DocumentMorceau::whereIn('document_id', Document::where('type', 'bail_papier')->pluck('id'))->count());
        $this->assertSame(0, \App\Models\DocumentMorceau::where('document_id', $doc->id)->count());
    }

    public function test_le_contenu_des_documents_nest_jamais_dans_le_json_du_contrat(): void
    {
        $c = $this->contratSigneParAgence();
        $json = $this->actingAs($this->admin)->getJson("/api/contrats/{$c->id}")->assertOk();
        $this->assertSame('piece_recto', $json->json('documents.0.type'));
        $this->assertArrayNotHasKey('contenu', $json->json('documents.0'));
    }

    public function test_supprimer_un_contrat_efface_ses_documents(): void
    {
        $c = $this->contratSigneParAgence();
        \App\Models\CodeSuppression::definir('123456', 'test');
        $this->actingAs($c->locataire)->postJson("/api/contrats/{$c->id}/code-signature")->assertOk();
        $this->assertSame(1, Document::count());
        $this->assertSame(1, CodeSignature::count());

        $this->actingAs($this->admin)->deleteJson("/api/contrats/{$c->id}", ['code_suppression' => '123456'])->assertOk();

        $this->assertNull(Contrat::find($c->id));
        $this->assertSame(0, Document::count(), "les scans de pieces d'identite ne doivent pas rester orphelins");
        $this->assertSame(0, \App\Models\DocumentMorceau::count());
        $this->assertSame(0, CodeSignature::count());
    }

    // ---------- locataire deja en place ----------

    public function test_deja_en_place_bail_papier_vaut_signature(): void
    {
        $res = $this->actingAs($this->admin)->postJson('/api/contrats/deja-present', $this->bail([
            'mode_signature' => 'papier', 'bail_papier' => self::PNG,
        ]))->assertCreated();
        $c = Contrat::findOrFail($res->json('contrat.id'));

        $this->assertTrue($c->est_entierement_signe);
        $this->assertFalse($c->signature_preneur_attendue);
        $this->actingAs($c->locataire)->get("/api/contrats/{$c->id}/pdf")->assertOk()->assertHeader('Content-Type', 'image/png');
        // pas de signature electronique en plus
        $this->actingAs($c->locataire)->postJson("/api/contrats/{$c->id}/code-signature")->assertStatus(422);
        Notification::assertSentOnDemand(BienvenueLocataire::class, fn ($n) => $n->dejaLocataire && ! $n->doitSigner);
    }

    public function test_deja_en_place_papier_exige_le_scan(): void
    {
        $this->actingAs($this->admin)->postJson('/api/contrats/deja-present', $this->bail(['mode_signature' => 'papier']))
            ->assertStatus(422)->assertJsonValidationErrors('bail_papier');
    }

    public function test_deja_en_place_electronique_doit_signer_a_la_premiere_connexion(): void
    {
        SignatureAgence::enregistrer(self::SIG, 'Agence');
        $res = $this->actingAs($this->admin)->postJson('/api/contrats/deja-present', $this->bail(['mode_signature' => 'electronique']))->assertCreated();
        $c = Contrat::findOrFail($res->json('contrat.id'));

        $this->assertTrue($c->signature_preneur_attendue);
        $this->assertSame('signature_par_defaut', $c->preuve_bailleur['methode']);
        Notification::assertSentOnDemand(BienvenueLocataire::class, fn ($n) => $n->doitSigner);

        $this->signerCommePreneur($c->locataire, '/api/contrats', $c->id, self::SIG)->assertOk();
        // il a deja ses identifiants : il recoit son exemplaire signe, pas un 2e "bienvenue"
        Notification::assertSentOnDemand(DocumentSigneLocataire::class);
        Notification::assertSentOnDemandTimes(BienvenueLocataire::class, 1);
    }

    // ---------- avenant de renouvellement ----------

    public function test_renouveler_cree_un_avenant_sans_toucher_au_contrat(): void
    {
        $c = $this->contratEntierementSigne();
        $finAvant = $c->date_fin->toDateString();

        $this->actingAs($this->admin)->putJson("/api/contrats/{$c->id}/renouveler", [
            'date_fin' => now()->addYears(2)->toDateString(), 'montant_loyer' => 175000,
        ])->assertCreated();

        $c->refresh();
        $this->assertSame($finAvant, $c->date_fin->toDateString());
        $this->assertSame('150000.00', $c->montant_loyer);
        $this->assertSame(1, Avenant::where('statut', 'en_attente')->count());
    }

    public function test_lavenant_signe_par_les_deux_est_applique_au_contrat(): void
    {
        $c = $this->contratEntierementSigne();
        $nouvelleFin = now()->addYears(2)->toDateString();
        $a = $this->actingAs($this->admin)->putJson("/api/contrats/{$c->id}/renouveler", [
            'date_fin' => $nouvelleFin, 'montant_loyer' => 175000,
        ])->json();

        $this->actingAs($this->admin)->postJson("/api/avenants/{$a['id']}/signer", ['role' => 'bailleur', 'signature' => self::SIG])->assertOk();
        Notification::assertSentOnDemand(DocumentASigner::class);

        // l'espace du locataire le bloque tant qu'il n'a pas signe
        $this->actingAs($c->locataire)->getJson('/api/locataire/contrat')->assertJsonPath('avenant_a_signer.id', $a['id']);
        $this->actingAs($c->locataire)->getJson("/api/avenants/{$a['id']}/texte")->assertOk()
            ->assertJsonFragment(['avenant_id' => $a['id']]);

        $this->signerCommePreneur($c->locataire, '/api/avenants', $a['id'], self::SIG)->assertOk()->assertJsonPath('statut', 'signe');

        $c->refresh();
        $this->assertSame($nouvelleFin, $c->date_fin->toDateString());
        $this->assertSame('175000.00', $c->montant_loyer);
        $this->assertNotNull(Document::where('documentable_type', Avenant::class)->where('type', 'pdf_signe')->first());
        Notification::assertSentOnDemand(DocumentSigneLocataire::class, fn ($n) => $n->document === 'avenant');
        $this->actingAs($c->locataire)->getJson('/api/locataire/contrat')->assertJsonPath('avenant_a_signer', null);
    }

    public function test_un_seul_avenant_en_attente_et_annulation(): void
    {
        $c = $this->contratEntierementSigne();
        $corps = ['date_fin' => now()->addYears(2)->toDateString()];
        $a = $this->actingAs($this->admin)->putJson("/api/contrats/{$c->id}/renouveler", $corps)->assertCreated()->json();
        $this->actingAs($this->admin)->putJson("/api/contrats/{$c->id}/renouveler", $corps)->assertStatus(422);

        $this->actingAs($this->admin)->postJson("/api/avenants/{$a['id']}/annuler")->assertOk()->assertJsonPath('statut', 'annule');
        $this->actingAs($this->admin)->putJson("/api/contrats/{$c->id}/renouveler", $corps)->assertCreated();
    }

    public function test_impossible_de_renouveler_un_contrat_non_signe(): void
    {
        $c = $this->contratSigneParAgence();
        $this->actingAs($this->admin)->putJson("/api/contrats/{$c->id}/renouveler", ['date_fin' => now()->addYears(2)->toDateString()])
            ->assertStatus(422);
    }

    public function test_un_autre_locataire_ne_peut_pas_lire_lavenant(): void
    {
        $c = $this->contratEntierementSigne();
        $a = $this->actingAs($this->admin)->putJson("/api/contrats/{$c->id}/renouveler", ['date_fin' => now()->addYears(2)->toDateString()])->json();
        $intrus = User::factory()->create(['role' => 'locataire']);
        $this->actingAs($intrus)->getJson("/api/avenants/{$a['id']}/texte")->assertForbidden();
        $this->actingAs($intrus)->postJson("/api/avenants/{$a['id']}/code-signature")->assertForbidden();
    }

    // ---------- signature de l'agence ----------

    public function test_seul_le_super_admin_change_la_signature_de_lagence(): void
    {
        SignatureAgence::enregistrer(self::SIG, 'Patron');
        $agent = User::factory()->create(['role' => 'admin']);
        foreach (['contrats', 'locataires'] as $module) {
            \App\Models\AdminPermission::create(['user_id' => $agent->id, 'module' => $module, 'can_view' => true, 'can_create' => true, 'can_update' => true, 'can_delete' => false]);
        }
        $autre = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAEklEQVR4nGNgYGD4z8DAwMDAAAAOAAEAXDy6YgAAAABJRU5ErkJggg==';

        $this->actingAs($agent)->putJson('/api/signature-agence', ['signature' => $autre])->assertForbidden();
        $this->actingAs($agent)->deleteJson('/api/signature-agence')->assertForbidden();
        $this->assertSame(self::SIG, SignatureAgence::actuelle()->signature);

        // la case "enregistrer par defaut" d'un agent est ignoree
        $id = $this->actingAs($this->admin)->postJson('/api/contrats', $this->bail())->assertCreated()->json('contrat.id');
        Contrat::find($id)->update(['signature_bailleur' => null]);
        $this->actingAs($agent)->postJson("/api/contrats/{$id}/signer", ['role' => 'bailleur', 'signature' => $autre, 'enregistrer_defaut' => true])->assertOk();
        $this->assertSame(self::SIG, SignatureAgence::actuelle()->signature);

        $this->actingAs($this->admin)->putJson('/api/signature-agence', ['signature' => $autre])->assertOk();
        $this->assertSame($autre, SignatureAgence::actuelle()->signature);
    }

    public function test_changer_la_signature_ne_touche_pas_aux_contrats_deja_signes(): void
    {
        $c = $this->contratEntierementSigne();
        $shaAvant = Document::where('type', 'pdf_signe')->first()->sha256;
        $autre = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAEklEQVR4nGNgYGD4z8DAwMDAAAAOAAEAXDy6YgAAAABJRU5ErkJggg==';

        $this->actingAs($this->admin)->putJson('/api/signature-agence', ['signature' => $autre])->assertOk();

        $this->assertSame(self::SIG, $c->fresh()->signature_bailleur);
        $res = $this->actingAs($this->admin)->get("/api/contrats/{$c->id}/pdf")->assertOk();
        $this->assertSame($shaAvant, $res->headers->get('X-Content-SHA256'));
        // le prochain contrat prend la nouvelle signature
        $nouveau = $this->actingAs($this->admin)->postJson('/api/contrats', $this->bail())->assertCreated();
        $this->assertSame($autre, $nouveau->json('contrat.signature_bailleur'));
    }

    // ---------- relances et emails ----------

    public function test_relance_automatique_apres_3_jours_puis_pas_avant_4_jours(): void
    {
        $c = $this->contratSigneParAgence();
        $c->update(['signe_bailleur_le' => now()->subDays(4)]);

        $this->artisan('signatures:relancer')->assertSuccessful();
        Notification::assertSentOnDemandTimes(DocumentASigner::class, 1);
        $this->assertSame(1, $c->fresh()->relances_signature);

        $this->artisan('signatures:relancer')->assertSuccessful();
        Notification::assertSentOnDemandTimes(DocumentASigner::class, 1);
    }

    public function test_pas_de_relance_si_deja_signe(): void
    {
        $c = $this->contratEntierementSigne();
        $c->update(['signe_bailleur_le' => now()->subDays(10)]);
        $this->artisan('signatures:relancer')->assertSuccessful();
        Notification::assertSentOnDemandTimes(DocumentASigner::class, 0);
    }

    public function test_linvitation_nenvoie_jamais_un_mot_de_passe_invente(): void
    {
        $c = $this->contratSigneParAgence();
        $c->update(['mot_de_passe_initial' => null]);
        $this->actingAs($this->admin)->postJson("/api/contrats/{$c->id}/envoyer-invitation-signature")->assertOk();

        Notification::assertSentOnDemand(InvitationSignatureLocataire::class, fn ($n) => $n->motDePasse === null);
        $this->assertNotNull($c->fresh()->email_invitation_envoye_le, "la date d'envoi doit etre enregistree");
    }

    public function test_reinitialiser_lacces_efface_lancien_mot_de_passe_provisoire(): void
    {
        $c = $this->contratSigneParAgence();
        $this->assertNotNull($c->mot_de_passe_initial);
        $this->actingAs($this->admin)->postJson("/api/contrats/{$c->id}/reinitialiser-acces")->assertOk();
        $this->assertNull($c->fresh()->mot_de_passe_initial);
    }

    public function test_reinitialiser_lacces_refuse_un_email_deja_utilise(): void
    {
        $c = $this->contratSigneParAgence();
        $this->actingAs($this->admin)->postJson('/api/contrats', $this->bail(['preneur_email' => 'pris@example.com']))->assertCreated();
        $this->actingAs($this->admin)->postJson("/api/contrats/{$c->id}/reinitialiser-acces", ['nouvel_email_contact' => 'PRIS@example.com'])
            ->assertStatus(422);
    }
}
