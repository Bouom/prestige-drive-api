<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * VTC enrolment of drivers and companies (vtc_spec.md §5). Separate from
     * driver_profiles.is_verified / companies.is_verified: being approved for
     * the LCP module says nothing about the VTC one, and vice versa.
     *
     * provider_type:
     *   independent    — a driver_profile working on his own (statut + driver documents)
     *   company        — a société (statut documents + gérant / associés)
     *   company_driver — a driver employed by an enrolled société (driver documents only)
     */
    public function up(): void
    {
        Schema::create('vtc_provider_profiles', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->enum('provider_type', ['independent', 'company', 'company_driver']);
            $table->foreignId('driver_profile_id')->nullable()->unique()->constrained('driver_profiles')->onDelete('cascade');
            $table->foreignId('company_id')->nullable()->constrained('companies')->onDelete('cascade');

            $table->enum('status', ['draft', 'under_review', 'active', 'rejected', 'blocked'])->default('draft');

            // Statut (independent and company)
            $table->string('legal_name', 255)->nullable();
            $table->string('initials', 20)->nullable();
            $table->string('legal_form', 50)->nullable();
            $table->string('siret', 20)->nullable();
            $table->string('rcs_number', 50)->nullable();
            $table->string('rcs_city', 100)->nullable();
            $table->string('business_address', 255)->nullable();
            $table->string('business_postal_code', 20)->nullable();
            $table->string('business_city', 100)->nullable();
            $table->string('business_phone', 30)->nullable();
            // Département codes ("75", "92", "2A"…); the 100 km reach is applied around them.
            $table->json('activity_departments')->nullable();

            $table->timestamp('terms_accepted_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('activated_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('blocked_at')->nullable();
            $table->text('block_reason')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['provider_type', 'status']);
            $table->index('company_id');
        });

        // Categories an admin allows the provider to serve (decision §5.3).
        Schema::create('vtc_provider_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vtc_provider_profile_id')->constrained('vtc_provider_profiles')->onDelete('cascade');
            $table->foreignId('vtc_category_id')->constrained('vtc_categories')->onDelete('cascade');
            $table->timestamps();

            $table->unique(['vtc_provider_profile_id', 'vtc_category_id'], 'vtc_provider_category_unique');
        });

        // Gérant, co-gérants and associés holding 25 % or more (company only).
        Schema::create('vtc_company_associates', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('vtc_provider_profile_id')->constrained('vtc_provider_profiles')->onDelete('cascade');
            $table->enum('role', ['gerant', 'co_gerant', 'associe', 'representant']);
            $table->enum('person_type', ['physique', 'morale'])->default('physique');
            $table->string('first_name', 100)->nullable();
            $table->string('last_name', 150);
            $table->date('birth_date')->nullable();
            $table->string('birth_place', 150)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('phone', 30)->nullable();
            $table->decimal('share_percent', 5, 2)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // VTC state of a vehicle. The vehicle itself stays in `vehicles`.
        Schema::create('vtc_vehicle_profiles', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('vehicle_id')->unique()->constrained('vehicles')->onDelete('cascade');
            $table->foreignId('vtc_provider_profile_id')->constrained('vtc_provider_profiles')->onDelete('cascade');
            $table->enum('body_type', ['citadine', 'break', 'suv', 'berline', 'van', 'autre']);
            $table->unsignedSmallInteger('first_registration_year')->nullable();
            $table->date('insurance_valid_from')->nullable();
            $table->date('insurance_valid_until')->nullable();
            $table->enum('status', ['pending_review', 'validated', 'rejected', 'blocked'])->default('pending_review');
            $table->text('rejection_reason')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->foreignId('validated_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('blocked_at')->nullable();
            $table->text('block_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['vtc_provider_profile_id', 'status']);
        });

        Schema::create('vtc_vehicle_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vtc_vehicle_profile_id')->constrained('vtc_vehicle_profiles')->onDelete('cascade');
            $table->foreignId('vtc_category_id')->constrained('vtc_categories')->onDelete('cascade');
            $table->timestamps();

            $table->unique(['vtc_vehicle_profile_id', 'vtc_category_id'], 'vtc_vehicle_category_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vtc_vehicle_categories');
        Schema::dropIfExists('vtc_vehicle_profiles');
        Schema::dropIfExists('vtc_company_associates');
        Schema::dropIfExists('vtc_provider_categories');
        Schema::dropIfExists('vtc_provider_profiles');
    }
};
