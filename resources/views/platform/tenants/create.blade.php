@extends('platform.layout')

@section('title', 'Register New Tenant')

@section('content')
<section class="panel" style="max-width: 720px;">
    <h2>Tenant Onboarding Wizard</h2>
    <p class="muted" style="margin-bottom: 20px;">Set up the owner’s one-time password, choose enabled modules, and create the branches and registers before provisioning.</p>

    <form method="post" action="{{ route('platform.tenants.store') }}" class="form" style="max-width: 100%;">
        @csrf

        <h3 style="margin-bottom: 12px;">1. Business Identity</h3>
        <x-input
            type="text"
            name="legal_name"
            label="Legal Business Name"
            :required="true"
        />

        <p class="muted" style="margin-top:0;">Tenant number is generated automatically when the tenant is created.</p>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
            <x-input type="text" name="code" id="tenant-code" label="Generated Tenant Number" :value="$tenantCode" readonly />
            <x-input
                type="text"
                name="slug"
                id="tenant-slug"
                label="Generated Tenant Slug"
                :value="old('slug')"
                :readonly="true"
            />
        </div>

        <x-input
            type="text"
            name="kra_pin"
            label="KRA PIN (Optional)"
        />

        <h3 style="margin: 18px 0 12px;">2. Industry Blueprint &amp; Subscription</h3>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
            <x-input type="select" name="industry" label="Industry Blueprint">
                @forelse($industries as $ind)
                    <option value="{{ $ind->slug }}" data-modules='@json($ind->default_modules ?? [])' @selected(old('industry', $industries->first()?->slug) === $ind->slug)>{{ $ind->name }}</option>
                @empty
                    <option value="retail">Retail Supermarket &amp; General Store</option>
                @endforelse
            </x-input>

            <x-input type="select" name="plan_code" label="Subscription Plan">
                @forelse($plans as $plan)
                    <option value="{{ $plan->code }}" @selected(old('plan_code') === $plan->code)>{{ $plan->name }} (KES {{ number_format($plan->monthly_price) }}/mo)</option>
                @empty
                    <option value="starter">Starter Plan</option>
                @endforelse
            </x-input>
        </div>

        <div style="margin-top: 14px;">
            <strong>Modules for this tenant</strong>
            <p class="muted" style="margin: 4px 0 10px;">Core modules are always included. Prerequisite modules are added automatically.</p>
            <div id="onboarding-modules" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px;">
                @foreach($modules as $module)
                    <label style="display:flex;align-items:flex-start;gap:8px;padding:10px;border:1px solid #dbe3df;border-radius:8px;">
                        @if($module->is_core)
                            <input type="checkbox" checked disabled aria-label="{{ $module->name }} is a core module">
                            <input type="hidden" name="module_slugs[]" value="{{ $module->slug }}">
                        @else
                            <input class="onboarding-module-choice" type="checkbox" name="module_slugs[]" value="{{ $module->slug }}" @checked(in_array($module->slug, $defaultModules, true))>
                        @endif
                        <span><strong>{{ $module->name }}</strong><small style="display:block;color:#64748b">{{ $module->description }}</small></span>
                    </label>
                @endforeach
            </div>
            @error('module_slugs')<div class="field-error">{{ $message }}</div>@enderror
        </div>

        <x-input
            type="text"
            name="domain"
            id="tenant-domain"
            label="Generated Tenant Domain"
            :value="old('domain')"
            :readonly="true"
        />
        <p class="muted" style="margin-top:-8px;">The domain is generated from the legal business name using the sangoPOS tenant domain.</p>

        <h3 style="margin: 18px 0 12px;">3. Branches &amp; owner access</h3>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
            <x-input
                type="text"
                name="initial_shop_name"
                label="Initial Shop Name"
                value="Main Branch"
                :required="true"
            />
            <x-input
                type="text"
                name="initial_shop_code"
                label="Shop Code"
                value="MAIN"
                :required="true"
            />
        </div>

        <div id="additional-branches" style="display:grid;gap:10px;margin-top:12px;">
            @foreach(old('additional_shops', []) as $index => $branch)
                <div class="onboarding-branch-row" style="display:grid;grid-template-columns:1fr 1fr auto;gap:10px;align-items:end;">
                    <x-input type="text" name="additional_shops[{{ $index }}][name]" label="Additional Branch Name" :value="is_array($branch) ? ($branch['name'] ?? '') : ''" :required="true" />
                    <x-input type="text" name="additional_shops[{{ $index }}][code]" label="Branch Code" :value="is_array($branch) ? ($branch['code'] ?? '') : ''" :required="true" />
                    <button type="button" class="btn btn-secondary remove-onboarding-branch" aria-label="Remove branch">Remove</button>
                </div>
            @endforeach
        </div>
        <button type="button" id="add-onboarding-branch" class="btn btn-secondary" style="margin-top:8px;"><i class="bi bi-plus-lg"></i> Add branch</button>

        <h3 style="margin: 18px 0 12px;">4. Owner sign-in</h3>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
            <x-input
                type="text"
                name="owner_name"
                label="Owner Full Name"
                :required="true"
            />
            <x-input
                type="email"
                name="owner_email"
                label="Owner Email (Sign-in)"
                :required="true"
            />
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
            <x-input type="password" name="password" label="One-time owner password" autocomplete="new-password" :required="true" />
            <x-input type="password" name="password_confirmation" label="Confirm one-time password" autocomplete="new-password" :required="true" />
        </div>
        <p class="muted" style="margin-top:0;">The owner must replace this password at their first sign-in. Use at least 12 characters with uppercase, lowercase, a number, and a symbol.</p>

        <div style="margin-top: 16px; display: flex; align-items: center; gap: 12px;">
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-rocket-takeoff"></i>
                <span>Provision Tenant</span>
            </button>
            <a href="{{ route('platform.tenants.index') }}" class="btn btn-secondary">Cancel</a>
        </div>
    </form>
</section>

@push('scripts')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    (() => {
        const industry = document.querySelector('[name="industry"]');
        const legalName = document.querySelector('[name="legal_name"]');
        const slugField = document.getElementById('tenant-slug');
        const domainField = document.getElementById('tenant-domain');
        const updateTenantAddress = () => {
            const slug = (legalName?.value || '')
                .normalize('NFKD').replace(/[\u0300-\u036f]/g, '')
                .toLowerCase().replace(/[^a-z0-9]+/g, '-')
                .replace(/^-+|-+$/g, '').slice(0, 64).replace(/-+$/g, '') || 'tenant';
            if (slugField) {
                slugField.value = slug;
                slugField.closest('.ui-field')?.classList.toggle('has-value', Boolean(slug));
            }
            if (domainField) {
                domainField.value = `${slug}.sangopos.co.ke`;
                domainField.closest('.ui-field')?.classList.toggle('has-value', true);
            }
        };
        legalName?.addEventListener('input', updateTenantAddress);
        if (!slugField?.value || !domainField?.value) updateTenantAddress();

        const moduleChoices = Array.from(document.querySelectorAll('.onboarding-module-choice'));
        industry?.addEventListener('change', () => {
            const option = industry.selectedOptions[0];
            let defaults = [];
            try { defaults = JSON.parse(option.dataset.modules || '[]'); } catch (_) {}
            moduleChoices.forEach(input => { input.checked = defaults.includes(input.value); });
        });

        const branches = document.getElementById('additional-branches');
        let branchIndex = {{ count(old('additional_shops', [])) }};
        document.getElementById('add-onboarding-branch')?.addEventListener('click', () => {
            const row = document.createElement('div');
            row.className = 'onboarding-branch-row';
            row.style.cssText = 'display:grid;grid-template-columns:1fr 1fr auto;gap:10px;align-items:end';
            row.innerHTML = `<label class="input-group"><span>Additional Branch Name</span><input class="form-control" name="additional_shops[${branchIndex}][name]" required maxlength="255"></label><label class="input-group"><span>Branch Code</span><input class="form-control" name="additional_shops[${branchIndex}][code]" required maxlength="32"></label><button type="button" class="btn btn-secondary remove-onboarding-branch">Remove</button>`;
            branches.appendChild(row);
            branchIndex++;
        });
        branches?.addEventListener('click', event => {
            if (event.target.closest('.remove-onboarding-branch')) event.target.closest('.onboarding-branch-row')?.remove();
        });
    })();
</script>
@endpush
@endsection
