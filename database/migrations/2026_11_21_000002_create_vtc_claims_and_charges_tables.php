<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Réclamations des chauffeurs (vtc_spec.md §5.10).
        Schema::create('vtc_driver_claims', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('vtc_ride_id')->constrained('vtc_rides')->onDelete('cascade');
            $table->foreignId('vtc_provider_profile_id')->constrained('vtc_provider_profiles')->onDelete('cascade');
            $table->enum('type', ['unpaid_cash', 'damage', 'behaviour', 'other']);
            $table->text('description');
            $table->decimal('amount_claimed', 10, 2)->nullable();
            $table->enum('status', ['submitted', 'accepted', 'rejected'])->default('submitted');
            $table->decimal('amount_granted', 10, 2)->nullable();
            $table->text('admin_response')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        // Amounts to take from a client's saved card: cancellation / no-show
        // fees, accepted claims (vtc_spec.md §7.4).
        Schema::create('vtc_client_charges', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('vtc_ride_id')->constrained('vtc_rides')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('vtc_driver_claim_id')->nullable()->constrained('vtc_driver_claims')->onDelete('set null');
            $table->enum('reason', ['cancellation_fee', 'no_show_fee', 'claim', 'other']);
            $table->string('description', 255)->nullable();
            $table->decimal('amount', 10, 2);
            $table->enum('status', ['pending', 'charged', 'failed', 'settled_manually', 'waived'])->default('pending');
            $table->foreignId('payment_id')->nullable()->constrained('payments')->onDelete('set null');
            $table->text('failure_message')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->foreignId('processed_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamps();

            $table->index('status');
            $table->unique(['vtc_ride_id', 'reason', 'vtc_driver_claim_id'], 'vtc_client_charge_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vtc_client_charges');
        Schema::dropIfExists('vtc_driver_claims');
    }
};
