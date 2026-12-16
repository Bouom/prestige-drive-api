<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A VTC driver's working session: the vehicle he drives today (spec:
     * chosen at each connection among his validated vehicles), and whether
     * he is online. Position columns serve immediate-ride dispatch (phase 6).
     */
    public function up(): void
    {
        Schema::table('vtc_provider_profiles', function (Blueprint $table) {
            $table->foreignId('selected_vtc_vehicle_profile_id')->nullable()->after('activity_departments')
                ->constrained('vtc_vehicle_profiles')->onDelete('set null');
            $table->boolean('is_online')->default(false)->after('selected_vtc_vehicle_profile_id');
            $table->timestamp('online_at')->nullable()->after('is_online');
            $table->decimal('current_latitude', 10, 8)->nullable()->after('online_at');
            $table->decimal('current_longitude', 11, 8)->nullable()->after('current_latitude');
            $table->timestamp('location_updated_at')->nullable()->after('current_longitude');

            $table->index(['is_online', 'status']);
        });

        Schema::table('vtc_rides', function (Blueprint $table) {
            $table->text('start_comment')->nullable()->after('admin_notes');
            $table->text('end_comment')->nullable()->after('start_comment');
            $table->foreignId('assigned_by')->nullable()->after('accepted_at')->constrained('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('vtc_rides', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_by');
            $table->dropColumn(['start_comment', 'end_comment']);
        });

        Schema::table('vtc_provider_profiles', function (Blueprint $table) {
            $table->dropIndex(['is_online', 'status']);
            $table->dropConstrainedForeignId('selected_vtc_vehicle_profile_id');
            $table->dropColumn(['is_online', 'online_at', 'current_latitude', 'current_longitude', 'location_updated_at']);
        });
    }
};
