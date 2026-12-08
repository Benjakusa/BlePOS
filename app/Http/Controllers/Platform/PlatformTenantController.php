<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\IndustryTemplate;
use App\Models\Module;
use App\Models\Plan;
use App\Models\ProvisioningRun;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Services\PlatformAuditRecorder;
use App\Services\PlatformPermissionAuthorizer;
use App\Services\ProvisioningEngine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PlatformTenantController extends Controller
{
    public function index(Request $request, PlatformPermissionAuthorizer $authorizer): View
    {
        $authorizer->ensure($request->user('platform'), 'platform.tenants.view');

        $query = Tenant::query()->withCount(['shops', 'users'])->with(['domains']);

        if ($request->filled('search')) {
            $search = '%'.$request->input('search').'%';
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', $search)
                    ->orWhere('code', 'like', $search)
                    ->orWhere('owner_email', 'like', $search);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('industry')) {
            $query->where('industry', $request->input('industry'));
        }

        $tenants = $query->orderByDesc('created_at')->paginate(20)->withQueryString();

        return view('platform.tenants.index', [
            'tenants' => $tenants,
            'statusCounts' => [
                'all' => Tenant::query()->count(),
                'active' => Tenant::query()->where('status', 'active')->count(),
                'trial' => Tenant::query()->where('status', 'trial')->count(),
                'suspended' => Tenant::query()->where('status', 'suspended')->count(),
            ],
        ]);
    }

    public function create(Request $request, PlatformPermissionAuthorizer $authorizer): View
    {
        $authorizer->ensure($request->user('platform'), 'platform.tenants.create');

        $industries = IndustryTemplate::query()->where('is_active', true)->orderBy('name')->get();
        $selectedIndustry = old('industry', $industries->first()?->slug);
        $selectedTemplate = $industries->firstWhere('slug', $selectedIndustry);
        $defaultModules = old('module_slugs', $selectedTemplate ? ($selectedTemplate->default_modules ?? []) : []);

        return view('platform.tenants.create', [
            'plans' => Plan::query()->where('is_active', true)->where('pricing_model', 'recurring')->orderBy('monthly_price')->get(),
            'industries' => $industries,
            'modules' => Module::query()->where('is_active', true)->orderBy('category')->orderBy('name')->get(),
            'defaultModules' => $defaultModules,
            'tenantCode' => old('code', Tenant::generateUniqueCode()),
        ]);
    }

    public function store(
        Request $request,
        ProvisioningEngine $engine,
        PlatformAuditRecorder $audit,
        PlatformPermissionAuthorizer $authorizer
    ): RedirectResponse {
        $authorizer->ensure($request->user('platform'), 'platform.tenants.create');

        $validated = $request->validate([
            'legal_name' => ['required', 'string', 'max:255'],
            'trading_name' => ['nullable', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:32'],
            'kra_pin' => ['nullable', 'string', 'max:32', 'unique:tenants,kra_pin'],
            'industry' => ['required', 'string', 'exists:industry_templates,slug'],
            'plan_code' => ['required', 'string', 'exists:plans,code'],
            'owner_name' => ['required', 'string', 'max:255'],
            'owner_email' => ['required', 'email:rfc', 'max:255'],
            'owner_phone' => ['nullable', 'string', 'max:32'],
            'initial_shop_name' => ['required', 'string', 'max:255'],
            'initial_shop_code' => ['required', 'string', 'max:32'],
            'additional_shops' => ['nullable', 'array', 'max:49'],
            'additional_shops.*.name' => ['required', 'string', 'max:255'],
            'additional_shops.*.code' => ['required', 'string', 'max:32', 'distinct'],
            'module_slugs' => ['required', 'array', 'min:1'],
            'module_slugs.*' => ['required', 'string', 'distinct', 'exists:modules,slug'],
            'password' => ['required', 'confirmed', 'string', PasswordRule::min(12)->letters()->mixedCase()->numbers()->symbols()],
        ]);

        $shopCodes = array_map('strtoupper', array_merge(
            [$validated['initial_shop_code']],
            array_column($validated['additional_shops'] ?? [], 'code'),
        ));
        if (count($shopCodes) !== count(array_unique($shopCodes))) {
            throw ValidationException::withMessages(['additional_shops' => 'Each branch must have a unique shop code.']);
        }

        $plan = Plan::query()->where('code', $validated['plan_code'])->firstOrFail();
        if (count($shopCodes) > (int) $plan->max_shops) {
            throw ValidationException::withMessages([
                'additional_shops' => "The selected plan supports up to {$plan->max_shops} branch(es).",
            ]);
        }
        if (count($shopCodes) > (int) $plan->max_registers) {
            throw ValidationException::withMessages([
                'additional_shops' => "The selected plan supports up to {$plan->max_registers} register(s), with one register created per branch.",
            ]);
        }

        $selectedModules = Module::query()->whereIn('slug', $validated['module_slugs'])->where('is_active', true)->count();
        if ($selectedModules !== count(array_unique($validated['module_slugs']))) {
            throw ValidationException::withMessages(['module_slugs' => 'Choose only active modules.']);
        }

        $validated['owner_password_ciphertext'] = Crypt::encryptString(Hash::make($validated['password']));
        unset($validated['password'], $validated['password_confirmation']);

        $submittedCode = trim((string) ($validated['code'] ?? ''));
        $validated['code'] = ($submittedCode !== '' && ! Tenant::query()->where('code', $submittedCode)->exists())
            ? $submittedCode
            : Tenant::generateUniqueCode();
        $baseSlug = Str::slug($validated['legal_name']) ?: 'tenant';
        $slug = rtrim(Str::limit($baseSlug, 64, ''), '-') ?: 'tenant';
        $suffix = 1;
        while (
            Tenant::query()->where('slug', $slug)->exists()
            || TenantDomain::query()->where('domain', $slug.'.sangopos.co.ke')->exists()
        ) {
            $suffixText = '-'.$suffix++;
            $slug = rtrim(Str::limit($baseSlug, 64 - strlen($suffixText), ''), '-').$suffixText;
        }
        $validated['slug'] = $slug;
        $validated['domain'] = $slug.'.sangopos.co.ke';

        $run = $engine->initiate($validated);
        $engine->execute($run);

        $audit->record(
            actorId: $request->user('platform')->id,
            action: 'platform.tenants.create',
            targetType: Tenant::class,
            targetId: (string) $run->tenant_id,
            details: [
                'tenant_code' => $validated['code'],
                'legal_name' => $validated['legal_name'],
                'selected_modules' => $validated['module_slugs'],
                'branch_count' => 1 + count($validated['additional_shops'] ?? []),
                'run_identifier' => $run->run_identifier,
                'status' => $run->fresh()->status,
            ],
        );

        return redirect()->route('platform.tenants.show', $run->tenant_id)
            ->with('status', 'Tenant registration and provisioning completed.');
    }

    public function show(Request $request, Tenant $tenant, PlatformPermissionAuthorizer $authorizer): View
    {
        $authorizer->ensure($request->user('platform'), 'platform.tenants.view');

        $tenant->load(['domains', 'shops.registers', 'users.roles', 'warehouses']);
        $provisioningRuns = $tenant->hasMany(ProvisioningRun::class)->with('steps')->orderByDesc('created_at')->get();
        $subscription = Subscription::where('tenant_id', $tenant->id)->with('plan')->latest()->first();
        $availablePlans = Plan::where('is_active', true)->orderBy('name')->get();
        $industryTemplates = IndustryTemplate::where('is_active', true)->orderBy('name')->get();

        return view('platform.tenants.show', [
            'tenant' => $tenant,
            'provisioningRuns' => $provisioningRuns,
            'subscription' => $subscription,
            'availablePlans' => $availablePlans,
            'industryTemplates' => $industryTemplates,
        ]);
    }

    public function edit(Request $request, Tenant $tenant, PlatformPermissionAuthorizer $authorizer): View
    {
        $authorizer->ensure($request->user('platform'), 'platform.tenants.update');

        return view('platform.tenants.edit', [
            'tenant' => $tenant->load(['domains', 'shops']),
            'owner' => $this->tenantOwner($tenant),
            'industries' => IndustryTemplate::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function update(
        Request $request,
        Tenant $tenant,
        PlatformAuditRecorder $audit,
        PlatformPermissionAuthorizer $authorizer
    ): RedirectResponse {
        $authorizer->ensure($request->user('platform'), 'platform.tenants.update');
        $owner = $this->tenantOwner($tenant);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'trading_name' => ['nullable', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:32', Rule::unique('tenants', 'code')->ignore($tenant->id)],
            'slug' => ['nullable', 'string', 'max:64', 'alpha_dash', Rule::unique('tenants', 'slug')->ignore($tenant->id)],
            'kra_pin' => ['nullable', 'string', 'max:32', Rule::unique('tenants', 'kra_pin')->ignore($tenant->id)],
            'registration_number' => ['nullable', 'string', 'max:64'],
            'business_type' => ['required', 'string', 'max:64'],
            'industry' => ['required', 'string', 'max:64'],
            'owner_name' => ['required', 'string', 'max:255'],
            'owner_email' => ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')->ignore($owner?->id)],
            'owner_phone' => ['nullable', 'string', 'max:32'],
            'country' => ['required', 'string', 'size:3'],
            'county' => ['nullable', 'string', 'max:64'],
            'city' => ['nullable', 'string', 'max:64'],
            'address' => ['nullable', 'string', 'max:2000'],
            'currency' => ['required', 'string', 'size:3'],
            'timezone' => ['required', 'timezone'],
            'domain' => ['required', 'string', 'max:120', Rule::unique('tenant_domains', 'domain')->ignore($tenant->primaryDomain()?->id)],
            'shops' => ['nullable', 'array'],
            'shops.*.name' => ['required', 'string', 'max:255'],
            'shops.*.code' => ['required', 'string', 'max:32'],
            'password' => ['nullable', 'confirmed', 'string', PasswordRule::min(12)->letters()->mixedCase()->numbers()->symbols()],
        ]);
        $validated['owner_email'] = mb_strtolower($validated['owner_email']);
        if (empty($validated['code'])) {
            $validated['code'] = $tenant->code;
        }
        if (empty($validated['slug'])) {
            $validated['slug'] = $tenant->slug;
        } else {
            $validated['slug'] = Str::slug($validated['slug']) ?: $tenant->slug;
        }

        if (! empty($validated['shops'])) {
            $existingShops = Shop::query()
                ->where('tenant_id', $tenant->id)
                ->get(['id', 'code'])
                ->keyBy('id');
            $shopCodes = [];

            foreach ($validated['shops'] as $shopId => $shopData) {
                $shopId = (int) $shopId;
                if (! $existingShops->has($shopId)) {
                    throw ValidationException::withMessages(['shops' => 'A branch does not belong to this tenant.']);
                }

                $code = strtoupper(trim((string) $shopData['code']));
                if (isset($shopCodes[$code])) {
                    throw ValidationException::withMessages(['shops' => 'Each branch must have a unique shop code.']);
                }
                $shopCodes[$code] = true;

                foreach ($existingShops as $existingShop) {
                    if ((int) $existingShop->id !== $shopId
                        && strtoupper(trim((string) $existingShop->code)) === $code) {
                        throw ValidationException::withMessages(['shops' => 'Each branch must have a unique shop code.']);
                    }
                }
            }
        }

        if ($request->filled('password') && ! $owner) {
            throw ValidationException::withMessages(['password' => 'This tenant has no owner account to update.']);
        }

        $oldDomain = $tenant->primaryDomain()?->domain;
        $ownerChanged = DB::transaction(function () use ($tenant, $owner, $validated): bool {
            $tenant->update(collect($validated)->except(['domain', 'shops', 'password', 'password_confirmation'])->all());

            if (! empty($validated['shops'])) {
                foreach ($validated['shops'] as $shopId => $shopData) {
                    $shop = Shop::query()
                        ->where('tenant_id', $tenant->id)
                        ->findOrFail((int) $shopId);
                    $shop->update([
                        'name' => trim((string) $shopData['name']),
                        'code' => strtoupper(trim((string) $shopData['code'])),
                    ]);
                }
            }

            if ($owner) {
                $owner->forceFill([
                    'name' => $validated['owner_name'],
                    'email' => mb_strtolower($validated['owner_email']),
                    'phone' => $validated['owner_phone'] ?? null,
                ])->save();
            }

            if ($tenant->primaryDomain()) {
                $domain = $tenant->primaryDomain();
                $domain->update([
                    'domain' => $validated['domain'],
                    'is_verified' => $domain->domain === $validated['domain'] ? $domain->is_verified : false,
                ]);
            } else {
                $tenant->domains()->create(['domain' => $validated['domain'], 'is_primary' => true]);
            }

            if ($owner && filled($validated['password'] ?? null)) {
                $owner->forceFill([
                    'password' => $validated['password'],
                    'must_reset_password' => true,
                    'remember_token' => null,
                ])->save();
                DB::table('sessions')->where('user_id', $owner->id)->delete();
            }

            return $owner !== null;
        });

        $audit->record(
            actorId: $request->user('platform')->id,
            action: 'platform.tenants.updated',
            targetType: Tenant::class,
            targetId: (string) $tenant->id,
            details: [
                'changed_fields' => array_values(array_diff(array_keys($validated), ['password', 'password_confirmation'])),
                'owner_account_updated' => $ownerChanged,
                'owner_password_changed' => $request->filled('password'),
                'previous_domain' => $oldDomain,
                'domain' => $validated['domain'],
            ],
        );

        return redirect()->route('platform.tenants.show', $tenant)->with('status', 'Tenant details updated.');
    }

    private function tenantOwner(Tenant $tenant): ?User
    {
        return User::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('email', $tenant->owner_email)
            ->first();
    }

    public function suspend(
        Request $request,
        Tenant $tenant,
        PlatformAuditRecorder $audit,
        PlatformPermissionAuthorizer $authorizer
    ): RedirectResponse {
        $authorizer->ensure($request->user('platform'), 'platform.tenants.suspend');

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);

        abort_if($tenant->status === 'suspended', 422, 'Tenant is already suspended.');

        $previousStatus = $tenant->status;
        $tenant->update(['status' => 'suspended']);

        $audit->record(
            actorId: $request->user('platform')->id,
            action: 'platform.tenants.suspend',
            targetType: Tenant::class,
            targetId: (string) $tenant->id,
            details: [
                'previous_status' => $previousStatus,
                'new_status' => 'suspended',
                'reason' => $validated['reason'],
            ],
        );

        return back()->with('status', "Tenant {$tenant->name} has been suspended.");
    }

    public function reactivate(
        Request $request,
        Tenant $tenant,
        PlatformAuditRecorder $audit,
        PlatformPermissionAuthorizer $authorizer
    ): RedirectResponse {
        $authorizer->ensure($request->user('platform'), 'platform.tenants.reactivate');

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);

        abort_unless($tenant->status === 'suspended', 422, 'Only suspended tenants can be reactivated.');

        $tenant->update(['status' => 'active']);

        $audit->record(
            actorId: $request->user('platform')->id,
            action: 'platform.tenants.reactivate',
            targetType: Tenant::class,
            targetId: (string) $tenant->id,
            details: [
                'previous_status' => 'suspended',
                'new_status' => 'active',
                'reason' => $validated['reason'],
            ],
        );

        return back()->with('status', "Tenant {$tenant->name} has been reactivated.");
    }
}
