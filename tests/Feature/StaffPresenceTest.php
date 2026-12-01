<?php

namespace Tests\Feature;

use App\Models\StaffRole;
use App\Models\StaffUser;
use App\Models\User;
use App\Services\Presence\StaffPresence;
use App\Services\Presence\StaffPresenceMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Str;
use Laravel\Reverb\Connection;
use Laravel\Reverb\Contracts\ApplicationProvider;
use Laravel\Reverb\Contracts\WebSocketConnection;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\Server;
use Laravel\Reverb\Servers\Reverb\Factory;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffPresenceTest extends TestCase
{
    use RefreshDatabase;

    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        config([
            'broadcasting.connections.reverb.key' => 'presence-key',
            'broadcasting.connections.reverb.secret' => 'presence-secret',
            'broadcasting.connections.reverb.app_id' => 'presence-app',
            'reverb.apps.apps' => [[
                'app_id' => 'presence-app', 'key' => 'presence-key', 'secret' => 'presence-secret',
                'ping_interval' => 60, 'activity_timeout' => 30, 'allowed_origins' => ['localhost'], 'max_message_size' => 10000,
            ]],
        ]);
        Factory::makePusherRouter('');
        Broadcast::purge('reverb');
        require base_path('routes/channels.php');
    }

    private function staff(string $role = 'enquiry_team_member'): StaffUser
    {
        $staff = StaffUser::create([
            'first_name' => 'Presence', 'last_name' => 'Test', 'email' => Str::uuid().'@example.test',
            'password' => 'StrongPassword!42', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $staff->roles()->attach(StaffRole::where('name', $role)->sole());

        return $staff;
    }

    private function requestAs(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function socket(): Connection
    {
        $transport = Mockery::mock(WebSocketConnection::class);
        $transport->shouldReceive('id')->andReturn(random_int(1, 1000000));
        $transport->shouldReceive('send')->andReturnUsing(function ($message): void {
            $this->messages[] = json_decode($message, true);
        });
        $transport->shouldReceive('close')->andReturnNull();
        $socket = new Connection($transport, app(ApplicationProvider::class)->findById('presence-app'), 'http://localhost:3000');
        app(Server::class)->open($socket);

        return $socket;
    }

    private function subscribe(Connection $socket, string $token, string $channel): void
    {
        $auth = $this->requestAs($token)->postJson('/api/staff/broadcasting/auth', [
            'socket_id' => $socket->id(), 'channel_name' => $channel,
        ])->assertOk()->json('auth');
        app(Server::class)->message($socket, json_encode([
            'event' => 'pusher:subscribe', 'data' => ['channel' => $channel, 'auth' => $auth],
        ]));
    }

    private function assertListed(string $managerToken, StaffUser $staff, bool $active): void
    {
        $this->requestAs($managerToken)->getJson('/api/staff/users?search='.$staff->email)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_active_now', $active);
        $this->getJson('/api/staff/users/'.$staff->id)->assertOk()->assertJsonPath('staff.is_active_now', $active);
    }

    public static function staffRoles(): array
    {
        return [
            'Solicitor' => ['solicitor'],
            'Basic user' => ['basic'],
            'Super Admin' => ['super_admin'],
        ];
    }

    #[DataProvider('staffRoles')]
    public function test_individual_presence_full_lifecycle_is_independent_of_role(string $role): void
    {
        // Exercise persisted serialization and cache locks, as used in deployment.
        config(['cache.default' => 'database']);
        $manager = $this->staff('enquiry_team_manager');
        $managerToken = $manager->createToken('dashboard')->plainTextToken;
        $staff = $this->staff($role);
        $login = $this->postJson('/api/staff/auth/login', [
            'email' => $staff->email, 'password' => 'StrongPassword!42',
        ])->assertOk()->assertJsonPath('staff.is_active_now', false);
        $token = $login->json('access_token');
        $socket = $this->socket();
        $channel = 'private-staff-presence.'.$staff->id;
        if ($role !== 'super_admin') {
            $this->requestAs($token)->postJson('/api/staff/broadcasting/auth', [
                'socket_id' => $socket->id(), 'channel_name' => 'private-staff-presence-managers',
            ])->assertForbidden();
        }
        $this->subscribe($socket, $token, $channel);
        $this->assertTrue(app(ChannelManager::class)->for($socket->app())->find($channel)->subscribed($socket));
        $association = app(StaffPresence::class)->authorization($socket->id(), $channel);
        $this->assertSame($staff->id, $association['staff_id']);
        $this->assertSame($staff->id, app(StaffPresence::class)->validSession($association)->id);
        $acknowledgements = array_filter($this->messages, fn ($message) => $message['event'] === 'pusher_internal:subscription_succeeded'
            && ($message['channel'] ?? null) === $channel);
        $this->assertNotEmpty($acknowledgements);
        $this->assertListed($managerToken, $staff, true);
        $this->requestAs($token)->getJson('/api/staff/auth/me')->assertOk()
            ->assertJsonPath('staff.is_active_now', true);

        // Renew for longer than both the association TTL and old inactivity threshold.
        for ($i = 0; $i < 125; $i++) {
            $this->travel(5)->seconds();
            app(Server::class)->message($socket, json_encode(['event' => 'pusher:pong']));
            app(StaffPresenceMonitor::class)->tick();
        }
        $this->assertListed($managerToken, $staff, true);

        app(Server::class)->close($socket);
        app(StaffPresenceMonitor::class)->tick();
        $this->travel(16)->seconds();
        app(StaffPresenceMonitor::class)->tick();
        $this->assertListed($managerToken, $staff, false);

        $otherToken = $staff->createToken('second-device')->plainTextToken;
        foreach ([$token, $token, $otherToken] as $sessionToken) {
            $this->subscribe($this->socket(), $sessionToken, $channel);
        }
        $this->requestAs($token)->postJson('/api/staff/auth/logout')->assertOk();
        app(StaffPresenceMonitor::class)->tick();
        $this->assertListed($managerToken, $staff, true);
        $this->requestAs($otherToken)->postJson('/api/staff/auth/logout')->assertOk();
        app(StaffPresenceMonitor::class)->tick();
        $this->assertListed($managerToken, $staff, false);
    }

    public function test_idle_connected_staff_remain_active_and_last_activity_is_historical(): void
    {
        $manager = $this->staff('enquiry_team_manager');
        $managerToken = $manager->createToken('dashboard')->plainTextToken;
        $staff = $this->staff();
        $login = $this->postJson('/api/staff/auth/login', [
            'email' => $staff->email, 'password' => 'StrongPassword!42',
        ])->assertOk()->assertJsonPath('staff.is_active_now', false);
        $lastActivity = $staff->fresh()->last_active_at;
        $this->assertListed($managerToken, $staff, false);
        $socket = $this->socket();
        $this->subscribe($socket, $login->json('access_token'), 'private-staff-presence.'.$staff->id);
        $this->assertListed($managerToken, $staff, true);

        // No user interactions. Reverb's monitor renews live socket leases.
        for ($i = 0; $i < 400; $i++) {
            $this->travel(5)->seconds();
            app(StaffPresenceMonitor::class)->tick();
        }
        $this->assertListed($managerToken, $staff, true);
        $this->assertTrue($staff->fresh()->last_active_at->equalTo($lastActivity));
    }

    public function test_disconnect_grace_reconnect_multiple_tabs_and_last_close(): void
    {
        $staff = $this->staff();
        $token = $staff->createToken('dashboard')->plainTextToken;
        $first = $this->socket();
        $second = $this->socket();
        $this->subscribe($first, $token, 'private-staff-presence.'.$staff->id);
        $this->subscribe($second, $token, 'private-staff-presence.'.$staff->id);
        app(Server::class)->close($first);
        app(StaffPresenceMonitor::class)->tick();
        $this->travel(16)->seconds();
        app(StaffPresenceMonitor::class)->tick();
        $this->assertTrue(app(StaffPresence::class)->isActive($staff));
        app(Server::class)->close($second);
        app(StaffPresenceMonitor::class)->tick();
        $this->travel(10)->seconds();
        $this->assertTrue(app(StaffPresence::class)->isActive($staff));
        $third = $this->socket();
        $this->subscribe($third, $token, 'private-staff-presence.'.$staff->id);
        $this->travel(6)->seconds();
        app(StaffPresenceMonitor::class)->tick();
        $this->assertTrue(app(StaffPresence::class)->isActive($staff));
        app(Server::class)->close($third);
        app(StaffPresenceMonitor::class)->tick();
        $this->travel(16)->seconds();
        app(StaffPresenceMonitor::class)->tick();
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
    }

    public function test_logout_revokes_all_tabs_for_that_token_but_preserves_other_devices(): void
    {
        $managerToken = $this->staff('enquiry_team_manager')->createToken('dashboard')->plainTextToken;
        $staff = $this->staff();
        $staff->forceFill(['last_active_at' => now()->subHour()])->save();
        $historical = $staff->fresh()->last_active_at;
        $firstToken = $staff->createToken('browser')->plainTextToken;
        $otherToken = $staff->createToken('device')->plainTextToken;
        foreach ([$firstToken, $firstToken, $otherToken] as $token) {
            $this->subscribe($this->socket(), $token, 'private-staff-presence.'.$staff->id);
        }
        $this->requestAs($firstToken)->postJson('/api/staff/auth/logout')->assertOk();
        app(StaffPresenceMonitor::class)->tick();
        $this->assertTrue(app(StaffPresence::class)->isActive($staff));
        $this->assertListed($managerToken, $staff, true);
        $this->requestAs($otherToken)->postJson('/api/staff/auth/logout')->assertOk();
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
        app(StaffPresenceMonitor::class)->tick();
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
        $this->assertTrue($staff->fresh()->last_active_at->equalTo($historical));
        $this->assertSame('active', $staff->fresh()->status);
        $this->assertListed($managerToken, $staff, false);
    }

    public function test_unsubscribing_or_deactivating_staff_ends_presence(): void
    {
        $staff = $this->staff();
        $token = $staff->createToken('dashboard')->plainTextToken;
        $socket = $this->socket();
        $channel = 'private-staff-presence.'.$staff->id;
        $this->subscribe($socket, $token, $channel);
        app(Server::class)->message($socket, json_encode([
            'event' => 'pusher:unsubscribe', 'data' => ['channel' => $channel],
        ]));
        app(StaffPresenceMonitor::class)->tick();
        $this->travel(16)->seconds();
        app(StaffPresenceMonitor::class)->tick();
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
        $this->subscribe($socket, $token, $channel);
        $this->assertTrue(app(StaffPresence::class)->isActive($staff));
        $staff->update(['status' => 'deactivated']);
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
        app(StaffPresenceMonitor::class)->tick();
        $staff->update(['status' => 'active']);
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
    }

    public function test_expired_tokens_and_dead_reverb_process_leases_do_not_stay_active(): void
    {
        $staff = $this->staff();
        $token = $staff->createToken('dashboard', ['*'], now()->addSeconds(10));
        $this->subscribe($this->socket(), $token->plainTextToken, 'private-staff-presence.'.$staff->id);
        $this->travel(11)->seconds();
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
        app(StaffPresenceMonitor::class)->tick();
        $token = $staff->createToken('dashboard')->plainTextToken;
        $this->subscribe($this->socket(), $token, 'private-staff-presence.'.$staff->id);
        // A crashed Reverb process cannot renew the connection lease.
        $this->travel(21)->seconds();
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
    }

    public function test_only_team_managers_receive_status_transitions(): void
    {
        $manager = $this->staff('enquiry_team_manager');
        $managerToken = $manager->createToken('dashboard')->plainTextToken;
        $managerSocket = $this->socket();
        $this->subscribe($managerSocket, $managerToken, 'private-staff-presence-managers');
        $staff = $this->staff();
        $token = $staff->createToken('dashboard')->plainTextToken;
        $this->requestAs($token)->postJson('/api/staff/broadcasting/auth', [
            'socket_id' => '123.456', 'channel_name' => 'private-staff-presence-managers',
        ])->assertForbidden();
        $socket = $this->socket();
        $this->subscribe($socket, $token, 'private-staff-presence.'.$staff->id);
        app(StaffPresenceMonitor::class)->tick();
        app(Server::class)->close($socket);
        app(StaffPresenceMonitor::class)->tick();
        $this->travel(16)->seconds();
        app(StaffPresenceMonitor::class)->tick();
        $this->subscribe($this->socket(), $token, 'private-staff-presence.'.$staff->id);
        $this->requestAs($token)->postJson('/api/staff/auth/logout')->assertOk();
        app(StaffPresenceMonitor::class)->tick();
        $changes = array_values(array_filter($this->messages, fn ($message) => $message['event'] === 'staff.presence.changed'));
        $this->assertCount(4, $changes);
        $this->assertSame(['staff_id' => $staff->id, 'is_active_now' => true], json_decode($changes[2]['data'], true));
        $this->assertSame(['staff_id' => $staff->id, 'is_active_now' => false], json_decode($changes[3]['data'], true));
        $this->assertSame(['staff_id' => $staff->id, 'is_active_now' => true], json_decode($changes[0]['data'], true));
        $this->assertSame(['staff_id' => $staff->id, 'is_active_now' => false], json_decode($changes[1]['data'], true));
    }

    public function test_revoked_manager_permission_removes_existing_status_subscription(): void
    {
        $manager = $this->staff('enquiry_team_manager');
        $managerToken = $manager->createToken('dashboard')->plainTextToken;
        $socket = $this->socket();
        $this->subscribe($socket, $managerToken, 'private-staff-presence.'.$manager->id);
        $this->subscribe($socket, $managerToken, 'private-staff-presence-managers');
        $manager->roles()->detach();
        $staff = $this->staff();
        $this->subscribe($this->socket(), $staff->createToken('dashboard')->plainTextToken, 'private-staff-presence.'.$staff->id);
        $changes = array_filter($this->messages, fn ($message) => $message['event'] === 'staff.presence.changed');
        $this->assertCount(0, $changes);
        $this->assertTrue(app(StaffPresence::class)->isActive($manager));
    }

    public function test_staff_cannot_claim_another_accounts_presence_and_clients_cannot_join(): void
    {
        $staff = $this->staff();
        $other = $this->staff();
        $this->requestAs($staff->createToken('dashboard')->plainTextToken)
            ->postJson('/api/staff/broadcasting/auth', [
                'socket_id' => '123.456', 'channel_name' => 'private-staff-presence.'.$other->id,
            ])->assertForbidden();
        $client = User::factory()->create();
        $this->requestAs($client->createToken('client')->plainTextToken)
            ->postJson('/api/staff/broadcasting/auth', [
                'socket_id' => '123.456', 'channel_name' => 'private-staff-presence.'.$staff->id,
            ])->assertUnauthorized();
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
        $this->assertFalse(app(StaffPresence::class)->isActive($other));
    }

    public function test_auth_signature_alone_and_failed_subscriptions_do_not_create_presence(): void
    {
        $staff = $this->staff();
        $token = $staff->createToken('dashboard')->plainTextToken;
        $socket = $this->socket();
        $this->requestAs($token)->postJson('/api/staff/broadcasting/auth', [
            'socket_id' => $socket->id(), 'channel_name' => 'private-staff-presence.'.$staff->id,
        ])->assertOk();
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
        app(Server::class)->message($socket, json_encode([
            'event' => 'pusher:subscribe', 'data' => ['channel' => 'private-staff-presence.'.$staff->id, 'auth' => 'invalid'],
        ]));
        app(StaffPresenceMonitor::class)->tick();
        $this->assertFalse(app(StaffPresence::class)->isActive($staff));
    }
}
