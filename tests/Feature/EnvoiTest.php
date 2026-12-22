<?php

namespace Tests\Feature;

use App\Models\Envoi;
use App\Models\Immeuble;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnvoiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_saisit_un_envoi_avec_maison_categorie_et_date(): void
    {
        $im = Immeuble::create(['nom' => 'Médina', 'ville' => 'Dakar']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->postJson('/api/envois', [
            'beneficiaire' => '  Moussa   Fall ', 'montant' => 50000, 'motif' => 'Achat ciment',
            'categorie' => 'achat', 'immeuble_id' => $im->id, 'date_envoi' => '2026-12-03',
        ])->assertCreated()->assertJsonPath('immeuble.nom', 'Médina')->assertJsonPath('beneficiaire', 'Moussa Fall');

        // sans date ni categorie : aujourd'hui, remise d'argent
        $e = $this->actingAs($admin)->postJson('/api/envois', ['beneficiaire' => 'Awa', 'montant' => 10000])->assertCreated()->json();
        $this->assertSame('remise', $e['categorie']);
        $this->assertSame(now()->timezone('Africa/Dakar')->toDateString(), $e['date_envoi']);
    }

    public function test_filtres_par_mois_annee_et_maison(): void
    {
        $im = Immeuble::create(['nom' => 'Médina', 'ville' => 'Dakar']);
        $a = User::factory()->create(['role' => 'admin']);
        Envoi::create(['beneficiaire' => 'A', 'montant' => 1000, 'date_envoi' => '2026-11-05', 'immeuble_id' => $im->id, 'agent_id' => $a->id]);
        Envoi::create(['beneficiaire' => 'B', 'montant' => 2000, 'date_envoi' => '2026-12-05', 'immeuble_id' => $im->id, 'agent_id' => $a->id]);
        Envoi::create(['beneficiaire' => 'C', 'montant' => 4000, 'date_envoi' => '2026-12-06', 'agent_id' => $a->id]);

        $sa = User::factory()->create(['role' => 'super_admin']);
        $this->assertCount(2, $this->actingAs($sa)->getJson('/api/envois?periode=2026-12')->json());
        $this->assertCount(3, $this->actingAs($sa)->getJson('/api/envois?periode=2026')->json());
        $this->assertCount(2, $this->actingAs($sa)->getJson('/api/envois?periode=2026&immeuble_id=' . $im->id)->json());
        $this->assertSame('C', $this->actingAs($sa)->getJson('/api/envois?immeuble_id=0')->json()[0]['beneficiaire']);
    }

    public function test_refus_montant_nul_date_future_et_suppression_par_un_autre(): void
    {
        $a = User::factory()->create(['role' => 'admin']);
        $b = User::factory()->create(['role' => 'admin']);
        $this->actingAs($a)->postJson('/api/envois', ['beneficiaire' => 'X', 'montant' => 0])->assertUnprocessable();
        $this->actingAs($a)->postJson('/api/envois', ['beneficiaire' => 'X', 'montant' => 5, 'date_envoi' => now()->addDays(2)->toDateString()])->assertUnprocessable();
        $this->actingAs($a)->postJson('/api/envois', ['beneficiaire' => 'X', 'montant' => 5, 'categorie' => 'nimporte'])->assertUnprocessable();

        $e = $this->actingAs($a)->postJson('/api/envois', ['beneficiaire' => 'X', 'montant' => 5])->json();
        $this->actingAs($b)->deleteJson("/api/envois/{$e['id']}")->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->postJson('/api/envois', ['beneficiaire' => 'X', 'montant' => 5])->assertForbidden();
        $this->actingAs($a)->deleteJson("/api/envois/{$e['id']}")->assertOk();
    }
}
