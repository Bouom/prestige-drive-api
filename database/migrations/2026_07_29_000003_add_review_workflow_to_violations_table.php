<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * A PV uploaded by a client goes to the admin FIRST, never straight to
     * the driver: the admin checks the date and time on the ticket against
     * the ride, confirms our driver actually had the vehicle then, and only
     * afterwards forwards it to him.
     *
     * These columns carry that workflow.
     */
    public function up(): void
    {
        Schema::table('violations', function (Blueprint $table) {
            // Public route key, like every other externally exposed model.
            $table->uuid('uuid')->nullable()->after('id');

            // Who reported it — the client, or an admin entering it directly.
            $table->foreignId('reported_by')->nullable()->after('vehicle_id')
                ->constrained('users')->onDelete('set null');

            $table->enum('review_status', ['submitted', 'verified', 'forwarded', 'rejected'])
                ->default('submitted')
                ->after('responsible_party');

            $table->timestamp('verified_at')->nullable()->after('review_status');
            $table->foreignId('verified_by')->nullable()->after('verified_at')
                ->constrained('users')->onDelete('set null');

            // Set when the admin releases it to the driver. Until then the
            // driver must not see it.
            $table->timestamp('forwarded_at')->nullable()->after('verified_by');

            $table->text('rejection_reason')->nullable()->after('forwarded_at');

            $table->index('review_status');
            $table->index('reported_by');
        });

        // Any row predating this migration has a null uuid and would be
        // unreachable through the API, since routes resolve on uuid.
        DB::table('violations')->whereNull('uuid')->orderBy('id')->each(function ($violation) {
            DB::table('violations')
                ->where('id', $violation->id)
                ->update(['uuid' => (string) Str::uuid()]);
        });

        Schema::table('violations', function (Blueprint $table) {
            $table->unique('uuid');
        });

        // The driver is only known once the ride has one, and an admin may
        // have to log a PV before that is settled.
        Schema::table('violations', function (Blueprint $table) {
            $table->foreignId('driver_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('violations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reported_by');
            $table->dropConstrainedForeignId('verified_by');
            $table->dropUnique(['uuid']);
            $table->dropColumn([
                'uuid',
                'review_status',
                'verified_at',
                'forwarded_at',
                'rejection_reason',
            ]);
        });
    }
};
