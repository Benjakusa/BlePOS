@extends('tenant.layout')

@section('title', 'Adjust Inventory')

@section('content')
<header>
    <div>
        <h1>Stock Adjustment</h1>
        <div class="muted">Record manual corrections, spoilage, shrinkage, or damages with an immutable audit movement</div>
    </div>
    <div>
        <a href="{{ route('tenant.inventory.index') }}" class="btn btn-secondary">Back to Stock</a>
    </div>
</header>

<div class="panel">
    <form action="{{ route('tenant.inventory.adjust.store') }}" method="POST" class="form" style="max-width: 650px; display: flex; flex-direction: column; gap: 14px;">
        @csrf
        <x-input type="select" name="product_id" label="Product" required>
            <option value="">— Select Product —</option>
            @foreach($products as $p)
                <option value="{{ $p->id }}" {{ (old('product_id', $selectedProductId) == $p->id) ? 'selected' : '' }}>
                    {{ $p->name }} ({{ $p->sku }})
                </option>
            @endforeach
        </x-input>

        <x-input type="select" name="shop_id" label="Shop Location" required>
            <option value="">— Select Shop —</option>
            @foreach($shops as $s)
                <option value="{{ $s->id }}" {{ (old('shop_id', $selectedShopId) == $s->id) ? 'selected' : '' }}>
                    {{ $s->name }} ({{ $s->code }})
                </option>
            @endforeach
        </x-input>

        @php
            $initialStock = $stockQuantities->get($selectedProductId . ':' . $selectedShopId, '0.0000');
            $initialQuantity = old('quantity', old('type', 'adjustment') === 'adjustment' ? $initialStock : '0');
        @endphp
        <div class="ui-field" style="max-width:420px;">
            <label for="quantity" style="display:block;font-size:13px;font-weight:600;margin-bottom:6px;">Actual Count / Quantity Change <span aria-hidden="true" style="color:#dc2626">*</span></label>
            <div style="display:flex;align-items:stretch;gap:8px;">
                <button type="button" class="btn btn-secondary" data-quantity-step="-1" aria-label="Decrease quantity" style="min-width:48px;font-size:20px;">−</button>
                <input id="quantity" name="quantity" type="number" step="0.0001" min="0" value="{{ $initialQuantity }}" required class="form-control" inputmode="decimal" aria-describedby="quantity-help quantity-current-stock" style="text-align:center;font-size:18px;font-weight:600;">
                <button type="button" class="btn btn-secondary" data-quantity-step="1" aria-label="Increase quantity" style="min-width:48px;font-size:20px;">+</button>
            </div>
            <small id="quantity-help" class="muted" style="display:block;margin-top:6px;">For Count Correction, enter the total you physically counted. For waste, damage, returns, or internal use, enter the signed quantity change (+ or -). Use − and + to change the value by one; decimal quantities can also be entered directly.</small>
            <small id="quantity-current-stock" class="muted" style="display:block;margin-top:4px;">Current stock at this location: {{ $initialStock }}</small>
            @error('quantity') <small class="ui-error-text" style="display:block;margin-top:4px;">{{ $message }}</small> @enderror
        </div>

        <x-input type="select" name="type" label="Adjustment Reason / Type" required>
            <option value="adjustment" {{ old('type', 'adjustment') === 'adjustment' ? 'selected' : '' }}>Set stock to actual count</option>
            <option value="damage" {{ old('type') === 'damage' ? 'selected' : '' }}>Damaged / Expired Goods</option>
            <option value="waste" {{ old('type') === 'waste' ? 'selected' : '' }}>Waste / Spoilage</option>
            <option value="internal_use" {{ old('type') === 'internal_use' ? 'selected' : '' }}>Internal Business Use</option>
            <option value="return" {{ old('type') === 'return' ? 'selected' : '' }}>Customer / Return</option>
        </x-input>

        <x-input type="textarea" name="reason" label="Explanation / Audit Note" rows="3" required placeholder="Detailed reason for audit compliance" />

        <div style="margin-top: 8px;">
            <button type="submit" class="btn">Record Adjustment</button>
        </div>
    </form>
</div>
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    (() => {
        const quantity = document.getElementById('quantity');
        const type = document.getElementById('type');
        const product = document.getElementById('product_id');
        const shop = document.getElementById('shop_id');
        const currentStockLabel = document.getElementById('quantity-current-stock');
        const stocks = @json($stockQuantities);
        if (!quantity || !type || !product || !shop) return;

        const actualCountMode = () => type.value === 'adjustment';
        const stockForSelection = () => stocks[`${product.value}:${shop.value}`] ?? '0.0000';
        const updateMode = () => {
            const actualCount = actualCountMode();
            quantity.min = actualCount ? '0' : '-99999999999';
            quantity.max = '99999999999';
            quantity.placeholder = actualCount ? 'Enter physical count' : 'Enter signed quantity change';
            currentStockLabel.textContent = `Current stock at this location: ${stockForSelection()}`;
            document.querySelector('[data-quantity-step="-1"]').disabled = actualCount && Number(quantity.value || 0) <= 0;
        };

        document.querySelectorAll('[data-quantity-step]').forEach(button => {
            button.addEventListener('click', () => {
                const min = actualCountMode() ? 0 : -99999999999;
                const next = Math.min(99999999999, Math.max(min, Number(quantity.value || 0) + Number(button.dataset.quantityStep)));
                quantity.value = Number(next.toFixed(4)).toString();
                quantity.dispatchEvent(new Event('input', { bubbles: true }));
                updateMode();
            });
        });
        quantity.addEventListener('input', updateMode);
        type.addEventListener('change', () => {
            quantity.value = actualCountMode() ? stockForSelection() : '0';
            updateMode();
        });
        [product, shop].forEach(select => select.addEventListener('change', () => {
            quantity.value = actualCountMode() ? stockForSelection() : '0';
            updateMode();
        }));
        updateMode();
    })();
</script>
@endsection
