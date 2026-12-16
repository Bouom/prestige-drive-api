<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vtc_ride_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vtc_ride_id')->constrained('vtc_rides')->onDelete('cascade');
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->foreignId('changed_by')->nullable()->constrained('users')->onDelete('set null');
            $table->enum('changed_by_type', ['customer', 'driver', 'admin', 'system']);
            $table->text('reason')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('vtc_ride_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vtc_ride_status_history');
    }
};
