<?php

namespace Tests\Feature\Vtc;

use App\Models\User;
use App\Models\UserType;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ticket 01: the VTC schema installs cleanly, seeders are idempotent, the
 * module ships dark, and existing LCP rows keep their behaviour.
 *
 */
class VtcBaselineTest extends TestCase
{
    use RefreshDatabase;

    private function counts(): array
    {
        return collect([
            'vtc_categories', 'vtc_pricing_rules', 'vtc_brand_supplements', 'vtc_zones',
            'vtc_flat_rates', 'document_types', 'user_types', 'trip_types', 'license_types', 'permissions',
        ])->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    public function test_fresh_migrate_creates_the_vtc_tables(): void
    {
        foreach (['vtc_categories', 'vtc_pricing_rules', 'vtc_quotes', 'vtc_rides', 'vtc_provider_profiles',
            'vtc_flat_rates', 'payout_batches'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table {$table}");
        }
    }

    public function test_seeders_can_run_twice_without_error_or_duplicates(): void
    {
        $this->seed(DatabaseSeeder::class);
        $first = $this->counts();
        $this->assertGreaterThan(0, $first['vtc_categories']);
        $this->assertGreaterThan(0, $first['document_types']);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($first, $this->counts());
    }

    public function test_the_vtc_module_ships_dark_when_the_flag_is_off(): void
    {
        config(['lcp.vtc.enabled' => false, 'lcp.vtc.provider_onboarding_open' => false]);

        $client = User::factory()->create([
            'user_type_id' => UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false])->id,
        ]);

        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/vtc/') || $uri === 'api/vtc/status') {
                continue;
            }
            $path = '/'.preg_replace('/\{[^}]+\}/', (string) Str::uuid(), $uri);
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                foreach ([null, $client] as $user) {
                    $request = $user ? $this->actingAs($user, 'api') : $this;
                    $request->json($method, $path)->assertStatus(404)->assertJsonPath('success', false);
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(30, $checked, 'Expected to probe the whole /api/vtc surface');
    }

    public function test_status_endpoint_stays_reachable_and_reports_disabled(): void
    {
        config(['lcp.vtc.enabled' => false, 'lcp.vtc.provider_onboarding_open' => false]);

        $this->getJson('/api/vtc/status')->assertOk()->assertJsonPath('data.enabled', false);
    }
}
