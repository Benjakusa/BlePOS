@extends('tenant.layout')

@section('title', 'Sales & Print Job History')

@section('content')
<div class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; flex-wrap: wrap; gap: 16px;">
        <div>
            <h2 class="section-title" style="font-size: 18px;">Sales &amp; Print Job History</h2>
            <p class="muted" style="margin-top: 2px;">Search POS sales and printing work orders from one dashboard.</p>
        </div>
        @if(auth()->user()?->hasPermission('pos.sale.create'))<div>
            <a href="{{ route('tenant.pos.checkout') }}" class="btn btn-primary" aria-label="New POS Sale">
                <i class="bi bi-cart-plus"></i>
                <span>New POS Sale</span>
            </a>
        </div>@endif
    </div>

    <form action="{{ route('tenant.pos.sales') }}" method="GET" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: end; margin-bottom: 24px;">
        <div style="min-width: 220px; flex: 1 1 220px;">
            <x-input name="search" label="Search sales and print jobs" :value="request('search')" placeholder="Receipt, job number, client, staff" />
        </div>
        <div style="min-width: 160px;">
            <x-input type="select" name="shop_id" label="Shop" :selected="request('shop_id')">
                <option value="">All Shops</option>
                @foreach($shops as $shop)<option value="{{ $shop->id }}" @selected((string) request('shop_id') === (string) $shop->id)>{{ $shop->name }}</option>@endforeach
            </x-input>
        </div>
        <div style="min-width: 160px;">
            <x-input type="select" name="status" label="Status" :selected="request('status')">
                <option value="">All Statuses</option>
                <option value="completed" @selected(request('status') === 'completed')>Completed (POS &amp; Print)</option>
                @foreach(['held', 'payment_pending', 'pending_payment', 'voided'] as $status)<option value="{{ $status }}" @selected(request('status') === $status)>POS: {{ ucwords(str_replace('_', ' ', $status)) }}</option>@endforeach
                @foreach(\App\Models\PrintJob::STATUSES as $status)
                    @if($status !== 'completed')<option value="{{ $status }}" @selected(request('status') === $status)>Print: {{ ucwords(str_replace('_', ' ', $status)) }}</option>@endif
                @endforeach
            </x-input>
        </div>
        <div style="min-width: 160px;">
            <x-input type="date" name="date_from" label="From Date" :value="request('date_from')" />
        </div>
        <div style="min-width: 160px;">
            <x-input type="date" name="date_to" label="To Date" :value="request('date_to')" />
        </div>
        <button type="submit" class="btn btn-secondary">
            <i class="bi bi-funnel"></i>
            <span>Filter</span>
        </button>
        @if(request()->hasAny(['search', 'shop_id', 'status', 'date_from', 'date_to']))
            <a href="{{ route('tenant.pos.sales') }}" class="btn btn-ghost" aria-label="Reset filters">
                <i class="bi bi-x-circle"></i>
                <span>Reset</span>
            </a>
        @endif
    </form>

    @if($canViewSales)
    <h3 style="font-size:16px;margin:0 0 12px;">POS Sales ({{ $sales->total() }})</h3>
    <div class="table-container">
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Sale #</th>
                        <th>Date / Time</th>
                        <th>Register</th>
                        <th>Cashier</th>
                        <th style="text-align: right;">Grand Total</th>
                        <th>Status</th>
                        <th style="text-align: right;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($sales as $sale)
                        <tr>
                            <td title="{{ $sale->sale_number }}">
                                <strong>{{ $sale->sale_number }}</strong>
                            </td>
                            <td title="{{ $sale->created_at->format('Y-m-d H:i') }}" class="muted">
                                {{ $sale->created_at->format('Y-m-d H:i') }}
                            </td>
                            <td title="{{ $sale->register?->name ?? 'Default' }}">
                                {{ $sale->register?->name ?? 'Default' }}
                            </td>
                            <td title="{{ $sale->user?->name ?? 'Staff' }}">
                                {{ $sale->user?->name ?? 'Staff' }}
                            </td>
                            <td style="text-align: right; font-weight: 600;" class="{{ $sale->status === 'voided' ? 'text-red' : 'text-green' }}" title="KES {{ number_format((float) $sale->grand_total, 2) }}">
                                KES {{ number_format((float) $sale->grand_total, 2) }}
                            </td>
                            <td>
                                @if($sale->status === 'completed')
                                    <span class="badge badge-success">
                                        <i class="bi bi-check-circle"></i>
                                        Completed
                                    </span>
                                @elseif($sale->status === 'voided')
                                    <span class="badge badge-danger">
                                        <i class="bi bi-x-circle"></i>
                                        Voided
                                    </span>
                                @else
                                    <span class="badge badge-warning">
                                        <i class="bi bi-clock"></i>
                                        {{ ucfirst($sale->status) }}
                                    </span>
                                @endif
                            </td>
                            <td style="text-align: right;">
                                <div class="table-actions" style="justify-content: flex-end;">
                                    <a href="{{ route('tenant.pos.receipt', $sale) }}" class="btn-ghost" target="_blank" data-tooltip="Print Receipt" aria-label="Print Receipt">
                                        <i class="bi bi-receipt"></i>
                                    </a>
                                    @if($sale->status === 'completed' && auth()->user()?->hasPermission('pos.sale.void'))
                                        <form action="{{ route('tenant.pos.void', $sale) }}" method="POST" onsubmit="return prompt('Enter void reason:') ? true : false" style="margin: 0;">
                                            @csrf
                                            <input type="hidden" name="void_reason" value="Void requested by supervisor">
                                            <button type="submit" class="btn-ghost danger" data-tooltip="Void Sale" aria-label="Void Sale">
                                                <i class="bi bi-slash-circle"></i>
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" style="text-align: center; padding: 32px;" class="muted">
                                <i class="bi bi-receipt" style="font-size: 20px; display: block; margin-bottom: 8px;"></i>
                                No sales recorded yet.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div style="margin-top: 20px;">
        {{ $sales->links() }}
    </div>
    @endif

    @if($canViewPrintJobs)
    <section style="margin-top:28px;">
        <h3 style="font-size:16px;margin:0 0 12px;">Print Jobs ({{ $printJobs->total() }})</h3>
        <div class="table-container"><div class="table-scroll"><table>
            <thead><tr><th>Job #</th><th>Created</th><th>Shop</th><th>Client / Job</th><th>Stage</th><th>Status</th><th style="text-align:right;">Quoted</th><th style="text-align:right;">Paid</th><th style="text-align:right;">Balance</th><th>Handled by</th><th></th></tr></thead>
            <tbody>
                @forelse($printJobs as $job)
                    <tr>
                        <td><strong>{{ $job->job_number }}</strong></td>
                        <td>{{ $job->created_at?->format('Y-m-d H:i') ?? '—' }}</td>
                        <td>{{ $job->shop?->name ?? '—' }}</td>
                        <td>{{ $job->client?->name ?? $job->customer_name }}<br><span class="muted">{{ $job->title }}</span></td>
                        <td>{{ $job->current_production_stage ? ucwords(str_replace('_', ' ', $job->current_production_stage)) : '—' }}</td>
                        <td><span class="badge">{{ ucwords(str_replace('_', ' ', $job->status)) }}</span></td>
                        <td style="text-align:right;">KES {{ number_format($job->quoted_total / 100, 2) }}</td>
                        <td style="text-align:right;">KES {{ number_format(($job->deposit_paid + $job->final_paid) / 100, 2) }}</td>
                        <td style="text-align:right;">KES {{ number_format($job->balance_due / 100, 2) }}</td>
                        <td>{{ $job->statusHistory->last()?->changer?->name ?? '—' }}</td>
                        <td><a href="{{ route('tenant.printing.jobs.show', $job) }}" class="btn btn-secondary btn-sm">View Job</a></td>
                    </tr>
                @empty
                    <tr><td colspan="11" style="text-align:center;padding:24px;" class="muted">No print jobs match these filters.</td></tr>
                @endforelse
            </tbody>
        </table></div></div>
        <div style="margin-top:20px;">{{ $printJobs->links() }}</div>
    </section>
    @endif
</div>
@endsection
