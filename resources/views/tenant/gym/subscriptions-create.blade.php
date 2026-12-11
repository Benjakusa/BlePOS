@extends('tenant.layout')
@section('title', 'New Subscription')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">New Subscription</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Assign a membership plan and record payment via Cash or M-Pesa STK Push.</p>
    </div>
    <a href="{{ route('tenant.gym.subscriptions') }}" class="btn btn-secondary">Back</a>
</div>

<div class="card">
    @if($errors->any())
        <div class="alert alert-danger">
            <ul style="margin: 0; padding-left: 18px;">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif
    <form id="create-sub-form" method="POST" action="{{ route('tenant.gym.subscriptions.store') }}" style="display: flex; flex-wrap: wrap; gap: 16px;">
        @csrf
        <input type="hidden" name="mpesa_transaction_id" id="create-mpesa-tx" value="{{ old('mpesa_transaction_id') }}">

        <div style="flex: 1 1 280px;">
            <x-input type="select" id="create-member-id" name="member_id" label="Member" onchange="syncMemberPhoneAndAmount()" required>
                <option value="">— Select Member —</option>
                @foreach($members as $m)
                    <option value="{{ $m->id }}" data-phone="{{ $m->phone }}" @selected(old('member_id') == $m->id)>{{ $m->name }} ({{ $m->phone }})</option>
                @endforeach
            </x-input>
        </div>

        <div style="flex: 1 1 280px;">
            <x-input type="select" id="create-plan-id" name="plan_id" label="Plan" onchange="syncMemberPhoneAndAmount()" required>
                <option value="">— Select Plan —</option>
                @foreach($plans as $p)
                    <option value="{{ $p->id }}" data-price="{{ $p->price }}" @selected(old('plan_id') == $p->id)>{{ $p->name }} — {{ number_format($p->price, 2) }} ({{ $p->billing_cycle }})</option>
                @endforeach
            </x-input>
        </div>

        <div style="flex: 1 1 220px;">
            <x-input type="date" name="start_date" label="Start Date" value="{{ old('start_date', date('Y-m-d')) }}" required />
        </div>

        <div style="flex: 1 1 220px;">
            <x-input type="number" id="create-amount" name="amount" label="Amount Paid" step="0.01" min="0" value="{{ old('amount') }}" oninput="syncCreateSplitSummary()" required />
        </div>

        <div style="flex: 1 1 220px;">
            <x-input type="select" id="create-method" name="method" label="Payment Method" onchange="toggleCreateMpesa()" required>
                <option value="cash" @selected(old('method') === 'cash')>Cash</option>
                <option value="mpesa" @selected(old('method') === 'mpesa')>M-Pesa (STK Push / Reference)</option>
                <option value="split" @selected(old('method') === 'split')>Split: Cash + M-Pesa</option>
            </x-input>
        </div>

        <div id="create-split-box" style="flex: 1 1 220px; display: {{ old('method') === 'split' ? 'block' : 'none' }};">
            <x-input type="number" id="create-cash-amount" name="cash_amount" label="Cash Portion (KES)" step="1" min="1" value="{{ old('cash_amount') }}" oninput="syncCreateSplitSummary()" />
            <div id="create-split-summary" style="font-size: 12px; color: var(--clr-muted); margin-top: 4px;"></div>
        </div>

        <div id="create-mpesa-box" style="flex: 1 1 100%; display: {{ in_array(old('method'), ['mpesa', 'split'], true) ? 'flex' : 'none' }}; flex-wrap: wrap; align-items: flex-end; gap: 12px; padding: 14px; border-radius: 10px; background: transparent; box-shadow: var(--shadow-sm);">
            <div style="flex: 1 1 240px;">
                <x-input type="tel" id="create-mpesa-phone" name="mpesa_phone" label="M-Pesa Phone Number" value="{{ old('mpesa_phone') }}" placeholder="07XXXXXXXX" />
            </div>
            <div style="flex: 1 1 260px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                <button type="button" class="btn btn-sm btn-primary" id="create-stk-btn" onclick="sendCreateStkPush()">
                    Send STK Push
                </button>
                <button type="button" class="btn btn-sm btn-secondary" id="create-fetch-btn" onclick="fetchCreateStkStatus()">
                    Fetch Status
                </button>
                <span id="create-stk-status" style="font-size: 12px; color: var(--clr-muted); flex: 1 1 100%;"></span>
            </div>
        </div>

        <div style="flex: 1 1 280px;">
            <x-input type="text" id="create-ref" name="reference" label="Reference / M-Pesa Receipt (Optional)" value="{{ old('reference') }}" />
        </div>

        <div style="flex: 1 1 100%; display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap; margin-top: 4px;">
            <a href="{{ route('tenant.gym.subscriptions') }}" class="btn btn-secondary">Cancel</a>
            <button type="submit" class="btn btn-primary">Create Subscription</button>
        </div>
    </form>
</div>

<script>
let createPollTimer = null;
let createActiveTxId = null;
const createStkUrl = @json(route('tenant.gym.subscriptions.create.mpesa.stk-push'));
const createStatusTemplate = @json(route('tenant.gym.subscriptions.mpesa.status', ['transaction' => '__TX__']));
const createCsrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
@php $gymCreateTenantId = $tenant?->id ?? \App\Services\TenantContext::getTenantId() ?? auth()->user()?->tenant_id; @endphp
const createStkKeyStorage = `blepos:gym-create-stk:{{ $gymCreateTenantId }}`;

function createStkIdempotencyKey() {
    let key = sessionStorage.getItem(createStkKeyStorage);
    if (!key) {
        key = crypto.randomUUID();
        sessionStorage.setItem(createStkKeyStorage, key);
    }
    return key;
}

function clearCreateStkIdempotencyKey() {
    sessionStorage.removeItem(createStkKeyStorage);
}

function syncMemberPhoneAndAmount() {
    const memberSelect = document.getElementById('create-member-id');
    const planSelect = document.getElementById('create-plan-id');
    const phoneInput = document.getElementById('create-mpesa-phone');
    const amountInput = document.getElementById('create-amount');

    if (memberSelect && phoneInput && !phoneInput.value) {
        const opt = memberSelect.options[memberSelect.selectedIndex];
        if (opt?.dataset?.phone) phoneInput.value = opt.dataset.phone;
    }
    if (planSelect && amountInput && !amountInput.value) {
        const opt = planSelect.options[planSelect.selectedIndex];
        if (opt?.dataset?.price) amountInput.value = opt.dataset.price;
    }
}

function syncCreateSplitSummary() {
    const method = document.getElementById('create-method')?.value;
    const summaryEl = document.getElementById('create-split-summary');
    if (!summaryEl) return;
    if (method !== 'split') {
        summaryEl.textContent = '';
        return;
    }
    const total = parseFloat(document.getElementById('create-amount')?.value || '0') || 0;
    const cash = parseFloat(document.getElementById('create-cash-amount')?.value || '0') || 0;
    const mpesa = Math.max(0, total - cash);
    summaryEl.textContent = `Cash: KES ${cash.toFixed(2)} · M-Pesa STK: KES ${mpesa.toFixed(2)}`;
}

function toggleCreateMpesa() {
    const methodEl = document.getElementById('create-method');
    const box = document.getElementById('create-mpesa-box');
    const splitBox = document.getElementById('create-split-box');
    const cashInput = document.getElementById('create-cash-amount');
    const phoneInput = document.getElementById('create-mpesa-phone');
    if (!methodEl || !box) return;
    const isSplit = methodEl.value === 'split';
    const isMpesa = methodEl.value === 'mpesa' || isSplit;
    if (splitBox) splitBox.style.display = isSplit ? 'block' : 'none';
    if (cashInput) {
        cashInput.required = isSplit;
        if (!isSplit) cashInput.value = '';
    }
    box.style.display = isMpesa ? 'flex' : 'none';
    if (phoneInput) phoneInput.required = isMpesa;
    syncCreateSplitSummary();
    if (isMpesa) syncMemberPhoneAndAmount();
}

async function sendCreateStkPush() {
    const memberId = document.getElementById('create-member-id')?.value;
    const method = document.getElementById('create-method')?.value || 'mpesa';
    const phone = (document.getElementById('create-mpesa-phone')?.value || '').trim();
    const amount = parseFloat(document.getElementById('create-amount')?.value || '0');
    const cashAmount = parseFloat(document.getElementById('create-cash-amount')?.value || '0');
    const statusEl = document.getElementById('create-stk-status');
    const btn = document.getElementById('create-stk-btn');

    if (!memberId) {
        statusEl.textContent = 'Select a member first.';
        statusEl.style.color = 'var(--industry-primary)';
        return;
    }
    if (!phone) {
        statusEl.textContent = 'Enter a valid M-Pesa phone number.';
        statusEl.style.color = 'var(--industry-primary)';
        return;
    }
    if (!amount || amount <= 0) {
        statusEl.textContent = 'Enter a valid amount.';
        statusEl.style.color = 'var(--industry-primary)';
        return;
    }
    if (method === 'split') {
        const mpesaPortion = amount - cashAmount;
        if (!cashAmount || cashAmount <= 0 || mpesaPortion <= 0) {
            statusEl.textContent = 'Enter a cash portion greater than zero and less than the total amount.';
            statusEl.style.color = 'var(--industry-primary)';
            return;
        }
        if (Math.abs(mpesaPortion - Math.round(mpesaPortion)) > 0.00001) {
            statusEl.textContent = 'The remaining M-Pesa amount must be a whole number of shillings.';
            statusEl.style.color = 'var(--industry-primary)';
            return;
        }
    }

    window.ActionButtonStates?.start(btn, 'Sending STK Push…');
    statusEl.textContent = 'Sending STK Push...';
    statusEl.style.color = 'var(--clr-muted)';

    try {
        const res = await fetch(createStkUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': createCsrf,
                'Idempotency-Key': createStkIdempotencyKey(),
            },
            body: JSON.stringify({
                member_id: memberId,
                phone_number: phone,
                amount: amount,
                method: method === 'split' ? 'split' : 'mpesa',
                cash_amount: method === 'split' ? cashAmount : null,
            }),
        });
        const data = await res.json();
        if (!data.transaction_id || !['initiated', 'unknown', 'confirmed'].includes(data.status)) {
            if (data.status === 'failed' || (res.status === 422 && !data.transaction_id)) clearCreateStkIdempotencyKey();
            statusEl.textContent = data.customer_message || data.message || 'STK Push failed.';
            statusEl.style.color = '#991b1b';
            window.ActionButtonStates?.failure(btn, 'Retry STK Push');
            return;
        }

        createActiveTxId = data.transaction_id;
        statusEl.textContent = data.customer_message || 'STK Push sent. Waiting for PIN confirmation...';
        statusEl.style.color = 'var(--industry-secondary)';
        pollCreateStkStatus(data.transaction_id);
    } catch (e) {
        statusEl.textContent = 'Network error sending STK Push.';
        statusEl.style.color = '#991b1b';
        window.ActionButtonStates?.failure(btn, 'Retry STK Push');
    }
}

async function fetchCreateStkStatus() {
    const statusEl = document.getElementById('create-stk-status');
    const btn = document.getElementById('create-stk-btn');
    const fetchBtn = document.getElementById('create-fetch-btn');
    const txInput = document.getElementById('create-mpesa-tx');
    const refInput = document.getElementById('create-ref');
    const form = document.getElementById('create-sub-form');
    if (!createActiveTxId) {
        statusEl.textContent = 'Send an STK Push first, or enter an M-Pesa receipt in the Reference field below.';
        statusEl.style.color = '#92400e';
        return;
    }
    window.ActionButtonStates?.start(fetchBtn, 'Checking Status…');
    statusEl.textContent = 'Checking M-Pesa status with Safaricom...';
    statusEl.style.color = 'var(--clr-muted)';
    try {
        const res = await fetch(createStatusTemplate.replace('__TX__', createActiveTxId) + '?fetch=1', { headers: { 'Accept': 'application/json' } });
        const data = await res.json();
        if (data.transaction_status === 'confirmed') {
            if (createPollTimer) clearInterval(createPollTimer);
            clearCreateStkIdempotencyKey();
            txInput.value = createActiveTxId;
            if (data.provider_receipt && refInput && !refInput.value) refInput.value = data.provider_receipt;
            statusEl.textContent = 'Payment confirmed' + (data.provider_receipt ? ' (M-Pesa Ref: ' + data.provider_receipt + ')' : '') + '! Creating subscription...';
            statusEl.style.color = '#166534';
            window.ActionButtonStates?.success(btn, 'Payment Confirmed ✓');
            window.ActionButtonStates?.success(fetchBtn, 'Payment Confirmed');
            form.submit();
            return;
        }
        if (data.transaction_status === 'failed') {
            if (createPollTimer) clearInterval(createPollTimer);
            clearCreateStkIdempotencyKey();
            statusEl.textContent = data.message || ('M-Pesa payment failed' + (data.result_description ? ': ' + data.result_description : '') + '. Click Resend STK Prompt.');
            statusEl.style.color = '#991b1b';
            window.ActionButtonStates?.failure(btn, 'Retry STK Push');
            window.ActionButtonStates?.success(fetchBtn, 'Status Checked', false);
            return;
        }
        statusEl.textContent = data.message || 'Still waiting for M-Pesa confirmation.';
        statusEl.style.color = '#92400e';
        window.ActionButtonStates?.reset(fetchBtn);
    } catch (e) {
        statusEl.textContent = 'Could not check M-Pesa status right now.';
        statusEl.style.color = '#991b1b';
        window.ActionButtonStates?.failure(fetchBtn, 'Try Again');
    } finally {
        if (fetchBtn?.dataset.actionState === 'loading') window.ActionButtonStates?.reset(fetchBtn);
    }
}

function pollCreateStkStatus(txId) {
    createActiveTxId = txId;
    if (createPollTimer) clearInterval(createPollTimer);
    const statusUrl = createStatusTemplate.replace('__TX__', txId);
    const statusEl = document.getElementById('create-stk-status');
    const btn = document.getElementById('create-stk-btn');
    const txInput = document.getElementById('create-mpesa-tx');
    const refInput = document.getElementById('create-ref');
    const form = document.getElementById('create-sub-form');

    let attempts = 0;
    createPollTimer = setInterval(async () => {
        attempts++;
        if (attempts > 40) {
            clearInterval(createPollTimer);
            statusEl.textContent = 'Timed out waiting for M-Pesa confirmation. Click Fetch Status before retrying.';
            statusEl.style.color = '#92400e';
            return;
        }
        try {
            const res = await fetch(statusUrl, { headers: { 'Accept': 'application/json' } });
            if (!res.ok) return;
            const data = await res.json();
            if (data.transaction_status === 'confirmed') {
                clearInterval(createPollTimer);
                clearCreateStkIdempotencyKey();
                txInput.value = txId;
                if (data.provider_receipt && refInput && !refInput.value) {
                    refInput.value = data.provider_receipt;
                }
                statusEl.textContent = 'Payment confirmed' + (data.provider_receipt ? ' (M-Pesa Ref: ' + data.provider_receipt + ')' : '') + '! Creating subscription...';
                statusEl.style.color = '#166534';
                window.ActionButtonStates?.success(btn, 'Payment Confirmed ✓');
                form.submit();
            } else if (data.transaction_status === 'failed' || data.transaction_status === 'timed_out') {
                clearInterval(createPollTimer);
                const detail = data.result_description ? ' (' + data.result_description + ')' : '';
                if (data.transaction_status === 'failed') {
                    clearCreateStkIdempotencyKey();
                    statusEl.textContent = 'M-Pesa payment failed' + detail + '. Click Resend STK Prompt to try again.';
                    statusEl.style.color = '#991b1b';
                    window.ActionButtonStates?.failure(btn, 'Retry STK Push');
                } else {
                    statusEl.textContent = 'M-Pesa confirmation timed out' + detail + '. Click Fetch Status to query Safaricom.';
                    statusEl.style.color = '#92400e';
                }
            }
        } catch (e) {
            // Keep polling on transient network errors
        }
    }, 2500);
}

document.getElementById('create-sub-form')?.addEventListener('submit', function (e) {
    const methodEl = document.getElementById('create-method');
    const txInput = document.getElementById('create-mpesa-tx');
    const refInput = document.getElementById('create-ref');
    if (methodEl && ((methodEl.value === 'mpesa' && !txInput.value && !(refInput && refInput.value.trim())) || (methodEl.value === 'split' && !txInput.value))) {
        e.preventDefault();
        sendCreateStkPush();
    }
});
</script>
@endsection
