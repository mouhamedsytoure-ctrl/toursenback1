<?php

namespace Tests\Feature;

use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ContratStoreTest extends TestCase
{
    use RefreshDatabase;

    private function logementDisponible(): Logement
    {
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);

        return Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A1', 'etage' => 0,
            'type' => 'appartement', 'loyer' => 150000, 'statut' => 'disponible',
        ]);
    }

    public function test_creer_un_contrat_cree_le_compte_et_passe_le_logement_en_loue(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $logement = $this->logementDisponible();

        $res = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Diallo',
            'preneur_prenom' => 'Awa',
            'preneur_email' => 'awa.diallo@example.com',
            'logement_id' => $logement->id,
            'date_debut' => now()->toDateString(),
            'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 150000,
        ]));

        $res->assertCreated();
        $this->assertDatabaseHas('logements', ['id' => $logement->id, 'statut' => 'loue']);
        $this->assertDatabaseHas('users', ['role' => 'locataire']);
        // mot de passe provisoire aleatoire (plus jamais le "passer" commun a tous)
        $mdp = $res->json('mot_de_passe');
        $this->assertMatchesRegularExpression('/^[a-z2-9]{5}-[a-z2-9]{5}$/', $mdp);
        $this->assertNotSame('passer', $mdp);
        $locataire = User::where('email', $res->json('email_connexion'))->firstOrFail();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($mdp, $locataire->password));
    }

    public function test_deux_locataires_du_meme_nom_ont_des_identifiants_de_connexion_differents(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $im = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        $logA = Logement::create(['immeuble_id' => $im->id, 'reference' => 'A1', 'etage' => 0, 'type' => 'appartement', 'loyer' => 100000, 'statut' => 'disponible']);
        $logB = Logement::create(['immeuble_id' => $im->id, 'reference' => 'A2', 'etage' => 0, 'type' => 'appartement', 'loyer' => 100000, 'statut' => 'disponible']);

        $base = [
            'preneur_nom' => 'Ndiaye', 'preneur_prenom' => 'Fatou', 'preneur_email' => 'fatou1@example.com',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(), 'montant_loyer' => 100000,
        ];
        // deux vraies homonymes : nees des annees differentes, sinon c'est un doublon
        $r1 = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([...$base, 'preneur_date_naissance' => '1990-05-05', 'logement_id' => $logA->id]))->assertCreated();
        $r2 = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            ...$base, 'preneur_date_naissance' => '1985-05-05', 'preneur_email' => 'fatou2@example.com', 'logement_id' => $logB->id,
        ]))->assertCreated();

        $this->assertNotSame($r1->json('email_connexion'), $r2->json('email_connexion'));
    }

    public function test_un_locataire_ne_peut_pas_creer_de_contrat(): void
    {
        $locataire = User::factory()->create(['role' => 'locataire']);
        $logement = $this->logementDisponible();

        $res = $this->actingAs($locataire)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Diallo', 'preneur_email' => 'x@example.com',
            'logement_id' => $logement->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]));

        $res->assertForbidden();
    }
}
