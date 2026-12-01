<?php

use App\Models\StaffUser;
use App\Services\StaffAuthorisationService;
use Illuminate\Support\Facades\Broadcast;

// Bind authorization to Reverb even when event broadcasting is set to log/null.
Broadcast::connection('reverb')->channel('staff.{staffId}', function ($user, string $staffId): bool {
    return $user instanceof StaffUser
        && $user->status === StaffUser::STATUS_ACTIVE
        && $user->email_verified_at !== null
        && (string) $user->getAuthIdentifier() === $staffId;
}, ['guards' => ['staff_sanctum']]);

// Dedicated dashboard presence; notification channels keep their existing contract.
Broadcast::connection('reverb')->channel('staff-presence.{staffId}', function ($user, string $staffId): bool {
    return $user instanceof StaffUser
        && $user->status === StaffUser::STATUS_ACTIVE
        && $user->email_verified_at !== null
        && (string) $user->getAuthIdentifier() === $staffId;
}, ['guards' => ['staff_sanctum']]);

Broadcast::connection('reverb')->channel('staff-presence-managers', function ($user): bool {
    return $user instanceof StaffUser
        && $user->status === StaffUser::STATUS_ACTIVE
        && $user->email_verified_at !== null
        && app(StaffAuthorisationService::class)->allows($user, 'team.view');
}, ['guards' => ['staff_sanctum']]);
