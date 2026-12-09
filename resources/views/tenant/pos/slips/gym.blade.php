<!DOCTYPE html>
<html lang="en" data-industry="{{ $tenant->industry ?? 'gym-fitness' }}" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <title>Gym Front Desk Pass - {{ $payment->reference }}</title>
    @vite(['resources/css/app.css'])
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Courier New', Courier, monospace, sans-serif; }
        body { background: var(--clr-bg); display: flex; justify-content: center; padding: 24px; color: var(--clr-text); }
        .slip-container { width: 380px; background: var(--clr-surface); padding: 24px; box-shadow: var(--shadow-sm); border: 1px solid var(--clr-border); border-radius: 8px; }
        .actions-bar { width: 380px; margin-bottom: 16px; display: flex; justify-content: space-between; }
        .slip-action { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 6px; font-size: 0.85rem; font-family: inherit; cursor: pointer; text-decoration: none; border: 0; }
        .slip-action-primary { background: var(--industry-primary); color: var(--industry-primary-foreground); }
        .slip-action-secondary { background: var(--clr-surface); color: var(--industry-secondary); box-shadow: var(--shadow-sm); }
        .header { text-align: center; border-bottom: 2px dashed var(--industry-primary); padding-bottom: 12px; margin-bottom: 12px; }
        .header h1 { font-size: 1.25rem; font-weight: 700; text-transform: uppercase; color: var(--industry-primary); }
        .barcode-box { text-align: center; margin: 14px 0; padding: 8px; background: var(--clr-surface); border: 1px dashed var(--industry-supporting); border-radius: 4px; }
        .barcode { font-size: 1.8rem; letter-spacing: 5px; font-weight: 900; font-family: monospace; color: var(--industry-secondary); }
        .row-item { display: flex; justify-content: space-between; font-size: 0.825rem; margin-bottom: 6px; }
        .divider { border-top: 1px dashed var(--industry-supporting); margin: 10px 0; }
        .double-divider { border-top: 2px dashed var(--industry-highlight); margin: 12px 0; }
        @media print {
            body { background: #fff; padding: 0; }
            .actions-bar { display: none !important; }
            .slip-container { box-shadow: none; border: none; width: 100%; max-width: 80mm; padding: 4px; }
        }
    </style>
</head>
<body>
    <div>
        <div class="actions-bar">
            <a href="{{ route('tenant.pos.checkout', ['mode' => 'gym']) }}" class="slip-action slip-action-secondary">
                <i class="bi bi-arrow-left"></i> Gym POS
            </a>
            <button onclick="window.print()" class="slip-action slip-action-primary">
                <i class="bi bi-printer"></i> Print Pass
            </button>
        </div>

        <div class="slip-container">
            <div class="header">
                <h1>{{ $tenant->name }}</h1>
                <div style="font-size: 0.8rem; color: var(--clr-muted); margin-top: 4px;">FITNESS CLUB &amp; GYMNASIUM</div>
                <div style="font-weight: bold; margin-top: 6px; font-size: 0.9rem;">FRONT DESK ADMISSION PASS</div>
            </div>

            <div class="barcode-box">
                <div class="barcode">*{{ $payment->reference }}*</div>
                <div style="font-size: 0.75rem; color: var(--industry-supporting); font-weight: 600;">PASS REF: {{ $payment->reference }}</div>
            </div>

            <div class="row-item">
                <span>Member Name:</span>
                <strong>{{ $payment->member?->name ?? 'Walk-in Guest' }}</strong>
            </div>
            <div class="row-item">
                <span>Phone:</span>
                <span>{{ $payment->member?->phone ?? '—' }}</span>
            </div>
            <div class="row-item">
                <span>Plan / Service:</span>
                <strong>{{ $payment->subscription?->plan?->name ?? 'Day Pass' }}</strong>
            </div>
            <div class="row-item">
                <span>Validity:</span>
                <span>{{ $payment->subscription?->start_date?->format('d/m/Y') }} &ndash; {{ $payment->subscription?->end_date?->format('d/m/Y') }}</span>
            </div>

            <div class="divider"></div>

            <div class="row-item">
                <span>Issued At:</span>
                <span>{{ $payment->paid_at?->format('d/m/Y H:i') }}</span>
            </div>
            @php
                $isSplit = (bool) ($payment->payment_meta['split'] ?? false);
                $splitCash = (float) ($payment->payment_meta['cash_amount'] ?? 0);
                $splitMpesa = (float) ($payment->payment_meta['mpesa_amount'] ?? 0);
                $displayTotal = $isSplit ? (float) ($payment->payment_meta['total_amount'] ?? $payment->amount) : (float) $payment->amount;
            @endphp
            <div class="row-item">
                <span>Tender Method:</span>
                <strong style="text-transform: uppercase;">{{ $isSplit ? 'SPLIT (CASH + M-PESA)' : $payment->method }}</strong>
            </div>
            @if($isSplit)
                <div class="row-item">
                    <span>Cash Paid:</span>
                    <span>KES {{ number_format($splitCash, 2) }}</span>
                </div>
                <div class="row-item">
                    <span>M-Pesa Paid:</span>
                    <span>KES {{ number_format($splitMpesa, 2) }}</span>
                </div>
            @endif

            <div class="double-divider"></div>

            <div class="row-item" style="font-size: 1.05rem; font-weight: bold;">
                <span>Total Amount Paid:</span>
                <span>KES {{ number_format($displayTotal, 2) }}</span>
            </div>

            <div class="double-divider"></div>

            <div style="text-align: center; margin-top: 16px; font-size: 0.75rem; color: var(--clr-muted);">
                Please present this pass at the turnstile / front desk reader.
                <br>Have a great workout!
            </div>
        </div>
    </div>
</body>
</html>
