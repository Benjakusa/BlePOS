@extends('tenant.layout')

@section('title', 'Print Materials & Prices')

@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Print Materials &amp; Prices</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Configure your raw material stock levels, reorder alerts, and unit costs.</p>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="{{ route('tenant.printing.pricing-rules') }}" class="btn btn-secondary">Rate Card</a>
        <a href="{{ route('tenant.printing.materials.create') }}" class="btn btn-primary">Add Material</a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success" style="margin-bottom: 16px;">{{ session('success') }}</div>
@endif

<div style="display: flex; flex-wrap: wrap; gap: 14px;">
    @forelse($materials as $material)
        @php $isLow = $material->quantity_on_hand <= $material->reorder_level; @endphp
        <div class="card" style="flex: 1 1 300px; padding: 16px; display: flex; flex-direction: column; gap: 10px;">
            <div style="display: flex; justify-content: space-between; align-items: center;">
                <strong style="font-size: 15px;">{{ $material->name }}</strong>
                <span class="badge {{ $isLow ? 'badge-danger' : 'badge-success' }}">{{ $isLow ? 'Low Stock' : 'OK' }}</span>
            </div>
            <form method="POST" action="{{ route('tenant.printing.materials.update', $material) }}" style="display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end;">
                @csrf
                <div style="flex: 1 1 80px;">
                    <x-input type="text" name="unit" label="Unit" value="{{ $material->unit }}" required />
                </div>
                <div style="flex: 1 1 100px;">
                    <x-input type="number" name="cost_per_unit" label="Cost/Unit (KES)" step="0.01" value="{{ $material->cost_per_unit }}" required />
                </div>
                <div style="flex: 1 1 90px;">
                    <x-input type="number" name="quantity_on_hand" label="Qty" step="0.001" value="{{ $material->quantity_on_hand }}" required />
                </div>
                <div style="flex: 1 1 90px;">
                    <x-input type="number" name="reorder_level" label="Reorder" step="0.001" value="{{ $material->reorder_level }}" required />
                </div>
                <button type="submit" class="btn btn-sm btn-primary">Save</button>
            </form>
        </div>
    @empty
        <div class="card" style="flex: 1 1 100%; text-align: center; padding: 32px; color: var(--clr-muted);">
            No materials found. Add your first material to configure unit prices and track stock.
        </div>
    @endforelse
</div>

@if($materials->hasPages())
    <div class="card" style="margin-top: 14px;">{{ $materials->links() }}</div>
@endif
@endsection
