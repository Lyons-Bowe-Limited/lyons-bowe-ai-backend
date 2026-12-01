<?php

namespace Tests\Feature;

use App\Jobs\SendStaffAssignmentEmail;
use App\Mail\StaffAssignmentMail;
use App\Models\Enquiry;
use App\Models\StaffAssignmentEmail;
use App\Models\StaffRole;
use App\Models\StaffUser;
use App\Services\Enquiries\InternalEnquiryService;
use App\Services\GraphMailService;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class StaffAssignmentEmailTest extends TestCase
{
    use DatabaseMigrations;

    private function staff(string $role = 'solicitor'): StaffUser
    {
        $staff = StaffUser::create([
            'first_name' => 'Alex', 'last_name' => 'Smith', 'email' => Str::uuid().'@example.test',
            'status' => 'active', 'email_verified_at' => now(),
        ]);
        $staff->roles()->attach(StaffRole::where('name', $role)->sole());

        return $staff;
    }

    private function enquiry(): Enquiry
    {
        return Enquiry::create([
            'reference' => 'MAIL-'.Str::uuid(), 'workflow_key' => 'victoria_conversation',
            'practice_area' => 'family_law', 'matter_type' => 'divorce_and_separation',
            'status' => 'draft', 'priority' => 'high', 'client_name' => 'CONFIDENTIAL CLIENT',
            'client_email' => 'private-client@example.test', 'client_phone' => '+441234567890',
            'summary' => ['text' => 'CONFIDENTIAL LEGAL SUMMARY'],
        ]);
    }

    private function assign(Enquiry $enquiry, ?StaffUser $staff, StaffUser $manager): void
    {
        app(InternalEnquiryService::class)->assign($enquiry, $staff?->id, $manager);
    }

    public function test_email_job_is_queued_only_after_the_outer_assignment_transaction_commits(): void
    {
        $staff = $this->staff();
        $manager = $this->staff('super_admin');
        $enquiry = $this->enquiry();
        DB::beginTransaction();
        $this->assign($enquiry, $staff, $manager);
        $this->assertDatabaseCount('staff_assignment_emails', 1);
        $this->assertDatabaseCount('jobs', 0);
        DB::commit();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame('staff-emails', DB::table('jobs')->sole()->queue);
        $this->assertNotNull(StaffAssignmentEmail::sole()->queued_at);
        $this->assertNull(StaffAssignmentEmail::sole()->sent_at);
    }

    public function test_reassignment_duplicate_submissions_and_unassignment_follow_email_rules(): void
    {
        $manager = $this->staff('super_admin');
        $first = $this->staff();
        $second = $this->staff();
        $enquiry = $this->enquiry();
        $this->assign($enquiry, $first, $manager);
        $this->assign($enquiry, $first, $manager);
        $this->assign($enquiry, $second, $manager);
        $this->assign($enquiry, null, $manager);
        $this->assertDatabaseCount('staff_assignment_emails', 2);
        $this->assertSame([$first->id, $second->id], StaffAssignmentEmail::orderBy('id')->pluck('staff_user_id')->all());
        $this->assertDatabaseCount('jobs', 2);
        // A genuine later assignment back to the first staff member is new work.
        $this->assign($enquiry, $first, $manager);
        $this->assertDatabaseCount('staff_assignment_emails', 3);
    }

    public function test_rollback_discards_outbox_and_after_commit_queue_dispatch(): void
    {
        $manager = $this->staff('super_admin');
        $staff = $this->staff();
        $enquiry = $this->enquiry();
        DB::beginTransaction();
        $this->assign($enquiry, $staff, $manager);
        DB::rollBack();
        $this->assertDatabaseCount('staff_assignment_emails', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertNull($enquiry->fresh()->assigned_staff_id);
    }

    public function test_failed_or_unauthorized_assignment_does_not_queue_email(): void
    {
        $actor = $this->staff();
        $staff = $this->staff();
        $enquiry = $this->enquiry();
        $this->actingAs($actor, 'staff_sanctum')->patchJson('/api/staff/enquiries/'.$enquiry->id.'/assignment', [
            'assigned_staff_id' => $staff->id,
        ])->assertForbidden();
        $staff->update(['status' => 'deactivated']);
        $this->actingAs($this->staff('super_admin'), 'staff_sanctum')
            ->patchJson('/api/staff/enquiries/'.$enquiry->id.'/assignment', ['assigned_staff_id' => $staff->id])
            ->assertUnprocessable();
        $this->assertDatabaseCount('staff_assignment_emails', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_real_queued_delivery_uses_existing_graph_transport_and_is_idempotent(): void
    {
        $staff = $this->staff();
        $manager = $this->staff('super_admin');
        $enquiry = $this->enquiry();
        $this->mock(GraphMailService::class, function ($mock) use ($staff, $enquiry): void {
            $mock->shouldReceive('sendMail')->once()->withArgs(function ($to, $subject, $body) use ($staff, $enquiry): bool {
                $this->assertSame([$staff->email], $to);
                $this->assertSame('New enquiry assigned to you | Lyons Bowe', $subject);
                foreach (['Hello Alex', $enquiry->reference, 'Family Law', 'Divorce And Separation', 'High', 'Alex Smith', 'View assigned work', '#00232e'] as $text) {
                    $this->assertStringContainsString($text, $body);
                }
                foreach (['CONFIDENTIAL CLIENT', 'private-client@example.test', '+441234567890', 'CONFIDENTIAL LEGAL SUMMARY'] as $text) {
                    $this->assertStringNotContainsString($text, $body);
                }

                return true;
            });
        });
        $this->assign($enquiry, $staff, $manager);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'staff-emails', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $delivery = StaffAssignmentEmail::sole();
        $this->assertNotNull($delivery->sent_at);
        $this->assertDatabaseCount('jobs', 0);
        (new SendStaffAssignmentEmail($delivery->id))->handle();
    }

    public function test_deactivation_before_delivery_suppresses_email(): void
    {
        $this->mock(GraphMailService::class)->shouldNotReceive('sendMail');
        $staff = $this->staff();
        $this->assign($this->enquiry(), $staff, $this->staff('super_admin'));
        $staff->update(['status' => 'deactivated']);
        (new SendStaffAssignmentEmail(StaffAssignmentEmail::sole()->id))->handle();
        $this->assertNotNull(StaffAssignmentEmail::sole()->skipped_at);
        $this->assertNull(StaffAssignmentEmail::sole()->sent_at);
    }

    public function test_queue_dispatch_failure_preserves_assignment_and_can_be_recovered(): void
    {
        $staff = $this->staff();
        $manager = $this->staff('super_admin');
        $enquiry = $this->enquiry();
        $realBus = Bus::getFacadeRoot();
        Bus::swap(Mockery::mock(Dispatcher::class)
            ->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'))->getMock());
        $this->assign($enquiry, $staff, $manager);
        $this->assertSame($staff->id, (int) $enquiry->fresh()->assigned_staff_id);
        $this->assertNull(StaffAssignmentEmail::sole()->queued_at);
        $this->assertDatabaseCount('jobs', 0);
        Bus::swap($realBus);
        $this->artisan('staff:dispatch-assignment-emails')->assertSuccessful();
        $this->artisan('staff:dispatch-assignment-emails')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_transport_failures_retry_then_enter_failed_jobs_without_affecting_assignment(): void
    {
        $this->travelTo(now()->startOfSecond());
        $graph = $this->mock(GraphMailService::class);
        $graph->shouldReceive('sendMail')->times(4)
            ->andThrow(new \RuntimeException('Graph unavailable'));
        $staff = $this->staff();
        $enquiry = $this->enquiry();
        $this->assign($enquiry, $staff, $this->staff('super_admin'));
        foreach ([0, 60, 300, 900] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'staff-emails', '--once' => true, '--sleep' => 0])->assertSuccessful();
        }
        $this->assertSame($staff->id, (int) $enquiry->fresh()->assigned_staff_id);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertNotNull(StaffAssignmentEmail::sole()->failed_at);
        $this->assertNull(StaffAssignmentEmail::sole()->sent_at);
        $this->artisan('staff:dispatch-assignment-emails')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $graph->shouldReceive('sendMail')->once()->andReturnNull();
        $uuid = DB::table('failed_jobs')->sole()->uuid;
        $this->artisan('queue:retry', ['id' => [$uuid]])->assertSuccessful();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'staff-emails', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $this->assertNotNull(StaffAssignmentEmail::sole()->sent_at);
        $this->assertNull(StaffAssignmentEmail::sole()->failed_at);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_assignment_email_links_use_each_environment_staff_dashboard(): void
    {
        foreach (['https://staging-team.lyonsbowe.ai/', 'https://team.lyonsbowe.ai'] as $base) {
            config(['staff.frontend_url' => $base]);
            $mail = new StaffAssignmentMail('Alex', [
                'reference' => 'REF-1', 'practice_area' => 'Family Law', 'matter_type' => 'Divorce',
                'priority' => 'High', 'assigned_by' => 'Manager', 'assigned_at' => '1 December 2026, 12:00 GMT',
            ]);
            $this->assertStringContainsString(rtrim($base, '/').'/my-work', $mail->render());
        }
    }
}
