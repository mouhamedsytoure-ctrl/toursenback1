<?php

namespace Tests\Feature;

use App\Models\CodeSuppression;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CodeSuppression::definir('123456', 'test');
    }

    public function test_un_super_admin_peut_supprimer_un_compte_admin(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $admin = User::factory()->create(['role' => 'admin']);

        $res = $this->actingAs($superAdmin)->deleteJson("/api/admins/{$admin->id}", ['code_suppression' => '123456']);

        $res->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $admin->id]);
    }

    public function test_un_admin_normal_ne_peut_pas_supprimer_un_autre_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $autreAdmin = User::factory()->create(['role' => 'admin']);

        $res = $this->actingAs($admin)->deleteJson("/api/admins/{$autreAdmin->id}", ['code_suppression' => '123456']);

        $res->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $autreAdmin->id]);
    }

    public function test_impossible_de_supprimer_un_admin_sans_le_bon_code(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $admin = User::factory()->create(['role' => 'admin']);

        $res = $this->actingAs($superAdmin)->deleteJson("/api/admins/{$admin->id}", ['code_suppression' => 'mauvais']);

        $res->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function test_impossible_de_supprimer_un_super_admin_via_cette_route(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $autreSuperAdmin = User::factory()->create(['role' => 'super_admin']);

        $res = $this->actingAs($superAdmin)->deleteJson("/api/admins/{$autreSuperAdmin->id}", ['code_suppression' => '123456']);

        $res->assertStatus(422);
        $this->assertDatabaseHas('users', ['id' => $autreSuperAdmin->id]);
    }

    public function test_un_super_admin_peut_desactiver_puis_reactiver_un_admin(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->actingAs($superAdmin)->putJson("/api/admins/{$admin->id}/actif")->assertOk();
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'is_active' => false]);

        $this->actingAs($superAdmin)->putJson("/api/admins/{$admin->id}/actif")->assertOk();
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'is_active' => true]);
    }
}
