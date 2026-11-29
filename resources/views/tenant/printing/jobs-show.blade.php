@extends('tenant.layout')
@section('title', $job->job_number ?? 'Work Order')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">{{ $job->job_number ?? '#'.$job->id }} — {{ $job->title }}</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">
            Client: <strong>{{ $job->client?->name ?? $job->customer_name }}</strong> ({{ $job->client?->phone ?? $job->customer_phone }})
            &middot; Status: <span class="badge">{{ ucwords(str_replace('_', ' ', $job->status)) }}</span>
            @if($job->rush)<span class="badge badge-danger">RUSH</span>@endif
        </p>
    </div>
    <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">All Jobs</a>
</div>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif
@if($errors->any())
    <div class="alert alert-danger">
        <ul style="margin: 0; padding-left: 18px;">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif

<div style="display: flex; flex-wrap: wrap; gap: 16px; margin-bottom: 20px;">
    <div class="card" style="flex: 1 1 200px;">
        <div class="stat-label">Quoted Total</div>
        <div class="stat-value">KES {{ number_format($job->quoted_total / 100, 2) }}</div>
    </div>
    <div class="card" style="flex: 1 1 200px;">
        <div class="stat-label">Deposit Required / Paid</div>
        <div class="stat-value">KES {{ number_format($job->deposit_paid / 100, 2) }} / {{ number_format($job->deposit_required / 100, 2) }}</div>
    </div>
    <div class="card" style="flex: 1 1 200px;">
        <div class="stat-label">Balance Due</div>
        <div class="stat-value">KES {{ number_format($job->balance_due / 100, 2) }}</div>
    </div>
    <div class="card" style="flex: 1 1 200px;">
        <div class="stat-label">eTIMS Fiscal Status</div>
        <div class="stat-value" style="font-size: 16px;">{{ strtoupper($job->fiscal_status ?? 'not_required') }}</div>
        @if($job->fiscal_invoice_number)
            <div style="font-size: 12px; color: var(--clr-muted);">{{ $job->fiscal_invoice_number }}</div>
        @endif
    </div>
</div>

{{-- Lifecycle Actions --}}
<div class="card" style="margin-bottom: 20px; display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
    @if($job->status === 'quoted')
        <form method="POST" action="{{ route('tenant.printing.jobs.approve', $job) }}" style="display: flex; gap: 8px; align-items: flex-end;">
            @csrf
            <x-input type="number" name="deposit_required_kes" label="Deposit Required (KES)" step="0.01" value="{{ round(($job->quoted_total * 0.5) / 100, 2) }}" required />
            <button type="submit" class="btn btn-primary">Approve Quote</button>
        </form>
    @endif
    @if(in_array($job->status, ['approved', 'rework']))
        <form method="POST" action="{{ route('tenant.printing.jobs.start', $job) }}">
            @csrf
            <button type="submit" class="btn btn-primary">Start Production</button>
        </form>
    @endif
    @if($job->status === 'in_production')
        <form method="POST" action="{{ route('tenant.printing.jobs.finishing', $job) }}">
            @csrf
            <button type="submit" class="btn btn-primary">Move to Finishing</button>
        </form>
    @endif
    @if($job->status === 'finishing')
        <form method="POST" action="{{ route('tenant.printing.jobs.ready', $job) }}" style="display: flex; gap: 8px; align-items: flex-end;">
            @csrf
            <input type="hidden" name="qc_passed" value="1">
            <x-input type="text" name="qc_note" label="QC Pass Note" value="QC passed" />
            <button type="submit" class="btn btn-primary">Mark Ready for Pickup</button>
        </form>
    @endif
    @if($job->status === 'ready_for_pickup')
        <form method="POST" action="{{ route('tenant.printing.jobs.collect', $job) }}">
            @csrf
            <button type="submit" class="btn btn-primary">Mark Collected</button>
        </form>
    @endif
    @if($job->status === 'collected')
        <form method="POST" action="{{ route('tenant.printing.jobs.complete', $job) }}">
            @csrf
            <button type="submit" class="btn btn-primary">Complete Job</button>
        </form>
    @endif
    @if($job->status === 'on_hold')
        <form method="POST" action="{{ route('tenant.printing.jobs.resume', $job) }}">
            @csrf
            <button type="submit" class="btn btn-primary">Resume Job</button>
        </form>
    @endif
</div>

{{-- Line Items --}}
<div class="card" style="margin-bottom: 20px;">
    <h3 style="margin-top: 0;">Line Items &amp; Pricing Breakdown</h3>
    <div class="table-container">
        <table>
            <thead>
                <tr>
                    <th>Type</th>
                    <th>Description</th>
                    <th>Qty</th>
                    <th>Unit Price</th>
                    <th>Line Total</th>
                    <th>Override</th>
                </tr>
            </thead>
            <tbody>
                @foreach($job->items as $item)
                    <tr>
                        <td>{{ $item->item_type }}</td>
                        <td>{{ $item->description }}</td>
                        <td>{{ $item->quantity }}</td>
                        <td>KES {{ number_format($item->unit_price / 100, 2) }}</td>
                        <td>KES {{ number_format($item->line_total / 100, 2) }}</td>
                        <td>
                            <form method="POST" action="{{ route('tenant.printing.jobs.items.override-price', [$job, $item]) }}" style="display: flex; gap: 6px;">
                                @csrf
                                <input type="number" name="new_total_kes" step="0.01" placeholder="New KES" style="width: 90px; padding: 4px 6px;" required>
                                <input type="text" name="reason" placeholder="Reason" style="width: 120px; padding: 4px 6px;" required>
                                <button type="submit" class="btn btn-sm btn-secondary">Override</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

{{-- Payments --}}
<div class="card" style="margin-bottom: 20px;">
    <h3 style="margin-top: 0;">Payments (Cash &amp; M-Pesa STK Push)</h3>
    <form method="POST" action="{{ route('tenant.printing.jobs.payments.store', $job) }}" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-bottom: 16px;">
        @csrf
        <x-input type="select" name="kind" label="Kind" required>
            <option value="deposit">Deposit</option>
            <option value="final">Final Balance</option>
        </x-input>
        <x-input type="select" name="method" label="Method" required>
            <option value="cash">Cash</option>
            <option value="mpesa">M-Pesa STK Push</option>
            <option value="card">Card</option>
            <option value="bank">Bank</option>
        </x-input>
        <x-input type="number" name="amount_kes" label="Amount (KES)" step="0.01" value="{{ round(max(0, $job->balance_due) / 100, 2) }}" required />
        <x-input type="tel" name="phone_number" label="M-Pesa Phone" value="{{ $job->client?->phone }}" />
        <x-input type="text" name="receipt_number" label="Receipt / Ref" />
        <button type="submit" class="btn btn-primary">Record / Send STK</button>
    </form>

    <div class="table-container">
        <table>
            <thead><tr><th>Kind</th><th>Method</th><th>Amount</th><th>Status</th><th>Receipt</th><th>Paid At</th></tr></thead>
            <tbody>
                @forelse($job->jobPayments as $pay)
                    <tr>
                        <td>{{ ucfirst($pay->kind) }}</td>
                        <td>{{ strtoupper($pay->method) }}</td>
                        <td>KES {{ number_format($pay->amount / 100, 2) }}</td>
                        <td><span class="badge">{{ strtoupper($pay->status) }}</span></td>
                        <td>{{ $pay->receipt_number ?? '—' }}</td>
                        <td>{{ $pay->paid_at ? $pay->paid_at->format('Y-m-d H:i') : '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" style="text-align: center; color: var(--clr-muted);">No payments recorded yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Audit Timeline --}}
<div class="card">
    <h3 style="margin-top: 0;">Status Audit Timeline</h3>
    <ul style="margin: 0; padding-left: 18px; display: flex; flex-direction: column; gap: 6px; font-size: 13px;">
        @foreach($job->statusHistory as $h)
            <li>
                <strong>{{ $h->created_at?->format('Y-m-d H:i') }}</strong>:
                {{ $h->from_status ?? 'new' }} &rarr; <strong>{{ $h->to_status }}</strong>
                @if($h->changer) by {{ $h->changer->name }} @endif
                @if($h->reason) — {{ $h->reason }} @endif
            </li>
        @endforeach
    </ul>
</div>
@endsection
