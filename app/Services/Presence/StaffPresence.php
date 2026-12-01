<?php

namespace App\Services\Presence;

use App\Models\StaffUser;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

class StaffPresence
{
    public const LEASE_SECONDS = 20;

    public const GRACE_SECONDS = 15;

    private const KEY = 'staff-presence:v1';

    public function authorize(string $socketId, string $channel, StaffUser $staff, PersonalAccessToken $token): void
    {
        Cache::put($this->authorizationKey($socketId, $channel), [
            'staff_id' => $staff->id, 'token_id' => $token->id,
        ], 120);
    }

    public function authorization(string $socketId, string $channel): ?array
    {
        return Cache::get($this->authorizationKey($socketId, $channel));
    }

    private function authorizationKey(string $socketId, string $channel): string
    {
        return 'staff-presence:authorization:'.hash('sha256', config('broadcasting.connections.reverb.app_id').':'.$socketId.':'.$channel);
    }

    public function validSession(array $session): ?StaffUser
    {
        $token = PersonalAccessToken::find($session['token_id']);
        $staff = $token?->tokenable;
        if (! $staff instanceof StaffUser || $staff->id !== $session['staff_id']
            || $staff->status !== StaffUser::STATUS_ACTIVE || $staff->email_verified_at === null
            || ($token->expires_at && $token->expires_at->lte(now()))
            || (config('sanctum.expiration') && $token->created_at->lte(now()->subMinutes(config('sanctum.expiration'))))) {
            return null;
        }

        return $staff;
    }

    public function isActive(StaffUser $staff): bool
    {
        if ($staff->status !== StaffUser::STATUS_ACTIVE || $staff->email_verified_at === null) {
            return false;
        }

        foreach (Cache::get(self::KEY, [])['connections'] ?? [] as $session) {
            if ($session['staff_id'] === $staff->id && $session['expires'] > now()->timestamp
                && $this->validSession($session)) {
                return true;
            }
        }

        return false;
    }

    public function forgetToken(int $tokenId): void
    {
        Cache::lock(self::KEY.':lock', 10)->block(5, function () use ($tokenId): void {
            $state = Cache::get(self::KEY, ['connections' => [], 'published' => []]);
            $state['connections'] = array_filter($state['connections'], fn ($entry) => $entry['token_id'] !== $tokenId);
            Cache::put(self::KEY, $state);
        });
    }

    public function acknowledge(array $changes): void
    {
        Cache::lock(self::KEY.':lock', 10)->block(5, function () use ($changes): void {
            $state = Cache::get(self::KEY, ['connections' => [], 'published' => []]);
            foreach ($changes as $staffId => $active) {
                if ($active) {
                    $state['published'][$staffId] = true;
                } else {
                    unset($state['published'][$staffId]);
                }
            }
            Cache::put(self::KEY, $state);
        });
    }

    /**
     * Renew only sockets confirmed by Reverb. The shared cache supports multiple
     * server processes; a dead process cannot renew its leases indefinitely.
     *
     * @return array<int, bool> Staff IDs whose aggregate status changed.
     */
    public function synchronize(array $connected, array $disconnected = []): array
    {
        return Cache::lock(self::KEY.':lock', 10)->block(5, function () use ($connected, $disconnected): array {
            $state = Cache::get(self::KEY, ['connections' => [], 'published' => []]);
            $now = now()->timestamp;
            foreach ($connected as $key => $session) {
                if ($this->validSession($session)) {
                    $state['connections'][$key] = [...$session, 'expires' => $now + self::LEASE_SECONDS];
                }
            }
            foreach ($disconnected as $key) {
                if (isset($state['connections'][$key])) {
                    $state['connections'][$key]['expires'] = $now + self::GRACE_SECONDS;
                }
            }
            $active = [];
            foreach ($state['connections'] as $key => $session) {
                if ($session['expires'] <= $now || ! $this->validSession($session)) {
                    unset($state['connections'][$key]);

                    continue;
                }
                $active[$session['staff_id']] = true;
            }
            $changes = [];
            foreach (array_unique([...array_keys($active), ...array_keys($state['published'])]) as $staffId) {
                if (($active[$staffId] ?? false) !== ($state['published'][$staffId] ?? false)) {
                    $changes[$staffId] = $active[$staffId] ?? false;
                }
            }
            Cache::put(self::KEY, $state);

            return $changes;
        });
    }
}
