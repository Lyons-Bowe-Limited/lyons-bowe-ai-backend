<?php

namespace Tests\Feature;

use App\Mail\StaffActivationMail;
use App\Mail\StaffAssignmentMail;
use App\Models\StaffUser;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailBrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_existing_email_paths_and_assignment_mail_share_the_branded_header(): void
    {
        $user = User::factory()->create();
        $staff = new StaffUser(['first_name' => 'Alex']);
        $emails = [
            'verification' => (new VerifyEmailNotification)->toMail($user)->render(),
            'password reset' => (new ResetPasswordNotification('reset-token'))->toMail($user)->render(),
            'invitation/activation' => (new StaffActivationMail($staff, 'https://team.example/activate?token=activation-token'))->render(),
            'assignment' => (new StaffAssignmentMail('Alex', [
                'reference' => 'REF-123', 'practice_area' => 'Family Law', 'matter_type' => 'Divorce',
                'priority' => 'High', 'assigned_by' => 'Manager', 'assigned_at' => '1 December 2026, 12:00 GMT',
            ]))->render(),
        ];
        foreach ($emails as $name => $html) {
            $html = (string) $html;
            $this->assertMatchesRegularExpression('/<td[^>]*class="header"[^>]*background-color:\s*#00232e/i', $html, $name);
            $this->assertStringContainsString('alt="Lyons Bowe Logo"', $html, $name);
            $this->assertStringContainsString('67d32a350becfce0b9a4cb05_logo%20(3).avif', $html, $name);
            $this->assertStringNotContainsString('#353535', $html, $name);
        }
        $this->assertStringContainsString('reset-token', (string) $emails['password reset']);
        $this->assertStringContainsString('expires=', (string) $emails['verification']);
        $this->assertStringContainsString('signature=', (string) $emails['verification']);
        $this->assertStringContainsString('activation-token', $emails['invitation/activation']);
        $this->assertStringContainsString('This link expires in 24 hours and can only be used once.', $emails['invitation/activation']);
        $this->assertStringContainsString('Assignment date and time', $emails['assignment']);
        $this->assertStringContainsString('1 December 2026, 12:00 GMT', $emails['assignment']);
        $this->assertStringContainsString('<table', $emails['assignment']);
    }
}
