@extends('tenant.layout')

@section('title', 'Print Materials & Prices')

@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Print Materials &amp; Prices</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Track blanks and supplies for T-shirts, notebooks, diaries, books, printing, and mounting.</p>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="{{ route('tenant.printing.pricing-rules') }}" class="btn btn-secondary">Rate Card</a>
        @if($isOwner)
            <a href="{{ route('tenant.printing.materials.create') }}" class="btn btn-primary">Add Material</a>
        @endif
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
            @if($isOwner)
                <form method="POST" action="{{ route('tenant.printing.materials.update', $material) }}" style="display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end;">
                    @csrf
                    <div style="flex: 1 1 140px;"><x-input type="text" name="name" label="Material" value="{{ $material->name }}" required /></div>
                    <div style="flex: 1 1 80px;"><x-input type="text" name="unit" label="Unit" value="{{ $material->unit }}" required /></div>
                    <div style="flex: 1 1 100px;"><x-input type="number" name="cost_per_unit" label="Cost/Unit (KES)" step="0.01" value="{{ $material->cost_per_unit }}" required /></div>
                    <div style="flex: 1 1 90px;"><x-input type="number" name="quantity_on_hand" label="Qty" step="0.001" value="{{ $material->quantity_on_hand }}" required /></div>
                    <div style="flex: 1 1 90px;"><x-input type="number" name="reorder_level" label="Reorder" step="0.001" value="{{ $material->reorder_level }}" required /></div>
                    <button type="submit" class="btn btn-sm btn-primary">Save</button>
                </form>
                <form method="POST" action="{{ route('tenant.printing.materials.destroy', $material) }}" onsubmit="return confirm('Delete this material configuration? Past job records remain unchanged.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-danger">Delete Material</button>
                </form>
            @else
                <p>Cost per unit: KES {{ number_format((float) $material->cost_per_unit, 2) }} · Qty: {{ number_format((float) $material->quantity_on_hand, 3) }} {{ $material->unit }} · Reorder at {{ number_format((float) $material->reorder_level, 3) }}</p>
            @endif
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
