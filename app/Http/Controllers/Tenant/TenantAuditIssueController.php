<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\TenantAuditIssue;
use App\Models\TenantAuditIssueEvent;
use App\Services\InventoryService;
use App\Services\TenantAuditIssueActionRegistry;
use App\Services\TenantAuditIssueService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class TenantAuditIssueController extends Controller
{
    public function index(Request $request, TenantAuditIssueActionRegistry $actions): View
    {
        $status = $request->query('status');
        $issues = TenantAuditIssue::query()
            ->when(in_array($status, ['open', 'investigating', 'resolved'], true), fn ($query) => $query->where('status', $status))
            ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 ELSE 2 END")
            ->orderByDesc('last_detected_at')
            ->paginate(25)
            ->withQueryString();
        $issueActions = $issues->getCollection()->mapWithKeys(fn (TenantAuditIssue $issue): array => [
            $issue->id => $actions->for($issue),
        ]);
        $issueSummaries = $issues->getCollection()->mapWithKeys(fn (TenantAuditIssue $issue): array => [
            $issue->id => $actions->concise($issue),
        ]);

        return view('tenant.audit-issues.index', compact('issues', 'status', 'issueActions', 'issueSummaries'));
    }

    public function show(TenantAuditIssue $auditIssue): View
    {
        $auditIssue->load(['events.actor']);
        $latestEvent = $auditIssue->events->last();
        $proposal = $latestEvent?->event_name === 'correction_proposed' ? $latestEvent : null;
        $productId = $auditIssue->rule_key === 'inventory.missing_stock_row'
            ? ($auditIssue->evidence['product_id'] ?? null)
            : ($auditIssue->subject_type === Product::class ? $auditIssue->subject_id : null);
        $relatedProduct = $productId
            ? Product::withoutGlobalScopes()->where('tenant_id', $auditIssue->tenant_id)->find($productId)
            : null;
        $movementHistory = $productId && $auditIssue->shop_id
            ? StockMovement::withoutGlobalScopes()
                ->with('user')
                ->where('tenant_id', $auditIssue->tenant_id)
                ->where('shop_id', $auditIssue->shop_id)
                ->where('product_id', $productId)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()
            : collect();
        $relatedShift = $auditIssue->subject_type === CashierShift::class && $auditIssue->subject_id
            ? CashierShift::withoutGlobalScopes()
                ->with(['shop', 'register', 'user'])
                ->where('tenant_id', $auditIssue->tenant_id)
                ->where('shop_id', $auditIssue->shop_id)
                ->find($auditIssue->subject_id)
            : null;

        return view('tenant.audit-issues.show', [
            'issue' => $auditIssue,
            'proposal' => $proposal,
            'action' => app(TenantAuditIssueActionRegistry::class)->for($auditIssue),
            'presentation' => app(TenantAuditIssueActionRegistry::class)->concise($auditIssue),
            'movementHistory' => $movementHistory,
            'relatedShift' => $relatedShift,
            'relatedProduct' => $relatedProduct,
        ]);
    }

    public function investigate(Request $request, TenantAuditIssue $auditIssue, TenantAuditIssueService $service): RedirectResponse
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        DB::transaction(function () use ($request, $auditIssue, $validated, $service): void {
            $issue = TenantAuditIssue::withoutGlobalScopes()
                ->where('tenant_id', $request->user()->tenant_id)
                ->whereKey($auditIssue->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless(in_array($issue->status, ['open', 'investigating'], true), 409, 'This issue has already been resolved.');

            if ($issue->status === 'open') {
                $service->transition($issue, $request->user(), 'investigating', $validated['note']);
            } else {
                $issue->events()->create([
                    'tenant_id' => $issue->tenant_id,
                    'actor_user_id' => $request->user()->id,
                    'event_name' => 'investigation_note',
                    'from_status' => 'investigating',
                    'to_status' => 'investigating',
                    'note' => $validated['note'],
                    'created_at' => now(),
                ]);
            }
        });

        return back()->with('status', 'Investigation note saved.');
    }

    public function applyCorrection(Request $request, TenantAuditIssue $auditIssue, InventoryService $inventory, TenantAuditIssueService $service): RedirectResponse
    {
        abort_unless(in_array($auditIssue->rule_key, ['inventory.quantity_mismatch', 'inventory.missing_stock_row'], true), 422, 'This issue does not support a stock-count correction.');
        abort_unless(in_array($auditIssue->status, ['open', 'investigating'], true), 409, 'This issue is no longer open for correction.');

        $validated = $request->validate([
            'actual_quantity' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:99999999999.9999'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $correctionStarted = false;
        try {
            DB::transaction(function () use ($request, $auditIssue, $validated, $inventory, $service, &$correctionStarted): void {
                $issue = TenantAuditIssue::withoutGlobalScopes()
                    ->where('tenant_id', $request->user()->tenant_id)
                    ->whereKey($auditIssue->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                abort_unless(in_array($issue->status, ['open', 'investigating'], true), 409, 'This issue is no longer open for correction.');
                if ((int) $validated['version'] !== (int) $issue->version) {
                    throw ValidationException::withMessages(['issue' => 'This issue changed while you were reviewing it. Reload the page and check the latest evidence.']);
                }
                $latest = $issue->events()->latest('id')->first();
                abort_unless($latest?->event_name !== 'correction_proposed', 409, 'This issue has a legacy count proposal. Open it and apply that count first.');

                if ($issue->status === 'open') {
                    $service->transition($issue, $request->user(), 'investigating', 'Tenant administrator entered a physical count.');
                } else {
                    $issue->events()->create([
                        'tenant_id' => $issue->tenant_id,
                        'actor_user_id' => $request->user()->id,
                        'event_name' => 'investigation_note',
                        'from_status' => 'investigating',
                        'to_status' => 'investigating',
                        'note' => 'Tenant administrator entered a physical count.',
                        'created_at' => now(),
                    ]);
                }

                $actual = number_format((float) $validated['actual_quantity'], 4, '.', '');
                $evidence = $issue->evidence ?? [];
                $shop = Shop::withoutGlobalScopes()->where('tenant_id', $issue->tenant_id)->findOrFail($issue->shop_id);
                $productId = $evidence['product_id'] ?? $issue->subject_id;
                $product = Product::withoutGlobalScopes()->where('tenant_id', $issue->tenant_id)->findOrFail($productId);

                $correctionStarted = true;
                $movement = $inventory->reconcileToVerifiedCount(
                    product: $product,
                    shop: $shop,
                    actualQuantity: $actual,
                    user: $request->user(),
                    expectedStock: (string) ($evidence['stock_quantity'] ?? '0.0000'),
                    expectedLedger: (string) ($evidence['ledger_quantity'] ?? '0.0000'),
                    idempotencyKey: 'audit-issue-'.$issue->id.'-version-'.$issue->version,
                    referenceId: (string) $issue->id,
                    reason: 'Physical count '.$actual.' confirmed by tenant administrator.',
                );

                $stockQuantity = (string) DB::table('inventory_stocks')
                    ->where('tenant_id', $issue->tenant_id)->where('shop_id', $shop->id)->where('product_id', $product->id)->value('quantity');
                $ledgerQuantity = (string) DB::table('stock_movements')->where('tenant_id', $issue->tenant_id)
                    ->where('shop_id', $shop->id)->where('product_id', $product->id)
                    ->whereNotIn('type', ['reserve', 'reserve_consume', 'reserve_release'])->sum('quantity');
                if (bccomp($stockQuantity, $actual, 4) !== 0 || bccomp($stockQuantity, $ledgerQuantity, 4) !== 0) {
                    throw new \RuntimeException('The correction did not pass the post-correction balance check.');
                }

                $movementIds = DB::table('stock_movements')
                    ->where('tenant_id', $issue->tenant_id)->where('shop_id', $shop->id)->where('product_id', $product->id)
                    ->where('reference_type', 'TenantAuditIssue')->where('reference_id', (string) $issue->id)
                    ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
                $issue->events()->create([
                    'tenant_id' => $issue->tenant_id,
                    'actor_user_id' => $request->user()->id,
                    'event_name' => 'correction_applied',
                    'from_status' => 'investigating',
                    'to_status' => 'investigating',
                    'note' => 'Physical count '.$actual.' applied.',
                    'details' => ['actual_quantity' => $actual, 'stock_movement_ids' => $movementIds],
                    'created_at' => now(),
                ]);
                $service->transition($issue, $request->user(), 'resolved', 'Verified count applied; stock and movement ledger agree.', [
                    'previous_quantity' => (string) ($evidence['stock_quantity'] ?? '0.0000'),
                    'actual_quantity' => $actual,
                    'corrected_quantity' => $actual,
                    'reason' => 'Physical count confirmed by tenant administrator.',
                    'stock_movement_id' => $movement?->id,
                    'stock_movement_ids' => $movementIds,
                    'verified_stock' => $stockQuantity,
                    'verified_ledger' => $ledgerQuantity,
                ]);
            });
        } catch (Throwable $exception) {
            if ($correctionStarted) {
                TenantAuditIssueEvent::query()->create([
                    'tenant_id' => $auditIssue->tenant_id,
                    'issue_id' => $auditIssue->id,
                    'actor_user_id' => $request->user()->id,
                    'event_name' => 'correction_failed',
                    'from_status' => $auditIssue->status,
                    'to_status' => $auditIssue->status,
                    'note' => 'The correction was not applied. Review the current stock and try again only after checking the evidence.',
                    'details' => ['error_type' => class_basename($exception)],
                    'created_at' => now(),
                ]);
                $service->notifyCorrectionFailure($auditIssue->fresh());
            }
            throw $exception;
        }

        return redirect()->to(route('tenant.audit-issues.show', $auditIssue).'#resolution')
            ->with('status', 'Count correction applied and verified. The movement and resolution are recorded in the audit history.');
    }

    public function resolve(Request $request, TenantAuditIssue $auditIssue, TenantAuditIssueService $service): RedirectResponse
    {
        abort_unless($auditIssue->rule_key !== 'inventory.quantity_mismatch' && $auditIssue->rule_key !== 'inventory.missing_stock_row', 422, 'Inventory count findings must be resolved through a verified count correction.');
        abort_unless($auditIssue->status === 'investigating', 409, 'Record an investigation note before resolving this finding.');
        $validated = $request->validate(['note' => ['required', 'string', 'min:8', 'max:2000'], 'version' => ['required', 'integer', 'min:1']]);
        if ((int) $validated['version'] !== (int) $auditIssue->version) {
            throw ValidationException::withMessages(['issue' => 'This finding changed while you were reviewing it. Reload and inspect the latest evidence.']);
        }

        DB::transaction(function () use ($request, $auditIssue, $validated, $service): void {
            $issue = TenantAuditIssue::withoutGlobalScopes()
                ->where('tenant_id', $request->user()->tenant_id)
                ->whereKey($auditIssue->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($issue->rule_key !== 'inventory.quantity_mismatch' && $issue->rule_key !== 'inventory.missing_stock_row', 422, 'Inventory count findings must be resolved through a verified count correction.');
            abort_unless($issue->status === 'investigating', 409, 'Record an investigation note before resolving this finding.');
            if ((int) $validated['version'] !== (int) $issue->version) {
                throw ValidationException::withMessages(['issue' => 'This finding changed while you were reviewing it. Reload and inspect the latest evidence.']);
            }

            $service->transition($issue, $request->user(), 'resolved', $validated['note'], [
                'subject_type' => $issue->subject_type,
                'subject_id' => $issue->subject_id,
                'resolution' => $validated['note'],
            ]);
        });

        return redirect()->to(route('tenant.audit-issues.show', $auditIssue).'#resolution')
            ->with('status', 'Finding marked resolved with your note in the audit history. No records were changed automatically.');
    }

    public function approveCorrection(Request $request, TenantAuditIssue $auditIssue, InventoryService $inventory, TenantAuditIssueService $service): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('inventory.adjust'), 403);
        $validated = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $correctionStarted = false;
        try {
            DB::transaction(function () use ($request, $auditIssue, $inventory, $service, $validated, &$correctionStarted): void {
                $issue = TenantAuditIssue::withoutGlobalScopes()
                    ->where('tenant_id', $request->user()->tenant_id)
                    ->whereKey($auditIssue->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                abort_unless($issue->status === 'investigating', 409, 'The issue must be under investigation before approval.');
                if ((int) $validated['version'] !== (int) $issue->version) {
                    throw ValidationException::withMessages(['issue' => 'This issue changed. Reload it before approving.']);
                }

                $proposal = $issue->events()->where('event_name', 'correction_proposed')->latest('id')->first();
                abort_unless($proposal, 409, 'There is no proposed correction to apply.');
                $latestEvent = $issue->events()->latest('id')->first();
                abort_unless($latestEvent?->is($proposal), 409, 'This proposal has already been handled. Submit a new proposal if the issue is still open.');
                $details = (array) $proposal->details;
                $shop = Shop::withoutGlobalScopes()->where('tenant_id', $issue->tenant_id)->findOrFail($issue->shop_id);
                $product = Product::withoutGlobalScopes()->where('tenant_id', $issue->tenant_id)->findOrFail($issue->subject_id);

                $correctionStarted = true;
                $movement = $inventory->reconcileToVerifiedCount(
                    product: $product,
                    shop: $shop,
                    actualQuantity: (string) $details['actual_quantity'],
                    user: $request->user(),
                    expectedStock: (string) $details['expected_stock'],
                    expectedLedger: (string) $details['expected_ledger'],
                    idempotencyKey: 'audit-issue-'.$issue->id.'-proposal-'.$proposal->id,
                    referenceId: (string) $issue->id,
                    reason: 'Verified physical count: '.$proposal->note,
                );

                $stockQuantity = (string) DB::table('inventory_stocks')
                    ->where('tenant_id', $issue->tenant_id)->where('shop_id', $shop->id)->where('product_id', $product->id)->value('quantity');
                $ledgerQuantity = (string) DB::table('stock_movements')->where('tenant_id', $issue->tenant_id)
                    ->where('shop_id', $shop->id)->where('product_id', $product->id)
                    ->whereNotIn('type', ['reserve', 'reserve_consume', 'reserve_release'])->sum('quantity');
                if (bccomp($stockQuantity, (string) $details['actual_quantity'], 4) !== 0
                    || bccomp($stockQuantity, $ledgerQuantity, 4) !== 0) {
                    throw new \RuntimeException('The correction did not pass the post-correction balance check.');
                }

                $issue->events()->create([
                    'tenant_id' => $issue->tenant_id,
                    'actor_user_id' => $request->user()->id,
                    'event_name' => 'correction_applied',
                    'from_status' => $issue->status,
                    'to_status' => $issue->status,
                    'note' => 'A tenant administrator confirmed and applied the proposed physical count.',
                    'details' => ['proposal_event_id' => $proposal->id],
                    'created_at' => now(),
                ]);
                $movementIds = DB::table('stock_movements')
                    ->where('tenant_id', $issue->tenant_id)
                    ->where('shop_id', $shop->id)
                    ->where('product_id', $product->id)
                    ->where('reference_type', 'TenantAuditIssue')
                    ->where('reference_id', (string) $issue->id)
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();
                $service->transition($issue, $request->user(), 'resolved', 'Verified physical count approved; stock balance and movement ledger now agree.', [
                    'previous_quantity' => (string) $details['expected_stock'],
                    'actual_quantity' => $details['actual_quantity'],
                    'corrected_quantity' => $details['actual_quantity'],
                    'reason' => $proposal->note,
                    'stock_movement_id' => $movement?->id,
                    'stock_movement_ids' => $movementIds,
                    'verified_stock' => $stockQuantity,
                    'verified_ledger' => $ledgerQuantity,
                    'proposal_event_id' => $proposal->id,
                ]);
            });
        } catch (Throwable $exception) {
            if ($correctionStarted) {
                TenantAuditIssueEvent::query()->create([
                    'tenant_id' => $auditIssue->tenant_id,
                    'issue_id' => $auditIssue->id,
                    'actor_user_id' => $request->user()->id,
                    'event_name' => 'correction_failed',
                    'from_status' => $auditIssue->status,
                    'to_status' => $auditIssue->status,
                    'note' => 'The correction was not applied. Review the current stock and try again only after checking the evidence.',
                    'details' => ['error_type' => class_basename($exception)],
                    'created_at' => now(),
                ]);
                $service->notifyCorrectionFailure($auditIssue->fresh());
            }
            throw $exception;
        }

        return back()->with('status', 'Correction approved, applied, and verified against the stock movement ledger.');
    }
}
