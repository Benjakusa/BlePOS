<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\TenantActivityLog;
use App\Models\User;
use App\Services\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class TenantActivityController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('users.manage'), 403);

        $period = $request->string('period', 'day')->value();
        abort_unless(in_array($period, ['day', 'month', 'year'], true), 422);
        [$dateField, $format] = match ($period) {
            'month' => ['date_month', 'Y-m'],
            'year' => ['date_year', 'Y'],
            default => ['date_day', 'Y-m-d'],
        };
        $input = $request->validate([$dateField => ['nullable', "date_format:{$format}"]]);
        $date = $input[$dateField] ?? now()->format($format);
        $anchor = CarbonImmutable::createFromFormat($format, $date);
        [$start, $end] = match ($period) {
            'month' => [$anchor->startOfMonth(), $anchor->endOfMonth()],
            'year' => [$anchor->startOfYear(), $anchor->endOfYear()],
            default => [$anchor->startOfDay(), $anchor->endOfDay()],
        };

        $activityCounts = TenantActivityLog::query()
            ->whereBetween('occurred_at', [$start, $end])
            ->select('user_id')
            ->selectRaw('COUNT(*) AS actions_count')
            ->groupBy('user_id')
            ->pluck('actions_count', 'user_id');

        $salesByEmployee = Sale::query()
            ->where('status', 'completed')
            ->whereBetween('created_at', [$start, $end])
            ->select('user_id')
            ->selectRaw('COUNT(*) AS sales_count')
            ->selectRaw('COALESCE(SUM(grand_total), 0) AS sales_total')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $employees = User::query()
            ->with('roles:id,name')
            ->where('tenant_id', $tenant->id)
            ->orderBy('name')
            ->get()
            ->map(function (User $employee) use ($activityCounts, $salesByEmployee): array {
                $sales = $salesByEmployee->get($employee->id);

                return [
                    'employee' => $employee,
                    'actions_count' => (int) $activityCounts->get($employee->id, 0),
                    'sales_count' => (int) ($sales?->sales_count ?? 0),
                    'sales_total' => (float) ($sales?->sales_total ?? 0),
                ];
            });

        $activity = TenantActivityLog::query()
            ->with('user:id,name,email')
            ->whereBetween('occurred_at', [$start, $end])
            ->orderByDesc('occurred_at')
            ->paginate(50)
            ->withQueryString();

        return view('tenant.activity.index', [
            'tenant' => $tenant,
            'period' => $period,
            'date' => $date,
            'startDate' => $start->toDateString(),
            'endDate' => $end->toDateString(),
            'rangeLabel' => match ($period) {
                'month' => $start->format('F Y'),
                'year' => $start->format('Y'),
                default => $start->format('j F Y'),
            },
            'employees' => $employees,
            'activity' => $activity,
            'totals' => [
                'actions' => $employees->sum('actions_count'),
                'sales_count' => $employees->sum('sales_count'),
                'sales_total' => $employees->sum('sales_total'),
            ],
        ]);
    }

    public function employee(Request $request, User $employee): View
    {
        $report = $this->employeeReport($request, $employee);

        return view('tenant.activity.employee', $report);
    }

    public function exportEmployee(Request $request, User $employee, string $format): Response
    {
        $report = $this->employeeReport($request, $employee, false);
        $filename = 'employee-'.$employee->id.'-'.$report['aspect'].'-'.$report['from'].'-to-'.$report['to'];

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($report): void {
                $output = fopen('php://output', 'wb');
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, ['Record type', 'Date and time', 'Reference', 'Status or action', 'Shop', 'Gross sales (KES)', 'Discount (KES)', 'Tax (KES)', 'Paid (KES)', 'Outstanding (KES)', 'Payment method', 'Details']);
                $summary = $report['summary'];
                $show = fn (string $aspect): bool => $report['aspect'] === 'overview' || $report['aspect'] === $aspect;
                fputcsv($output, $this->safeCsvRow(['Employee', '', $report['employee']->name, '', '', '', '', '', '', '', '', $report['employee']->email.' | '.$report['from'].' to '.$report['to']]));
                if ($show('sales')) {
                    fputcsv($output, ['Summary', '', 'Completed sales', $summary['completed_count'], '', $summary['gross_sales'], $summary['discounts'], $summary['tax'], $summary['collected'], $summary['outstanding'], '', '']);
                    fputcsv($output, ['Summary', '', 'Voided sales', $summary['voided_count'], '', $summary['voided_total'], '', '', '', '', '', '']);
                }
                if ($show('shifts')) {
                    fputcsv($output, ['Summary', '', 'Cashier shifts', $summary['shift_count'], '', '', '', '', '', '', '', 'Net recorded variance: '.$summary['shift_variance']]);
                }
                if ($show('payments')) {
                    foreach ($report['paymentMix'] as $payment) {
                        fputcsv($output, ['Payment summary', '', '', $payment->payment_count, '', '', '', '', $payment->amount, '', $payment->payment_method, '']);
                    }
                }
                if ($show('products')) {
                    foreach ($report['topProducts'] as $product) {
                        fputcsv($output, $this->safeCsvRow(['Product summary', '', $product->product_name, '', '', $product->sales_total, '', '', '', '', '', 'Quantity '.$product->quantity]));
                    }
                }
                if ($show('sales')) {
                    foreach ($report['sales'] as $sale) {
                        fputcsv($output, $this->safeCsvRow([
                            'Sale', $sale->created_at?->format('Y-m-d H:i:s'), $sale->sale_number, $sale->status,
                            $sale->shop?->name, $sale->grand_total, $sale->discount_total, $sale->tax_total,
                            $sale->paid_total, max(0, (float) $sale->grand_total - (float) $sale->paid_total),
                            $sale->payments->pluck('payment_method')->unique()->join(', '), $sale->notes,
                        ]));
                    }
                }
                if ($show('shifts')) {
                    foreach ($report['shifts'] as $shift) {
                        fputcsv($output, $this->safeCsvRow([
                            'Cashier shift', $shift->opened_at?->format('Y-m-d H:i:s'), $shift->id, $shift->status,
                            $shift->shop?->name, '', '', '', '', '', '',
                            'Opening float '.$shift->opening_float.'; cash sales '.$shift->cash_sales.'; M-Pesa '.$shift->mpesa_sales.'; card '.$shift->card_sales.'; variance '.($shift->variance ?? 'not closed'),
                        ]));
                    }
                }
                if ($show('activity')) {
                    foreach ($report['activityRows'] as $entry) {
                        fputcsv($output, $this->safeCsvRow([
                            'Activity', $entry->occurred_at?->format('Y-m-d H:i:s'), $entry->subject_id,
                            $entry->action, $entry->shop?->name, '', '', '', '', '', '',
                            $entry->subject_label ?? ($entry->route_name ?? ''),
                        ]));
                    }
                }
                fclose($output);
            }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $lines = $this->employeePdfLines($report);

        return response($this->makeSimplePdf($lines), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
        ]);
    }

    /** @return array<string, mixed> */
    private function employeeReport(Request $request, User $employee, bool $paginate = true): array
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless((int) $employee->tenant_id === (int) $tenant->id, 404);

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'shop_id' => ['nullable', 'integer'],
            'aspect' => ['nullable', 'in:overview,activity,sales,shifts,payments,products'],
        ]);
        $aspect = $filters['aspect'] ?? 'overview';
        $from = $filters['from'] ?? now()->startOfMonth()->toDateString();
        $to = $filters['to'] ?? now()->toDateString();
        $start = CarbonImmutable::createFromFormat('Y-m-d', $from)->startOfDay();
        $end = CarbonImmutable::createFromFormat('Y-m-d', $to)->endOfDay();
        abort_if($start->gt($end), 422, 'The start date must be on or before the end date.');

        $viewer = $request->user();
        $shopsQuery = Shop::query()->where('tenant_id', $tenant->id);
        if (! $viewer->hasPermission('shops.all.manage')) {
            $visibleShopIds = $viewer->shops()->where('shops.tenant_id', $tenant->id)->pluck('shops.id');
            $shopsQuery->whereIn('id', $visibleShopIds);
        }
        $shops = $shopsQuery->orderBy('name')->get(['id', 'name']);
        $shopIds = $shops->pluck('id');
        if (isset($filters['shop_id'])) {
            abort_unless($shopIds->contains((int) $filters['shop_id']), 404);
            $shopIds = collect([(int) $filters['shop_id']]);
        }

        $salesQuery = Sale::query()->withoutGlobalScope(ShopScope::class)
            ->with(['shop:id,name', 'payments:id,sale_id,payment_method,amount'])
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $employee->id)
            ->whereIn('shop_id', $shopIds)
            ->whereBetween('created_at', [$start, $end]);
        $completed = (clone $salesQuery)->where('status', 'completed');
        $summary = [
            'completed_count' => (clone $completed)->count(),
            'gross_sales' => (float) (clone $completed)->sum('grand_total'),
            'discounts' => (float) (clone $completed)->sum('discount_total'),
            'tax' => (float) (clone $completed)->sum('tax_total'),
            'collected' => (float) (clone $completed)->sum('paid_total'),
            'outstanding' => (float) (clone $completed)->selectRaw('COALESCE(SUM(CASE WHEN grand_total > paid_total THEN grand_total - paid_total ELSE 0 END), 0) AS balance')->value('balance'),
            'voided_count' => (clone $salesQuery)->where('status', 'voided')->count(),
            'voided_total' => (float) (clone $salesQuery)->where('status', 'voided')->sum('grand_total'),
        ];

        $paymentMix = SalePayment::query()
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.tenant_id', $tenant->id)
            ->where('sales.user_id', $employee->id)
            ->whereIn('sales.shop_id', $shopIds)
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$start, $end])
            ->selectRaw('sale_payments.payment_method, SUM(sale_payments.amount) AS amount, COUNT(*) AS payment_count')
            ->groupBy('sale_payments.payment_method')
            ->orderBy('sale_payments.payment_method')
            ->get();

        $topProducts = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.tenant_id', $tenant->id)
            ->where('sales.user_id', $employee->id)
            ->whereIn('sales.shop_id', $shopIds)
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$start, $end])
            ->selectRaw('sale_items.product_name, SUM(sale_items.quantity) AS quantity, SUM(sale_items.total_price) AS sales_total')
            ->groupBy('sale_items.product_name')
            ->orderByDesc('sales_total')->limit(10)->get();

        $activityQuery = TenantActivityLog::query()->withoutGlobalScope(ShopScope::class)
            ->with(['user:id,name,email', 'shop:id,name'])
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $employee->id)
            ->where(function (Builder $query) use ($shopIds): void {
                $query->whereIn('shop_id', $shopIds)->orWhereNull('shop_id');
            })
            ->whereBetween('occurred_at', [$start, $end]);
        $activityCount = (clone $activityQuery)->count();
        $activityRows = $paginate ? collect() : (clone $activityQuery)->orderByDesc('occurred_at')->get();
        $activity = $paginate
            ? (clone $activityQuery)->orderByDesc('occurred_at')->paginate(25)->withQueryString()
            : $activityRows;

        $shiftQuery = CashierShift::query()->withoutGlobalScope(ShopScope::class)
            ->with('shop:id,name')
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $employee->id)
            ->whereIn('shop_id', $shopIds)
            ->whereBetween('opened_at', [$start, $end]);
        $shifts = (clone $shiftQuery)->orderByDesc('opened_at')->get();
        $summary['shift_count'] = $shifts->count();
        $summary['shift_variance'] = (float) $shifts->whereNotNull('variance')->sum('variance');
        $sales = $paginate
            ? (clone $salesQuery)->orderByDesc('created_at')->paginate(25, ['*'], 'sales_page')->withQueryString()
            : (clone $salesQuery)->orderByDesc('created_at')->get();

        return [
            'tenant' => $tenant,
            'employee' => $employee->loadMissing('roles:id,name'),
            'from' => $from,
            'to' => $to,
            'aspect' => $aspect,
            'shops' => $shops,
            'selectedShopId' => $filters['shop_id'] ?? '',
            'summary' => $summary,
            'paymentMix' => $paymentMix,
            'topProducts' => $topProducts,
            'activity' => $activity,
            'activityRows' => $activityRows,
            'activityCount' => $activityCount,
            'shifts' => $shifts,
            'sales' => $sales,
        ];
    }

    /** @param array<int, mixed> $values
     * @return array<int, mixed>
     */
    private function safeCsvRow(array $values): array
    {
        return array_map(static function (mixed $value): mixed {
            if (! is_string($value)) {
                return $value;
            }

            return preg_match('/^[\s]*[=+@\-]/', $value) ? "'".$value : $value;
        }, $values);
    }

    /** @param array<string, mixed> $report
     * @return array<int, string>
     */
    private function employeePdfLines(array $report): array
    {
        $employee = $report['employee'];
        $summary = $report['summary'];
        $show = fn (string $aspect): bool => $report['aspect'] === 'overview' || $report['aspect'] === $aspect;
        $lines = [
            'EMPLOYEE STAFF ANALYSIS REPORT',
            'Business: '.$report['tenant']->name,
            'Employee: '.$employee->name.' | '.$employee->email,
            'Roles: '.$employee->roles->pluck('name')->join(', '),
            'Period: '.$report['from'].' to '.$report['to'],
        ];
        if ($show('sales')) {
            array_push($lines, '', 'SALES SUMMARY (KES)', 'Completed sales: '.$summary['completed_count'].' | Gross: '.number_format($summary['gross_sales'], 2), 'Collected: '.number_format($summary['collected'], 2).' | Outstanding: '.number_format($summary['outstanding'], 2), 'Discounts: '.number_format($summary['discounts'], 2).' | Tax: '.number_format($summary['tax'], 2), 'Voided sales: '.$summary['voided_count'].' | Voided value: '.number_format($summary['voided_total'], 2), '', 'SALES');
            foreach ($report['sales'] as $sale) {
                $lines[] = $sale->created_at?->format('Y-m-d H:i').' | '.$sale->sale_number.' | '.$sale->status.' | KES '.number_format((float) $sale->grand_total, 2).' | Paid '.number_format((float) $sale->paid_total, 2);
            }
        }
        if ($show('payments')) {
            $lines[] = '';
            $lines[] = 'PAYMENTS BY METHOD';
            foreach ($report['paymentMix'] as $payment) {
                $lines[] = $payment->payment_method.': KES '.number_format((float) $payment->amount, 2).' ('.$payment->payment_count.' payments)';
            }
        }
        if ($show('products')) {
            $lines[] = '';
            $lines[] = 'TOP PRODUCTS';
            foreach ($report['topProducts'] as $product) {
                $lines[] = $product->product_name.' | Qty '.number_format((float) $product->quantity, 2).' | KES '.number_format((float) $product->sales_total, 2);
            }
        }
        if ($show('shifts')) {
            array_push($lines, '', 'CASHIER SHIFTS', 'Shift count: '.$summary['shift_count'].' | Recorded cash variance: '.number_format($summary['shift_variance'], 2));
            foreach ($report['shifts'] as $shift) {
                $lines[] = $shift->opened_at?->format('Y-m-d H:i').' | '.$shift->shop?->name.' | '.$shift->status.' | cash '.number_format((float) $shift->cash_sales, 2).' | variance '.($shift->variance === null ? 'open' : number_format((float) $shift->variance, 2));
            }
        }
        if ($show('activity')) {
            $lines[] = '';
            $lines[] = 'RECORDED ACTIVITY';
            foreach ($report['activityRows'] as $entry) {
                $lines[] = $entry->occurred_at?->format('Y-m-d H:i').' | '.$entry->action.' | '.$entry->subject_label;
            }
        }

        return $lines;
    }

    /** @param array<int, string> $lines */
    private function makeSimplePdf(array $lines): string
    {
        $pages = array_chunk($lines, 54);
        if ($pages === []) {
            $pages = [['No report data.']];
        }
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $kids = [];
        foreach ($pages as $index => $pageLines) {
            $pageObject = 4 + ($index * 2);
            $streamObject = $pageObject + 1;
            $kids[] = $pageObject.' 0 R';
            $stream = "BT\n/F1 9 Tf\n45 795 Td\n13 TL\n";
            foreach ($pageLines as $line) {
                $text = function_exists('iconv') ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $line) : $line;
                $text = substr(preg_replace('/[^\x20-\x7E]/', '?', (string) $text), 0, 105);
                $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
                $stream .= '('.$text.") Tj\nT*\n";
            }
            $stream .= 'ET';
            $objects[$pageObject] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$streamObject.' 0 R >>';
            $objects[$streamObject] = '<< /Length '.strlen($stream).">>\nstream\n".$stream."\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($pages).' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 ".$size."\n0000000000 65535 f \n";
        for ($id = 1; $id < $size; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }
        $pdf .= 'trailer << /Size '.$size." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";

        return $pdf;
    }
}
