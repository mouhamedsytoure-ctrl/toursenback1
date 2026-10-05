<?php

namespace Tests\Feature;

use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaiementRecuQueueTest extends TestCase
{
    use RefreshDatabase;

    // regression : meme bug que pour le contrat (voir SignatureAgenceTest) — le PDF du
    // recu etait stocke en binaire brut sur une notification ShouldQueue, ce qui fait
    // planter le JSON encode du job des que la queue passe par une vraie serialisation
    // (connexion "database"). Notification::fake() ne l'aurait jamais detecte.
    public function test_le_pdf_du_recu_survit_a_la_vraie_serialisation_de_la_queue(): void
    {
        config(['queue.default' => 'database']);

        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logement = Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 100000, 'statut' => 'loue',
        ]);
        $locataire = User::factory()->create(['role' => 'locataire']);
        $contrat = Contrat::create([
            'logement_id' => $logement->id, 'user_id' => $locataire->id,
            'preneur_nom' => 'Diop', 'preneur_email' => 'diop@example.com',
            'date_debut' => now()->subMonth(), 'date_fin' => now()->addYear(),
            'montant_loyer' => 100000, 'caution' => 0, 'statut' => 'actif',
        ]);
        $admin = User::factory()->create(['role' => 'super_admin']);

        $res = $this->actingAs($admin)->postJson('/api/paiements', [
            'contrat_id' => $contrat->id, 'periode' => now()->format('Y-m'),
            'montant' => 100000, 'mode_paiement' => 'especes',
        ]);

        $res->assertCreated();
        $this->assertDatabaseCount('jobs', 1);
    }
}
