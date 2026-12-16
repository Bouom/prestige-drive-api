<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One pricing rule per VTC category. Separate from pricing_rules / prix so
     * that changing VTC prices never alters LCP prices.
     *
     * Every nullable column falls back to the platform value:
     *   rate_per_km           → active Prix rate (Prix::getActiveRate())
     *   minimum_fare          → lcp.ride.minimum_fare
     *   included_minutes      → lcp.vtc.included_minutes
     *   rate_per_extra_minute → lcp.vtc.rate_per_extra_minute
     *   commission_rate       → lcp.ride.commission_rate
     */
    public function up(): void
    {
        Schema::create('vtc_pricing_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vtc_category_id')->unique()->constrained('vtc_categories')->onDelete('cascade');

            $table->decimal('multiplier', 4, 2)->default(1.00);
            $table->decimal('base_fee', 10, 2)->default(0.00);
            $table->decimal('rate_per_km', 6, 2)->nullable();
            $table->decimal('minimum_fare', 10, 2)->nullable();
            $table->unsignedInteger('included_minutes')->nullable();
            $table->decimal('rate_per_extra_minute', 6, 2)->nullable();
            $table->decimal('commission_rate', 5, 2)->nullable();

            $table->foreignId('updated_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vtc_pricing_rules');
    }
};
