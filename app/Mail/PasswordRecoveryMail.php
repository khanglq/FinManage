<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class PasswordRecoveryMail extends Mailable
{
    public function __construct(public readonly string $recoveryUrl, public readonly string $targetEmail, public readonly CarbonInterface $expiresAt) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.recovery_subject'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.password-recovery', text: 'emails.password-recovery-text');
    }
}
