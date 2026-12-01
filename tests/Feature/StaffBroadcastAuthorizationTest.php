<?php

namespace Tests\Feature;

use App\Models\StaffRole;
use App\Models\StaffUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class StaffBroadcastAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/staff/broadcasting/auth';

    protected function setUp(): void
    {
        parent::setUp();

        // Sign locally with fixture credentials; no WebSocket server or network calls.
        config([
            'broadcasting.connections.reverb.key' => 'test-reverb-key',
            'broadcasting.connections.reverb.secret' => 'test-reverb-secret',
            'broadcasting.connections.reverb.app_id' => 'test-reverb-app',
        ]);
        Broadcast::purge('reverb');
        require base_path('routes/channels.php');
    }

    private function staff(array $attributes = []): StaffUser
    {
        return StaffUser::create([
            'first_name' => 'Realtime', 'last_name' => 'Staff',
            'email' => Str::uuid().'@example.com', 'password' => 'StrongPassword!42',
            'status' => StaffUser::STATUS_ACTIVE, 'email_verified_at' => now(),
            'activated_at' => now(), ...$attributes,
        ]);
    }

    private function payload(StaffUser $staff): array
    {
        return ['socket_id' => '123.456', 'channel_name' => 'private-staff.'.$staff->id];
    }

    public function test_active_staff_token_can_sign_only_its_own_private_channel_even_with_null_default_broadcaster(): void
    {
        config(['broadcasting.default' => 'null']);
        $staff = $this->staff();
        $payload = $this->payload($staff);

        $this->withToken($staff->createToken('staff-dashboard')->plainTextToken)
            ->postJson(self::ENDPOINT, $payload)->assertOk()->assertExactJson([
                'auth' => 'test-reverb-key:'.hash_hmac('sha256', '123.456:'.$payload['channel_name'], 'test-reverb-secret'),
            ]);
    }

    public function test_unauthenticated_and_invalid_token_requests_are_rejected(): void
    {
        $payload = $this->payload($this->staff());
        $this->postJson(self::ENDPOINT, $payload)->assertUnauthorized();
        $this->withToken('invalid-token')->postJson(self::ENDPOINT, $payload)->assertUnauthorized();
    }

    public function test_client_token_cannot_authorize_even_when_client_and_staff_ids_match(): void
    {
        $staff = $this->staff();
        $client = User::factory()->create(['id' => $staff->id]);
        $this->withToken($client->createToken('client')->plainTextToken)
            ->postJson(self::ENDPOINT, $this->payload($staff))->assertUnauthorized();
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_inactive_staff_are_rejected_and_presented_token_is_revoked(): void
    {
        foreach ([StaffUser::STATUS_PENDING, StaffUser::STATUS_DEACTIVATED] as $status) {
            $this->app['auth']->forgetGuards();
            $staff = $this->staff(['status' => $status]);
            $token = $staff->createToken('staff-dashboard');
            $this->withToken($token->plainTextToken)->postJson(self::ENDPOINT, $this->payload($staff))->assertForbidden();
            $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        }
    }

    public function test_unverified_staff_are_rejected(): void
    {
        $staff = $this->staff(['email_verified_at' => null]);
        $this->withToken($staff->createToken('staff-dashboard')->plainTextToken)
            ->postJson(self::ENDPOINT, $this->payload($staff))->assertForbidden();
    }

    public function test_staff_cannot_subscribe_to_another_staff_channel(): void
    {
        $staff = $this->staff();
        $this->withToken($staff->createToken('staff-dashboard')->plainTextToken)
            ->postJson(self::ENDPOINT, $this->payload($this->staff()))->assertForbidden();
    }

    public function test_super_admin_has_no_cross_staff_channel_override(): void
    {
        $admin = $this->staff();
        $admin->roles()->attach(StaffRole::where('name', 'super_admin')->sole());
        $this->withToken($admin->createToken('staff-dashboard')->plainTextToken)
            ->postJson(self::ENDPOINT, $this->payload($this->staff()))->assertForbidden();
    }

    public function test_public_presence_and_unregistered_channels_are_not_signed(): void
    {
        $staff = $this->staff();
        $this->withToken($staff->createToken('staff-dashboard')->plainTextToken);
        foreach (['staff.'.$staff->id, 'presence-staff.'.$staff->id, 'private-other.'.$staff->id, 'private-staff.0'.$staff->id] as $channel) {
            $this->postJson(self::ENDPOINT, ['socket_id' => '123.456', 'channel_name' => $channel])->assertForbidden();
        }
    }

    public function test_malformed_authentication_payload_is_rejected(): void
    {
        $staff = $this->staff();
        $this->withToken($staff->createToken('staff-dashboard')->plainTextToken)
            ->postJson(self::ENDPOINT, ['socket_id' => 'invalid', 'channel_name' => 'private-staff.'.$staff->id])
            ->assertUnprocessable();
    }

    public function test_missing_reverb_credentials_fail_closed(): void
    {
        config(['broadcasting.connections.reverb.secret' => '']);
        $staff = $this->staff();
        $this->withToken($staff->createToken('staff-dashboard')->plainTextToken)
            ->postJson(self::ENDPOINT, $this->payload($staff))->assertStatus(503);
    }

    public function test_only_one_post_authorization_route_is_registered(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), 'broadcasting/auth'))->values();
        $this->assertCount(1, $routes);
        $this->assertSame('api/staff/broadcasting/auth', $routes[0]->uri());
        $this->assertSame(['POST'], $routes[0]->methods());
        $this->assertContains('auth:staff_sanctum', $routes[0]->gatherMiddleware());
        $this->assertContains('staff.active', $routes[0]->gatherMiddleware());
    }

    public function test_local_staff_frontend_preflight_is_allowed(): void
    {
        $this->options(self::ENDPOINT, [], [
            'Origin' => 'http://localhost:3000',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'authorization,content-type',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000');
    }

    public function test_login_authorization_me_and_logout_keep_existing_staff_token_behavior(): void
    {
        $staff = $this->staff();
        $login = $this->postJson('/api/staff/auth/login', [
            'email' => $staff->email, 'password' => 'StrongPassword!42',
        ])->assertOk();
        $token = $login->json('access_token');
        $this->withToken($token)->postJson(self::ENDPOINT, $this->payload($staff))->assertOk();
        $this->getJson('/api/staff/auth/me')->assertOk()->assertJsonPath('staff.id', $staff->id);
        $this->postJson('/api/staff/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson(self::ENDPOINT, $this->payload($staff))->assertUnauthorized();
    }
}
