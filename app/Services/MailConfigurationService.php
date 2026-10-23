<?php

namespace App\Services;

use App\Models\NotificationChannel;
use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;

class MailConfigurationService
{
    public function run(Closure $callback): mixed
    {
        $channel = NotificationChannel::configuration(NotificationChannel::SMTP_MAIL);
        $settings = $channel?->settings ?? [];

        if (! $channel?->is_active || ! $this->isConfigured($settings)) {
            return $callback();
        }

        $previousDefault = config('mail.default');
        $previousFrom = config('mail.from');
        $previousMailer = config('mail.mailers.admin_smtp');

        Config::set('mail.mailers.admin_smtp', [
            'transport' => 'smtp',
            'scheme' => $settings['encryption'] === 'ssl' ? 'smtps' : null,
            'host' => $settings['host'],
            'port' => (int) $settings['port'],
            'username' => $settings['username'],
            'password' => $settings['password'],
            'timeout' => 15,
            'local_domain' => config('mail.mailers.smtp.local_domain'),
        ]);
        Config::set('mail.default', 'admin_smtp');
        Config::set('mail.from', [
            'address' => $settings['from_address'],
            'name' => $settings['from_name'],
        ]);
        Mail::purge('admin_smtp');

        try {
            return $callback();
        } finally {
            Mail::purge('admin_smtp');
            Config::set('mail.default', $previousDefault);
            Config::set('mail.from', $previousFrom);
            Config::set('mail.mailers.admin_smtp', $previousMailer);
        }
    }

    private function isConfigured(array $settings): bool
    {
        foreach (['host', 'port', 'username', 'password', 'from_address', 'from_name', 'encryption'] as $key) {
            if (! filled($settings[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
