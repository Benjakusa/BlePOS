@extends('platform.layout')

@section('title', 'Issue Platform Invoice')

@push('styles')
<style>
    .platform-invoice-create-panel{width:100%;max-width:680px;min-width:0}
    .platform-invoice-create-dates,.platform-invoice-create-items{display:grid;gap:14px;min-width:0}
    .platform-invoice-create-dates{grid-template-columns:repeat(2,minmax(0,1fr))}
    .platform-invoice-create-items{grid-template-columns:minmax(0,2fr) minmax(90px,1fr) minmax(130px,1fr);gap:10px}
    .platform-invoice-create-panel .ui-field{min-width:0}
    .platform-invoice-create-panel input,.platform-invoice-create-panel select,.platform-invoice-create-panel textarea{max-width:100%;min-width:0}
    @media(max-width:700px){.platform-invoice-create-dates,.platform-invoice-create-items{grid-template-columns:minmax(0,1fr)}}
</style>
@endpush

@section('content')
<header>
    <div>
        <h1>Issue Platform Invoice</h1>
        <div class="muted">Generate a new platform subscription or services invoice for a tenant</div>
    </div>
    <div>
        <a href="{{ route('platform.invoices.index') }}" class="btn secondary">Back to Invoices</a>
    </div>
</header>

<div class="panel platform-invoice-create-panel">
    <form method="POST" action="{{ route('platform.invoices.store') }}" class="form" style="display: flex; flex-direction: column; gap: 14px;">
        @csrf

        <x-input type="select" name="tenant_id" label="Tenant Organization" required>
            <option value="">Select tenant...</option>
            @foreach($tenants as $tenant)
                <option value="{{ $tenant->id }}" @selected(old('tenant_id', $selectedTenantId) == $tenant->id)>
                    {{ $tenant->name }} ({{ $tenant->slug }})
                </option>
            @endforeach
        </x-input>

        <div class="platform-invoice-create-dates">
            <x-input type="date" name="due_date" label="Payment Due Date" :value="now()->addDays(14)->format('Y-m-d')" required />
            <x-input type="select" name="currency" label="Currency">
                <option value="KES" @selected(old('currency') === 'KES')>KES (Kenya Shilling)</option>
                <option value="USD" @selected(old('currency') === 'USD')>USD (US Dollar)</option>
            </x-input>
        </div>

        <h3 style="margin-top: 8px; margin-bottom: 0px;">Invoice Line Items (16% VAT will be calculated)</h3>

        <div class="platform-invoice-create-items">
            <x-input name="items[0][description]" label="Description" value="Monthly SaaS Subscription Fee" required />
            <x-input type="number" name="items[0][quantity]" label="Quantity" step="1" min="1" value="1" required />
            <x-input type="number" step="0.01" min="0.01" name="items[0][unit_price]" label="Unit Price (excl. VAT)" value="5000.00" required />
        </div>

        <x-input type="textarea" name="notes" label="Notes / Reference" rows="3" />

        <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 10px;">
            <a href="{{ route('platform.invoices.index') }}" class="btn secondary">Cancel</a>
            <button type="submit">Issue Invoice</button>
        </div>
    </form>
</div>
@endsection
