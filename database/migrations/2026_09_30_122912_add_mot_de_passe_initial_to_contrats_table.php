<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    // conserve temporairement le mot de passe provisoire, pour pouvoir l'inclure dans le
    // mail de bienvenue quand celui-ci ne part qu'une fois les DEUX signatures posees
    // (donc potentiellement bien apres la creation) ; efface des que le mail est parti
    public function up(): void
    {
        Schema::table('contrats', function (Blueprint $table) {
            $table->string('mot_de_passe_initial')->nullable()->after('email_bienvenue_envoye_le');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contrats', function (Blueprint $table) {
            $table->dropColumn('mot_de_passe_initial');
        });
    }
};
