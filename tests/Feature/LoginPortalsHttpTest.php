<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * One login page per account type. The page tells the API which portal it
 * is (`portal`); the API refuses an account that does not belong there, with
 * the same answer as a wrong password so it never reveals what an email is.
 */
class LoginPortalsHttpTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSED = 'Identifiants non valides.';

    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['lcp.strict_portals' => false]);
        app(\Laravel\Passport\ClientRepository::class)->createPersonalAccessGrantClient('Test personal access', 'users');

        $types = [
            'client' => UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false, 'is_driver' => false]),
            'driver' => UserType::firstOrCreate(['name' => 'driver'], ['display_name' => 'Chauffeur', 'is_admin' => false, 'is_driver' => true]),
            'company' => UserType::firstOrCreate(['name' => 'company'], ['display_name' => 'Société', 'is_admin' => false, 'is_driver' => false]),
            'admin' => UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true, 'is_driver' => false]),
        ];

        foreach ($types as $name => $type) {
            $this->users[$name] = User::factory()->create([
                'user_type_id' => $type->id,
                'email' => "$name@example.com",
            ]);
        }
    }

    private function login(string $as, ?string $portal)
    {
        return $this->postJson('/api/auth/login', array_filter([
            'email' => $this->users[$as]->email,
            'password' => 'password',
            'portal' => $portal,
        ]));
    }

    public function test_each_account_type_can_use_its_own_portal(): void
    {
        foreach (['client', 'driver', 'company', 'admin'] as $type) {
            $this->login($type, $type)->assertOk()->assertJsonPath('success', true);
        }
    }

    public function test_the_admin_portal_refuses_every_other_account_type(): void
    {
        foreach (['client', 'driver', 'company'] as $type) {
            $this->login($type, 'admin')
                ->assertStatus(401)
                ->assertJsonPath('message', self::REFUSED)
                ->assertJsonMissingPath('data.token');
        }
    }

    public function test_the_driver_and_company_portals_refuse_accounts_that_do_not_belong(): void
    {
        $this->login('client', 'driver')->assertStatus(401)->assertJsonPath('message', self::REFUSED);
        $this->login('admin', 'driver')->assertStatus(401)->assertJsonPath('message', self::REFUSED);
        $this->login('client', 'company')->assertStatus(401)->assertJsonPath('message', self::REFUSED);
        $this->login('driver', 'company')->assertStatus(401)->assertJsonPath('message', self::REFUSED);
        $this->login('admin', 'company')->assertStatus(401)->assertJsonPath('message', self::REFUSED);
    }

    public function test_the_client_portal_refuses_admins_but_a_driver_can_also_be_a_client(): void
    {
        $this->login('admin', 'client')->assertStatus(401)->assertJsonPath('message', self::REFUSED);
        $this->login('driver', 'client')->assertOk();
        $this->login('company', 'client')->assertOk();
    }

    public function test_a_refusal_looks_exactly_like_a_wrong_password(): void
    {
        $wrongPortal = $this->login('client', 'admin');
        $wrongPassword = $this->postJson('/api/auth/login', [
            'email' => 'client@example.com', 'password' => 'not-the-password', 'portal' => 'admin',
        ]);

        $this->assertSame($wrongPassword->status(), $wrongPortal->status());
        $this->assertSame($wrongPassword->json('message'), $wrongPortal->json('message'));
    }

    public function test_without_a_portal_the_old_behaviour_stays_until_strict_mode_is_on(): void
    {
        $this->login('admin', null)->assertOk();
        $this->login('client', null)->assertOk();
    }

    public function test_in_strict_mode_a_missing_portal_is_the_client_portal(): void
    {
        config(['lcp.strict_portals' => true]);

        $this->login('admin', null)->assertStatus(401)->assertJsonPath('message', self::REFUSED);
        $this->login('client', null)->assertOk();
        $this->login('admin', 'admin')->assertOk();
    }

    public function test_an_unknown_portal_is_rejected(): void
    {
        $this->login('client', 'superuser')->assertStatus(422)->assertJsonValidationErrors('portal');
    }

    public function test_a_wrong_portal_counts_as_a_failed_attempt_and_the_admin_one_is_stricter(): void
    {
        RateLimiter::clear('login:127.0.0.1:client@example.com');

        // Admin portal: 3 failures, then the 4th is throttled.
        for ($i = 0; $i < 3; $i++) {
            $this->login('client', 'admin')->assertStatus(401);
        }
        $this->login('client', 'admin')->assertStatus(429);

        // Other portals keep 5.
        RateLimiter::clear('login:127.0.0.1:client@example.com');
        for ($i = 0; $i < 5; $i++) {
            $this->login('client', 'driver')->assertStatus(401);
        }
        $this->login('client', 'client')->assertStatus(429);
    }

    public function test_an_admin_portal_login_is_written_to_the_audit_log(): void
    {
        $this->login('admin', 'admin')->assertOk();

        $log = AuditLog::where('event', 'admin_portal_login')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->users['admin']->id, $log->user_id);
    }

    public function test_a_refused_admin_portal_attempt_is_audited_too(): void
    {
        $this->login('client', 'admin')->assertStatus(401);

        $log = AuditLog::where('event', 'admin_portal_refused')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertNull($log->user_id);
        $this->assertStringContainsString('client@example.com', json_encode($log->new_values));
    }

    public function test_a_second_login_does_not_sign_the_account_out_elsewhere(): void
    {
        $first = $this->login('client', 'client')->assertOk()->json('data.token');
        $this->login('client', 'client')->assertOk();

        $this->assertSame(2, $this->users['client']->tokens()->where('revoked', false)->count());
        $this->withHeader('Authorization', 'Bearer '.$first)->getJson('/api/auth/me')->assertOk();
    }
}
