<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\MpesaTransaction;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\PlatformPayment;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\MpesaStkPushService;
use App\Services\OneOffPlanPricing;
use App\Services\PlatformBillingService;
use App\Services\TenantContext;
use App\Services\WorkspaceNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenantSubscriptionController extends Controller
{
    public function index(): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $subscription = Subscription::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with('plan')
            ->latest('id')
            ->first();

        $plans = Plan::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('pricing_model', 'one_off')->orWhere('monthly_price', '>', 0))
            ->orderBy('monthly_price')
            ->get();
        $previewPlans = $plans->keyBy('id');
        if ($subscription?->plan && ! $previewPlans->has($subscription->plan_id)) {
            $previewPlans->put($subscription->plan_id, $subscription->plan);
        }

        $oneOffCounts = app(OneOffPlanPricing::class)->tenantCounts($tenant);
        $oneOffEstimates = $previewPlans->where('pricing_model', 'one_off')->mapWithKeys(function (Plan $plan) use ($oneOffCounts): array {
            $pricing = app(OneOffPlanPricing::class);

            return [$plan->id => [
                'license' => $pricing->total($pricing->licenseItems($plan, $oneOffCounts)),
                'annual_service' => $pricing->total($pricing->serviceItems($plan, $oneOffCounts)),
            ]];
        });
        $planPreviews = $previewPlans->mapWithKeys(function (Plan $plan) use ($oneOffEstimates): array {
            return [$plan->id => [
                'name' => $plan->name,
                'description' => $plan->description,
                'features' => $plan->featureLabels(),
                'pricing_model' => $plan->pricing_model,
                'currency' => $plan->currency,
                'monthly_price' => (float) $plan->monthly_price,
                'annual_price' => (float) $plan->annual_price,
                'tax_rate' => 16,
                'license_estimate' => (float) ($oneOffEstimates[$plan->id]['license'] ?? 0),
                'annual_support_estimate' => (float) ($oneOffEstimates[$plan->id]['annual_service'] ?? 0),
                'due_now_estimate' => (float) ($oneOffEstimates[$plan->id]['license'] ?? 0) + (float) ($oneOffEstimates[$plan->id]['annual_service'] ?? 0),
                'max_shops' => $plan->max_shops,
                'max_users' => $plan->max_users,
                'max_registers' => $plan->max_registers,
                'max_warehouses' => $plan->max_warehouses,
            ]];
        });

        $invoices = PlatformInvoice::query()
            ->where('tenant_id', $tenant->id)
            ->with('items')
            ->latest('id')
            ->get();

        $payments = PlatformPayment::query()
            ->where('tenant_id', $tenant->id)
            ->with('invoice')
            ->latest('paid_at')
            ->limit(20)
            ->get();

        return view('tenant.subscription.index', compact(
            'tenant',
            'subscription',
            'plans',
            'oneOffCounts',
            'oneOffEstimates',
            'planPreviews',
            'invoices',
            'payments'
        ));
    }

    public function showInvoice(PlatformInvoice $invoice): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless((int) $invoice->tenant_id === (int) $tenant->id, 404);

        $invoice->load(['items', 'payments' => fn ($query) => $query->latest('created_at')]);

        return view('tenant.subscription.invoice', compact('tenant', 'invoice'));
    }

    public function pay(
        Request $request,
        PlatformBillingService $billing,
        WorkspaceNotificationService $notifications
    ): RedirectResponse {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $validated = $request->validate([
            'invoice_id' => ['nullable', 'integer', 'exists:platform_invoices,id'],
            'plan_id' => ['nullable', 'required_without:invoice_id', 'integer', 'exists:plans,id'],
            'billing_cycle' => ['nullable', Rule::in(['monthly', 'annual', 'one_off'])],
            'payment_method' => ['required', Rule::in(['mpesa_stk', 'mpesa_paybill', 'card', 'bank_transfer'])],
            'phone_number' => ['nullable', 'required_if:payment_method,mpesa_stk', 'string', 'min:9', 'max:20'],
            'gateway_reference' => ['required_unless:payment_method,mpesa_stk', 'nullable', 'string', 'max:100'],
        ]);

        $subscription = Subscription::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();

        $cycle = $validated['billing_cycle'] ?? (in_array($subscription?->billing_cycle, ['monthly', 'annual'], true) ? $subscription->billing_cycle : 'monthly');

        if (! empty($validated['invoice_id'])) {
            $invoice = PlatformInvoice::query()->findOrFail($validated['invoice_id']);
            abort_unless((int) $invoice->tenant_id === (int) $tenant->id, 403);
            abort_if($invoice->isPaid(), 422, 'This invoice is already paid.');
        } else {
            $requestedPlan = Plan::query()->findOrFail($validated['plan_id']);
            if ($requestedPlan->pricing_model === 'one_off') {
                abort_unless($cycle === 'one_off', 422, 'Select the one-time perpetual license billing option.');
                [$subscription, $invoice] = $billing->purchasePerpetualLicense(
                    tenant: $tenant,
                    plan: $requestedPlan,
                    notes: 'Perpetual software license purchased through tenant self-service.',
                );
            } else {
                abort_unless($requestedPlan->pricing_model === 'recurring' && in_array($cycle, ['monthly', 'annual'], true), 422, 'Select a billing cycle supported by this plan.');
                [$subscription, $invoice] = DB::transaction(function () use ($tenant, $validated, $cycle, $billing): array {
                    // Serialize plan-invoice creation per tenant, including the first subscription.
                    Tenant::query()->lockForUpdate()->findOrFail($tenant->id);
                    $subscription = Subscription::withoutGlobalScopes()
                        ->where('tenant_id', $tenant->id)
                        ->latest('id')
                        ->lockForUpdate()
                        ->first();
                    $plan = Plan::query()->lockForUpdate()->findOrFail($validated['plan_id']);
                    abort_unless($plan->is_active && $plan->pricing_model === 'recurring', 422, 'This subscription plan is no longer available for recurring billing.');
                    $price = $cycle === 'annual' ? (float) $plan->annual_price : (float) $plan->monthly_price;
                    abort_if($price <= 0, 422, 'Please select a paid subscription plan.');
                    abort_if($subscription !== null && PlatformInvoice::query()
                        ->where('subscription_id', $subscription->id)
                        ->whereNotNull('subscription_plan_name')
                        ->whereNotIn('status', ['paid', 'voided', 'cancelled'])
                        ->exists(), 409, 'A subscription plan invoice is already awaiting payment. Pay or cancel it before requesting another plan change.');

                    if ($subscription === null) {
                        $subscription = Subscription::create([
                            'tenant_id' => $tenant->id,
                            'plan_id' => $plan->id,
                            'status' => 'awaiting_payment',
                            'billing_cycle' => $cycle,
                            'starts_at' => now(),
                        ]);
                    } else {
                        $subscription->forceFill([
                            'pending_plan_id' => $plan->id,
                            'pending_billing_cycle' => $cycle,
                        ])->save();
                    }

                    $invoice = $billing->generateInvoice(
                        tenant: $tenant,
                        subscription: $subscription,
                        items: [[
                            'description' => "{$plan->name} ({$cycle} subscription)",
                            'quantity' => 1,
                            'unit_price' => $price,
                        ]],
                        dueDate: now()->addDays(7),
                        currency: $plan->currency ?? $tenant->currency ?? 'KES',
                        notes: 'Self-service subscription payment from tenant dashboard.',
                    );
                    $invoice->forceFill([
                        'subscription_plan_id' => $plan->id,
                        'subscription_plan_name' => $plan->name,
                        'subscription_billing_cycle' => $cycle,
                    ])->save();

                    return [$subscription, $invoice];
                });
            }
        }

        $payment = DB::transaction(function () use ($invoice, $validated, $billing, $tenant): PlatformPayment {
            $lockedInvoice = PlatformInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            abort_unless((int) $lockedInvoice->tenant_id === (int) $tenant->id, 403);
            abort_if($lockedInvoice->isPaid() || in_array($lockedInvoice->status, ['voided', 'cancelled'], true), 422, 'This invoice is already paid or closed.');

            if ($validated['payment_method'] === 'mpesa_stk') {
                abort_if(MpesaTransaction::query()
                    ->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)
                    ->whereHas('platformPayment', fn ($query) => $query->where('platform_invoice_id', $lockedInvoice->id))
                    ->exists(), 409, 'An M-Pesa prompt is already pending for this invoice. Check its status before retrying.');
                abort_if(
                    $lockedInvoice->payments()
                        ->where('payment_method', 'mpesa')
                        ->where('status', 'pending')
                        ->exists(),
                    409,
                    'An M-Pesa prompt is already pending for this invoice. Check its status before retrying.'
                );
            }

            $methodForRecord = $validated['payment_method'] === 'mpesa_stk'
                ? 'mpesa'
                : $validated['payment_method'];

            return $billing->createPaymentAttempt(
                invoice: $lockedInvoice,
                amount: (string) $lockedInvoice->amount_due,
                paymentMethod: $methodForRecord,
                gatewayReference: null,
                notes: 'Payment attempt started through tenant self-service; settlement is unverified.',
            );
        });
        $amountDue = (string) $payment->amount;
        $gatewayRef = $validated['gateway_reference'] ?? null;
        if ($invoice->subscription_id) {
            $linkedSubscription = Subscription::withoutGlobalScopes()->where('tenant_id', $tenant->id)->find($invoice->subscription_id);
            if ($linkedSubscription && in_array($linkedSubscription->status, ['trial', 'trialing', 'awaiting_payment'], true)) {
                $linkedSubscription->update(['status' => 'awaiting_payment']);
            }
        }

        if ($validated['payment_method'] === 'mpesa_stk') {
            try {
                // Platform subscription payments route through the Platform M-Pesa credential (tenantId = null, branchId = null)
                $stkResult = app(MpesaStkPushService::class)->initiate(
                    tenantId: null,
                    branchId: null,
                    phoneNumber: $validated['phone_number'],
                    amount: (float) $amountDue,
                    accountReference: $invoice->invoice_number,
                    description: 'Sub Pay',
                    paymentAttempt: $payment,
                );

                if ($stkResult['status'] === 'failed') {
                    $payment->forceFill(['status' => 'failed'])->save();

                    return back()->withErrors(['payment' => $stkResult['customer_message']]);
                }

                if ($stkResult['status'] === 'unknown') {
                    return back()->withErrors(['payment' => $stkResult['customer_message']]);
                }

                $gatewayRef = $stkResult['checkout_request_id'] ?? $gatewayRef;
                $payment->forceFill(['gateway_reference' => $gatewayRef])->save();
            } catch (\Throwable $e) {
                $payment->forceFill(['status' => 'failed'])->save();

                return back()->withErrors(['payment' => 'M-Pesa STK Push failed: '.$e->getMessage()]);
            }
        }

        if ($validated['payment_method'] !== 'mpesa_stk' && $gatewayRef !== null) {
            $payment->forceFill(['gateway_reference' => $gatewayRef])->save();
        }

        $notifications->tenantPaymentAttempted($payment->fresh());

        return redirect()->route('tenant.subscription.index')
            ->with('success', "Payment attempt {$payment->payment_reference} for {$invoice->currency} {$amountDue} is linked to invoice {$invoice->invoice_number} and awaiting confirmation.");
    }
}
