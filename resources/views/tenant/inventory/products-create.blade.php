@extends('tenant.layout')

@section('title', 'Register Inventory Product')

@section('content')
<div class="card" style="max-width:900px;margin:auto">
    <h2 class="section-title">Register product in Inventory</h2>
    <p class="muted">Inventory owns the product record, supplier details, and stock. This does not make the product sellable until it is added to Catalogue.</p>
    <form method="POST" action="{{ route('tenant.inventory.products.store') }}" enctype="multipart/form-data">@csrf
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;margin-top:18px">
            <x-input name="name" label="Product name" value="{{ old('name') }}" required />
            <x-input name="sku" label="SKU" value="{{ old('sku') }}" required />
            <x-input name="barcode" label="Barcode" value="{{ old('barcode') }}" />
            <x-input type="select" name="category_id" label="Inventory category"><option value="">Uncategorized</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected(old('category_id') == $category->id)>{{ $category->name }}</option>@endforeach</x-input>
            <x-input name="unit_of_measure" label="Unit of measure" value="{{ old('unit_of_measure', 'piece') }}" required />
            <x-input type="number" min="0" step="0.01" name="cost_price" label="Unit cost (KES)" value="{{ old('cost_price', '0.00') }}" required />
            <x-input type="number" min="0" step="0.01" name="selling_price" label="Suggested sale price (KES)" value="{{ old('selling_price', '0.00') }}" />
            <x-input type="number" min="0" step="0.01" max="100" name="tax_rate" label="Default tax rate (%)" value="{{ old('tax_rate', '16') }}" />
            <x-input type="select" name="tax_type" label="Default tax treatment"><option value="inclusive">Inclusive</option><option value="exclusive">Exclusive</option></x-input>
            <x-input type="number" min="0" step="1" name="reorder_level" label="Reorder level" value="{{ old('reorder_level', 5) }}" />
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;margin-top:14px">
            <x-input name="supplier_name" label="Supplier" value="{{ old('supplier_name') }}" />
            <x-input name="batch_number" label="{{ $tenant->industry === 'pharmacy' ? 'Medicine batch number' : 'Batch / lot number' }}" value="{{ old('batch_number') }}" :required="$tenant->industry === 'pharmacy' && (float)old('initial_stock', 0) > 0" />
            <x-input type="date" name="expiry_date" label="Expiry date" value="{{ old('expiry_date') }}" :required="$tenant->industry === 'pharmacy' && (float)old('initial_stock', 0) > 0" />
            <x-input type="select" name="shop_id" label="Opening stock location"><option value="">Select location if entering opening stock</option>@foreach($shops as $shop)<option value="{{ $shop->id }}">{{ $shop->name }}</option>@endforeach</x-input>
            <x-input type="number" min="0" step="0.001" name="initial_stock" label="Opening stock (optional)" value="{{ old('initial_stock', 0) }}" />
            <x-input type="file" name="image" label="Product image" accept="image/jpeg,image/png,image/webp" />
        </div>
        <div style="margin-top:14px"><x-input type="textarea" name="description" label="Description" rows="3" /></div>
        <div style="display:flex;gap:18px;flex-wrap:wrap;margin-top:14px">
            <x-input type="checkbox" name="track_stock" value="1" :checked="true" label="Track stock in Inventory" />
            <x-input type="checkbox" name="is_reusable" value="1" label="Reusable / rental item" />
            @if($tenant->industry === 'pharmacy')
                <x-input type="checkbox" name="requires_prescription" value="1" label="Prescription required" />
                <x-input type="checkbox" name="is_controlled_substance" value="1" label="Controlled substance" />
            @endif
        </div>
        <div style="max-width:260px;margin-top:12px"><x-input type="number" min="1" max="720" name="availability_period_hours" label="Reusable availability period (hours)" /></div>
        <div style="display:flex;gap:10px;margin-top:22px"><button class="btn btn-primary" type="submit">Register in Inventory</button><a href="{{ route('tenant.inventory.index') }}" class="btn btn-secondary">Cancel</a></div>
    </form>
</div>
@endsection
