<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class NotificationChannel extends Model
{
    public const TWILIO_WHATSAPP = 'twilio_whatsapp';

    public const SMTP_MAIL = 'smtp_mail';

    private const CACHE_PREFIX = 'notification.channel.';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(fn (self $channel) => Cache::forget(self::CACHE_PREFIX.$channel->code));
        static::deleted(fn (self $channel) => Cache::forget(self::CACHE_PREFIX.$channel->code));
    }

    public static function configuration(string $code): ?self
    {
        return Cache::remember(
            self::CACHE_PREFIX.$code,
            now()->addHour(),
            fn () => static::query()->where('code', $code)->first(),
        );
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'settings' => 'encrypted:array',
        ];
    }
}
