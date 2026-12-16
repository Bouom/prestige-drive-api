<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which service a promo code is valid for: lcp (driver-only), vtc, or all.
     * Defaults to lcp so every existing code keeps its current behaviour.
     */
    public function up(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->string('service_scope', 10)->default('lcp')->after('target_type');
            $table->index('service_scope');
        });
    }

    public function down(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropIndex(['service_scope']);
            $table->dropColumn('service_scope');
        });
    }
};
