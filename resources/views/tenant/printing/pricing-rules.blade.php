@extends('tenant.layout')
@section('title', 'Print Rate Card & Pricing Rules')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Print Rate Card</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Configure per-tenant pricing rules. Modifiers and rush multipliers use basis points (10000 = 1.00x).</p>
    </div>
    <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Back to Jobs</a>
</div>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif

<div class="card" style="margin-bottom: 16px; display: flex; flex-wrap: wrap; gap: 12px; align-items: center;">
    <button type="button" class="btn btn-secondary" onclick="testSampleBanner()">Preview Sample: 2x1m Vinyl Banner</button>
    <span id="sample-banner-result" style="font-weight: 700; color: var(--clr-green);"></span>
</div>

<div class="card" style="margin-bottom: 16px;">
    <h3 style="margin-top: 0; font-size: 16px;">Save Pricing Rule</h3>
    <form method="POST" action="{{ route('tenant.printing.pricing-rules.store') }}" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
        @csrf
        <div style="flex: 1 1 150px;">
            <x-input type="select" name="item_type" label="Item Type" required>
                @foreach($itemTypes as $t)
                    <option value="{{ $t }}">{{ ucwords(str_replace('_', ' ', $t)) }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="flex: 1 1 140px;">
            <x-input type="select" name="pricing_model" label="Model" required>
                <option value="per_sqm">per_sqm</option>
                <option value="per_unit">per_unit</option>
                <option value="tiered">tiered</option>
            </x-input>
        </div>
        <div style="flex: 1 1 130px;"><x-input type="number" name="base_rate_kes" label="Base (KES)" step="0.01" required /></div>
        <div style="flex: 1 1 130px;"><x-input type="number" name="min_charge_kes" label="Min (KES)" step="0.01" value="0" /></div>
        <div style="flex: 1 1 120px;"><x-input type="number" name="rush_multiplier" label="Rush (bps)" value="12500" /></div>
        <div style="flex: 1 1 110px;"><x-input type="number" name="rush_threshold_hours" label="Rush Hrs" value="48" /></div>
        <div style="flex: 1 1 140px;"><x-input type="date" name="effective_from" label="Effective" value="{{ date('Y-m-d') }}" required /></div>
        <button type="submit" class="btn btn-primary">Save Rule</button>
    </form>
</div>

<div style="display: flex; flex-wrap: wrap; gap: 12px;">
    @foreach($rules as $r)
        <div class="card" style="flex: 1 1 250px; padding: 14px; display: flex; flex-direction: column; gap: 6px; font-size: 13px;">
            <div style="display: flex; justify-content: space-between; align-items: center;">
                <strong>{{ ucwords(str_replace('_', ' ', $r->item_type)) }}</strong>
                <span class="badge {{ $r->active ? 'badge-success' : '' }}">{{ $r->active ? 'Active' : 'Inactive' }}</span>
            </div>
            <div>Model: <strong>{{ $r->pricing_model }}</strong></div>
            <div>Base: <strong>KES {{ number_format($r->base_rate / 100, 2) }}</strong> &middot; Min: KES {{ number_format($r->min_charge / 100, 2) }}</div>
            <div style="font-size: 12px; color: var(--clr-muted);">Rush: {{ number_format($r->rush_multiplier / 10000, 2) }}x (&le; {{ $r->rush_threshold_hours }}h) &middot; From {{ $r->effective_from?->toDateString() }}</div>
        </div>
    @endforeach
</div>

<script>
async function testSampleBanner() {
    const out = document.getElementById('sample-banner-result');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
    try {
        const res = await fetch(@json(route('tenant.printing.jobs.quote.preview')), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({
                items: [{ item_type: 'banner', quantity: 1, specs: { width_cm: 200, height_cm: 100, material: 'vinyl', sides: 'single' } }]
            })
        });
        const data = await res.json();
        out.textContent = data.success ? ('Sample 2x1m vinyl banner = KES ' + data.quoted_total_kes) : (data.message || 'Error');
    } catch (e) {
        out.textContent = 'Preview failed';
    }
}
</script>
@endsection
