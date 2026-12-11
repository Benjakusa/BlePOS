<?php

namespace App\Services;

use App\Models\AgrovetCustomer;
use App\Models\AgrovetSale;
use App\Models\CashierShift;
use App\Models\FleetBooking;
use App\Models\FleetVehicle;
use App\Models\GarageJobCard;
use App\Models\GymCheckin;
use App\Models\GymMember;
use App\Models\GymSubscription;
use App\Models\InventoryStock;
use App\Models\Parcel;
use App\Models\PrintJob;
use App\Models\PrintJobItem;
use App\Models\PrintJobPayment;
use App\Models\PrintPayment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;

class TenantAnalyticsService
{
    public function __construct(private readonly ?ModuleService $moduleService = null) {}

    protected function getModuleService(): ModuleService
    {
        return $this->moduleService ?? app(ModuleService::class);
    }

    /**
     * Compute comprehensive business metrics for a tenant within a given period.
     */
    public function getBusinessMetrics(Tenant $tenant, string $period = '30d', ?int $shopId = null, ?User $user = null): array
    {
        $startDate = $this->resolveStartDate($period);

        $salesQuery = Sale::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->when($startDate, fn ($q) => $q->where('created_at', '>=', $startDate))
            ->when($shopId, fn ($q) => $q->where('shop_id', $shopId));

        $totalSales = (float) (clone $salesQuery)->sum('grand_total');
        $netSales = (float) (clone $salesQuery)->sum('subtotal');
        $totalTax = (float) (clone $salesQuery)->sum('tax_total');
        $totalDiscount = (float) (clone $salesQuery)->sum('discount_total');
        $orderCount = (clone $salesQuery)->count();
        $avgTicket = $orderCount > 0 ? round($totalSales / $orderCount, 2) : 0.0;

        // Payment breakdown
        $saleIds = (clone $salesQuery)->pluck('id');
        $paymentsQuery = SalePayment::query()->whereIn('sale_id', $saleIds);

        $paymentMethods = [
            'cash' => (float) (clone $paymentsQuery)->where('payment_method', 'cash')->sum('amount'),
            'mpesa' => (float) (clone $paymentsQuery)->where('payment_method', 'mpesa')->sum('amount'),
            'card' => (float) (clone $paymentsQuery)->where('payment_method', 'card')->sum('amount'),
            'credit' => (float) (clone $paymentsQuery)->where('payment_method', 'credit')->sum('amount'),
        ];
        $totalPaid = array_sum($paymentMethods);

        $printing = $this->canViewPrintingMetrics($tenant, $user)
            ? $this->getPrintingAnalyticsData($tenant, $startDate, $shopId)
            : $this->emptyPrintingAnalyticsData();

        $totalSales += $printing['gross_sales'];
        $netSales += $printing['net_sales'];
        $totalTax += $printing['tax'];
        $orderCount += $printing['order_count'];
        $avgTicket = $orderCount > 0 ? round($totalSales / $orderCount, 2) : 0.0;
        foreach ($printing['payments'] as $method => $amount) {
            $paymentMethods[$method] = ($paymentMethods[$method] ?? 0.0) + $amount;
        }
        $totalPaid = array_sum($paymentMethods);

        // Daily trend
        $dailyTrends = (clone $salesQuery)
            ->selectRaw('date(created_at) as sale_date, count(*) as count, sum(grand_total) as total')
            ->groupBy('sale_date')
            ->orderBy('sale_date', 'asc')
            ->get()
            ->map(fn ($r) => [
                'date' => $r->sale_date,
                'count' => (int) $r->count,
                'total' => (float) $r->total,
            ])
            ->keyBy('date');
        foreach ($printing['daily_trends'] as $printDay) {
            $dailyTrends[$printDay['date']] = [
                'date' => $printDay['date'],
                'count' => ($dailyTrends[$printDay['date']]['count'] ?? 0) + $printDay['count'],
                'total' => ($dailyTrends[$printDay['date']]['total'] ?? 0.0) + $printDay['total'],
            ];
        }
        $dailyTrends = $dailyTrends->sortKeys()->values()->all();

        // Top selling products
        $topProducts = SaleItem::query()
            ->whereIn('sale_id', $saleIds)
            ->selectRaw('product_id, sum(quantity) as units_sold, sum(total_price) as gross_revenue')
            ->groupBy('product_id')
            ->orderByDesc('gross_revenue')
            ->limit(10)
            ->get()
            ->map(function ($item) use ($tenant) {
                $product = Product::withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)
                    ->find($item->product_id);

                return [
                    'product_id' => $item->product_id,
                    'name' => $product?->name ?? 'Unknown Product',
                    'sku' => $product?->sku ?? '—',
                    'units_sold' => (float) $item->units_sold,
                    'gross_revenue' => (float) $item->gross_revenue,
                ];
            });
        $topProducts = $topProducts->concat($printing['top_products'])
            ->sortByDesc('gross_revenue')
            ->take(10)
            ->values();

        // Cashier shift performance
        $cashierStats = CashierShift::query()
            ->where('tenant_id', $tenant->id)
            ->when($startDate, fn ($q) => $q->where('opened_at', '>=', $startDate))
            ->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
            ->with('user')
            ->get()
            ->groupBy('user_id')
            ->map(function ($shifts, $userId) {
                $user = User::withoutGlobalScopes()
                    ->where('tenant_id', $shifts->first()?->tenant_id)
                    ->find($userId);

                return [
                    'user_id' => $userId,
                    'name' => $user?->name ?? 'Unknown Cashier',
                    'shift_count' => $shifts->count(),
                    'cash_sales' => (float) $shifts->sum('cash_sales'),
                    'mpesa_sales' => (float) $shifts->sum('mpesa_sales'),
                    'card_sales' => (float) $shifts->sum('card_sales'),
                    'bank_sales' => (float) $shifts->sum('bank_sales'),
                    'total_sales' => (float) $shifts->sum(fn ($shift) => (float) $shift->cash_sales + (float) $shift->mpesa_sales + (float) $shift->card_sales + (float) $shift->bank_sales),
                    'cash_variance' => (float) $shifts->sum('variance'),
                ];
            })
            ->values();

        // Branch comparisons (if multi-shop)
        $visibleShopIds = $user && ! $user->isTenantOwner() && ! $user->hasPermission('shops.all.manage')
            ? $user->shops()->where('shops.tenant_id', $tenant->id)->pluck('shops.id')
            : null;
        $branchStats = Shop::query()
            ->where('tenant_id', $tenant->id)
            ->when($shopId, fn ($q) => $q->whereKey($shopId))
            ->when($visibleShopIds !== null, fn ($q) => $q->whereIn('id', $visibleShopIds))
            ->get()
            ->map(function ($shop) use ($startDate, $tenant) {
                $sales = Sale::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('shop_id', $shop->id)
                    ->where('status', 'completed')
                    ->when($startDate, fn ($q) => $q->where('created_at', '>=', $startDate))
                    ->sum('grand_total');

                return [
                    'shop_id' => $shop->id,
                    'name' => $shop->name,
                    'code' => $shop->code,
                    'sales_total' => (float) $sales,
                ];
            });

        // Industry Highlights
        $industryStats = $this->getIndustrySpecificMetrics($tenant, $user, $shopId, $printing['operations']);

        return [
            'period' => $period,
            'total_sales' => $totalSales,
            'net_sales' => $netSales,
            'total_tax' => $totalTax,
            'total_discount' => $totalDiscount,
            'order_count' => $orderCount,
            'avg_ticket' => $avgTicket,
            'payments' => $paymentMethods,
            'total_paid' => $totalPaid,
            'daily_trends' => $dailyTrends,
            'top_products' => $topProducts,
            'cashier_stats' => $cashierStats,
            'branch_stats' => $branchStats,
            'industry_stats' => $industryStats,
        ];
    }

    private function canViewPrintingMetrics(Tenant $tenant, ?User $user): bool
    {
        return $this->getModuleService()->isModuleAccessible($tenant, 'printing')
            && (! $user || $user->hasPermission('printing.view') || $user->hasPermission('print.view'));
    }

    /** @return array<string, mixed> */
    private function emptyPrintingAnalyticsData(): array
    {
        return [
            'gross_sales' => 0.0,
            'net_sales' => 0.0,
            'tax' => 0.0,
            'order_count' => 0,
            'payments' => [],
            'daily_trends' => [],
            'top_products' => [],
            'operations' => null,
        ];
    }

    /**
     * Aggregate accepted print jobs and their receipts alongside normal POS analytics.
     * New payments are stored in minor units; legacy payments store KES decimals.
     * Matching legacy rows that were backfilled during migration are counted once.
     *
     * @return array<string, mixed>
     */
    private function getPrintingAnalyticsData(Tenant $tenant, ?Carbon $startDate, ?int $shopId): array
    {
        $modernPayments = PrintJobPayment::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['paid', 'refunded'])
            ->whereIn('kind', ['deposit', 'final', 'balance', 'full', 'refund'])
            ->whereNotNull('paid_at')
            ->when($startDate, fn ($q) => $q->where('paid_at', '>=', $startDate))
            ->when($shopId, fn ($q) => $q->whereHas('printJob', fn ($job) => $job->where('shop_id', $shopId)))
            ->get()
            ->map(fn (PrintJobPayment $payment) => [
                'job_id' => (int) $payment->print_job_id,
                'kind' => $payment->kind,
                'method' => $payment->method,
                'amount_minor' => (int) $payment->amount,
                'date' => $payment->paid_at->toDateString(),
                'signature' => implode('|', [
                    $payment->print_job_id,
                    $payment->kind,
                    $payment->method,
                    (int) $payment->amount,
                    $payment->paid_at->format('Y-m-d H:i:s'),
                ]),
            ]);

        $legacyPayments = PrintPayment::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('paid_at')
            ->when($startDate, fn ($q) => $q->where('paid_at', '>=', $startDate))
            ->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
            ->get()
            ->map(fn (PrintPayment $payment) => [
                'job_id' => (int) $payment->job_id,
                'kind' => $payment->type === 'balance' ? 'final' : 'deposit',
                'method' => $payment->method,
                'amount_minor' => (int) round((float) $payment->amount * 100),
                'date' => $payment->paid_at->toDateString(),
                'signature' => implode('|', [
                    $payment->job_id,
                    $payment->type === 'balance' ? 'final' : 'deposit',
                    $payment->method,
                    (int) round((float) $payment->amount * 100),
                    $payment->paid_at->format('Y-m-d H:i:s'),
                ]),
            ]);

        $backfilledCounts = $modernPayments->countBy('signature');
        $rows = $modernPayments->map(fn ($row) => [
            'job_id' => $row['job_id'],
            'kind' => $row['kind'],
            'method' => $row['method'],
            'amount_minor' => $row['amount_minor'],
            'date' => $row['date'],
        ])->all();
        foreach ($legacyPayments as $payment) {
            if (($backfilledCounts[$payment['signature']] ?? 0) > 0) {
                $backfilledCounts[$payment['signature']]--;

                continue;
            }

            $rows[] = $payment;
        }

        $positivePayments = collect($rows)->filter(fn ($payment) => $payment['kind'] !== 'refund');
        $paymentTotals = [
            'cash' => $positivePayments->where('method', 'cash')->sum('amount_minor') / 100,
            'mpesa' => $positivePayments->where('method', 'mpesa')->sum('amount_minor') / 100,
            'card' => $positivePayments->where('method', 'card')->sum('amount_minor') / 100,
            'bank' => $positivePayments->where('method', 'bank')->sum('amount_minor') / 100,
        ];
        $salesJobs = PrintJob::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', [
                PrintJob::STATUS_APPROVED,
                PrintJob::STATUS_IN_PRODUCTION,
                PrintJob::STATUS_FINISHING,
                PrintJob::STATUS_READY_FOR_PICKUP,
                PrintJob::STATUS_COLLECTED,
                PrintJob::STATUS_COMPLETED,
            ])
            ->when($startDate, fn ($q) => $q->where('created_at', '>=', $startDate))
            ->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
            ->get(['id', 'quoted_total', 'total_amount', 'created_at']);
        $grossSalesMinor = (int) $salesJobs->sum(fn (PrintJob $job) => $this->printJobQuotedTotalMinor($job));
        $taxMinor = (int) $salesJobs->sum(fn (PrintJob $job) => round($this->printJobQuotedTotalMinor($job) * 16 / 116));
        $dailyTrends = $salesJobs
            ->groupBy(fn (PrintJob $job) => $job->created_at->toDateString())
            ->map(fn ($jobs, $date) => [
                'date' => $date,
                'count' => $jobs->count(),
                'total' => $jobs->sum(fn (PrintJob $job) => $this->printJobQuotedTotalMinor($job)) / 100,
            ])
            ->values()
            ->all();

        $salesJobIds = $salesJobs->pluck('id')->values();
        $topProducts = $salesJobIds->isEmpty()
            ? collect()
            : PrintJobItem::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('print_job_id', $salesJobIds)
                ->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
                ->selectRaw('description as name, SUM(quantity) as units_sold, SUM(CASE WHEN line_total > 0 THEN line_total ELSE total * 100 END) / 100.0 as gross_revenue')
                ->groupBy('description')
                ->orderByDesc('gross_revenue')
                ->limit(10)
                ->get()
                ->map(fn ($item) => [
                    'product_id' => null,
                    'name' => $item->name,
                    'sku' => 'Print service',
                    'units_sold' => (float) $item->units_sold,
                    'gross_revenue' => (float) $item->gross_revenue,
                ]);

        $jobQuery = PrintJob::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', '!=', PrintJob::STATUS_CANCELLED)
            ->when($startDate, fn ($q) => $q->where('created_at', '>=', $startDate))
            ->when($shopId, fn ($q) => $q->where('shop_id', $shopId));
        $operationJobs = (clone $jobQuery)->get(['status', 'quoted_total', 'total_amount', 'deposit_amount', 'balance_due', 'fiscal_status']);
        $operations = [
            'orders' => (clone $jobQuery)->count(),
            'paid_collections' => $positivePayments->sum('amount_minor') / 100,
            'in_production' => (clone $jobQuery)->whereIn('status', [PrintJob::STATUS_IN_PRODUCTION, PrintJob::STATUS_FINISHING])->count(),
            'ready_for_pickup' => (clone $jobQuery)->where('status', PrintJob::STATUS_READY_FOR_PICKUP)->count(),
            'completed' => (clone $jobQuery)->whereIn('status', [PrintJob::STATUS_COLLECTED, PrintJob::STATUS_COMPLETED])->count(),
            'outstanding_balance' => (float) $operationJobs->sum(fn (PrintJob $job) => (int) $job->quoted_total > 0
                ? (int) $job->balance_due / 100
                : max(0, (float) $job->total_amount - (float) $job->deposit_amount)),
            'awaiting_fiscalization' => (clone $jobQuery)->whereIn('fiscal_status', ['pending', 'submitted', 'failed'])->count(),
        ];

        return [
            'gross_sales' => $grossSalesMinor / 100,
            'net_sales' => ($grossSalesMinor - $taxMinor) / 100,
            'tax' => $taxMinor / 100,
            'order_count' => $salesJobs->count(),
            'payments' => $paymentTotals,
            'daily_trends' => $dailyTrends,
            'top_products' => $topProducts,
            'operations' => $operations,
        ];
    }

    private function printJobQuotedTotalMinor(PrintJob $job): int
    {
        return (int) $job->quoted_total > 0
            ? (int) $job->quoted_total
            : (int) round((float) $job->total_amount * 100);
    }

    /**
     * Compute operational metrics tailored to tenant's active industry vertical.
     */
    public function getIndustrySpecificMetrics(Tenant $tenant, ?User $user = null, ?int $shopId = null, ?array $printingMetrics = null): array
    {
        $metrics = [];
        $modules = $this->getModuleService();

        if ($printingMetrics !== null && $this->canViewPrintingMetrics($tenant, $user)) {
            $metrics['printing'] = $printingMetrics;
        }

        // Parcels
        if ($modules->isModuleAccessible($tenant, 'parcel-delivery') && (! $user || $user->hasPermission('parcel.view'))) {
            $metrics['parcels'] = [
                'total_received' => Parcel::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('current_shop_id', $shopId))->count(),
                'in_transit' => Parcel::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('current_shop_id', $shopId))->where('status', 'in_transit')->count(),
                'arrived' => Parcel::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('current_shop_id', $shopId))->where('status', 'arrived')->count(),
                'delivered' => Parcel::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('current_shop_id', $shopId))->where('status', 'delivered')->count(),
                'total_fees' => (float) Parcel::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('current_shop_id', $shopId))->sum('fee'),
            ];
        }

        // Gym
        if ($modules->isModuleAccessible($tenant, 'gym') && (! $user || $user->hasPermission('gym.view'))) {
            $metrics['gym'] = [
                'total_members' => GymMember::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->count(),
                'active_subscriptions' => GymSubscription::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->where('status', 'active')->count(),
                'frozen_subscriptions' => GymSubscription::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->where('status', 'frozen')->count(),
                'today_checkins' => GymCheckin::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->whereDate('checked_in_at', today())->count(),
            ];
        }

        // Fleet
        if ($modules->isModuleAccessible($tenant, 'fleet') && (! $user || $user->hasPermission('fleet.view'))) {
            $metrics['fleet'] = [
                'total_vehicles' => FleetVehicle::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->count(),
                'available' => FleetVehicle::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->where('status', 'available')->count(),
                'active_rentals' => FleetBooking::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->where('status', 'active')->count(),
                'total_billed' => (float) FleetBooking::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->sum('total_billed'),
            ];
        }

        // Garage
        if ($modules->isModuleAccessible($tenant, 'garage') && (! $user || $user->hasPermission('garage.view'))) {
            $metrics['garage'] = [
                'total_jobs' => GarageJobCard::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->count(),
                'in_progress' => GarageJobCard::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->where('status', 'in_progress')->count(),
                'completed' => GarageJobCard::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->where('status', 'completed')->count(),
            ];
        }

        // Agrovet
        if ($modules->isModuleAccessible($tenant, 'agrovet') && (! $user || $user->hasPermission('agrovet.view'))) {
            $metrics['agrovet'] = [
                'total_customers' => AgrovetCustomer::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->count(),
                'outstanding_credit' => (float) AgrovetCustomer::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->sum('credit_balance'),
                'total_sales' => (float) AgrovetSale::where('tenant_id', $tenant->id)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))->sum('total_amount'),
            ];
        }

        return $metrics;
    }

    /**
     * Generate safe, sanitized CSV content for any requested export type.
     */
    public function exportData(Tenant $tenant, string $type, ?string $fromDate = null, ?string $toDate = null, ?int $shopId = null): string
    {
        $rows = [];
        $modules = $this->getModuleService();

        switch ($type) {
            case 'sales':
                $query = Sale::query()
                    ->where('tenant_id', $tenant->id)
                    ->when($fromDate, fn ($q) => $q->whereDate('created_at', '>=', $fromDate))
                    ->when($toDate, fn ($q) => $q->whereDate('created_at', '<=', $toDate))
                    ->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
                    ->with(['shop', 'register', 'user', 'payments'])
                    ->orderByDesc('created_at');

                $rows[] = ['Sale ID', 'Sale Number', 'Date & Time', 'Shop', 'Register', 'Cashier', 'Subtotal (KES)', 'Tax (KES)', 'Discount (KES)', 'Total Amount (KES)', 'Payment Methods', 'Status'];

                foreach ($query->get() as $s) {
                    $paymentMethods = $s->payments->pluck('payment_method')->map(fn ($m) => ucfirst($m))->join(', ');
                    $rows[] = [
                        $s->id,
                        $this->sanitizeCsvValue($s->sale_number),
                        $s->created_at?->format('Y-m-d H:i:s'),
                        $this->sanitizeCsvValue($s->shop?->name),
                        $this->sanitizeCsvValue($s->register?->name ?? 'Default'),
                        $this->sanitizeCsvValue($s->user?->name),
                        number_format($s->subtotal, 2, '.', ''),
                        number_format($s->tax_total, 2, '.', ''),
                        number_format($s->discount_total, 2, '.', ''),
                        number_format($s->grand_total, 2, '.', ''),
                        $this->sanitizeCsvValue($paymentMethods),
                        $s->status,
                    ];
                }
                break;

            case 'products':
                $query = Product::query()
                    ->where('tenant_id', $tenant->id)
                    ->with('category')
                    ->orderBy('name');

                $rows[] = ['Product ID', 'SKU', 'Barcode', 'Name', 'Category', 'Base Unit', 'Cost Price (KES)', 'Selling Price (KES)', 'Is Active'];

                foreach ($query->get() as $p) {
                    $rows[] = [
                        $p->id,
                        $this->sanitizeCsvValue($p->sku ?? '—'),
                        $this->sanitizeCsvValue($p->barcode ?? '—'),
                        $this->sanitizeCsvValue($p->name),
                        $this->sanitizeCsvValue($p->category?->name ?? 'Uncategorized'),
                        $this->sanitizeCsvValue($p->unit ?? 'piece'),
                        number_format($p->cost_price ?? 0, 2, '.', ''),
                        number_format($p->selling_price ?? 0, 2, '.', ''),
                        $p->is_active ? 'Active' : 'Inactive',
                    ];
                }
                break;

            case 'shifts':
                $query = CashierShift::query()
                    ->where('tenant_id', $tenant->id)
                    ->when($fromDate, fn ($q) => $q->whereDate('opened_at', '>=', $fromDate))
                    ->when($toDate, fn ($q) => $q->whereDate('opened_at', '<=', $toDate))
                    ->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
                    ->with(['user', 'shop'])
                    ->orderByDesc('opened_at');

                $rows[] = ['Shift #', 'Cashier', 'Shop', 'Status', 'Opened At', 'Closed At', 'Opening Float (KES)', 'Cash Sales (KES)', 'M-Pesa Sales (KES)', 'Card Sales (KES)', 'Bank Payments (KES)', 'Expected Cash (KES)', 'Actual Cash (KES)', 'Variance (KES)'];

                foreach ($query->get() as $sh) {
                    $rows[] = [
                        $this->sanitizeCsvValue($sh->shift_number),
                        $this->sanitizeCsvValue($sh->user?->name),
                        $this->sanitizeCsvValue($sh->shop?->name),
                        ucfirst($sh->status),
                        $sh->opened_at?->format('Y-m-d H:i:s'),
                        $sh->closed_at?->format('Y-m-d H:i:s') ?? 'Still Open',
                        number_format($sh->opening_float, 2, '.', ''),
                        number_format($sh->cash_sales, 2, '.', ''),
                        number_format($sh->mpesa_sales, 2, '.', ''),
                        number_format($sh->card_sales, 2, '.', ''),
                        number_format($sh->bank_sales, 2, '.', ''),
                        number_format($sh->expected_cash, 2, '.', ''),
                        number_format($sh->actual_cash ?? 0, 2, '.', ''),
                        number_format($sh->variance ?? 0, 2, '.', ''),
                    ];
                }
                break;

            case 'inventory':
                $query = InventoryStock::query()
                    ->where('tenant_id', $tenant->id)
                    ->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
                    ->with(['product', 'shop'])
                    ->orderBy('product_id');

                $rows[] = ['Product ID', 'SKU', 'Product Name', 'Shop Location', 'Quantity On Hand', 'Reorder Level', 'Selling Price (KES)', 'Total Valuation (KES)', 'Status'];

                foreach ($query->get() as $inv) {
                    $product = $inv->product;
                    $valuation = ($inv->quantity ?? 0) * ($product?->selling_price ?? 0);
                    $status = ($inv->quantity <= ($inv->reorder_level ?? 0)) ? 'Low Stock' : 'Adequate';

                    $rows[] = [
                        $inv->product_id,
                        $this->sanitizeCsvValue($product?->sku ?? '—'),
                        $this->sanitizeCsvValue($product?->name ?? 'Unknown'),
                        $this->sanitizeCsvValue($inv->shop?->name ?? 'Main'),
                        $inv->quantity,
                        $inv->reorder_level ?? 0,
                        number_format($product?->selling_price ?? 0, 2, '.', ''),
                        number_format($valuation, 2, '.', ''),
                        $status,
                    ];
                }
                break;

            case 'parcels':
                abort_unless($modules->isModuleAccessible($tenant, 'parcel-delivery'), 403, 'Unauthorized export for your industry.');
                $query = Parcel::query()
                    ->where('tenant_id', $tenant->id)
                    ->when($fromDate, fn ($q) => $q->whereDate('created_at', '>=', $fromDate))
                    ->when($toDate, fn ($q) => $q->whereDate('created_at', '<=', $toDate))
                    ->with(['originOffice', 'destinationOffice'])
                    ->orderByDesc('created_at');

                $rows[] = ['Tracking Number', 'Origin Office', 'Destination Office', 'Sender Name', 'Sender Phone', 'Recipient Name', 'Recipient Phone', 'Weight (KG)', 'Service Level', 'Fee (KES)', 'Status', 'Date Received'];

                foreach ($query->get() as $pr) {
                    $rows[] = [
                        $this->sanitizeCsvValue($pr->tracking_number),
                        $this->sanitizeCsvValue($pr->originOffice?->name),
                        $this->sanitizeCsvValue($pr->destinationOffice?->name),
                        $this->sanitizeCsvValue($pr->sender_name),
                        $this->sanitizeCsvValue($pr->sender_phone),
                        $this->sanitizeCsvValue($pr->recipient_name),
                        $this->sanitizeCsvValue($pr->recipient_phone),
                        $pr->weight_kg ?? '—',
                        ucfirst($pr->service_level),
                        number_format($pr->fee, 2, '.', ''),
                        ucfirst($pr->status),
                        $pr->created_at?->format('Y-m-d H:i:s'),
                    ];
                }
                break;

            case 'gym':
                abort_unless($modules->isModuleAccessible($tenant, 'gym'), 403, 'Unauthorized export for your industry.');
                $query = GymSubscription::query()
                    ->where('tenant_id', $tenant->id)
                    ->with(['member', 'plan'])
                    ->orderByDesc('created_at');

                $rows[] = ['Member Name', 'Phone', 'Membership Plan', 'Start Date', 'End Date', 'Status', 'Session Credits Remaining'];

                foreach ($query->get() as $gs) {
                    $rows[] = [
                        $this->sanitizeCsvValue($gs->member?->name),
                        $this->sanitizeCsvValue($gs->member?->phone),
                        $this->sanitizeCsvValue($gs->plan?->name),
                        $gs->start_date,
                        $gs->end_date,
                        ucfirst($gs->status),
                        $gs->session_credits_remaining ?? 'Unlimited',
                    ];
                }
                break;

            case 'fleet':
                abort_unless($modules->isModuleAccessible($tenant, 'fleet'), 403, 'Unauthorized export for your industry.');
                $query = FleetBooking::query()
                    ->where('tenant_id', $tenant->id)
                    ->with(['vehicle', 'customer'])
                    ->orderByDesc('pickup_at');

                $rows[] = ['Booking ID', 'Vehicle Plate', 'Make & Model', 'Customer Name', 'Phone', 'Pickup Date', 'Return Date', 'Rate Type', 'Agreed Rate (KES)', 'Deposit Amount (KES)', 'Deposit Paid', 'Total Billed (KES)', 'Status'];

                foreach ($query->get() as $fb) {
                    $rows[] = [
                        $fb->id,
                        $this->sanitizeCsvValue($fb->vehicle?->plate),
                        $this->sanitizeCsvValue(($fb->vehicle?->make ?? '').' '.($fb->vehicle?->model ?? '')),
                        $this->sanitizeCsvValue($fb->customer?->name),
                        $this->sanitizeCsvValue($fb->customer?->phone),
                        $fb->pickup_at,
                        $fb->return_at,
                        ucfirst($fb->rate_type),
                        number_format($fb->agreed_rate, 2, '.', ''),
                        number_format($fb->deposit_amount, 2, '.', ''),
                        $fb->deposit_paid ? 'Yes' : 'No',
                        number_format($fb->total_billed, 2, '.', ''),
                        ucfirst($fb->status),
                    ];
                }
                break;

            case 'garage':
                abort_unless($modules->isModuleAccessible($tenant, 'garage'), 403, 'Unauthorized export for your industry.');
                $query = GarageJobCard::query()
                    ->where('tenant_id', $tenant->id)
                    ->with(['vehicle', 'customer', 'estimate'])
                    ->orderByDesc('created_at');

                $rows[] = ['Job Number', 'Vehicle Plate', 'Customer Name', 'Status', 'Mileage In', 'Estimate Parts (KES)', 'Estimate Labour (KES)', 'Grand Total (KES)', 'Received At'];

                foreach ($query->get() as $gj) {
                    $rows[] = [
                        $this->sanitizeCsvValue($gj->job_number),
                        $this->sanitizeCsvValue($gj->vehicle?->plate),
                        $this->sanitizeCsvValue($gj->customer?->name),
                        ucfirst($gj->status),
                        $gj->mileage_in ?? '—',
                        number_format($gj->estimate?->total_parts ?? 0, 2, '.', ''),
                        number_format($gj->estimate?->total_labour ?? 0, 2, '.', ''),
                        number_format($gj->estimate?->grand_total ?? 0, 2, '.', ''),
                        $gj->created_at?->format('Y-m-d H:i:s'),
                    ];
                }
                break;
        }

        return $this->arrayToCsv($rows);
    }

    /**
     * Prevent CSV formula injection by prepending apostrophe if field starts with formula character.
     */
    public function sanitizeCsvValue(mixed $value): string
    {
        $str = (string) $value;
        if (strlen($str) > 0 && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"])) {
            return "'".$str;
        }

        return $str;
    }

    private function arrayToCsv(array $rows): string
    {
        $fp = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($fp, $row);
        }
        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);

        return $csv ?: '';
    }

    private function resolveStartDate(string $period): ?Carbon
    {
        return match ($period) {
            '7d' => now()->subDays(7),
            '30d' => now()->subDays(30),
            '90d' => now()->subDays(90),
            '12m' => now()->subMonths(12),
            default => now()->subDays(30),
        };
    }
}
