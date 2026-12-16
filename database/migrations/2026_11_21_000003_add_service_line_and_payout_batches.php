<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One account per driver for both services (decision Q9): VTC entries go
     * into driver_ledger_entries tagged service_line = vtc. Existing rows
     * default to lcp, so every LCP balance and screen is unchanged.
     *
     * Payout batches: every two weeks, what LCP owes each settlement account
     * (driver or société), split LCP / VTC, validated then paid by accounting.
     */
    public function up(): void
    {
        Schema::table('driver_ledger_entries', function (Blueprint $table) {
            $table->string('service_line', 10)->default('lcp')->after('ride_id');
            $table->foreignId('vtc_ride_id')->nullable()->after('service_line')->constrained('vtc_rides')->onDelete('set null');

            $table->index('service_line');
            $table->unique(['vtc_ride_id', 'type']);
        });

        Schema::create('payout_batches', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->date('period_start');
            $table->date('period_end');
            $table->enum('status', ['draft', 'validated', 'paid', 'cancelled'])->default('draft');
            $table->decimal('total_lcp', 12, 2)->default(0);
            $table->decimal('total_vtc', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->foreignId('validated_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('validated_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('payout_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payout_batch_id')->constrained('payout_batches')->onDelete('cascade');
            $table->enum('account_type', ['driver', 'company']);
            $table->foreignId('driver_profile_id')->nullable()->constrained('driver_profiles')->onDelete('set null');
            $table->foreignId('company_id')->nullable()->constrained('companies')->onDelete('set null');
            $table->string('name', 255);
            $table->string('iban', 34)->nullable();
            $table->decimal('amount_lcp', 10, 2)->default(0);
            $table->decimal('amount_vtc', 10, 2)->default(0);
            $table->decimal('total', 10, 2);
            // Per driver and per service, so paying writes one ledger entry each.
            $table->json('breakdown');
            $table->enum('status', ['pending', 'paid', 'excluded'])->default('pending');
            $table->string('external_reference', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_batch_items');
        Schema::dropIfExists('payout_batches');

        Schema::table('driver_ledger_entries', function (Blueprint $table) {
            // The foreign key must go before the unique index it leans on.
            $table->dropForeign(['vtc_ride_id']);
            $table->dropUnique(['vtc_ride_id', 'type']);
            $table->dropIndex(['service_line']);
            $table->dropColumn(['vtc_ride_id', 'service_line']);
        });
    }
};
