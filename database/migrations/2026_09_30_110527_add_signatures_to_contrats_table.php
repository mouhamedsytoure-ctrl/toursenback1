<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('contrats', function (Blueprint $table) {
            $table->longText('signature_bailleur')->nullable()->after('document');
            $table->longText('signature_preneur')->nullable()->after('signature_bailleur');
            $table->timestamp('signe_bailleur_le')->nullable()->after('signature_preneur');
            $table->timestamp('signe_preneur_le')->nullable()->after('signe_bailleur_le');
            $table->timestamp('email_bienvenue_envoye_le')->nullable()->after('signe_preneur_le');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contrats', function (Blueprint $table) {
            $table->dropColumn([
                'signature_bailleur', 'signature_preneur',
                'signe_bailleur_le', 'signe_preneur_le',
                'email_bienvenue_envoye_le',
            ]);
        });
    }
};
