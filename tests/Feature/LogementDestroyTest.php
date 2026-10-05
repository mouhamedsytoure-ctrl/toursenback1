<?php

namespace Tests\Feature;

use App\Models\CodeSuppression;
use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LogementDestroyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CodeSuppression::definir('123456', 'test');
    }

    public function test_un_logement_sans_historique_peut_etre_supprime(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logement = Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 100000, 'statut' => 'disponible',
        ]);

        $res = $this->actingAs($admin)->deleteJson("/api/logements/{$logement->id}", ['code_suppression' => '123456']);

        $res->assertOk();
        $this->assertDatabaseMissing('logements', ['id' => $logement->id]);
    }

    public function test_un_logement_avec_un_contrat_meme_resilie_ne_peut_pas_etre_supprime(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logement = Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 100000, 'statut' => 'disponible',
        ]);
        $locataire = User::factory()->create(['role' => 'locataire']);
        Contrat::create([
            'logement_id' => $logement->id, 'user_id' => $locataire->id,
            'date_debut' => now()->subYear(), 'date_fin' => now()->subMonth(),
            'montant_loyer' => 100000, 'caution' => 0, 'statut' => 'resilie',
        ]);

        $res = $this->actingAs($admin)->deleteJson("/api/logements/{$logement->id}", ['code_suppression' => '123456']);

        $res->assertStatus(422);
        $this->assertDatabaseHas('logements', ['id' => $logement->id]);
    }

    public function test_un_code_de_suppression_incorrect_bloque_la_suppression(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logement = Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 100000, 'statut' => 'disponible',
        ]);

        $res = $this->actingAs($admin)->deleteJson("/api/logements/{$logement->id}", ['code_suppression' => '000000']);

        $res->assertForbidden();
        $this->assertDatabaseHas('logements', ['id' => $logement->id]);
    }
}
