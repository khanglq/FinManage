<?php

namespace App\Mail;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class EmailVerificationMail extends Mailable
{
    public function __construct(
        public readonly string $verificationUrl,
        public readonly ?User $user = null,
        public readonly ?string $targetEmail = null,
        public readonly ?CarbonInterface $expiresAt = null,
        public readonly string $purpose = 'verify',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __($this->purpose === 'change' ? 'mail.change_subject' : 'mail.verify_subject'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.verify-email', text: 'emails.verify-email-text');
    }
}
