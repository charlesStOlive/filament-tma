<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Les clients hébergés (docs/ESPACE-EXT.md) : un client sans application, dont les personnes ont un compte dans le maître.
 * Sa fiche n'a pas d'adresse, mais un préfixe pour les numéros de ses demandes ; `tma_hosted_users` relie chaque compte à
 * son client, un seul par personne.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tma_instances', function (Blueprint $table) {
            $table->boolean('is_hosted')->default(false)->after('short_name');
            $table->string('ticket_prefix', 10)->nullable()->unique()->after('is_hosted');
            $table->string('url')->nullable()->change();
        });

        Schema::create('tma_hosted_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instance_id')->constrained('tma_instances')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->unique();
            // Un compte fermé garde son lien : ses messages restent les siens, et il ne devient jamais un compte interne.
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tma_hosted_users');

        // L'adresse reste facultative : une fiche hébergée n'en a pas.
        Schema::table('tma_instances', function (Blueprint $table) {
            $table->dropUnique(['ticket_prefix']);
            $table->dropColumn(['is_hosted', 'ticket_prefix']);
        });
    }
};
