<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * VTC vehicle categories (ECO, Électrique, Berline, Berline affaires,
     * Prestige, Van). Admin-editable; seeded by VtcSeeder.
     */
    public function up(): void
    {
        Schema::create('vtc_categories', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            $table->unsignedTinyInteger('max_passengers');
            $table->unsignedTinyInteger('max_luggage');
            $table->string('image_url', 500)->nullable();

            // Only vehicles with fuel_type = electric can serve this category.
            $table->boolean('is_electric_only')->default(false);
            $table->boolean('allows_brand_choice')->default(true);
            $table->boolean('allows_mise_a_disposition')->default(false);
            $table->boolean('is_popular')->default(false);

            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vtc_categories');
    }
};
