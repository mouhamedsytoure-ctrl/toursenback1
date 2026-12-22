<?php

namespace Tests\Feature;

use App\Models\Avenant;
use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\Paiement;
use App\Models\Reclamation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepartLocataireTest extends TestCase
{
    use RefreshDatabase;

    private function bail(): Contrat
    {
        $im = Immeuble::create(['nom' => 'Maison', 'ville' => 'Dakar']);
        $lg = Logement::create(['immeuble_id' => $im->id, 'reference' => 'A1', 'etage' => 0, 'type' => 'studio', 'loyer' => 150000, 'statut' => 'loue']);
        $u = User::factory()->create(['role' => 'locataire', 'is_active' => true]);
        $u->createToken('app');
        return Contrat::create(['logement_id' => $lg->id, 'user_id' => $u->id, 'preneur_nom' => 'Diop', 'preneur_prenom' => 'Awa',
            'date_debut' => now()->subMonths(5)->startOfMonth(), 'date_fin' => now()->addMonths(7), 'montant_loyer' => 150000,
            'caution' => 300000, 'statut' => 'actif']);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin']);
    }

    public function test_depart_anticipe_archive_tout_le_dossier_et_libere_le_logement(): void
    {
        $c = $this->bail();
        Paiement::create(['contrat_id' => $c->id, 'periode' => now()->subMonth()->format('Y-m'), 'montant' => 150000, 'mode_paiement' => 'wave', 'statut' => 'paye']);
        Reclamation::create(['user_id' => $c->user_id, 'logement_id' => $c->logement_id, 'objet' => 'Fuite', 'statut' => 'resolu']);
        Avenant::create(['contrat_id' => $c->id, 'ancienne_date_fin' => $c->date_fin, 'ancien_loyer' => 150000, 'nouvelle_date_fin' => now()->addYears(2), 'nouveau_loyer' => 160000, 'nouvelle_caution' => 300000, 'statut' => 'en_attente']);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson("/api/contrats/{$c->id}/depart", [
            'date_depart' => now()->format('Y-m-d'), 'motif' => 'depart_anticipe',
            'commentaire' => 'Mutation professionnelle, préavis donné', 'caution_restituee' => 250000,
        ])->assertOk();

        $c->refresh();
        $this->assertSame('resilie', $c->statut);
        $this->assertNotNull($c->archived_at);
        $this->assertSame(now()->format('Y-m-d'), $c->date_depart->format('Y-m-d'));
        $this->assertStringStartsWith('Départ anticipé', $c->motif_fin);
        $this->assertEquals(250000, $c->caution_restituee);
        $this->assertSame('disponible', Logement::find($c->logement_id)->statut);
        $this->assertFalse((bool) User::find($c->user_id)->is_active);
        $this->assertSame(0, User::find($c->user_id)->tokens()->count());
        $this->assertSame('annule', Avenant::where('contrat_id', $c->id)->first()->statut);

        // rien n'est supprime : le dossier archive garde paiements et reclamations
        $this->assertSame(1, Paiement::where('contrat_id', $c->id)->count());
        $show = $this->actingAs($admin)->getJson("/api/contrats/{$c->id}")->assertOk()->json();
        $this->assertCount(1, $show['paiements']);
        $this->assertCount(1, $show['reclamations']);
        $this->assertSame($admin->name, $show['depart_par']);
        $this->actingAs($admin)->getJson('/api/contrats?archive=1')->assertOk()->assertJsonFragment(['id' => $c->id]);
        $this->assertNotContains($c->user_id, collect($this->actingAs($admin)->getJson('/api/locataires')->json())->pluck('id'));
        $this->actingAs($admin)->postJson("/api/contrats/{$c->id}/reinitialiser-acces", [])->assertUnprocessable();
    }

    public function test_depart_refuse_date_future_caution_trop_haute_et_double_depart(): void
    {
        $c = $this->bail();
        $admin = $this->admin();
        $this->actingAs($admin)->postJson("/api/contrats/{$c->id}/depart", ['date_depart' => now()->addDay()->format('Y-m-d'), 'motif' => 'fin_de_bail'])
            ->assertUnprocessable();
        $this->actingAs($admin)->postJson("/api/contrats/{$c->id}/depart", ['date_depart' => now()->format('Y-m-d'), 'motif' => 'fin_de_bail', 'caution_restituee' => 999999])
            ->assertUnprocessable();
        $this->actingAs($admin)->postJson("/api/contrats/{$c->id}/depart", ['date_depart' => now()->subYear()->format('Y-m-d'), 'motif' => 'fin_de_bail'])
            ->assertUnprocessable();
        $this->actingAs($admin)->postJson("/api/contrats/{$c->id}/depart", ['date_depart' => now()->format('Y-m-d'), 'motif' => 'inconnu'])
            ->assertUnprocessable();
        $this->assertSame('actif', $c->fresh()->statut);

        $this->actingAs($admin)->postJson("/api/contrats/{$c->id}/depart", ['date_depart' => now()->format('Y-m-d'), 'motif' => 'fin_de_bail'])->assertOk();
        $this->actingAs($admin)->postJson("/api/contrats/{$c->id}/depart", ['date_depart' => now()->format('Y-m-d'), 'motif' => 'fin_de_bail'])->assertUnprocessable();
    }

    public function test_locataire_ne_peut_pas_enregistrer_un_depart(): void
    {
        $c = $this->bail();
        $this->actingAs(User::find($c->user_id))->postJson("/api/contrats/{$c->id}/depart", ['date_depart' => now()->format('Y-m-d'), 'motif' => 'fin_de_bail'])
            ->assertForbidden();
    }

    public function test_rapport_exemple_n_ecrit_rien_et_utilise_les_vrais_logements(): void
    {
        $c = $this->bail();
        $admin = $this->admin();
        $r = $this->actingAs($admin)->getJson('/api/rapports/loyers?periode=2026-12&demo=1')->assertOk()->json();
        $this->assertTrue($r['demo']);
        $ligne = $r['immeubles'][0]['lignes'][0];
        $this->assertStringContainsString('(exemple)', $ligne['locataire']);
        $this->assertSame('A1', $ligne['reference']);
        $this->assertSame(0, Paiement::count());
        $this->assertSame(1, Contrat::count());

        $pdf = $this->actingAs($admin)->get('/api/rapports/loyers/pdf?periode=2026-12&demo=1');
        $pdf->assertOk();
        $this->assertStringContainsString('EXEMPLE-rapport-loyers-2026-12', $pdf->headers->get('content-disposition'));
    }
}
