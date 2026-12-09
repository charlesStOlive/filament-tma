<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le projet d'un ticket de TMA (`Ticket::project()`) : le Support y associe un ticket depuis la fiche du projet, et un
 * ticket créé dans un projet, ou depuis l'une de ses tâches, y entre d'office. Les tickets déjà partis d'une tâche
 * entrent dans le projet de la tâche.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tma_tickets', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->after('task_id')->constrained('tma_projects')->nullOnDelete();
        });

        $projects = DB::table('tma_tasks')->whereNotNull('project_id')->pluck('project_id', 'id');

        DB::table('tma_tickets')->whereNotNull('task_id')->get(['id', 'task_id'])
            ->filter(fn (object $ticket): bool => isset($projects[$ticket->task_id]))
            ->each(fn (object $ticket) => DB::table('tma_tickets')->where('id', $ticket->id)->update(['project_id' => $projects[$ticket->task_id]]));
    }

    public function down(): void
    {
        Schema::table('tma_tickets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
        });
    }
};
