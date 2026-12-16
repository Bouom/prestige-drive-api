<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What clients and visitors do on the platform (vtc_spec.md §8.3):
     * logins, simulations, bookings, and — only with cookie consent — page
     * visits. Separate from audit_logs, which records staff actions.
     * Kept lcp.activity.retention_months (13, CNIL guidance).
     */
    public function up(): void
    {
        Schema::create('activity_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->onDelete('cascade');
            // Random id kept by the browser after consent; links visits made
            // before login to the account.
            $table->char('visitor_id', 36)->nullable();
            $table->string('type', 50);
            $table->string('path', 500)->nullable();
            $table->json('payload')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
            $table->index(['visitor_id', 'created_at']);
            $table->index(['type', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_events');
    }
};
