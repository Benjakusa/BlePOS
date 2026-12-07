<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Models\InventoryStock;
use App\Models\PharmacyBatch;
use App\Models\PharmacyDispensingLog;
use App\Models\PharmacyPrescription;
use App\Models\PharmacyPrescriptionItem;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PharmacyService
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    /**
     * Record a new stock batch for a pharmaceutical product.
     *
     * @param  array{batch_number: string, expiry_date: string, supplier_name?: ?string, manufacturing_date?: ?string, initial_quantity: numeric|string, unit_cost?: numeric|string, is_quarantined?: bool, quarantine_reason?: ?string}  $data
     */
    public function recordBatch(Shop $shop, Product $product, array $data, ?User $user = null, bool $adjustInventory = true): PharmacyBatch
    {
        return DB::transaction(function () use ($shop, $product, $data, $user, $adjustInventory): PharmacyBatch {
            abort_unless((int) $product->tenant_id === (int) $shop->tenant_id, 404);
            $initialQty = (float) $data['initial_quantity'];
            if ($initialQty <= 0) {
                throw ValidationException::withMessages(['initial_quantity' => 'Batch quantity must be greater than zero.']);
            }

            if (! $adjustInventory) {
                $stock = InventoryStock::withoutGlobalScopes()
                    ->where('tenant_id', $shop->tenant_id)
                    ->where('shop_id', $shop->id)
                    ->where('product_id', $product->id)
                    ->lockForUpdate()
                    ->first();
                $batchedQuantity = (float) PharmacyBatch::withoutGlobalScopes()
                    ->where('tenant_id', $shop->tenant_id)
                    ->where('shop_id', $shop->id)
                    ->where('product_id', $product->id)
                    ->sum('current_quantity');
                $unbatchedQuantity = max(0, (float) ($stock?->quantity ?? 0) - $batchedQuantity);
                if ($initialQty > $unbatchedQuantity + 0.00001) {
                    throw ValidationException::withMessages([
                        'initial_quantity' => "Only {$unbatchedQuantity} unbatched units are available in Inventory to link.",
                    ]);
                }
            }

            $batch = PharmacyBatch::query()->create([
                'tenant_id' => $shop->tenant_id,
                'shop_id' => $shop->id,
                'product_id' => $product->id,
                'batch_number' => $data['batch_number'],
                'supplier_name' => $data['supplier_name'] ?? null,
                'manufacturing_date' => $data['manufacturing_date'] ?? null,
                'expiry_date' => $data['expiry_date'],
                'initial_quantity' => $initialQty,
                'current_quantity' => $initialQty,
                'unit_cost' => (float) ($data['unit_cost'] ?? $product->cost_price),
                'is_quarantined' => $data['is_quarantined'] ?? false,
                'quarantine_reason' => $data['quarantine_reason'] ?? null,
            ]);

            // Adjust shop inventory balance for this product if not quarantined
            if ($adjustInventory && ! $batch->is_quarantined) {
                $this->inventoryService->adjustStock(
                    product: $product,
                    shop: $shop,
                    quantityDelta: $initialQty,
                    type: StockMovementType::BATCH_INTAKE,
                    user: $user,
                    reason: "Pharmacy Batch Intake #{$batch->batch_number}",
                    referenceType: 'PharmacyBatch',
                    referenceId: (string) $batch->id,
                    unitCost: $data['unit_cost'] ?? $product->cost_price,
                );
            }

            return $batch;
        });
    }

    /**
     * Enforce strict clinical safety checks before POS sale or dispensing.
     *
     * @throws ValidationException
     */
    public function validateItemForSale(
        Shop $shop,
        Product $product,
        ?int $batchId = null,
        ?User $authorizingPharmacist = null,
        float $quantity = 0,
        ?int $prescriptionId = null
    ): ?PharmacyBatch {
        $batch = null;

        if ($batchId) {
            $batch = PharmacyBatch::query()
                ->where('shop_id', $shop->id)
                ->where('product_id', $product->id)
                ->findOrFail($batchId);
        } else {
            // FEFO: Pick earliest-expiring active non-quarantined batch with available quantity
            $batch = PharmacyBatch::query()
                ->where('shop_id', $shop->id)
                ->where('product_id', $product->id)
                ->where('is_quarantined', false)
                ->where('current_quantity', '>=', $quantity)
                ->lockForUpdate()
                ->orderBy('expiry_date', 'asc')
                ->first();
        }

        if (! $batch) {
            throw ValidationException::withMessages([
                'batch' => "Dispensing blocked: {$product->name} has no available, non-quarantined pharmacy batch. Record the supplier's actual batch and expiry in Pharmacy Operations. If its stock is already in Inventory, link it as existing stock so it is not counted twice.",
            ]);
        }
        if ((float) $batch->current_quantity < $quantity) {
            throw ValidationException::withMessages(['batch' => "Dispensing blocked: batch #{$batch->batch_number} has insufficient quantity."]);
        }

        $requiresPrescription = (bool) ($product->metadata['requires_prescription'] ?? false);
        if ($requiresPrescription) {
            $prescription = $prescriptionId ? PharmacyPrescription::query()->where('shop_id', $shop->id)->find($prescriptionId) : null;
            if (! $prescription || $prescription->status !== 'active' || $prescription->isExpired()) {
                throw ValidationException::withMessages(['prescription' => 'A valid, active prescription is required for this product.']);
            }
            $prescribedItem = $prescription->items()->where('product_id', $product->id)->first();
            if (! $prescribedItem || bccomp(bcsub((string) $prescribedItem->prescribed_quantity, (string) $prescribedItem->dispensed_quantity, 4), number_format($quantity, 4, '.', ''), 4) < 0) {
                throw ValidationException::withMessages(['prescription' => 'The prescription does not authorize this product quantity.']);
            }
        }

        if ($batch) {
            if ($batch->is_quarantined) {
                throw ValidationException::withMessages([
                    'batch' => "Dispensing BLOCKED: Batch #{$batch->batch_number} is quarantined ({$batch->quarantine_reason}).",
                ]);
            }

            if ($batch->isExpired()) {
                throw ValidationException::withMessages([
                    'batch' => "Dispensing BLOCKED: Batch #{$batch->batch_number} for {$product->name} expired on {$batch->expiry_date->format('Y-m-d')}. Sale prohibited under Kenya Pharmacy and Poisons Board regulations.",
                ]);
            }
        }

        // Controlled Substances Step-Up Verification
        $isControlled = (bool) ($product->metadata['is_controlled_substance'] ?? false);
        if ($isControlled) {
            if (! $authorizingPharmacist) {
                throw ValidationException::withMessages([
                    'pharmacist' => 'Controlled Substance Step-Up Required: Certified pharmacist credential and approval required to dispense.',
                ]);
            }

            $hasRoleOrPerm = $authorizingPharmacist->hasRole('pharmacist')
                || $authorizingPharmacist->hasRole('owner')
                || $authorizingPharmacist->hasPermission('pharmacy.controlled.dispense');

            if (! $hasRoleOrPerm) {
                throw ValidationException::withMessages([
                    'pharmacist' => 'Unauthorized: Pharmacist license credential is not authorized for controlled substances.',
                ]);
            }
        }

        return $batch;
    }

    /**
     * Log a clinical dispensing action with optional pharmacist verification.
     */
    public function logDispensing(
        Shop $shop,
        User $user,
        Product $product,
        float $quantity,
        string $patientName,
        ?PharmacyBatch $batch = null,
        ?PharmacyPrescription $prescription = null,
        ?Sale $sale = null,
        ?User $verifiedBy = null,
        ?string $dosageInstructions = null
    ): PharmacyDispensingLog {
        return DB::transaction(function () use ($shop, $user, $product, $quantity, $patientName, $batch, $prescription, $sale, $verifiedBy, $dosageInstructions): PharmacyDispensingLog {
            $isControlled = (bool) ($product->metadata['is_controlled_substance'] ?? false);
            if ($batch) {
                $batch = PharmacyBatch::withoutGlobalScopes()
                    ->where('tenant_id', $shop->tenant_id)
                    ->where('shop_id', $shop->id)
                    ->whereKey($batch->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                if ((float) $batch->current_quantity < $quantity) {
                    throw ValidationException::withMessages(['batch' => 'Dispensing quantity exceeds the selected batch balance.']);
                }
                $batch->update([
                    'current_quantity' => bcsub((string) $batch->current_quantity, (string) $quantity, 4),
                ]);
            }

            return PharmacyDispensingLog::query()->create([
                'tenant_id' => $shop->tenant_id,
                'shop_id' => $shop->id,
                'user_id' => $user->id,
                'prescription_id' => $prescription?->id,
                'product_id' => $product->id,
                'batch_id' => $batch?->id,
                'sale_id' => $sale?->id,
                'quantity' => $quantity,
                'patient_name' => $patientName,
                'is_controlled_substance' => $isControlled,
                'pharmacist_verified' => $verifiedBy !== null,
                'verified_by_user_id' => $verifiedBy?->id,
                'verified_at' => $verifiedBy ? now() : null,
                'dosage_instructions' => $dosageInstructions,
            ]);
        });
    }

    public function recordSaleDispensing(
        Shop $shop,
        User $user,
        Product $product,
        float $quantity,
        PharmacyBatch $batch,
        Sale $sale,
        ?int $prescriptionId = null,
        ?User $verifiedBy = null
    ): PharmacyDispensingLog {
        $batch = PharmacyBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
        if ((float) $batch->current_quantity < $quantity) {
            throw ValidationException::withMessages(['batch' => 'Dispensing quantity exceeds the selected batch balance.']);
        }
        $prescription = $prescriptionId ? PharmacyPrescription::query()->where('shop_id', $shop->id)->findOrFail($prescriptionId) : null;
        $prescriptionItem = $prescription?->items()->where('product_id', $product->id)->lockForUpdate()->first();
        if ($prescription && (! $prescriptionItem || bccomp(bcsub((string) $prescriptionItem->prescribed_quantity, (string) $prescriptionItem->dispensed_quantity, 4), number_format($quantity, 4, '.', ''), 4) < 0)) {
            throw ValidationException::withMessages(['prescription' => 'The prescription does not authorize this product quantity.']);
        }
        $batch->update(['current_quantity' => bcsub((string) $batch->current_quantity, (string) $quantity, 4)]);
        if ($prescriptionItem) {
            $newDispensed = bcadd((string) $prescriptionItem->dispensed_quantity, number_format($quantity, 4, '.', ''), 4);
            $prescriptionItem->update(['dispensed_quantity' => $newDispensed]);
            if (bccomp($newDispensed, (string) $prescriptionItem->prescribed_quantity, 4) >= 0) {
                $prescriptionItem->prescription()->update(['status' => 'dispensed']);
            }
        }

        return PharmacyDispensingLog::query()->create([
            'tenant_id' => $shop->tenant_id,
            'shop_id' => $shop->id,
            'user_id' => $user->id,
            'prescription_id' => $prescription?->id,
            'product_id' => $product->id,
            'batch_id' => $batch->id,
            'sale_id' => $sale->id,
            'quantity' => $quantity,
            'patient_name' => $prescription?->patient_name ?? 'Not recorded',
            'is_controlled_substance' => (bool) ($product->metadata['is_controlled_substance'] ?? false),
            'pharmacist_verified' => $verifiedBy !== null,
            'verified_by_user_id' => $verifiedBy?->id,
            'verified_at' => $verifiedBy ? now() : null,
        ]);
    }

    /**
     * Reverse batch and prescription dispensing records when a pharmacy sale is voided.
     */
    public function reverseSaleDispensing(Sale $sale, User $user, string $reason): void
    {
        $logs = PharmacyDispensingLog::withoutGlobalScopes()
            ->where('tenant_id', $sale->tenant_id)
            ->where('shop_id', $sale->shop_id)
            ->where('sale_id', $sale->id)
            ->orderBy('batch_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($logs as $log) {
            if ($log->batch_id) {
                $batch = PharmacyBatch::withoutGlobalScopes()
                    ->where('tenant_id', $sale->tenant_id)
                    ->where('shop_id', $sale->shop_id)
                    ->whereKey($log->batch_id)
                    ->lockForUpdate()
                    ->first();

                if ($batch) {
                    $restoredQty = bcadd(
                        $this->inventoryService->normalizeDecimal((string) $batch->current_quantity, 4),
                        $this->inventoryService->normalizeDecimal((string) $log->quantity, 4),
                        4
                    );
                    $batch->update(['current_quantity' => $restoredQty]);
                }
            }

            if ($log->prescription_id) {
                $prescription = PharmacyPrescription::withoutGlobalScopes()
                    ->where('tenant_id', $sale->tenant_id)
                    ->where('shop_id', $sale->shop_id)
                    ->whereKey($log->prescription_id)
                    ->lockForUpdate()
                    ->first();

                if ($prescription) {
                    $prescriptionItem = PharmacyPrescriptionItem::query()
                        ->where('prescription_id', $prescription->id)
                        ->where('product_id', $log->product_id)
                        ->lockForUpdate()
                        ->first();

                    if ($prescriptionItem) {
                        $remainingDispensed = bcsub(
                            $this->inventoryService->normalizeDecimal((string) $prescriptionItem->dispensed_quantity, 4),
                            $this->inventoryService->normalizeDecimal((string) $log->quantity, 4),
                            4
                        );
                        if (bccomp($remainingDispensed, '0.0000', 4) < 0) {
                            $remainingDispensed = '0.0000';
                        }
                        $prescriptionItem->update(['dispensed_quantity' => $remainingDispensed]);

                        if ($prescription->status === 'dispensed' && bccomp($remainingDispensed, $this->inventoryService->normalizeDecimal((string) $prescriptionItem->prescribed_quantity, 4), 4) < 0) {
                            $prescription->update(['status' => 'active']);
                        }
                    }
                }
            }

            app(TenantFinancialAuditRecorder::class)->record(
                (int) $sale->tenant_id,
                (int) $sale->shop_id,
                $user->id,
                PharmacyDispensingLog::class,
                $log->id,
                'pharmacy.dispensing_reversed',
                ['batch_id' => $log->batch_id, 'quantity' => (string) $log->quantity],
                ['sale_id' => $sale->id, 'reason' => $reason]
            );
        }
    }

    /**
     * Get expiry risk radar metrics and list of near-expiry or expired batches.
     *
     * @return array{expired_count: int, critical_30d_count: int, warning_60d_count: int, caution_90d_count: int, expired_batches: Collection, near_expiry_batches: Collection}
     */
    public function getExpiryAlerts(Shop $shop): array
    {
        $today = now()->toDateString();
        $in30Days = now()->addDays(30)->toDateString();
        $in60Days = now()->addDays(60)->toDateString();
        $in90Days = now()->addDays(90)->toDateString();

        $expired = PharmacyBatch::query()
            ->where('shop_id', $shop->id)
            ->where('current_quantity', '>', 0)
            ->whereDate('expiry_date', '<', $today)
            ->with('product')
            ->orderBy('expiry_date', 'asc')
            ->get();

        $nearExpiry = PharmacyBatch::query()
            ->where('shop_id', $shop->id)
            ->where('current_quantity', '>', 0)
            ->whereDate('expiry_date', '>=', $today)
            ->whereDate('expiry_date', '<=', $in90Days)
            ->with('product')
            ->orderBy('expiry_date', 'asc')
            ->get();

        $critical30 = $nearExpiry->filter(fn ($b) => $b->expiry_date->toDateString() <= $in30Days)->count();
        $warning60 = $nearExpiry->filter(fn ($b) => $b->expiry_date->toDateString() > $in30Days && $b->expiry_date->toDateString() <= $in60Days)->count();
        $caution90 = $nearExpiry->filter(fn ($b) => $b->expiry_date->toDateString() > $in60Days && $b->expiry_date->toDateString() <= $in90Days)->count();

        return [
            'expired_count' => $expired->count(),
            'critical_30d_count' => $critical30,
            'warning_60d_count' => $warning60,
            'caution_90d_count' => $caution90,
            'expired_batches' => $expired,
            'near_expiry_batches' => $nearExpiry,
        ];
    }
}
