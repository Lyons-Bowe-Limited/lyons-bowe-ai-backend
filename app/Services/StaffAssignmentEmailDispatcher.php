<?php

namespace App\Services;

use App\Jobs\SendStaffAssignmentEmail;
use App\Models\StaffAssignmentEmail;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class StaffAssignmentEmailDispatcher
{
    public function dispatch(int $deliveryId): void
    {
        try {
            DB::transaction(function () use ($deliveryId): void {
                $delivery = StaffAssignmentEmail::whereKey($deliveryId)->lockForUpdate()->first();
                if (! $delivery || $delivery->sent_at || $delivery->skipped_at || $delivery->failed_at
                    || $delivery->queued_at?->gt(now()->subHour())) {
                    return;
                }
                // The assignment has already committed. With the existing database
                // queue, persist its job and dispatch timestamp atomically.
                Bus::dispatch(new SendStaffAssignmentEmail($delivery->id));
                $delivery->update(['queued_at' => now()]);
            });
        } catch (Throwable $exception) {
            // The durable outbox remains pending for the scheduled recovery pass.
            report($exception);
        }
    }
}
