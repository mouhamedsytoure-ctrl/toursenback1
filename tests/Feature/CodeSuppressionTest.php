<?php

namespace Tests\Feature;

use App\Models\CodeSuppression;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CodeSuppressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_super_admin_peut_changer_le_code_en_connaissant_lactuel(): void
    {
        CodeSuppression::definir('111111', 'test');
        $admin = User::factory()->create(['role' => 'super_admin']);

        $res = $this->actingAs($admin)->putJson('/api/code-suppression', [
            'ancien_code' => '111111', 'nouveau_code' => '222222',
        ]);

        $res->assertOk();
        $this->assertTrue(CodeSuppression::verifier('222222'));
        $this->assertFalse(CodeSuppression::verifier('111111'));
    }

    public function test_impossible_de_changer_le_code_sans_connaitre_lactuel(): void
    {
        CodeSuppression::definir('111111', 'test');
        $admin = User::factory()->create(['role' => 'super_admin']);

        $res = $this->actingAs($admin)->putJson('/api/code-suppression', [
            'ancien_code' => 'mauvais', 'nouveau_code' => '222222',
        ]);

        $res->assertStatus(422);
        $this->assertTrue(CodeSuppression::verifier('111111'));
    }

    public function test_un_admin_normal_ne_peut_pas_changer_le_code(): void
    {
        CodeSuppression::definir('111111', 'test');
        $admin = User::factory()->create(['role' => 'admin']);

        $res = $this->actingAs($admin)->putJson('/api/code-suppression', [
            'ancien_code' => '111111', 'nouveau_code' => '222222',
        ]);

        $res->assertForbidden();
    }
}
