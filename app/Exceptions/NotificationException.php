<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class NotificationException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly bool $deliveryUncertain = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
