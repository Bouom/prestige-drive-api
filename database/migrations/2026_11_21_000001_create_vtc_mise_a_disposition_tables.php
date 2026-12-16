<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mise à disposition (vtc_spec.md §4.6): a quote request with stops,
     * priced by hand, then booked as a `vtc_rides` row of ride_type `mad`.
     */
    public function up(): void
    {
        Schema::create('vtc_mad_requests', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('reference', 30)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->onDelete('set null');
            $table->string('contact_name', 150);
            $table->string('email', 255);
            $table->string('phone', 30);

            $table->foreignId('vtc_category_id')->constrained('vtc_categories')->onDelete('restrict');
            $table->text('start_address');
            $table->decimal('start_latitude', 10, 8);
            $table->decimal('start_longitude', 11, 8);
            $table->dateTime('start_at');
            $table->dateTime('end_at')->nullable();
            $table->unsignedTinyInteger('passenger_count')->default(1);
            $table->text('details')->nullable();

            $table->enum('status', ['new', 'quoted', 'accepted', 'declined', 'cancelled'])->default('new');
            $table->decimal('quoted_price', 10, 2)->nullable();
            $table->text('quote_message')->nullable();
            $table->timestamp('quoted_at')->nullable();
            $table->foreignId('quoted_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('quote_valid_until')->nullable();
            $table->text('decline_reason')->nullable();
            $table->text('admin_notes')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('start_at');
        });

        Schema::create('vtc_mad_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vtc_mad_request_id')->constrained('vtc_mad_requests')->onDelete('cascade');
            $table->unsignedTinyInteger('position');
            $table->text('address');
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->string('purpose', 255)->nullable();
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->dateTime('departure_at')->nullable();
            $table->boolean('is_final')->default(false);
            $table->timestamps();
        });

        // A driver asking for a locked mise à disposition (spec: by reference).
        Schema::create('vtc_mad_driver_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vtc_ride_id')->constrained('vtc_rides')->onDelete('cascade');
            $table->foreignId('vtc_provider_profile_id')->constrained('vtc_provider_profiles')->onDelete('cascade');
            $table->text('message')->nullable();
            $table->timestamps();

            $table->unique(['vtc_ride_id', 'vtc_provider_profile_id'], 'vtc_mad_driver_request_unique');
        });

        DB::statement("ALTER TABLE vtc_rides MODIFY ride_type ENUM('immediate', 'scheduled', 'mad') NOT NULL");

        Schema::table('vtc_rides', function (Blueprint $table) {
            $table->foreignId('vtc_mad_request_id')->nullable()->after('vtc_quote_id')
                ->constrained('vtc_mad_requests')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('vtc_rides', fn (Blueprint $table) => $table->dropConstrainedForeignId('vtc_mad_request_id'));
        DB::statement("ALTER TABLE vtc_rides MODIFY ride_type ENUM('immediate', 'scheduled') NOT NULL");

        Schema::dropIfExists('vtc_mad_driver_requests');
        Schema::dropIfExists('vtc_mad_stops');
        Schema::dropIfExists('vtc_mad_requests');
    }
};
