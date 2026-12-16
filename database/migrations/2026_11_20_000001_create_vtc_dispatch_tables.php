<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Immediate rides: offers made to drivers one at a time (vtc_spec.md
     * §5.7bis), and the cancellation / no-show figures of §6.4.
     */
    public function up(): void
    {
        Schema::create('vtc_dispatch_offers', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('vtc_ride_id')->constrained('vtc_rides')->onDelete('cascade');
            $table->foreignId('vtc_provider_profile_id')->constrained('vtc_provider_profiles')->onDelete('cascade');
            $table->foreignId('vtc_vehicle_profile_id')->nullable()->constrained('vtc_vehicle_profiles')->onDelete('set null');
            $table->unsignedTinyInteger('attempt');
            $table->decimal('distance_km', 8, 2)->nullable();
            $table->timestamp('expires_at');
            $table->enum('response', ['accepted', 'declined', 'expired', 'cancelled'])->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['vtc_provider_profile_id', 'response']);
            $table->index(['vtc_ride_id', 'response']);
            $table->index('expires_at');
        });

        Schema::table('vtc_rides', function (Blueprint $table) {
            $table->enum('dispatch_status', ['searching', 'offered', 'published'])->nullable()->after('is_blocked');
            $table->unsignedTinyInteger('dispatch_attempts')->default(0)->after('dispatch_status');
            $table->timestamp('dispatch_started_at')->nullable()->after('dispatch_attempts');
            // Immediate ride nobody accepted: open to every driver on the marketplace.
            $table->timestamp('published_to_marketplace_at')->nullable()->after('dispatch_started_at');
            $table->timestamp('arrived_at')->nullable()->after('accepted_at');
            $table->decimal('cancellation_fee', 10, 2)->default(0)->after('cancellation_reason');
        });
    }

    public function down(): void
    {
        Schema::table('vtc_rides', function (Blueprint $table) {
            $table->dropColumn(['dispatch_status', 'dispatch_attempts', 'dispatch_started_at', 'published_to_marketplace_at', 'arrived_at', 'cancellation_fee']);
        });

        Schema::dropIfExists('vtc_dispatch_offers');
    }
};
