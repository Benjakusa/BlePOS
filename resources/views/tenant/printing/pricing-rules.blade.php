@extends('tenant.layout')
@section('title', 'Print Rate Card & Pricing Rules')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Print Rate Card</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Set printing and graphic design rates independently.</p>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="{{ route('tenant.printing.materials') }}" class="btn btn-secondary">Material Prices</a>
        <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Back to Jobs</a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif

<div class="card" style="margin-bottom: 16px; display: flex; flex-wrap: wrap; gap: 12px; align-items: center;">
    <button type="button" class="btn btn-secondary" onclick="testSampleBanner()">Preview Sample: 2x1m Vinyl Banner</button>
    <span id="sample-banner-result" style="font-weight: 700; color: var(--clr-green);"></span>
</div>

@if($isOwner)
<div class="card" style="margin-bottom: 16px;">
    <h3 style="margin-top: 0; font-size: 16px;">Add or Edit Printing Rate</h3>
    <form id="rule-config-form" method="POST" action="{{ route('tenant.printing.pricing-rules.store') }}" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
        @csrf
        <div style="flex: 1 1 140px;">
            <x-input type="select" id="rule-item-type" name="item_type" label="Item Type" required>
                @foreach($itemTypes as $t)
                    <option value="{{ $t }}">{{ ucwords(str_replace('_', ' ', $t)) }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="flex: 1 1 180px;"><x-input type="text" id="rule-name" name="item_name" label="Item Name" maxlength="120" required /></div>
        <div style="flex: 1 1 130px;">
            <x-input type="select" id="rule-model" name="pricing_model" label="Model" required>
                <option value="per_sqm">per_sqm</option>
                <option value="per_unit">per_unit</option>
                <option value="tiered">tiered</option>
            </x-input>
        </div>
        <div style="flex: 1 1 120px;"><x-input type="number" id="rule-base" name="base_rate_kes" label="Base (KES)" step="0.01" required /></div>
        <div style="flex: 1 1 120px;"><x-input type="number" id="rule-min" name="min_charge_kes" label="Min (KES)" step="0.01" value="0" /></div>
        <div style="flex: 1 1 130px;"><x-input type="number" id="rule-mounting" name="mounting_rate_kes" label="Mounting Add-on (KES)" min="0" step="0.01" value="0" /></div>
        <div style="flex: 1 1 110px;"><x-input type="number" id="rule-rush" name="rush_multiplier" label="Rush (bps)" value="12500" /></div>
        <div style="flex: 1 1 100px;"><x-input type="number" id="rule-rush-hrs" name="rush_threshold_hours" label="Rush Hrs" value="48" /></div>
        <div style="flex: 1 1 130px;"><x-input type="date" id="rule-effective" name="effective_from" label="Effective" value="{{ date('Y-m-d') }}" required /></div>
        <div style="flex: 1 1 130px;"><x-input type="date" id="rule-effective-to" name="effective_to" label="End Date (optional)" /></div>
        <input type="hidden" name="active" value="0">
        <label style="display: flex; align-items: center; gap: 6px; padding-bottom: 10px;"><input type="checkbox" id="rule-active" name="active" value="1" checked> Active</label>
        <button type="submit" class="btn btn-primary">Save Printing Rate</button>
    </form>
</div>
<div class="card" style="margin-bottom: 16px;">
    <h3 style="margin-top: 0; font-size: 16px;">Add or Edit Graphic Design Rate</h3>
    <form id="design-rate-form" method="POST" action="{{ route('tenant.printing.design-rates.store') }}" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
        @csrf
        <div style="flex: 1 1 180px;">
            <x-input type="select" id="design-rate-item-type" name="item_type" label="Design for Item Type" required>
                @foreach($itemTypes as $t)
                    <option value="{{ $t }}">{{ ucwords(str_replace('_', ' ', $t)) }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="flex: 1 1 180px;"><x-input type="text" id="design-rate-name" name="item_name" label="Item Name" maxlength="120" required /></div>
        <div style="flex: 1 1 160px;"><x-input type="number" id="design-rate-price" name="design_rate_kes" label="Design Rate (KES per job item)" min="0" step="0.01" required /></div>
        <div style="flex: 1 1 150px;"><x-input type="date" id="design-rate-effective" name="effective_from" label="Effective" value="{{ date('Y-m-d') }}" required /></div>
        <div style="flex: 1 1 150px;"><x-input type="date" id="design-rate-effective-to" name="effective_to" label="End Date (optional)" /></div>
        <input type="hidden" name="active" value="0">
        <label style="display: flex; align-items: center; gap: 6px; padding-bottom: 10px;"><input type="checkbox" id="design-rate-active" name="active" value="1" checked> Active</label>
        <button type="submit" class="btn btn-primary">Save Design Rate</button>
    </form>
</div>
@else
    <div class="alert alert-info" style="margin-bottom: 16px;">Only the tenant owner can add, edit, or delete printing and design rates.</div>
@endif

<h2 style="font-size: 18px; margin: 22px 0 10px;">Printing Rates</h2>
<div style="display: flex; flex-wrap: wrap; gap: 12px;">
    @foreach($rules as $r)
        <div class="card" style="flex: 1 1 270px; padding: 14px; display: flex; flex-direction: column; gap: 6px; font-size: 13px;">
            <div style="display: flex; justify-content: space-between; align-items: center;">
                <strong>{{ $r->item_name ?: ucwords(str_replace('_', ' ', $r->item_type)) }}</strong>
                <span style="font-size: 11px; color: var(--clr-muted);">{{ ucwords(str_replace('_', ' ', $r->item_type)) }}</span>
                <span class="badge {{ $r->active ? 'badge-success' : '' }}">{{ $r->active ? 'Active' : 'Inactive' }}</span>
            </div>
            <div>Model: <strong>{{ $r->pricing_model }}</strong></div>
            <div>Printing / base rate: <strong>KES {{ number_format($r->base_rate / 100, 2) }}</strong> &middot; Min: KES {{ number_format($r->min_charge / 100, 2) }}</div>
            @if(!empty($r->finishing_rates['mounting']))
                <div>Mounting add-on: <strong>KES {{ number_format($r->finishing_rates['mounting'] / 100, 2) }}</strong></div>
            @endif
            <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 4px;">
                <span style="font-size: 12px; color: var(--clr-muted);">Rush: {{ number_format($r->rush_multiplier / 10000, 2) }}x (&le; {{ $r->rush_threshold_hours }}h)</span>
                @php
                    $rulePayload = json_encode([
                        'item_type' => $r->item_type,
                        'item_name' => $r->item_name,
                        'pricing_model' => $r->pricing_model,
                        'base_rate_kes' => round($r->base_rate / 100, 2),
                        'min_charge_kes' => round($r->min_charge / 100, 2),
                        'mounting_rate_kes' => round(($r->finishing_rates['mounting'] ?? 0) / 100, 2),
                        'rush_multiplier' => $r->rush_multiplier,
                        'rush_threshold_hours' => $r->rush_threshold_hours,
                        'effective_from' => $r->effective_from?->toDateString() ?? date('Y-m-d'),
                        'effective_to' => $r->effective_to?->toDateString() ?? '',
                        'active' => $r->active,
                    ]);
                @endphp
                @if($isOwner)
                    <button type="button" class="btn btn-sm btn-secondary" data-rule="{{ $rulePayload }}" onclick="loadPrintingRule(JSON.parse(this.dataset.rule))">Edit</button>
                    <form method="POST" action="{{ route('tenant.printing.pricing-rules.destroy', $r) }}" onsubmit="return confirm('Delete this rate configuration? Past job quotes will remain unchanged.');">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form>
                @endif
            </div>
        </div>
    @endforeach
</div>

<h2 style="font-size: 18px; margin: 22px 0 10px;">Graphic Design Rates</h2>
<div style="display: flex; flex-wrap: wrap; gap: 12px;">
    @forelse($designRates as $designRate)
        <div class="card" style="flex: 1 1 270px; padding: 14px; display: flex; flex-direction: column; gap: 6px; font-size: 13px;">
            <div style="display: flex; justify-content: space-between; align-items: center;">
                <strong>{{ $designRate->item_name ?: (ucwords(str_replace('_', ' ', $designRate->item_type)).' Design') }}</strong>
                <span class="badge {{ $designRate->active ? 'badge-success' : '' }}">{{ $designRate->active ? 'Active' : 'Inactive' }}</span>
            </div>
            <div>Design rate per job item: <strong>KES {{ number_format($designRate->rate / 100, 2) }}</strong></div>
            <div>Effective from {{ $designRate->effective_from?->toDateString() }}{{ $designRate->effective_to ? ' to '.$designRate->effective_to->toDateString() : '' }}</div>
            @if($isOwner)
                @php
                    $designPayload = json_encode([
                        'item_type' => $designRate->item_type,
                        'item_name' => $designRate->item_name,
                        'design_rate_kes' => round($designRate->rate / 100, 2),
                        'effective_from' => $designRate->effective_from?->toDateString() ?? date('Y-m-d'),
                        'effective_to' => $designRate->effective_to?->toDateString() ?? '',
                        'active' => $designRate->active,
                    ]);
                @endphp
                <div style="display: flex; justify-content: flex-end; gap: 8px; margin-top: 4px;">
                    <button type="button" class="btn btn-sm btn-secondary" data-rate="{{ $designPayload }}" onclick="loadDesignRate(JSON.parse(this.dataset.rate))">Edit</button>
                    <form method="POST" action="{{ route('tenant.printing.design-rates.destroy', $designRate) }}" onsubmit="return confirm('Delete this graphic design rate?');">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form>
                </div>
            @endif
        </div>
    @empty
        <div class="card" style="padding: 14px;">No graphic design rates have been configured.</div>
    @endforelse
</div>

<script>
function loadPrintingRule(rule) {
    document.getElementById('rule-item-type').value = rule.item_type;
    document.getElementById('rule-name').value = rule.item_name || '';
    document.getElementById('rule-model').value = rule.pricing_model;
    document.getElementById('rule-base').value = rule.base_rate_kes;
    document.getElementById('rule-min').value = rule.min_charge_kes;
    document.getElementById('rule-mounting').value = rule.mounting_rate_kes;
    document.getElementById('rule-rush').value = rule.rush_multiplier;
    document.getElementById('rule-rush-hrs').value = rule.rush_threshold_hours;
    document.getElementById('rule-effective').value = rule.effective_from;
    document.getElementById('rule-effective-to').value = rule.effective_to || '';
    document.getElementById('rule-active').checked = !!rule.active;
    document.getElementById('rule-config-form').scrollIntoView({ behavior: 'smooth' });
}

function loadDesignRate(rate) {
    document.getElementById('design-rate-item-type').value = rate.item_type;
    document.getElementById('design-rate-name').value = rate.item_name || '';
    document.getElementById('design-rate-price').value = rate.design_rate_kes;
    document.getElementById('design-rate-effective').value = rate.effective_from;
    document.getElementById('design-rate-effective-to').value = rate.effective_to || '';
    document.getElementById('design-rate-active').checked = !!rate.active;
    document.getElementById('design-rate-form').scrollIntoView({ behavior: 'smooth' });
}

async function testSampleBanner() {
    const out = document.getElementById('sample-banner-result');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
    try {
        const res = await fetch(@json(route('tenant.printing.jobs.quote.preview')), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({
                items: [{ item_type: 'banner', quantity: 1, artwork_status: 'design_needed', specs: { width_cm: 200, height_cm: 100, material: 'vinyl', sides: 'single' } }]
            })
        });
        const data = await res.json();
        out.textContent = data.success ? ('Sample 2x1m vinyl banner + Design = KES ' + data.quoted_total_kes) : (data.message || 'Error');
    } catch (e) {
        out.textContent = 'Preview failed';
    }
}
</script>
@endsection
