<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    // une seule ligne en base : le code requis pour les suppressions definitives
    // (contrat, logement, immeuble). Code initial fourni separement ; seul un
    // super admin connaissant le code actuel peut le changer, depuis l'application
    public function up(): void
    {
        Schema::create('code_suppression', function (Blueprint $table) {
            $table->id();
            $table->string('code_hash');
            $table->string('modifie_par')->nullable();
            $table->timestamps();
        });

        DB::table('code_suppression')->insert([
            'code_hash'   => '$2y$12$WyIs9W4pfJfx4QKiwyWf7.fjwUo5J72Ky9H7Qu9F46X3nfRvMR9oG',
            'modifie_par' => 'initial',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('code_suppression');
    }
};
