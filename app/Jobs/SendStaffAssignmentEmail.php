<?php

namespace App\Jobs;

use App\Mail\StaffAssignmentMail;
use App\Models\StaffAssignmentEmail;
use App\Models\StaffUser;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendStaffAssignmentEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 60;

    public function __construct(public int $deliveryId)
    {
        $this->onConnection('database')->onQueue('staff-emails')->beforeCommit();
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(): void
    {
        // Serialize duplicate queued jobs for this delivery; never retry the
        // transaction automatically around the external Graph send operation.
        DB::transaction(function (): void {
            $delivery = StaffAssignmentEmail::whereKey($this->deliveryId)->lockForUpdate()->first();
            if (! $delivery || $delivery->sent_at || $delivery->skipped_at) {
                return;
            }
            $staff = StaffUser::find($delivery->staff_user_id);
            if (! $staff || $staff->status !== StaffUser::STATUS_ACTIVE) {
                $delivery->update(['skipped_at' => now()]);

                return;
            }
            Mail::mailer('graph')->to($staff->email)->send(new StaffAssignmentMail($staff->first_name, $delivery->assignment));
            $delivery->update(['sent_at' => now(), 'failed_at' => null]);
        });
    }

    public function failed(?Throwable $exception): void
    {
        StaffAssignmentEmail::whereKey($this->deliveryId)->whereNull('sent_at')->update(['failed_at' => now()]);
        Log::error('Staff assignment email delivery failed; inspect failed_jobs and retry.', ['delivery_id' => $this->deliveryId]);
    }
}
