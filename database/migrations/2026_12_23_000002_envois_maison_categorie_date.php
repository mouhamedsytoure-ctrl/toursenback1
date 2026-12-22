<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Les envois sont les depenses faites a la demande du proprietaire (donner de l'argent a
// quelqu'un, acheter quelque chose, payer une facture...). Pour les lui presenter, il faut
// savoir pour quelle maison, de quel type, et a quelle date reelle.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('envois', function (Blueprint $t) {
            $t->date('date_envoi')->nullable()->after('motif');
            $t->string('categorie', 30)->default('remise')->after('date_envoi');
            $t->foreignId('immeuble_id')->nullable()->after('categorie')->constrained('immeubles')->nullOnDelete();
        });
        // envois existants : date reelle = date de saisie
        foreach (DB::table('envois')->whereNull('date_envoi')->get(['id', 'created_at']) as $e) {
            DB::table('envois')->where('id', $e->id)->update(['date_envoi' => substr((string) $e->created_at, 0, 10)]);
        }
    }

    public function down(): void
    {
        Schema::table('envois', function (Blueprint $t) {
            $t->dropConstrainedForeignId('immeuble_id');
            $t->dropColumn(['date_envoi', 'categorie']);
        });
    }
};
