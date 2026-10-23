<?php

namespace App\Services;

use App\Mail\ContactMessageAdminMail;
use App\Models\ContactMessage;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class AdminContactMessageNotifier
{
    public function __construct(private readonly MailConfigurationService $mailConfiguration) {}

    public function notify(ContactMessage $message): void
    {
        $emails = User::query()->where('is_admin', true)->pluck('email')
            ->merge([
                Setting::valueOf('order_notification_email'),
                Setting::valueOf('email'),
            ])
            ->filter(fn ($email) => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values();

        $this->mailConfiguration->run(function () use ($emails, $message): void {
            foreach ($emails as $email) {
                Mail::to($email)->send(new ContactMessageAdminMail($message));
            }
        });
    }
}
