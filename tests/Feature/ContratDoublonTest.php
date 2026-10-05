<?php

namespace Tests\Feature;

use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ContratDoublonTest extends TestCase
{
    use RefreshDatabase;

    private function logement(): Logement
    {
        $immeuble = Immeuble::create(['nom' => 'Test Immeuble', 'ville' => 'Dakar']);
        return Logement::create([
            'immeuble_id' => $immeuble->id, 'reference' => 'A' . uniqid(), 'etage' => 0,
            'type' => 'appartement', 'loyer' => 150000, 'statut' => 'disponible',
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin']);
    }

    public function test_meme_numero_de_piece_est_refuse(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Diallo', 'preneur_email' => 'a1@example.com',
            'preneur_piece_numero' => 'CNI-12345',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ])->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Sow', 'preneur_email' => 'a2@example.com',
            'preneur_piece_numero' => 'cni-12345', // casse differente, doit quand meme matcher
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]);

        $res->assertStatus(422);
    }

    public function test_meme_email_de_contact_est_refuse(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Diallo', 'preneur_email' => 'meme@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ])->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Sow', 'preneur_email' => 'MEME@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]);

        $res->assertStatus(422);
    }

    public function test_meme_nom_prenom_et_annee_de_naissance_est_refuse(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Ndiaye', 'preneur_prenom' => 'Fatou',
            'preneur_date_naissance' => '1995-03-10',
            'preneur_email' => 'fatou1@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ])->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'NDIAYE', 'preneur_prenom' => 'fatou',
            'preneur_date_naissance' => '1995-11-02', // meme annee, jour/mois differents
            'preneur_email' => 'fatou2@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]);

        $res->assertStatus(422);
    }

    public function test_meme_nom_prenom_mais_annees_de_naissance_differentes_est_accepte(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Ndiaye', 'preneur_prenom' => 'Fatou',
            'preneur_date_naissance' => '1995-03-10',
            'preneur_email' => 'fatou1@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ])->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Ndiaye', 'preneur_prenom' => 'Fatou',
            'preneur_date_naissance' => '1988-01-01', // homonyme reel, annee differente
            'preneur_email' => 'fatou2@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]);

        $res->assertCreated();
    }

    public function test_meme_nom_prenom_sans_aucune_date_de_naissance_est_accepte(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Ndiaye', 'preneur_prenom' => 'Fatou',
            'preneur_email' => 'fatou1@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ])->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Ndiaye', 'preneur_prenom' => 'Fatou',
            'preneur_email' => 'fatou2@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]);

        $res->assertCreated();
    }

    public function test_un_contrat_archive_ne_compte_pas_comme_doublon(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $r1 = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Diallo', 'preneur_email' => 'archive@example.com',
            'preneur_piece_numero' => 'CNI-999',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ])->assertCreated();

        $this->actingAs($admin)->putJson("/api/contrats/{$r1->json('contrat.id')}/archiver")->assertOk();

        $res = $this->actingAs($admin)->postJson('/api/contrats', [
            'preneur_nom' => 'Diallo', 'preneur_email' => 'archive@example.com',
            'preneur_piece_numero' => 'CNI-999',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]);

        $res->assertCreated();
    }
}
