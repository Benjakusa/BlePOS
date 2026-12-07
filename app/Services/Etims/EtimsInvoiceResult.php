<?php

namespace App\Services\Etims;

final readonly class EtimsInvoiceResult
{
    public function __construct(
        public bool $success,
        public string $status,
        public ?string $receiptNumber = null,
        public ?string $qrUrl = null,
        public ?string $error = null,
        public bool $retryable = false,
        public ?int $retryAfterSeconds = null,
    ) {}
}
