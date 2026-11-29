<?php

namespace App\Http\Controllers\Tenant\Printing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Printing\QuotePreviewRequest;
use App\Http\Requests\Printing\StoreClientRequest;
use App\Http\Requests\Printing\StorePricingRuleRequest;
use App\Http\Requests\Printing\StorePrintDesignRateRequest;
use App\Http\Requests\Printing\StorePrintJobRequest;
use App\Models\Client;
use App\Models\MpesaTransaction;
use App\Models\PrintDesignRate;
use App\Models\PrintJob;
use App\Models\PrintJobItem;
use App\Models\PrintMaterial;
use App\Models\PrintPricingRule;
use App\Models\Product;
use App\Services\Printing\Exceptions\PricingRuleNotFoundException;
use App\Services\Printing\Exceptions\PrintJobTransitionException;
use App\Services\Printing\PrintJobPaymentService;
use App\Services\Printing\PrintJobService;
use App\Services\Printing\PrintMaterialCatalogue;
use App\Services\Printing\PrintPricingService;
use App\Services\Printing\PrintReportingService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PrintingController extends Controller
{
    public function __construct(
        private readonly PrintJobService $jobs,
        private readonly PrintPricingService $pricing,
        private readonly PrintJobPaymentService $payments,
        private readonly PrintReportingService $reports,
    ) {}

    public function index(): View
    {
        $tenantId = TenantContext::getTenant()->id;
        $this->pricing->seedDefaultRulesForTenant($tenantId);

        return view('tenant.printing.index', [
            'totalJobs' => PrintJob::count(),
            'inProduction' => PrintJob::where('status', PrintJob::STATUS_IN_PRODUCTION)->count(),
            'readyForCollection' => PrintJob::where('status', PrintJob::STATUS_READY_FOR_PICKUP)->count(),
            'overdueJobs' => PrintJob::whereNotIn('status', [PrintJob::STATUS_COMPLETED, PrintJob::STATUS_CANCELLED, PrintJob::STATUS_COLLECTED])
                ->whereNotNull('deadline_at')
                ->where('deadline_at', '<', now())
                ->count(),
            'lowStockMaterials' => PrintMaterial::whereRaw('quantity_on_hand <= reorder_level')->count(),
        ]);
    }

    public function jobs(Request $r): View
    {
        $baseQuery = PrintJob::with(['client', 'jobPayments'])->latest();

        if ($r->filled('client_id')) {
            $baseQuery->where('client_id', (int) $r->input('client_id'));
        }
        if ($r->filled('date_from')) {
            $baseQuery->whereDate('created_at', '>=', $r->input('date_from'));
        }
        if ($r->filled('date_to')) {
            $baseQuery->whereDate('created_at', '<=', $r->input('date_to'));
        }
        if ($r->boolean('overdue')) {
            $baseQuery->whereNotIn('status', [PrintJob::STATUS_COMPLETED, PrintJob::STATUS_CANCELLED, PrintJob::STATUS_COLLECTED])
                ->whereNotNull('deadline_at')
                ->where('deadline_at', '<', now());
        }

        if ($r->filled('status')) {
            $jobs = (clone $baseQuery)->where('status', $r->string('status'))->paginate(20)->withQueryString();
            $completedJobs = collect();
        } else {
            $jobs = (clone $baseQuery)
                ->whereNotIn('status', [PrintJob::STATUS_COLLECTED, PrintJob::STATUS_COMPLETED])
                ->paginate(20)
                ->withQueryString();
            $completedJobs = (clone $baseQuery)
                ->whereIn('status', [PrintJob::STATUS_COLLECTED, PrintJob::STATUS_COMPLETED])
                ->orderByDesc('collected_at')
                ->orderByDesc('completed_at')
                ->limit(30)
                ->get();
        }

        return view('tenant.printing.jobs', [
            'jobs' => $jobs,
            'completedJobs' => $completedJobs,
            'clients' => Client::orderBy('name')->get(),
            'statuses' => PrintJob::STATUSES,
        ]);
    }

    public function createJob(): View
    {
        $tenantId = TenantContext::getTenant()->id;
        $this->pricing->seedDefaultRulesForTenant($tenantId);

        $designRatesForToday = PrintDesignRate::withTrashed()
            ->whereDate('effective_from', '<=', today())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', today()))
            ->orderByDesc('effective_from')
            ->get()
            ->unique('item_type');
        $designFeesByType = $designRatesForToday
            ->mapWithKeys(fn ($rate) => [$rate->item_type => $rate->active && ! $rate->trashed() ? round($rate->rate / 100, 2) : 0])
            ->all();
        $configuredDesignTypes = $designRatesForToday->pluck('item_type')->all();
        PrintPricingRule::where('active', true)
            ->orderByDesc('effective_from')
            ->get()
            ->unique('item_type')
            ->each(function (PrintPricingRule $rule) use (&$designFeesByType, $configuredDesignTypes): void {
                if (! in_array($rule->item_type, $configuredDesignTypes, true)) {
                    $designFeesByType[$rule->item_type] ??= round(($rule->design_fee ?? 0) / 100, 2);
                }
            });

        $activePricingRules = PrintPricingRule::where('active', true)
            ->whereDate('effective_from', '<=', today())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', today()))
            ->orderByDesc('effective_from')
            ->get()
            ->unique('item_type');
        $itemTypes = collect(PrintJobItem::ITEM_TYPES)
            ->merge($activePricingRules->pluck('item_type'))
            ->unique()
            ->values();

        return view('tenant.printing.jobs-create', [
            'clients' => Client::orderBy('name')->get(),
            'itemTypes' => $itemTypes,
            'pricingModelsByType' => $activePricingRules->mapWithKeys(fn (PrintPricingRule $rule) => [$rule->item_type => $rule->pricing_model])->all(),
            'designFeesByType' => $designFeesByType,
        ]);
    }

    public function quotePreview(QuotePreviewRequest $r): JsonResponse
    {
        $tenantId = TenantContext::getTenant()->id;
        $data = $r->validated();
        $rush = (bool) ($data['rush'] ?? false);
        $deadline = ! empty($data['deadline_at']) ? Carbon::parse($data['deadline_at']) : null;

        $quotedItems = [];
        $totalMinor = 0;

        try {
            foreach ($data['items'] as $idx => $item) {
                $customDesignMinor = isset($item['design_fee_kes']) && $item['design_fee_kes'] !== ''
                    ? (int) round(((float) $item['design_fee_kes']) * 100)
                    : null;

                $quote = $this->pricing->quote(
                    $tenantId,
                    $item['item_type'],
                    $item['specs'] ?? [],
                    (int) $item['quantity'],
                    $rush,
                    $deadline,
                    (string) ($item['artwork_status'] ?? 'client_provided'),
                    $customDesignMinor
                );
                $quotedItems[$idx] = $quote->toArray();
                $totalMinor += $quote->lineTotal;
            }
        } catch (PricingRuleNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'items' => $quotedItems,
            'quoted_total_minor' => $totalMinor,
            'quoted_total_kes' => number_format($totalMinor / 100, 2, '.', ''),
        ]);
    }

    public function storeJob(StorePrintJobRequest $r): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        $shopId = ShopContext::getShopId() ?? $r->user()->shops()->value('id');
        abort_if(! $shopId, 422, 'Select an active branch before creating a print job.');

        $data = $r->validated();

        if (! empty($data['client_id'])) {
            $client = Client::where('tenant_id', $tenant->id)->findOrFail((int) $data['client_id']);
        } else {
            $normalizedPhone = Client::normalizePhone((string) $data['client_phone']);
            $client = Client::firstOrCreate(
                ['tenant_id' => $tenant->id, 'phone' => $normalizedPhone],
                [
                    'name' => $data['client_name'],
                    'email' => $data['client_email'] ?? null,
                    'company' => $data['client_company'] ?? null,
                    'created_by' => $r->user()->id,
                ]
            );
        }

        $deadline = ! empty($data['deadline_at']) ? Carbon::parse($data['deadline_at']) : null;
        $rush = (bool) ($data['rush'] ?? false);

        try {
            $job = $this->jobs->create(
                tenantId: $tenant->id,
                shopId: (int) $shopId,
                clientId: $client->id,
                title: $data['title'],
                items: $data['items'],
                deadlineAt: $deadline,
                rush: $rush,
                notes: $data['notes'] ?? null,
                actor: $r->user(),
            );
        } catch (PricingRuleNotFoundException $e) {
            return back()->withInput()->withErrors(['items' => $e->getMessage()]);
        }

        return redirect()->route('tenant.printing.jobs.show', $job)->with('success', "Print job {$job->job_number} created.");
    }

    public function showJob(PrintJob $job): View
    {
        $this->authorizeTenantJob($job);
        $job->load(['client', 'items', 'materials.inventoryItem', 'jobPayments', 'statusHistory.changer', 'notifications']);

        return view('tenant.printing.jobs-show', [
            'job' => $job,
            'products' => Product::orderBy('name')->get(),
        ]);
    }

    public function approveJob(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);
        $data = $r->validate(['deposit_required_kes' => ['required', 'numeric', 'min:0']]);

        return $this->runTransition(fn () => $this->jobs->approve(
            $job,
            (int) round(((float) $data['deposit_required_kes']) * 100),
            $r->user()
        ), 'Job approved.');
    }

    public function startJob(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);
        $data = $r->validate([
            'materials' => ['nullable', 'array'],
            'materials.*.inventory_item_id' => ['required_with:materials', 'integer'],
            'materials.*.quantity_used' => ['required_with:materials', 'numeric', 'min:0.001'],
            'materials.*.unit' => ['nullable', 'string', 'max:10'],
            'materials.*.wastage' => ['nullable', 'numeric', 'min:0'],
        ]);

        return $this->runTransition(fn () => $this->jobs->startProduction(
            $job,
            $data['materials'] ?? [],
            $r->user()
        ), 'Production started.');
    }

    public function finishingJob(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);

        return $this->runTransition(fn () => $this->jobs->moveToFinishing($job, $r->user()), 'Moved to finishing.');
    }

    public function readyJob(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);
        $data = $r->validate([
            'qc_passed' => ['required', 'boolean'],
            'qc_note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->runTransition(fn () => $this->jobs->markReady(
            $job,
            (bool) $data['qc_passed'],
            (string) ($data['qc_note'] ?? ''),
            $r->user()
        ), 'Marked ready for pickup.');
    }

    public function collectJob(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);
        $data = $r->validate([
            'method' => ['nullable', 'in:cash,mpesa,card,bank'],
            'amount_kes' => ['nullable', 'numeric', 'min:0'],
            'phone_number' => ['nullable', 'string', 'max:20'],
            'receipt_number' => ['nullable', 'string', 'max:64'],
        ]);

        $paymentInput = ! empty($data['method']) ? [
            'method' => $data['method'],
            'amount_minor' => isset($data['amount_kes']) ? (int) round(((float) $data['amount_kes']) * 100) : $job->balance_due,
            'phone_number' => $data['phone_number'] ?? null,
            'receipt_number' => $data['receipt_number'] ?? null,
        ] : null;

        return $this->runTransition(fn () => $this->jobs->markCollected($job, $paymentInput, $r->user()), 'Job marked collected.');
    }

    public function completeJob(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);

        return $this->runTransition(fn () => $this->jobs->complete($job, $r->user()), 'Job completed.');
    }

    public function cancelJob(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);
        $data = $r->validate([
            'reason' => ['required', 'string', 'max:500'],
            'refund_kes' => ['nullable', 'numeric', 'min:0'],
        ]);

        return $this->runTransition(fn () => $this->jobs->cancel(
            $job,
            $data['reason'],
            isset($data['refund_kes']) ? (int) round(((float) $data['refund_kes']) * 100) : 0,
            $r->user()
        ), 'Job cancelled.');
    }

    public function holdJob(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);
        $data = $r->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->runTransition(fn () => $this->jobs->hold($job, $data['reason'], $r->user()), 'Job put on hold.');
    }

    public function resumeJob(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);

        return $this->runTransition(fn () => $this->jobs->resume($job, $r->user()), 'Job resumed.');
    }

    public function reworkJob(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);
        $data = $r->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->runTransition(fn () => $this->jobs->rework($job, $data['reason'], [], $r->user()), 'Job sent to rework.');
    }

    public function recordJobPayment(Request $r, PrintJob $job): RedirectResponse
    {
        $this->authorizeTenantJob($job);
        $data = $r->validate([
            'kind' => ['required', 'in:deposit,final'],
            'method' => ['required', 'in:cash,card,bank'],
            'amount_kes' => ['required', 'numeric', 'min:1'],
            'receipt_number' => ['nullable', 'string', 'max:64'],
        ]);

        $amountMinor = (int) round(((float) $data['amount_kes']) * 100);

        try {
            $this->payments->recordOfflinePayment(
                $job,
                $data['kind'],
                $data['method'],
                $amountMinor,
                $r->user(),
                $data['receipt_number'] ?? null
            );

            return back()->with('success', 'Payment recorded.');
        } catch (PrintJobTransitionException $e) {
            return back()->withErrors(['payment' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return back()->withErrors(['payment' => 'Payment failed: '.$e->getMessage()]);
        }
    }

    public function initiateJobMpesaStkPush(Request $r, PrintJob $job): JsonResponse
    {
        $this->authorizeTenantJob($job);
        $data = $r->validate([
            'kind' => ['required', 'in:deposit,final'],
            'amount_kes' => ['required', 'numeric', 'min:1'],
            'phone_number' => ['required', 'string', 'min:9', 'max:20'],
        ]);

        $amountMinor = (int) round(((float) $data['amount_kes']) * 100);

        try {
            $res = $this->payments->initiateMpesaPayment(
                $job,
                $data['kind'],
                (string) $data['phone_number'],
                $r->user(),
                $amountMinor
            );
            $stk = $res['stk'];

            return response()->json([
                'success' => ($stk['status'] ?? '') === 'initiated',
                'transaction_id' => $stk['transaction_id'] ?? null,
                'customer_message' => $stk['customer_message'] ?? 'M-Pesa STK Push sent.',
            ], ($stk['status'] ?? '') === 'initiated' ? 202 : 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'customer_message' => $e->getMessage(),
            ], 422);
        }
    }

    public function jobMpesaStkStatus(MpesaTransaction $transaction): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless((int) $transaction->tenant_id === (int) $tenant->id, 404);
        abort_unless(is_string($transaction->operation_type) && str_starts_with($transaction->operation_type, 'print_job_'), 404);

        return response()->json([
            'transaction_status' => $transaction->status,
            'provider_receipt' => $transaction->provider_receipt,
        ]);
    }

    public function overrideItemPrice(Request $r, PrintJob $job, PrintJobItem $item): RedirectResponse
    {
        $this->authorizeTenantJob($job);
        abort_unless((int) $item->print_job_id === (int) $job->id, 404);

        $data = $r->validate([
            'new_total_kes' => ['required', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return $this->runTransition(fn () => $this->jobs->overrideItemPrice(
            $item,
            (int) round(((float) $data['new_total_kes']) * 100),
            $data['reason'],
            $r->user()
        ), 'Item price overridden.');
    }

    // Clients
    public function clients(Request $r): View
    {
        $query = Client::orderBy('name');
        if ($r->filled('q')) {
            $q = '%'.$r->string('q').'%';
            $query->where(fn ($sub) => $sub->where('name', 'like', $q)->orWhere('phone', 'like', $q)->orWhere('company', 'like', $q));
        }

        return view('tenant.printing.clients', [
            'clients' => $query->paginate(20)->withQueryString(),
        ]);
    }

    public function storeClient(StoreClientRequest $r): RedirectResponse
    {
        $tenantId = TenantContext::getTenant()->id;
        $data = $r->validated();
        $phone = Client::normalizePhone($data['phone']);

        Client::updateOrCreate(
            ['tenant_id' => $tenantId, 'phone' => $phone],
            [
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'company' => $data['company'] ?? null,
                'tax_pin' => $data['tax_pin'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $r->user()->id,
            ]
        );

        return back()->with('success', 'Client saved.');
    }

    // Pricing Rules Rate Card
    public function pricingRules(Request $request): View
    {
        $tenantId = TenantContext::getTenant()->id;
        $this->pricing->seedDefaultRulesForTenant($tenantId);

        return view('tenant.printing.pricing-rules', [
            'rules' => PrintPricingRule::orderBy('item_type')->orderByDesc('effective_from')->get(),
            'designRates' => PrintDesignRate::orderBy('item_type')->orderByDesc('effective_from')->get(),
            'itemTypes' => PrintJobItem::ITEM_TYPES,
            'isOwner' => $request->user()?->isTenantOwner() ?? false,
        ]);
    }

    public function storePricingRule(StorePricingRuleRequest $r): RedirectResponse
    {
        $this->assertTenantOwner($r);
        $tenantId = TenantContext::getTenant()->id;
        $data = $r->validated();

        $existing = PrintPricingRule::withTrashed()->where('tenant_id', $tenantId)
            ->where('item_type', $data['item_type'])
            ->whereDate('effective_from', $data['effective_from'])
            ->first();

        $specModifiers = ! empty($data['spec_modifiers_json']) ? json_decode($data['spec_modifiers_json'], true) : $existing?->spec_modifiers;
        $finishingRates = ! empty($data['finishing_rates_json']) ? json_decode($data['finishing_rates_json'], true) : $existing?->finishing_rates;
        $tierBreaks = ! empty($data['tier_breaks_json']) ? json_decode($data['tier_breaks_json'], true) : $existing?->tier_breaks;
        if (isset($data['mounting_rate_kes'])) {
            $finishingRates = is_array($finishingRates) ? $finishingRates : [];
            $mountingRate = (int) round(((float) $data['mounting_rate_kes']) * 100);
            if ($mountingRate > 0) {
                $finishingRates['mounting'] = $mountingRate;
            } else {
                unset($finishingRates['mounting']);
            }
        }

        $attributes = [
            'pricing_model' => $data['pricing_model'],
            'base_rate' => (int) round(((float) $data['base_rate_kes']) * 100),
            'min_charge' => (int) round(((float) ($data['min_charge_kes'] ?? 0)) * 100),
            'spec_modifiers' => is_array($specModifiers) ? $specModifiers : null,
            'finishing_rates' => is_array($finishingRates) ? $finishingRates : null,
            'tier_breaks' => is_array($tierBreaks) ? $tierBreaks : null,
            'rush_multiplier' => (int) ($data['rush_multiplier'] ?? 12500),
            'rush_threshold_hours' => (int) ($data['rush_threshold_hours'] ?? 48),
            'active' => (bool) ($data['active'] ?? true),
            'effective_to' => $data['effective_to'] ?? null,
        ];

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            $existing->update($attributes);
        } else {
            PrintPricingRule::create($attributes + [
                'tenant_id' => $tenantId,
                'item_type' => $data['item_type'],
                'effective_from' => $data['effective_from'],
            ]);
        }

        return back()->with('success', 'Pricing rule saved.');
    }

    public function storeDesignRate(StorePrintDesignRateRequest $request): RedirectResponse
    {
        $this->assertTenantOwner($request);
        $tenantId = TenantContext::getTenant()->id;
        $data = $request->validated();

        $rate = PrintDesignRate::withoutGlobalScopes()->withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('item_type', $data['item_type'])
            ->whereDate('effective_from', $data['effective_from'])
            ->first();

        $attributes = [
            'rate' => (int) round(((float) $data['design_rate_kes']) * 100),
            'active' => (bool) ($data['active'] ?? true),
            'effective_to' => $data['effective_to'] ?? null,
        ];

        if ($rate) {
            if ($rate->trashed()) {
                $rate->restore();
            }
            $rate->update($attributes);
        } else {
            PrintDesignRate::withoutGlobalScopes()->create($attributes + [
                'tenant_id' => $tenantId,
                'item_type' => $data['item_type'],
                'effective_from' => $data['effective_from'],
            ]);
        }

        return back()->with('success', 'Graphic design rate saved.');
    }

    public function deleteDesignRate(Request $request, PrintDesignRate $rate): RedirectResponse
    {
        $this->assertTenantOwner($request);
        abort_unless((int) $rate->tenant_id === (int) TenantContext::getTenant()->id, 404);
        $rate->delete();

        return back()->with('success', 'Graphic design rate deleted.');
    }

    public function deletePricingRule(Request $request, PrintPricingRule $rule): RedirectResponse
    {
        $this->assertTenantOwner($request);
        abort_unless((int) $rule->tenant_id === (int) TenantContext::getTenant()->id, 404);
        $rule->delete();

        return back()->with('success', 'Rate configuration deleted.');
    }

    // Reports
    public function reports(Request $r): View
    {
        $tenantId = TenantContext::getTenant()->id;
        $clientId = $r->filled('client_id') ? (int) $r->input('client_id') : null;

        return view('tenant.printing.reports', [
            'board' => $this->reports->dailyJobBoard($tenantId, $r->input('date')),
            'revenue' => $this->reports->revenueSummary($tenantId, $r->input('from'), $r->input('to')),
            'margins' => $this->reports->jobMargins($tenantId),
            'consumption' => $this->reports->materialConsumption($tenantId, $r->input('from'), $r->input('to')),
            'aged' => $this->reports->agedJobs($tenantId, (int) $r->input('aged_days', 7)),
            'clientStatement' => $clientId ? $this->reports->clientStatement($tenantId, $clientId) : null,
            'clients' => Client::orderBy('name')->get(),
        ]);
    }

    // Legacy Print Materials inventory views
    public function materials(Request $request, PrintMaterialCatalogue $catalogue): View
    {
        $tenantId = (int) TenantContext::getTenant()->id;
        $shopId = ShopContext::getShopId();
        if ($shopId !== null) {
            $catalogue->seedForShop($tenantId, (int) $shopId);
        }

        return view('tenant.printing.materials', [
            'materials' => PrintMaterial::paginate(20),
            'isOwner' => $request->user()?->isTenantOwner() ?? false,
        ]);
    }

    public function createMaterial(Request $request): View
    {
        $this->assertTenantOwner($request);

        return view('tenant.printing.materials-create');
    }

    public function storeMaterial(Request $r): RedirectResponse
    {
        $this->assertTenantOwner($r);
        $data = $r->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('print_materials', 'name')->where(fn ($query) => $query
                ->where('tenant_id', TenantContext::getTenant()->id)
                ->where('shop_id', ShopContext::getShopId())
                ->whereNull('deleted_at'))],
            'unit' => 'required|string|max:50',
            'quantity_on_hand' => 'required|numeric|min:0',
            'reorder_level' => 'required|numeric|min:0',
            'cost_per_unit' => 'required|numeric|min:0',
        ]);
        PrintMaterial::create($data);

        return redirect()->route('tenant.printing.materials')->with('success', 'Material added.');
    }

    public function updateMaterial(Request $r, PrintMaterial $material): RedirectResponse
    {
        $this->assertTenantOwner($r);
        abort_unless((int) $material->tenant_id === (int) TenantContext::getTenant()->id, 404);
        $data = $r->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('print_materials', 'name')->where(fn ($query) => $query
                ->where('tenant_id', $material->tenant_id)
                ->where('shop_id', $material->shop_id)
                ->whereNull('deleted_at')->where('id', '!=', $material->id))],
            'unit' => 'required|string|max:50',
            'quantity_on_hand' => 'required|numeric|min:0',
            'reorder_level' => 'required|numeric|min:0',
            'cost_per_unit' => 'required|numeric|min:0',
        ]);
        $material->update($data);

        return back()->with('success', "Material '{$material->name}' updated.");
    }

    public function deleteMaterial(Request $request, PrintMaterial $material): RedirectResponse
    {
        $this->assertTenantOwner($request);
        abort_unless((int) $material->tenant_id === (int) TenantContext::getTenant()->id, 404);
        $material->delete();

        return back()->with('success', "Material '{$material->name}' deleted.");
    }

    private function authorizeTenantJob(PrintJob $job): void
    {
        abort_unless((int) $job->tenant_id === (int) TenantContext::getTenant()->id, 404);
    }

    private function assertTenantOwner(Request $request): void
    {
        abort_unless($request->user()?->isTenantOwner(), 403, 'Only the tenant owner can change printing rates and material configurations.');
    }

    private function runTransition(callable $fn, string $successMessage): RedirectResponse
    {
        try {
            $fn();

            return back()->with('success', $successMessage);
        } catch (PrintJobTransitionException $e) {
            return back()->withErrors(['transition' => $e->getMessage()]);
        }
    }
}
