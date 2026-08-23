<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->timestamp('driver_paid_at')->nullable()->after('driver_earnings');
            $table->foreignId('driver_paid_by')->nullable()->after('driver_paid_at')
                ->constrained('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->dropConstrainedForeignId('driver_paid_by');
            $table->dropColumn('driver_paid_at');
        });
    }
};
