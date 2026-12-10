<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class PaymentProviderUnavailableException extends RuntimeException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly bool $ambiguousOutcome = false,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
