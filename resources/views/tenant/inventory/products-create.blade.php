@extends('tenant.layout')

@section('title', 'Register Inventory Product')

@section('content')
@php
    $showAdvancedClassification = ($tenantCapabilities['inventory.recipes'] ?? false)
        || ($tenantCapabilities['inventory.bom'] ?? false)
        || ($tenantCapabilities['inventory.service_consumption'] ?? false);
@endphp
<div class="card" style="max-width:900px;margin:auto">
    <h2 class="section-title">Register product in Inventory</h2>
    <p class="muted">Inventory owns the product record, supplier details, and stock. This does not make the product sellable until it is added to Catalogue.</p>
    <form method="POST" action="{{ route('tenant.inventory.products.store') }}" enctype="multipart/form-data">@csrf
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;margin-top:18px">
            <x-input name="name" label="Product name" value="{{ old('name') }}" required />
            <x-input name="sku" label="SKU" value="{{ old('sku') }}" required />
            <x-input name="barcode" label="Barcode" value="{{ old('barcode') }}" />
            <x-input type="select" name="category_id" label="Inventory category"><option value="">Uncategorized</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected(old('category_id') == $category->id)>{{ $category->name }}</option>@endforeach</x-input>
            <x-input type="select" id="base-unit-select" name="base_unit_id" label="Base inventory unit">
                <option value="">Select unit (or use text below)</option>
                @foreach($units as $unit)
                    <option value="{{ $unit->id }}" data-code="{{ $unit->code }}" @selected((string) old('base_unit_id') === (string) $unit->id || (old('base_unit_id') === null && $unit->code === 'pcs'))>
                        {{ $unit->name }} ({{ $unit->code }})
                    </option>
                @endforeach
            </x-input>
            <x-input name="unit_of_measure" id="unit-of-measure-input" label="Unit label" value="{{ old('unit_of_measure', 'pcs') }}" required />
            @if($showAdvancedClassification)
                <x-input type="select" id="item-type-select" name="item_type" label="Item classification">
                    @foreach($itemTypes as $type)
                        <option value="{{ $type->value }}" @selected(old('item_type', 'stock_item') === $type->value)>{{ $type->label() }}</option>
                    @endforeach
                </x-input>
                <x-input type="select" id="consumption-policy-select" name="consumption_policy" label="Inventory consumption policy">
                    @foreach($consumptionPolicies as $policy)
                        <option value="{{ $policy->value }}" @selected(old('consumption_policy', 'own_stock') === $policy->value)>{{ $policy->label() }}</option>
                    @endforeach
                </x-input>
            @else
                <input type="hidden" name="item_type" value="stock_item">
                <input type="hidden" name="consumption_policy" value="own_stock">
            @endif
            <x-input type="number" min="0" step="0.01" name="cost_price" label="Unit cost (KES)" value="{{ old('cost_price', '0.00') }}" required />
            <x-input type="number" min="0" step="0.01" name="selling_price" label="Suggested sale price (KES)" value="{{ old('selling_price', '0.00') }}" />
            <x-input type="number" min="0" step="0.01" max="100" name="tax_rate" label="Default tax rate (%)" value="{{ old('tax_rate', '16') }}" />
            <x-input type="select" name="tax_type" label="Default tax treatment"><option value="inclusive">Inclusive</option><option value="exclusive">Exclusive</option></x-input>
            <x-input type="number" min="0" step="0.0001" name="reorder_level" label="Reorder level" value="{{ old('reorder_level', 5) }}" />
        </div>

        <div id="recipe-policy-notice" class="panel" style="margin-top:14px;display:none;border-left:3px solid var(--clr-blue)">
            <strong>Recipe / BOM consumption selected:</strong> Stock will be deducted from this item's recipe components on sale rather than tracking direct stock on this parent item. After saving, you will be guided to configure its recipe ingredients.
        </div>

        <div id="stock-fields-section" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;margin-top:14px">
            <x-input name="supplier_name" label="Supplier" value="{{ old('supplier_name') }}" />
            @if($tenant->industry === 'pharmacy')
                <x-input name="batch_number" label="Medicine batch number" :value="old('batch_number')" :required="(float)old('initial_stock', 0) > 0" />
            @else
                <x-input name="batch_number" label="Opening batch / lot number" :value="old('batch_number', (float)old('initial_stock', 0) > 0 ? $generatedBatchNumber : '')" helper="Automatically generated when opening stock is entered." readonly />
            @endif
            <x-input type="date" name="expiry_date" label="Expiry date" value="{{ old('expiry_date') }}" :required="$tenant->industry === 'pharmacy' && (float)old('initial_stock', 0) > 0" />
            <x-input type="select" name="shop_id" label="Opening stock location"><option value="">Select location if entering opening stock</option>@foreach($shops as $shop)<option value="{{ $shop->id }}">{{ $shop->name }}</option>@endforeach</x-input>
            <x-input type="number" min="0" step="0.0001" name="initial_stock" label="Opening stock (optional)" value="{{ old('initial_stock', 0) }}" />
            <x-input type="file" name="image" label="Product image" accept="image/jpeg,image/png,image/webp" />
        </div>
        <div style="margin-top:14px"><x-input type="textarea" name="description" label="Description" rows="3" /></div>
        <div style="display:flex;gap:18px;flex-wrap:wrap;margin-top:14px">
            <x-input type="checkbox" id="track-stock-checkbox" name="track_stock" value="1" :checked="true" label="Track stock in Inventory" />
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

@push('scripts')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    (() => {
        const unitSelect = document.getElementById('base-unit-select');
        const uomInput = document.getElementById('unit-of-measure-input');
        const policySelect = document.getElementById('consumption-policy-select');
        const typeSelect = document.getElementById('item-type-select');
        const trackCheckbox = document.getElementById('track-stock-checkbox');
        const recipeNotice = document.getElementById('recipe-policy-notice');
        const batchNumberInput = document.getElementById('batch_number');
        const initialStockInput = document.querySelector('[name="initial_stock"]');

        if (batchNumberInput && initialStockInput && @json($tenant->industry !== 'pharmacy')) {
            const generatedBatchNumber = @json($generatedBatchNumber);
            const syncOpeningBatch = () => {
                if (Number(initialStockInput.value || 0) > 0) {
                    batchNumberInput.value = batchNumberInput.value || generatedBatchNumber;
                } else {
                    batchNumberInput.value = '';
                }
            };
            initialStockInput.addEventListener('input', syncOpeningBatch);
            syncOpeningBatch();
        }

        if (unitSelect && uomInput) {
            unitSelect.addEventListener('change', () => {
                const code = unitSelect.options[unitSelect.selectedIndex]?.dataset?.code;
                if (code) uomInput.value = code;
            });
        }

        const syncPolicyUi = () => {
            if (!policySelect) return;
            const policy = policySelect.value;
            if (recipeNotice) {
                recipeNotice.style.display = policy === 'recipe' ? 'block' : 'none';
            }
            if (trackCheckbox) {
                trackCheckbox.checked = policy === 'own_stock';
            }
        };

        if (typeSelect && policySelect) {
            typeSelect.addEventListener('change', () => {
                if (typeSelect.value === 'composite') policySelect.value = 'recipe';
                else if (typeSelect.value === 'non_stock') policySelect.value = 'none';
                else if (['stock_item', 'raw_material', 'finished_good'].includes(typeSelect.value)) policySelect.value = 'own_stock';
                syncPolicyUi();
            });
            policySelect.addEventListener('change', syncPolicyUi);
            syncPolicyUi();
        }
    })();
</script>
@endpush
