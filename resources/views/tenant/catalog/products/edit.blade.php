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
        <h3 style="margin:20px 0 4px;">eTIMS product classification</h3>
        <p class="muted" style="font-size:12px;">Choose the KRA tax type carefully; zero-rated, exempt, and non-VAT are different classifications.</p>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-top:12px">
            <x-input type="select" name="etims_tax_type_code" label="eTIMS tax type"><option value="">Infer 8% or 16%; choose for other rates</option><option value="A" @selected($catalogItem->etims_tax_type_code === 'A')>A · Exempt</option><option value="B" @selected($catalogItem->etims_tax_type_code === 'B')>B · 16% VAT</option><option value="C" @selected($catalogItem->etims_tax_type_code === 'C')>C · Zero-rated</option><option value="D" @selected($catalogItem->etims_tax_type_code === 'D')>D · Non-VAT</option><option value="E" @selected($catalogItem->etims_tax_type_code === 'E')>E · 8% VAT</option></x-input>
            <x-input type="text" name="etims_item_class_code" label="KRA item class code" :value="$catalogItem->etims_item_class_code" required />
            <x-input type="select" name="etims_item_type_code" label="eTIMS item type" required><option value="1" @selected($catalogItem->etims_item_type_code === '1')>Raw material</option><option value="2" @selected($catalogItem->etims_item_type_code === '2')>Finished product</option><option value="3" @selected($catalogItem->etims_item_type_code === '3')>Service</option></x-input>
        </div>
        <div style="margin-top:16px"><x-input type="checkbox" name="is_active" value="1" :checked="$catalogItem->is_active" label="Available in POS" /></div>
        <div style="display:flex;gap:10px;margin-top:22px"><button type="submit" class="btn btn-primary">Save Catalogue Settings</button><a href="{{ route('tenant.products.index') }}" class="btn btn-secondary">Cancel</a></div>
    </form>
</div>
@endsection
