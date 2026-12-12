<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <title>Receipt #{{ $sale->sale_number }} · {{ $tenant->name }}</title>
    <style>
        body { font-family: Helvetica, Arial, sans-serif; font-size: 13px; color: #000; margin: 0; padding: 12px; background: #fff; }
        .receipt { max-width: 320px; margin: 0 auto; }
        .center { text-align: center; }
        .bold { font-weight: bold; }
        .divider { border-top: 1px dashed #000; margin: 8px 0; }
        table { width: 100%; border-collapse: collapse; font-size: 12px; }
        th, td { padding: 3px 0; }
        .right { text-align: right; }
        @media print {
            .no-print { display: none !important; }
            body { padding: 0; }
        }
    </style>
</head>
<body>
<div class="receipt">
    <div class="no-print" style="margin-bottom: 16px; text-align: center;">
        <button type="button" onclick="window.print()" aria-label="Print receipt" style="display: inline-flex; align-items: center; gap: 7px; padding: 9px 16px; background: #16a34a; color: #fff; border: 0; border-radius: 6px; font-weight: 700; cursor: pointer;">Print Receipt</button>
        <a href="{{ route('tenant.pos.checkout') }}" style="display: inline-block; margin-left: 8px; padding: 8px 14px; background: transparent; box-shadow: 0 2px 6px rgba(15, 23, 42, 0.10); color: #334155; text-decoration: none; border-radius: 6px; font-weight: 600;">Back to POS</a>
    </div>

    <div class="center">
        <div class="bold" style="font-size: 16px;">{{ $tenant->name }}</div>
        <div>{{ $sale->shop->name }}</div>
        <div>{{ $sale->shop->address ?? 'Nairobi, Kenya' }}</div>
        @if($tenant->kra_pin)
            <div>KRA PIN: {{ $tenant->kra_pin }}</div>
        @endif
        <div class="divider"></div>
        <div>TAX INVOICE / CASH SALE</div>
        <div class="bold">#{{ $sale->sale_number }}</div>
        <div>{{ $sale->created_at->format('d/m/Y H:i:s') }}</div>
        <div>Cashier: {{ $sale->user->name ?? 'Staff' }}</div>
        @if(in_array($tenant->industry, ['salon', 'beauty-salon', 'spa'], true) && $sale->notes)
            <div>{{ $sale->notes }}</div>
        @endif
        @if($sale->etims_receipt_number)
            <div class="divider"></div>
            <div class="bold">eTIMS receipt: {{ $sale->etims_receipt_number }}</div>
            @if($etimsQrCode)
                <img src="{{ $etimsQrCode }}" alt="eTIMS receipt QR code" width="120" height="120" style="display:block;margin:8px auto;">
            @endif
            @if($etimsQrUrl)
                <div style="font-size:9px;word-break:break-all;">{{ $etimsQrUrl }}</div>
            @endif
        @elseif($tenant->etims_enabled)
            <div class="divider"></div>
            <div>eTIMS fiscalization: {{ ucfirst($sale->etims_status ?: 'queued') }}</div>
        @endif
    </div>

    <div class="divider"></div>

    <table>
        <thead>
            <tr>
                <th style="text-align: left;">Item</th>
                <th class="right">Qty</th>
                <th class="right">Price</th>
                <th class="right">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($sale->items as $item)
                <tr>
                    <td colspan="4" class="bold">{{ $item->product->name ?? 'Item' }}</td>
                </tr>
                <tr>
                    <td></td>
                    <td class="right">{{ (float) $item->quantity }}</td>
                    <td class="right">{{ number_format((float) $item->unit_price, 2) }}</td>
                    <td class="right bold">{{ number_format((float) $item->total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="divider"></div>

    <table>
        <tr>
            <td>Subtotal:</td>
            <td class="right">KES {{ number_format((float) $sale->subtotal, 2) }}</td>
        </tr>
        <tr>
            <td>VAT (Included):</td>
            <td class="right">KES {{ number_format((float) $sale->tax_total, 2) }}</td>
        </tr>
        @if((float) $sale->discount_total > 0)
        <tr>
            <td>Discount:</td>
            <td class="right">-KES {{ number_format((float) $sale->discount_total, 2) }}</td>
        </tr>
        @endif
        <tr class="bold" style="font-size: 14px;">
            <td>TOTAL:</td>
            <td class="right">KES {{ number_format((float) $sale->grand_total, 2) }}</td>
        </tr>
    </table>

    <div class="divider"></div>

    <table>
        @foreach($sale->payments as $payment)
            <tr>
                <td>Paid ({{ strtoupper($payment->method) }}{{ $payment->reference ? ' - '.$payment->reference : '' }}):</td>
                <td class="right">KES {{ number_format((float) $payment->amount, 2) }}</td>
            </tr>
        @endforeach
        <tr>
            <td>Change Due:</td>
            <td class="right">KES {{ number_format((float) $sale->change_due, 2) }}</td>
        </tr>
    </table>

    <div class="divider"></div>

    <div class="center" style="font-size: 11px;">
        <div>Thank you for your business!</div>
        <div>Powered by <span style="font-weight:400;">sango</span><strong style="color:#ff0000;font-weight:800;">POS</strong> Platform</div>
    </div>
</div>
</body>
</html>
