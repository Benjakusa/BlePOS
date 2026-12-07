<?php

namespace App\Services\Etims;

use DateTimeImmutable;

/** Holds Retry-After from the most recent synchronous DigiTax request. */
class DigitaxRetryAfterState
{
    private ?int $seconds = null;

    public function reset(): void
    {
        $this->seconds = null;
    }

    public function record(string $value): void
    {
        $seconds = filter_var($value, FILTER_VALIDATE_INT);
        if ($seconds !== false) {
            $this->seconds = max(1, (int) $seconds);

            return;
        }

        try {
            $this->seconds = max(1, (new DateTimeImmutable($value))->getTimestamp() - time());
        } catch (\Throwable) {
            // Ignore malformed Retry-After values and let the job use exponential backoff.
        }
    }

    public function consume(): ?int
    {
        $seconds = $this->seconds;
        $this->reset();

        return $seconds;
    }
}
