<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Forfaits (fixed prices between two zones, e.g. Paris rive gauche ↔
     * Roissy CDG) and étapes (intermediate stops on a VTC ride).
     *
     * Zones carry a country and forfaits a currency from the start: the
     * service launches in France but is meant to open other countries.
     */
    public function up(): void
    {
        Schema::create('vtc_zones', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('name', 150);
            $table->char('country_code', 2)->default('FR');
            // postal_codes: a list of codes (Paris rive gauche = 75005, 75006…);
            // radius: a point and a radius (an airport is not a postal code).
            $table->enum('kind', ['postal_codes', 'radius']);
            $table->json('postal_codes')->nullable();
            $table->string('address', 500)->nullable();
            $table->decimal('center_latitude', 10, 8)->nullable();
            $table->decimal('center_longitude', 11, 8)->nullable();
            $table->decimal('radius_km', 6, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'kind']);
        });

        Schema::create('vtc_flat_rates', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('origin_zone_id')->constrained('vtc_zones')->onDelete('cascade');
            $table->foreignId('destination_zone_id')->constrained('vtc_zones')->onDelete('cascade');
            // Paris ↔ Roissy: the same price in both directions unless turned off.
            $table->boolean('bidirectional')->default(true);
            // Client price TTC for a category of multiplier 1.00 (Eco); other
            // categories follow their multiplier unless given their own price.
            $table->decimal('price', 10, 2);
            $table->char('currency', 3)->default('EUR');
            $table->json('category_prices')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['origin_zone_id', 'destination_zone_id'], 'vtc_flat_rate_route_unique');
        });

        // "Globe %": raise or lower VTC prices by day and time, e.g. +20 %
        // Friday 18:00–23:00, −10 % Sunday morning. Percent is signed.
        Schema::create('vtc_price_adjustments', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('name', 150);
            $table->decimal('percent', 5, 2);
            // ISO days 1 (Monday) … 7 (Sunday).
            $table->json('days');
            $table->time('start_time');
            // An end before the start runs past midnight (22:00 → 06:00).
            $table->time('end_time');
            $table->enum('applies_to', ['all', 'flat_rate', 'meter'])->default('all');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Étapes: [{address, latitude, longitude}, …] between pickup and drop-off.
        Schema::table('vtc_quotes', function (Blueprint $table) {
            $table->json('stops')->nullable()->after('dropoff_longitude');
        });

        Schema::table('vtc_rides', function (Blueprint $table) {
            $table->json('stops')->nullable()->after('dropoff_longitude');
        });
    }

    public function down(): void
    {
        Schema::table('vtc_rides', fn (Blueprint $table) => $table->dropColumn('stops'));
        Schema::table('vtc_quotes', fn (Blueprint $table) => $table->dropColumn('stops'));
        Schema::dropIfExists('vtc_price_adjustments');
        Schema::dropIfExists('vtc_flat_rates');
        Schema::dropIfExists('vtc_zones');
    }
};
