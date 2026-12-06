<?php

namespace App\Console\Commands;

use App\Enums\StockMovementType;
use App\Services\InventoryService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Signature('inventory:verify-ledger {--tenant= : Verify a specific tenant ID} {--shop= : Verify a specific shop ID} {--json : Output report as JSON}')]
#[Description('Verify inventory_stocks balances against immutable stock_movements ledger without altering balances.')]
class VerifyInventoryLedger extends Command
{
    public function handle(InventoryService $inventory): int
    {
        $tenantId = $this->option('tenant') !== null ? (int) $this->option('tenant') : null;
        $shopId = $this->option('shop') !== null ? (int) $this->option('shop') : null;
        $asJson = (bool) $this->option('json');

        $discrepancies = [];

        // 1. Compare inventory_stocks.quantity against sum(stock_movements.quantity)
        $stockQuery = DB::table('inventory_stocks')
            ->select(['id', 'tenant_id', 'shop_id', 'product_id', 'quantity', 'reserved_quantity', 'avg_cost']);
        if ($tenantId !== null) {
            $stockQuery->where('tenant_id', $tenantId);
        }
        if ($shopId !== null) {
            $stockQuery->where('shop_id', $shopId);
        }

        $stocks = $stockQuery->orderBy('tenant_id')->orderBy('shop_id')->orderBy('product_id')->get();
        $stockMap = [];
        foreach ($stocks as $stock) {
            $key = "{$stock->tenant_id}:{$stock->shop_id}:{$stock->product_id}";
            $stockMap[$key] = $stock;
        }

        $reservationTypes = [
            StockMovementType::RESERVE->value,
            StockMovementType::RESERVE_CONSUME->value,
            StockMovementType::RESERVE_RELEASE->value,
        ];

        $movementSumQuery = DB::table('stock_movements')
            ->selectRaw('tenant_id, shop_id, product_id, SUM(quantity) as net_quantity, COUNT(*) as movement_count')
            ->whereNotIn('type', $reservationTypes)
            ->groupBy('tenant_id', 'shop_id', 'product_id');

        if ($tenantId !== null) {
            $movementSumQuery->where('tenant_id', $tenantId);
        }
        if ($shopId !== null) {
            $movementSumQuery->where('shop_id', $shopId);
        }

        $movementSums = $movementSumQuery->get();
        $movementMap = [];
        foreach ($movementSums as $row) {
            $key = "{$row->tenant_id}:{$row->shop_id}:{$row->product_id}";
            $movementMap[$key] = $row;
        }

        $allKeys = array_unique(array_merge(array_keys($stockMap), array_keys($movementMap)));
        sort($allKeys);

        foreach ($allKeys as $key) {
            $stock = $stockMap[$key] ?? null;
            $mov = $movementMap[$key] ?? null;

            $tId = (int) ($stock->tenant_id ?? $mov->tenant_id);
            $sId = (int) ($stock->shop_id ?? $mov->shop_id);
            $pId = (int) ($stock->product_id ?? $mov->product_id);

            $stockQty = $inventory->normalizeDecimal((string) ($stock->quantity ?? '0.0000'), 4);
            $ledgerQty = $inventory->normalizeDecimal((string) ($mov->net_quantity ?? '0.0000'), 4);

            if ($stock === null && bccomp($ledgerQty, '0.0000', 4) !== 0) {
                $discrepancies[] = [
                    'kind' => 'missing_stock_row',
                    'tenant_id' => $tId,
                    'shop_id' => $sId,
                    'product_id' => $pId,
                    'stock_quantity' => '0.0000',
                    'ledger_quantity' => $ledgerQty,
                    'message' => "Movements exist (net {$ledgerQty}) without an inventory_stocks row.",
                ];
            } elseif (bccomp($stockQty, $ledgerQty, 4) !== 0) {
                $discrepancies[] = [
                    'kind' => 'quantity_mismatch',
                    'tenant_id' => $tId,
                    'shop_id' => $sId,
                    'product_id' => $pId,
                    'stock_quantity' => $stockQty,
                    'ledger_quantity' => $ledgerQty,
                    'difference' => bcsub($stockQty, $ledgerQty, 4),
                    'message' => "Stock balance ({$stockQty}) does not match ledger sum ({$ledgerQty}).",
                ];
            }
        }

        // 2. Verify balance_before -> balance_after continuity per (tenant_id, shop_id, product_id)
        $chainQuery = DB::table('stock_movements')
            ->select(['id', 'tenant_id', 'shop_id', 'product_id', 'type', 'quantity', 'balance_before', 'balance_after'])
            ->orderBy('tenant_id')
            ->orderBy('shop_id')
            ->orderBy('product_id')
            ->orderBy('id');
        if ($tenantId !== null) {
            $chainQuery->where('tenant_id', $tenantId);
        }
        if ($shopId !== null) {
            $chainQuery->where('shop_id', $shopId);
        }

        $prevKey = null;
        $prevAfter = null;
        foreach ($chainQuery->cursor() as $row) {
            $rowKey = "{$row->tenant_id}:{$row->shop_id}:{$row->product_id}";
            $before = $inventory->normalizeDecimal((string) $row->balance_before, 4);
            $delta = $inventory->normalizeDecimal((string) $row->quantity, 4);
            $after = $inventory->normalizeDecimal((string) $row->balance_after, 4);

            if (bccomp(bcadd($before, $delta, 4), $after, 4) !== 0) {
                $discrepancies[] = [
                    'kind' => 'movement_math_mismatch',
                    'tenant_id' => (int) $row->tenant_id,
                    'shop_id' => (int) $row->shop_id,
                    'product_id' => (int) $row->product_id,
                    'movement_id' => (int) $row->id,
                    'message' => "Movement #{$row->id}: {$before} + {$delta} != {$after}.",
                ];
            }

            if ($prevKey === $rowKey && $prevAfter !== null && bccomp($prevAfter, $before, 4) !== 0) {
                $discrepancies[] = [
                    'kind' => 'chain_gap',
                    'tenant_id' => (int) $row->tenant_id,
                    'shop_id' => (int) $row->shop_id,
                    'product_id' => (int) $row->product_id,
                    'movement_id' => (int) $row->id,
                    'message' => "Movement #{$row->id} balance_before ({$before}) != previous balance_after ({$prevAfter}).",
                ];
            }

            $prevKey = $rowKey;
            $prevAfter = $after;
        }

        // 3. Verify reserved_quantity against active sale_stock_reservations
        $resSumQuery = DB::table('sale_stock_reservations')
            ->selectRaw('tenant_id, shop_id, product_id, SUM(quantity) as reserved_sum')
            ->where('status', 'reserved')
            ->groupBy('tenant_id', 'shop_id', 'product_id');
        if ($tenantId !== null) {
            $resSumQuery->where('tenant_id', $tenantId);
        }
        if ($shopId !== null) {
            $resSumQuery->where('shop_id', $shopId);
        }

        $resMap = [];
        foreach ($resSumQuery->get() as $res) {
            $resMap["{$res->tenant_id}:{$res->shop_id}:{$res->product_id}"] = $inventory->normalizeDecimal((string) $res->reserved_sum, 4);
        }

        foreach ($stockMap as $key => $stock) {
            $stockReserved = $inventory->normalizeDecimal((string) $stock->reserved_quantity, 4);
            $expectedReserved = $resMap[$key] ?? '0.0000';
            if (bccomp($stockReserved, $expectedReserved, 4) !== 0) {
                $discrepancies[] = [
                    'kind' => 'reservation_mismatch',
                    'tenant_id' => (int) $stock->tenant_id,
                    'shop_id' => (int) $stock->shop_id,
                    'product_id' => (int) $stock->product_id,
                    'stock_reserved' => $stockReserved,
                    'expected_reserved' => $expectedReserved,
                    'message' => "Reserved quantity ({$stockReserved}) != active reservations ({$expectedReserved}).",
                ];
            }
        }

        // 4. Detect duplicate void reversals or missing sale movements on completed sales
        $hasConsumptionPolicy = Schema::hasColumn('products', 'consumption_policy');
        $saleQuery = DB::table('sales')
            ->select(['id', 'tenant_id', 'shop_id', 'sale_number', 'status'])
            ->whereIn('status', ['completed', 'voided']);
        if ($tenantId !== null) {
            $saleQuery->where('tenant_id', $tenantId);
        }
        if ($shopId !== null) {
            $saleQuery->where('shop_id', $shopId);
        }

        foreach ($saleQuery->orderBy('id')->cursor() as $sale) {
            $saleMovements = DB::table('stock_movements')
                ->where('tenant_id', $sale->tenant_id)
                ->where('shop_id', $sale->shop_id)
                ->whereIn('reference_type', ['Sale', 'App\\Models\\Sale'])
                ->where('reference_id', (string) $sale->id)
                ->get(['id', 'type', 'product_id', 'quantity', 'movement_group_id']);

            $soldQtyTotal = '0.0000';
            $voidQtyTotal = '0.0000';
            foreach ($saleMovements as $m) {
                if ($m->type === StockMovementType::SALE->value) {
                    $soldQtyTotal = bcadd($soldQtyTotal, ltrim($inventory->normalizeDecimal((string) $m->quantity, 4), '-'), 4);
                } elseif ($m->type === StockMovementType::VOID->value) {
                    $voidQtyTotal = bcadd($voidQtyTotal, ltrim($inventory->normalizeDecimal((string) $m->quantity, 4), '-'), 4);
                }
            }

            if ($sale->status === 'voided' && bccomp($voidQtyTotal, $soldQtyTotal, 4) > 0) {
                $discrepancies[] = [
                    'kind' => 'duplicate_void_movement',
                    'tenant_id' => (int) $sale->tenant_id,
                    'shop_id' => (int) $sale->shop_id,
                    'sale_id' => (int) $sale->id,
                    'message' => "Sale #{$sale->sale_number} voided quantity ({$voidQtyTotal}) exceeds sold quantity ({$soldQtyTotal}).",
                ];
            }

            $itemQuery = DB::table('sale_items')
                ->join('products', 'products.id', '=', 'sale_items.product_id')
                ->where('sale_items.sale_id', $sale->id)
                ->select([
                    'sale_items.id',
                    'sale_items.product_id',
                    'sale_items.quantity',
                    'sale_items.movement_group_id',
                    'products.track_stock',
                ]);
            if ($hasConsumptionPolicy) {
                $itemQuery->addSelect('products.consumption_policy');
            }

            foreach ($itemQuery->get() as $item) {
                $policy = $hasConsumptionPolicy ? ($item->consumption_policy ?? 'own_stock') : 'own_stock';
                if (! $item->track_stock && $policy === 'own_stock') {
                    continue;
                }
                if ($policy === 'none' || $policy === 'manual') {
                    continue;
                }

                $hasMatchingMovement = $item->movement_group_id
                    ? $saleMovements->contains(fn ($m): bool => $m->movement_group_id === $item->movement_group_id && $m->type === StockMovementType::SALE->value)
                    : $saleMovements->contains(fn ($m): bool => (int) $m->product_id === (int) $item->product_id && $m->type === StockMovementType::SALE->value);

                if ($policy === 'own_stock' && $item->track_stock && ! $hasMatchingMovement) {
                    $discrepancies[] = [
                        'kind' => 'missing_sale_movement',
                        'tenant_id' => (int) $sale->tenant_id,
                        'shop_id' => (int) $sale->shop_id,
                        'sale_id' => (int) $sale->id,
                        'product_id' => (int) $item->product_id,
                        'message' => "Sale #{$sale->sale_number} item #{$item->id} (product #{$item->product_id}) has no stock deduction movement.",
                    ];
                }
            }
        }

        $report = [
            'status' => $discrepancies === [] ? 'ok' : 'discrepancies_found',
            'checked_balances' => count($allKeys),
            'discrepancy_count' => count($discrepancies),
            'discrepancies' => $discrepancies,
        ];

        if ($asJson) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $discrepancies === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->info("Checked {$report['checked_balances']} product/shop ledger balance(s).");

        if ($discrepancies === []) {
            $this->info('Inventory ledger verification passed with 0 discrepancies.');

            return self::SUCCESS;
        }

        $this->error("Found {$report['discrepancy_count']} ledger discrepancy(ies):");
        $this->table(
            ['Kind', 'Tenant', 'Shop', 'Product', 'Details'],
            array_map(fn (array $d): array => [
                $d['kind'],
                (string) ($d['tenant_id'] ?? '-'),
                (string) ($d['shop_id'] ?? '-'),
                (string) ($d['product_id'] ?? '-'),
                $d['message'],
            ], $discrepancies)
        );

        return self::FAILURE;
    }
}
