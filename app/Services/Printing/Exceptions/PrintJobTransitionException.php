<?php

namespace App\Services\Printing\Exceptions;

use RuntimeException;

class PrintJobTransitionException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $statusCode = 409,
    ) {
        parent::__construct($message);
    }
}
