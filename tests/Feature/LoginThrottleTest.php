<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_trop_de_tentatives_de_connexion_finit_par_etre_bloque(): void
    {
        User::factory()->create(['email' => 'cible@example.com', 'password' => Hash::make('bonmotdepasse')]);

        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/login', ['email' => 'cible@example.com', 'password' => 'mauvais'])
                ->assertStatus(422);
        }

        $this->postJson('/api/login', ['email' => 'cible@example.com', 'password' => 'mauvais'])
            ->assertStatus(429);
    }

    public function test_une_bonne_connexion_marche_avant_datteindre_la_limite(): void
    {
        User::factory()->create(['email' => 'ok@example.com', 'password' => Hash::make('bonmotdepasse'), 'is_active' => true]);

        $this->postJson('/api/login', ['email' => 'ok@example.com', 'password' => 'bonmotdepasse'])
            ->assertOk()
            ->assertJsonStructure(['token', 'user']);
    }
}
