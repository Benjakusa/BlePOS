@extends('tenant.layout')
@section('title', $job->job_number ?? 'Work Order')
@section('content')
<div id="pj-detail-root">
    @include('tenant.printing.partials.job-detail-body', ['job' => $job])
</div>

@php
    $pjLatestMpesaPayment = $job->jobPayments
        ->where('method', 'mpesa')
        ->sortByDesc('id')
        ->first()
        ?->only(['status', 'kind', 'mpesa_transaction_id']);
@endphp

<script>
const pjStkUrl = @json(route('tenant.printing.jobs.mpesa.stk-push', $job));
const pjStatusTpl = @json(route('tenant.printing.mpesa.status', ['transaction' => '__TX__']));
const pjCsrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
let pjDepositDueKes = {{ round(max(0, $job->deposit_required - $job->deposit_paid) / 100, 2) }};
let pjBalanceDueKes = {{ round(max(0, $job->balance_due) / 100, 2) }};
const pjLatestMpesaPayment = @json($pjLatestMpesaPayment);
function toggleApprovalDeposit() {
    const full = document.getElementById('pj-approval-plan')?.value === 'full';
    const wrap = document.getElementById('pj-deposit-wrap');
    const input = wrap?.querySelector('input');
    if (wrap) wrap.style.display = full ? 'none' : 'block';
    if (input) input.required = !full;
}
let pjPollTimer = null;
let pjActiveTxId = null;
function pjIdempotencyStorageKey() {
    const kind = document.getElementById('pj-pay-kind')?.value || 'deposit';
    const amount = Math.round((parseFloat(document.getElementById('pj-pay-amount')?.value || '0') || 0) * 100);
    const phone = (document.getElementById('pj-mpesa-phone')?.value || '').replace(/\D/g, '');
    return `blepos:print-job-stk:{{ $job->id }}:${kind}:${amount}:${phone}`;
}

function pjIdempotencyKey() {
    const storageKey = pjIdempotencyStorageKey();
    let key = sessionStorage.getItem(storageKey);
    if (!key) {
        key = crypto.randomUUID();
        sessionStorage.setItem(storageKey, key);
    }
    return key;
}

function clearPjIdempotencyKeys(kind) {
    const prefix = `blepos:print-job-stk:{{ $job->id }}:${kind}:`;
    for (let index = sessionStorage.length - 1; index >= 0; index--) {
        const key = sessionStorage.key(index);
        if (key?.startsWith(prefix) || key === `blepos:print-job-stk:{{ $job->id }}:${kind}`) sessionStorage.removeItem(key);
    }
}

function syncPayAmount() {
    const kind = document.getElementById('pj-pay-kind')?.value;
    const amt = document.getElementById('pj-pay-amount');
    if (!amt) return;
    amt.value = (kind === 'deposit' && pjDepositDueKes > 0) ? pjDepositDueKes : pjBalanceDueKes;
}

function togglePjMpesa() {
    const method = document.getElementById('pj-pay-method')?.value;
    const mpesaBox = document.getElementById('pj-mpesa-box');
    const offlineBtn = document.getElementById('pj-offline-submit');
    const refWrap = document.getElementById('pj-ref-wrap');
    const isMpesa = method === 'mpesa';
    const isSplit = method === 'split';
    if (mpesaBox) mpesaBox.style.display = isMpesa ? 'flex' : 'none';
    if (offlineBtn) offlineBtn.style.display = isMpesa ? 'none' : 'inline-flex';
    if (offlineBtn) {
        offlineBtn.textContent = isSplit ? 'Record Cash Portion' : 'Record Payment';
        offlineBtn.dataset.successLabel = isSplit ? 'Cash Portion Recorded' : 'Payment Recorded';
    }
    if (refWrap) refWrap.style.display = isMpesa ? 'none' : 'block';
    const amountHint = document.getElementById('pj-pay-amount-hint');
    if (amountHint) amountHint.textContent = isSplit ? 'Enter the cash portion to record now. Then select M-Pesa for the remaining job balance.' : '';
}

function showPrintPaymentReceipt(data, statusEl) {
    statusEl.textContent = 'Payment confirmed (M-Pesa Ref: ' + (data.provider_receipt || 'OK') + '). ';
    statusEl.style.color = 'var(--clr-green)';
    if (data.receipt_url) {
        const link = document.createElement('a');
        link.href = data.receipt_url;
        link.target = '_blank';
        link.rel = 'noopener';
        link.textContent = 'Open customer receipt';
        statusEl.appendChild(link);
    }
}

async function sendJobStkPush() {
    const kind = document.getElementById('pj-pay-kind')?.value || 'deposit';
    const amount = parseFloat(document.getElementById('pj-pay-amount')?.value || '0');
    const phone = (document.getElementById('pj-mpesa-phone')?.value || '').trim();
    const statusEl = document.getElementById('pj-stk-status');
    const btn = document.getElementById('pj-stk-btn');

    if (!phone) {
        statusEl.textContent = 'Enter an M-Pesa phone number.';
        statusEl.style.color = 'var(--clr-red)';
        return;
    }
    if (!amount || amount <= 0) {
        statusEl.textContent = 'Enter a valid amount.';
        statusEl.style.color = 'var(--clr-red)';
        return;
    }

    window.ActionButtonStates?.start(btn, 'Sending STK Push…');
    statusEl.textContent = 'Sending STK Push...';
    statusEl.style.color = 'var(--clr-muted)';

    try {
        const res = await fetch(pjStkUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': pjCsrf, 'Idempotency-Key': pjIdempotencyKey() },
            body: JSON.stringify({ kind: kind, amount_kes: amount, phone_number: phone }),
        });
        const data = await res.json();
        if (!data.transaction_id || !['initiated', 'unknown', 'confirmed'].includes(data.status)) {
            if (data.status === 'failed' || (res.status === 422 && !data.transaction_id)) clearPjIdempotencyKeys(kind);
            statusEl.textContent = data.customer_message || 'STK Push failed.';
            statusEl.style.color = 'var(--clr-red)';
            window.ActionButtonStates?.failure(btn, 'Retry STK Push');
            return;
        }
        pjActiveTxId = data.transaction_id;
        statusEl.textContent = data.customer_message || 'STK Push sent. Waiting for PIN confirmation...';
        statusEl.style.color = 'var(--clr-blue)';
        pollJobStkStatus(data.transaction_id);
    } catch (e) {
        statusEl.textContent = 'Network error sending STK Push.';
        statusEl.style.color = 'var(--clr-red)';
        window.ActionButtonStates?.failure(btn, 'Retry STK Push');
    }
}

async function fetchJobStkStatus() {
    const statusEl = document.getElementById('pj-stk-status');
    const btn = document.getElementById('pj-stk-btn');
    const fetchBtn = document.getElementById('pj-fetch-btn');
    if (!pjActiveTxId) {
        statusEl.textContent = 'Send an STK Push first before clicking Fetch Status.';
        statusEl.style.color = 'var(--clr-warning)';
        return;
    }
    window.ActionButtonStates?.start(fetchBtn, 'Checking Status…');
    statusEl.textContent = 'Checking M-Pesa status with Safaricom...';
    statusEl.style.color = 'var(--clr-muted)';
    try {
        const res = await fetch(pjStatusTpl.replace('__TX__', pjActiveTxId) + '?fetch=1', { headers: { 'Accept': 'application/json' } });
        const data = await res.json();
        if (data.transaction_status === 'confirmed') {
            if (pjPollTimer) clearInterval(pjPollTimer);
            clearPjIdempotencyKeys(document.getElementById('pj-pay-kind')?.value || 'deposit');
            showPrintPaymentReceipt(data, statusEl);
            window.ActionButtonStates?.success(btn, 'Payment confirmed ✓');
            window.ActionButtonStates?.success(fetchBtn, 'Payment Confirmed');
            return;
        }
        if (data.transaction_status === 'failed') {
            if (pjPollTimer) clearInterval(pjPollTimer);
            clearPjIdempotencyKeys(document.getElementById('pj-pay-kind')?.value || 'deposit');
            statusEl.textContent = data.message || ('M-Pesa payment failed' + (data.result_description ? ': ' + data.result_description : '') + '. Click Resend STK Prompt.');
            statusEl.style.color = 'var(--clr-red)';
            window.ActionButtonStates?.failure(btn, 'Retry STK Push');
            window.ActionButtonStates?.success(fetchBtn, 'Status Checked', false);
            return;
        }
        statusEl.textContent = data.message || 'Still awaiting M-Pesa confirmation.';
        statusEl.style.color = 'var(--clr-warning)';
        window.ActionButtonStates?.reset(fetchBtn);
    } catch (e) {
        statusEl.textContent = 'Could not check M-Pesa status right now.';
        statusEl.style.color = 'var(--clr-red)';
        window.ActionButtonStates?.failure(fetchBtn, 'Try Again');
    }
}

function pollJobStkStatus(txId) {
    pjActiveTxId = txId;
    if (pjPollTimer) clearInterval(pjPollTimer);
    const url = pjStatusTpl.replace('__TX__', txId);
    const statusEl = document.getElementById('pj-stk-status');
    const btn = document.getElementById('pj-stk-btn');
    let attempts = 0;

    pjPollTimer = setInterval(async () => {
        attempts++;
        if (attempts > 40) {
            clearInterval(pjPollTimer);
            statusEl.textContent = 'Timed out waiting for M-Pesa confirmation. Click Fetch Status before retrying.';
            statusEl.style.color = 'var(--clr-warning)';
            return;
        }
        try {
            const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
            if (!res.ok) return;
            const data = await res.json();
            if (data.transaction_status === 'confirmed') {
                clearInterval(pjPollTimer);
                clearPjIdempotencyKeys(document.getElementById('pj-pay-kind')?.value || 'deposit');
                showPrintPaymentReceipt(data, statusEl);
                window.ActionButtonStates?.success(btn, 'Payment confirmed ✓');
            } else if (data.transaction_status === 'failed' || data.transaction_status === 'timed_out') {
                clearInterval(pjPollTimer);
                const detail = data.result_description ? ' (' + data.result_description + ')' : '';
                if (data.transaction_status === 'failed') {
                    clearPjIdempotencyKeys(document.getElementById('pj-pay-kind')?.value || 'deposit');
                    statusEl.textContent = 'M-Pesa payment failed' + detail + '. Click Resend STK Prompt to try again.';
                    statusEl.style.color = 'var(--clr-red)';
                    window.ActionButtonStates?.failure(btn, 'Retry STK Push');
                } else {
                    statusEl.textContent = 'M-Pesa confirmation timed out' + detail + '. Click Fetch Status to query Safaricom.';
                    statusEl.style.color = 'var(--clr-warning)';
                }
            }
        } catch (e) {}
    }, 2500);
}

// Restore an in-flight operation from persisted payment/transaction state after refresh.
if (pjLatestMpesaPayment?.status === 'pending' && pjLatestMpesaPayment.mpesa_transaction_id) {
    const kindSelect = document.getElementById('pj-pay-kind');
    if (kindSelect) kindSelect.value = pjLatestMpesaPayment.kind;
    const methodSelect = document.getElementById('pj-pay-method');
    if (methodSelect) methodSelect.value = 'mpesa';
    togglePjMpesa();
    const statusEl = document.getElementById('pj-stk-status');
    const sendBtn = document.getElementById('pj-stk-btn');
    if (statusEl) {
        statusEl.textContent = 'An M-Pesa payment is awaiting confirmation. Checking its current status…';
        statusEl.style.color = 'var(--clr-warning)';
    }
    window.ActionButtonStates?.start(sendBtn, 'Waiting for M-Pesa confirmation…');
    pollJobStkStatus(pjLatestMpesaPayment.mpesa_transaction_id);
} else if (pjLatestMpesaPayment?.status === 'failed') {
    clearPjIdempotencyKeys(pjLatestMpesaPayment.kind);
}

let pjFeedbackTimer = null;
function schedulePjFeedbackAutoDismiss() {
    if (pjFeedbackTimer) clearTimeout(pjFeedbackTimer);
    const alertEl = document.querySelector('#pj-action-feedback .alert-success');
    if (!alertEl) return;
    const dismissDelay = window.BleMotion?.duration('--delay-toast-dismiss') ?? 6000;
    const removeDelay = window.BleMotion?.duration('--dur-base') ?? 220;
    pjFeedbackTimer = setTimeout(() => {
        alertEl.classList.add('motion-closing');
        setTimeout(() => alertEl.remove(), removeDelay);
    }, dismissDelay);
}

function showPjActionError(messages) {
    const feedback = document.getElementById('pj-action-feedback');
    if (!feedback) return;
    const list = Array.isArray(messages) ? messages.filter(Boolean) : [messages];
    const box = document.createElement('div');
    box.className = 'alert alert-danger';
    const ul = document.createElement('ul');
    ul.style.margin = '0';
    ul.style.paddingLeft = '18px';
    (list.length ? list : ['Action could not be completed.']).forEach(msg => {
        const li = document.createElement('li');
        li.textContent = String(msg);
        ul.appendChild(li);
    });
    box.appendChild(ul);
    feedback.replaceChildren(box);
}

function extractPjErrorMessages(data) {
    if (data?.errors && typeof data.errors === 'object') {
        const flat = Object.values(data.errors).flat().filter(Boolean);
        if (flat.length) return flat;
    }
    return [data?.message || 'Action could not be completed.'];
}

document.getElementById('pj-detail-root')?.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('form[data-pj-async-form]')) return;
    event.preventDefault();
    if (form.dataset.pjInFlight === '1') return;

    const btn = event.submitter instanceof HTMLButtonElement || event.submitter instanceof HTMLInputElement
        ? event.submitter
        : form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
    form.dataset.pjInFlight = '1';
    if (btn) btn.disabled = true;

    try {
        const res = await fetch(form.action, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': pjCsrf,
            },
            body: new FormData(form),
        });
        const contentType = res.headers.get('content-type') || '';
        if (!contentType.includes('application/json')) {
            if (res.redirected && res.url) {
                window.location.assign(res.url);
                return;
            }
            window.location.reload();
            return;
        }
        const data = await res.json();
        if (!res.ok || !data.success) {
            showPjActionError(extractPjErrorMessages(data));
            if (window.ActionButtonStates) window.ActionButtonStates.failure(btn, btn?.dataset.retryLabel || 'Try Again');
            else if (btn) btn.disabled = false;
            delete form.dataset.pjInFlight;
            return;
        }
        if (data.redirect_url) {
            window.ActionButtonStates?.success(btn, btn?.dataset.successLabel || 'Completed ✓');
            window.location.assign(data.redirect_url);
            return;
        }
        if (typeof data.html === 'string') {
            const root = document.getElementById('pj-detail-root');
            if (root) root.innerHTML = data.html;
            if (data.deposit_due_kes !== undefined) pjDepositDueKes = Number(data.deposit_due_kes) || 0;
            if (data.balance_due_kes !== undefined) pjBalanceDueKes = Number(data.balance_due_kes) || 0;
            window.BleInputInit?.();
            togglePjMpesa();
            schedulePjFeedbackAutoDismiss();
        }
    } catch (_) {
        showPjActionError('Network error while performing action. Please try again.');
        if (window.ActionButtonStates) window.ActionButtonStates.failure(btn, btn?.dataset.retryLabel || 'Try Again');
        else if (btn) btn.disabled = false;
        delete form.dataset.pjInFlight;
    }
});
</script>
@endsection
