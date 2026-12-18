<?php

use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L'option « Non facturable » d'un ticket et d'une tâche projet : elle vaut pour tout son temps, et ne dépend pas de
 * son état. Elle remplace la case de chaque saisie de temps : un ticket ou une tâche dont tout le temps était non
 * facturable prend l'option ; s'il n'y en avait qu'une partie, il reste facturable.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['tma_tickets', 'tma_tasks'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->boolean('non_billable')->default(false);
            });
        }

        $subjects = fn (string $type, bool $billable) => DB::table('tma_time_entries')
            ->where('subject_type', $type)->where('billable', $billable)->whereNull('deleted_at')
            ->distinct()->pluck('subject_id');

        foreach ([new Ticket, new ProjectTask] as $model) {
            $type = $model->getMorphClass();

            DB::table($model->getTable())
                ->whereIn('id', $subjects($type, false)->diff($subjects($type, true))->all())
                ->update(['non_billable' => true]);
        }

        Schema::table('tma_time_entries', function (Blueprint $table) {
            $table->dropColumn('billable');
        });
    }

    public function down(): void
    {
        Schema::table('tma_time_entries', function (Blueprint $table) {
            $table->boolean('billable')->default(true)->after('minutes');
        });

        foreach ([new Ticket, new ProjectTask] as $model) {
            DB::table('tma_time_entries')
                ->where('subject_type', $model->getMorphClass())
                ->whereIn('subject_id', DB::table($model->getTable())->where('non_billable', true)->pluck('id')->all())
                ->update(['billable' => false]);

            Schema::table($model->getTable(), function (Blueprint $table) {
                $table->dropColumn('non_billable');
            });
        }
    }
};
