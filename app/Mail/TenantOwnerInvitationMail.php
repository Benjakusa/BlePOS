<?php

namespace App\Mail;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TenantOwnerInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $owner, public Tenant $tenant, #[\SensitiveParameter] public string $token) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Set up your SangoPOS business account');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.tenant-owner-invitation', with: [
            'owner' => $this->owner,
            'tenant' => $this->tenant,
            'url' => route('tenant.invitation.accept', ['token' => $this->token, 'email' => $this->owner->email]),
        ]);
    }
}
