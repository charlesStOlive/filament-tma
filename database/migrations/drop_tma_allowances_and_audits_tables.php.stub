<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Les forfaits et le journal d'audit sont retirés du module (18/12/2026) : leurs tables, et leurs droits dans
 * l'application. Les données ne se retrouvent pas : pas de retour en arrière.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['tma_allowance_alerts', 'tma_allowance_statuses', 'tma_allowances', 'tma_audits'] as $table) {
            Schema::dropIfExists($table);
        }

        $permissions = config('permission.table_names.permissions', 'permissions');

        if (! Schema::hasTable($permissions)) {
            return;
        }

        // Les rôles les perdent avec elles (clés étrangères en cascade).
        DB::table($permissions)
            ->where('name', 'like', 'tma.allowance.%')
            ->orWhere('name', 'like', 'tma.audit.%')
            ->orWhere('name', 'widgets.allowanceoverview.viewany')
            ->delete();

        if (class_exists(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void {}
};
