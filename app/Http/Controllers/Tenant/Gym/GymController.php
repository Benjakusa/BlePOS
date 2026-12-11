<?php

namespace App\Http\Controllers\Tenant\Gym;

use App\Http\Controllers\Controller;
use App\Models\GymCheckin;
use App\Models\GymClass;
use App\Models\GymClassBooking;
use App\Models\GymMember;
use App\Models\GymPayment;
use App\Models\GymPlan;
use App\Models\GymSubscription;
use App\Models\GymTrainer;
use App\Models\MpesaTransaction;
use App\Models\Shop;
use App\Services\AccountingService;
use App\Services\GymCheckinService;
use App\Services\ModulePaymentService;
use App\Services\MpesaStkPushService;
use App\Services\SaleService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class GymController extends Controller
{
    public function __construct(private readonly ModulePaymentService $payments) {}

    // Dashboard
    public function index(): View
    {
        $members = GymMember::withoutTrashed()->count();
        $activeSubscriptions = GymSubscription::where('status', 'active')->count();
        $todayCheckins = GymCheckin::whereDate('checked_in_at', today())->count();
        $upcomingClasses = GymClass::where('scheduled_at', '>=', now())->where('is_cancelled', false)->count();

        return view('tenant.gym.index', compact('members', 'activeSubscriptions', 'todayCheckins', 'upcomingClasses'));
    }

    // Members CRUD
    public function members(): View
    {
        return view('tenant.gym.members', ['members' => GymMember::withoutTrashed()->paginate(20)]);
    }

    public function createMember(): View
    {
        return view('tenant.gym.members-create');
    }

    public function storeMember(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => 'nullable|email',
            'dob' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);
        GymMember::create($data);

        return redirect()->route('tenant.gym.members')->with('success', 'Member added.');
    }

    public function editMember(GymMember $member): View
    {
        return view('tenant.gym.members-edit', compact('member'));
    }

    public function updateMember(Request $r, GymMember $member): RedirectResponse
    {
        $data = $r->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => 'nullable|email',
            'dob' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);
        $member->update($data);

        return redirect()->route('tenant.gym.members')->with('success', 'Member updated.');
    }

    // Plans CRUD
    public function plans(): View
    {
        return view('tenant.gym.plans', ['plans' => GymPlan::withoutTrashed()->paginate(20)]);
    }

    public function createPlan(): View
    {
        return view('tenant.gym.plans-create');
    }

    public function storePlan(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'name' => 'required|string|max:255',
            'billing_cycle' => 'required|in:monthly,weekly,sessions',
            'price' => 'required|numeric|min:0',
            'session_credits' => 'nullable|integer|min:1',
        ]);
        GymPlan::create($data);

        return redirect()->route('tenant.gym.plans')->with('success', 'Plan created.');
    }

    // Subscriptions
    public function subscriptions(): View
    {
        return view('tenant.gym.subscriptions', [
            'tenant' => TenantContext::getTenant(),
            'subscriptions' => GymSubscription::with(['member', 'plan'])->paginate(20),
        ]);
    }

    public function createSubscription(): View
    {
        return view('tenant.gym.subscriptions-create', [
            'tenant' => TenantContext::getTenant(),
            'members' => GymMember::all(),
            'plans' => GymPlan::where('is_active', true)->get(),
        ]);
    }

    public function storeSubscription(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'member_id' => 'required|integer',
            'plan_id' => 'required|integer',
            'start_date' => 'required|date',
            'method' => 'required|in:cash,mpesa,split',
            'cash_amount' => 'required_if:method,split|nullable|numeric|gt:0',
            'reference' => 'nullable|string|max:100',
            'amount' => 'required|numeric|min:0',
            'mpesa_phone' => 'nullable|string|max:20',
            'mpesa_transaction_id' => 'nullable|integer',
        ]);
        $this->validateSplitPaymentAmounts(
            $data['method'],
            (float) $data['amount'],
            $data['cash_amount'] ?? null,
            $data['mpesa_transaction_id'] ?? null,
        );
        $plan = GymPlan::findOrFail($data['plan_id']);
        $endDate = match ($plan->billing_cycle) {
            'monthly' => Carbon::parse($data['start_date'])->addMonth(),
            'weekly' => Carbon::parse($data['start_date'])->addWeek(),
            'sessions' => Carbon::parse($data['start_date'])->addMonth(),
        };
        $tenant = TenantContext::getTenant();

        DB::transaction(function () use ($data, $plan, $endDate, $tenant): void {
            $sub = GymSubscription::create([
                'member_id' => $data['member_id'],
                'plan_id' => $data['plan_id'],
                'status' => 'active',
                'start_date' => $data['start_date'],
                'end_date' => $endDate,
                'session_credits_remaining' => $plan->session_credits,
            ]);

            $this->recordSubscriptionPayments(
                tenantId: (int) $tenant->id,
                subscription: $sub,
                data: $data,
                operationType: 'gym_subscription_create',
                fingerprintSubjectId: (int) $data['member_id'],
                fingerprintMismatchMessage: 'This M-Pesa transaction does not belong to the selected member.',
                amountMismatchMessage: 'Confirmed M-Pesa amount does not match the subscription amount.',
            );
        });

        return redirect()->route('tenant.gym.subscriptions')->with('success', 'Subscription created.');
    }

    public function initiateCreateMpesaStkPush(Request $r, MpesaStkPushService $stkPush): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $data = $r->validate([
            'member_id' => ['required', 'integer'],
            'phone_number' => ['required', 'string', 'min:9', 'max:20'],
            'amount' => ['required', 'numeric', 'min:1'],
            'method' => ['nullable', 'in:mpesa,split'],
            'cash_amount' => ['nullable', 'numeric', 'gt:0'],
        ]);

        $amount = $this->resolveStkChargeAmount(
            (string) ($data['method'] ?? 'mpesa'),
            (float) $data['amount'],
            $data['cash_amount'] ?? null,
        );
        abort_if(abs($amount - ceil($amount)) > 0.00001, 422, 'M-Pesa STK payments must be a whole number of shillings.');

        $branchId = ShopContext::getShopId()
            ?? $r->user()->shops()->value('shops.id')
            ?? Shop::query()->where('tenant_id', $tenant->id)->value('id');
        abort_if(! $branchId, 422, 'Select a branch before initiating M-Pesa STK Push.');

        $fingerprint = hash('sha256', implode('|', [
            'gym_subscription_create',
            $tenant->id,
            $data['member_id'],
        ]));

        try {
            $result = $stkPush->initiate(
                tenantId: $tenant->id,
                branchId: (int) $branchId,
                phoneNumber: $data['phone_number'],
                amount: $amount,
                accountReference: 'GYMSUB-'.$data['member_id'],
                description: 'Gym Subscription Payment',
                operationType: 'gym_subscription_create',
                operationFingerprint: $fingerprint,
                idempotencyKey: trim((string) ($r->header('Idempotency-Key') ?: 'gym-create-'.$fingerprint)),
            );
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'customer_message' => 'M-Pesa STK Push could not be started. Check the tenant or branch M-Pesa credentials and try again.',
            ], 422);
        }

        $httpStatus = match ($result['status']) {
            'confirmed' => 200,
            'initiated', 'unknown' => 202,
            default => 422,
        };

        return response()->json([
            'success' => in_array($result['status'], ['initiated', 'confirmed'], true),
            'status' => $result['status'],
            'transaction_id' => $result['transaction_id'],
            'customer_message' => $result['customer_message'],
            'amount' => number_format($amount, 2, '.', ''),
        ], $httpStatus);
    }

    // Freeze subscription
    public function freezeSubscription(Request $r, GymSubscription $subscription): RedirectResponse
    {
        abort_if($subscription->status !== 'active', 422, 'Only active subscriptions can be frozen.');
        $data = $r->validate([
            'freeze_start' => 'required|date',
            'freeze_end' => 'required|date|after:freeze_start',
        ]);
        $days = Carbon::parse($data['freeze_start'])->diffInDays(Carbon::parse($data['freeze_end']));
        $subscription->update([
            'status' => 'frozen',
            'freeze_start' => $data['freeze_start'],
            'freeze_end' => $data['freeze_end'],
            'end_date' => Carbon::parse($subscription->end_date)->addDays($days),
        ]);

        return back()->with('success', 'Subscription frozen. End date extended by '.$days.' days.');
    }

    // Unfreeze subscription early
    public function unfreezeSubscription(GymSubscription $subscription): RedirectResponse
    {
        abort_if($subscription->status !== 'frozen', 422, 'Only frozen subscriptions can be unfrozen.');

        $endDate = Carbon::parse($subscription->end_date);
        if ($subscription->freeze_start && $subscription->freeze_end) {
            $freezeStart = Carbon::parse($subscription->freeze_start);
            $freezeEnd = Carbon::parse($subscription->freeze_end);
            $unusedFrom = today()->greaterThan($freezeStart) ? today() : $freezeStart;
            if ($unusedFrom->lessThan($freezeEnd)) {
                $unusedDays = $unusedFrom->diffInDays($freezeEnd);
                $endDate = $endDate->subDays($unusedDays);
            }
        }

        $subscription->update([
            'status' => 'active',
            'freeze_start' => null,
            'freeze_end' => null,
            'end_date' => $endDate,
        ]);

        return back()->with('success', 'Subscription unfrozen and reactivated.');
    }

    // Renew subscription (cash, M-Pesa, or split)
    public function renewSubscription(Request $r, GymSubscription $subscription): RedirectResponse
    {
        $data = $r->validate([
            'method' => 'required|in:cash,mpesa,split',
            'cash_amount' => 'required_if:method,split|nullable|numeric|gt:0',
            'reference' => 'nullable|string|max:100',
            'amount' => 'required|numeric|min:0',
            'mpesa_phone' => 'nullable|string|max:20',
            'mpesa_transaction_id' => 'nullable|integer',
        ]);
        $this->validateSplitPaymentAmounts(
            $data['method'],
            (float) $data['amount'],
            $data['cash_amount'] ?? null,
            $data['mpesa_transaction_id'] ?? null,
        );
        $plan = $subscription->plan;
        $baseDate = Carbon::parse($subscription->end_date)->isPast() ? today() : Carbon::parse($subscription->end_date);
        $newEnd = match ($plan->billing_cycle) {
            'monthly' => $baseDate->copy()->addMonth(),
            'weekly' => $baseDate->copy()->addWeek(),
            default => $baseDate->copy()->addMonth(),
        };
        $tenant = TenantContext::getTenant();

        DB::transaction(function () use ($data, $subscription, $plan, $newEnd, $tenant): void {
            $subscription->update([
                'status' => 'active',
                'freeze_start' => null,
                'freeze_end' => null,
                'end_date' => $newEnd,
                'session_credits_remaining' => $plan->session_credits,
            ]);

            $this->recordSubscriptionPayments(
                tenantId: (int) $tenant->id,
                subscription: $subscription,
                data: $data,
                operationType: 'gym_subscription_renew',
                fingerprintSubjectId: (int) $subscription->id,
                fingerprintMismatchMessage: 'This M-Pesa transaction does not belong to the selected subscription.',
                amountMismatchMessage: 'Confirmed M-Pesa amount does not match the renewal amount.',
            );
        });

        return back()->with('success', 'Subscription renewed to '.Carbon::parse($newEnd)->toDateString());
    }

    public function initiateRenewalMpesaStkPush(Request $r, GymSubscription $subscription, MpesaStkPushService $stkPush): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $data = $r->validate([
            'phone_number' => ['required', 'string', 'min:9', 'max:20'],
            'amount' => ['required', 'numeric', 'min:1'],
            'method' => ['nullable', 'in:mpesa,split'],
            'cash_amount' => ['nullable', 'numeric', 'gt:0'],
        ]);

        $amount = $this->resolveStkChargeAmount(
            (string) ($data['method'] ?? 'mpesa'),
            (float) $data['amount'],
            $data['cash_amount'] ?? null,
        );
        abort_if(abs($amount - ceil($amount)) > 0.00001, 422, 'M-Pesa STK payments must be a whole number of shillings.');

        $branchId = ShopContext::getShopId()
            ?? $subscription->shop_id
            ?? $r->user()->shops()->value('shops.id')
            ?? Shop::query()->where('tenant_id', $tenant->id)->value('id');
        abort_if(! $branchId, 422, 'Select a branch before initiating M-Pesa STK Push.');

        $fingerprint = hash('sha256', implode('|', [
            'gym_subscription_renew',
            $tenant->id,
            $subscription->id,
        ]));

        try {
            $result = $stkPush->initiate(
                tenantId: $tenant->id,
                branchId: (int) $branchId,
                phoneNumber: $data['phone_number'],
                amount: $amount,
                accountReference: 'GYMREN-'.$subscription->id,
                description: 'Gym Subscription Renewal',
                operationType: 'gym_subscription_renew',
                operationFingerprint: $fingerprint,
                idempotencyKey: trim((string) ($r->header('Idempotency-Key') ?: 'gym-renew-'.$fingerprint)),
            );
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'customer_message' => 'M-Pesa STK Push could not be started. Check the tenant or branch M-Pesa credentials and try again.',
            ], 422);
        }

        $httpStatus = match ($result['status']) {
            'confirmed' => 200,
            'initiated', 'unknown' => 202,
            default => 422,
        };

        return response()->json([
            'success' => in_array($result['status'], ['initiated', 'confirmed'], true),
            'status' => $result['status'],
            'transaction_id' => $result['transaction_id'],
            'customer_message' => $result['customer_message'],
            'amount' => number_format($amount, 2, '.', ''),
        ], $httpStatus);
    }

    private function validateSplitPaymentAmounts(
        string $method,
        float $totalAmount,
        mixed $cashAmountInput,
        mixed $mpesaTransactionId,
    ): void {
        if ($method !== 'split') {
            return;
        }

        if (! is_numeric($cashAmountInput) || (float) $cashAmountInput <= 0 || (float) $cashAmountInput >= $totalAmount) {
            throw ValidationException::withMessages([
                'cash_amount' => 'Enter a cash portion greater than zero and less than the total amount.',
            ]);
        }

        $mpesaPortion = round($totalAmount - (float) $cashAmountInput, 2);
        if (abs($mpesaPortion - ceil($mpesaPortion)) > 0.00001) {
            throw ValidationException::withMessages([
                'cash_amount' => 'The remaining M-Pesa amount must be a whole number of shillings.',
            ]);
        }

        if (empty($mpesaTransactionId)) {
            throw ValidationException::withMessages([
                'mpesa_transaction_id' => 'Send the M-Pesa prompt and wait for confirmation before completing a split payment.',
            ]);
        }
    }

    private function resolveStkChargeAmount(string $method, float $totalAmount, mixed $cashAmountInput): float
    {
        if ($method !== 'split') {
            return $totalAmount;
        }

        abort_unless(
            is_numeric($cashAmountInput) && (float) $cashAmountInput > 0 && (float) $cashAmountInput < $totalAmount,
            422,
            'Enter a cash portion greater than zero and less than the total amount.'
        );

        return round($totalAmount - (float) $cashAmountInput, 2);
    }

    private function recordSubscriptionPayments(
        int $tenantId,
        GymSubscription $subscription,
        array $data,
        string $operationType,
        int $fingerprintSubjectId,
        string $fingerprintMismatchMessage,
        string $amountMismatchMessage,
    ): void {
        $reference = $data['reference'] ?? null;
        $totalAmount = (float) $data['amount'];
        $cashAmount = $data['method'] === 'split' ? round((float) $data['cash_amount'], 2) : null;
        $mpesaAmount = $data['method'] === 'split'
            ? round($totalAmount - $cashAmount, 2)
            : $totalAmount;

        if (in_array($data['method'], ['mpesa', 'split'], true) && ! empty($data['mpesa_transaction_id'])) {
            $tx = MpesaTransaction::query()
                ->where('tenant_id', $tenantId)
                ->where('operation_type', $operationType)
                ->lockForUpdate()
                ->findOrFail((int) $data['mpesa_transaction_id']);

            abort_unless($tx->status === 'confirmed', 422, 'M-Pesa payment has not been confirmed yet.');
            abort_if($tx->operation_completed_at !== null, 409, 'This M-Pesa transaction has already been applied.');
            $expectedFingerprint = hash('sha256', implode('|', [
                $operationType,
                $tenantId,
                $fingerprintSubjectId,
            ]));
            abort_unless(hash_equals((string) $tx->operation_fingerprint, $expectedFingerprint), 409, $fingerprintMismatchMessage);
            abort_unless(bccomp((string) $tx->amount, number_format($mpesaAmount, 2, '.', ''), 2) === 0, 409, $amountMismatchMessage);

            $reference = $reference ?: $tx->provider_receipt;
            $tx->forceFill(['operation_completed_at' => now()])->save();
        }

        if ($data['method'] === 'split') {
            $cashStr = number_format($cashAmount, 2, '.', '');
            $mpesaStr = number_format($mpesaAmount, 2, '.', '');
            $totalStr = number_format($totalAmount, 2, '.', '');
            $splitMetaBase = [
                'split' => true,
                'split_group' => (string) Str::uuid(),
                'total_amount' => $totalStr,
                'cash_amount' => $cashStr,
                'mpesa_amount' => $mpesaStr,
            ];
            $splitNote = "Split payment (Cash KES {$cashStr} + M-Pesa KES {$mpesaStr})";

            $cashMeta = array_merge($this->payments->preparePayment(
                $tenantId,
                ShopContext::getShopId(),
                'cash',
                $cashAmount,
                'gym',
                $reference
            ), $splitMetaBase);

            $cashPay = GymPayment::create([
                'subscription_id' => $subscription->id,
                'member_id' => $subscription->member_id,
                'amount' => $cashStr,
                'method' => 'cash',
                'reference' => 'SPLIT-CASH-'.strtoupper(Str::random(5)),
                'payment_meta' => $cashMeta,
                'paid_at' => now(),
                'notes' => $splitNote,
            ]);
            app(AccountingService::class)->recordModuleRevenueJournal(
                tenant: TenantContext::getTenant(),
                shop: ShopContext::getShop(),
                method: 'cash',
                amount: $cashStr,
                description: 'Gym Membership Payment #'.$cashPay->reference,
                referenceType: 'GymPayment',
                referenceId: (string) $cashPay->id,
                user: auth()->user(),
                entryDate: now()->toDateString()
            );

            $mpesaMeta = array_merge($this->payments->preparePayment(
                $tenantId,
                ShopContext::getShopId(),
                'mpesa',
                $mpesaAmount,
                'gym',
                $reference
            ), $splitMetaBase);
            $mpesaMeta['mpesa_phone'] = $data['mpesa_phone'] ?? null;
            $mpesaMeta['mpesa_transaction_id'] = ! empty($data['mpesa_transaction_id']) ? (int) $data['mpesa_transaction_id'] : null;

            $mpesaPay = GymPayment::create([
                'subscription_id' => $subscription->id,
                'member_id' => $subscription->member_id,
                'amount' => $mpesaStr,
                'method' => 'mpesa',
                'reference' => $reference,
                'payment_meta' => $mpesaMeta,
                'paid_at' => now(),
                'notes' => $splitNote,
            ]);
            app(AccountingService::class)->recordModuleRevenueJournal(
                tenant: TenantContext::getTenant(),
                shop: ShopContext::getShop(),
                method: 'mpesa',
                amount: $mpesaStr,
                description: 'Gym Membership Payment #'.$mpesaPay->reference,
                referenceType: 'GymPayment',
                referenceId: (string) $mpesaPay->id,
                user: auth()->user(),
                entryDate: now()->toDateString()
            );

            return;
        }

        $payMeta = $this->payments->preparePayment(
            $tenantId,
            ShopContext::getShopId(),
            $data['method'],
            $totalAmount,
            'gym',
            $reference
        );
        if ($data['method'] === 'mpesa') {
            $payMeta['mpesa_phone'] = $data['mpesa_phone'] ?? null;
            $payMeta['mpesa_transaction_id'] = ! empty($data['mpesa_transaction_id']) ? (int) $data['mpesa_transaction_id'] : null;
        }

        $gp = GymPayment::create([
            'subscription_id' => $subscription->id,
            'member_id' => $subscription->member_id,
            'amount' => $totalAmount,
            'method' => $data['method'],
            'reference' => $reference,
            'payment_meta' => $payMeta,
            'paid_at' => now(),
        ]);
        app(AccountingService::class)->recordModuleRevenueJournal(
            tenant: TenantContext::getTenant(),
            shop: ShopContext::getShop(),
            method: (string) $data['method'],
            amount: (string) $totalAmount,
            description: 'Gym Membership Payment #'.$gp->reference,
            referenceType: 'GymPayment',
            referenceId: (string) $gp->id,
            user: auth()->user(),
            entryDate: now()->toDateString()
        );
    }

    public function renewalMpesaStkStatus(
        Request $r,
        MpesaTransaction $transaction,
        MpesaStkPushService $stkPush,
        SaleService $sales,
    ): JsonResponse {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless((int) $transaction->tenant_id === (int) $tenant->id, 404);
        abort_unless(in_array($transaction->operation_type, ['gym_subscription_renew', 'gym_subscription_create'], true), 404);

        $message = null;
        if ($r->boolean('fetch') && in_array($transaction->status, [
            MpesaTransaction::STATUS_PENDING,
            MpesaTransaction::STATUS_UNKNOWN,
            MpesaTransaction::STATUS_TIMED_OUT,
        ], true)) {
            $message = $stkPush->reconcileLiveStatus($transaction, $sales);
            $transaction->refresh();
        }

        return response()->json([
            'transaction_status' => $transaction->status,
            'provider_receipt' => $transaction->provider_receipt,
            'result_description' => $transaction->result_description,
            'message' => $message,
        ]);
    }

    // Check-in
    public function checkin(): View
    {
        return view('tenant.gym.checkin', [
            'recentCheckins' => GymCheckin::with('member')->latest()->limit(20)->get(),
        ]);
    }

    public function processCheckin(Request $r, GymCheckinService $checkins): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $data = $r->validate([
            'member_id' => 'required|integer',
            'method' => 'required|in:manual,barcode,qr',
        ]);
        $member = GymMember::where('tenant_id', $tenant->id)->findOrFail($data['member_id']);
        $result = $checkins->checkIn((int) $tenant->id, ShopContext::getShopId(), $member, $data['method']);

        if (! $result['ok']) {
            return back()->withInput()->withErrors(['member_id' => $result['error']]);
        }

        return back()->with('success', 'Check-in recorded.');
    }

    // Classes
    public function classes(): View
    {
        return view('tenant.gym.classes', ['classes' => GymClass::with('trainer')->paginate(20)]);
    }

    public function createClass(): View
    {
        return view('tenant.gym.classes-create', ['trainers' => GymTrainer::where('is_active', true)->get()]);
    }

    public function storeClass(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'name' => 'required|string|max:255',
            'trainer_id' => 'nullable|integer',
            'scheduled_at' => 'required|date',
            'duration_minutes' => 'required|integer|min:1',
            'capacity' => 'required|integer|min:1',
        ]);
        GymClass::create($data);

        return redirect()->route('tenant.gym.classes')->with('success', 'Class scheduled.');
    }

    // Book a class
    public function bookClass(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'class_id' => 'required|integer',
            'member_id' => 'required|integer',
        ]);
        $class = GymClass::findOrFail($data['class_id']);
        abort_if($class->is_cancelled, 422, 'Class is cancelled.');
        $confirmedCount = GymClassBooking::where('class_id', $class->id)->where('status', 'confirmed')->count();
        $status = $confirmedCount >= $class->capacity ? 'waitlisted' : 'confirmed';
        GymClassBooking::create(['class_id' => $class->id, 'member_id' => $data['member_id'], 'status' => $status]);

        return back()->with('success', 'Booking '.$status.'.');
    }

    // Mark attendance (deducts session credit)
    public function markAttendance(GymClassBooking $booking): RedirectResponse
    {
        $sub = GymSubscription::where('member_id', $booking->member_id)->where('status', 'active')->latest()->first();
        if ($sub && $sub->plan && $sub->plan->billing_cycle === 'sessions') {
            if (($sub->session_credits_remaining ?? 0) <= 0) {
                return back()->withErrors(['error' => 'No session credits remaining.']);
            }
            $sub->decrement('session_credits_remaining');
        }
        $booking->update(['status' => 'attended', 'attended_at' => now()]);

        return back()->with('success', 'Attendance marked.');
    }

    // Trainers
    public function trainers(): View
    {
        return view('tenant.gym.trainers', ['trainers' => GymTrainer::withoutTrashed()->paginate(20)]);
    }

    public function createTrainer(): View
    {
        return view('tenant.gym.trainers-create');
    }

    public function storeTrainer(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => 'nullable|email',
            'commission_rate' => 'required|numeric|min:0|max:100',
        ]);
        GymTrainer::create($data);

        return redirect()->route('tenant.gym.trainers')->with('success', 'Trainer added.');
    }
}
