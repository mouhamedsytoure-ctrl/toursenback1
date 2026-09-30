<?php

namespace Tests\Feature;

use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\User;
use App\Notifications\BienvenueLocataire;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ContratSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const FAUSSE_SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private function creerContrat(): Contrat
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logement = Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 150000, 'statut' => 'disponible',
        ]);

        Notification::fake();
        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Diallo',
            'preneur_prenom' => 'Awa',
            'preneur_email' => 'awa.diallo@example.com',
            'logement_id' => $logement->id,
            'date_debut' => now()->toDateString(),
            'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 150000,
        ])->assertCreated();

        return Contrat::findOrFail($res->json('contrat.id'));
    }

    public function test_le_bailleur_signe_seul_ne_declenche_pas_lenvoi_du_mail(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::where('role', 'super_admin')->first();

        Notification::fake();
        $res = $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'bailleur',
            'signature' => self::FAUSSE_SIGNATURE,
        ]);

        $res->assertOk();
        $this->assertNotNull($res->json('signature_bailleur'));
        $this->assertNotNull($res->json('signe_bailleur_le'));
        $this->assertFalse($res->json('est_entierement_signe'));
        $this->assertFalse($res->json('email_envoye'));

        Notification::assertNothingSent();
    }

    public function test_le_mail_de_bienvenue_part_une_seule_fois_quand_les_deux_ont_signe(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::where('role', 'super_admin')->first();
        $locataire = $contrat->locataire()->first();

        Notification::fake();
        $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'bailleur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();
        Notification::assertNothingSent();

        $res1 = $this->actingAs($locataire)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'preneur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();
        $this->assertTrue($res1->json('email_envoye'));

        // re-signer (correction) ne doit pas renvoyer un deuxieme mail
        $this->actingAs($locataire)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'preneur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();

        Notification::assertSentOnDemandTimes(BienvenueLocataire::class, 1);
    }

    public function test_le_preneur_ne_peut_pas_signer_avant_le_bailleur(): void
    {
        $contrat = $this->creerContrat();
        $locataire = $contrat->locataire()->first() ?? User::factory()->create(['role' => 'locataire']);
        $contrat->update(['user_id' => $locataire->id]);

        $res = $this->actingAs($locataire)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'preneur',
            'signature' => self::FAUSSE_SIGNATURE,
        ]);

        $res->assertStatus(422);
    }

    public function test_le_preneur_signe_apres_le_bailleur_et_le_contrat_devient_entierement_signe(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::where('role', 'super_admin')->first();
        $locataire = $contrat->locataire()->first();

        $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'bailleur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();

        $res = $this->actingAs($locataire)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'preneur', 'signature' => self::FAUSSE_SIGNATURE,
        ]);

        $res->assertOk();
        $this->assertTrue($res->json('est_entierement_signe'));
        $this->assertTrue($res->json('email_envoye'));
    }

    public function test_le_personnel_peut_recueillir_la_signature_du_preneur_sur_place(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::where('role', 'super_admin')->first();

        Notification::fake();
        $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'bailleur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();

        // le meme membre du personnel recueille aussi la signature du locataire, present sur place
        $res = $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'preneur', 'signature' => self::FAUSSE_SIGNATURE,
        ]);

        $res->assertOk();
        $this->assertTrue($res->json('est_entierement_signe'));
        $this->assertTrue($res->json('email_envoye'));
    }

    public function test_lagence_recoit_une_copie_du_contrat_une_fois_entierement_signe(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::where('role', 'super_admin')->first();
        $locataire = $contrat->locataire()->first();

        Notification::fake();
        $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'bailleur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();
        $this->actingAs($locataire)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'preneur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();

        Notification::assertSentOnDemand(\App\Notifications\ContratSigneCopieAgence::class);
    }

    public function test_un_locataire_ne_peut_pas_signer_le_contrat_dun_autre(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::where('role', 'super_admin')->first();
        $autreLocataire = User::factory()->create(['role' => 'locataire']);

        $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'bailleur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();

        $res = $this->actingAs($autreLocataire)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'preneur', 'signature' => self::FAUSSE_SIGNATURE,
        ]);

        $res->assertForbidden();
    }

    public function test_invitation_a_signer_envoyee_si_bailleur_signe_et_preneur_absent(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::where('role', 'super_admin')->first();

        Notification::fake();
        $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'bailleur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();

        $res = $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/envoyer-invitation-signature");

        $res->assertOk();
        $this->assertTrue($res->json('email_envoye'));
        Notification::assertSentOnDemand(\App\Notifications\InvitationSignatureLocataire::class);
        Notification::assertSentOnDemandTimes(BienvenueLocataire::class, 0);
    }

    public function test_invitation_a_signer_refusee_si_lagence_na_pas_encore_signe(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::where('role', 'super_admin')->first();

        $res = $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/envoyer-invitation-signature");

        $res->assertStatus(422);
    }

    public function test_invitation_a_signer_refusee_si_le_locataire_a_deja_signe(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::where('role', 'super_admin')->first();
        $locataire = $contrat->locataire()->first();

        $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'bailleur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();
        $this->actingAs($locataire)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'preneur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();

        $res = $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/envoyer-invitation-signature");

        $res->assertStatus(422);
    }

    public function test_une_signature_qui_nest_pas_une_image_png_base64_est_rejetee(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::where('role', 'super_admin')->first();

        $res = $this->actingAs($admin)->postJson("/api/contrats/{$contrat->id}/signer", [
            'role' => 'bailleur',
            'signature' => '<script>alert(1)</script>',
        ]);

        $res->assertStatus(422);
    }
}
