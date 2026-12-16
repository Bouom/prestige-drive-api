<?php

namespace Tests\Feature\Vtc;

use App\Mail\AdminEventMail;
use App\Models\ActivityEvent;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ticket 09: the 6-role admin matrix, the developer safeguard and activity
 * tracking, observed through HTTP only (vtc_spec.md 8.2, 8.3, 12.1).
 */
class StaffRolesAndActivityHttpTest extends TestCase
{
    use RefreshDatabase;

    private UserType $adminType;

    private UserType $clientType;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        $this->clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
    }

    private function staff(?string $role, array $menus = []): User
    {
        return User::factory()->create([
            'user_type_id' => $this->adminType->id,
            'metadata' => $role ? array_filter(['employee_role' => $role, 'allowed_menus' => $menus]) : null,
        ]);
    }

    private function as(User $user)
    {
        return $this->actingAs($user, 'api');
    }

    public static function areaProbes(): array
    {
        // role => [path => may reach]
        $paths = [
            'audit' => '/api/admin/audit-logs',
            'settings' => '/api/admin/settings',
            'payouts' => '/api/admin/payout-batches',
            'pricing' => '/api/admin/pricing-rules',
            'users' => '/api/admin/users',
            'simulations' => '/api/admin/simulations',
            'verifications' => '/api/admin/driver-verification',
            'activity' => '/api/admin/activity',
            'vtc_ops' => '/api/admin/vtc/rides',
            'vtc_config' => '/api/admin/vtc/categories',
            'vtc_finance' => '/api/admin/vtc/claims',
            'system' => '/api/admin/system/scheduler',
        ];
        $allow = [
            'admin' => array_keys($paths),
            'developer' => array_keys($paths),
            'director' => ['pricing', 'users', 'simulations', 'verifications', 'activity', 'vtc_ops', 'vtc_config'],
            'accounting' => ['payouts', 'pricing', 'activity', 'vtc_config', 'vtc_finance'],
            'network_manager' => ['simulations', 'verifications', 'activity', 'vtc_ops'],
            'employee' => ['users', 'simulations', 'verifications', 'vtc_ops'],
        ];
        $cases = [];
        foreach ($allow as $role => $areas) {
            foreach ($paths as $area => $path) {
                $cases["$role/$area"] = [$role, $path, in_array($area, $areas, true)];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider areaProbes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('areaProbes')]
    public function test_each_admin_route_enforces_the_role_area(string $role, string $path, bool $allowed): void
    {
        $response = $this->as($this->staff($role))->getJson($path);

        if ($allowed) {
            $this->assertNotEquals(403, $response->status(), "$role should reach $path");
        } else {
            $response->assertForbidden()->assertJsonPath('success', false);
        }
    }

    public function test_a_legacy_admin_without_a_role_reaches_every_area(): void
    {
        $legacy = $this->staff(null);
        foreach (self::areaProbes() as $key => [$role, $path]) {
            if ($role === 'admin') {
                $this->assertNotEquals(403, $this->as($legacy)->getJson($path)->status(), $path);
            }
        }
        $this->as($legacy)->getJson('/api/admin/me')->assertOk()->assertJsonPath('data.role', 'admin');
    }

    public function test_a_legacy_employee_keeps_only_his_allowed_menus_on_the_api(): void
    {
        $employee = $this->staff('employee', ['simulations']);

        $this->as($employee)->getJson('/api/admin/simulations')->assertOk();
        $this->as($employee)->getJson('/api/admin/driver-verification')->assertForbidden();
        $this->as($employee)->getJson('/api/admin/vtc/rides')->assertForbidden();
        $this->as($employee)->getJson('/api/admin/me')->assertOk()
            ->assertJsonPath('data.role', 'employee');

        // No menus recorded: every employee area, nothing more.
        $unrestricted = $this->staff('employee');
        $this->as($unrestricted)->getJson('/api/admin/driver-verification')->assertOk();
        $this->as($unrestricted)->getJson('/api/admin/settings')->assertForbidden();
    }

    public function test_non_staff_users_cannot_reach_admin_routes(): void
    {
        $client = User::factory()->create(['user_type_id' => $this->clientType->id]);

        $this->as($client)->getJson('/api/admin/users')->assertForbidden();
    }

    public static function matrix(): array
    {
        // actor => target => actions allowed (spec 8.2 table)
        $m = [
            'admin' => ['admin' => 'crud', 'director' => 'crud', 'developer' => 'crud', 'accounting' => 'crud', 'network_manager' => 'crud', 'employee' => 'crud'],
            'director' => ['admin' => 'r', 'director' => 'r', 'developer' => 'crud', 'accounting' => 'crud', 'network_manager' => 'crud', 'employee' => 'crud'],
            'developer' => ['admin' => 'cr', 'director' => 'cr', 'developer' => 'crud', 'accounting' => 'cr', 'network_manager' => 'crud', 'employee' => 'crud'],
            'accounting' => ['developer' => 'r', 'accounting' => 'r', 'network_manager' => 'r', 'employee' => 'r'],
            'network_manager' => ['developer' => 'r', 'accounting' => 'r', 'network_manager' => 'r', 'employee' => 'r'],
            'employee' => [],
        ];
        $cases = [];
        foreach ($m as $actor => $targets) {
            foreach (['admin', 'director', 'developer', 'accounting', 'network_manager', 'employee'] as $target) {
                $cases["$actor on $target"] = [$actor, $target, $targets[$target] ?? ''];
            }
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('matrix')]
    public function test_staff_account_matrix_is_enforced_by_policy(string $actorRole, string $targetRole, string $rights): void
    {
        $actor = $this->staff($actorRole);
        $target = $this->staff($targetRole);

        // Read, through the staff list (the only read surface for staff).
        $list = $this->as($actor)->getJson('/api/admin/staff');
        if ($actorRole === 'employee') {
            $list->assertForbidden(); // role F has no staff area at all
            $ids = collect();
        } else {
            $ids = collect($list->assertOk()->json('data'))->pluck('id');
        }
        $this->assertSame(str_contains($rights, 'r'), $ids->contains($target->uuid), "read $actorRole on $targetRole");

        // Update
        $update = $this->as($actor)->putJson("/api/admin/employees/{$target->uuid}", ['first_name' => 'Modifie']);
        $this->assertSame(str_contains($rights, 'u'), $update->status() < 300, "update $actorRole on $targetRole: ".$update->status());

        // Create (same role as the target)
        $create = $this->as($actor)->postJson('/api/admin/employees', [
            'first_name' => 'Nouveau', 'last_name' => 'Staff', 'email' => Str::random(8).'@lcp.test',
            'employee_role' => $targetRole, 'password' => 'secret-password',
        ]);
        $this->assertSame(str_contains($rights, 'c'), $create->status() < 300, "create $actorRole $targetRole: ".$create->status());

        // Delete
        $delete = $this->as($actor)->deleteJson("/api/admin/users/{$target->uuid}");
        $this->assertSame(str_contains($rights, 'd'), $delete->status() < 300, "delete $actorRole on $targetRole: ".$delete->status());
    }

    public function test_developer_created_a_b_d_accounts_are_inactive_audited_and_emailed_to_every_administrator(): void
    {
        $developer = $this->staff('developer');
        $adminOne = $this->staff('admin');
        $adminTwo = $this->staff(null);
        $this->staff('director'); // not an Administrator: must not be mailed

        foreach (['admin', 'director', 'accounting'] as $role) {
            $uuid = $this->as($developer)->postJson('/api/admin/employees', [
                'first_name' => 'Pending', 'last_name' => $role, 'email' => "$role@lcp.test",
                'employee_role' => $role, 'password' => 'secret-password',
            ])->assertSuccessful()->json('data.id');

            $created = User::where('uuid', $uuid)->firstOrFail();
            $this->assertFalse($created->is_active, "$role must start inactive");
            $this->assertTrue($created->metadata['pending_admin_activation']);
            $this->assertTrue(AuditLog::where('event', 'employee.created')->where('auditable_id', $created->id)->exists());
        }

        $recipients = Mail::queued(AdminEventMail::class)->merge(Mail::sent(AdminEventMail::class))->flatMap(fn ($m) => collect($m->to)->pluck('address'))->unique();
        $this->assertTrue($recipients->contains($adminOne->email), 'first Administrator emailed');
        $this->assertTrue($recipients->contains($adminTwo->email), 'second Administrator emailed');
        $this->assertCount(2, $recipients, 'only Administrators are emailed');
    }

    public function test_developer_created_network_manager_and_employee_are_active_at_once(): void
    {
        $developer = $this->staff('developer');
        foreach (['developer', 'network_manager', 'employee'] as $role) {
            $uuid = $this->as($developer)->postJson('/api/admin/employees', [
                'first_name' => 'Direct', 'last_name' => $role, 'email' => "$role@lcp.test",
                'employee_role' => $role, 'password' => 'secret-password',
            ])->assertSuccessful()->json('data.id');
            $this->assertTrue(User::where('uuid', $uuid)->first()->is_active, $role);
        }
    }

    public function test_pending_account_stays_pending_for_everyone_but_an_administrator_and_gets_an_audit_trail(): void
    {
        $developer = $this->staff('developer');
        $uuid = $this->as($developer)->postJson('/api/admin/employees', [
            'first_name' => 'P', 'last_name' => 'D', 'email' => 'pending@lcp.test',
            'employee_role' => 'admin', 'password' => 'secret-password',
        ])->assertSuccessful()->json('data.id');

        // Every back door to activation is shut for non-Administrators.
        $this->as($developer)->putJson("/api/admin/employees/{$uuid}", ['is_active' => true])->assertForbidden();
        $this->as($developer)->putJson("/api/admin/users/{$uuid}", ['is_active' => true])->assertForbidden();
        $this->as($developer)->postJson("/api/admin/users/{$uuid}/activate")->assertForbidden();
        $this->assertFalse(User::where('uuid', $uuid)->first()->is_active);

        $this->as($this->staff('admin'))->postJson("/api/admin/users/{$uuid}/activate")->assertOk();
        $created = User::where('uuid', $uuid)->first();
        $this->assertTrue($created->is_active);
        $this->assertTrue(AuditLog::where('event', 'user.activated')->where('auditable_id', $created->id)->exists());
    }

    public function test_a_developer_cannot_promote_an_account_to_a_b_or_d_without_the_safeguard(): void
    {
        $developer = $this->staff('developer');
        $employee = $this->staff('employee');

        $this->as($developer)->putJson("/api/admin/employees/{$employee->uuid}", ['employee_role' => 'admin'])
            ->assertSuccessful();

        $fresh = $employee->fresh();
        $this->assertFalse((bool) $fresh->is_active, 'promoted account must wait for an Administrator');
        $this->assertTrue($fresh->metadata['pending_admin_activation'] ?? false);
    }

    public function test_a_developer_cannot_deactivate_or_reset_an_administrator(): void
    {
        $admin = $this->staff('admin');
        $developer = $this->staff('developer');

        $this->as($developer)->postJson("/api/admin/users/{$admin->uuid}/deactivate")->assertForbidden();
        $this->as($developer)->postJson("/api/admin/users/{$admin->uuid}/reset-password", ['password' => 'new-password-1'])->assertForbidden();
        $this->as($developer)->postJson("/api/admin/users/{$admin->uuid}/verify-email")->assertForbidden();
        $this->as($developer)->getJson("/api/admin/users/{$admin->uuid}/activity")->assertSuccessful();
        $this->assertTrue($admin->fresh()->is_active);
    }

    public function test_page_visits_are_recorded_only_with_a_visitor_id_given_after_consent(): void
    {
        $this->postJson('/api/activity/page-view', ['path' => '/vtc'])->assertStatus(422);
        $this->assertSame(0, ActivityEvent::where('type', 'page_view')->count());

        $visitor = (string) Str::uuid();
        $this->postJson('/api/activity/page-view', ['visitor_id' => $visitor, 'path' => '/vtc'])->assertOk();
        $this->assertSame(1, ActivityEvent::where('type', 'page_view')->where('visitor_id', $visitor)->count());
    }

    public function test_action_events_carry_a_visitor_id_only_when_the_browser_sent_one(): void
    {
        $client = User::factory()->create(['user_type_id' => $this->clientType->id]);

        $this->as($client)->postJson('/api/contact', [
            'name' => 'C', 'email' => $client->email, 'subject' => 'Question', 'message' => 'Bonjour, une question.',
        ])->assertSuccessful();
        $this->as($client)->withHeaders(['X-Visitor-Id' => $v = (string) Str::uuid()])->postJson('/api/contact', [
            'name' => 'C', 'email' => $client->email, 'subject' => 'Question', 'message' => 'Bonjour, encore une question.',
        ])->assertSuccessful();

        $events = ActivityEvent::where('type', 'contact')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertNull($events[0]->visitor_id);
        $this->assertSame($v, $events[1]->visitor_id);
    }

    public function test_login_attaches_earlier_anonymous_visits_to_the_account(): void
    {
        app(\Laravel\Passport\ClientRepository::class)->createPersonalAccessGrantClient('Test');
        $client = User::factory()->create(['user_type_id' => $this->clientType->id, 'email_verified_at' => now()]);
        $visitor = (string) Str::uuid();
        $this->postJson('/api/activity/page-view', ['visitor_id' => $visitor, 'path' => '/'])->assertOk();

        $this->withHeaders(['X-Visitor-Id' => $visitor])->postJson('/api/auth/login', [
            'email' => $client->email, 'password' => 'password',
        ])->assertOk();

        $this->assertSame(1, ActivityEvent::where('user_id', $client->id)->where('type', 'page_view')->count());
    }

    public function test_compte_d_activite_lists_a_users_data_for_authorised_staff_only(): void
    {
        $client = User::factory()->create(['user_type_id' => $this->clientType->id]);
        ActivityEvent::create(['user_id' => $client->id, 'type' => 'page_view', 'path' => '/vtc', 'visitor_id' => (string) Str::uuid()]);
        ActivityEvent::create(['user_id' => $client->id, 'type' => 'login', 'path' => '/api/auth/login']);

        foreach (['admin', 'director', 'accounting', 'network_manager'] as $role) {
            $data = $this->as($this->staff($role))->getJson("/api/admin/activity/users/{$client->uuid}")
                ->assertOk()->json('data');
            $this->assertSame($client->email, $data['user']['email'], $role);
            $this->assertSame(1, $data['counts']['logins']);
            $this->assertSame(1, $data['counts']['page_views']);
            $this->assertCount(2, $data['events']);
        }

        $this->as($this->staff('employee'))->getJson("/api/admin/activity/users/{$client->uuid}")->assertForbidden();
        $this->as($client)->getJson("/api/admin/activity/users/{$client->uuid}")->assertForbidden();
    }

    public function test_compte_d_activite_of_a_staff_account_follows_the_matrix(): void
    {
        $admin = $this->staff('admin');

        $this->as($this->staff('director'))->getJson("/api/admin/activity/users/{$admin->uuid}")->assertOk();
        $this->as($this->staff('accounting'))->getJson("/api/admin/activity/users/{$admin->uuid}")->assertForbidden();
        $this->as($this->staff('network_manager'))->getJson("/api/admin/activity/users/{$this->staff('director')->uuid}")->assertForbidden();
        $this->as($this->staff('network_manager'))->getJson("/api/admin/activity/users/{$this->staff('accounting')->uuid}")->assertOk();
    }

    public function test_activity_feed_can_be_filtered_by_type(): void
    {
        $client = User::factory()->create(['user_type_id' => $this->clientType->id]);
        ActivityEvent::create(['user_id' => $client->id, 'type' => 'login', 'path' => '/x']);
        ActivityEvent::create(['visitor_id' => (string) Str::uuid(), 'type' => 'page_view', 'path' => '/y']);

        $rows = $this->as($this->staff('admin'))->getJson('/api/admin/activity?type=login')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('login', $rows[0]['type']);
    }

    public function test_events_older_than_thirteen_months_are_purged_and_the_period_is_configurable(): void
    {
        $old = ActivityEvent::create(['type' => 'page_view', 'path' => '/old', 'visitor_id' => (string) Str::uuid()]);
        $old->forceFill(['created_at' => now()->subMonths(13)->subDay()])->save();
        $edge = ActivityEvent::create(['type' => 'page_view', 'path' => '/edge', 'visitor_id' => (string) Str::uuid()]);
        $edge->forceFill(['created_at' => now()->subMonths(12)])->save();
        $fresh = ActivityEvent::create(['type' => 'page_view', 'path' => '/new', 'visitor_id' => (string) Str::uuid()]);

        $this->artisan('activity:prune')->assertExitCode(0);

        $this->assertNull(ActivityEvent::find($old->id));
        $this->assertNotNull(ActivityEvent::find($edge->id));
        $this->assertNotNull(ActivityEvent::find($fresh->id));

        config(['lcp.activity.retention_months' => 6]);
        $this->artisan('activity:prune')->assertExitCode(0);
        $this->assertNull(ActivityEvent::find($edge->id));
        $this->assertNotNull(ActivityEvent::find($fresh->id));
    }

    public function test_purge_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('activity:prune')->assertExitCode(0);
    }
}
