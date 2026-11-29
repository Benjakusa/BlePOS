<?php

namespace App\Services\Printing;

readonly class Quote
{
    public function __construct(
        public int $unitPrice,
        public int $lineTotal,
        public array $breakdown,
        public int $ruleId,
    ) {}

    public function toArray(): array
    {
        return [
            'unit_price' => $this->unitPrice,
            'line_total' => $this->lineTotal,
            'breakdown' => $this->breakdown,
            'rule_id' => $this->ruleId,
        ];
    }
}
