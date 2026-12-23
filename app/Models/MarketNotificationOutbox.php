<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Staged market delivery metadata only: never put contact details, raw errors or provider payloads here. */
final class MarketNotificationOutbox extends Model
{
    public const REASONS = [
        'recipient_missing', 'recipient_changed', 'claim_uncertain', 'invalid_state', 'retry_exhausted',
        'invalid_event', 'invalid_destination', 'recipient_unavailable', 'event_obsolete', 'invalid_snapshot',
        'outcome_unknown', 'pre_accept_failure', 'transport_unavailable',
    ];

    protected $table = 'market_notification_outbox';

    protected $fillable = [
        'order_id', 'event_key', 'event_type', 'channel', 'country_code', 'currency',
        'recipient_fingerprint', 'status', 'attempts', 'available_at', 'lease_token',
        'lease_expires_at', 'accepted_at', 'last_error_code', 'transport',
    ];

    protected $hidden = ['recipient_fingerprint', 'lease_token'];

    protected function casts(): array
    {
        return ['order_id'=>'integer', 'attempts'=>'integer', 'available_at'=>'datetime',
            'lease_expires_at'=>'datetime', 'accepted_at'=>'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(static function (self $notice) {
            if ($notice->isDirty('recipient_fingerprint') && $notice->recipient_fingerprint !== null
                && !preg_match('/\A[a-f0-9]{64}\z/', $notice->recipient_fingerprint)) {
                throw new LogicException('A recipient must be represented by an opaque fingerprint.');
            }
            if ($notice->isDirty('last_error_code') && $notice->last_error_code !== null
                && !in_array($notice->last_error_code, self::REASONS, true)) {
                throw new LogicException('Only a known notification error category may be retained.');
            }
        });
        static::updating(static function (self $notice) {
            if ($notice->isDirty(['order_id', 'event_key', 'event_type', 'channel', 'country_code',
                'currency', 'recipient_fingerprint','transport'])) {
                throw new LogicException('Notification event, market and destination are immutable.');
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
