<?php

namespace App\Exceptions;

use RuntimeException;

class InsufficientBalanceException extends RuntimeException
{
    public function __construct(
        public readonly int $availableBalance,
        public readonly int $requiredAmount,
    ) {
        parent::__construct(
            "Insufficient available balance ({$availableBalance} IDR) for required amount ({$requiredAmount} IDR)."
        );
    }
}
