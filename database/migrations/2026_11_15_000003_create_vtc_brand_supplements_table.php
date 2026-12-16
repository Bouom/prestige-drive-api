<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Supplement added to a VTC fare when the client asks for a specific
     * brand (Mercedes, BMW, Audi, Tesla…) in a given category. Amount set by
     * admin, editable at any time.
     */
    public function up(): void
    {
        Schema::create('vtc_brand_supplements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vtc_category_id')->constrained('vtc_categories')->onDelete('cascade');
            $table->foreignId('vehicle_brand_id')->constrained('vehicle_brands')->onDelete('cascade');
            $table->decimal('amount', 10, 2)->default(0.00);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['vtc_category_id', 'vehicle_brand_id']);
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vtc_brand_supplements');
    }
};
