<?php

namespace Tests\Feature;

use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression pour la faille IDOR reelle : n'importe quel utilisateur
 * connecte pouvait voir le recu de n'importe quel autre locataire en
 * changeant juste l'id dans l'URL.
 */
class PaiementIdorTest extends TestCase
{
    use RefreshDatabase;

    private function paiementPour(User $locataire): Paiement
    {
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logement = Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 100000, 'statut' => 'loue',
        ]);
        $contrat = Contrat::create([
            'logement_id' => $logement->id, 'user_id' => $locataire->id,
            'date_debut' => now()->subMonth(), 'date_fin' => now()->addYear(),
            'montant_loyer' => 100000, 'caution' => 0, 'statut' => 'actif',
        ]);

        return Paiement::create([
            'contrat_id' => $contrat->id, 'periode' => now()->format('Y-m'),
            'montant' => 100000, 'mode_paiement' => 'especes', 'statut' => 'paye',
        ]);
    }

    public function test_un_locataire_ne_peut_pas_voir_le_recu_dun_autre(): void
    {
        $victime = User::factory()->create(['role' => 'locataire']);
        $attaquant = User::factory()->create(['role' => 'locataire']);
        $paiement = $this->paiementPour($victime);

        $res = $this->actingAs($attaquant)->getJson('/api/paiements/' . $paiement->id . '/recu');

        $res->assertForbidden();
    }

    public function test_un_locataire_peut_voir_son_propre_recu(): void
    {
        $locataire = User::factory()->create(['role' => 'locataire']);
        $paiement = $this->paiementPour($locataire);

        $res = $this->actingAs($locataire)->getJson('/api/paiements/' . $paiement->id . '/recu');

        $res->assertOk();
    }

    public function test_un_admin_peut_voir_le_recu_de_nimporte_quel_locataire(): void
    {
        $locataire = User::factory()->create(['role' => 'locataire']);
        $admin = User::factory()->create(['role' => 'admin']);
        $paiement = $this->paiementPour($locataire);

        $res = $this->actingAs($admin)->getJson('/api/paiements/' . $paiement->id . '/recu');

        $res->assertOk();
    }
}
