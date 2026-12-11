@extends('tenant.layout')
@section('title', 'Subscriptions')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Subscriptions</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Manage member plans, renewals (Cash or M-Pesa STK Push), freezes, and session credits.</p>
    </div>
    <a href="{{ route('tenant.gym.subscriptions.create') }}" class="btn btn-primary">New Subscription</a>
</div>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif
@if($errors->any())
    <div class="alert alert-danger">
        <ul style="margin: 0; padding-left: 18px;">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif

@if($subscriptions->isEmpty())
    <div class="card" style="display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; padding: 40px 24px; gap: 12px;">
        <div style="font-size: 15px; font-weight: 600; color: var(--clr-text);">No subscriptions yet</div>
        <div style="font-size: 13px; color: var(--clr-muted);">Create a subscription to assign a plan and track member access.</div>
        <a href="{{ route('tenant.gym.subscriptions.create') }}" class="btn btn-primary">New Subscription</a>
    </div>
@else
    <div style="display: flex; flex-wrap: wrap; gap: 16px;">
        @foreach($subscriptions as $s)
            @php
                $badge = match($s->status) {
                    'active' => 'badge-success',
                    'frozen' => 'badge-info',
                    'expired' => 'badge-warning',
                    'cancelled' => 'badge-danger',
                    default => '',
                };
            @endphp
            <div class="card" style="flex: 1 1 320px; display: flex; flex-direction: column; justify-content: space-between; gap: 16px;">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px;">
                    <div style="display: flex; flex-direction: column; gap: 4px; min-width: 0;">
                        <div style="font-size: 16px; font-weight: 700; color: var(--clr-text); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                            {{ $s->member?->name ?? '—' }}
                        </div>
                        <div style="font-size: 13px; color: var(--clr-muted);">
                            {{ $s->plan?->name ?? '—' }}
                        </div>
                    </div>
                    <span class="badge {{ $badge }}" style="text-transform: capitalize;">{{ $s->status }}</span>
                </div>

                <div style="display: flex; flex-wrap: wrap; gap: 12px 20px; font-size: 13px;">
                    <div style="flex: 1 1 100px; display: flex; flex-direction: column; gap: 2px;">
                        <span style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; color: var(--clr-muted); font-weight: 600;">Start</span>
                        <span style="color: var(--clr-text); font-weight: 600;">{{ $s->start_date->toDateString() }}</span>
                    </div>
                    <div style="flex: 1 1 100px; display: flex; flex-direction: column; gap: 2px;">
                        <span style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; color: var(--clr-muted); font-weight: 600;">End</span>
                        <span style="color: var(--clr-text); font-weight: 600;">{{ $s->end_date->toDateString() }}</span>
                    </div>
                    <div style="flex: 1 1 90px; display: flex; flex-direction: column; gap: 2px;">
                        <span style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; color: var(--clr-muted); font-weight: 600;">Credits Left</span>
                        <span style="color: var(--clr-text); font-weight: 600;">{{ $s->session_credits_remaining ?? '—' }}</span>
                    </div>
                </div>

                @if($s->status === 'frozen' && $s->freeze_start && $s->freeze_end)
                    <div style="font-size: 12px; color: var(--industry-secondary); padding: 8px 12px; border-radius: 8px; background: transparent; box-shadow: var(--shadow-sm);">
                        Frozen: <strong>{{ $s->freeze_start->toDateString() }}</strong> to <strong>{{ $s->freeze_end->toDateString() }}</strong> (check-in paused)
                    </div>
                @endif

                <div style="display: flex; justify-content: flex-end; align-items: center; gap: 8px; flex-wrap: wrap;">
                    @if($s->status === 'active')
                        <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('freeze-dialog-{{ $s->id }}').showModal()">Freeze</button>
                    @elseif($s->status === 'frozen')
                        <form method="POST" action="{{ route('tenant.gym.subscriptions.unfreeze', $s) }}" style="margin: 0;">
                            @csrf
                            <button type="submit" class="btn btn-sm btn-secondary">Unfreeze</button>
                        </form>
                    @endif
                    <button type="button" class="btn btn-sm btn-primary" onclick="document.getElementById('renew-dialog-{{ $s->id }}').showModal()">Renew</button>
                </div>
            </div>

            {{-- Freeze Dialog --}}
            <dialog id="freeze-dialog-{{ $s->id }}" style="position: fixed; inset: 50% auto auto 50%; transform: translate(-50%, -50%); width: min(440px, calc(100% - 32px)); max-height: calc(100vh - 32px); overflow: auto; margin: 0; border: none; border-radius: 14px; padding: 24px; color: var(--clr-text); background: var(--clr-surface); box-shadow: var(--shadow-lg);">
                <form method="POST" action="{{ route('tenant.gym.subscriptions.freeze', $s) }}" style="display: flex; flex-direction: column; gap: 14px;">
                    @csrf
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px;">
                        <h3 style="margin: 0; font-size: 17px; font-weight: 700;">Freeze Subscription</h3>
                        <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('freeze-dialog-{{ $s->id }}').close()" aria-label="Close">&times;</button>
                    </div>
                    <p style="margin: 0; font-size: 12.5px; color: var(--clr-muted);">
                        Freezing pauses member check-in for the selected dates and automatically extends the subscription end date by the frozen duration.
                    </p>
                    <div style="display: flex; flex-wrap: wrap; gap: 12px;">
                        <div style="flex: 1 1 180px;">
                            <x-input type="date" name="freeze_start" label="Freeze From" value="{{ date('Y-m-d') }}" required />
                        </div>
                        <div style="flex: 1 1 180px;">
                            <x-input type="date" name="freeze_end" label="Freeze Until" required />
                        </div>
                    </div>
                    <div style="display: flex; justify-content: flex-end; gap: 8px;">
                        <button type="button" class="btn btn-secondary" onclick="document.getElementById('freeze-dialog-{{ $s->id }}').close()">Cancel</button>
                        <button type="submit" class="btn btn-primary">Freeze</button>
                    </div>
                </form>
            </dialog>

            {{-- Renew Dialog --}}
            <dialog id="renew-dialog-{{ $s->id }}" style="position: fixed; inset: 50% auto auto 50%; transform: translate(-50%, -50%); width: min(460px, calc(100% - 32px)); max-height: calc(100vh - 32px); overflow: auto; margin: 0; border: none; border-radius: 14px; padding: 24px; color: var(--clr-text); background: var(--clr-surface); box-shadow: var(--shadow-lg);">
                <form id="renew-form-{{ $s->id }}" method="POST" action="{{ route('tenant.gym.subscriptions.renew', $s) }}" style="display: flex; flex-direction: column; gap: 14px;">
                    @csrf
                    <input type="hidden" name="mpesa_transaction_id" id="renew-mpesa-tx-{{ $s->id }}" value="">
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px;">
                        <h3 style="margin: 0; font-size: 17px; font-weight: 700;">Renew Subscription</h3>
                        <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('renew-dialog-{{ $s->id }}').close()" aria-label="Close">&times;</button>
                    </div>
                    <p style="margin: 0; font-size: 12.5px; color: var(--clr-muted);">
                        Extends the plan by one billing cycle, reactivates access, and resets session credits.
                    </p>
                    <div style="display: flex; flex-direction: column; gap: 12px;">
                        <x-input type="number" id="renew-amount-{{ $s->id }}" name="amount" label="Amount" step="0.01" value="{{ $s->plan?->price }}" oninput="syncRenewSplitSummary({{ $s->id }})" required />
                        <x-input type="select" id="renew-method-{{ $s->id }}" name="method" label="Payment Method" onchange="toggleRenewMpesa({{ $s->id }})" required>
                            <option value="cash">Cash</option>
                            <option value="mpesa">M-Pesa (STK Push / Reference)</option>
                            <option value="split">Split: Cash + M-Pesa</option>
                        </x-input>

                        <div id="renew-split-box-{{ $s->id }}" style="display: none;">
                            <x-input type="number" id="renew-cash-amount-{{ $s->id }}" name="cash_amount" label="Cash Portion (KES)" step="1" min="1" oninput="syncRenewSplitSummary({{ $s->id }})" />
                            <div id="renew-split-summary-{{ $s->id }}" style="font-size: 12px; color: var(--clr-muted); margin-top: 4px;"></div>
                        </div>

                        <div id="renew-mpesa-box-{{ $s->id }}" style="display: none; flex-direction: column; gap: 10px; padding: 12px; border-radius: 10px; background: transparent; box-shadow: var(--shadow-sm);">
                            <x-input type="tel" id="renew-phone-{{ $s->id }}" name="mpesa_phone" label="M-Pesa Phone Number" value="{{ $s->member?->phone }}" placeholder="07XXXXXXXX" />
                            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                <button type="button" class="btn btn-sm btn-primary" id="renew-stk-btn-{{ $s->id }}"
                                        onclick="sendRenewStkPush({{ $s->id }}, '{{ route('tenant.gym.subscriptions.mpesa.stk-push', $s) }}')">
                                    Send STK Push
                                </button>
                                <button type="button" class="btn btn-sm btn-secondary" id="renew-fetch-btn-{{ $s->id }}"
                                        onclick="fetchRenewStkStatus({{ $s->id }})">
                                    Fetch Status
                                </button>
                                <span id="renew-stk-status-{{ $s->id }}" style="font-size: 12px; color: var(--clr-muted); flex: 1 1 100%;"></span>
                            </div>
                        </div>

                        <x-input type="text" id="renew-ref-{{ $s->id }}" name="reference" label="Reference / M-Pesa Receipt (Optional)" />
                    </div>
                    <div style="display: flex; justify-content: flex-end; gap: 8px;">
                        <button type="button" class="btn btn-secondary" onclick="document.getElementById('renew-dialog-{{ $s->id }}').close()">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="renew-submit-{{ $s->id }}">Complete Renewal</button>
                    </div>
                </form>
            </dialog>
        @endforeach
    </div>

    @if($subscriptions->hasPages())
        <div class="card" style="margin-top: 16px; display: flex; justify-content: center; padding: 12px 16px;">
            {{ $subscriptions->links() }}
        </div>
    @endif
@endif

<script>
const renewPollTimers = {};
const renewActiveTxIds = {};
const renewStatusTemplate = @json(route('tenant.gym.subscriptions.mpesa.status', ['transaction' => '__TX__']));
const renewCsrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
@php $gymRenewTenantId = $tenant?->id ?? \App\Services\TenantContext::getTenantId() ?? auth()->user()?->tenant_id; @endphp

function renewStkKeyStorage(subId) {
    return `blepos:gym-renew-stk:{{ $gymRenewTenantId }}:${subId}`;
}

function renewStkIdempotencyKey(subId) {
    const storageKey = renewStkKeyStorage(subId);
    let key = sessionStorage.getItem(storageKey);
    if (!key) {
        key = crypto.randomUUID();
        sessionStorage.setItem(storageKey, key);
    }
    return key;
}

function syncRenewSplitSummary(subId) {
    const methodEl = document.getElementById('renew-method-' + subId);
    const summaryEl = document.getElementById('renew-split-summary-' + subId);
    if (!summaryEl) return;
    if (!methodEl || methodEl.value !== 'split') {
        summaryEl.textContent = '';
        return;
    }
    const total = parseFloat(document.getElementById('renew-amount-' + subId)?.value || '0') || 0;
    const cash = parseFloat(document.getElementById('renew-cash-amount-' + subId)?.value || '0') || 0;
    const mpesa = Math.max(0, total - cash);
    summaryEl.textContent = `Cash: KES ${cash.toFixed(2)} · M-Pesa STK: KES ${mpesa.toFixed(2)}`;
}

function toggleRenewMpesa(subId) {
    const methodEl = document.getElementById('renew-method-' + subId);
    const box = document.getElementById('renew-mpesa-box-' + subId);
    const splitBox = document.getElementById('renew-split-box-' + subId);
    const cashEl = document.getElementById('renew-cash-amount-' + subId);
    const phoneEl = document.getElementById('renew-phone-' + subId);
    if (!methodEl || !box) return;
    const isSplit = methodEl.value === 'split';
    const isMpesa = methodEl.value === 'mpesa' || isSplit;
    if (splitBox) splitBox.style.display = isSplit ? 'block' : 'none';
    if (cashEl) {
        cashEl.required = isSplit;
        if (!isSplit) cashEl.value = '';
    }
    box.style.display = isMpesa ? 'flex' : 'none';
    if (phoneEl) phoneEl.required = isMpesa;
    syncRenewSplitSummary(subId);
}

document.querySelectorAll('form[id^="renew-form-"]').forEach(form => {
    form.addEventListener('submit', function (e) {
        const subId = form.id.replace('renew-form-', '');
        const methodEl = document.getElementById('renew-method-' + subId);
        const txInput = document.getElementById('renew-mpesa-tx-' + subId);
        const refInput = document.getElementById('renew-ref-' + subId);
        const btn = document.getElementById('renew-stk-btn-' + subId);
        if (methodEl && ((methodEl.value === 'mpesa' && !txInput.value && !(refInput && refInput.value.trim())) || (methodEl.value === 'split' && !txInput.value))) {
            e.preventDefault();
            if (btn) btn.click();
        }
    });
});

async function sendRenewStkPush(subId, url) {
    const methodEl = document.getElementById('renew-method-' + subId);
    const phoneEl = document.getElementById('renew-phone-' + subId);
    const amountEl = document.getElementById('renew-amount-' + subId);
    const cashEl = document.getElementById('renew-cash-amount-' + subId);
    const statusEl = document.getElementById('renew-stk-status-' + subId);
    const btn = document.getElementById('renew-stk-btn-' + subId);

    const method = methodEl?.value || 'mpesa';
    const phone = (phoneEl?.value || '').trim();
    const amount = parseFloat(amountEl?.value || '0');
    const cashAmount = parseFloat(cashEl?.value || '0');
    if (!phone) {
        statusEl.textContent = 'Enter a valid M-Pesa phone number.';
        statusEl.style.color = 'var(--industry-primary)';
        return;
    }
    if (!amount || amount <= 0) {
        statusEl.textContent = 'Enter a valid renewal amount.';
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
        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': renewCsrf,
                'Idempotency-Key': renewStkIdempotencyKey(subId),
            },
            body: JSON.stringify({
                phone_number: phone,
                amount: amount,
                method: method === 'split' ? 'split' : 'mpesa',
                cash_amount: method === 'split' ? cashAmount : null,
            }),
        });
        const data = await res.json();
        if (!data.transaction_id || !['initiated', 'unknown', 'confirmed'].includes(data.status)) {
            if (data.status === 'failed' || (res.status === 422 && !data.transaction_id)) sessionStorage.removeItem(renewStkKeyStorage(subId));
            statusEl.textContent = data.customer_message || data.message || 'STK Push failed.';
            statusEl.style.color = '#991b1b';
            window.ActionButtonStates?.failure(btn, 'Retry STK Push');
            return;
        }

        renewActiveTxIds[subId] = data.transaction_id;
        statusEl.textContent = data.customer_message || 'STK Push sent. Waiting for PIN confirmation...';
        statusEl.style.color = 'var(--industry-secondary)';
        pollRenewStkStatus(subId, data.transaction_id);
    } catch (e) {
        statusEl.textContent = 'Network error sending STK Push.';
        statusEl.style.color = '#991b1b';
        window.ActionButtonStates?.failure(btn, 'Retry STK Push');
    }
}

async function fetchRenewStkStatus(subId) {
    const txId = renewActiveTxIds[subId];
    const statusEl = document.getElementById('renew-stk-status-' + subId);
    const btn = document.getElementById('renew-stk-btn-' + subId);
    const fetchBtn = document.getElementById('renew-fetch-btn-' + subId);
    const txInput = document.getElementById('renew-mpesa-tx-' + subId);
    const refInput = document.getElementById('renew-ref-' + subId);
    const form = document.getElementById('renew-form-' + subId);
    if (!txId) {
        statusEl.textContent = 'Send an STK Push first, or enter an M-Pesa receipt in the Reference field below.';
        statusEl.style.color = '#92400e';
        return;
    }
    window.ActionButtonStates?.start(fetchBtn, 'Checking Status…');
    statusEl.textContent = 'Checking M-Pesa status with Safaricom...';
    statusEl.style.color = 'var(--clr-muted)';
    try {
        const res = await fetch(renewStatusTemplate.replace('__TX__', txId) + '?fetch=1', { headers: { 'Accept': 'application/json' } });
        const data = await res.json();
        if (data.transaction_status === 'confirmed') {
            if (renewPollTimers[subId]) clearInterval(renewPollTimers[subId]);
            sessionStorage.removeItem(renewStkKeyStorage(subId));
            txInput.value = txId;
            if (data.provider_receipt && refInput && !refInput.value) refInput.value = data.provider_receipt;
            statusEl.textContent = 'Payment confirmed' + (data.provider_receipt ? ' (M-Pesa Ref: ' + data.provider_receipt + ')' : '') + '! Completing renewal...';
            statusEl.style.color = '#166534';
            window.ActionButtonStates?.success(btn, 'Payment Confirmed ✓');
            window.ActionButtonStates?.success(fetchBtn, 'Payment Confirmed');
            form.submit();
            return;
        }
        if (data.transaction_status === 'failed') {
            if (renewPollTimers[subId]) clearInterval(renewPollTimers[subId]);
            sessionStorage.removeItem(renewStkKeyStorage(subId));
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

function pollRenewStkStatus(subId, txId) {
    renewActiveTxIds[subId] = txId;
    if (renewPollTimers[subId]) {
        clearInterval(renewPollTimers[subId]);
    }
    const statusUrl = renewStatusTemplate.replace('__TX__', txId);
    const statusEl = document.getElementById('renew-stk-status-' + subId);
    const btn = document.getElementById('renew-stk-btn-' + subId);
    const txInput = document.getElementById('renew-mpesa-tx-' + subId);
    const refInput = document.getElementById('renew-ref-' + subId);
    const form = document.getElementById('renew-form-' + subId);

    let attempts = 0;
    renewPollTimers[subId] = setInterval(async () => {
        attempts++;
        if (attempts > 40) {
            clearInterval(renewPollTimers[subId]);
            statusEl.textContent = 'Timed out waiting for M-Pesa confirmation. Click Fetch Status before retrying.';
            statusEl.style.color = '#92400e';
            return;
        }
        try {
            const res = await fetch(statusUrl, { headers: { 'Accept': 'application/json' } });
            if (!res.ok) return;
            const data = await res.json();
            if (data.transaction_status === 'confirmed') {
                clearInterval(renewPollTimers[subId]);
                sessionStorage.removeItem(renewStkKeyStorage(subId));
                txInput.value = txId;
                if (data.provider_receipt && refInput && !refInput.value) {
                    refInput.value = data.provider_receipt;
                }
                statusEl.textContent = 'Payment confirmed' + (data.provider_receipt ? ' (M-Pesa Ref: ' + data.provider_receipt + ')' : '') + '! Completing renewal...';
                statusEl.style.color = '#166534';
                window.ActionButtonStates?.success(btn, 'Payment Confirmed ✓');
                form.submit();
            } else if (data.transaction_status === 'failed' || data.transaction_status === 'timed_out') {
                clearInterval(renewPollTimers[subId]);
                const detail = data.result_description ? ' (' + data.result_description + ')' : '';
                if (data.transaction_status === 'failed') {
                    sessionStorage.removeItem(renewStkKeyStorage(subId));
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
</script>
@endsection
