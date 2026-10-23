<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class PaymentException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $errorCode = null,
        public readonly bool $reportable = true,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
