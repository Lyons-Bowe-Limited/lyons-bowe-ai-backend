<?php

use App\Models\StaffUser;
use Illuminate\Support\Facades\Broadcast;

// Bind authorization to Reverb even when event broadcasting is set to log/null.
Broadcast::connection('reverb')->channel('staff.{staffId}', function ($user, string $staffId): bool {
    return $user instanceof StaffUser
        && $user->status === StaffUser::STATUS_ACTIVE
        && $user->email_verified_at !== null
        && (string) $user->getAuthIdentifier() === $staffId;
}, ['guards' => ['staff_sanctum']]);
