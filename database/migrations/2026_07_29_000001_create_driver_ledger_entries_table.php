<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Running account between LCP and each driver.
     *
     * `amount` is signed from the driver's point of view:
     *   positive => LCP owes the driver
     *   negative => the driver owes LCP
     *
     * The balance is the sum of the entries, so a driver who was paid
     * directly by the client in cash ends up negative by LCP's commission,
     * which is exactly the amount to recover from him.
     */
    public function up(): void
    {
        Schema::create('driver_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_profile_id')->constrained('driver_profiles')->onDelete('restrict');
            $table->foreignId('ride_id')->nullable()->constrained('rides')->onDelete('set null');

            $table->enum('type', [
                'payout_due',       // + ride completed, his share of the fare
                'cash_collected',   // - fare handed to the driver in cash by the client
                'cheque_collected', // - fare handed to the driver by cheque
                'payout_paid',      // - LCP transferred his earnings to him
                'driver_refund',    // + LCP owes him back
                'driver_debit',     // + LCP took the money off his card / RIB
                'adjustment',       // either sign, manual correction
            ]);

            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('EUR');

            $table->enum('status', ['pending', 'confirmed'])->default('confirmed');

            // Stripe id, virement reference, cheque number...
            $table->string('external_reference', 255)->nullable();

            $table->foreignId('recorded_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('occurred_at')->useCurrent();
            $table->text('notes')->nullable();

            $table->timestamps();

            // One automatic entry of a given kind per ride, so replaying
            // complete() or mark-driver-paid cannot double the balance.
            $table->unique(['ride_id', 'type']);

            $table->index('driver_profile_id');
            $table->index(['driver_profile_id', 'type']);
            $table->index('status');
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_ledger_entries');
    }
};
