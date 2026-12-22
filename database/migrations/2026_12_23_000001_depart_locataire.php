<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Depart d'un locataire (souvent avant la fin du bail) : on garde la trace complete
// (date reelle, caution rendue, commentaire, qui a enregistre) et le contrat est archive
// avec tout son historique (paiements, documents, reclamations).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contrats', function (Blueprint $table) {
            $table->date('date_depart')->nullable()->after('motif_fin');
            $table->decimal('caution_restituee', 12, 2)->nullable()->after('date_depart');
            $table->text('commentaire_depart')->nullable()->after('caution_restituee');
            $table->foreignId('depart_enregistre_par')->nullable()->after('commentaire_depart')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contrats', function (Blueprint $table) {
            $table->dropConstrainedForeignId('depart_enregistre_par');
            $table->dropColumn(['date_depart', 'caution_restituee', 'commentaire_depart']);
        });
    }
};
