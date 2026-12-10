<?php

namespace App\Services;

use App\Models\MpesaTransaction;
use App\Models\Plan;
use App\Models\PlatformDunningEvent;
use App\Models\PlatformInvoice;
use App\Models\PlatformPayment;
use App\Models\PlatformRefund;
use App\Models\PlatformUser;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\WorkspaceAlert;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformBillingService
{
    public function __construct(
        private readonly WorkspaceNotificationService $notifications,
        private readonly AccountingService $accounting
    ) {}

    /** Create an untrusted payment attempt without applying it to an invoice. */
    public function createPaymentAttempt(
        PlatformInvoice $invoice,
        string $amount,
        string $paymentMethod,
        ?string $gatewayReference = null,
        ?string $notes = null
    ): PlatformPayment {
        $amount = number_format((float) $amount, 2, '.', '');
        if (bccomp($amount, '0.00', 2) <= 0 || bccomp($amount, (string) $invoice->amount_due, 2) > 0) {
            throw ValidationException::withMessages(['amount' => 'Payment attempt must be positive and no greater than the outstanding balance.']);
        }

        return PlatformPayment::query()->create([
            'platform_invoice_id' => $invoice->id,
            'tenant_id' => $invoice->tenant_id,
            'payment_reference' => 'PAY-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
            'payment_method' => $paymentMethod,
            'status' => 'pending',
            'currency' => $invoice->currency,
            'amount' => $amount,
            'gateway_reference' => $gatewayReference,
            'paid_at' => null,
            'notes' => $notes,
        ]);
    }

    /**
     * Generate an invoice for a tenant with line items and VAT calculation.
     *
     * @param  array<int, array{description: string, quantity: float|int|string, unit_price: float|int|string}>  $items
     */
    public function generateInvoice(
        Tenant $tenant,
        ?Subscription $subscription,
        array $items,
        Carbon|string $dueDate,
        string $currency = 'KES',
        ?string $notes = null,
        ?string $billingCategory = null,
        Carbon|string|null $periodStart = null,
        Carbon|string|null $periodEnd = null,
    ): PlatformInvoice {
        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => 'An invoice must have at least one line item.',
            ]);
        }

        $dueDate = is_string($dueDate) ? Carbon::parse($dueDate) : $dueDate;

        $periodStart = $periodStart === null ? now()->startOfMonth() : (is_string($periodStart) ? Carbon::parse($periodStart) : $periodStart);
        $periodEnd = $periodEnd === null ? now()->endOfMonth() : (is_string($periodEnd) ? Carbon::parse($periodEnd) : $periodEnd);

        return DB::transaction(function () use ($tenant, $subscription, $items, $dueDate, $currency, $notes, $billingCategory, $periodStart, $periodEnd): PlatformInvoice {
            $subtotal = '0.00';
            $processedItems = [];

            foreach ($items as $item) {
                $qty = number_format((float) $item['quantity'], 2, '.', '');
                $unitPrice = number_format((float) $item['unit_price'], 2, '.', '');
                $lineTotal = bcmul($qty, $unitPrice, 2);
                $subtotal = bcadd($subtotal, $lineTotal, 2);

                $processedItems[] = [
                    'description' => $item['description'],
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'amount' => $lineTotal,
                ];
            }

            // 16% standard VAT
            $taxRate = '16.00';
            $taxAmount = bcdiv(bcmul($subtotal, $taxRate, 4), '100.00', 2);
            $totalAmount = bcadd($subtotal, $taxAmount, 2);

            $invoiceNumber = 'INV-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));

            $invoice = PlatformInvoice::query()->create([
                'tenant_id' => $tenant->id,
                'subscription_id' => $subscription?->id,
                'billing_category' => $billingCategory,
                'invoice_number' => $invoiceNumber,
                'status' => 'issued',
                'currency' => $currency,
                'subtotal' => $subtotal,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'amount_paid' => '0.00',
                'amount_due' => $totalAmount,
                'period_start' => $periodStart->toDateString(),
                'period_end' => $periodEnd->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'issued_at' => now(),
                'etims_status' => 'blocked_on_certification',
                'notes' => $notes,
            ]);

            foreach ($processedItems as $item) {
                $invoice->items()->create($item);
            }

            return $invoice->load('items');
        });
    }

    /** Create the initial per-branch/per-user perpetual license invoice. */
    public function purchasePerpetualLicense(Tenant $tenant, Plan $plan, ?string $notes = null): array
    {
        return DB::transaction(function () use ($tenant, $plan, $notes): array {
            Tenant::query()->lockForUpdate()->findOrFail($tenant->id);
            $plan = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            abort_unless($plan->is_active && $plan->pricing_model === 'one_off', 422, 'This perpetual license plan is unavailable.');

            $subscription = Subscription::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->latest('id')
                ->lockForUpdate()
                ->first();
            if ($subscription?->status === 'active' && (int) $subscription->plan_id === (int) $plan->id && $subscription->billing_cycle === 'one_off') {
                throw ValidationException::withMessages(['plan_id' => 'This tenant already has permanent access on this plan.']);
            }
            if ($subscription && PlatformInvoice::query()
                ->where('subscription_id', $subscription->id)
                ->whereNotNull('subscription_plan_name')
                ->whereNotIn('status', ['paid', 'voided', 'cancelled'])
                ->exists()) {
                throw ValidationException::withMessages(['plan_id' => 'A subscription plan invoice is already awaiting payment. Pay or cancel it before requesting another plan change.']);
            }

            $pricing = app(OneOffPlanPricing::class);
            $counts = $pricing->tenantCounts($tenant);
            $items = array_merge(
                $pricing->licenseItems($plan, $counts),
                $pricing->serviceItems($plan, $counts),
            );
            if ($items === [] || bccomp($pricing->total($items), '0.00', 2) <= 0) {
                throw ValidationException::withMessages(['plan_id' => 'The perpetual license rates do not produce a payable amount for this tenant.']);
            }

            if (! $subscription) {
                $subscription = Subscription::create([
                    'tenant_id' => $tenant->id,
                    'plan_id' => $plan->id,
                    'status' => 'awaiting_payment',
                    'billing_cycle' => 'one_off',
                    'starts_at' => now(),
                ]);
            } else {
                $subscriptionChanges = [
                    'pending_plan_id' => $plan->id,
                    'pending_billing_cycle' => 'one_off',
                ];
                if (in_array($subscription->status, ['trial', 'trialing'], true)) {
                    $subscriptionChanges['status'] = 'awaiting_payment';
                }
                $subscription->forceFill($subscriptionChanges)->save();
            }

            $invoice = $this->generateInvoice(
                tenant: $tenant,
                subscription: $subscription,
                items: $items,
                dueDate: now()->addDays(7),
                currency: $plan->currency ?: ($tenant->currency ?? 'KES'),
                notes: $notes ?? 'Perpetual software license plus first-year hosting and maintenance support. Annual support renews yearly.',
                billingCategory: 'perpetual_license',
                periodStart: now()->toDateString(),
                periodEnd: now()->addYearNoOverflow()->subDay()->toDateString(),
            );
            $invoice->forceFill([
                'subscription_plan_id' => $plan->id,
                'subscription_plan_name' => $plan->name,
                'subscription_billing_cycle' => 'one_off',
            ])->save();

            return [$subscription, $invoice];
        });
    }

    /** Issue due annual hosting and maintenance invoices for active perpetual licenses. */
    public function billDuePerpetualServices(?Carbon $asOf = null): int
    {
        $asOf ??= now();
        $subscriptionIds = Subscription::withoutGlobalScopes()
            ->where('billing_cycle', 'one_off')
            ->where('status', 'active')
            ->whereNotNull('renews_at')
            ->where('renews_at', '<=', $asOf)
            ->orderBy('renews_at')
            ->pluck('id');
        $created = [];

        foreach ($subscriptionIds as $subscriptionId) {
            $invoice = DB::transaction(function () use ($subscriptionId, $asOf): ?PlatformInvoice {
                $subscription = Subscription::withoutGlobalScopes()->lockForUpdate()->find($subscriptionId);
                if (! $subscription || $subscription->status !== 'active' || $subscription->billing_cycle !== 'one_off' || ! $subscription->renews_at || $subscription->renews_at->gt($asOf)) {
                    return null;
                }

                $periodStart = $subscription->renews_at->copy()->startOfDay();
                $nextPeriodStart = $periodStart->copy()->addYearNoOverflow();
                $periodEnd = $nextPeriodStart->copy()->subDay();
                $nextPeriodStart->setTimeFromTimeString($subscription->renews_at->format('H:i:s'));
                $alreadyInvoiced = PlatformInvoice::query()
                    ->where('subscription_id', $subscription->id)
                    ->where('billing_category', 'hosting_maintenance')
                    ->whereDate('period_start', $periodStart->toDateString())
                    ->exists();

                $subscription->renews_at = $nextPeriodStart;
                $subscription->save();
                if ($alreadyInvoiced) {
                    return null;
                }

                $plan = Plan::query()->find($subscription->plan_id);
                $tenant = Tenant::query()->find($subscription->tenant_id);
                if (! $plan || ! $tenant || $plan->pricing_model !== 'one_off') {
                    return null;
                }
                $pricing = app(OneOffPlanPricing::class);
                $items = $pricing->serviceItems($plan, $pricing->tenantCounts($tenant));
                if ($items === []) {
                    return null;
                }

                $invoice = $this->generateInvoice(
                    tenant: $tenant,
                    subscription: $subscription,
                    items: $items,
                    dueDate: $asOf->copy()->addDays(7),
                    currency: $plan->currency ?: ($tenant->currency ?? 'KES'),
                    notes: 'Annual hosting and maintenance support for a perpetual software license.',
                    billingCategory: 'hosting_maintenance',
                    periodStart: $periodStart,
                    periodEnd: $periodEnd,
                );
                $invoice->forceFill([
                    'subscription_plan_id' => $plan->id,
                    'subscription_plan_name' => $plan->name,
                    'subscription_billing_cycle' => 'one_off',
                ])->save();

                return $invoice->load('tenant');
            });

            if ($invoice) {
                $created[] = $invoice;
            }
        }

        foreach ($created as $invoice) {
            try {
                $this->notifications->invoiceIssued($invoice);
            } catch (\Throwable $exception) {
                Log::warning('Perpetual license service invoice was created but tenant notification failed.', [
                    'invoice_id' => $invoice->id,
                    'tenant_id' => $invoice->tenant_id,
                    'error_class' => $exception::class,
                ]);
            }
        }

        return count($created);
    }

    /**
     * Record a payment against an invoice.
     */
    public function recordPayment(
        PlatformInvoice $invoice,
        string $amount,
        string $paymentMethod,
        string $source,
        string $evidenceReference,
        PlatformUser $reconciler,
        ?string $notes = null
    ): PlatformPayment {
        if ($source !== 'platform_reconciliation' || ! $reconciler->hasPermission('platform.billing.subscriptions.manage') || trim($evidenceReference) === '') {
            throw new \DomainException('A privileged platform reconciliation with evidence is required to confirm invoice payment.');
        }

        $amount = number_format((float) $amount, 2, '.', '');

        if (bccomp($amount, '0.00', 2) <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Payment amount must be greater than zero.',
            ]);
        }

        if (bccomp($amount, (string) $invoice->amount_due, 2) > 0) {
            throw ValidationException::withMessages([
                'amount' => "Payment amount ({$amount}) exceeds outstanding invoice due balance ({$invoice->amount_due}).",
            ]);
        }

        $payment = PlatformPayment::query()->create([
            'platform_invoice_id' => $invoice->id,
            'tenant_id' => $invoice->tenant_id,
            'payment_reference' => 'PAY-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
            'payment_method' => $paymentMethod,
            'status' => 'pending',
            'currency' => $invoice->currency,
            'amount' => $amount,
            'gateway_reference' => $evidenceReference,
            'paid_at' => null,
            'notes' => trim(($notes ?? '').' [source=platform_reconciliation; reconciler='.$reconciler->id.']'),
        ]);

        return $this->confirmPayment($payment);
    }

    /** Confirm a previously stored payment attempt after an authenticated provider callback. */
    public function confirmVerifiedProviderPayment(
        PlatformPayment $payment,
        MpesaTransaction $transaction,
        string $providerReceipt
    ): PlatformPayment {
        if ($transaction->status !== 'confirmed'
            || (int) $transaction->platform_payment_id !== (int) $payment->id
            || ! hash_equals((string) $transaction->provider_receipt, $providerReceipt)) {
            throw new \DomainException('A persisted, verified provider transaction is required to confirm settlement.');
        }

        $payment->forceFill([
            'gateway_reference' => $providerReceipt,
            'notes' => trim(($payment->notes ?? '').' [source=verified_provider]'),
        ])->save();

        $confirmed = $this->confirmPayment($payment);
        try {
            $this->notifications->providerPaymentSettled($confirmed);
        } catch (\Throwable $exception) {
            Log::warning('Confirmed platform M-Pesa payment could not notify billing administrators.', [
                'payment_id' => $confirmed->id,
                'invoice_id' => $confirmed->platform_invoice_id,
                'error_class' => $exception::class,
            ]);
        }

        return $confirmed;
    }

    public function reconcilePendingPayment(PlatformPayment $payment, string $evidenceReference, PlatformUser $reconciler): PlatformPayment
    {
        if (! $reconciler->hasPermission('platform.billing.subscriptions.manage') || trim($evidenceReference) === '') {
            throw new \DomainException('A privileged reconciliation with evidence is required.');
        }

        return DB::transaction(function () use ($payment, $evidenceReference, $reconciler): PlatformPayment {
            $locked = PlatformPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if (! in_array($locked->payment_method, ['mpesa_paybill', 'bank_transfer', 'card'], true)) {
                throw new \DomainException('This payment method cannot be reconciled through this workflow.');
            }
            if ($locked->status !== 'pending') {
                throw new \DomainException('Only a pending payment attempt can be reconciled.');
            }
            if ($locked->payment_method === 'bank_transfer') {
                $submittedReference = trim((string) $locked->gateway_reference);
                if ($submittedReference === '' || ! hash_equals(strtolower($submittedReference), strtolower(trim($evidenceReference)))) {
                    throw ValidationException::withMessages([
                        'evidence_reference' => 'The bank reference does not match the reference submitted for this invoice.',
                    ]);
                }
            }
            $locked->forceFill([
                'gateway_reference' => trim($evidenceReference),
                'notes' => trim(($locked->notes ?? '').' [source=platform_reconciliation; reconciler='.$reconciler->id.']'),
            ])->save();

            return $this->confirmPayment($locked);
        });
    }

    private function confirmPayment(PlatformPayment $payment): PlatformPayment
    {
        return DB::transaction(function () use ($payment): PlatformPayment {
            $lockedPayment = PlatformPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($lockedPayment->status !== 'pending') {
                if (in_array($lockedPayment->status, ['completed', 'partially_refunded', 'refunded'], true)) {
                    return $lockedPayment;
                }
                throw new \DomainException('Only a pending payment attempt can be confirmed.');
            }

            $invoice = PlatformInvoice::query()->lockForUpdate()->findOrFail($lockedPayment->platform_invoice_id);
            $amount = (string) $lockedPayment->amount;
            if (bccomp($amount, '0.00', 2) <= 0 || bccomp($amount, (string) $invoice->amount_due, 2) > 0) {
                throw ValidationException::withMessages(['amount' => 'Confirmed payment exceeds the remaining invoice balance.']);
            }

            $lockedPayment->forceFill(['status' => 'completed', 'paid_at' => now()])->save();
            $newAmountPaid = bcadd((string) $invoice->amount_paid, $amount, 2);
            $newAmountDue = bcsub((string) $invoice->total_amount, $newAmountPaid, 2);
            $isPaid = bccomp($newAmountDue, '0.00', 2) <= 0;

            $invoice->update([
                'amount_paid' => $newAmountPaid,
                'amount_due' => $newAmountDue,
                'status' => $isPaid ? 'paid' : 'partially_paid',
                'paid_at' => $isPaid ? now() : $invoice->paid_at,
            ]);

            if ($isPaid && $invoice->subscription_id && $invoice->billing_category !== 'hosting_maintenance') {
                $plan = $invoice->subscription_plan_id
                    ? Plan::query()->find($invoice->subscription_plan_id)
                    : null;
                $planUnavailable = $invoice->billing_category !== 'hosting_maintenance'
                    && $invoice->subscription_plan_name !== null
                    && (! $plan || ! $plan->is_active);
                if ($planUnavailable) {
                    $invoice->update([
                        'status' => 'needs_staff_action',
                        'notes' => trim(($invoice->notes ?? '').' [paid_plan_unavailable_at_settlement]'),
                    ]);
                    $this->notifyUnavailableSubscriptionPlan($invoice);
                } else {
                    $sub = Subscription::withoutGlobalScopes()->lockForUpdate()->find($invoice->subscription_id);
                    if ($sub) {
                        $changes = ['pending_plan_id' => null, 'pending_billing_cycle' => null];
                        if ($invoice->subscription_plan_id !== null) {
                            $changes['plan_id'] = $invoice->subscription_plan_id;
                        }
                        if ($invoice->subscription_billing_cycle !== null) {
                            $changes['billing_cycle'] = $invoice->subscription_billing_cycle;
                        }
                        if ($invoice->billing_category === 'perpetual_license') {
                            $changes['renews_at'] = now()->addYearNoOverflow();
                        }
                        if ($sub->pending_plan_id !== null && (int) $sub->pending_plan_id !== (int) $invoice->subscription_plan_id) {
                            $changes['pending_plan_id'] = $sub->pending_plan_id;
                        }
                        if ($sub->pending_billing_cycle !== null && $sub->pending_billing_cycle !== $invoice->subscription_billing_cycle) {
                            $changes['pending_billing_cycle'] = $sub->pending_billing_cycle;
                        }
                        $shouldActivate = in_array($sub->status, ['awaiting_payment', 'past_due', 'suspended'], true);
                        if ($shouldActivate) {
                            $changes['status'] = 'active';
                        }
                        $sub->update($changes);
                        if ($shouldActivate && $invoice->tenant->status === 'suspended') {
                            $invoice->tenant->update([
                                'status' => 'active',
                                'suspended_at' => null,
                                'suspension_reason' => null,
                            ]);
                        }
                    }
                }
            }

            $this->accounting->recordPlatformInvoiceExpense($invoice, $lockedPayment);

            return $lockedPayment;
        });
    }

    private function notifyUnavailableSubscriptionPlan(PlatformInvoice $invoice): void
    {
        $message = "Invoice {$invoice->invoice_number} was paid, but its subscription plan '{$invoice->subscription_plan_name}' is unavailable. Staff action is required; the paid amount remains on the invoice for resolution.";
        $tenantUsers = User::withoutGlobalScopes()
            ->where('tenant_id', $invoice->tenant_id)
            ->where('status', 'active')
            ->get();
        $tenantAdmins = $tenantUsers->filter(fn ($user): bool => $user->isTenantOwner());
        ($tenantAdmins->isNotEmpty() ? $tenantAdmins : $tenantUsers->take(1))->each(
            fn ($user) => $user->notify(new WorkspaceAlert([
                'title' => 'Paid subscription needs staff action',
                'message' => $message,
                'url' => route('tenant.subscription.invoices.show', $invoice),
                'kind' => 'billing',
            ]))
        );

        PlatformUser::query()->where('status', 'active')->get()
            ->filter(fn (PlatformUser $user): bool => $user->hasPermission('platform.billing.subscriptions.manage'))
            ->each(fn (PlatformUser $user) => $user->notify(new WorkspaceAlert([
                'title' => 'Paid subscription plan needs review',
                'message' => $message,
                'url' => route('platform.billing.invoices.show', $invoice),
                'kind' => 'billing',
            ])));
    }

    /**
     * Record a refund against a payment.
     */
    public function recordRefund(
        PlatformPayment $payment,
        string $amount,
        string $reason,
        ?PlatformUser $actor = null
    ): PlatformRefund {
        $amount = number_format((float) $amount, 2, '.', '');

        if (bccomp($amount, '0.00', 2) <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Refund amount must be greater than zero.',
            ]);
        }

        $refundableBalance = $payment->refundableBalance();
        if (bccomp($amount, $refundableBalance, 2) > 0) {
            throw ValidationException::withMessages([
                'amount' => "Refund amount ({$amount}) exceeds available payment balance ({$refundableBalance}).",
            ]);
        }

        return DB::transaction(function () use ($payment, $amount, $reason, $actor): PlatformRefund {
            $invoice = $payment->invoice;

            $refund = PlatformRefund::query()->create([
                'platform_payment_id' => $payment->id,
                'platform_invoice_id' => $invoice->id,
                'tenant_id' => $payment->tenant_id,
                'platform_user_id' => $actor?->id,
                'refund_reference' => 'REF-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                'amount' => $amount,
                'reason' => $reason,
                'status' => 'completed',
                'processed_at' => now(),
            ]);

            // Update payment status
            $remaining = bcsub($payment->refundableBalance(), $amount, 2);
            $payment->update([
                'status' => bccomp($remaining, '0.00', 2) <= 0 ? 'refunded' : 'partially_refunded',
            ]);

            // Update invoice balances
            $newAmountPaid = bcsub((string) $invoice->amount_paid, $amount, 2);
            $newAmountDue = bcsub((string) $invoice->total_amount, $newAmountPaid, 2);

            $invoice->update([
                'amount_paid' => $newAmountPaid,
                'amount_due' => $newAmountDue,
                'status' => bccomp($newAmountPaid, '0.00', 2) <= 0 ? 'issued' : 'partially_paid',
                'paid_at' => null,
            ]);

            return $refund;
        });
    }

    /**
     * Void an unpaid invoice.
     */
    public function voidInvoice(PlatformInvoice $invoice, string $reason, ?PlatformUser $actor = null): PlatformInvoice
    {
        if (bccomp((string) $invoice->amount_paid, '0.00', 2) > 0) {
            throw ValidationException::withMessages([
                'invoice' => 'Cannot void an invoice that has recorded payments. Process refunds first.',
            ]);
        }

        if (in_array($invoice->status, ['voided', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'invoice' => "Invoice is already {$invoice->status}.",
            ]);
        }

        $invoice->update([
            'status' => 'voided',
            'notes' => trim(($invoice->notes ?? '')."\nVoided on ".now()->toIso8601String().": {$reason}"),
        ]);

        return $invoice;
    }

    /**
     * Run the automated dunning cycle across overdue invoices.
     *
     * @return array{overdue_evaluated: int, events_created: int, subscriptions_past_due: int, tenants_suspended: int}
     */
    public function processDunning(?Carbon $asOf = null): array
    {
        $asOf = $asOf ?? now();
        $today = $asOf->copy()->startOfDay();

        $overdueInvoices = PlatformInvoice::query()
            ->whereIn('status', ['issued', 'partially_paid'])
            ->where('due_date', '<', $today->toDateString())
            ->where('amount_due', '>', 0)
            ->with(['tenant', 'subscription'])
            ->get();

        $eventsCreated = 0;
        $subscriptionsPastDue = 0;
        $tenantsSuspended = 0;

        foreach ($overdueInvoices as $invoice) {
            $daysOverdue = (int) Carbon::parse($invoice->due_date)->diffInDays($today);

            $stage = match (true) {
                $daysOverdue >= 14 => 'suspended',
                $daysOverdue >= 7 => 'overdue_7d',
                $daysOverdue >= 3 => 'overdue_3d',
                default => 'overdue_1d',
            };

            // Check if this dunning event stage was already triggered for this invoice
            $alreadyTriggered = PlatformDunningEvent::query()
                ->where('platform_invoice_id', $invoice->id)
                ->where('stage', $stage)
                ->exists();

            if (! $alreadyTriggered) {
                PlatformDunningEvent::query()->create([
                    'tenant_id' => $invoice->tenant_id,
                    'platform_invoice_id' => $invoice->id,
                    'stage' => $stage,
                    'channel' => 'email',
                    'status' => 'sent',
                    'triggered_at' => now(),
                    'details' => [
                        'days_overdue' => $daysOverdue,
                        'amount_due' => $invoice->amount_due,
                        'invoice_number' => $invoice->invoice_number,
                    ],
                ]);
                $eventsCreated++;
            }

            // Update subscription state
            $sub = $invoice->subscription;
            if ($invoice->billing_category === 'hosting_maintenance') {
                continue;
            }
            if ($stage === 'suspended') {
                if ($sub && $sub->status !== 'suspended') {
                    $sub->update(['status' => 'suspended']);
                    $subscriptionsPastDue++;
                }

                // Suspend tenant if not already suspended (guarantee: never suspended twice by duplicate events)
                if ($invoice->tenant->status !== 'suspended') {
                    $invoice->tenant->update([
                        'status' => 'suspended',
                        'suspended_at' => now(),
                        'suspension_reason' => "Billing dunning: invoice {$invoice->invoice_number} is {$daysOverdue} days overdue.",
                    ]);
                    $tenantsSuspended++;
                }
            } elseif ($stage !== 'suspended' && $sub && $sub->status === 'active') {
                $sub->update(['status' => 'past_due']);
                $subscriptionsPastDue++;
            }
        }

        return [
            'overdue_evaluated' => $overdueInvoices->count(),
            'events_created' => $eventsCreated,
            'subscriptions_past_due' => $subscriptionsPastDue,
            'tenants_suspended' => $tenantsSuspended,
        ];
    }

    /**
     * Get aggregate platform billing and collections metrics.
     *
     * @return array<string, mixed>
     */
    public function getBillingSummary(): array
    {
        $invoices = PlatformInvoice::query()->whereNotIn('status', ['voided', 'cancelled'])->get();

        $totalInvoiced = '0.00';
        $totalCollected = '0.00';
        $totalOutstanding = '0.00';

        foreach ($invoices as $inv) {
            $totalInvoiced = bcadd($totalInvoiced, (string) $inv->total_amount, 2);
            $totalCollected = bcadd($totalCollected, (string) $inv->amount_paid, 2);
            if (! $inv->isPaid()) {
                $totalOutstanding = bcadd($totalOutstanding, (string) $inv->amount_due, 2);
            }
        }

        $collectionRate = bccomp($totalInvoiced, '0.00', 2) > 0
            ? bcmul(bcdiv($totalCollected, $totalInvoiced, 4), '100.00', 2)
            : '0.00';

        $overdueCount = PlatformInvoice::query()
            ->whereIn('status', ['issued', 'partially_paid'])
            ->where('due_date', '<', now()->toDateString())
            ->where('amount_due', '>', 0)
            ->count();

        return [
            'total_invoiced' => $totalInvoiced,
            'total_collected' => $totalCollected,
            'total_outstanding' => $totalOutstanding,
            'collection_rate' => $collectionRate,
            'overdue_count' => $overdueCount,
        ];
    }
}
