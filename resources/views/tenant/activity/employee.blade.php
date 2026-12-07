@extends('tenant.layout')

@section('title', 'Employee Performance')

@section('content')
@php $showAspect = fn (string $name): bool => $aspect === 'overview' || $aspect === $name; @endphp
<div class="page-header" style="display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap;margin-bottom:20px;">
    <div>
        <a href="{{ route('tenant.activity.index', ['period' => 'day']) }}" class="muted" style="font-size:13px;text-decoration:none;">&larr; Employee Activity</a>
        <h1 class="page-title" style="margin-top:6px;">{{ $employee->name }}</h1>
        <p class="muted" style="margin-top:4px;">{{ $employee->email }} · {{ $employee->roles->pluck('name')->join(', ') ?: 'No assigned role' }}</p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a class="btn btn-secondary" href="{{ route('tenant.activity.employee.export', array_filter(['employee' => $employee->id, 'format' => 'csv', 'from' => $from, 'to' => $to, 'shop_id' => $selectedShopId, 'aspect' => $aspect])) }}">Export CSV</a>
        <a class="btn btn-primary" href="{{ route('tenant.activity.employee.export', array_filter(['employee' => $employee->id, 'format' => 'pdf', 'from' => $from, 'to' => $to, 'shop_id' => $selectedShopId, 'aspect' => $aspect])) }}">Export PDF</a>
    </div>
</div>

<form method="GET" action="{{ route('tenant.activity.employee', $employee) }}" class="card" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;margin-bottom:18px;">
    <x-input type="date" name="from" label="From" :value="$from" />
    <x-input type="date" name="to" label="To" :value="$to" />
    <x-input type="select" name="aspect" label="Analysis area">
        <option value="overview" @selected($aspect === 'overview')>All aspects</option>
        <option value="activity" @selected($aspect === 'activity')>Activity</option>
        <option value="sales" @selected($aspect === 'sales')>Sales</option>
        <option value="shifts" @selected($aspect === 'shifts')>Cash shifts</option>
        <option value="payments" @selected($aspect === 'payments')>Payments</option>
        <option value="products" @selected($aspect === 'products')>Products sold</option>
    </x-input>
    <x-input type="select" name="shop_id" label="Shop">
        <option value="">All accessible shops</option>
        @foreach($shops as $shop)
            <option value="{{ $shop->id }}" @selected((string) $selectedShopId === (string) $shop->id)>{{ $shop->name }}</option>
        @endforeach
    </x-input>
    <button type="submit" class="btn">Analyze</button>
</form>

<p class="muted" style="margin:0 0 12px;">Report period: {{ \Illuminate\Support\Carbon::parse($from)->format('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($to)->format('d M Y') }} · Analysis: {{ \Illuminate\Support\Str::headline($aspect) }}.@if($showAspect('sales')) Sales totals include completed sales only; voided sales are shown separately.@endif</p>

<div class="grid-cards" style="margin-bottom:18px;">
    @if($showAspect('sales'))
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Completed sales</div><div class="stat-value">{{ number_format($summary['completed_count']) }}</div></div></div>
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Gross sales</div><div class="stat-value">KES {{ number_format($summary['gross_sales'], 2) }}</div></div></div>
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Collected</div><div class="stat-value">KES {{ number_format($summary['collected'], 2) }}</div></div></div>
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Outstanding</div><div class="stat-value">KES {{ number_format($summary['outstanding'], 2) }}</div></div></div>
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Discounts</div><div class="stat-value">KES {{ number_format($summary['discounts'], 2) }}</div></div></div>
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Tax collected</div><div class="stat-value">KES {{ number_format($summary['tax'], 2) }}</div></div></div>
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Voided sales</div><div class="stat-value">{{ number_format($summary['voided_count']) }} · KES {{ number_format($summary['voided_total'], 2) }}</div></div></div>
    @endif
    @if($showAspect('activity'))
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Recorded actions</div><div class="stat-value">{{ number_format($activityCount) }}</div></div></div>
    @endif
    @if($showAspect('shifts'))
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Cashier shifts</div><div class="stat-value">{{ number_format($summary['shift_count']) }}</div></div></div>
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Recorded cash variance</div><div class="stat-value">KES {{ number_format($summary['shift_variance'], 2) }}</div></div></div>
    @endif
    @if($showAspect('payments'))
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Payment methods recorded</div><div class="stat-value">{{ number_format($paymentMix->sum('payment_count')) }}</div></div></div>
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Collected through payments</div><div class="stat-value">KES {{ number_format((float) $paymentMix->sum('amount'), 2) }}</div></div></div>
    @endif
    @if($showAspect('products'))
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Top products listed</div><div class="stat-value">{{ number_format($topProducts->count()) }}</div></div></div>
        <div class="stat-card"><div class="stat-body"><div class="stat-label">Units in top products</div><div class="stat-value">{{ number_format((float) $topProducts->sum('quantity'), 2) }}</div></div></div>
    @endif
</div>

@if($showAspect('payments') || $showAspect('products'))
<div class="grid-cards" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));margin-bottom:18px;">
    @if($showAspect('payments'))
    <div class="card">
        <h2 style="margin-bottom:12px;">Payments by method</h2>
        <div class="table-container"><table>
            <thead><tr><th>Method</th><th class="right">Payments</th><th class="right">Collected</th></tr></thead>
            <tbody>
            @forelse($paymentMix as $payment)
                <tr><td>{{ \Illuminate\Support\Str::headline($payment->payment_method) }}</td><td class="right">{{ number_format($payment->payment_count) }}</td><td class="right">KES {{ number_format((float) $payment->amount, 2) }}</td></tr>
            @empty
                <tr><td colspan="3" class="muted">No completed-sale payments in this period.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
    @endif
    @if($showAspect('products'))
    <div class="card">
        <h2 style="margin-bottom:12px;">Top products sold</h2>
        <div class="table-container"><table>
            <thead><tr><th>Product</th><th class="right">Quantity</th><th class="right">Sales</th></tr></thead>
            <tbody>
            @forelse($topProducts as $product)
                <tr><td>{{ $product->product_name }}</td><td class="right">{{ number_format((float) $product->quantity, 2) }}</td><td class="right">KES {{ number_format((float) $product->sales_total, 2) }}</td></tr>
            @empty
                <tr><td colspan="3" class="muted">No product sales in this period.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
    @endif
</div>
@endif

@if($showAspect('sales'))
<div class="card" style="margin-bottom:18px;">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:12px;">
        <h2>Sales</h2><span class="muted">{{ $sales->total() }} records</span>
    </div>
    <div class="table-container"><table>
        <thead><tr><th>Date</th><th>Sale</th><th>Shop</th><th>Status</th><th class="right">Discount</th><th class="right">Tax</th><th class="right">Total</th><th class="right">Paid</th></tr></thead>
        <tbody>
        @forelse($sales as $sale)
            <tr><td>{{ $sale->created_at?->format('d M Y H:i') }}</td><td>{{ $sale->sale_number }}</td><td>{{ $sale->shop?->name ?? '—' }}</td><td>{{ \Illuminate\Support\Str::headline($sale->status) }}</td><td class="right">KES {{ number_format((float) $sale->discount_total, 2) }}</td><td class="right">KES {{ number_format((float) $sale->tax_total, 2) }}</td><td class="right">KES {{ number_format((float) $sale->grand_total, 2) }}</td><td class="right">KES {{ number_format((float) $sale->paid_total, 2) }}</td></tr>
        @empty
            <tr><td colspan="8" class="muted">No sales for this employee in this period.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    <div style="margin-top:14px;">{{ $sales->links() }}</div>
</div>
@endif

@if($showAspect('shifts') || $showAspect('activity'))
<div class="grid-cards" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));">
    @if($showAspect('shifts'))
    <div class="card">
        <h2 style="margin-bottom:12px;">Cashier shifts</h2>
        <div class="table-container"><table>
            <thead><tr><th>Opened</th><th>Shop</th><th>Status</th><th class="right">Cash sales</th><th class="right">Variance</th></tr></thead>
            <tbody>
            @forelse($shifts as $shift)
                <tr><td>{{ $shift->opened_at?->format('d M Y H:i') }}</td><td>{{ $shift->shop?->name ?? '—' }}</td><td>{{ \Illuminate\Support\Str::headline($shift->status) }}</td><td class="right">KES {{ number_format((float) $shift->cash_sales, 2) }}</td><td class="right">{{ $shift->variance === null ? 'Open' : 'KES '.number_format((float) $shift->variance, 2) }}</td></tr>
            @empty
                <tr><td colspan="5" class="muted">No cashier shifts in this period.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
    @endif
    @if($showAspect('activity'))
    <div class="card">
        <h2 style="margin-bottom:12px;">Activity history</h2>
        <div class="table-container"><table>
            <thead><tr><th>When</th><th>Action</th><th>Record</th><th>Shop</th></tr></thead>
            <tbody>
            @forelse($activity as $entry)
                <tr><td>{{ $entry->occurred_at->format('d M Y H:i:s') }}</td><td>{{ $entry->action }}</td><td>{{ $entry->subject_label ?? ($entry->route_name ?? '—') }}</td><td>{{ $entry->shop?->name ?? '—' }}</td></tr>
            @empty
                <tr><td colspan="4" class="muted">No activity was logged for this employee in this period.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <div style="margin-top:14px;">{{ $activity->links() }}</div>
    </div>
    @endif
</div>
@endif

<p class="muted" style="margin-top:14px;">Activity history includes actions recorded by the system. It is not a complete record of activity before logging was enabled.</p>
@endsection
