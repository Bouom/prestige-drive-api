<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->enum('payment_type', ['none', 'advance', 'full'])->default('none')->after('final_price');
            $table->decimal('advance_amount', 10, 2)->nullable()->after('payment_type');
            $table->decimal('amount_paid', 10, 2)->default(0)->after('advance_amount');
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->dropColumn(['payment_type', 'advance_amount', 'amount_paid']);
        });
    }
};
