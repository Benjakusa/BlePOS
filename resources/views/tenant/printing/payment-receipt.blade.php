<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Payment Receipt {{ $payment->customer_receipt_number }} · {{ $job->tenant->name }}</title>
    <style>
        body { font: 14px Arial, sans-serif; color: #111; margin: 0; padding: 20px; background: #fff; }
        .receipt { max-width: 360px; margin: auto; }
        .center { text-align: center; }
        .row { display:flex; justify-content:space-between; gap:14px; padding:5px 0; }
        .divider { border-top:1px dashed #333; margin:12px 0; }
        .muted { color:#555; font-size:12px; }
        .actions { text-align:center; margin-bottom:20px; }
        @media print { .no-print { display:none !important; } body { padding:0; } }
    </style>
</head>
<body>
<main class="receipt">
    @if(session('success'))<div class="no-print" style="padding:10px;background:#dcfce7;color:#166534;margin-bottom:12px;">{{ session('success') }}</div>@endif
    <div class="actions no-print">
        <button onclick="window.print()">Print customer receipt</button>
        <a href="{{ route('tenant.printing.jobs.show', $job) }}">Back to Print Job</a>
    </div>
    <header class="center">
        <strong style="font-size:18px;">{{ $job->tenant->name }}</strong>
        <div>{{ $job->shop?->name }}</div>
        @if($job->tenant->kra_pin)<div>KRA PIN: {{ $job->tenant->kra_pin }}</div>@endif
        <div class="divider"></div>
        <strong>{{ $payment->kind === 'refund' ? 'PRINT JOB REFUND RECEIPT' : 'PRINT JOB PAYMENT RECEIPT' }}</strong>
        <div>{{ $payment->customer_receipt_number }}</div>
        <div>{{ $payment->paid_at?->format('d/m/Y H:i:s') ?? $payment->created_at->format('d/m/Y H:i:s') }}</div>
    </header>
    <div class="divider"></div>
    <div class="row"><span>Customer</span><strong>{{ $job->client?->name ?? $job->customer_name }}</strong></div>
    <div class="row"><span>Print Job</span><strong>{{ $job->job_number }}</strong></div>
    <div class="row"><span>Description</span><strong>{{ $job->title }}</strong></div>
    <div class="row"><span>Payment type</span><strong>{{ ucfirst($payment->kind === 'final' ? 'balance' : $payment->kind) }} {{ $payment->kind === 'refund' ? '' : 'payment' }}</strong></div>
    <div class="row"><span>Method</span><strong>{{ strtoupper($payment->method) }}</strong></div>
    @if($payment->method === 'cash')
        <div class="row"><span>Received by</span><strong>{{ $payment->recorder?->name ?? 'Staff' }}</strong></div>
    @elseif($payment->receipt_number)
        <div class="row"><span>Payment reference</span><strong>{{ $payment->receipt_number }}</strong></div>
    @endif
    @if($payment->cashierShift)
        <div class="row"><span>Cashier shift</span><strong>{{ $payment->cashierShift->shift_number }}</strong></div>
    @endif
    <div class="divider"></div>
    <div class="row"><span>Quoted job total</span><strong>KES {{ number_format($job->quoted_total / 100, 2) }}</strong></div>
    <div class="row" style="font-size:17px;"><strong>{{ $payment->kind === 'refund' ? 'Amount refunded' : 'Amount received' }}</strong><strong>KES {{ number_format(abs($payment->amount) / 100, 2) }}</strong></div>
    @if((int) $job->balance_due > 0)
        <div class="row"><span>Balance remaining</span><strong>KES {{ number_format($job->balance_due / 100, 2) }}</strong></div>
    @endif
    <div class="divider"></div>
    <p class="center muted">Payment recorded successfully. Thank you for your business.</p>
</main>
</body>
</html>
