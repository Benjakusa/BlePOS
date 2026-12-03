@extends('tenant.layout')

@section('title', 'Configure Catalogue Product')

@section('content')
<div class="card" style="max-width:760px;margin:auto">
    <h2 class="section-title">Catalogue settings</h2>
    <p class="muted">{{ $product->name }} · SKU {{ $product->sku }} · Inventory cost KES {{ number_format((float)$product->cost_price, 2) }}</p>
    <form method="POST" action="{{ route('tenant.products.update', $product) }}">@csrf @method('PUT')
        <div style="margin-top:16px"><x-input type="select" name="category_id" label="Sales category">
            <option value="">General</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected((int)$catalogItem->category_id === (int)$category->id)>{{ $category->name }}</option>@endforeach
        </x-input></div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-top:16px">
            <x-input type="number" step="0.01" min="0" name="selling_price" label="Selling price (KES)" :value="$catalogItem->selling_price" required />
            <x-input type="number" step="0.01" min="0" max="100" name="tax_rate" label="Tax rate (%)" :value="$catalogItem->tax_rate" required />
            <x-input type="select" name="tax_type" label="Tax treatment" required><option value="inclusive" @selected($catalogItem->tax_type === 'inclusive')>Inclusive</option><option value="exclusive" @selected($catalogItem->tax_type === 'exclusive')>Exclusive</option></x-input>
        </div>
        <div style="margin-top:16px"><x-input type="checkbox" name="is_active" value="1" :checked="$catalogItem->is_active" label="Available in POS" /></div>
        <div style="display:flex;gap:10px;margin-top:22px"><button type="submit" class="btn btn-primary">Save Catalogue Settings</button><a href="{{ route('tenant.products.index') }}" class="btn btn-secondary">Cancel</a></div>
    </form>
</div>
@endsection
