<?php

namespace App\Mail;

use App\Models\ContactMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ContactMessageAdminMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public ContactMessage $contactMessage) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('store.feedback_email_subject', [
                'subject' => $this->contactMessage->subject ?: __('store.complaints_suggestions'),
            ])
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.admin-contact-message',
            with: ['contactMessage' => $this->contactMessage],
        );
    }
}
