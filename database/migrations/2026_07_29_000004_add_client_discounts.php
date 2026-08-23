<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two levels of discount, per Thierry:
     *   - a standing percentage on a given client's account
     *   - a promo code created for one client in particular
     *
     * The all-clients discount lives in `app_settings` under
     * `global_discount_percentage`, so it needs no column.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('discount_percentage', 5, 2)->nullable()->after('is_verified');
        });

        Schema::table('promo_codes', function (Blueprint $table) {
            // When set, only this client may use the code.
            $table->foreignId('user_id')->nullable()->after('target_type')
                ->constrained('users')->onDelete('cascade');

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('discount_percentage');
        });
    }
};
