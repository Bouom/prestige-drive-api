<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * VTC simulations. No account required, but email and phone are
     * mandatory so admin can re-contact the lead.
     */
    public function up(): void
    {
        Schema::create('vtc_quotes', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->onDelete('set null');

            // Contact (always stored, even for logged-in clients)
            $table->string('email', 255);
            $table->string('phone', 30);

            // Type: derived server-side from scheduled_at
            $table->enum('ride_type', ['immediate', 'scheduled']);

            // Route
            $table->text('pickup_address');
            $table->decimal('pickup_latitude', 10, 8);
            $table->decimal('pickup_longitude', 11, 8);
            $table->text('dropoff_address');
            $table->decimal('dropoff_latitude', 10, 8);
            $table->decimal('dropoff_longitude', 11, 8);

            // Timing
            $table->dateTime('scheduled_at');
            $table->boolean('requires_date_confirmation')->default(false);
            $table->enum('return_type', ['none', 'same_day', 'other_day'])->default('none');
            $table->dateTime('return_scheduled_at')->nullable();

            // Passengers & luggage
            $table->unsignedTinyInteger('passenger_count')->default(1);
            $table->unsignedTinyInteger('luggage_cabin')->default(0);
            $table->unsignedTinyInteger('luggage_hold')->default(0);
            $table->boolean('booking_for_other')->default(false);
            $table->string('passenger_name', 150)->nullable();
            $table->string('passenger_phone', 30)->nullable();

            // Server-measured route (both legs for a round trip)
            $table->decimal('estimated_distance_km', 8, 2);
            $table->unsignedInteger('estimated_duration_min');

            // Pricing: one entry per category, as shown to the client
            $table->string('discount_code', 50)->nullable();
            $table->string('customer_type', 20)->nullable();
            $table->json('prices');

            // Client's choice
            $table->foreignId('selected_vtc_category_id')->nullable()->constrained('vtc_categories')->onDelete('set null');
            $table->foreignId('selected_vehicle_brand_id')->nullable()->constrained('vehicle_brands')->onDelete('set null');
            $table->json('selected_pricing')->nullable();
            $table->decimal('selected_price', 10, 2)->nullable();
            $table->timestamp('selected_at')->nullable();

            $table->boolean('accepts_marketing')->default(false);

            // Conversion (vtc_rides arrives in phase 2)
            $table->unsignedBigInteger('converted_to_vtc_ride_id')->nullable();

            $table->string('ip_address', 45)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
            $table->index('email');
            $table->index('created_at');
            $table->index('converted_to_vtc_ride_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vtc_quotes');
    }
};
