<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * VTC bookings. A separate table from `rides` on purpose: every LCP query
     * (driver pool, admin lists, statistics, ledgers) stays untouched.
     */
    public function up(): void
    {
        Schema::create('vtc_rides', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            // Kept for traceability (tax authorities, police): never reused.
            $table->string('booking_reference', 30)->unique();
            $table->foreignId('vtc_quote_id')->nullable()->constrained('vtc_quotes')->onDelete('set null');

            // Parties
            $table->foreignId('customer_id')->constrained('users')->onDelete('restrict');
            $table->foreignId('company_id')->nullable()->constrained('companies')->onDelete('set null');
            $table->foreignId('driver_id')->nullable()->constrained('driver_profiles')->onDelete('set null');
            $table->foreignId('driver_company_id')->nullable()->constrained('companies')->onDelete('set null');
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->onDelete('set null');

            // What was ordered
            $table->enum('ride_type', ['immediate', 'scheduled']);
            $table->foreignId('vtc_category_id')->constrained('vtc_categories')->onDelete('restrict');
            $table->foreignId('vehicle_brand_id')->nullable()->constrained('vehicle_brands')->onDelete('set null');

            // Route
            $table->text('pickup_address');
            $table->decimal('pickup_latitude', 10, 8);
            $table->decimal('pickup_longitude', 11, 8);
            $table->text('dropoff_address');
            $table->decimal('dropoff_latitude', 10, 8);
            $table->decimal('dropoff_longitude', 11, 8);
            $table->decimal('estimated_distance_km', 8, 2);
            $table->unsignedInteger('estimated_duration_min');

            // Timing
            $table->dateTime('scheduled_at');
            $table->boolean('requires_date_confirmation')->default(false);
            $table->enum('return_type', ['none', 'same_day', 'other_day'])->default('none');
            $table->dateTime('return_scheduled_at')->nullable();

            // Passengers
            $table->unsignedTinyInteger('passenger_count')->default(1);
            $table->unsignedTinyInteger('luggage_cabin')->default(0);
            $table->unsignedTinyInteger('luggage_hold')->default(0);
            $table->boolean('booking_for_other')->default(false);
            $table->string('passenger_name', 150)->nullable();
            $table->string('passenger_phone', 30)->nullable();
            $table->text('customer_notes')->nullable();

            // Money — server-derived, frozen at booking
            $table->decimal('fare', 10, 2);
            $table->decimal('brand_supplement', 10, 2)->default(0);
            $table->string('discount_code', 50)->nullable();
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->decimal('subtotal', 10, 2);
            $table->decimal('taxes', 10, 2);
            $table->decimal('final_price', 10, 2);
            $table->decimal('platform_fee', 10, 2);
            $table->decimal('driver_earnings', 10, 2);
            $table->json('pricing');

            // Payment
            $table->enum('payment_channel', ['card', 'cash']);
            $table->enum('payment_status', ['pending', 'paid', 'refunded', 'failed'])->default('pending');
            $table->decimal('amount_paid', 10, 2)->default(0);

            // Lifecycle
            $table->enum('status', [
                'pending_payment', 'awaiting_driver', 'on_hold', 'assigned',
                'driver_en_route', 'arrived', 'in_progress', 'completed',
                'cancelled_by_client', 'cancelled_by_driver', 'cancelled_by_admin', 'no_show',
            ])->default('pending_payment');
            // Admin block: visible, but no driver may take it.
            $table->boolean('is_blocked')->default(false);

            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamp('cancellation_requested_at')->nullable();
            $table->foreignId('cancellation_requested_by')->nullable()->constrained('users')->onDelete('set null');

            // Notification cadence (decision Q7): T-24 h details, T-12 h reminder / escalation
            $table->timestamp('details_sent_at')->nullable();
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamp('no_driver_alert_sent_at')->nullable();

            $table->timestamp('terms_accepted_at')->nullable();
            $table->boolean('accepts_marketing')->default(false);
            $table->text('admin_notes')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('customer_id');
            $table->index('driver_id');
            $table->index(['status', 'scheduled_at']);
            $table->index('scheduled_at');
            $table->index('payment_status');
        });

        Schema::table('vtc_quotes', function (Blueprint $table) {
            $table->foreign('converted_to_vtc_ride_id')->references('id')->on('vtc_rides')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('vtc_quotes', function (Blueprint $table) {
            $table->dropForeign(['converted_to_vtc_ride_id']);
        });

        Schema::dropIfExists('vtc_rides');
    }
};
