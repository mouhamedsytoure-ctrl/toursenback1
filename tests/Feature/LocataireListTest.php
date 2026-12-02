<?php

namespace Tests\Feature;

use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LocataireListTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_locataire_dont_le_seul_contrat_est_archive_napparait_plus_dans_la_liste(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logement = Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 150000, 'statut' => 'disponible',
        ]);

        Notification::fake();
        $res = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Test', 'preneur_prenom' => 'Archive',
            'preneur_email' => 'test.archive@example.com',
            'logement_id' => $logement->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 150000,
        ]))->assertCreated();
        $contratId = $res->json('contrat.id');

        $avant = $this->actingAs($admin)->getJson('/api/locataires');
        $this->assertTrue(collect($avant->json())->contains(fn ($l) => $l['name'] === 'Archive Test'));

        $this->actingAs($admin)->putJson("/api/contrats/{$contratId}/archiver")->assertOk();

        $apres = $this->actingAs($admin)->getJson('/api/locataires');
        $this->assertFalse(collect($apres->json())->contains(fn ($l) => $l['name'] === 'Archive Test'));
    }
}
