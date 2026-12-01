<?php

namespace App\Services\Presence;

use App\Services\StaffAuthorisationService;
use Laravel\Reverb\Contracts\ApplicationProvider;
use Laravel\Reverb\Events\MessageReceived;
use Laravel\Reverb\Protocols\Pusher\ConnectionRegistry;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\EventDispatcher;

class StaffPresenceMonitor
{
    private array $subscriptions = [];

    public function __construct(private StaffPresence $presence) {}

    public function received(MessageReceived $event): void
    {
        $message = json_decode($event->message, true);
        if (($message['event'] ?? null) !== 'pusher:subscribe') {
            return;
        }
        $data = $message['data'] ?? [];
        $data = is_string($data) ? json_decode($data, true) : $data;
        $channel = $data['channel'] ?? '';
        if (! preg_match('/\Aprivate-staff-presence(?:\.[1-9][0-9]*|-managers)\z/', $channel)
            || $event->connection->app()->id() !== (string) config('broadcasting.connections.reverb.app_id')) {
            return;
        }
        // MessageReceived runs after Reverb verifies the signed subscription.
        if (! app(ChannelManager::class)->for($event->connection->app())->find($channel)?->subscribed($event->connection)) {
            return;
        }
        $session = $this->presence->authorization($event->connection->id(), $channel);
        if (! $session || ! $this->presence->validSession($session)) {
            $event->connection->terminate();

            return;
        }
        $key = $event->connection->app()->id().':'.$event->connection->id().':'.$channel;
        $this->subscriptions[$key] = [
            'connection' => $event->connection, 'channel' => $channel, 'session' => $session,
        ];
        $this->tick();
    }

    public function tick(): void
    {
        $connected = [];
        $disconnected = [];
        foreach ($this->subscriptions as $key => $subscription) {
            $connection = $subscription['connection'];
            $staff = $this->presence->validSession($subscription['session']);
            $manager = $subscription['channel'] === 'private-staff-presence-managers';
            $authorized = $staff && (! $manager || app(StaffAuthorisationService::class)->allows($staff, 'team.view'));
            $open = isset(app(ConnectionRegistry::class)->for($connection->app())[$connection->id()]);
            $subscribed = app(ChannelManager::class)->for($connection->app())
                ->find($subscription['channel'])?->subscribed($connection);
            if (! $authorized || ! $open || ! $subscribed) {
                if (! $authorized) {
                    // Remove revoked manager subscriptions before publishing changes.
                    app(ChannelManager::class)->for($connection->app())
                        ->find($subscription['channel'])?->unsubscribe($connection);
                    if (! $staff) {
                        $connection->terminate();
                    }
                }
                if (! $manager) {
                    $disconnected[] = $key;
                }
                unset($this->subscriptions[$key]);

                continue;
            }
            if (! $manager) {
                $connected[$key] = $subscription['session'];
            }
        }

        $changes = $this->presence->synchronize($connected, $disconnected);
        if ($changes === []) {
            return;
        }
        $application = app(ApplicationProvider::class)->findById((string) config('broadcasting.connections.reverb.app_id'));
        foreach ($changes as $staffId => $active) {
            // Publish inside Reverb's event loop, avoiding an HTTP call to itself.
            EventDispatcher::dispatch($application, [
                'event' => 'staff.presence.changed',
                'channel' => 'private-staff-presence-managers',
                'data' => json_encode(['staff_id' => $staffId, 'is_active_now' => $active]),
            ]);
            $this->presence->acknowledge([$staffId => $active]);
        }
    }
}
