<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\PlatformAuditRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class PlatformPlanController extends Controller
{
    public function __construct(
        protected PlatformAuditRecorder $audit
    ) {}

    public function index(Request $request): View
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.view'), 403);

        $plans = Plan::query()
            ->withCount(['subscriptions as active_subscribers_count' => function ($q): void {
                $q->whereIn('status', ['trial', 'active']);
            }])
            ->orderByRaw("CASE WHEN pricing_model = 'one_off' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->paginate(20);

        return view('platform.plans.index', [
            'plans' => $plans,
        ]);
    }

    public function create(Request $request): View
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.plans.manage'), 403);

        return view('platform.plans.create');
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.plans.manage'), 403);

        $validated = $this->validatedPlan($request, [
            'code' => ['required', 'string', 'max:32', 'unique:plans,code', 'alpha_dash'],
        ]);

        $validated['is_active'] = $request->boolean('is_active', true);

        $plan = Plan::create($validated);

        $this->audit->record(
            actorId: $request->user('platform')?->id,
            action: 'plan.create',
            targetType: Plan::class,
            targetId: (string) $plan->id,
            details: [
                'code' => $plan->code,
                'name' => $plan->name,
                'pricing_model' => $plan->pricing_model,
                'one_time_per_shop' => $plan->one_time_per_shop,
                'one_time_per_user' => $plan->one_time_per_user,
                'hosting_per_shop_monthly' => $plan->hosting_per_shop_monthly,
                'maintenance_per_user_monthly' => $plan->maintenance_per_user_monthly,
                'one_time_package_price' => $plan->one_time_package_price,
                'annual_support_price' => $plan->annual_support_price,
            ],
        );

        return redirect()->route('platform.plans.index')
            ->with('notice', "Plan '{$plan->name}' created successfully.");
    }

    public function edit(Request $request, Plan $plan): View
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.plans.manage'), 403);

        return view('platform.plans.edit', [
            'plan' => $plan,
        ]);
    }

    public function update(Request $request, Plan $plan): RedirectResponse
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.plans.manage'), 403);

        $validated = $this->validatedPlan($request);
        if ($validated['pricing_model'] !== $plan->pricing_model && Subscription::withoutGlobalScopes()->where('plan_id', $plan->id)->whereIn('status', ['active', 'trial', 'awaiting_payment'])->exists()) {
            return back()->withErrors(['pricing_model' => 'Plan pricing type cannot change while tenants are assigned to it.'])->withInput();
        }

        $validated['is_active'] = $request->boolean('is_active', true);

        $plan->update($validated);

        $this->audit->record(
            actorId: $request->user('platform')?->id,
            action: 'plan.update',
            targetType: Plan::class,
            targetId: (string) $plan->id,
            details: [
                'name' => $plan->name,
                'pricing_model' => $plan->pricing_model,
                'monthly_price' => $plan->monthly_price,
                'annual_price' => $plan->annual_price,
                'one_time_per_shop' => $plan->one_time_per_shop,
                'one_time_per_user' => $plan->one_time_per_user,
                'hosting_per_shop_monthly' => $plan->hosting_per_shop_monthly,
                'maintenance_per_user_monthly' => $plan->maintenance_per_user_monthly,
                'one_time_package_price' => $plan->one_time_package_price,
                'annual_support_price' => $plan->annual_support_price,
            ],
        );

        return redirect()->route('platform.plans.index')
            ->with('notice', "Plan '{$plan->name}' updated successfully.");
    }

    public function toggleStatus(Request $request, Plan $plan): RedirectResponse
    {
        abort_unless($request->user('platform')?->hasPermission('platform.billing.plans.manage'), 403);

        if (! $plan->is_active && $plan->pricing_model === 'one_off') {
            abort_if(
                (float) $plan->one_time_package_price <= 0
                    || (float) $plan->annual_support_price <= 0,
                422,
                'Set the one-time package price and annual support price before activating this plan.'
            );
        }

        $plan->is_active = ! $plan->is_active;
        $plan->save();

        $this->audit->record(
            actorId: $request->user('platform')?->id,
            action: 'plan.toggle_status',
            targetType: Plan::class,
            targetId: (string) $plan->id,
            details: ['is_active' => $plan->is_active],
        );

        $statusStr = $plan->is_active ? 'activated' : 'deactivated';

        return redirect()->route('platform.plans.index')
            ->with('notice', "Plan '{$plan->name}' has been {$statusStr}.");
    }

    /** @param array<string, array<int, mixed>> $additionalRules @return array<string, mixed> */
    private function validatedPlan(Request $request, array $additionalRules = []): array
    {
        $rules = array_merge([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'included_features' => ['nullable', 'string', 'max:5000'],
            'currency' => ['required', 'string', 'size:3'],
            'pricing_model' => ['required', 'in:recurring,one_off'],
            'monthly_price' => ['required_if:pricing_model,recurring', 'nullable', 'numeric', 'min:0'],
            'annual_price' => ['required_if:pricing_model,recurring', 'nullable', 'numeric', 'min:0'],
            'trial_days' => ['required_if:pricing_model,recurring', 'nullable', 'integer', 'min:0', 'max:365'],
            'one_time_package_price' => ['required_if:pricing_model,one_off', 'nullable', 'numeric', 'min:0'],
            'annual_support_price' => ['required_if:pricing_model,one_off', 'nullable', 'numeric', 'min:0'],
            'max_shops' => ['required', 'integer', 'min:1'],
            'max_users' => ['required', 'integer', 'min:1'],
            'max_registers' => ['required', 'integer', 'min:1'],
            'max_warehouses' => ['required', 'integer', 'min:0'],
            'is_active' => ['boolean'],
        ], $additionalRules);
        $validator = Validator::make($request->all(), $rules);
        $validator->after(function ($validator) use ($request): void {
            if ($request->input('pricing_model') !== 'one_off') {
                return;
            }

            if ((float) $request->input('one_time_package_price', 0) <= 0) {
                $validator->errors()->add('one_time_package_price', 'Set a one-time package license price.');
            }
            if ((float) $request->input('annual_support_price', 0) <= 0) {
                $validator->errors()->add('annual_support_price', 'Set the annual hosting and maintenance support price.');
            }
        });
        $validated = $validator->validate();
        $validated['features'] = collect(preg_split('/\r\n|\r|\n/', (string) ($validated['included_features'] ?? '')))
            ->map(fn (string $feature): string => trim($feature))
            ->filter()
            ->unique(fn (string $feature): string => strtolower($feature))
            ->values()
            ->all();
        unset($validated['included_features']);
        if ($validated['pricing_model'] === 'one_off') {
            $validated['monthly_price'] = 0;
            $validated['annual_price'] = 0;
            $validated['trial_days'] = 0;
            $validated['one_time_per_shop'] = 0;
            $validated['one_time_per_user'] = 0;
            $validated['hosting_per_shop_monthly'] = 0;
            $validated['maintenance_per_user_monthly'] = 0;
        } else {
            $validated['one_time_per_shop'] = 0;
            $validated['one_time_per_user'] = 0;
            $validated['hosting_per_shop_monthly'] = 0;
            $validated['maintenance_per_user_monthly'] = 0;
            $validated['one_time_package_price'] = 0;
            $validated['annual_support_price'] = 0;
        }

        return $validated;
    }
}
