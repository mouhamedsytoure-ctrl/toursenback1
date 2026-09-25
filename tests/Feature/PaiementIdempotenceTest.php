<?php

namespace Tests\Feature;

use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PaiementIdempotenceTest extends TestCase
{
    use RefreshDatabase;

    private function adminEtContrat(): array
    {
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logement = Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 100000, 'statut' => 'loue',
        ]);
        $locataire = User::factory()->create(['role' => 'locataire']);
        $contrat = Contrat::create([
            'logement_id' => $logement->id, 'user_id' => $locataire->id,
            'date_debut' => now()->subMonth(), 'date_fin' => now()->addYear(),
            'montant_loyer' => 100000, 'caution' => 0, 'statut' => 'actif',
        ]);
        $admin = User::factory()->create(['role' => 'super_admin']);

        return [$admin, $contrat];
    }

    public function test_confirmer_deux_fois_le_meme_mois_ne_cree_pas_deux_paiements(): void
    {
        Notification::fake();
        [$admin, $contrat] = $this->adminEtContrat();
        $periode = now()->format('Y-m');

        $body = ['contrat_id' => $contrat->id, 'periode' => $periode, 'montant' => 100000, 'mode_paiement' => 'especes'];
        $this->actingAs($admin)->postJson('/api/paiements', $body)->assertCreated();
        $this->actingAs($admin)->postJson('/api/paiements', $body)->assertCreated();

        $this->assertSame(1, Paiement::where('contrat_id', $contrat->id)->where('periode', $periode)->count());
    }

    public function test_reconfirmer_apres_annulation_remplace_au_lieu_de_dupliquer(): void
    {
        Notification::fake();
        [$admin, $contrat] = $this->adminEtContrat();
        $periode = now()->format('Y-m');

        $body = ['contrat_id' => $contrat->id, 'periode' => $periode, 'montant' => 100000, 'mode_paiement' => 'especes'];
        $create = $this->actingAs($admin)->postJson('/api/paiements', $body)->assertCreated();
        $paiementId = $create->json('id');

        $this->actingAs($admin)->postJson("/api/paiements/{$paiementId}/annuler", ['motif' => 'Erreur de saisie'])
            ->assertOk();
        $this->assertDatabaseHas('paiements', ['id' => $paiementId, 'statut' => 'annule']);

        $this->actingAs($admin)->postJson('/api/paiements', $body)->assertCreated();

        $this->assertSame(1, Paiement::where('contrat_id', $contrat->id)->where('periode', $periode)->count());
        $this->assertDatabaseHas('paiements', ['contrat_id' => $contrat->id, 'periode' => $periode, 'statut' => 'paye', 'motif_annulation' => null]);
    }

    public function test_annulation_refuse_un_motif_trop_court(): void
    {
        Notification::fake();
        [$admin, $contrat] = $this->adminEtContrat();
        $periode = now()->format('Y-m');

        $create = $this->actingAs($admin)->postJson('/api/paiements', [
            'contrat_id' => $contrat->id, 'periode' => $periode, 'montant' => 100000, 'mode_paiement' => 'especes',
        ])->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/paiements/' . $create->json('id') . '/annuler', ['motif' => 'ab']);

        $res->assertStatus(422);
    }

    public function test_annulation_ne_supprime_jamais_la_ligne(): void
    {
        Notification::fake();
        [$admin, $contrat] = $this->adminEtContrat();
        $periode = now()->format('Y-m');

        $create = $this->actingAs($admin)->postJson('/api/paiements', [
            'contrat_id' => $contrat->id, 'periode' => $periode, 'montant' => 100000, 'mode_paiement' => 'especes',
        ])->assertCreated();
        $id = $create->json('id');

        $this->actingAs($admin)->postJson("/api/paiements/{$id}/annuler", ['motif' => 'Mauvaise personne'])->assertOk();

        $this->assertDatabaseCount('paiements', 1);
        $this->assertDatabaseHas('paiements', ['id' => $id, 'statut' => 'annule', 'motif_annulation' => 'Mauvaise personne']);
    }
}
