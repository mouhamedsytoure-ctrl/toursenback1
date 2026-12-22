<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RapportLoyersTest extends TestCase
{
    use RefreshDatabase;

    private Immeuble $immeuble;

    private function logement(string $ref, string $statut = 'loue', int $loyer = 100000): Logement
    {
        return Logement::create(['immeuble_id' => $this->immeuble->id, 'reference' => $ref, 'etage' => 1,
            'type' => 'studio', 'loyer' => $loyer, 'statut' => $statut]);
    }

    private function contrat(Logement $l, string $debut = '2026-01-01', string $nom = 'Diop'): Contrat
    {
        $u = User::factory()->create(['role' => 'locataire']);
        return Contrat::create(['logement_id' => $l->id, 'user_id' => $u->id, 'preneur_nom' => $nom, 'preneur_prenom' => 'Awa',
            'date_debut' => $debut, 'date_fin' => '2027-12-31', 'montant_loyer' => $l->loyer, 'caution' => 0, 'statut' => 'actif']);
    }

    private function payer(Contrat $c, int $montant, string $statut = 'paye'): void
    {
        Paiement::create(['contrat_id' => $c->id, 'periode' => '2026-12', 'montant' => $montant,
            'mode_paiement' => 'wave', 'statut' => $statut, 'date_paiement' => '2026-12-04 10:00:00']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->immeuble = Immeuble::create(['nom' => 'Maison test', 'ville' => 'Dakar']);
    }

    public function test_rapport_classe_payes_partiels_impayes_et_calcule_le_taux(): void
    {
        $this->payer($this->contrat($this->logement('A1')), 100000);           // paye
        $this->payer($this->contrat($this->logement('A2')), 40000);            // partiel
        $this->contrat($this->logement('A3'));                                 // impaye
        $this->contrat($this->logement('A4'), '2026-12-01');                   // mois d'entree
        $this->payer($this->contrat($this->logement('A5')), 100000, 'annule'); // annule = impaye
        $this->logement('A6');                                                 // loue sans contrat
        $this->logement('A7', 'disponible');                                   // vacant
        $this->logement('A8', 'indisponible');                                 // ignore

        $admin = User::factory()->create(['role' => 'super_admin']);
        $r = $this->actingAs($admin)->getJson('/api/rapports/loyers?periode=2026-12')->assertOk()->json();

        $t = $r['total'];
        $this->assertSame('Décembre 2026', $r['libelle']);
        $this->assertEquals(400000, $t['attendu']);   // A1 A2 A3 A5 (entree exclue)
        $this->assertEquals(140000, $t['encaisse']);
        $this->assertEquals(260000, $t['reste']);     // 60000 + 100000 + 100000
        $this->assertEquals(35, $t['taux']);
        $this->assertSame([1, 1, 2, 1, 1, 1], [$t['nb_paye'], $t['nb_partiel'], $t['nb_impaye'], $t['nb_entree'], $t['nb_sans_contrat'], $t['nb_vacant']]);
        $this->assertCount(7, $r['immeubles'][0]['lignes']);
        $this->assertEquals(140000, $r['annee'][11]['encaisse']);
    }

    public function test_pdf_se_telecharge(): void
    {
        $this->payer($this->contrat($this->logement('A1')), 100000);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $res = $this->actingAs($admin)->get('/api/rapports/loyers/pdf?periode=2026-12&immeuble_id=' . $this->immeuble->id);
        $res->assertOk();
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertStringContainsString('rapport-loyers-2026-12-maison-test.pdf', $res->headers->get('content-disposition'));
    }

    public function test_acces_refuse_au_locataire_et_admin_sans_droit_loyers(): void
    {
        $loc = User::factory()->create(['role' => 'locataire']);
        $this->actingAs($loc)->getJson('/api/rapports/loyers')->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        AdminPermission::create(['user_id' => $admin->id, 'module' => 'loyers', 'can_view' => false]);
        $this->actingAs($admin)->getJson('/api/rapports/loyers')->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->getJson('/api/rapports/loyers?periode=2026-13')->assertUnprocessable();
    }
}
