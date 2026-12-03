@extends('tenant.layout')

@section('title', 'Invoice '.$invoice->invoice_number)

@push('styles')
<style>
    .invoice-wrap{width:100%;max-width:1000px;min-width:0;margin:0 auto;color:var(--clr-text)}
    .invoice-toolbar{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:18px;flex-wrap:wrap}
    .invoice-paper{position:relative;width:210mm;max-width:100%;min-width:0;box-sizing:border-box;min-height:297mm;margin:0 auto;background:var(--clr-surface);border:1px solid var(--clr-border);border-radius:var(--radius-lg);box-shadow:var(--shadow-lg);overflow:hidden}
    .invoice-watermark{position:absolute;z-index:2;left:50%;top:52%;transform:translate(-50%,-50%) rotate(-28deg);font-size:clamp(50px,10vw,112px);line-height:1;font-weight:900;letter-spacing:.12em;white-space:nowrap;pointer-events:none;user-select:none;border:8px solid currentColor;padding:10px 24px;border-radius:12px;opacity:.15}
    .invoice-watermark-unpaid{color:var(--clr-red)}.invoice-watermark-paid{color:var(--clr-green)}
    .invoice-top{padding:34px 40px;background:#fff;color:var(--clr-text);border-bottom:3px solid var(--clr-green);display:flex;justify-content:space-between;gap:24px;flex-wrap:wrap}
    .invoice-brand-lockup{display:flex;align-items:center;gap:12px}.invoice-brand-mark{width:38px;height:38px;--clr-brand-mark:#0EA5E9}.invoice-brand{font-size:27px;font-weight:800;letter-spacing:-.04em;color:var(--clr-green-active)}.invoice-brand small{display:block;font-size:12px;font-weight:500;letter-spacing:.02em;color:var(--clr-muted);margin-top:5px}
    .invoice-heading{text-align:right}.invoice-heading h1{font-size:30px;letter-spacing:.08em;margin:0 0 8px;color:var(--clr-blue)}.invoice-number{font-size:14px;color:var(--clr-muted)}
    .invoice-body,.invoice-bottom{position:relative;z-index:1}.invoice-body{padding:34px 40px}.invoice-parties{display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-bottom:32px}.invoice-label{text-transform:uppercase;letter-spacing:.12em;color:var(--clr-muted);font-size:10px;font-weight:800;margin-bottom:10px}.invoice-party strong{display:block;font-size:16px;margin-bottom:5px}.invoice-party p{margin:0;color:var(--clr-muted);font-size:13px;line-height:1.65}
    .invoice-facts{display:flex;gap:30px;flex-wrap:wrap;margin-bottom:30px}.invoice-fact span{display:block;color:var(--clr-muted);font-size:11px;margin-bottom:5px}.invoice-fact strong{font-size:13px}
    .invoice-table-scroll{width:100%;max-width:100%;margin-bottom:22px;overflow-x:auto;-webkit-overflow-scrolling:touch}.invoice-lines{width:100%;min-width:540px;border-collapse:collapse}.invoice-lines th{background:var(--clr-header-tint);color:var(--clr-text);font-size:10px;text-transform:uppercase;letter-spacing:.09em;text-align:left;padding:12px;border-bottom:2px solid var(--clr-green)}.invoice-lines td{padding:15px 12px;border-bottom:1px solid var(--clr-border);font-size:13px}.invoice-lines th:last-child,.invoice-lines td:last-child{text-align:right}.invoice-lines th:nth-child(2),.invoice-lines td:nth-child(2){text-align:center}
    .invoice-summary{width:min(360px,100%);margin-left:auto}.invoice-summary div{display:flex;justify-content:space-between;padding:7px 0;color:var(--clr-muted);font-size:13px}.invoice-summary .grand{border-top:1px solid var(--clr-border);margin-top:7px;padding-top:14px;color:var(--clr-text);font-size:15px;font-weight:700}.invoice-summary .due{color:var(--clr-green-active);font-size:18px;font-weight:800}
    .invoice-note{margin-top:25px;padding:15px 17px;background:var(--clr-header-tint);border-radius:var(--radius-md);color:var(--clr-muted);font-size:12px;line-height:1.6}.invoice-bottom{border-top:1px solid var(--clr-border);padding:18px 40px;color:var(--clr-muted);font-size:11px;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap}
    .invoice-pay{min-width:0;margin-top:20px;padding:24px;background:color-mix(in srgb,var(--clr-green) 8%,var(--clr-surface));border:1px solid color-mix(in srgb,var(--clr-green) 35%,var(--clr-border));border-radius:var(--radius-lg)}.invoice-pay h2{font-size:17px;margin:0 0 5px}.invoice-pay p{font-size:12px;color:var(--clr-muted);margin:0 0 16px}.invoice-pay-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));align-items:end;gap:12px}.invoice-pay-form label{display:block;font-size:11px;font-weight:700;color:var(--clr-text);margin-bottom:5px}.invoice-pay-form>div,.invoice-pay-form input,.invoice-pay-form select{min-width:0;max-width:100%}.invoice-pay-form input,.invoice-pay-form select{width:100%;min-height:40px;border:1px solid var(--clr-border);border-radius:var(--radius-sm);padding:8px 10px;background:var(--clr-surface);color:var(--clr-text)}
    .invoice-history{min-width:0;margin-top:22px}.invoice-history h2{font-size:15px}.invoice-history-scroll{max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}.invoice-history table{width:100%;min-width:620px;border-collapse:collapse}.invoice-history th,.invoice-history td{text-align:left;padding:10px;border-bottom:1px solid var(--clr-border);font-size:12px}
    @media(max-width:700px){.invoice-top,.invoice-body{padding:20px 16px}.invoice-heading{text-align:left}.invoice-parties{grid-template-columns:minmax(0,1fr)}.invoice-pay{padding:18px 14px}.invoice-pay-form{grid-template-columns:minmax(0,1fr)}.invoice-bottom{padding:16px}.invoice-summary{max-width:100%}.invoice-summary div{gap:12px;flex-wrap:wrap}.invoice-summary strong{text-align:right;overflow-wrap:anywhere}}
    @page{size:A4 portrait;margin:12mm}
    @media print{html,body{background:#fff!important}.app-shell{display:block!important}.sidebar,.top-bar,.invoice-toolbar,.invoice-pay,.invoice-history,.page-body>.alert,.invoice-wrap>.alert{display:none!important}.main-content,.page-body{padding:0!important;margin:0!important}.invoice-wrap{width:100%;max-width:none;margin:0}.invoice-paper{width:100%;min-height:273mm;border:0;border-radius:0;box-shadow:none;overflow:visible;break-inside:avoid}.invoice-watermark{opacity:.18;print-color-adjust:exact;-webkit-print-color-adjust:exact}.invoice-top,.invoice-lines th{print-color-adjust:exact;-webkit-print-color-adjust:exact}}
</style>
@endpush

@section('content')
<div class="invoice-wrap">
    <div class="invoice-toolbar">
        <a href="{{ route('tenant.subscription.index') }}" class="btn btn-secondary"><i class="bi bi-arrow-left"></i> Billing</a>
        <button type="button" class="btn btn-secondary" data-print-invoice><i class="bi bi-printer"></i> Print / Save PDF</button>
    </div>

    @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif

    <article class="invoice-paper">
        <div class="invoice-watermark {{ $invoice->isPaid() ? 'invoice-watermark-paid' : 'invoice-watermark-unpaid' }}" aria-label="{{ $invoice->isPaid() ? 'Paid' : 'Not paid' }} status watermark">{{ $invoice->isPaid() ? 'PAID' : 'NOT PAID' }}</div>
        <header class="invoice-top">
            <div class="invoice-brand-lockup"><x-brand-mark class="invoice-brand-mark" :force-light="true" /><div class="invoice-brand"><x-brand-name :force-light="true" /><small>A product of Lakenode Technologies</small></div></div>
            <div class="invoice-heading"><h1>INVOICE</h1><div class="invoice-number">{{ $invoice->invoice_number }}</div></div>
        </header>
        <div class="invoice-body">
            <div class="invoice-parties">
                <div class="invoice-party"><div class="invoice-label">Billed to</div><strong>{{ $tenant->name }}</strong><p>{{ $tenant->owner_email }}@if($tenant->owner_phone)<br>{{ $tenant->owner_phone }}@endif</p></div>
                <div class="invoice-party"><div class="invoice-label">From</div><strong>Lakenode Technologies</strong><p>SangoPOS<br>P.O Box 111-40100 Kisumu<br>0722839617</p></div>
            </div>
            <div class="invoice-facts">
                <div class="invoice-fact"><span>Invoice date</span><strong>{{ $invoice->issued_at?->format('d M Y') ?? $invoice->created_at?->format('d M Y') }}</strong></div>
                <div class="invoice-fact"><span>Due date</span><strong>{{ $invoice->due_date?->format('d M Y') ?? 'On receipt' }}</strong></div>
                <div class="invoice-fact"><span>Status</span><strong>{{ strtoupper($invoice->status) }}</strong></div>
                @if($invoice->period_start || $invoice->period_end)<div class="invoice-fact"><span>Billing period</span><strong>{{ $invoice->period_start?->format('d M Y') ?? '—' }} – {{ $invoice->period_end?->format('d M Y') ?? '—' }}</strong></div>@endif
            </div>

            <div class="invoice-table-scroll" role="region" aria-label="Invoice items" tabindex="0"><table class="invoice-lines">
                <thead><tr><th>Description</th><th>Qty</th><th>Unit price</th><th>Amount</th></tr></thead>
                <tbody>
                @foreach($invoice->items as $item)
                    <tr><td>{{ $item->description }}</td><td>{{ number_format((float) $item->quantity, 2) }}</td><td>{{ $invoice->currency }} {{ number_format((float) $item->unit_price, 2) }}</td><td>{{ $invoice->currency }} {{ number_format((float) $item->amount, 2) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="invoice-summary">
                <div><span>Subtotal</span><strong>{{ $invoice->currency }} {{ number_format((float) $invoice->subtotal, 2) }}</strong></div>
                <div><span>VAT ({{ number_format((float) $invoice->tax_rate, 2) }}%)</span><strong>{{ $invoice->currency }} {{ number_format((float) $invoice->tax_amount, 2) }}</strong></div>
                <div class="grand"><span>Total</span><strong>{{ $invoice->currency }} {{ number_format((float) $invoice->total_amount, 2) }}</strong></div>
                <div><span>Amount paid</span><strong>{{ $invoice->currency }} {{ number_format((float) $invoice->amount_paid, 2) }}</strong></div>
                <div class="due"><span>Balance due</span><strong>{{ $invoice->currency }} {{ number_format((float) $invoice->amount_due, 2) }}</strong></div>
            </div>
            @if($invoice->notes)<div class="invoice-note"><strong>Note</strong><br>{{ $invoice->notes }}</div>@endif
        </div>
        <footer class="invoice-bottom"><span>Thank you for choosing SangoPOS.</span><span>Lakenode Technologies · P.O Box 111-40100 Kisumu · 0722839617</span></footer>
    </article>

    @if(! $invoice->isPaid() && ! in_array($invoice->status, ['voided', 'cancelled'], true))
        <section class="invoice-pay" id="pay-invoice">
            <h2>Pay this invoice</h2><p>Payment amount is fixed to the outstanding invoice balance: <strong>{{ $invoice->currency }} {{ number_format((float) $invoice->amount_due, 2) }}</strong>.</p>
            <form class="invoice-pay-form" action="{{ route('tenant.subscription.pay') }}" method="POST">
                @csrf<input type="hidden" name="invoice_id" value="{{ $invoice->id }}">
                <div><label for="payment_method">Payment method</label><select id="payment_method" name="payment_method" required><option value="mpesa_stk">M-Pesa STK Push</option><option value="mpesa_paybill">M-Pesa Paybill</option><option value="card">Card</option><option value="bank_transfer">Bank transfer</option></select></div>
                <div class="invoice-phone"><label for="invoice_phone">M-Pesa phone</label><input id="invoice_phone" type="tel" name="phone_number" value="{{ old('phone_number', $tenant->owner_phone) }}" placeholder="0712345678"></div>
                <div class="invoice-reference" hidden><label for="gateway_reference">Payment reference</label><input id="gateway_reference" type="text" name="gateway_reference" value="{{ old('gateway_reference') }}" placeholder="Enter transaction/reference code"></div>
                <button class="btn btn-primary" type="submit"><i class="bi bi-lock"></i> Continue to payment</button>
            </form>
        </section>
    @endif

    @if($invoice->payments->isNotEmpty())
        <section class="invoice-history"><h2>Payment activity</h2><div class="panel"><div class="invoice-history-scroll" role="region" aria-label="Payment activity" tabindex="0"><table><thead><tr><th>Reference</th><th>Method</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead><tbody>
        @foreach($invoice->payments as $payment)<tr><td>{{ $payment->payment_reference }}</td><td>{{ strtoupper($payment->payment_method) }}</td><td>{{ $payment->currency }} {{ number_format((float) $payment->amount, 2) }}</td><td>{{ strtoupper($payment->status) }}</td><td>{{ $payment->paid_at?->format('d M Y H:i') ?? $payment->created_at?->format('d M Y H:i') }}</td></tr>@endforeach
        </tbody></table></div></div></section>
    @endif
</div>
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(function(){const method=document.getElementById('payment_method');if(method){const phone=document.querySelector('.invoice-phone');const ref=document.querySelector('.invoice-reference');const phoneInput=document.getElementById('invoice_phone');const refInput=document.getElementById('gateway_reference');function sync(){const stk=method.value==='mpesa_stk';phone.hidden=!stk;ref.hidden=stk;phoneInput.required=stk;refInput.required=!stk;}method.addEventListener('change',sync);sync();}document.querySelector('[data-print-invoice]')?.addEventListener('click',function(){window.print();});})();
</script>
@endsection
