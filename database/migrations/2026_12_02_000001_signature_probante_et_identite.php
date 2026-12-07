<?php

use App\Support\Identite;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Uniquement des ajouts (colonnes nullables, nouvelles tables) : rien ne peut echouer sur
// les donnees deja en production. Pas d'index UNIQUE sur l'identite : des doublons
// historiques feraient planter le deploiement ; l'unicite est garantie par le code
// (controle + verrou), sur les colonnes normalisees indexees ci-dessous.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contrats', function (Blueprint $table) {
            $table->string('preneur_telephone_norm', 20)->nullable()->index();
            $table->string('preneur_piece_norm', 40)->nullable()->index();
            $table->date('preneur_piece_expiration')->nullable();
            $table->boolean('deja_en_place')->default(false);
            // electronique = signature a l'ecran ; papier = bail papier deja signe, scanne
            $table->string('mode_signature', 20)->default('electronique');
            $table->json('preuve_bailleur')->nullable();
            $table->json('preuve_preneur')->nullable();
            $table->unsignedTinyInteger('relances_signature')->default(0);
            $table->timestamp('derniere_relance_le')->nullable();
        });

        // fichiers lourds (scans de pieces, bail papier, PDF signe fige) a part, pour que
        // la liste des contrats ne charge pas des megaoctets d'images a chaque affichage.
        // En base plutot que sur disque : le disque Railway est efface a chaque deploiement.
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->morphs('documentable');
            $table->string('type', 40); // piece_recto | piece_verso | bail_papier | pdf_signe
            $table->string('mime', 100);
            $table->char('sha256', 64);
            $table->unsignedInteger('taille');
            $table->foreignId('ajoute_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['documentable_type', 'documentable_id', 'type']);
        });

        // contenu (base64) decoupe en morceaux de 512 Ko : chaque INSERT reste sous la limite
        // max_allowed_packet de MySQL quelle que soit sa configuration (1 Mo par defaut sur
        // certaines installations), meme pour une photo de piece de plusieurs Mo
        Schema::create('document_morceaux', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
            $table->unsignedSmallInteger('ordre');
            $table->longText('contenu');
            $table->unique(['document_id', 'ordre']);
        });

        // code a 6 chiffres envoye au locataire avant qu'il signe : prouve que c'est bien
        // lui (et pas un membre du personnel) qui signe, y compris sur place a l'agence
        Schema::create('codes_signature', function (Blueprint $table) {
            $table->id();
            $table->morphs('signable');
            $table->string('code_hash');
            $table->string('envoye_a');
            $table->timestamp('expire_le');
            $table->unsignedTinyInteger('tentatives')->default(0);
            $table->timestamp('utilise_le')->nullable();
            $table->foreignId('demande_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // un renouvellement ne modifie plus le contrat signe en silence : il passe par un
        // avenant, signe par les deux parties, applique au contrat seulement une fois signe
        Schema::create('avenants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contrat_id')->constrained('contrats')->cascadeOnDelete();
            $table->string('type', 30)->default('renouvellement');
            $table->date('ancienne_date_fin');
            $table->date('nouvelle_date_fin');
            $table->decimal('ancien_loyer', 12, 2);
            $table->decimal('nouveau_loyer', 12, 2);
            $table->decimal('ancienne_caution', 12, 2)->default(0);
            $table->decimal('nouvelle_caution', 12, 2)->default(0);
            $table->string('statut', 20)->default('en_attente'); // en_attente | signe | annule
            $table->longText('signature_bailleur')->nullable();
            $table->timestamp('signe_bailleur_le')->nullable();
            $table->json('preuve_bailleur')->nullable();
            $table->longText('signature_preneur')->nullable();
            $table->timestamp('signe_preneur_le')->nullable();
            $table->json('preuve_preneur')->nullable();
            $table->unsignedTinyInteger('relances_signature')->default(0);
            $table->timestamp('derniere_relance_le')->nullable();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // remplit les colonnes normalisees pour les contrats deja en base, sinon un ancien
        // locataire ne serait jamais detecte comme doublon
        DB::table('contrats')->select('id', 'preneur_telephone', 'preneur_piece_numero')
            ->orderBy('id')
            ->chunkById(200, function ($contrats) {
                foreach ($contrats as $c) {
                    DB::table('contrats')->where('id', $c->id)->update([
                        'preneur_telephone_norm' => Identite::telephone($c->preneur_telephone),
                        'preneur_piece_norm'     => Identite::piece($c->preneur_piece_numero),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('avenants');
        Schema::dropIfExists('codes_signature');
        Schema::dropIfExists('document_morceaux');
        Schema::dropIfExists('documents');
        Schema::table('contrats', function (Blueprint $table) {
            $table->dropIndex(['preneur_telephone_norm']);
            $table->dropIndex(['preneur_piece_norm']);
            $table->dropColumn([
                'preneur_telephone_norm', 'preneur_piece_norm', 'preneur_piece_expiration',
                'deja_en_place', 'mode_signature', 'preuve_bailleur', 'preuve_preneur',
                'relances_signature', 'derniere_relance_le',
            ]);
        });
    }
};
