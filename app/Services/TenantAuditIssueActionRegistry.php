<?php

namespace App\Services;

use App\Models\TenantAuditIssue;

/** Defines the authenticated investigation destination and guidance for every supported audit rule. */
class TenantAuditIssueActionRegistry
{
    /** @var array<string, array{label: string, guidance: string}> */
    private const RULES = [
        'inventory.quantity_mismatch' => [
            'label' => 'Count & Resolve',
            'guidance' => 'Count the item; confirm to apply a correction movement.',
        ],
        'inventory.missing_stock_row' => [
            'label' => 'Count & Resolve',
            'guidance' => 'Verify the count; confirm to apply a correction movement.',
        ],
        'inventory.movement_math_mismatch' => [
            'label' => 'Review Movement',
            'guidance' => 'Inspect the movement and history. Historical entries are not rewritten.',
        ],
        'inventory.chain_gap' => [
            'label' => 'Review History',
            'guidance' => 'Find the movement that caused the balance gap.',
        ],
        'inventory.reservation_mismatch' => [
            'label' => 'Review Reservations',
            'guidance' => 'Compare active orders with reserved stock.',
        ],
        'inventory.duplicate_void_movement' => [
            'label' => 'Review Reversal',
            'guidance' => 'Compare sold and reversed quantities. Keep history unchanged.',
        ],
        'inventory.missing_sale_movement' => [
            'label' => 'Review Sale',
            'guidance' => 'Check the sale and related stock movements.',
        ],
        'cash.shift_variance' => [
            'label' => 'Review Shift',
            'guidance' => 'Check the count and Z report; record the outcome.',
        ],
    ];

    /** @return array{label: string, url: string, guidance: string, supported: bool} */
    public function for(TenantAuditIssue $issue): array
    {
        $rule = self::RULES[$issue->rule_key] ?? [
            'label' => 'Investigate Finding',
            'guidance' => 'Review the evidence and record the investigation before resolving this finding.',
        ];

        return [
            ...$rule,
            'url' => route('tenant.audit-issues.show', $issue).'#resolution',
            'supported' => isset(self::RULES[$issue->rule_key]),
        ];
    }

    /** @return array{title: string, summary: string} */
    public function concise(TenantAuditIssue $issue): array
    {
        $evidence = $issue->evidence ?? [];

        if ($issue->rule_key === 'cash.shift_variance') {
            $variance = (string) ($evidence['variance'] ?? '0.00');
            $shortage = bccomp($variance, '0.00', 2) < 0;
            $shift = $evidence['shift_number'] ?? '#'.($evidence['shift_id'] ?? $issue->subject_id);

            return [
                'title' => ($shortage ? 'Cash shortage' : 'Cash overage').' · '.$shift,
                'summary' => 'Expected KES '.($evidence['expected_cash'] ?? '—').' · Counted KES '.($evidence['actual_cash'] ?? '—').' · Difference KES '.$variance.'. Review shift.',
            ];
        }

        $product = isset($evidence['product_id']) ? ' · Product #'.$evidence['product_id'] : '';
        $movement = isset($evidence['movement_id']) ? ' · Movement #'.$evidence['movement_id'] : '';
        $sale = isset($evidence['sale_id']) ? ' · Sale #'.$evidence['sale_id'] : '';

        return match ($issue->rule_key) {
            'inventory.quantity_mismatch' => [
                'title' => 'Stock mismatch'.$product,
                'summary' => 'Stock '.($evidence['stock_quantity'] ?? '—').' · Ledger '.($evidence['ledger_quantity'] ?? '—').' · Difference '.$this->signed((string) ($evidence['difference'] ?? '0')).'. Count physically; submit correction.',
            ],
            'inventory.missing_stock_row' => [
                'title' => 'Missing stock row'.$product,
                'summary' => 'Ledger '.($evidence['ledger_quantity'] ?? '—').' · Balance row missing. Verify count; submit correction.',
            ],
            'inventory.movement_math_mismatch' => [
                'title' => 'Movement math error'.$product.$movement,
                'summary' => 'Movement balance values do not add up. Review history; do not edit this entry.',
            ],
            'inventory.chain_gap' => [
                'title' => 'Movement history gap'.$product.$movement,
                'summary' => 'Movement balance does not continue from the previous entry. Review history.',
            ],
            'inventory.reservation_mismatch' => [
                'title' => 'Reservation mismatch'.$product,
                'summary' => 'Reserved '.($evidence['stock_reserved'] ?? '—').' · Active orders '.($evidence['expected_reserved'] ?? '—').'. Review reservations.',
            ],
            'inventory.duplicate_void_movement' => [
                'title' => 'Duplicate sale reversal'.$sale,
                'summary' => 'Reversed quantity exceeds sold quantity. Review sale and movements.',
            ],
            'inventory.missing_sale_movement' => [
                'title' => 'Missing sale deduction'.$sale.$product,
                'summary' => 'Sale has no matching stock deduction. Review sale and movements.',
            ],
            default => [
                'title' => $issue->title,
                'summary' => 'Review the evidence and record the resolution.',
            ],
        };
    }

    private function signed(string $number): string
    {
        return str_starts_with($number, '-') || bccomp($number, '0', 4) === 0 ? $number : '+'.$number;
    }
}
