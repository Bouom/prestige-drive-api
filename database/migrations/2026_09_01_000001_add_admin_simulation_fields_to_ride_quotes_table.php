<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('ride_quotes', function (Blueprint $table) {
            $table->foreignId('created_by_admin_id')->nullable()->after('user_id')->constrained('users')->onDelete('set null');
            $table->decimal('rate_per_km', 8, 2)->nullable()->after('estimated_price');
            $table->decimal('return_fee', 8, 2)->nullable()->after('rate_per_km');
            $table->string('discount_authorized_by', 150)->nullable()->after('discount_amount');
            $table->json('pricing_breakdown')->nullable()->after('discount_authorized_by');

            $table->index('created_by_admin_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ride_quotes', function (Blueprint $table) {
            $table->dropForeign(['created_by_admin_id']);
            $table->dropIndex(['created_by_admin_id']);
            $table->dropColumn([
                'created_by_admin_id',
                'rate_per_km',
                'return_fee',
                'discount_authorized_by',
                'pricing_breakdown',
            ]);
        });
    }
};
