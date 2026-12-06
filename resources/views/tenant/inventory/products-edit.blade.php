@extends('tenant.layout')

@section('title', 'Edit Inventory Product')

@section('content')
@php
    $showAdvancedClassification = ($tenantCapabilities['inventory.recipes'] ?? false)
        || ($tenantCapabilities['inventory.bom'] ?? false)
        || ($tenantCapabilities['inventory.service_consumption'] ?? false)
        || $product->consumption_policy !== 'own_stock'
        || $product->default_recipe_id !== null;
@endphp
<div class="card" style="max-width:900px;margin:auto">
    <h2 class="section-title">Edit Inventory product</h2>
    <p class="muted">Catalogue availability and sale price are configured separately from this Inventory record.</p>
    <form method="POST" action="{{ route('tenant.inventory.products.update', $product) }}" enctype="multipart/form-data">@csrf @method('PUT')
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;margin-top:18px">
            <x-input name="name" label="Product name" :value="$product->name" required />
            <x-input name="sku" label="SKU" :value="$product->sku" required />
            <x-input name="barcode" label="Barcode" :value="$product->barcode" />
            <x-input type="select" name="category_id" label="Inventory category"><option value="">Uncategorized</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected((int)$product->category_id === (int)$category->id)>{{ $category->name }}</option>@endforeach</x-input>
            <x-input type="select" id="base-unit-select" name="base_unit_id" label="Base inventory unit">
                <option value="">Select unit</option>
                @foreach($units as $unit)
                    <option value="{{ $unit->id }}" data-code="{{ $unit->code }}" @selected((int)$product->base_unit_id === (int)$unit->id)>
                        {{ $unit->name }} ({{ $unit->code }})
                    </option>
                @endforeach
            </x-input>
            <x-input name="unit_of_measure" id="unit-of-measure-input" label="Unit label" :value="$product->unit_of_measure" required />
            @if($showAdvancedClassification)
                <x-input type="select" name="item_type" label="Item classification">
                    @foreach($itemTypes as $type)
                        <option value="{{ $type->value }}" @selected($product->item_type === $type->value)>{{ $type->label() }}</option>
                    @endforeach
                </x-input>
                <x-input type="select" id="consumption-policy-select" name="consumption_policy" label="Inventory consumption policy">
                    @foreach($consumptionPolicies as $policy)
                        <option value="{{ $policy->value }}" @selected($product->consumption_policy === $policy->value)>{{ $policy->label() }}</option>
                    @endforeach
                </x-input>
                <x-input type="select" name="default_recipe_id" label="Default recipe / BOM">
                    <option value="">None</option>
                    @foreach($productRecipes as $r)
                        <option value="{{ $r->id }}" @selected((int)$product->default_recipe_id === (int)$r->id)>
                            {{ $r->name }} ({{ ucfirst($r->status) }})
                        </option>
                    @endforeach
                </x-input>
            @endif
            <x-input type="number" min="0" step="0.01" name="cost_price" label="Unit cost (KES)" :value="$product->cost_price" required />
            <x-input type="number" min="0" step="0.01" name="selling_price" label="Suggested sale price (KES)" :value="$product->selling_price" />
            <x-input type="number" min="0" step="0.01" max="100" name="tax_rate" label="Default tax rate (%)" :value="$product->tax_rate" />
            <x-input type="select" name="tax_type" label="Default tax treatment"><option value="inclusive" @selected($product->tax_type === 'inclusive')>Inclusive</option><option value="exclusive" @selected($product->tax_type === 'exclusive')>Exclusive</option></x-input>
            <x-input type="number" min="0" step="0.0001" name="reorder_level" label="Reorder level" :value="$product->reorder_level" />
            <x-input name="supplier_name" label="Supplier" :value="$product->supplier_name" />
            <x-input name="batch_number" label="Batch / lot number" :value="$product->batch_number" />
            <x-input type="date" name="expiry_date" label="Expiry date" :value="$product->expiry_date?->format('Y-m-d')" />
        </div>
        @if($product->consumption_policy === 'recipe')
            <div class="panel" style="margin-top:14px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
                <div>
                    <strong>Recipe / BOM configuration:</strong>
                    @if($product->defaultRecipe)
                        Active recipe: <a href="{{ route('tenant.inventory.recipes.show', $product->defaultRecipe) }}">{{ $product->defaultRecipe->name }}</a>
                        @if($product->defaultRecipe->activeVersion)
                            (v{{ $product->defaultRecipe->activeVersion->version_number }})
                        @endif
                    @else
                        No recipe attached yet.
                    @endif
                </div>
                <a href="{{ route('tenant.inventory.recipes.create', ['product_id' => $product->id]) }}" class="btn btn-secondary">
                    {{ $product->defaultRecipe ? 'Create New Recipe' : 'Configure Recipe' }}
                </a>
            </div>
        @endif
        <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;margin-top:16px;padding:14px;border:1px solid var(--clr-border);border-radius:12px">
            <img
                id="inventory-product-image-preview"
                src="{{ $product->imageUrl() ?? '' }}"
                alt="{{ $product->image_path ? 'Current image of '.$product->name : '' }}"
                @if(!$product->image_path) hidden @endif
                style="width:96px;height:96px;object-fit:cover;border-radius:10px;background:var(--clr-grey-tint)"
            >
            <div style="flex:1;min-width:220px">
                <x-input type="file" id="inventory-product-image" name="image" label="Add or replace product image" accept="image/jpeg,image/png,image/webp" />
                <small class="muted">JPG, PNG, or WebP · maximum 2 MB. The image appears on the POS product card.</small>
            </div>
        </div>
        <div style="margin-top:14px"><x-input type="textarea" name="description" label="Description" rows="3" :value="$product->description" /></div>
        <input type="hidden" name="track_stock" value="0"><input type="hidden" name="is_active" value="0"><input type="hidden" name="is_reusable" value="0">
        <div style="display:flex;gap:18px;flex-wrap:wrap;margin-top:14px">
            <x-input type="checkbox" name="track_stock" value="1" :checked="$product->track_stock" label="Track stock in Inventory" />
            <x-input type="checkbox" name="is_active" value="1" :checked="$product->is_active" label="Active Inventory product" />
            <x-input type="checkbox" name="is_reusable" value="1" :checked="$product->is_reusable" label="Reusable / rental item" />
            @if($tenant->industry === 'pharmacy')
                <x-input type="checkbox" name="requires_prescription" value="1" :checked="(bool)($product->metadata['requires_prescription'] ?? false)" label="Prescription required" />
                <x-input type="checkbox" name="is_controlled_substance" value="1" :checked="(bool)($product->metadata['is_controlled_substance'] ?? false)" label="Controlled substance" />
            @endif
        </div>
        <div style="max-width:260px;margin-top:12px"><x-input type="number" min="1" max="720" name="availability_period_hours" label="Reusable availability period (hours)" :value="$product->availability_period_hours" /></div>
        @if($product->catalogItem)<p class="muted" style="margin-top:16px">Catalogue price: KES {{ number_format((float)$product->catalogItem->selling_price, 2) }} · <a href="{{ route('tenant.products.edit', $product) }}">Edit Catalogue settings</a></p>@endif
        <div style="display:flex;gap:10px;margin-top:22px"><button class="btn btn-primary" type="submit">Save Inventory Product</button><a href="{{ route('tenant.inventory.index') }}" class="btn btn-secondary">Cancel</a></div>
    </form>
</div>
@endsection

@push('scripts')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    (() => {
        const input = document.getElementById('inventory-product-image');
        const preview = document.getElementById('inventory-product-image-preview');
        if (input && preview) {
            input.addEventListener('change', () => {
                const file = input.files?.[0];
                if (!file) return;
                preview.src = URL.createObjectURL(file);
                preview.alt = `Preview of ${file.name}`;
                preview.hidden = false;
            });
        }
        const unitSelect = document.getElementById('base-unit-select');
        const uomInput = document.getElementById('unit-of-measure-input');
        if (unitSelect && uomInput) {
            unitSelect.addEventListener('change', () => {
                const code = unitSelect.options[unitSelect.selectedIndex]?.dataset?.code;
                if (code) uomInput.value = code;
            });
        }
    })();
</script>
@endpush
