<?php

namespace App\Models;

use App\Casts\OrderAmount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Local staged ledger. This model is never a provider client and stores no credentials. */
final class MarketPaymentAttempt extends Model
{
    protected $fillable = [
        'order_id', 'public_id', 'attempt_number', 'idempotency_key', 'country_code', 'currency',
        'amount', 'provider', 'mode', 'region', 'account_id', 'provider_reference', 'provider_payment_id',
        'status', 'active_slot', 'simulated_state', 'reconciliation_required', 'last_event_id', 'paid_at',
    ];

    protected $hidden = ['idempotency_key', 'account_id', 'simulated_state', 'last_event_id'];

    protected function casts(): array
    {
        return ['order_id'=>'integer', 'attempt_number'=>'integer', 'active_slot'=>'integer',
            'amount'=>OrderAmount::class, 'reconciliation_required'=>'boolean', 'paid_at'=>'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $attempt) {
            foreach (['public_id','idempotency_key'] as $key) {
                if (is_string($attempt->getAttribute($key))) {
                    $attempt->setAttribute($key, strtolower($attempt->getAttribute($key)));
                }
            }
        });
        static::saving(static function (self $attempt) {
            if ($attempt->active_slot !== null && $attempt->active_slot !== 1) {
                throw new LogicException('An active payment slot may only be one or null.');
            }
        });
        static::updating(static function (self $attempt) {
            if ($attempt->isDirty(['order_id','attempt_number','public_id','idempotency_key','country_code',
                'currency','amount','provider','mode','region','account_id'])) {
                throw new LogicException('Payment attempt origin and money are immutable.');
            }
            foreach (['provider_reference','provider_payment_id'] as $key) {
                if ($attempt->isDirty($key)) {
                    $raw = $attempt->getRawOriginal();
                    $hasIdentifier = array_key_exists($key,$raw) ? $raw[$key] !== null
                        : $attempt->newQuery()->whereKey($attempt->getKey())->whereNotNull($key)->exists();
                    if ($hasIdentifier) {
                        throw new LogicException('An assigned external payment identifier cannot be replaced.');
                    }
                }
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
