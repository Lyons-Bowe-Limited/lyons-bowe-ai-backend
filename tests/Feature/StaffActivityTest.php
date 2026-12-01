<?php

namespace Tests\Feature;

use App\Models\StaffRole;
use App\Models\StaffUser;
use App\Models\User;
use App\Services\StaffAuthorisationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StaffActivityTest extends TestCase
{
    use RefreshDatabase;

    private function staff(array $attributes = []): StaffUser
    {
        $staff = StaffUser::create([
            'first_name' => 'Activity', 'last_name' => 'Test', 'email' => Str::uuid().'@example.test',
            'password' => 'StrongPassword!42', 'status' => 'active', 'email_verified_at' => now(),
            ...$attributes,
        ]);
        $staff->roles()->attach(StaffRole::where('name', 'super_admin')->sole());

        return $staff;
    }

    public function test_successful_login_updates_login_time_but_failed_login_preserves_it(): void
    {
        $this->travelTo(now()->startOfSecond());
        $staff = $this->staff();
        $this->postJson('/api/staff/auth/login', ['email' => $staff->email, 'password' => 'incorrect'])
            ->assertUnprocessable();
        $this->assertNull($staff->fresh()->last_login_at);
        $this->postJson('/api/staff/auth/login', ['email' => $staff->email, 'password' => 'StrongPassword!42'])
            ->assertOk();
        $loginAt = $staff->fresh()->last_login_at;
        $this->assertTrue($loginAt->equalTo(now()));
        $this->assertTrue($staff->fresh()->last_active_at->equalTo($loginAt));
        $this->travel(10)->minutes();
        $this->postJson('/api/staff/auth/login', ['email' => $staff->email, 'password' => 'incorrect'])
            ->assertUnprocessable();
        $this->assertTrue($staff->fresh()->last_login_at->equalTo($loginAt));
        $this->assertTrue($staff->fresh()->last_active_at->equalTo($loginAt));
    }

    public function test_login_and_logout_are_reflected_in_actual_staff_api_responses(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = $this->staff();
        $adminToken = $admin->createToken('staff-dashboard')->plainTextToken;

        foreach ([0, 6] as $minutesBeforeLogout) {
            $staff = $this->staff();
            if ($minutesBeforeLogout === 6) {
                $staff->forceFill(['last_active_at' => now()->subMinutes(10)])->save();
            }
            $this->app['auth']->forgetGuards();
            $login = $this->withHeader('Authorization', '')->postJson('/api/staff/auth/login', [
                'email' => $staff->email, 'password' => 'StrongPassword!42',
            ])->assertOk()->assertJsonPath('staff.is_active_now', true)
                ->assertJsonPath('staff.last_active_at', now()->toISOString());
            $staffToken = $login->json('access_token');
            $loginAt = now()->copy();

            $this->app['auth']->forgetGuards();
            $this->withToken($adminToken)->getJson('/api/staff/users?search='.$staff->email)
                ->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.is_active_now', true)
                ->assertJsonPath('data.0.last_active_at', $loginAt->toISOString());
            $this->getJson('/api/staff/users/'.$staff->id)->assertOk()
                ->assertJsonPath('staff.is_active_now', true);

            $updatedAt = $staff->fresh()->updated_at;
            $this->travel($minutesBeforeLogout)->minutes();
            $this->app['auth']->forgetGuards();
            $this->withToken($staffToken)->postJson('/api/staff/auth/logout')->assertOk()
                ->assertExactJson(['message' => 'Successfully logged out.']);
            $this->assertNull($staff->fresh()->last_active_at);
            $this->assertTrue($staff->fresh()->updated_at->equalTo($updatedAt));
            $this->assertTrue($staff->fresh()->last_login_at->equalTo($loginAt));

            $this->app['auth']->forgetGuards();
            $this->withToken($adminToken)->getJson('/api/staff/users?search='.$staff->email)
                ->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.is_active_now', false)
                ->assertJsonPath('data.0.last_active_at', null)
                ->assertJsonPath('data.0.status', StaffUser::STATUS_ACTIVE);
            $this->getJson('/api/staff/users/'.$staff->id)->assertOk()
                ->assertJsonPath('staff.is_active_now', false);

            $this->app['auth']->forgetGuards();
            $this->withToken($staffToken)->getJson('/api/staff/auth/me')->assertUnauthorized();
        }
    }

    public function test_staff_activity_is_throttled_and_does_not_change_account_update_or_login_time(): void
    {
        $this->travelTo(now()->startOfSecond());
        $staff = $this->staff();
        $updatedAt = $staff->updated_at;
        $this->actingAs($staff, 'staff_sanctum')->patchJson('/api/staff/notifications/read-all')->assertOk();
        $firstActivity = $staff->fresh()->last_active_at;
        $this->assertTrue($firstActivity->equalTo(now()));

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'last_active_at')) {
                $writes[] = $query->sql;
            }
        });
        $this->travel(4)->minutes();
        $this->patchJson('/api/staff/notifications/read-all')->assertOk();
        $this->travel(1)->minutes();
        $this->patchJson('/api/staff/notifications/read-all')->assertOk();
        $this->assertCount(0, $writes);
        $this->assertTrue($staff->fresh()->last_active_at->equalTo($firstActivity));

        $this->travel(1)->seconds();
        $this->patchJson('/api/staff/notifications/read-all')->assertOk();
        $this->assertCount(1, $writes);
        $this->assertTrue($staff->fresh()->last_active_at->equalTo(now()));
        $this->assertTrue($staff->fresh()->updated_at->equalTo($updatedAt));
        $this->assertNull($staff->fresh()->last_login_at);
    }

    public function test_unauthenticated_client_inactive_and_unverified_requests_do_not_track_activity(): void
    {
        $staff = $this->staff();
        $this->getJson('/api/staff/auth/me')->assertUnauthorized();
        $client = User::factory()->create();
        $this->withToken($client->createToken('client')->plainTextToken)
            ->getJson('/api/staff/auth/me')->assertUnauthorized();
        $this->assertNull($staff->fresh()->last_active_at);

        foreach ([['status' => 'deactivated'], ['status' => 'pending'], ['email_verified_at' => null]] as $attributes) {
            $blocked = $this->staff($attributes);
            $this->actingAs($blocked, 'staff_sanctum')->getJson('/api/staff/auth/me')->assertForbidden();
            $this->assertNull($blocked->fresh()->last_active_at);
        }
    }

    public function test_failed_actions_do_not_refresh_activity(): void
    {
        $staff = $this->staff();
        $member = $this->staff();
        $this->actingAs($staff, 'staff_sanctum')
            ->patchJson('/api/staff/users/'.$member->id.'/deactivate', [])
            ->assertUnprocessable();
        $this->assertNull($staff->fresh()->last_active_at);
    }

    public function test_background_requests_do_not_refresh_activity(): void
    {
        config([
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        Broadcast::purge('reverb');
        require base_path('routes/channels.php');
        $this->travelTo(now()->startOfSecond());
        $staff = $this->staff();
        $this->actingAs($staff, 'staff_sanctum');

        foreach ([null, now()->subMinutes(6)] as $lastActiveAt) {
            $staff->forceFill(['last_active_at' => $lastActiveAt])->save();
            foreach (['/api/staff/auth/me', '/api/staff/users', '/api/staff/users/counts',
                '/api/staff/notifications', '/api/staff/notifications/unread-count',
                '/api/staff/enquiries', '/api/staff/enquiries/counts',
                '/api/staff/my-work/enquiries', '/api/staff/my-work/counts'] as $url) {
                $this->getJson($url)->assertOk();
                $this->assertEquals($lastActiveAt, $staff->fresh()->last_active_at);
            }
            $this->postJson('/api/staff/broadcasting/auth', [
                'socket_id' => '123.456', 'channel_name' => 'private-staff.'.$staff->id,
            ])->assertOk();
            $this->assertEquals($lastActiveAt, $staff->fresh()->last_active_at);
        }
    }

    public function test_list_and_detail_compute_current_activity_without_changing_account_state(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = $this->staff();
        $this->actingAs($admin, 'staff_sanctum');

        foreach ([
            ['active', null, false],
            ['active', now(), true],
            ['active', now()->subMinutes(4), true],
            ['active', now()->subMinutes(5), true],
            ['active', now()->subMinutes(5)->subSecond(), false],
            ['active', now()->addSecond(), false],
            ['pending', now(), false],
            ['deactivated', now(), false],
        ] as [$status, $lastActiveAt, $expected]) {
            $member = $this->staff(['status' => $status]);
            $member->forceFill(['last_active_at' => $lastActiveAt])->save();
            $before = $member->fresh()->getAttributes();
            $permissions = app(StaffAuthorisationService::class)->permissions($member)->all();
            $this->getJson('/api/staff/users/'.$member->id)->assertOk()
                ->assertJsonPath('staff.is_active_now', $expected)
                ->assertJsonPath('staff.status', $status)
                ->assertJsonPath('staff.permissions', $permissions);
            $this->getJson('/api/staff/users?search='.$member->email)->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.is_active_now', $expected)
                ->assertJsonPath('data.0.status', $status)
                ->assertJsonPath('data.0.permissions', $permissions);
            $this->assertSame($before, $member->fresh()->getAttributes());
        }
    }

    public function test_team_detail_includes_activity_and_access_keys_even_when_null(): void
    {
        $admin = $this->staff();
        $member = $this->staff();
        $this->actingAs($admin, 'staff_sanctum')->getJson('/api/staff/users/'.$member->id)->assertOk()
            ->assertJsonStructure(['staff' => ['last_login_at', 'last_active_at', 'activated_at', 'created_at', 'office_access', 'service_access']])
            ->assertJsonPath('staff.last_login_at', null)->assertJsonPath('staff.last_active_at', null)
            ->assertJsonPath('staff.activated_at', null)->assertJsonPath('staff.created_at', $member->created_at->toISOString())
            ->assertJsonPath('staff.office_access', null)->assertJsonPath('staff.service_access', null);

        $timestamp = now()->startOfSecond();
        $member->forceFill(['last_login_at' => $timestamp, 'last_active_at' => $timestamp, 'activated_at' => $timestamp])->save();
        $this->getJson('/api/staff/users/'.$member->id)->assertOk()
            ->assertJsonPath('staff.last_login_at', $timestamp->toISOString())
            ->assertJsonPath('staff.last_active_at', $timestamp->toISOString())
            ->assertJsonPath('staff.activated_at', $timestamp->toISOString());
    }
}
