@extends('tenant.layout')

@section('title', 'Subscription & Billing')

@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px;">
    <div>
        <h1 style="font-size: 22px; font-weight: 600; margin: 0; color: #0f172a;">Subscription &amp; Billing</h1>
        <p style="font-size: 13px; color: #64748b; margin: 4px 0 0 0;">Pay your subscription directly or settle open platform invoices anytime.</p>
    </div>
    <a href="{{ route('tenant.dashboard') }}" class="btn btn-secondary" style="text-decoration: none;">Back to Dashboard</a>
</div>

@if(session('success'))
    <div style="background: transparent; box-shadow: 0 4px 14px rgba(22, 163, 74, 0.14), 0 1px 3px rgba(15, 23, 42, 0.06); color: #166534; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-size: 13px;">
        <i class="bi bi-check-circle-fill"></i> {{ session('success') }}
    </div>
@endif

@if($errors->any())
    <div style="background: transparent; box-shadow: 0 4px 14px rgba(220, 38, 38, 0.14), 0 1px 3px rgba(15, 23, 42, 0.06); color: #991b1b; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-size: 13px;">
        @foreach($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif

<div class="subscription-plan-layout">
    {{-- Selected package preview and current plan status --}}
    <div class="panel subscription-card subscription-package-card">
        <h2 class="subscription-card-title">Package details</h2>
        <div id="package-preview" class="tenant-package-preview" aria-live="polite">
            <h3 id="preview-name">{{ $plans->firstWhere('id', old('plan_id', $subscription?->plan_id))?->name ?? 'Choose a package' }}</h3>
            <p id="preview-description" class="muted">Select a package to see its features, limits and pricing.</p>
            <div id="preview-price" class="tenant-package-price"></div>
            <div class="tenant-package-includes"><strong>Package includes</strong>
                <ul id="preview-features"><li class="muted">Choose a package to view included features.</li></ul>
            </div>
            <div id="preview-limits" class="muted" style="font-size: 12px;"></div>
        </div>
        <hr class="subscription-divider">
        <h2 class="subscription-card-title">Current Subscription</h2>
        <div class="subscription-current-details">
            <div><strong>Business:</strong> {{ $tenant->name }}</div>
            <div><strong>Current Plan:</strong> {{ $subscription?->plan?->name ?? 'Free Trial' }}</div>
            <div>
                <strong>Status:</strong>
                <span class="badge {{ ($subscription?->status ?? $tenant->status) === 'active' ? 'badge-success' : 'badge-warning' }}">
                    {{ strtoupper($subscription?->status ?? $tenant->status) }}
                </span>
            </div>
            <div><strong>Billing:</strong> {{ $subscription?->billing_cycle === 'one_off' ? ($subscription->status === 'active' ? 'Permanent license' : 'One-time license payment pending') : ucfirst($subscription?->billing_cycle ?? 'monthly') }}</div>
            @if($subscription?->billing_cycle === 'one_off')
                <div class="muted">{{ $subscription->status === 'active' ? 'The software license remains active. Hosting and maintenance support are invoiced annually.' : 'Permanent access starts after the one-time license invoice is paid.' }}</div>
            @endif
            @if($subscription?->renews_at)
                <div><strong>{{ $subscription->billing_cycle === 'one_off' ? 'Next annual support invoice:' : 'Renews On:' }}</strong> {{ $subscription->renews_at->format('M d, Y') }}</div>
            @elseif($subscription?->trial_ends_at)
                <div><strong>Trial Ends:</strong> {{ $subscription->trial_ends_at->format('M d, Y') }}</div>
            @endif
        </div>
    </div>

    {{-- Pay Subscription or Permanent License --}}
    <div class="panel subscription-card subscription-choice-card">
        <h2 class="subscription-card-title">Choose Access Plan</h2>
        <form action="{{ route('tenant.subscription.pay') }}" method="POST" class="subscription-choice-form">
            @csrf

            <x-input type="select" name="plan_id" id="subscription-plan" label="Select Plan" required>
                @foreach($plans as $plan)
                    <option value="{{ $plan->id }}" data-pricing-model="{{ $plan->pricing_model }}" @selected(old('plan_id', $subscription?->plan_id) == $plan->id) @disabled($subscription?->status === 'active' && $subscription?->billing_cycle === 'one_off' && (int) $subscription->plan_id === (int) $plan->id)>
                        {{ $plan->name }}{{ $plan->pricing_model === 'one_off' ? ' — Perpetual access' : '' }}
                    </option>
                @endforeach
            </x-input>

            <x-input type="select" name="billing_cycle" id="sub-billing-cycle" label="Billing Cycle" required>
                <option value="monthly" @selected(old('billing_cycle', in_array($subscription?->billing_cycle, ['monthly', 'annual', 'one_off'], true) ? $subscription->billing_cycle : 'monthly') === 'monthly')>Monthly</option>
                <option value="annual" @selected(old('billing_cycle', in_array($subscription?->billing_cycle, ['monthly', 'annual', 'one_off'], true) ? $subscription->billing_cycle : 'monthly') === 'annual')>Annual</option>
                <option value="one_off" @selected(old('billing_cycle', $subscription?->billing_cycle) === 'one_off')>One-time perpetual license</option>
            </x-input>

            <x-input type="select" id="sub-payment-method" name="payment_method" label="Payment Method" required>
                <option value="mpesa_stk" @selected(old('payment_method', 'mpesa_stk') === 'mpesa_stk')>M-Pesa STK Push</option>
                <option value="mpesa_paybill" @selected(old('payment_method') === 'mpesa_paybill')>M-Pesa Paybill Reference</option>
                <option value="card" @selected(old('payment_method') === 'card')>Card</option>
                <option value="bank_transfer" @selected(old('payment_method') === 'bank_transfer')>Bank Transfer</option>
            </x-input>

            <div id="sub-phone-wrap">
                <x-input type="tel" name="phone_number" label="M-Pesa Phone Number (e.g. 0712345678)" value="{{ old('phone_number', $tenant->owner_phone) }}" />
            </div>

            <div id="sub-ref-wrap" style="display: none;">
                <x-input name="gateway_reference" label="Payment Reference / Transaction Code" value="{{ old('gateway_reference') }}" />
            </div>

            <div class="subscription-payment-summary" aria-live="polite">
                <div class="subscription-payment-label">Amount due now</div>
                <strong id="subscription-total-due">Select a package</strong>
                <p id="subscription-tax-note">The total, including VAT, will appear here before payment.</p>
            </div>

            <button type="submit" id="subscription-pay-submit" class="btn btn-primary">
                <i class="bi bi-shield-check"></i> <span id="subscription-pay-submit-label">Continue to Payment</span>
            </button>
        </form>
    </div>
</div>

<p class="muted subscription-pricing-note">Perpetual package license and annual support prices are flat per package and exclude VAT. Annual support is invoiced once per year.</p>

{{-- Open / Sent Platform Invoices --}}
<div class="panel" style="margin-bottom: 24px;">
    <h2 style="font-size: 16px; margin-top: 0;">Platform Invoices</h2>
    @if($invoices->isEmpty())
        <p class="muted" style="font-size: 13px;">No platform invoices have been issued yet. You can still pay your subscription directly above.</p>
    @else
        <table class="table">
            <thead>
                <tr>
                    <th>Invoice #</th>
                    <th>Status</th>
                    <th>Total</th>
                    <th>Amount Due</th>
                    <th>Due Date</th>
                    <th>Due countdown</th>
                    <th>Invoice</th>
                </tr>
            </thead>
            <tbody>
                @foreach($invoices as $inv)
                    <tr>
                        <td><strong>{{ $inv->invoice_number }}</strong></td>
                        <td><span class="badge {{ $inv->isPaid() ? 'badge-success' : 'badge-warning' }}">{{ strtoupper($inv->status) }}</span></td>
                        <td>{{ $inv->currency }} {{ number_format((float) $inv->total_amount, 2) }}</td>
                        <td>{{ $inv->currency }} {{ number_format((float) $inv->amount_due, 2) }}</td>
                        <td>{{ $inv->due_date?->format('M d, Y') ?? '—' }}</td>
                        <td><span class="badge {{ $inv->isOverdue() ? 'badge-danger' : ($inv->isPaid() ? 'badge-success' : 'badge-warning') }}">{{ $inv->dueCountdown() }}</span></td>
                        <td><a class="btn btn-secondary btn-sm" href="{{ route('tenant.subscription.invoices.show', $inv) }}">View invoice</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>

{{-- Payment History --}}
<div class="panel">
    <h2 style="font-size: 16px; margin-top: 0;">Subscription Payment History</h2>
    @if($payments->isEmpty())
        <p class="muted" style="font-size: 13px;">No subscription payments recorded yet.</p>
    @else
        <table class="table">
            <thead>
                <tr>
                    <th>Reference</th>
                    <th>Invoice</th>
                    <th>Method</th>
                    <th>Amount</th>
                    <th>Gateway Ref</th>
                    <th>Settlement</th>
                    <th>Paid At</th>
                </tr>
            </thead>
            <tbody>
                @foreach($payments as $pay)
                    <tr>
                        <td>{{ $pay->payment_reference }}</td>
                        <td>{{ $pay->invoice?->invoice_number ?? '—' }}</td>
                        <td>{{ strtoupper($pay->payment_method) }}</td>
                        <td>{{ $pay->currency }} {{ number_format((float) $pay->amount, 2) }}</td>
                        <td><code>{{ $pay->gateway_reference ?? '—' }}</code></td>
                        <td>{{ strtoupper($pay->status) }}{{ $pay->status === 'pending' && $pay->payment_method !== 'mpesa' ? ' — awaiting platform reconciliation' : '' }}</td>
                        <td>{{ $pay->paid_at?->format('M d, Y H:i') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>

<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(function() {
    const method = document.getElementById('sub-payment-method');
    const plan = document.getElementById('subscription-plan');
    const cycle = document.getElementById('sub-billing-cycle');
    const previews = @json($planPreviews);
    const previewName = document.getElementById('preview-name');
    const previewDescription = document.getElementById('preview-description');
    const previewPrice = document.getElementById('preview-price');
    const previewFeatures = document.getElementById('preview-features');
    const previewLimits = document.getElementById('preview-limits');
    const totalDue = document.getElementById('subscription-total-due');
    const taxNote = document.getElementById('subscription-tax-note');
    const submitLabel = document.getElementById('subscription-pay-submit-label');
    const phoneWrap = document.getElementById('sub-phone-wrap');
    const refWrap = document.getElementById('sub-ref-wrap');
    function syncFields() {
        const isStk = method.value === 'mpesa_stk';
        phoneWrap.style.display = isStk ? 'block' : 'none';
        refWrap.style.display = isStk ? 'none' : 'block';
    }
    method.addEventListener('change', syncFields);
    syncFields();

    function syncPreview() {
        const item = previews[plan.value];
        if (!item) return;
        previewName.textContent = item.name;
        previewDescription.textContent = item.description || 'Package features and limits are listed below.';
        const formatAmount = amount => Number(amount).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
        if (item.pricing_model === 'one_off') {
            previewPrice.textContent = `Due now: ${item.currency} ${formatAmount(item.due_now_estimate)} (${formatAmount(item.license_estimate)} license + ${formatAmount(item.annual_support_estimate)} first-year support). Then ${item.currency} ${formatAmount(item.annual_support_estimate)} annual support each year.`;
        } else if (cycle.value === 'annual') {
            previewPrice.textContent = `${item.currency} ${formatAmount(item.annual_price)} per year.`;
        } else {
            previewPrice.textContent = `${item.currency} ${formatAmount(item.monthly_price)} per month.`;
        }
        const subtotal = item.pricing_model === 'one_off'
            ? Number(item.due_now_estimate)
            : Number(cycle.value === 'annual' ? item.annual_price : item.monthly_price);
        const subtotalCents = Math.round(subtotal * 100);
        const taxCents = Math.floor(subtotalCents * Number(item.tax_rate || 16) / 100);
        const amountDue = (subtotalCents + taxCents) / 100;
        totalDue.textContent = `${item.currency} ${formatAmount(amountDue)}`;
        taxNote.textContent = `${item.currency} ${formatAmount(subtotal)} package price + ${item.currency} ${formatAmount(taxCents / 100)} VAT (${item.tax_rate || 16}%). This is the amount the M-Pesa STK prompt will request.`;
        submitLabel.textContent = method.value === 'mpesa_stk'
            ? `Send ${item.currency} ${formatAmount(amountDue)} via M-Pesa STK`
            : `Continue to Payment — ${item.currency} ${formatAmount(amountDue)}`;
        previewFeatures.replaceChildren();
        const features = Array.isArray(item.features) ? item.features : [];
        (features.length ? features : ['Package features are being configured']).forEach(feature => {
            const li = document.createElement('li');
            const icon = document.createElement('span');
            icon.className = 'tenant-package-feature-icon';
            icon.setAttribute('aria-hidden', 'true');
            icon.textContent = '✓';
            const label = document.createElement('span');
            label.textContent = feature;
            li.append(icon, label);
            previewFeatures.append(li);
        });
        previewLimits.textContent = item.pricing_model === 'one_off'
            ? `Package limits: ${item.max_shops} branches · ${item.max_users} users · ${item.max_registers} tills · ${item.max_warehouses} warehouses.`
            : `Up to ${item.max_shops} branches · ${item.max_users} users · ${item.max_registers} tills · ${item.max_warehouses} warehouses`;
    }

    function syncPlanCycle() {
        const model = plan.selectedOptions[0]?.dataset.pricingModel || 'recurring';
        Array.from(cycle.options).forEach(option => {
            option.disabled = model === 'one_off' ? option.value !== 'one_off' : option.value === 'one_off';
        });
        if (cycle.selectedOptions[0]?.disabled) cycle.value = model === 'one_off' ? 'one_off' : 'monthly';
        syncPreview();
    }
    plan.addEventListener('change', syncPlanCycle);
    cycle.addEventListener('change', syncPreview);
    method.addEventListener('change', syncPreview);
    syncPlanCycle();
})();
</script>
@endsection
