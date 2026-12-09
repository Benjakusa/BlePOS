<?php

namespace App\Services;

use RuntimeException;
use Throwable;

class TwilioSmsException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $outcomeUnknown = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
