<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Corrige un bug de longue date : les admins etaient crees avec un droit
     * sur le module "paiements", alors que PaiementController verifie en
     * realite le module "loyers". Resultat, aucun admin/secretaire n'a
     * jamais pu confirmer/annuler/renvoyer un recu, quels que soient ses
     * droits coches.
     */
    public function up(): void
    {
        DB::table('admin_permissions')->where('module', 'paiements')->update(['module' => 'loyers']);
    }

    public function down(): void
    {
        DB::table('admin_permissions')->where('module', 'loyers')->update(['module' => 'paiements']);
    }
};
