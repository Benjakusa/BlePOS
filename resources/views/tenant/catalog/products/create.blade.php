@extends('tenant.layout')

@section('title', 'Add Inventory Product to Catalogue')

@section('content')
<div class="card" style="max-width:760px;margin:auto">
    <h2 class="section-title">Add an Inventory Product to the Catalogue</h2>
    <p class="muted">This configures an existing Inventory record for sale. It does not create another product or stock balance.</p>
    @if($products->isEmpty())
        <div class="alert alert-info">There are no active Inventory products waiting to be added. <a href="{{ route('tenant.inventory.products.create') }}">Register a product in Inventory</a> first.</div>
    @else
    <form method="POST" action="{{ route('tenant.products.store') }}">@csrf
        <div style="margin-top:18px"><x-input type="select" name="product_id" label="Inventory product" required>
            <option value="">Select a product</option>
            @foreach($products as $product)<option value="{{ $product->id }}" @selected($selectedProductId === $product->id)>{{ $product->name }} · {{ $product->sku }} · Cost KES {{ number_format((float)$product->cost_price, 2) }}</option>@endforeach
        </x-input></div>
        <div style="margin-top:16px"><x-input type="select" name="category_id" label="Sales category">
            <option value="">Use Inventory category</option>@foreach($categories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach
        </x-input></div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-top:16px">
            <x-input type="number" step="0.01" min="0" name="selling_price" label="Selling price (KES)" required />
            <x-input type="number" step="0.01" min="0" max="100" name="tax_rate" label="Tax rate (%)" value="16" required />
            <x-input type="select" name="tax_type" label="Tax treatment" required><option value="inclusive">Inclusive</option><option value="exclusive">Exclusive</option></x-input>
        </div>
        <h3 style="margin:20px 0 4px;">eTIMS product classification</h3>
        <p class="muted" style="font-size:12px;">Used only when eTIMS is enabled. Choose the KRA tax type carefully; zero-rated, exempt, and non-VAT are different classifications.</p>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-top:12px">
            <x-input type="select" name="etims_tax_type_code" label="eTIMS tax type"><option value="">Infer 8% or 16%; choose for other rates</option><option value="A">A · Exempt</option><option value="B">B · 16% VAT</option><option value="C">C · Zero-rated</option><option value="D">D · Non-VAT</option><option value="E">E · 8% VAT</option></x-input>
            <x-input type="text" name="etims_item_class_code" label="KRA item class code" value="99010000" required />
            <x-input type="select" name="etims_item_type_code" label="eTIMS item type" required><option value="1">Raw material</option><option value="2" selected>Finished product</option><option value="3">Service</option></x-input>
        </div>
        <div style="margin-top:16px"><x-input type="checkbox" name="is_active" value="1" :checked="true" label="Make available in POS now" /></div>
        <div style="display:flex;gap:10px;margin-top:22px"><button type="submit" class="btn btn-primary">Add to Catalogue</button><a href="{{ route('tenant.products.index') }}" class="btn btn-secondary">Cancel</a></div>
    </form>
    @endif
</div>
@endsection
