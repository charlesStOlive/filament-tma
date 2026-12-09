<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le panneau d'une application cliente tel que le navigateur l'ouvre (`Instance::panelUrl()`) : les liens que le
 * Support copie pour le client. Vide : l'adresse de l'application suivie de /admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tma_instances', function (Blueprint $table) {
            $table->string('panel_url')->nullable()->after('url');
        });
    }

    public function down(): void
    {
        Schema::table('tma_instances', function (Blueprint $table) {
            $table->dropColumn('panel_url');
        });
    }
};
