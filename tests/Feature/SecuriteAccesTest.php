<?php

namespace Tests\Feature;

use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\Reclamation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Regressions des failles d'acces trouvees a l'audit : un locataire connecte pouvait lire
 * les donnees des autres en appelant directement l'API, un compte desactive gardait ses
 * sessions ouvertes, et tous les locataires avaient le meme mot de passe "passer".
 */
class SecuriteAccesTest extends TestCase
{
    use RefreshDatabase;

    private Immeuble $immeuble;

    protected function setUp(): void
    {
        parent::setUp();
        $this->immeuble = Immeuble::create(['nom' => 'Immeuble Test', 'ville' => 'Dakar']);
    }

    private function locataireAvecContrat(string $ref): array
    {
        $user = User::factory()->create(['role' => 'locataire', 'is_active' => true]);
        $logement = Logement::create([
            'immeuble_id' => $this->immeuble->id, 'reference' => $ref, 'etage' => 0,
            'type' => 'appartement', 'loyer' => 100000, 'statut' => 'loue',
        ]);
        $contrat = Contrat::create([
            'logement_id' => $logement->id, 'user_id' => $user->id,
            'preneur_nom' => 'Nom' . $ref, 'preneur_email' => strtolower($ref) . '@example.com',
            'preneur_piece_numero' => 'CNI-' . $ref,
            'date_debut' => now()->subYear()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 100000, 'statut' => 'actif',
        ]);
        return [$user, $contrat, $logement];
    }

    public function test_un_locataire_ne_peut_pas_lire_le_contrat_dun_autre(): void
    {
        [$alice, $contratAlice] = $this->locataireAvecContrat('A1');
        [, $contratBob] = $this->locataireAvecContrat('B1');

        $this->actingAs($alice)->getJson("/api/contrats/{$contratBob->id}")->assertForbidden();
        $this->actingAs($alice)->getJson("/api/contrats/{$contratBob->id}/texte")->assertForbidden();
        $this->actingAs($alice)->get("/api/contrats/{$contratBob->id}/pdf")->assertForbidden();

        // son propre contrat reste accessible (telechargement du PDF depuis son espace)
        $this->actingAs($alice)->getJson("/api/contrats/{$contratAlice->id}")->assertOk();
        $this->actingAs($alice)->get("/api/contrats/{$contratAlice->id}/pdf")->assertOk();
    }

    public function test_un_locataire_ne_peut_pas_lister_les_donnees_de_gestion(): void
    {
        [$alice, , $logement] = $this->locataireAvecContrat('A1');

        foreach (['/api/locataires', '/api/immeubles', "/api/immeubles/{$this->immeuble->id}",
                  '/api/logements', "/api/logements/{$logement->id}", '/api/terrains'] as $url) {
            $this->actingAs($alice)->getJson($url)->assertForbidden();
        }
    }

    public function test_le_personnel_garde_acces_aux_donnees_de_gestion(): void
    {
        [, $contrat, $logement] = $this->locataireAvecContrat('A1');
        $secretaire = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        foreach (['/api/locataires', '/api/immeubles', "/api/logements/{$logement->id}",
                  "/api/contrats/{$contrat->id}", '/api/terrains'] as $url) {
            $this->actingAs($secretaire)->getJson($url)->assertOk();
        }
    }

    public function test_une_reclamation_de_locataire_est_rattachee_a_son_propre_logement(): void
    {
        [$alice, , $logementAlice] = $this->locataireAvecContrat('A1');
        [, , $logementBob] = $this->locataireAvecContrat('B1');

        $this->actingAs($alice)->postJson('/api/reclamations', [
            'objet' => 'Fuite', 'logement_id' => $logementBob->id,
        ])->assertCreated();

        $this->assertSame($logementAlice->id, Reclamation::latest('id')->first()->logement_id);
    }

    public function test_un_compte_desactive_perd_immediatement_ses_sessions(): void
    {
        $patron = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $secretaire = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $jeton = $secretaire->createToken('app')->plainTextToken;

        $this->withToken($jeton)->getJson('/api/me')->assertOk();

        $this->actingAs($patron)->putJson("/api/admins/{$secretaire->id}/actif")->assertOk();
        $this->assertSame(0, $secretaire->tokens()->count());

        // meme un jeton qui aurait survecu est refuse par le middleware
        $this->app['auth']->forgetGuards();
        $secretaire->forceFill(['is_active' => true])->save();
        $jeton2 = $secretaire->createToken('app')->plainTextToken;
        $secretaire->forceFill(['is_active' => false])->save();
        $this->withToken($jeton2)->getJson('/api/me')->assertUnauthorized();
        $this->assertSame(0, $secretaire->tokens()->count());
    }

    public function test_un_locataire_deja_en_place_recoit_un_mot_de_passe_unique_et_son_telephone(): void
    {
        Notification::fake();
        $patron = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $logements = collect(['C1', 'C2'])->map(fn ($r) => Logement::create([
            'immeuble_id' => $this->immeuble->id, 'reference' => $r, 'etage' => 1,
            'type' => 'studio', 'loyer' => 75000, 'statut' => 'loue',
        ]));

        $mdps = [];
        foreach ($logements as $i => $logement) {
            $res = $this->actingAs($patron)->postJson('/api/contrats/deja-present', $this->identite([
                'preneur_nom' => 'Sow', 'preneur_prenom' => "Ami{$i}",
                'preneur_email' => "ami{$i}@example.com", 'preneur_telephone' => '77 000 00 0' . $i,
                'logement_id' => $logement->id,
                'date_debut' => '2023-01-01', 'date_fin' => '2027-01-01',
                'montant_loyer' => 75000, 'caution' => 150000, 'jour_echeance' => 10,
            ]))->assertCreated();

            $mdp = $res->json('mot_de_passe');
            $this->assertNotSame('passer', $mdp);
            $user = User::where('email', $res->json('email_connexion'))->firstOrFail();
            $this->assertTrue(Hash::check($mdp, $user->password));
            $this->assertSame('77 000 00 0' . $i, $user->telephone);
            $this->assertDatabaseHas('contrats', [
                'id' => $res->json('contrat.id'), 'caution' => 150000, 'jour_echeance' => 10,
                'preneur_telephone' => '77 000 00 0' . $i,
            ]);
            $mdps[] = $mdp;
        }

        $this->assertNotSame($mdps[0], $mdps[1]);
    }

    public function test_changer_son_mot_de_passe_ferme_les_autres_sessions_et_exige_8_caracteres(): void
    {
        [$alice] = $this->locataireAvecContrat('A1');
        $autreAppareil = $alice->createToken('telephone')->plainTextToken;
        $courant = $alice->createToken('ordinateur')->plainTextToken;

        $this->withToken($courant)->putJson('/api/profil', ['password' => 'court'])
            ->assertUnprocessable();

        $this->withToken($courant)->putJson('/api/profil', ['password' => 'unBonMotDePasse'])
            ->assertOk();

        $this->assertSame(1, $alice->tokens()->count()); // seule la session en cours survit
        $this->app['auth']->forgetGuards();
        $this->withToken($autreAppareil)->getJson('/api/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($courant)->getJson('/api/me')->assertOk();
    }

    public function test_impossible_de_mettre_deux_locataires_actifs_dans_le_meme_logement(): void
    {
        Notification::fake();
        [, , $logementOccupe] = $this->locataireAvecContrat('E1');
        $patron = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $commun = [
            'preneur_nom' => 'Intrus', 'logement_id' => $logementOccupe->id,
            'date_debut' => '2024-01-01', 'date_fin' => '2027-01-01', 'montant_loyer' => 100000,
        ];

        $this->actingAs($patron)->postJson('/api/contrats/deja-present', $this->identite([...$commun, 'preneur_email' => 'i1@example.com']))
            ->assertUnprocessable();
        $this->actingAs($patron)->postJson('/api/contrats', $this->identite([...$commun, 'preneur_email' => 'i2@example.com']))
            ->assertUnprocessable();
        $this->assertSame(1, Contrat::where('logement_id', $logementOccupe->id)->count());
    }

    public function test_le_mot_de_passe_provisoire_est_chiffre_en_base(): void
    {
        Notification::fake();
        $patron = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $logement = Logement::create([
            'immeuble_id' => $this->immeuble->id, 'reference' => 'D1', 'etage' => 0,
            'type' => 'studio', 'loyer' => 75000, 'statut' => 'disponible',
        ]);

        $res = $this->actingAs($patron)->postJson('/api/contrats', $this->identite([
            'preneur_nom' => 'Ba', 'preneur_email' => 'ba@example.com', 'logement_id' => $logement->id,
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addYear()->toDateString(),
            'montant_loyer' => 75000,
        ]))->assertCreated();

        $brut = DB::table('contrats')->where('id', $res->json('contrat.id'))->value('mot_de_passe_initial');
        $this->assertNotSame($res->json('mot_de_passe'), $brut);
        $this->assertSame($res->json('mot_de_passe'), Contrat::find($res->json('contrat.id'))->mot_de_passe_initial);
    }
}
