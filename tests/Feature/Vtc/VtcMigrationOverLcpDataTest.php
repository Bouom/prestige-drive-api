<?php

namespace Tests\Feature\Vtc;

use App\Models\DriverProfile;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ticket 01: applying the VTC migrations over a database that already holds
 * LCP rows must leave those rows behaving exactly as before.
 *
 * Real migrations (DDL cannot live in a transaction), so no RefreshDatabase:
 * the schema is rebuilt fresh before and after.
 */
class VtcMigrationOverLcpDataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh');
    }

    protected function tearDown(): void
    {
        Artisan::call('migrate:fresh');
        parent::tearDown();
    }

    public function test_migrations_over_pre_vtc_lcp_rows_leave_their_behaviour_unchanged(): void
    {
        // Back to the state before the first VTC migration (2026_11_15_*).
        $vtc = collect(glob(database_path('migrations/2026_1[12]_*.php')))->count();
        $this->assertGreaterThan(10, $vtc);
        Artisan::call('migrate:rollback', ['--step' => $vtc]);
        $this->assertFalse(Schema::hasColumn('promo_codes', 'service_scope'));

        // Rows as the live LCP app wrote them, before VTC existed.
        $now = now();
        $adminType = DB::table('user_types')->insertGetId(['name' => 'admin', 'display_name' => 'Admin', 'is_admin' => true, 'created_at' => $now, 'updated_at' => $now]);
        $driverType = DB::table('user_types')->insertGetId(['name' => 'driver', 'display_name' => 'Chauffeur', 'is_admin' => false, 'created_at' => $now, 'updated_at' => $now]);
        $license = DB::table('license_types')->insertGetId(['code' => 'B', 'name' => 'Permis B', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        $userUuid = (string) Str::uuid();
        $user = fn (int $type, string $email, ?string $uuid = null) => DB::table('users')->insertGetId([
            'uuid' => $uuid ?? (string) Str::uuid(), 'user_type_id' => $type, 'first_name' => 'A', 'last_name' => 'B',
            'email' => $email, 'password' => bcrypt('x'), 'email_verified_at' => $now, 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $adminId = $user($adminType, 'admin@example.com');
                $driverId = DB::table('driver_profiles')->insertGetId([
            'user_id' => $user($driverType, 'driver@example.com', $userUuid), 'license_type_id' => $license,
            'license_number' => 'LIC-1', 'employment_type' => 'independent', 'is_verified' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $promoId = DB::table('promo_codes')->insertGetId([
            'code' => 'OLD10', 'discount_type' => 'percentage', 'discount_value' => 10, 'target_type' => 'all',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('driver_ledger_entries')->insert([
            'driver_profile_id' => $driverId, 'type' => 'payout_due', 'amount' => 42.50, 'currency' => 'EUR',
            'status' => 'confirmed', 'occurred_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        Artisan::call('migrate');

        // Stored defaults.
        $this->assertSame('lcp', DB::table('promo_codes')->where('id', $promoId)->value('service_scope'));
        $this->assertSame('lcp', DB::table('driver_ledger_entries')->where('driver_profile_id', $driverId)->value('service_line'));
        $this->assertNull(DB::table('driver_profiles')->where('id', $driverId)->value('blocked_at'));

        // External behaviour through the API.
        $admin = User::find($adminId);
        $this->actingAs($admin, 'api')->getJson("/api/admin/driver-ledger/{$userUuid}")
            ->assertOk()
            ->assertJsonCount(1, 'data.entries.data')
            ->assertJsonPath('data.entries.data.0.type', 'payout_due');

        $this->actingAs($admin, 'api')->getJson("/api/admin/promo-codes/OLD10")->assertOk();
        $this->assertTrue(PromoCode::find($promoId)->isApplicableTo(null, 'individual', 'lcp'));
        $this->assertFalse(PromoCode::find($promoId)->isApplicableTo(null, 'individual', 'vtc'));
        $this->assertTrue(DriverProfile::operational()->whereKey($driverId)->exists());
    }
}
