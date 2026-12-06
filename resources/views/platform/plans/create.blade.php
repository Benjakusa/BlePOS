@extends('platform.layout')

@section('title', 'Create Plan')

@section('content')
<header>
    <div>
        <h1>Create Plan</h1>
        <div class="muted">Set recurring subscription prices or a one-time license with branch/user-based hosting and maintenance charges</div>
    </div>
    <div>
        <a href="{{ route('platform.plans.index') }}" class="btn btn-secondary">Back to Plans</a>
    </div>
</header>

<div class="panel">
    <form action="{{ route('platform.plans.store') }}" method="POST" class="form" style="max-width: 650px; display: flex; flex-direction: column; gap: 14px;">
        @csrf
        
        <div style="display: grid; grid-template-columns: 1fr 2fr; gap: 14px;">
            <x-input name="code" label="Plan Code" required autofocus placeholder="e.g. starter" />
            <x-input name="name" label="Plan Display Name" required placeholder="e.g. Starter Retail" />
        </div>

        <x-input type="textarea" name="description" label="Description" rows="2" />
        <x-input type="textarea" name="included_features" label="Package includes (one feature per line)" rows="5" :value="old('included_features')" placeholder="Point of sale&#10;Inventory management&#10;Reports and analytics" />

        <label>Pricing model
            <select class="form-control" name="pricing_model" id="pricing-model" required>
                <option value="recurring" @selected(old('pricing_model', 'recurring') === 'recurring')>Monthly / annual subscription</option>
                <option value="one_off" @selected(old('pricing_model') === 'one_off')>One-time perpetual license</option>
            </select>
        </label>

        <x-input name="currency" label="Currency" value="{{ old('currency', 'KES') }}" required maxlength="3" />

        <div id="recurring-prices" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;">
            <x-input type="number" step="0.01" name="monthly_price" label="Monthly Plan Price" value="{{ old('monthly_price', '0.00') }}" />
            <x-input type="number" step="0.01" name="annual_price" label="Annual Plan Price" value="{{ old('annual_price', '0.00') }}" />
            <x-input type="number" name="trial_days" label="Trial Days" value="{{ old('trial_days', '14') }}" min="0" />
        </div>

        <div id="one-off-prices" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;">
            <x-input type="number" step="0.01" min="0" name="one_time_package_price" label="One-time package license price" value="{{ old('one_time_package_price', '0.00') }}" />
            <x-input type="number" step="0.01" min="0" name="annual_support_price" label="Annual hosting and maintenance support" value="{{ old('annual_support_price', '0.00') }}" />
            <p class="muted" style="grid-column:1/-1;margin:0;">The license is charged once per package. Hosting and maintenance support are invoiced once per year.</p>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 14px;">
            <x-input type="number" name="max_shops" label="Max Shops" value="1" required min="1" />
            <x-input type="number" name="max_users" label="Max Users" value="5" required min="1" />
            <x-input type="number" name="max_registers" label="Max Tills" value="2" required min="1" />
        </div>

        <x-input type="number" name="max_warehouses" label="Max Warehouses" value="1" required min="0" />

        <x-input type="toggle" name="is_active" value="1" :checked="true" label="Active (available for tenant assignment)" />

        <div style="margin-top: 10px;">
            <button type="submit">Save Plan</button>
        </div>
    </form>
</div>
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(() => {
    const selector = document.getElementById('pricing-model');
    const groups = {recurring: document.getElementById('recurring-prices'), one_off: document.getElementById('one-off-prices')};
    const fields = {recurring: ['monthly_price', 'annual_price', 'trial_days'], one_off: ['one_time_package_price', 'annual_support_price']};
    const sync = () => Object.entries(groups).forEach(([model, group]) => {
        const active = selector.value === model;
        group.hidden = !active;
        fields[model].forEach(name => {
            const input = document.querySelector(`[name="${name}"]`);
            input.disabled = !active;
            input.required = active;
        });
    });
    selector.addEventListener('change', sync);
    sync();
})();
</script>
@endsection
