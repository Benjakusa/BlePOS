@extends('platform.layout')

@section('title', 'Invoice ' . $invoice->invoice_number)

@push('styles')
<style>
    .platform-invoice-layout{display:grid;grid-template-columns:minmax(0,2fr) minmax(280px,1fr);gap:20px;min-width:0}
    .platform-invoice-layout>div,.platform-invoice-layout .panel{min-width:0;max-width:100%}
    .platform-invoice-table-scroll{max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
    .platform-invoice-items-table{min-width:560px}
    .platform-invoice-payments-table{min-width:900px}
    .platform-invoice-header{align-items:flex-start;gap:12px}
    .platform-invoice-header>div{min-width:0}
    .platform-invoice-header>div:last-child{display:flex;flex-wrap:wrap;justify-content:flex-end}
    .platform-invoice-layout input{max-width:100%;min-width:0}
    @media(max-width:1000px){.platform-invoice-layout{grid-template-columns:minmax(0,1fr)}}
    @media(max-width:700px){.platform-invoice-header>div:last-child{width:100%;justify-content:flex-start}.platform-invoice-header .btn{flex:1}.platform-invoice-layout .panel{padding:14px}}
</style>
@endpush

@section('content')
<header class="platform-invoice-header">
    <div>
        <h1>Invoice <code>{{ $invoice->invoice_number }}</code></h1>
        <div class="muted">Issued to {{ $invoice->tenant->name }} on {{ $invoice->created_at->format('Y-m-d') }}</div>
    </div>
    <div style="display: flex; gap: 8px;">
        <a href="{{ route('platform.invoices.index') }}" class="btn secondary">Back to Invoices</a>
        @if($invoice->amount_paid == '0.00' && !in_array($invoice->status, ['voided', 'cancelled'], true) && auth('platform')->user()->hasPermission('platform.billing.subscriptions.manage'))
            <form method="POST" action="{{ route('platform.invoices.void', $invoice) }}" data-motion-confirm="Void this unpaid invoice?" style="display: inline;">
                @csrf
                <input type="hidden" name="reason" value="Voided by billing administrator">
                <button type="submit" class="btn" style="background: #dc2626;">Void Invoice</button>
            </form>
        @endif
    </div>
</header>

@if(session('notice'))
    <div class="notice" role="alert">{{ session('notice') }}</div>
@endif

@if ($errors->any())
    <div class="notice" style="background: transparent; color: var(--clr-red); box-shadow: var(--shadow-sm);" role="alert">
        <strong>Please check the errors:</strong>
        <ul style="margin: 8px 0 0; padding-left: 20px;">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="platform-invoice-layout">
    <div>
        <div class="panel" style="margin-bottom: 20px;">
            <h2>Invoice Line Items</h2>
            <div class="platform-invoice-table-scroll" role="region" aria-label="Invoice line items" tabindex="0"><table class="platform-invoice-items-table" style="width: 100%; border-collapse: collapse; margin-top: 12px;">
                <thead>
                    <tr style="border-bottom: 2px solid #e4e4e7;">
                        <th style="text-align: left; padding: 8px;">Description</th>
                        <th style="text-align: center; padding: 8px;">Quantity</th>
                        <th style="text-align: right; padding: 8px;">Unit Price</th>
                        <th style="text-align: right; padding: 8px;">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($invoice->items as $item)
                        <tr style="border-bottom: 1px solid #f4f4f5;">
                            <td style="padding: 10px 8px;">{{ $item->description }}</td>
                            <td style="text-align: center; padding: 10px 8px;">{{ $item->quantity }}</td>
                            <td style="text-align: right; padding: 10px 8px;">{{ $invoice->currency }} {{ number_format((float) $item->unit_price, 2) }}</td>
                            <td style="text-align: right; padding: 10px 8px; font-weight: 500;">{{ $invoice->currency }} {{ number_format((float) $item->amount, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="3" style="text-align: right; padding: 8px; color: #64748b;">Subtotal (excl. VAT):</td>
                        <td style="text-align: right; padding: 8px; font-weight: 600;">{{ $invoice->currency }} {{ number_format((float) $invoice->subtotal, 2) }}</td>
                    </tr>
                    <tr>
                        <td colspan="3" style="text-align: right; padding: 8px; color: #64748b;">Kenyan VAT ({{ $invoice->tax_rate }}%):</td>
                        <td style="text-align: right; padding: 8px; font-weight: 600;">{{ $invoice->currency }} {{ number_format((float) $invoice->tax_amount, 2) }}</td>
                    </tr>
                    <tr style="border-top: 2px solid #e4e4e7; font-size: 16px;">
                        <td colspan="3" style="text-align: right; padding: 10px 8px; font-weight: bold;">Total Amount:</td>
                        <td style="text-align: right; padding: 10px 8px; font-weight: bold;">{{ $invoice->currency }} {{ number_format((float) $invoice->total_amount, 2) }}</td>
                    </tr>
                    <tr>
                        <td colspan="3" style="text-align: right; padding: 8px; color: var(--clr-green);">Amount Paid:</td>
                        <td style="text-align: right; padding: 8px; font-weight: 600; color: var(--clr-green);">{{ $invoice->currency }} {{ number_format((float) $invoice->amount_paid, 2) }}</td>
                    </tr>
                    <tr style="font-size: 16px; border-top: 1px dashed #d4d4d8;">
                        <td colspan="3" style="text-align: right; padding: 10px 8px; font-weight: bold; color: #b45309;">Balance Due:</td>
                        <td style="text-align: right; padding: 10px 8px; font-weight: bold; color: #b45309;">{{ $invoice->currency }} {{ number_format((float) $invoice->amount_due, 2) }}</td>
                    </tr>
                </tfoot>
            </table></div>
        </div>

        <div class="panel" style="margin-bottom: 20px;">
            <h2>Payment Ledger</h2>
            <div class="platform-invoice-table-scroll" role="region" aria-label="Payment ledger" tabindex="0"><table class="platform-invoice-payments-table" style="width: 100%; border-collapse: collapse; margin-top: 12px;">
                <thead>
                    <tr style="border-bottom: 1px solid #e4e4e7;">
                        <th style="text-align: left; padding: 8px;">Reference</th>
                        <th style="text-align: left; padding: 8px;">Method</th>
                        <th style="text-align: right; padding: 8px;">Amount</th>
                        <th style="text-align: left; padding: 8px;">Gateway / Receipt Ref</th>
                        <th style="text-align: left; padding: 8px;">Paid At</th>
                        <th style="text-align: center; padding: 8px;">Status</th>
                        <th style="text-align: right; padding: 8px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($invoice->payments as $payment)
                        <tr style="border-bottom: 1px solid #f4f4f5;">
                            <td style="padding: 8px;"><code>{{ $payment->payment_reference }}</code></td>
                            <td style="padding: 8px;">{{ strtoupper($payment->payment_method) }}</td>
                            <td style="text-align: right; padding: 8px; font-weight: 600;">{{ $payment->currency }} {{ number_format((float) $payment->amount, 2) }}</td>
                            <td style="padding: 8px;"><code>{{ $payment->gateway_reference ?? '—' }}</code></td>
                            <td style="padding: 8px;">{{ $payment->paid_at?->format('Y-m-d H:i') ?? '—' }}</td>
                            <td style="text-align: center; padding: 8px;"><span class="badge">{{ strtoupper($payment->status) }}</span></td>
                            <td style="text-align: right; padding: 8px;">
                                @if($payment->status === 'pending' && $payment->payment_method === 'bank_transfer' && auth('platform')->user()->hasPermission('platform.billing.subscriptions.manage'))
                                    <button type="button" class="btn secondary" style="padding: 4px 8px; font-size: 12px;" data-open-dialog="bank-reconcile-{{ $payment->id }}">Reconcile</button>
                                    <dialog id="bank-reconcile-{{ $payment->id }}" style="position: fixed; inset: 50% auto auto 50%; transform: translate(-50%, -50%); width: min(460px, calc(100% - 32px)); max-height: calc(100vh - 32px); overflow: auto; margin: 0; border: none; border-radius: 14px; padding: 24px; color: var(--clr-text); background: var(--clr-surface); box-shadow: var(--shadow-lg);">
                                        <form method="POST" action="{{ route('platform.invoices.payment.reconcile', [$invoice, $payment]) }}">
                                            @csrf
                                            <input type="hidden" name="payment_id" value="{{ $payment->id }}">
                                            <h2 style="margin: 0 0 8px;">Confirm bank transfer</h2>
                                            <p class="muted" style="margin: 0 0 16px;">Enter the bank reference for this payment. It must match the reference submitted by the tenant.</p>
                                            <label for="bank-reference-{{ $payment->id }}" style="display: block; font-weight: 600; margin-bottom: 6px;">Bank reference number</label>
                                            <input id="bank-reference-{{ $payment->id }}" name="evidence_reference" value="{{ old('payment_id') == $payment->id ? old('evidence_reference') : '' }}" required minlength="4" maxlength="128" autocomplete="off" style="width: 100%; margin-bottom: 18px;">
                                            <div style="display: flex; justify-content: flex-end; gap: 8px;">
                                                <button type="button" class="btn secondary" data-close-dialog="bank-reconcile-{{ $payment->id }}">Cancel</button>
                                                <button type="submit" class="btn">Confirm reference</button>
                                            </div>
                                        </form>
                                    </dialog>
                                @elseif($payment->status === 'pending' && in_array($payment->payment_method, ['mpesa_paybill', 'card'], true) && auth('platform')->user()->hasPermission('platform.billing.subscriptions.manage'))
                                    <form method="POST" action="{{ route('platform.invoices.payment.reconcile', [$invoice, $payment]) }}" style="display: inline-flex; gap: 6px; align-items: center;">
                                        @csrf
                                        <input name="evidence_reference" placeholder="Verified receipt / ref" required minlength="4" maxlength="128">
                                        <button type="submit" class="btn secondary" style="padding: 4px 8px; font-size: 12px;">Reconcile</button>
                                    </form>
                                @elseif($payment->status === 'pending' && $payment->payment_method === 'mpesa')
                                    <span class="muted" style="font-size: 11px;">Awaiting M-Pesa callback</span>
                                @endif
                                @if(bccomp((string) $payment->refundableBalance(), '0.00', 2) > 0 && auth('platform')->user()->hasPermission('platform.billing.subscriptions.manage'))
                                    <form method="POST" action="{{ route('platform.invoices.refund', [$invoice, $payment]) }}" style="display: inline;" data-motion-confirm="Process refund of {{ $payment->currency }} {{ $payment->refundableBalance() }}?">
                                        @csrf
                                        <input type="hidden" name="amount" value="{{ $payment->refundableBalance() }}">
                                        <input type="hidden" name="reason" value="Customer refund request">
                                        <button type="submit" class="btn secondary" style="color: #dc2626; padding: 4px 8px; font-size: 12px;">Refund ({{ $payment->currency }} {{ $payment->refundableBalance() }})</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" style="text-align: center; padding: 16px;" class="muted">No payments recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table></div>
        </div>

        @if($invoice->dunningEvents->isNotEmpty())
            <div class="panel">
                <h2>Dunning Reminders & Escalations</h2>
                <ul style="padding-left: 20px; margin-top: 10px;">
                    @foreach($invoice->dunningEvents as $event)
                        <li style="margin-bottom: 6px;">
                            <strong>{{ strtoupper($event->stage) }}</strong> via {{ $event->channel }} on {{ $event->triggered_at->format('Y-m-d H:i') }}
                            <span class="badge" style="font-size: 11px;">{{ $event->status }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>

    <div>
        <div class="panel" style="margin-bottom: 20px;">
            <h3>Invoice Details</h3>
            <p><strong>Tenant:</strong> {{ $invoice->tenant->name }}</p>
            <p><strong>Status:</strong> <span class="badge">{{ strtoupper($invoice->status) }}</span></p>
            <p><strong>Due Date:</strong> {{ $invoice->due_date?->format('Y-m-d') }}</p>
            <p><strong>Period:</strong> {{ $invoice->period_start?->format('Y-m-d') }} to {{ $invoice->period_end?->format('Y-m-d') }}</p>
            @if($invoice->subscription)
                <p><strong>Plan:</strong> {{ $invoice->subscription->plan->name }} ({{ $invoice->subscription->billing_cycle }})</p>
            @endif
        </div>

        <div class="panel" style="margin-bottom: 20px; background: transparent; box-shadow: var(--shadow-sm);">
            <h3 style="color: var(--clr-muted);">eTIMS Fiscalisation</h3>
            <p style="font-size: 13px; color: #78350f;">
                Kenyan statutory compliance requirement (Annex A, 8.7).
            </p>
            <p><strong>Status:</strong> <span class="badge" style="background: transparent; color: var(--clr-muted); box-shadow: var(--shadow-sm);">BLOCKED-ON-CERTIFICATION</span></p>
            <p style="font-size: 12px; color: #78350f; margin-bottom: 0;">
                Platform invoice fiscalisation under sangoPOS platform PIN is held until regulatory sandbox certification completes.
            </p>
        </div>

        @if($invoice->amount_due > 0 && !in_array($invoice->status, ['voided', 'cancelled'], true) && auth('platform')->user()->hasPermission('platform.billing.subscriptions.manage'))
            <div class="panel">
                <h3>Send M-Pesa STK Push</h3>
                <p class="muted" style="font-size: 12px;">Send a request for the full outstanding balance. The invoice is settled only after the provider confirms payment.</p>
                <form method="POST" action="{{ route('platform.invoices.payment.stk', $invoice) }}" class="form" style="margin-top: 12px; display: flex; flex-direction: column; gap: 12px;">
                    @csrf
                    <x-input type="tel" name="phone_number" label="Customer M-Pesa Phone" :value="old('phone_number', $invoice->tenant->owner_phone)" placeholder="0712345678" required />
                    <button type="submit">Send STK for {{ $invoice->currency }} {{ number_format((float) $invoice->amount_due, 2) }}</button>
                </form>

                <hr style="margin: 18px 0; border: 0; border-top: 1px solid var(--clr-border);">
                <h3>Record Payment</h3>
                <form method="POST" action="{{ route('platform.invoices.payment', $invoice) }}" class="form" style="margin-top: 12px; display: flex; flex-direction: column; gap: 12px;">
                    @csrf
                    <x-input type="number" step="0.01" min="0.01" :max="$invoice->amount_due" name="amount" :label="'Amount (' . $invoice->currency . ')'" :value="$invoice->amount_due" required />

                    <x-input type="select" name="payment_method" label="Payment Method">
                        <option value="bank_transfer">Bank Transfer (EFT/RTGS)</option>
                        <option value="mpesa">M-Pesa Express / Paybill</option>
                        <option value="card">Card (Visa/Mastercard)</option>
                        <option value="manual">Manual / Offline Entry</option>
                    </x-input>

                    <x-input name="gateway_reference" label="Gateway / Transaction Ref" placeholder="e.g. QED9876543" />

                    <x-input type="textarea" name="notes" label="Notes" rows="2" />

                    <button type="submit" style="margin-top: 8px;">Record Payment</button>
                </form>
            </div>
        @endif
    </div>
</div>
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    document.addEventListener('click', function (event) {
        const openButton = event.target.closest('[data-open-dialog]');
        if (openButton) {
            document.getElementById(openButton.dataset.openDialog)?.showModal();
            return;
        }

        const closeButton = event.target.closest('[data-close-dialog]');
        if (closeButton) document.getElementById(closeButton.dataset.closeDialog)?.close();
    });
    @if($errors->has('evidence_reference') && old('payment_id'))
        const reopenDialog = function () { document.getElementById(@json('bank-reconcile-'.old('payment_id')))?.showModal(); };
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', reopenDialog);
        else reopenDialog();
    @endif
</script>
@endsection
