@php
    $canEditPrintJob = auth()->user()?->isTenantOwner() || auth()->user()?->hasRole('owner') || auth()->user()?->hasPermission('users.manage') || auth()->user()?->hasPermission('print.job.edit');
    $canDeletePrintJob = auth()->user()?->isTenantOwner() || auth()->user()?->hasRole('owner') || auth()->user()?->hasPermission('users.manage') || auth()->user()?->hasPermission('print.job.delete');
@endphp
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">{{ $job->job_number ?? '#'.$job->id }} — {{ $job->title }}</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">
            Client: <strong>{{ $job->client?->name ?? $job->customer_name }}</strong> ({{ $job->client?->phone ?? $job->customer_phone }})
            &middot; <span class="badge">{{ $job->approved_at ? '✓ Quote approved' : ucwords(str_replace('_', ' ', $job->status)) }}</span>
            @if($job->rush)<span class="badge badge-danger">RUSH</span>@endif
        </p>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
        @if($canEditPrintJob)
            <a href="{{ route('tenant.printing.jobs.edit', $job) }}" class="btn btn-secondary">Edit Job</a>
        @endif
        @if($canDeletePrintJob)
            <form method="POST" action="{{ route('tenant.printing.jobs.destroy', $job) }}" onsubmit="return confirm('Delete print job {{ $job->job_number ?? '#'.$job->id }}?');" style="display:inline;">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-danger">Delete Job</button>
            </form>
        @endif
        <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">All Jobs</a>
    </div>
</div>

<div id="pj-action-feedback">
    @if(!empty($inlineSuccess))
        <div class="alert alert-success">{{ $inlineSuccess }}</div>
    @elseif(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger">
            <ul style="margin: 0; padding-left: 18px;">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif
</div>

{{-- Compact Flex KPI Row --}}
<div style="display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 16px;">
    <div class="card" style="flex: 1 1 180px; padding: 14px;">
        <div class="stat-label">Quoted Total</div>
        <div class="stat-value" style="font-size: 18px;">KES {{ number_format($job->quoted_total / 100, 2) }}</div>
    </div>
    <div class="card" style="flex: 1 1 180px; padding: 14px;">
        <div class="stat-label">{{ $job->payment_plan === 'full' ? 'Full Amount Paid' : 'Deposit Paid / Req' }}</div>
        <div class="stat-value" style="font-size: 18px;">{{ $job->payment_plan === 'full' ? 'KES '.number_format($job->final_paid / 100, 2) : 'KES '.number_format($job->deposit_paid / 100, 2).' / '.number_format($job->deposit_required / 100, 2) }}</div>
    </div>
    <div class="card" style="flex: 1 1 180px; padding: 14px;">
        <div class="stat-label">Balance Due</div>
        <div class="stat-value" style="font-size: 18px; color: {{ $job->balance_due > 0 ? 'var(--clr-red)' : 'var(--clr-green)' }};">
            KES {{ number_format($job->balance_due / 100, 2) }}
        </div>
    </div>
    <div class="card" style="flex: 1 1 180px; padding: 14px;">
        <div class="stat-label">eTIMS Fiscal</div>
        <div class="stat-value" style="font-size: 15px;">{{ strtoupper($job->fiscal_status ?? 'not_required') }}</div>
        @if($job->fiscal_invoice_number)
            <div style="font-size: 11px; color: var(--clr-muted);">{{ $job->fiscal_invoice_number }}</div>
        @endif
    </div>
</div>

{{-- Lifecycle Actions (Flex) --}}
<div class="card" style="margin-bottom: 16px; display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end;">
    @if($job->status === 'quoted' && (auth()->user()?->hasPermission('print.approve') || auth()->user()?->hasPermission('print.job.approve')))
        <form method="POST" action="{{ route('tenant.printing.jobs.approve', $job) }}" data-pj-async-form="transition" data-skip-action-state style="display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end;">
            @csrf
            <div style="width: 180px;">
                <x-input type="select" id="pj-approval-plan" name="payment_plan" label="Customer payment choice" onchange="toggleApprovalDeposit()" required>
                    <option value="deposit" selected>Pay deposit</option>
                    <option value="full">Pay full amount</option>
                </x-input>
            </div>
            <div id="pj-deposit-wrap" style="width: 180px;">
                <x-input type="number" name="deposit_required_kes" label="Deposit amount (KES)" step="0.01" min="0.01" value="{{ round(($job->quoted_total * 0.5) / 100, 2) }}" required />
            </div>
            <div style="font-size: 13px; color: var(--clr-muted);">Full amount: <strong>KES {{ number_format($job->quoted_total / 100, 2) }}</strong></div>
            <button type="submit" class="btn btn-primary" data-success-label="Quote Approved">Approve Quote</button>
        </form>
    @endif
    @if(in_array($job->status, ['approved', 'rework']) && auth()->user()?->hasPermission('print.production'))
        <form method="POST" action="{{ route('tenant.printing.jobs.start', $job) }}" data-pj-async-form="transition" data-skip-action-state style="display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end;">
            @csrf
            <div style="flex-basis:100%; font-weight:700;">Select production stages</div>
            @foreach(['printing' => 'Printing', 'folding' => 'Folding', 'binding' => 'Binding', 'assembly' => 'Assembly', 'completion' => 'Completion'] as $stage => $label)
                <label style="display:flex; gap:6px; align-items:center;"><input type="checkbox" name="stages[]" value="{{ $stage }}" {{ $stage === 'printing' || $stage === 'completion' ? 'checked' : '' }}> {{ $label }}</label>
            @endforeach
            <button type="submit" class="btn btn-primary" data-success-label="Production Started">Start Production</button>
        </form>
    @endif
    @if(in_array($job->status, ['in_production', 'finishing']) && $job->current_production_stage && auth()->user()?->hasPermission('print.production'))
        <div style="flex-basis:100%; padding:10px 0;">Current stage: <strong>{{ ucwords(str_replace('_', ' ', $job->current_production_stage)) }}</strong> &middot; Handler: {{ $job->statusHistory->last()?->changer?->name ?? '—' }}</div>
        <form method="POST" action="{{ route('tenant.printing.jobs.stage.advance', $job) }}" data-pj-async-form="transition" data-skip-action-state>
            @csrf
            <button type="submit" class="btn btn-primary" data-success-label="Production Stage Completed">Complete {{ ucwords(str_replace('_', ' ', $job->current_production_stage)) }} / Next Stage</button>
        </form>
    @endif
    @if($job->status === 'finishing' && ! $job->current_production_stage && auth()->user()?->hasPermission('print.production'))
        <form method="POST" action="{{ route('tenant.printing.jobs.ready', $job) }}" data-pj-async-form="transition" data-skip-action-state style="display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end;">
            @csrf
            <input type="hidden" name="qc_passed" value="1">
            <div style="width: 200px;">
                <x-input type="text" name="qc_note" label="QC Pass Note" value="QC passed" />
            </div>
            <button type="submit" class="btn btn-primary" data-success-label="Ready for Pickup">Mark Ready for Pickup</button>
        </form>
    @endif
    @if($job->status === 'ready_for_pickup')
        @if($job->balance_due === 0 && auth()->user()?->hasPermission('print.complete'))
            <form method="POST" action="{{ route('tenant.printing.jobs.collect', $job) }}" data-pj-async-form="transition" data-skip-action-state>
                @csrf
                <button type="submit" class="btn btn-primary" data-success-label="Job Collected">Release / Mark Collected</button>
            </form>
        @else
            <span class="badge badge-danger" style="padding: 8px 12px;">Pay full balance (KES {{ number_format($job->balance_due / 100, 2) }}) before releasing</span>
        @endif
    @endif
    @if($job->status === 'collected' && auth()->user()?->hasPermission('print.complete'))
        <form method="POST" action="{{ route('tenant.printing.jobs.complete', $job) }}" data-pj-async-form="transition" data-skip-action-state>
            @csrf
            <button type="submit" class="btn btn-primary" data-success-label="Job Completed">Complete Job</button>
        </form>
    @endif
    @if($job->status === 'on_hold' && auth()->user()?->hasPermission('print.production'))
        <form method="POST" action="{{ route('tenant.printing.jobs.resume', $job) }}" data-pj-async-form="transition" data-skip-action-state>
            @csrf
            <button type="submit" class="btn btn-primary" data-success-label="Job Resumed">Resume Job</button>
        </form>
    @endif
</div>

{{-- Pay Deposit / Pay Balance (Always available while balance_due > 0 and not cancelled) --}}
@if($job->balance_due > 0 && ! in_array($job->status, ['cancelled', 'completed']) && (auth()->user()?->hasPermission('print.payment.record') || auth()->user()?->hasPermission('print.approve')))
<div class="card" style="margin-bottom: 16px;">
    <h3 style="margin-top: 0; font-size: 16px;">Pay Deposit / Balance</h3>
    <p style="font-size:13px;color:var(--clr-muted);">For a split payment, record the cash portion first. The job balance will update; then choose M-Pesa and send an STK prompt for the remaining amount. Each part is recorded and reconciled separately.</p>
    <form id="pj-pay-form" method="POST" action="{{ route('tenant.printing.jobs.payments.store', $job) }}" data-pj-async-form="payment" data-skip-action-state style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
        @csrf
        <div style="flex: 1 1 150px;">
            <x-input type="select" id="pj-pay-kind" name="kind" label="Payment Type" onchange="syncPayAmount()" required>
                @if($job->payment_plan === 'full')
                    <option value="full" selected>Pay Full Amount (KES {{ number_format($job->balance_due / 100, 2) }})</option>
                @elseif($job->deposit_paid < $job->deposit_required)
                    <option value="deposit" selected>Pay Deposit (Due: KES {{ number_format(($job->deposit_required - $job->deposit_paid) / 100, 2) }})</option>
                @else
                    <option value="final" selected>Pay Balance (KES {{ number_format($job->balance_due / 100, 2) }})</option>
                @endif
            </x-input>
        </div>
        <div style="flex: 1 1 150px;">
            <x-input type="select" id="pj-pay-method" name="method" label="Method" onchange="togglePjMpesa()" required>
                <option value="cash">Cash</option>
                <option value="mpesa">M-Pesa (STK Push)</option>
                <option value="split">Split: Cash + M-Pesa</option>
                <option value="card">Card</option>
                <option value="bank">Bank</option>
            </x-input>
        </div>
        <div style="flex: 1 1 130px;">
            <x-input type="number" id="pj-pay-amount" name="amount_kes" label="Amount (KES)" step="0.01" value="{{ round(($job->deposit_paid < $job->deposit_required ? ($job->deposit_required - $job->deposit_paid) : $job->balance_due) / 100, 2) }}" required />
            <div id="pj-pay-amount-hint" style="font-size:12px;color:var(--clr-muted);margin-top:4px;"></div>
        </div>
        <div id="pj-ref-wrap" style="flex: 1 1 150px;">
            <x-input type="text" name="receipt_number" label="Receipt / Ref" />
        </div>
        <button type="submit" id="pj-offline-submit" class="btn btn-primary" data-success-label="Payment Recorded">Record Payment</button>
    </form>

    {{-- M-Pesa STK Push Panel (only records when STK Push succeeds) --}}
    <div id="pj-mpesa-box" style="display: none; margin-top: 12px; padding: 14px; border-radius: 10px; box-shadow: var(--shadow-sm); flex-wrap: wrap; gap: 12px; align-items: flex-end;">
        <div style="flex: 1 1 200px;">
            <x-input type="tel" id="pj-mpesa-phone" label="M-Pesa Number for STK Push" value="{{ $job->client?->phone }}" placeholder="07XXXXXXXX" required />
        </div>
        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
            <button type="button" id="pj-stk-btn" class="btn btn-primary" onclick="sendJobStkPush()">Send STK Push</button>
            <button type="button" id="pj-fetch-btn" class="btn btn-secondary" onclick="fetchJobStkStatus()">Fetch Status</button>
            <span id="pj-stk-status" style="font-size: 12.5px; font-weight: 600; color: var(--clr-muted); flex: 1 1 100%;"></span>
        </div>
    </div>
</div>
@endif

{{-- Short Flex List of Line Items --}}
<div class="card" style="margin-bottom: 16px;">
    <h3 style="margin-top: 0; font-size: 16px;">Line Items</h3>
    <div style="display: flex; flex-wrap: wrap; gap: 12px;">
        @foreach($job->items as $item)
            <div class="card" style="flex: 1 1 280px; padding: 14px; display: flex; flex-direction: column; gap: 8px;">
                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <strong>{{ ucwords(str_replace('_', ' ', $item->item_type)) }} &times; {{ $item->quantity }}</strong>
                    <span style="font-weight: 700; color: var(--clr-green);">KES {{ number_format($item->line_total / 100, 2) }}</span>
                </div>
                <div style="font-size: 12.5px; color: var(--clr-muted);">{{ $item->description }} (Unit: KES {{ number_format($item->unit_price / 100, 2) }})</div>
                @if(in_array($job->status, ['draft', 'quoted'], true) && auth()->user()?->hasPermission('print.override.approve'))
                    <form method="POST" action="{{ route('tenant.printing.jobs.items.override-price', [$job, $item]) }}" data-pj-async-form="transition" data-skip-action-state style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                        @csrf
                        <input type="number" name="new_total_kes" step="0.01" placeholder="Override KES" style="flex: 1 1 90px; padding: 6px 8px; border-radius: 6px;" required>
                        <input type="text" name="reason" placeholder="Reason" style="flex: 1 1 110px; padding: 6px 8px; border-radius: 6px;" required>
                        <button type="submit" class="btn btn-sm btn-secondary" data-success-label="Override Approved">Approve Price Override</button>
                    </form>
                @endif
            </div>
        @endforeach
    </div>
</div>

{{-- Short Flex List of Recorded Payments --}}
<div class="card" style="margin-bottom: 16px;">
    <h3 style="margin-top: 0; font-size: 16px;">Payment History</h3>
    <div style="display: flex; flex-wrap: wrap; gap: 10px;">
        @forelse($job->jobPayments as $pay)
            <div class="card" style="flex: 1 1 220px; padding: 12px; display: flex; flex-direction: column; gap: 4px; font-size: 13px;">
                <div style="display: flex; justify-content: space-between;">
                    <strong>{{ ucfirst($pay->kind === 'final' ? 'balance' : $pay->kind) }} ({{ strtoupper($pay->method) }})</strong>
                    <span class="badge">{{ strtoupper($pay->status) }}</span>
                </div>
                <div style="font-weight: 700;">KES {{ number_format($pay->amount / 100, 2) }}</div>
                <div style="font-size: 11.5px; color: var(--clr-muted);">Receipt {{ $pay->customer_receipt_number ?? 'pending' }}{{ $pay->receipt_number ? ' · Ref '.$pay->receipt_number : '' }} &middot; {{ $pay->paid_at ? $pay->paid_at->format('Y-m-d H:i') : '—' }}</div>
                @if(in_array($pay->status, ['paid', 'refunded'], true))<a href="{{ route('tenant.printing.jobs.payments.receipt', [$job, $pay]) }}" target="_blank" class="btn btn-sm btn-secondary">Print Customer Receipt</a>@endif
            </div>
        @empty
            <div style="font-size: 13px; color: var(--clr-muted);">No payments recorded yet.</div>
        @endforelse
    </div>
</div>

{{-- Audit Timeline --}}
<div class="card">
    <h3 style="margin-top: 0; font-size: 16px;">Status Audit Timeline</h3>
    <div style="display: flex; flex-direction: column; gap: 6px; font-size: 13px;">
        @foreach($job->statusHistory as $h)
            <div>
                <strong>{{ $h->created_at?->format('Y-m-d H:i') }}</strong>:
                {{ $h->from_status ?? 'new' }} &rarr; <strong>{{ $h->to_status }}</strong>
                @if($h->changer) by {{ $h->changer->name }} @endif
                @if($h->reason) — {{ $h->reason }} @endif
                @if($h->metadata['completed_stage'] ?? false)
                    <span class="badge">{{ ucwords($h->metadata['completed_stage']) }} completed</span>
                    @if($h->metadata['next_stage'] ?? false)<span> → {{ ucwords($h->metadata['next_stage']) }}</span>@endif
                @endif
            </div>
        @endforeach
    </div>
</div>
