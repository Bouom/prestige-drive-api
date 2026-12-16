<?php

namespace Tests\Feature;

use App\Models\ActivityEvent;
use App\Models\User;
use App\Models\UserType;
use App\Support\AdminRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class StaffRolesAndActivityTest extends TestCase
{
    use RefreshDatabase;

    private UserType $adminType;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
    }

    private function staff(?string $role, array $menus = []): User
    {
        return User::factory()->create([
            'user_type_id' => $this->adminType->id,
            'metadata' => $role ? array_filter(['employee_role' => $role, 'allowed_menus' => $menus]) : null,
        ]);
    }

    private function createStaff(User $actor, string $role)
    {
        return $this->actingAs($actor, 'api')->postJson('/api/admin/employees', [
            'first_name' => 'Nouvel', 'last_name' => ucfirst($role), 'email' => $role.Str::random(5).'@lcp.test',
            'employee_role' => $role, 'password' => 'secret-password',
        ]);
    }

    public function test_existing_admins_without_a_role_keep_full_access(): void
    {
        $legacy = $this->staff(null);

        $this->assertEquals('admin', AdminRoles::roleOf($legacy));
        $this->actingAs($legacy, 'api')->getJson('/api/admin/payout-batches')->assertOk();
        $this->actingAs($legacy, 'api')->getJson('/api/admin/compliance')->assertOk();
    }

    public function test_sections_follow_the_role(): void
    {
        $employee = $this->staff('employee');
        $this->actingAs($employee, 'api')->getJson('/api/admin/payout-batches')->assertForbidden();
        $this->actingAs($employee, 'api')->getJson('/api/admin/compliance')->assertOk();

        $accounting = $this->staff('accounting');
        $this->actingAs($accounting, 'api')->getJson('/api/admin/payout-batches')->assertOk();
        $this->actingAs($accounting, 'api')->getJson('/api/admin/vtc/rides')->assertForbidden();
        $this->actingAs($accounting, 'api')->getJson('/api/admin/vtc/client-charges')->assertOk();

        $director = $this->staff('director');
        $this->actingAs($director, 'api')->getJson('/api/admin/audit-logs')->assertForbidden();
        $this->actingAs($director, 'api')->getJson('/api/admin/payout-batches')->assertForbidden();
    }

    public function test_a_legacy_employee_keeps_only_his_menus(): void
    {
        $employee = $this->staff('employee', ['courses']);

        $this->assertTrue(AdminRoles::canAccess($employee, 'rides'));
        $this->assertFalse(AdminRoles::canAccess($employee, 'verifications'));
    }

    public function test_staff_creation_follows_the_matrix(): void
    {
        $director = $this->staff('director');
        $this->createStaff($director, 'admin')->assertForbidden();
        $this->createStaff($director, 'developer')->assertOk();

        $this->createStaff($this->staff('employee'), 'employee')->assertForbidden();
    }

    public function test_developer_created_accounting_account_waits_for_an_administrator(): void
    {
        $developer = $this->staff('developer');
        $uuid = $this->createStaff($developer, 'accounting')->assertOk()->json('data.id');
        $created = User::where('uuid', $uuid)->firstOrFail();

        $this->assertFalse($created->is_active);
        $this->assertTrue($created->metadata['pending_admin_activation']);

        // Developer may read it but not switch it on; a Directeur may not either.
        $this->actingAs($developer, 'api')->postJson("/api/admin/users/{$uuid}/activate")->assertForbidden();
        $this->actingAs($this->staff('director'), 'api')->postJson("/api/admin/users/{$uuid}/activate")->assertForbidden();

        $this->actingAs($this->staff('admin'), 'api')->postJson("/api/admin/users/{$uuid}/activate")->assertOk();
        $this->assertTrue($created->fresh()->is_active);
        $this->assertArrayNotHasKey('pending_admin_activation', $created->fresh()->metadata);
    }

    public function test_developer_cannot_change_a_directeur(): void
    {
        $director = $this->staff('director');

        $this->actingAs($this->staff('developer'), 'api')
            ->putJson("/api/admin/employees/{$director->uuid}", ['first_name' => 'Changé'])
            ->assertForbidden();
    }

    public function test_client_actions_are_recorded_and_visits_need_a_visitor_id(): void
    {
        $client = User::factory()->create(['user_type_id' => UserType::where('name', 'client')->value('id')]);
        $visitor = (string) Str::uuid();

        $this->postJson('/api/activity/page-view', ['visitor_id' => $visitor, 'path' => '/vtc'])->assertOk();
        $this->postJson('/api/activity/page-view', ['path' => '/vtc'])->assertStatus(422);

        $this->actingAs($client, 'api')->postJson('/api/contact', [
            'name' => 'Client', 'email' => $client->email, 'subject' => 'Question', 'message' => 'Bonjour, une question sur la VTC.',
        ]);

        $this->assertEquals(1, ActivityEvent::where('type', 'page_view')->where('visitor_id', $visitor)->count());

        $account = $this->actingAs($this->staff('admin'), 'api')->getJson("/api/admin/activity/users/{$client->uuid}")
            ->assertOk()->json('data');
        $this->assertEquals($client->email, $account['user']['email']);
    }
}
