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

class SignatureAgenceTest extends TestCase
{
    use RefreshDatabase;

    private const FAUSSE_SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private function logement(): Logement
    {
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        return Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 150000, 'statut' => 'disponible',
        ]);
    }

    public function test_signer_avec_enregistrer_defaut_cree_la_signature_dagence(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        Notification::fake();
        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Diallo', 'preneur_email' => 'a@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ])->assertCreated();

        $this->actingAs($admin)->postJson("/api/contrats/{$res->json('contrat.id')}/signer", [
            'role' => 'bailleur', 'signature' => self::FAUSSE_SIGNATURE, 'enregistrer_defaut' => true,
        ])->assertOk();

        $sig = $this->actingAs($admin)->getJson('/api/signature-agence');
        $sig->assertOk();
        $this->assertSame(self::FAUSSE_SIGNATURE, $sig->json('signature'));
    }

    public function test_un_nouveau_contrat_est_signe_cote_bailleur_automatiquement_si_une_signature_dagence_existe(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->putJson('/api/signature-agence', ['signature' => self::FAUSSE_SIGNATURE])->assertOk();

        Notification::fake();
        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Ndiaye', 'preneur_email' => 'b@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]);

        $res->assertCreated();
        // signe cote bailleur des la creation, mais le mail attend la signature du preneur
        $this->assertFalse($res->json('email_envoye'));
        $this->assertNotNull($res->json('contrat.signature_bailleur'));
        Notification::assertNothingSent();

        $locataire = Contrat::findOrFail($res->json('contrat.id'))->locataire()->first();
        $suite = $this->actingAs($locataire)->postJson("/api/contrats/{$res->json('contrat.id')}/signer", [
            'role' => 'preneur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();

        $this->assertTrue($suite->json('email_envoye'));
        Notification::assertSentOnDemand(BienvenueLocataire::class);
    }

    // regression : un contratPdf en binaire brut sur une notification ShouldQueue fait
    // planter le JSON encode du job (jobs.payload) avec "Malformed UTF-8 characters" des
    // que la queue passe par une vraie serialisation (connexion "database", pas "sync").
    // Notification::fake() ne l'aurait jamais detecte, d'ou ce test en reel sur la queue.
    public function test_le_pdf_du_contrat_survit_a_la_vraie_serialisation_de_la_queue(): void
    {
        config(['queue.default' => 'database']);

        $admin = User::where('role', 'super_admin')->first() ?? User::factory()->create(['role' => 'super_admin']);
        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Sarr', 'preneur_email' => 'sarr@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ])->assertCreated();
        $contratId = $res->json('contrat.id');
        $locataire = Contrat::find($contratId)->locataire()->first();

        $this->actingAs($admin)->postJson("/api/contrats/{$contratId}/signer", [
            'role' => 'bailleur', 'signature' => self::FAUSSE_SIGNATURE,
        ])->assertOk();

        $suite = $this->actingAs($locataire)->postJson("/api/contrats/{$contratId}/signer", [
            'role' => 'preneur', 'signature' => self::FAUSSE_SIGNATURE,
        ]);

        $suite->assertOk();
        $this->assertTrue($suite->json('email_envoye'));
        $this->assertDatabaseCount('jobs', 2); // BienvenueLocataire + ContratSigneCopieAgence
    }

    public function test_sans_signature_dagence_le_contrat_nest_pas_signe_a_la_creation(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        Notification::fake();
        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Fall', 'preneur_email' => 'c@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]);

        $res->assertCreated();
        $this->assertFalse($res->json('email_envoye'));
        $this->assertNull($res->json('contrat.signature_bailleur'));
    }
}
