<?php

namespace App\Console\Commands;

use App\Models\StaffAssignmentEmail;
use App\Services\StaffAssignmentEmailDispatcher;
use Illuminate\Console\Command;

class DispatchStaffAssignmentEmails extends Command
{
    protected $signature = 'staff:dispatch-assignment-emails';

    protected $description = 'Recover pending assignment emails into the staff-emails database queue';

    public function handle(StaffAssignmentEmailDispatcher $dispatcher): int
    {
        StaffAssignmentEmail::whereNull('sent_at')->whereNull('skipped_at')->whereNull('failed_at')
            ->where(fn ($query) => $query->whereNull('queued_at')->orWhere('queued_at', '<=', now()->subHour()))
            ->chunkById(100, function ($deliveries) use ($dispatcher): void {
                foreach ($deliveries as $delivery) {
                    $dispatcher->dispatch($delivery->id);
                }
            });

        return self::SUCCESS;
    }
}
