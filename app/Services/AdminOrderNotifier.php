<?php

namespace App\Services;

use App\Mail\NewOrderAdminMail;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class AdminOrderNotifier
{
    public function __construct(private readonly MailConfigurationService $mailConfiguration) {}

    public function notify(Order $order): void
    {
        if (!\App\Services\Notifications\LegacyNotificationBoundary::allows($order)) {
            return;
        }

        $emails = User::query()->where('is_admin', true)->pluck('email')
            ->merge([
                Setting::valueOf('order_notification_email'),
                Setting::valueOf('email'),
            ])
            ->filter(fn ($email) => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values();

        if ($emails->isEmpty()) {
            return;
        }

        $order->loadMissing('items');

        $this->mailConfiguration->run(function () use ($emails, $order): void {
            foreach ($emails as $email) {
                Mail::to($email)->send(new NewOrderAdminMail($order));
            }
        });
    }
}
