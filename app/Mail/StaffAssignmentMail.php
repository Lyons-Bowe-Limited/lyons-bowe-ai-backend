<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class StaffAssignmentMail extends Mailable
{
    public function __construct(public string $firstName, public array $assignment) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New enquiry assigned to you | Lyons Bowe');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.staff-assignment', with: [
            'workUrl' => rtrim(config('staff.frontend_url'), '/').'/my-work',
        ]);
    }
}
