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

<div class="card" style="margin-bottom: 20px;">
    <h3 style="margin-top: 0;">Live Rate Card Sample Preview</h3>
    <div style="display: flex; flex-wrap: wrap; gap: 12px; align-items: center;">
        <button type="button" class="btn btn-secondary" onclick="testSampleBanner()">Preview Sample: 2x1m Vinyl Banner</button>
        <span id="sample-banner-result" style="font-weight: 700; color: var(--clr-green);"></span>
    </div>
</div>

<div class="card" style="margin-bottom: 20px;">
    <h3 style="margin-top: 0;">Save Pricing Rule</h3>
    <form method="POST" action="{{ route('tenant.printing.pricing-rules.store') }}" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
        @csrf
        <div style="flex: 1 1 160px;">
            <x-input type="select" name="item_type" label="Item Type" required>
                @foreach($itemTypes as $t)
                    <option value="{{ $t }}">{{ ucwords(str_replace('_', ' ', $t)) }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="flex: 1 1 150px;">
            <x-input type="select" name="pricing_model" label="Pricing Model" required>
                <option value="per_sqm">per_sqm</option>
                <option value="per_unit">per_unit</option>
                <option value="tiered">tiered</option>
            </x-input>
        </div>
        <div style="flex: 1 1 140px;"><x-input type="number" name="base_rate_kes" label="Base Rate (KES)" step="0.01" required /></div>
        <div style="flex: 1 1 140px;"><x-input type="number" name="min_charge_kes" label="Min Charge (KES)" step="0.01" value="0" /></div>
        <div style="flex: 1 1 140px;"><x-input type="number" name="rush_multiplier" label="Rush (bps)" value="12500" /></div>
        <div style="flex: 1 1 130px;"><x-input type="number" name="rush_threshold_hours" label="Rush Hours" value="48" /></div>
        <div style="flex: 1 1 150px;"><x-input type="date" name="effective_from" label="Effective From" value="{{ date('Y-m-d') }}" required /></div>
        <button type="submit" class="btn btn-primary">Save Rule</button>
    </form>
</div>

<div class="card">
    <h3 style="margin-top: 0;">Active &amp; Scheduled Rules</h3>
    <div class="table-container">
        <table>
            <thead><tr><th>Item Type</th><th>Model</th><th>Base Rate</th><th>Min Charge</th><th>Rush</th><th>Effective From</th><th>Active</th></tr></thead>
            <tbody>
                @foreach($rules as $r)
                    <tr>
                        <td><strong>{{ $r->item_type }}</strong></td>
                        <td>{{ $r->pricing_model }}</td>
                        <td>KES {{ number_format($r->base_rate / 100, 2) }}</td>
                        <td>KES {{ number_format($r->min_charge / 100, 2) }}</td>
                        <td>{{ number_format($r->rush_multiplier / 10000, 2) }}x (&le; {{ $r->rush_threshold_hours }}h)</td>
                        <td>{{ $r->effective_from?->toDateString() }}</td>
                        <td><span class="badge {{ $r->active ? 'badge-success' : '' }}">{{ $r->active ? 'Active' : 'Inactive' }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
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
