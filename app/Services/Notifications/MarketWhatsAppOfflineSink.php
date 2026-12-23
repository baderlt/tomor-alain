<?php

namespace App\Services\Notifications;

use DomainException;

/**
 * Private preview only. This is a simulator: no SDK, queue, IO, or actual recipient.
 * Its result can be rolled back with the outbox transaction; it is not a provider receipt.
 */
final class MarketWhatsAppOfflineSink
{
    public function __construct(private readonly string $outcome = 'simulated') {}

    public function simulate(#[\SensitiveParameter] string $recipient, #[\SensitiveParameter] array $message): string
    {
        if (!app()->environment(['local', 'testing', 'staging'])
            || !in_array($this->outcome, ['simulated', 'retryable', 'uncertain'], true)
            || ($this->outcome !== 'simulated' && !app()->environment('testing'))) {
            throw new DomainException('Notification simulation unavailable.');
        }
        // Only synthetic tests can inject a pre-accept failure or an ambiguous outcome.
        // Deliberately neither log nor retain the destination or message.
        return $this->outcome;
    }
}
