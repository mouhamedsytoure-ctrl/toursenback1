<?php

namespace Tests\Feature;

use App\Models\CodeSuppression;
use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ContratDestroyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CodeSuppression::definir('123456', 'test');
    }

    private function creerContrat(): Contrat
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logement = Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 150000, 'statut' => 'disponible',
        ]);

        Notification::fake();
        $res = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Test', 'preneur_prenom' => 'Suppression',
            'preneur_email' => 'test.suppression@example.com',
            'logement_id' => $logement->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 150000,
        ]))->assertCreated();

        return Contrat::findOrFail($res->json('contrat.id'));
    }

    public function test_un_super_admin_peut_supprimer_un_contrat_sans_paiement(): void
    {
        $contrat = $this->creerContrat();
        $userId = $contrat->user_id;
        $logementId = $contrat->logement_id;
        $superAdmin = User::factory()->create(['role' => 'super_admin']);

        $res = $this->actingAs($superAdmin)->deleteJson("/api/contrats/{$contrat->id}", ['code_suppression' => '123456']);

        $res->assertOk();
        $this->assertDatabaseMissing('contrats', ['id' => $contrat->id]);
        $this->assertDatabaseMissing('users', ['id' => $userId]);
        $this->assertDatabaseHas('logements', ['id' => $logementId, 'statut' => 'disponible']);
    }

    public function test_un_admin_normal_ne_peut_pas_supprimer_un_contrat(): void
    {
        $contrat = $this->creerContrat();
        $admin = User::factory()->create(['role' => 'admin']);

        $res = $this->actingAs($admin)->deleteJson("/api/contrats/{$contrat->id}", ['code_suppression' => '123456']);

        $res->assertForbidden();
        $this->assertDatabaseHas('contrats', ['id' => $contrat->id]);
    }

    public function test_un_contrat_avec_paiements_ne_peut_pas_etre_supprime(): void
    {
        $contrat = $this->creerContrat();
        Paiement::create([
            'contrat_id' => $contrat->id, 'periode' => now()->format('Y-m'),
            'montant' => 150000, 'mode_paiement' => 'especes', 'statut' => 'paye',
        ]);
        $superAdmin = User::factory()->create(['role' => 'super_admin']);

        $res = $this->actingAs($superAdmin)->deleteJson("/api/contrats/{$contrat->id}", ['code_suppression' => '123456']);

        $res->assertStatus(422);
        $this->assertDatabaseHas('contrats', ['id' => $contrat->id]);
    }

    public function test_avec_paiements_force_supprime_quand_meme(): void
    {
        $contrat = $this->creerContrat();
        $paiement = Paiement::create([
            'contrat_id' => $contrat->id, 'periode' => now()->format('Y-m'),
            'montant' => 150000, 'mode_paiement' => 'especes', 'statut' => 'paye',
        ]);
        $superAdmin = User::factory()->create(['role' => 'super_admin']);

        $res = $this->actingAs($superAdmin)->deleteJson("/api/contrats/{$contrat->id}", [
            'avec_paiements' => true, 'code_suppression' => '123456',
        ]);

        $res->assertOk();
        $this->assertDatabaseMissing('contrats', ['id' => $contrat->id]);
        $this->assertDatabaseMissing('paiements', ['id' => $paiement->id]);
    }

    public function test_un_code_de_suppression_incorrect_bloque_la_suppression(): void
    {
        $contrat = $this->creerContrat();
        $superAdmin = User::factory()->create(['role' => 'super_admin']);

        $res = $this->actingAs($superAdmin)->deleteJson("/api/contrats/{$contrat->id}", ['code_suppression' => 'mauvais']);

        $res->assertForbidden();
        $this->assertDatabaseHas('contrats', ['id' => $contrat->id]);
    }
}
