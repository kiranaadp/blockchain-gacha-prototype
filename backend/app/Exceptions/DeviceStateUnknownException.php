<?php

namespace App\Exceptions;

use RuntimeException;

class DeviceStateUnknownException extends RuntimeException
{
    public function __construct(string $message = 'Device state is UNKNOWN; reconciliation is required before sending actuator commands.')
    {
        parent::__construct($message);
    }
}
