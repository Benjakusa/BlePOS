@extends('platform.layout')

@section('title', 'Edit Plan ' . $plan->name)

@section('content')
<header>
    <div>
        <h1>Edit Plan: {{ $plan->name }}</h1>
        <div class="muted">Code: <code>{{ $plan->code }}</code></div>
    </div>
    <div>
        <a href="{{ route('platform.plans.index') }}" class="btn btn-secondary">Back to Plans</a>
    </div>
</header>

<div class="panel">
    <form action="{{ route('platform.plans.update', $plan) }}" method="POST" class="form" style="max-width: 650px; display: flex; flex-direction: column; gap: 14px;">
        @csrf
        @method('PUT')

        <x-input name="name" label="Plan Display Name" :value="$plan->name" required />

        <x-input type="textarea" name="description" label="Description" rows="2" :value="$plan->description" />
        <x-input type="textarea" name="included_features" label="Package includes (one feature per line)" rows="5" :value="old('included_features', implode(\"\n\", $plan->features ?? []))" placeholder="Point of sale&#10;Inventory management&#10;Reports and analytics" />

        <label>Pricing model
            <select class="form-control" name="pricing_model" id="pricing-model" required>
                <option value="recurring" @selected(old('pricing_model', $plan->pricing_model) === 'recurring')>Monthly / annual subscription</option>
                <option value="one_off" @selected(old('pricing_model', $plan->pricing_model) === 'one_off')>One-time perpetual license</option>
            </select>
        </label>

        <x-input name="currency" label="Currency" :value="old('currency', $plan->currency)" required maxlength="3" />

        <div id="recurring-prices" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;">
            <x-input type="number" step="0.01" name="monthly_price" :label="'Monthly Plan Price (' . $plan->currency . ')'" :value="old('monthly_price', $plan->monthly_price)" />
            <x-input type="number" step="0.01" name="annual_price" :label="'Annual Plan Price (' . $plan->currency . ')'" :value="old('annual_price', $plan->annual_price)" />
            <x-input type="number" name="trial_days" label="Trial Days" :value="old('trial_days', $plan->trial_days)" min="0" />
        </div>

        <div id="one-off-prices" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;">
            <x-input type="number" step="0.01" min="0" name="one_time_package_price" label="One-time package license price" :value="old('one_time_package_price', $plan->one_time_package_price)" />
            <x-input type="number" step="0.01" min="0" name="annual_support_price" label="Annual hosting and maintenance support" :value="old('annual_support_price', $plan->annual_support_price)" />
            <p class="muted" style="grid-column:1/-1;margin:0;">The license is charged once per package. Hosting and maintenance support are invoiced once per year.</p>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 14px;">
            <x-input type="number" name="max_shops" label="Max Shops" :value="$plan->max_shops" required min="1" />
            <x-input type="number" name="max_users" label="Max Users" :value="$plan->max_users" required min="1" />
            <x-input type="number" name="max_registers" label="Max Tills" :value="$plan->max_registers" required min="1" />
        </div>

        <x-input type="number" name="max_warehouses" label="Max Warehouses" :value="$plan->max_warehouses" required min="0" />

        <x-input type="toggle" name="is_active" value="1" :checked="$plan->is_active" label="Active" />

        <div style="margin-top: 10px;">
            <button type="submit">Update Plan</button>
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
