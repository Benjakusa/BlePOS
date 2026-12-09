<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\MpesaTransaction;
use App\Models\PlatformInvoice;
use App\Models\PlatformPayment;
use App\Models\Tenant;
use App\Services\MpesaStkPushService;
use App\Services\PlatformAuditRecorder;
use App\Services\PlatformBillingService;
use App\Services\WorkspaceNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PlatformInvoiceController extends Controller
{
    public function __construct(
        protected PlatformBillingService $billing,
        protected PlatformAuditRecorder $audit,
        protected WorkspaceNotificationService $notifications
    ) {}

    public function index(Request $request): View
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.view'), 403);

        $query = PlatformInvoice::query()->with(['tenant', 'subscription'])->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('tenant_id')) {
            $query->where('tenant_id', $request->query('tenant_id'));
        }

        $invoices = $query->paginate(25)->withQueryString();
        $summary = $this->billing->getBillingSummary();

        return view('platform.billing.invoices.index', [
            'invoices' => $invoices,
            'summary' => $summary,
            'selectedStatus' => $request->query('status', ''),
        ]);
    }

    public function create(Request $request): View
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.subscriptions.manage'), 403);

        $tenants = Tenant::query()->orderBy('name')->get();

        return view('platform.billing.invoices.create', [
            'tenants' => $tenants,
            'selectedTenantId' => $request->query('tenant_id'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.subscriptions.manage'), 403);

        $validated = $request->validate([
            'tenant_id' => ['required', 'integer', 'exists:tenants,id'],
            'due_date' => ['required', 'date'],
            'currency' => ['nullable', 'string', 'max:8'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0.01'],
        ]);

        $tenant = Tenant::query()->findOrFail($validated['tenant_id']);
        $subscription = $tenant->subscriptions()->latest()->first();

        $invoice = $this->billing->generateInvoice(
            tenant: $tenant,
            subscription: $subscription,
            items: $validated['items'],
            dueDate: $validated['due_date'],
            currency: $validated['currency'] ?? 'KES',
            notes: $validated['notes'] ?? null,
        );
        $this->notifications->invoiceIssued($invoice);

        $this->audit->record(
            actorId: $request->user('platform')?->id,
            action: 'platform.invoice.generate',
            targetType: PlatformInvoice::class,
            targetId: (string) $invoice->id,
            details: [
                'invoice_number' => $invoice->invoice_number,
                'tenant_id' => $tenant->id,
                'total_amount' => $invoice->total_amount,
                'due_date' => $invoice->due_date->toDateString(),
            ],
        );

        return redirect()->route('platform.invoices.show', $invoice)
            ->with('notice', "Invoice {$invoice->invoice_number} generated successfully.");
    }

    public function show(Request $request, PlatformInvoice $invoice): View
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.view'), 403);

        $invoice->load([
            'tenant',
            'subscription.plan',
            'items',
            'payments.refunds',
            'dunningEvents' => fn ($q) => $q->latest(),
        ]);

        return view('platform.billing.invoices.show', [
            'invoice' => $invoice,
        ]);
    }

    public function recordPayment(Request $request, PlatformInvoice $invoice): RedirectResponse
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.subscriptions.manage'), 403);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', 'string', 'in:mpesa,bank_transfer,card,manual'],
            'gateway_reference' => ['required', 'string', 'min:4', 'max:128'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $payment = $this->billing->recordPayment(
            invoice: $invoice,
            amount: (string) $validated['amount'],
            paymentMethod: $validated['payment_method'],
            source: 'platform_reconciliation',
            evidenceReference: $validated['gateway_reference'],
            reconciler: $request->user('platform'),
            notes: $validated['notes'] ?? null,
        );

        $this->audit->record(
            actorId: $request->user('platform')?->id,
            action: 'platform.payment.record',
            targetType: PlatformPayment::class,
            targetId: (string) $payment->id,
            details: [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'payment_reference' => $payment->payment_reference,
                'amount' => $payment->amount,
                'method' => $payment->payment_method,
            ],
        );

        return redirect()->route('platform.invoices.show', $invoice)
            ->with('notice', "Payment of {$invoice->currency} {$payment->amount} recorded ({$payment->payment_reference}).");
    }

    public function initiateMpesaStkPush(
        Request $request,
        PlatformInvoice $invoice,
        MpesaStkPushService $stkPush
    ): RedirectResponse {
        $actor = $request->user('platform');
        abort_unless($actor?->hasPermission('platform.billing.subscriptions.manage'), 403);

        $validated = $request->validate([
            'phone_number' => ['required', 'string', 'min:9', 'max:20'],
        ]);

        $payment = DB::transaction(function () use ($invoice): PlatformPayment {
            $lockedInvoice = PlatformInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            abort_if($lockedInvoice->isPaid() || in_array($lockedInvoice->status, ['voided', 'cancelled'], true), 422, 'This invoice cannot accept a payment.');
            abort_if(bccomp((string) $lockedInvoice->amount_due, '0.00', 2) <= 0, 422, 'This invoice has no balance due.');
            abort_if(
                $lockedInvoice->payments()
                    ->where('payment_method', 'mpesa')
                    ->where('status', 'pending')
                    ->exists(),
                409,
                'An M-Pesa payment is already pending for this invoice.'
            );
            abort_if(
                MpesaTransaction::query()
                    ->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)
                    ->whereHas('platformPayment', fn ($query) => $query->where('platform_invoice_id', $lockedInvoice->id))
                    ->exists(),
                409,
                'An M-Pesa payment is already pending for this invoice.'
            );

            return $this->billing->createPaymentAttempt(
                invoice: $lockedInvoice,
                amount: (string) $lockedInvoice->amount_due,
                paymentMethod: 'mpesa',
                notes: 'STK Push initiated by platform billing staff; settlement awaits provider callback.',
            );
        });

        try {
            $result = $stkPush->initiate(
                tenantId: null,
                branchId: null,
                phoneNumber: $validated['phone_number'],
                amount: (float) $payment->amount,
                accountReference: $invoice->invoice_number,
                description: 'Invoice payment',
                paymentAttempt: $payment,
            );

            if ($result['status'] === 'failed') {
                $payment->forceFill(['status' => 'failed'])->save();

                return back()->withErrors(['mpesa' => $result['customer_message']]);
            }

            if ($result['status'] === 'unknown') {
                return back()->withErrors(['mpesa' => $result['customer_message']]);
            }

            $payment->forceFill(['gateway_reference' => $result['checkout_request_id']])->save();
        } catch (\Throwable $exception) {
            $payment->forceFill(['status' => 'failed'])->save();

            return back()->withErrors(['mpesa' => 'M-Pesa STK Push failed: '.$exception->getMessage()]);
        }

        $this->audit->record(
            actorId: $actor->id,
            action: 'platform.payment.stk.initiated',
            targetType: PlatformPayment::class,
            targetId: (string) $payment->id,
            details: [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'payment_reference' => $payment->payment_reference,
                'amount' => $payment->amount,
                'checkout_request_id' => $result['checkout_request_id'],
            ],
        );

        return redirect()->route('platform.invoices.show', $invoice)
            ->with('notice', "M-Pesa STK prompt sent for {$invoice->currency} {$payment->amount} ({$payment->payment_reference}). Awaiting confirmation on the phone.");
    }

    public function reconcilePendingPayment(Request $request, PlatformInvoice $invoice, PlatformPayment $payment): RedirectResponse
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.subscriptions.manage'), 403);
        abort_unless((int) $payment->platform_invoice_id === (int) $invoice->id, 404);

        $validated = $request->validate([
            'evidence_reference' => ['required', 'string', 'min:4', 'max:128'],
        ]);
        $reconciled = $this->billing->reconcilePendingPayment(
            $payment,
            $validated['evidence_reference'],
            $request->user('platform'),
        );
        $this->audit->record(
            actorId: $request->user('platform')?->id,
            action: 'platform.payment.reconcile',
            targetType: PlatformPayment::class,
            targetId: (string) $reconciled->id,
            details: ['invoice_id' => $invoice->id, 'payment_reference' => $reconciled->payment_reference],
        );

        return redirect()->route('platform.invoices.show', $invoice)->with('notice', 'Pending payment reconciled successfully.');
    }

    public function recordRefund(Request $request, PlatformInvoice $invoice, PlatformPayment $payment): RedirectResponse
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.subscriptions.manage'), 403);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $refund = $this->billing->recordRefund(
            payment: $payment,
            amount: (string) $validated['amount'],
            reason: $validated['reason'],
            actor: $request->user('platform'),
        );

        $this->audit->record(
            actorId: $request->user('platform')?->id,
            action: 'platform.refund.record',
            targetType: PlatformPayment::class,
            targetId: (string) $payment->id,
            details: [
                'refund_reference' => $refund->refund_reference,
                'invoice_number' => $invoice->invoice_number,
                'amount' => $refund->amount,
                'reason' => $refund->reason,
            ],
        );

        return redirect()->route('platform.invoices.show', $invoice)
            ->with('notice', "Refund of {$invoice->currency} {$refund->amount} processed ({$refund->refund_reference}).");
    }

    public function void(Request $request, PlatformInvoice $invoice): RedirectResponse
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.subscriptions.manage'), 403);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $this->billing->voidInvoice(
            invoice: $invoice,
            reason: $validated['reason'],
            actor: $request->user('platform'),
        );

        $this->audit->record(
            actorId: $request->user('platform')?->id,
            action: 'platform.invoice.void',
            targetType: PlatformInvoice::class,
            targetId: (string) $invoice->id,
            details: [
                'invoice_number' => $invoice->invoice_number,
                'reason' => $validated['reason'],
            ],
        );

        return redirect()->route('platform.invoices.show', $invoice)
            ->with('notice', "Invoice {$invoice->invoice_number} voided.");
    }
}
