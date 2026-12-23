<?php

namespace App\Services\Payments;

/**
 * Local staging simulator only: no network client, HTTP address or credentials in this contract.
 * The transport must bind creation/inquiry to the persisted attempt, merchant, region and both provider IDs.
 * Fixtures use MyFatoorah's v3 envelopes; real merchant payments are explicitly out of scope.
 */
interface MarketMyFatoorahTransport
{
    public function create(array $profile, array $order, string $requestJson): array;

    public function inquire(array $profile, array $order, string $invoiceId, string $paymentId): array;
}
