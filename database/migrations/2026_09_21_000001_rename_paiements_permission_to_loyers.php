<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // les droits "paiements" ne matchaient jamais ce que verifiait PaiementController ("loyers")
    public function up(): void
    {
        DB::table('admin_permissions')->where('module', 'paiements')->update(['module' => 'loyers']);
    }

    public function down(): void
    {
        DB::table('admin_permissions')->where('module', 'loyers')->update(['module' => 'paiements']);
    }
};
