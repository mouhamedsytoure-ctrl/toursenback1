<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Regression pour le bug reel : les admins etaient crees avec un droit sur
 * le module "paiements", alors que PaiementController verifie "loyers".
 * Resultat : plus aucun admin ne pouvait jamais confirmer un paiement.
 */
class PermissionsPaiementTest extends TestCase
{
    use RefreshDatabase;

    private function contratDeTest(): Contrat
    {
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logement = Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 100000, 'statut' => 'loue',
        ]);
        $locataire = User::factory()->create(['role' => 'locataire', 'is_active' => true]);

        return Contrat::create([
            'logement_id' => $logement->id, 'user_id' => $locataire->id,
            'date_debut' => now()->subMonth(), 'date_fin' => now()->addYear(),
            'montant_loyer' => 100000, 'caution' => 0, 'statut' => 'actif',
        ]);
    }

    public function test_admin_avec_permission_par_defaut_peut_confirmer_un_paiement(): void
    {
        Notification::fake();
        $contrat = $this->contratDeTest();

        // meme mecanique que AdminController::store() sans permissions envoyees :
        // tous les modules, dont "loyers"
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        AdminPermission::create(['user_id' => $admin->id, 'module' => 'loyers', 'can_view' => true, 'can_create' => true, 'can_update' => true, 'can_delete' => true]);

        $res = $this->actingAs($admin)->postJson('/api/paiements', [
            'contrat_id' => $contrat->id,
            'periode' => now()->format('Y-m'),
            'montant' => 100000,
            'mode_paiement' => 'especes',
        ]);

        $res->assertCreated();
        $this->assertDatabaseHas('paiements', ['contrat_id' => $contrat->id, 'statut' => 'paye']);
    }

    public function test_admin_avec_seulement_la_permission_paiements_ne_peut_pas_confirmer(): void
    {
        // reproduit exactement le bug historique : le module s'appelle
        // "paiements" en base au lieu de "loyers"
        $contrat = $this->contratDeTest();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        AdminPermission::create(['user_id' => $admin->id, 'module' => 'paiements', 'can_view' => true, 'can_create' => true, 'can_update' => true, 'can_delete' => true]);

        $res = $this->actingAs($admin)->postJson('/api/paiements', [
            'contrat_id' => $contrat->id,
            'periode' => now()->format('Y-m'),
            'montant' => 100000,
            'mode_paiement' => 'especes',
        ]);

        $res->assertForbidden();
    }

    public function test_admin_sans_aucune_permission_est_bloque(): void
    {
        $contrat = $this->contratDeTest();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $res = $this->actingAs($admin)->postJson('/api/paiements', [
            'contrat_id' => $contrat->id,
            'periode' => now()->format('Y-m'),
            'montant' => 100000,
            'mode_paiement' => 'especes',
        ]);

        $res->assertForbidden();
    }

    public function test_super_admin_passe_toujours_meme_sans_ligne_de_permission(): void
    {
        Notification::fake();
        $contrat = $this->contratDeTest();
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $res = $this->actingAs($superAdmin)->postJson('/api/paiements', [
            'contrat_id' => $contrat->id,
            'periode' => now()->format('Y-m'),
            'montant' => 100000,
            'mode_paiement' => 'especes',
        ]);

        $res->assertCreated();
    }

    public function test_creer_un_admin_sans_permissions_explicites_lui_donne_bien_le_module_loyers(): void
    {
        // regression directe sur AdminController::MODULES : si jamais "loyers"
        // redevient "paiements" par erreur, ce test casse immediatement
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $res = $this->actingAs($superAdmin)->postJson('/api/admins', [
            'name' => 'Nouveau Secretaire',
            'email' => 'secretaire@example.com',
            'password' => 'password123',
        ]);

        $res->assertCreated();
        $adminId = $res->json('id');
        $this->assertDatabaseHas('admin_permissions', [
            'user_id' => $adminId, 'module' => 'loyers', 'can_create' => true,
        ]);
    }
}
