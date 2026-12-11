<?php

namespace App\Services\Printing;

use App\Enums\StockMovementType;
use App\Models\Client;
use App\Models\PrintJob;
use App\Models\PrintJobItem;
use App\Models\PrintJobMaterial;
use App\Models\PrintJobStatusHistory;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\TenantActivityLog;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\InventoryService;
use App\Services\Printing\Exceptions\PrintJobTransitionException;
use App\Services\StockConsumptionResolver;
use App\Services\UnitConverter;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PrintJobService
{
    public function __construct(
        private readonly PrintPricingService $pricing,
        private readonly InventoryService $inventory,
        private readonly PrintJobPaymentService $paymentService,
        private readonly PrintNotificationService $notifications,
        private readonly PrintFiscalizationService $fiscalization,
        private readonly ?StockConsumptionResolver $consumptionResolver = null,
        private readonly ?UnitConverter $unitConverter = null,
    ) {}

    public function generateJobNumber(int $tenantId): string
    {
        $year = (int) now()->format('Y');

        $seq = DB::table('print_job_sequences')
            ->where('tenant_id', $tenantId)
            ->where('year', $year)
            ->lockForUpdate()
            ->first();

        if (! $seq) {
            DB::table('print_job_sequences')->insert([
                'tenant_id' => $tenantId,
                'year' => $year,
                'last_number' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $next = 1;
        } else {
            $next = ((int) $seq->last_number) + 1;
            DB::table('print_job_sequences')
                ->where('id', $seq->id)
                ->update(['last_number' => $next, 'updated_at' => now()]);
        }

        return sprintf('PJ-%04d-%06d', $year, $next);
    }

    /**
     * Create a new print job work order with server-computed pricing only.
     */
    public function create(
        int $tenantId,
        int $shopId,
        int $clientId,
        string $title,
        array $items,
        ?CarbonInterface $deadlineAt = null,
        bool $rush = false,
        ?string $notes = null,
        ?User $actor = null,
        bool $autoQuote = true,
    ): PrintJob {
        return DB::transaction(function () use ($tenantId, $shopId, $clientId, $title, $items, $deadlineAt, $rush, $notes, $actor, $autoQuote): PrintJob {
            $client = Client::withoutGlobalScopes()->where('tenant_id', $tenantId)->findOrFail($clientId);
            $jobNumber = $this->generateJobNumber($tenantId);

            $status = $autoQuote && count($items) > 0 ? PrintJob::STATUS_QUOTED : PrintJob::STATUS_DRAFT;

            $job = PrintJob::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'job_number' => $jobNumber,
                'client_id' => $client->id,
                'customer_name' => $client->name,
                'customer_phone' => $client->phone,
                'title' => $title,
                'status' => $status,
                'rush' => $rush,
                'deadline_at' => $deadlineAt,
                'quoted_at' => $status === PrintJob::STATUS_QUOTED ? now() : null,
                'notes' => $notes,
                'created_by' => $actor?->id,
                'updated_by' => $actor?->id,
            ]);

            $quotedTotal = $this->syncItems($job, $items, $rush, $deadlineAt);

            $job->update([
                'quoted_total' => $quotedTotal,
                'balance_due' => $quotedTotal,
                'total_amount' => round($quotedTotal / 100, 2),
            ]);

            $this->recordTransition($job, null, $status, $actor, 'Job created');

            return $job->fresh(['client', 'items']);
        });
    }

    /**
     * Quote a draft job (recomputes prices server-side).
     */
    public function quote(
        PrintJob $job,
        array $items,
        ?CarbonInterface $deadlineAt = null,
        bool $rush = false,
        ?string $notes = null,
        ?User $actor = null,
    ): PrintJob {
        return DB::transaction(function () use ($job, $items, $deadlineAt, $rush, $notes, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            if (! in_array($locked->status, [PrintJob::STATUS_DRAFT, PrintJob::STATUS_QUOTED], true)) {
                throw new PrintJobTransitionException('invalid_transition', "Cannot quote job from status '{$locked->status}'.");
            }

            $from = $locked->status;
            $locked->items()->delete();
            $quotedTotal = $this->syncItems($locked, $items, $rush, $deadlineAt);

            $locked->update([
                'status' => PrintJob::STATUS_QUOTED,
                'rush' => $rush,
                'deadline_at' => $deadlineAt,
                'notes' => $notes ?? $locked->notes,
                'quoted_total' => $quotedTotal,
                'balance_due' => max(0, $quotedTotal - (int) $locked->deposit_paid - (int) $locked->final_paid),
                'total_amount' => round($quotedTotal / 100, 2),
                'quoted_at' => now(),
                'updated_by' => $actor?->id,
            ]);

            $this->recordTransition($locked, $from, PrintJob::STATUS_QUOTED, $actor, 'Quoted');

            return $locked->fresh(['items', 'client']);
        });
    }

    /**
     * Staff price override on an item (requires print.override_price permission at controller/policy level).
     */
    public function overrideItemPrice(
        PrintJobItem $item,
        int $newLineTotalMinor,
        string $reason,
        User $actor,
    ): PrintJobItem {
        if ($newLineTotalMinor < 0) {
            throw new PrintJobTransitionException('invalid_override_amount', 'Override total cannot be negative.', 422);
        }
        if (trim($reason) === '') {
            throw new PrintJobTransitionException('override_reason_required', 'A reason is required when overriding item price.', 422);
        }

        return DB::transaction(function () use ($item, $newLineTotalMinor, $reason, $actor): PrintJobItem {
            $lockedItem = PrintJobItem::withoutGlobalScopes()->lockForUpdate()->findOrFail($item->id);
            $lockedJob = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($lockedItem->print_job_id);
            if (! in_array($lockedJob->status, [PrintJob::STATUS_DRAFT, PrintJob::STATUS_QUOTED], true)) {
                throw new PrintJobTransitionException('override_after_approval', 'Price overrides must be approved before the quote is approved.', 422);
            }

            $breakdown = $lockedItem->pricing_breakdown ?? ['steps' => []];
            $originalTotal = (int) $lockedItem->line_total;
            $breakdown['override'] = [
                'by' => $actor->id,
                'by_name' => $actor->name,
                'reason' => $reason,
                'original_total' => $originalTotal,
                'overridden_at' => now()->toIso8601String(),
            ];

            $newUnitPrice = (int) round($newLineTotalMinor / max(1, (int) $lockedItem->quantity));
            $lockedItem->update([
                'unit_price' => $newUnitPrice,
                'line_total' => $newLineTotalMinor,
                'total' => round($newLineTotalMinor / 100, 2),
                'pricing_breakdown' => $breakdown,
            ]);

            $newQuotedTotal = (int) $lockedJob->items()->sum('line_total');
            $lockedJob->update([
                'quoted_total' => $newQuotedTotal,
                'total_amount' => round($newQuotedTotal / 100, 2),
                'balance_due' => max(0, $newQuotedTotal - (int) $lockedJob->deposit_paid - (int) $lockedJob->final_paid),
                'updated_by' => $actor->id,
            ]);

            TenantActivityLog::withoutGlobalScopes()->create([
                'tenant_id' => $lockedJob->tenant_id,
                'shop_id' => $lockedJob->shop_id,
                'user_id' => $actor->id,
                'action' => 'print_job.item.price_overridden',
                'description' => "Overrode item #{$lockedItem->id} on {$lockedJob->job_number} from {$originalTotal} to {$newLineTotalMinor}",
                'occurred_at' => now(),
                'context' => [
                    'print_job_id' => $lockedJob->id,
                    'print_job_item_id' => $lockedItem->id,
                    'original_total' => $originalTotal,
                    'new_total' => $newLineTotalMinor,
                    'reason' => $reason,
                ],
            ]);

            return $lockedItem->fresh();
        });
    }

    public function approve(PrintJob $job, string $paymentPlan, int $depositRequiredMinor, ?User $actor = null): PrintJob
    {
        return DB::transaction(function () use ($job, $paymentPlan, $depositRequiredMinor, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            if ($locked->status !== PrintJob::STATUS_QUOTED) {
                throw new PrintJobTransitionException('invalid_transition', "Job must be 'quoted' to approve (current: '{$locked->status}').");
            }
            if (! in_array($paymentPlan, ['deposit', 'full'], true)) {
                throw new PrintJobTransitionException('invalid_payment_plan', 'Choose deposit or full payment.', 422);
            }
            if ($paymentPlan === 'full') {
                $depositRequiredMinor = (int) $locked->quoted_total;
            }
            if ($depositRequiredMinor < 0 || $depositRequiredMinor > $locked->quoted_total || ($paymentPlan === 'deposit' && $depositRequiredMinor === 0)) {
                throw new PrintJobTransitionException('invalid_deposit_required', 'Deposit required must be between 0 and quoted total.', 422);
            }

            $from = $locked->status;
            $locked->update([
                'status' => PrintJob::STATUS_APPROVED,
                'payment_plan' => $paymentPlan,
                'deposit_required' => $depositRequiredMinor,
                'approved_at' => now(),
                'updated_by' => $actor?->id,
            ]);

            $this->recordTransition($locked, $from, PrintJob::STATUS_APPROVED, $actor, 'Quote approved');

            return $locked->fresh();
        });
    }

    public function startProduction(PrintJob $job, array $materials = [], ?User $actor = null, array $stages = []): PrintJob
    {
        return DB::transaction(function () use ($job, $materials, $actor, $stages): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            if (! in_array($locked->status, [PrintJob::STATUS_APPROVED, PrintJob::STATUS_REWORK], true)) {
                throw new PrintJobTransitionException('invalid_transition', "Cannot start production from status '{$locked->status}'.");
            }
            $paymentGateMet = $locked->payment_plan === 'full'
                ? (int) $locked->balance_due === 0
                : (int) $locked->deposit_paid >= (int) $locked->deposit_required;
            if (! $paymentGateMet) {
                throw new PrintJobTransitionException('deposit_not_met', 'Required deposit has not been paid yet.');
            }

            $from = $locked->status;
            $this->consumeMaterials($locked, $materials, $actor);

            $locked->update([
                'status' => PrintJob::STATUS_IN_PRODUCTION,
                'production_started_at' => $locked->production_started_at ?? now(),
                'production_stages' => $stages !== [] ? $stages : $locked->production_stages,
                'current_production_stage' => $stages[0] ?? $locked->current_production_stage,
                'updated_by' => $actor?->id,
            ]);

            $this->recordTransition($locked, $from, PrintJob::STATUS_IN_PRODUCTION, $actor, 'Production started', $stages !== [] ? [
                'stage_action' => 'started', 'stages' => $stages, 'current_stage' => $stages[0], 'handled_by' => $actor?->name,
            ] : []);

            return $locked->fresh(['materials']);
        });
    }

    public function startProductionStages(PrintJob $job, array $materials, array $stages, ?User $actor = null): PrintJob
    {
        $allowed = ['printing', 'folding', 'binding', 'assembly', 'completion'];
        $stages = array_values(array_unique(array_filter($stages, fn ($stage) => in_array($stage, $allowed, true))));
        if ($stages === []) {
            throw new PrintJobTransitionException('stages_required', 'Choose at least one production stage.', 422);
        }

        return $this->startProduction($job, $materials, $actor, $stages);
    }

    public function advanceProductionStage(PrintJob $job, ?User $actor = null): PrintJob
    {
        return DB::transaction(function () use ($job, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            $stages = $locked->production_stages ?? [];
            $current = $locked->current_production_stage;
            $index = array_search($current, $stages, true);
            if (! in_array($locked->status, [PrintJob::STATUS_IN_PRODUCTION, PrintJob::STATUS_FINISHING], true) || $index === false) {
                throw new PrintJobTransitionException('invalid_stage_transition', 'There is no active production stage to complete.');
            }

            $next = $stages[$index + 1] ?? null;
            $from = $locked->status;
            $to = $next === null ? PrintJob::STATUS_READY_FOR_PICKUP : ($next === 'printing' ? PrintJob::STATUS_IN_PRODUCTION : PrintJob::STATUS_FINISHING);
            $locked->update([
                'current_production_stage' => $next,
                'status' => $to,
                'ready_at' => $next === null ? now() : $locked->ready_at,
                'updated_by' => $actor?->id,
            ]);
            $this->recordTransition($locked, $from, $to, $actor, $next === null ? 'Production stages completed' : 'Production stage completed', [
                'stage_action' => 'completed', 'completed_stage' => $current, 'next_stage' => $next,
                'stages' => $stages, 'handled_by' => $actor?->name,
            ]);

            return $locked->fresh();
        });
    }

    public function moveToFinishing(PrintJob $job, ?User $actor = null): PrintJob
    {
        return $this->simpleTransition($job, [PrintJob::STATUS_IN_PRODUCTION], PrintJob::STATUS_FINISHING, $actor, 'Moved to finishing');
    }

    public function markReady(PrintJob $job, bool $qcPassed, string $qcNote = '', ?User $actor = null): PrintJob
    {
        if (! $qcPassed) {
            throw new PrintJobTransitionException('qc_failed', 'Quality control check must pass before marking ready for pickup.', 422);
        }

        $updated = DB::transaction(function () use ($job, $qcNote, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            if ($locked->status !== PrintJob::STATUS_FINISHING) {
                throw new PrintJobTransitionException('invalid_transition', "Job must be in 'finishing' to mark ready (current: '{$locked->status}').");
            }

            $from = $locked->status;
            $locked->update([
                'status' => PrintJob::STATUS_READY_FOR_PICKUP,
                'ready_at' => now(),
                'updated_by' => $actor?->id,
            ]);

            $this->recordTransition($locked, $from, PrintJob::STATUS_READY_FOR_PICKUP, $actor, $qcNote !== '' ? $qcNote : 'QC passed', ['qc_passed' => true]);

            return $locked->fresh();
        });

        $this->notifications->send($updated, 'ready_for_pickup', 'sms');

        return $updated;
    }

    public function markCollected(PrintJob $job, ?array $finalPaymentInput = null, ?User $actor = null): PrintJob
    {
        return DB::transaction(function () use ($job, $finalPaymentInput, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            if ($locked->status !== PrintJob::STATUS_READY_FOR_PICKUP) {
                throw new PrintJobTransitionException('invalid_transition', "Job must be 'ready_for_pickup' to mark collected (current: '{$locked->status}').");
            }

            if ($finalPaymentInput !== null && ! empty($finalPaymentInput['method']) && $locked->balance_due > 0) {
                $amount = (int) ($finalPaymentInput['amount_minor'] ?? $locked->balance_due);
                if ($finalPaymentInput['method'] === 'mpesa' && ! empty($finalPaymentInput['phone_number'])) {
                    $kind = $locked->payment_plan === 'full' ? 'full' : 'final';
                    $this->paymentService->initiateMpesaPayment($locked, $kind, $finalPaymentInput['phone_number'], $actor, $amount);
                } else {
                    $kind = $locked->payment_plan === 'full' ? 'full' : 'final';
                    $this->paymentService->recordOfflinePayment(
                        $locked,
                        $kind,
                        $finalPaymentInput['method'],
                        $amount,
                        $actor,
                        $finalPaymentInput['receipt_number'] ?? null
                    );
                }
                $locked->refresh();
            }

            if ((int) $locked->balance_due > 0) {
                throw new PrintJobTransitionException('balance_outstanding', 'Full payment is required before releasing the product.');
            }

            $from = $locked->status;
            $locked->update([
                'status' => PrintJob::STATUS_COLLECTED,
                'collected_at' => now(),
                'delivered_at' => now(),
                'updated_by' => $actor?->id,
            ]);

            $this->recordTransition($locked, $from, PrintJob::STATUS_COLLECTED, $actor, 'Collected by client');

            return $locked->fresh();
        });
    }

    public function complete(PrintJob $job, ?User $actor = null): PrintJob
    {
        return DB::transaction(function () use ($job, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            if ($locked->status !== PrintJob::STATUS_COLLECTED) {
                throw new PrintJobTransitionException('invalid_transition', "Job must be 'collected' before completing (current: '{$locked->status}').");
            }
            if ((int) $locked->balance_due !== 0) {
                throw new PrintJobTransitionException('balance_outstanding', 'Job cannot be completed while balance is due.');
            }

            $tenant = Tenant::find($locked->tenant_id);
            if ($this->fiscalization->isEtimsEnabledForTenant($tenant) && $locked->fiscal_status !== 'issued') {
                $this->fiscalization->dispatchSubmission($locked);
                throw new PrintJobTransitionException('fiscalization_pending', 'eTIMS fiscal invoice has not been issued yet.');
            }

            $from = $locked->status;
            $locked->update([
                'status' => PrintJob::STATUS_COMPLETED,
                'completed_at' => now(),
                'updated_by' => $actor?->id,
            ]);

            $this->recordTransition($locked, $from, PrintJob::STATUS_COMPLETED, $actor, 'Job completed');

            return $locked->fresh();
        });
    }

    public function updateJob(
        PrintJob $job,
        int $clientId,
        string $title,
        array $items,
        ?CarbonInterface $deadlineAt = null,
        bool $rush = false,
        ?string $notes = null,
        ?User $actor = null,
    ): PrintJob {
        return DB::transaction(function () use ($job, $clientId, $title, $items, $deadlineAt, $rush, $notes, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            $client = Client::withoutGlobalScopes()->where('tenant_id', $locked->tenant_id)->findOrFail($clientId);

            $locked->items()->delete();
            $quotedTotal = $this->syncItems($locked, $items, $rush, $deadlineAt);

            $paidTotal = (int) $locked->deposit_paid + (int) $locked->final_paid;
            $depositRequired = $locked->payment_plan === 'full'
                ? $quotedTotal
                : min((int) $locked->deposit_required, $quotedTotal);

            $locked->update([
                'client_id' => $client->id,
                'customer_name' => $client->name,
                'customer_phone' => $client->phone,
                'title' => $title,
                'rush' => $rush,
                'deadline_at' => $deadlineAt,
                'notes' => $notes,
                'quoted_total' => $quotedTotal,
                'deposit_required' => $depositRequired,
                'balance_due' => max(0, $quotedTotal - $paidTotal),
                'total_amount' => round($quotedTotal / 100, 2),
                'updated_by' => $actor?->id,
            ]);

            $this->recordTransition($locked, $locked->status, $locked->status, $actor, 'Job details updated');

            return $locked->fresh(['client', 'items']);
        });
    }

    public function deleteJob(PrintJob $job, ?User $actor = null): void
    {
        DB::transaction(function () use ($job, $actor): void {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);

            $this->restoreConsumedInventory(
                $locked,
                $actor,
                'print-delete',
                "Restored from deleted print job {$locked->job_number}"
            );

            app(AccountingService::class)->reversePrintJobJournals($locked, $actor);

            TenantActivityLog::withoutGlobalScopes()->create([
                'tenant_id' => $locked->tenant_id,
                'shop_id' => $locked->shop_id,
                'user_id' => $actor?->id,
                'action' => 'print_job.deleted',
                'description' => "Deleted print job {$locked->job_number} ({$locked->title})",
                'occurred_at' => now(),
                'context' => [
                    'print_job_id' => $locked->id,
                    'job_number' => $locked->job_number,
                    'status' => $locked->status,
                ],
            ]);

            $locked->update(['updated_by' => $actor?->id]);
            $locked->delete();
        });
    }

    public function cancel(PrintJob $job, string $reason, int $refundAmountMinor = 0, ?User $actor = null): PrintJob
    {
        if (trim($reason) === '') {
            throw new PrintJobTransitionException('reason_required', 'A cancellation reason is required.', 422);
        }

        return DB::transaction(function () use ($job, $reason, $refundAmountMinor, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            $disallowed = [PrintJob::STATUS_COLLECTED, PrintJob::STATUS_COMPLETED, PrintJob::STATUS_CANCELLED];
            if (in_array($locked->status, $disallowed, true)) {
                throw new PrintJobTransitionException('invalid_transition', "Cannot cancel job from status '{$locked->status}'.");
            }

            $from = $locked->status;

            $this->restoreConsumedInventory(
                $locked,
                $actor,
                'print-cancel',
                "Restored from cancelled print job {$locked->job_number}"
            );

            if ($refundAmountMinor > 0 && $locked->deposit_paid > 0) {
                $refund = min($refundAmountMinor, (int) $locked->deposit_paid);
                $this->paymentService->recordOfflinePayment($locked, 'refund', 'cash', -$refund, $actor, 'REF-'.$locked->job_number);
            }

            $locked->update([
                'status' => PrintJob::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'updated_by' => $actor?->id,
            ]);

            $this->recordTransition($locked, $from, PrintJob::STATUS_CANCELLED, $actor, $reason);

            return $locked->fresh();
        });
    }

    private function restoreConsumedInventory(PrintJob $locked, ?User $actor, string $idempotencyPrefix, string $reason): void
    {
        $alreadyRestored = StockMovement::withoutGlobalScopes()
            ->where('tenant_id', $locked->tenant_id)
            ->where('shop_id', $locked->shop_id)
            ->where('reference_type', PrintJob::class)
            ->where('reference_id', (string) $locked->id)
            ->where('type', StockMovementType::RETURN->value)
            ->exists();
        if ($alreadyRestored) {
            return;
        }

        $shop = Shop::withoutGlobalScopes()->find($locked->shop_id);
        if (! $shop) {
            return;
        }

        $printMovements = StockMovement::withoutGlobalScopes()
            ->where('tenant_id', $locked->tenant_id)
            ->where('shop_id', $locked->shop_id)
            ->where('reference_type', PrintJob::class)
            ->where('reference_id', (string) $locked->id)
            ->whereIn('type', [StockMovementType::SALE->value, StockMovementType::INTERNAL_USE->value])
            ->orderBy('product_id')
            ->get();

        $restorations = [];
        if ($printMovements->isNotEmpty()) {
            $byProduct = [];
            foreach ($printMovements as $m) {
                $pid = (int) $m->product_id;
                $absQty = ltrim($this->inventory->normalizeDecimal((string) $m->quantity, 4), '-');
                $byProduct[$pid] = isset($byProduct[$pid]) ? bcadd($byProduct[$pid], $absQty, 4) : $absQty;
            }
            ksort($byProduct, SORT_NUMERIC);
            $products = Product::withoutGlobalScopes()->whereIn('id', array_keys($byProduct))->get()->keyBy('id');
            $voidGroupId = (string) Str::ulid();
            foreach ($byProduct as $pid => $restoreQty) {
                $product = $products->get($pid);
                if ($product && bccomp($restoreQty, '0.0000', 4) > 0) {
                    $restorations[] = [
                        'product' => $product,
                        'quantity_delta' => $restoreQty,
                        'type' => StockMovementType::RETURN,
                        'movement_group_id' => $voidGroupId,
                        'idempotency_key' => "{$idempotencyPrefix}:{$locked->id}:{$pid}",
                        'reason' => $reason,
                        'reference_type' => PrintJob::class,
                        'reference_id' => (string) $locked->id,
                    ];
                }
            }
        } else {
            $materials = PrintJobMaterial::where('print_job_id', $locked->id)->get();
            foreach ($materials as $mat) {
                $product = Product::withoutGlobalScopes()->find($mat->inventory_item_id);
                if ($product) {
                    $restorations[] = [
                        'product' => $product,
                        'quantity_delta' => $this->inventory->normalizeDecimal((string) $mat->quantity_used, 4),
                        'type' => StockMovementType::RETURN,
                        'reason' => $reason,
                        'reference_type' => PrintJob::class,
                        'reference_id' => (string) $locked->id,
                    ];
                }
            }
        }

        if ($restorations !== []) {
            $this->inventory->adjustStockBatch($shop, $restorations, $actor);
        }
    }

    public function hold(PrintJob $job, string $reason, ?User $actor = null): PrintJob
    {
        if (trim($reason) === '') {
            throw new PrintJobTransitionException('reason_required', 'A hold reason is required.', 422);
        }

        return DB::transaction(function () use ($job, $reason, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            $terminal = [PrintJob::STATUS_COLLECTED, PrintJob::STATUS_COMPLETED, PrintJob::STATUS_CANCELLED, PrintJob::STATUS_ON_HOLD];
            if (in_array($locked->status, $terminal, true)) {
                throw new PrintJobTransitionException('invalid_transition', "Cannot put job on hold from '{$locked->status}'.");
            }

            $from = $locked->status;
            $locked->update(['status' => PrintJob::STATUS_ON_HOLD, 'updated_by' => $actor?->id]);
            $this->recordTransition($locked, $from, PrintJob::STATUS_ON_HOLD, $actor, $reason, ['previous_status' => $from]);

            return $locked->fresh();
        });
    }

    public function resume(PrintJob $job, ?User $actor = null): PrintJob
    {
        return DB::transaction(function () use ($job, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            if ($locked->status !== PrintJob::STATUS_ON_HOLD) {
                throw new PrintJobTransitionException('invalid_transition', "Job must be 'on_hold' to resume.");
            }

            $lastHold = PrintJobStatusHistory::where('print_job_id', $locked->id)
                ->where('to_status', PrintJob::STATUS_ON_HOLD)
                ->latest('id')
                ->first();

            $target = $lastHold?->metadata['previous_status'] ?? $lastHold?->from_status ?? PrintJob::STATUS_IN_PRODUCTION;
            $locked->update(['status' => $target, 'updated_by' => $actor?->id]);
            $this->recordTransition($locked, PrintJob::STATUS_ON_HOLD, $target, $actor, 'Resumed from hold');

            return $locked->fresh();
        });
    }

    public function rework(PrintJob $job, string $reason, array $additionalMaterials = [], ?User $actor = null): PrintJob
    {
        if (trim($reason) === '') {
            throw new PrintJobTransitionException('reason_required', 'A rework reason is required.', 422);
        }

        return DB::transaction(function () use ($job, $reason, $additionalMaterials, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            if (! in_array($locked->status, [PrintJob::STATUS_FINISHING, PrintJob::STATUS_READY_FOR_PICKUP], true)) {
                throw new PrintJobTransitionException('invalid_transition', "Rework is only allowed from 'finishing' or 'ready_for_pickup' (current: '{$locked->status}').");
            }

            $from = $locked->status;
            if ($additionalMaterials !== []) {
                $this->consumeMaterials($locked, $additionalMaterials, $actor);
            }

            // Never re-charge the client on rework
            $locked->update([
                'status' => PrintJob::STATUS_REWORK,
                'updated_by' => $actor?->id,
            ]);

            $this->recordTransition($locked, $from, PrintJob::STATUS_REWORK, $actor, $reason);

            return $locked->fresh(['materials']);
        });
    }

    public function recordMaterialConsumption(PrintJob $job, array $materials, ?User $actor = null): PrintJob
    {
        return DB::transaction(function () use ($job, $materials, $actor): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            $this->consumeMaterials($locked, $materials, $actor);

            return $locked->fresh(['materials']);
        });
    }

    private function consumeMaterials(PrintJob $job, array $materials, ?User $actor = null): void
    {
        if ($materials === []) {
            return;
        }

        $shop = Shop::withoutGlobalScopes()->findOrFail($job->shop_id);
        $resolver = $this->consumptionResolver ?? app(StockConsumptionResolver::class);
        $converter = $this->unitConverter ?? app(UnitConverter::class);

        $resolverInputs = [];
        $metaByLine = [];

        foreach (array_values($materials) as $idx => $m) {
            $product = Product::withoutGlobalScopes()
                ->where('tenant_id', $job->tenant_id)
                ->findOrFail((int) $m['inventory_item_id']);

            $qtyStr = $this->inventory->normalizeDecimal($m['quantity_used'], 4);
            $wastageStr = $this->inventory->normalizeDecimal($m['wastage'] ?? '0', 4);
            $totalInputQty = bcadd($qtyStr, $wastageStr, 4);

            $unitId = isset($m['unit_id']) ? (int) $m['unit_id'] : null;
            if ($unitId === null && ! empty($m['unit'])) {
                $unitId = $converter->resolveUnitByNameOrCode((string) $m['unit'], (int) $job->tenant_id)?->id;
            }
            if ($unitId !== null && $product->base_unit_id !== null && ! $converter->canConvert($unitId, (int) $product->base_unit_id, (int) $job->tenant_id, (int) $product->id)) {
                $unitId = $product->base_unit_id;
            }

            $resolverInputs[$idx] = [
                'product' => $product,
                'product_id' => $product->id,
                'quantity' => $totalInputQty,
                'unit_id' => $unitId,
                'manual_consumptions' => is_array($m['manual_consumptions'] ?? null) ? $m['manual_consumptions'] : [],
            ];
            $metaByLine[$idx] = [
                'product' => $product,
                'raw' => $m,
                'qty' => (float) $qtyStr,
                'wastage' => (float) $wastageStr,
            ];
        }

        $resolvedBatch = $resolver->resolveBatch($shop, $resolverInputs, StockMovementType::INTERNAL_USE, validateStock: true);
        $groupId = (string) Str::ulid();
        $operations = [];

        foreach ($resolvedBatch['lines'] as $idx => $lineRes) {
            foreach ($lineRes['deductions'] as $ded) {
                $operations[] = [
                    'product' => $ded['product'],
                    'quantity_delta' => $ded['quantity_delta'],
                    'type' => StockMovementType::INTERNAL_USE,
                    'movement_group_id' => $groupId,
                    'unit_id' => $ded['unit_id'],
                    'quantity_in_unit' => $ded['quantity_in_unit'],
                    'allow_negative_stock' => (bool) ($resolvedBatch['allow_negative_stock'] ?? false),
                    'reason' => "Consumed for print job {$job->job_number}",
                    'reference_type' => PrintJob::class,
                    'reference_id' => (string) $job->id,
                ];
            }
        }

        $movements = $operations !== []
            ? $this->inventory->adjustStockBatch($shop, $operations, $actor, $groupId)
            : [];

        $movementCostByProduct = [];
        foreach ($movements as $mov) {
            $pid = (int) $mov->product_id;
            $movementCostByProduct[$pid] = bcadd(
                $movementCostByProduct[$pid] ?? '0.0000',
                (string) ($mov->cost_total ?? '0.0000'),
                4
            );
        }

        $addedCost = 0;
        foreach ($metaByLine as $idx => $meta) {
            $m = $meta['raw'];
            $product = $meta['product'];
            $qty = $meta['qty'];
            $wastage = $meta['wastage'];

            if (isset($m['unit_cost'])) {
                $unitCostMinor = (int) $m['unit_cost'];
                $lineTotalMinor = (int) round(($qty + $wastage) * $unitCostMinor);
            } else {
                $lineRes = $resolvedBatch['lines'][$idx];
                $lineCostMajor = (float) $lineRes['cogs_total'];
                $lineTotalMinor = (int) round($lineCostMajor * 100);
                $unitCostMinor = ($qty + $wastage) > 0 ? (int) round($lineTotalMinor / ($qty + $wastage)) : 0;
            }

            $material = PrintJobMaterial::create([
                'print_job_id' => $job->id,
                'print_job_item_id' => $m['print_job_item_id'] ?? null,
                'inventory_item_id' => $product->id,
                'quantity_used' => $qty,
                'unit' => $m['unit'] ?? ($product->baseUnit?->code ?? 'pc'),
                'unit_cost' => $unitCostMinor,
                'line_total' => $lineTotalMinor,
                'wastage' => $wastage,
                'recorded_by' => $actor?->id,
                'recorded_at' => now(),
            ]);

            app(AccountingService::class)->recordPrintJobMaterialJournal($material, $job, $actor);

            $addedCost += $lineTotalMinor;
        }

        $job->update([
            'material_cost' => ((int) $job->material_cost) + $addedCost,
        ]);
    }

    private function syncItems(PrintJob $job, array $items, bool $rush, ?CarbonInterface $deadlineAt): int
    {
        $total = 0;

        foreach ($items as $item) {
            $itemType = (string) ($item['item_type'] ?? 'other');
            $specs = is_array($item['specs'] ?? null) ? $item['specs'] : [];
            $quantity = max(1, (int) ($item['quantity'] ?? 1));

            $artworkStatus = (string) ($item['artwork_status'] ?? 'client_provided');
            $customDesignMinor = isset($item['design_fee_kes']) && $item['design_fee_kes'] !== ''
                ? (int) round(((float) $item['design_fee_kes']) * 100)
                : null;

            $quote = $this->pricing->quote($job->tenant_id, $itemType, $specs, $quantity, $rush, $deadlineAt, $artworkStatus, $customDesignMinor);

            PrintJobItem::withoutGlobalScopes()->create([
                'print_job_id' => $job->id,
                'job_id' => $job->id,
                'tenant_id' => $job->tenant_id,
                'shop_id' => $job->shop_id,
                'item_type' => $itemType,
                'description' => (string) ($item['description'] ?? ucfirst(str_replace('_', ' ', $itemType))),
                'quantity' => $quantity,
                'specs' => $specs,
                'unit_price' => $quote->unitPrice,
                'line_total' => $quote->lineTotal,
                'total' => round($quote->lineTotal / 100, 2),
                'pricing_breakdown' => $quote->breakdown,
                'artwork_status' => (string) ($item['artwork_status'] ?? 'client_provided'),
                'artwork_file_id' => $item['artwork_file_id'] ?? null,
            ]);

            $total += $quote->lineTotal;
        }

        return $total;
    }

    private function simpleTransition(PrintJob $job, array $allowedFrom, string $to, ?User $actor, string $reason): PrintJob
    {
        return DB::transaction(function () use ($job, $allowedFrom, $to, $actor, $reason): PrintJob {
            $locked = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);
            if (! in_array($locked->status, $allowedFrom, true)) {
                throw new PrintJobTransitionException('invalid_transition', "Cannot transition from '{$locked->status}' to '{$to}'.");
            }

            $from = $locked->status;
            $locked->update(['status' => $to, 'updated_by' => $actor?->id]);
            $this->recordTransition($locked, $from, $to, $actor, $reason);

            return $locked->fresh();
        });
    }

    private function recordTransition(PrintJob $job, ?string $from, string $to, ?User $actor, ?string $reason = null, array $metadata = []): void
    {
        PrintJobStatusHistory::create([
            'print_job_id' => $job->id,
            'from_status' => $from,
            'to_status' => $to,
            'changed_by' => $actor?->id,
            'reason' => $reason,
            'metadata' => $metadata !== [] ? $metadata : null,
            'created_at' => now(),
        ]);

        Log::info('print_job.transition', [
            'job_id' => $job->id,
            'job_number' => $job->job_number,
            'tenant_id' => $job->tenant_id,
            'from' => $from,
            'to' => $to,
            'actor_id' => $actor?->id,
            'reason' => $reason,
        ]);

        TenantActivityLog::withoutGlobalScopes()->create([
            'tenant_id' => $job->tenant_id,
            'shop_id' => $job->shop_id,
            'user_id' => $actor?->id,
            'action' => 'print_job.transition',
            'description' => "Print job {$job->job_number} moved from ".($from ?? 'new')." to {$to}",
            'occurred_at' => now(),
            'context' => [
                'print_job_id' => $job->id,
                'from' => $from,
                'to' => $to,
                'reason' => $reason,
            ],
        ]);
    }
}
