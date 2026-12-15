<?php

namespace App\Mail;

use App\Models\FinanceScopeInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrganizationInvitationMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public string $inviteUrl;

    public function __construct(public FinanceScopeInvitation $invitation, public string $plainToken)
    {
        $this->inviteUrl = url("/organization-invitations/{$plainToken}");
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.organization_subject', ['name' => $this->invitation->financeScope->name]));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.invitation', text: 'emails.invitation-text', with: ['kind' => 'organization']);
    }
}
