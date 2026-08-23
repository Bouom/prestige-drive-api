<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How the client settles the fare, as opposed to `payment_type` which
     * says how much of it is settled up front.
     *
     * 'cash' and 'cheque' mean the money goes straight to the driver and
     * never reaches LCP's Stripe account, so LCP has to recover its share
     * from him afterwards — tracked on the driver ledger.
     */
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->enum('payment_channel', ['card', 'cash', 'cheque'])
                ->default('card')
                ->after('payment_type');

            // Filled when the driver declares he received the money.
            $table->timestamp('driver_collected_at')->nullable()->after('amount_paid');
            $table->decimal('driver_collected_amount', 10, 2)->nullable()->after('driver_collected_at');
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->dropColumn(['payment_channel', 'driver_collected_at', 'driver_collected_amount']);
        });
    }
};
