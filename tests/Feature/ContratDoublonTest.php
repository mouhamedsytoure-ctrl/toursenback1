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

        $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Diallo', 'preneur_email' => 'a1@example.com',
            'preneur_piece_numero' => 'CNI-12345',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]))->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Sow', 'preneur_email' => 'a2@example.com',
            'preneur_piece_numero' => 'cni-12345', // casse differente, doit quand meme matcher
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]));

        $res->assertStatus(422);
    }

    public function test_meme_email_de_contact_est_refuse(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Diallo', 'preneur_email' => 'meme@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]))->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Sow', 'preneur_email' => 'MEME@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]));

        $res->assertStatus(422);
    }

    public function test_meme_nom_prenom_et_annee_de_naissance_est_refuse(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Ndiaye', 'preneur_prenom' => 'Fatou',
            'preneur_date_naissance' => '1995-03-10',
            'preneur_email' => 'fatou1@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]))->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'NDIAYE', 'preneur_prenom' => 'fatou',
            'preneur_date_naissance' => '1995-11-02', // meme annee, jour/mois differents
            'preneur_email' => 'fatou2@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]));

        $res->assertStatus(422);
    }

    public function test_meme_nom_prenom_mais_annees_de_naissance_differentes_est_accepte(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Ndiaye', 'preneur_prenom' => 'Fatou',
            'preneur_date_naissance' => '1995-03-10',
            'preneur_email' => 'fatou1@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]))->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Ndiaye', 'preneur_prenom' => 'Fatou',
            'preneur_date_naissance' => '1988-01-01', // homonyme reel, annee differente
            'preneur_email' => 'fatou2@example.com',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]));

        $res->assertCreated();
    }

    private function bail(array $surcharges = []): array
    {
        return $this->identite(array_merge([
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ], $surcharges));
    }

    // la date de naissance est desormais obligatoire : sans elle, impossible de distinguer
    // un homonyme d'un doublon
    public function test_la_date_de_naissance_est_obligatoire(): void
    {
        $res = $this->actingAs($this->admin())->postJson('/api/contrats', $this->bail(['preneur_date_naissance' => null]));
        $res->assertStatus(422)->assertJsonValidationErrors('preneur_date_naissance');
    }

    public function test_meme_telephone_ecrit_differemment_est_refuse(): void
    {
        $admin = $this->admin();
        Notification::fake();
        $this->actingAs($admin)->postJson('/api/contrats', $this->bail(['preneur_telephone' => '77 123 45 67']))->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', $this->bail(['preneur_telephone' => '+221771234567']));
        $res->assertStatus(422);
        $this->assertStringContainsString('téléphone', $res->json('message'));
    }

    public function test_meme_piece_avec_espaces_et_tirets_est_refusee(): void
    {
        $admin = $this->admin();
        Notification::fake();
        $this->actingAs($admin)->postJson('/api/contrats', $this->bail(['preneur_piece_numero' => '1 234 567 89']))->assertCreated();

        $this->actingAs($admin)->postJson('/api/contrats', $this->bail(['preneur_piece_numero' => '1234-56789']))->assertStatus(422);
    }

    public function test_tous_les_doublons_sont_signales_dun_coup(): void
    {
        $admin = $this->admin();
        Notification::fake();
        $this->actingAs($admin)->postJson('/api/contrats', $this->bail([
            'preneur_email' => 'x@example.com', 'preneur_telephone' => '78 000 00 01', 'preneur_piece_numero' => 'ABC12345',
        ]))->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats', $this->bail([
            'preneur_email' => 'X@example.com', 'preneur_telephone' => '780000001', 'preneur_piece_numero' => 'abc-12345',
        ]))->assertStatus(422);
        foreach (['pièce', 'email', 'téléphone'] as $mot) {
            $this->assertStringContainsString($mot, $res->json('message'));
        }
    }

    public function test_verification_a_la_volee_pendant_la_saisie(): void
    {
        $admin = $this->admin();
        Notification::fake();
        $this->actingAs($admin)->postJson('/api/contrats', $this->bail(['preneur_email' => 'deja@example.com']))->assertCreated();

        $res = $this->actingAs($admin)->postJson('/api/contrats/verifier-doublon', ['preneur_email' => 'DEJA@example.com '])->assertOk();
        $this->assertSame('preneur_email', $res->json('doublons.0.champ'));

        $this->actingAs($admin)->postJson('/api/contrats/verifier-doublon', ['preneur_email' => 'libre@example.com'])
            ->assertOk()->assertJson(['doublons' => []]);
    }

    public function test_piece_expiree_refusee(): void
    {
        $res = $this->actingAs($this->admin())->postJson('/api/contrats', $this->bail([
            'preneur_piece_expiration' => now()->subDay()->toDateString(),
        ]));
        $res->assertStatus(422)->assertJsonValidationErrors('preneur_piece_expiration');
    }

    public function test_locataire_mineur_refuse(): void
    {
        $res = $this->actingAs($this->admin())->postJson('/api/contrats', $this->bail([
            'preneur_date_naissance' => now()->subYears(17)->toDateString(),
        ]));
        $res->assertStatus(422)->assertJsonValidationErrors('preneur_date_naissance');
    }

    public function test_scan_de_la_piece_obligatoire_et_verso_exige_pour_une_cni(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/api/contrats', $this->bail(['piece_recto' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('piece_recto');
        $this->actingAs($admin)->postJson('/api/contrats', $this->bail(['preneur_piece_type' => 'cni']))
            ->assertStatus(422)->assertJsonValidationErrors('piece_verso');
    }

    public function test_telephone_invalide_refuse(): void
    {
        $this->actingAs($this->admin())->postJson('/api/contrats', $this->bail(['preneur_telephone' => '12']))
            ->assertStatus(422)->assertJsonValidationErrors('preneur_telephone');
    }

    public function test_locataire_deja_en_place_soumis_aux_memes_controles(): void
    {
        $admin = $this->admin();
        Notification::fake();
        $this->actingAs($admin)->postJson('/api/contrats', $this->bail(['preneur_piece_numero' => 'ZZ998877']))->assertCreated();

        // sans piece : refuse
        $this->actingAs($admin)->postJson('/api/contrats/deja-present', $this->bail(['preneur_piece_numero' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('preneur_piece_numero');
        // meme piece qu'un locataire existant : refuse
        $this->actingAs($admin)->postJson('/api/contrats/deja-present', $this->bail(['preneur_piece_numero' => 'zz 998877']))
            ->assertStatus(422);
    }

    public function test_un_contrat_archive_ne_compte_pas_comme_doublon(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $r1 = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Diallo', 'preneur_email' => 'archive@example.com',
            'preneur_piece_numero' => 'CNI-999',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]))->assertCreated();

        $this->actingAs($admin)->putJson("/api/contrats/{$r1->json('contrat.id')}/archiver")->assertOk();

        $res = $this->actingAs($admin)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Diallo', 'preneur_email' => 'archive@example.com',
            'preneur_piece_numero' => 'CNI-999',
            'logement_id' => $this->logement()->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000,
        ]));

        $res->assertCreated();
    }
}
