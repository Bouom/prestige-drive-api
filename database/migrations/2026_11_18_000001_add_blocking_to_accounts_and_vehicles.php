<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Blocking of drivers, sociétés and vehicles (vtc_spec.md §5.5).
     * All nullable: null = not blocked, so every existing row is unaffected.
     *
     * block_source tells an automatic block (expired document — lifted
     * automatically once a valid document is back) from an admin one (only
     * an admin lifts it).
     */
    public function up(): void
    {
        foreach (['driver_profiles', 'companies', 'vehicles'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestamp('blocked_at')->nullable();
                $t->text('block_reason')->nullable();
                $t->enum('block_source', ['auto', 'admin'])->nullable();
                $t->index('blocked_at');
            });
        }

        foreach (['vtc_provider_profiles', 'vtc_vehicle_profiles'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->enum('block_source', ['auto', 'admin'])->nullable()->after('block_reason');
            });
        }
    }

    public function down(): void
    {
        foreach (['vtc_provider_profiles', 'vtc_vehicle_profiles'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('block_source'));
        }

        foreach (['driver_profiles', 'companies', 'vehicles'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex(['blocked_at']);
                $t->dropColumn(['blocked_at', 'block_reason', 'block_source']);
            });
        }
    }
};
