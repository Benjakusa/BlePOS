@extends('tenant.layout')

@section('title', 'Create Recipe / BOM')

@section('content')
<div class="card" style="max-width:980px;margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px">
        <div>
            <h2 class="section-title">Create Recipe or Bill of Materials</h2>
            <p class="muted">Link raw materials or components to a sellable dish, manufactured good, or material-consuming service.</p>
        </div>
        <a href="{{ route('tenant.inventory.recipes.index') }}" class="btn btn-secondary">Back to Recipes</a>
    </div>

    <form method="POST" action="{{ route('tenant.inventory.recipes.store') }}" id="recipe-form">@csrf
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px">
            <x-input type="select" id="parent-product-select" name="product_id" label="Parent Sellable Product / Service" required>
                <option value="">— Select Product —</option>
                @foreach($sellableProducts as $p)
                    <option value="{{ $p->id }}" @selected((int) old('product_id', $selectedProductId) === (int) $p->id)>
                        {{ $p->name }} ({{ $p->sku }})
                    </option>
                @endforeach
            </x-input>
            <x-input name="name" label="Recipe Name" value="{{ old('name') }}" placeholder="e.g. Fish Stew Standard" required />
            <x-input type="select" name="recipe_type" label="Recipe Type" required>
                <option value="recipe" @selected(old('recipe_type', 'recipe') === 'recipe')>Kitchen / Composite Recipe</option>
                <option value="bom" @selected(old('recipe_type') === 'bom')>Manufacturing BOM</option>
                <option value="service_template" @selected(old('recipe_type') === 'service_template')>Service Material Template</option>
            </x-input>
            <x-input type="number" id="output-quantity-input" min="0.0001" step="0.0001" name="output_quantity" label="Output Yield Quantity" value="{{ old('output_quantity', '1') }}" required />
            <x-input type="select" name="output_unit_id" label="Output Yield Unit">
                <option value="">Product base unit</option>
                @foreach($units as $unit)
                    <option value="{{ $unit->id }}" @selected((string) old('output_unit_id') === (string) $unit->id)>{{ $unit->name }} ({{ $unit->code }})</option>
                @endforeach
            </x-input>
        </div>

        <div style="margin-top:20px">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:10px;flex-wrap:wrap">
                <h3 style="margin:0;font-size:16px">Ingredients / Components</h3>
                <div style="display:flex;gap:8px;align-items:center">
                    <input type="search" id="ingredient-filter-input" class="input" placeholder="Search ingredients..." style="max-width:220px" />
                    <button type="button" id="add-line-btn" class="btn btn-secondary">+ Add Ingredient</button>
                </div>
            </div>

            <div class="table-container"><div class="table-scroll"><table>
                <thead>
                    <tr>
                        <th>Ingredient / Component</th>
                        <th>Quantity</th>
                        <th>Unit</th>
                        <th>Wastage %</th>
                        <th>Optional</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody id="recipe-lines-body">
                    <tr class="recipe-line-row">
                        <td>
                            <select name="lines[0][component_product_id]" class="input component-select" required>
                                <option value="">— Select Ingredient —</option>
                                @foreach($ingredients as $ing)
                                    <option value="{{ $ing->id }}" data-unit="{{ $ing->base_unit_id }}">{{ $ing->name }} ({{ $ing->sku }} · {{ $ing->baseUnit?->code ?? $ing->unit_of_measure }})</option>
                                @endforeach
                            </select>
                        </td>
                        <td><input type="number" name="lines[0][quantity]" class="input qty-input" min="0.0001" step="0.0001" value="1" required /></td>
                        <td>
                            <select name="lines[0][unit_id]" class="input unit-select">
                                <option value="">Base unit</option>
                                @foreach($units as $unit)
                                    <option value="{{ $unit->id }}">{{ $unit->name }} ({{ $unit->code }})</option>
                                @endforeach
                            </select>
                        </td>
                        <td><input type="number" name="lines[0][wastage_percent]" class="input wastage-input" min="0" max="1000" step="0.01" value="0" /></td>
                        <td style="text-align:center"><input type="checkbox" name="lines[0][is_optional]" value="1" /></td>
                        <td><button type="button" class="btn btn-ghost remove-line-btn">Remove</button></td>
                    </tr>
                </tbody>
            </table></div></div>
        </div>

        <div class="panel" style="margin-top:16px;display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap">
            <div>
                <button type="button" id="preview-cost-btn" class="btn btn-secondary">Preview Recipe Cost</button>
                <span id="cost-preview-output" class="muted" style="margin-left:12px">Add ingredients and click Preview Recipe Cost.</span>
            </div>
            <div style="display:flex;gap:16px;align-items:center">
                <x-input type="checkbox" name="is_default" value="1" :checked="true" label="Set as default recipe" />
                <x-input type="checkbox" name="activate" value="1" :checked="true" label="Activate immediately" />
            </div>
        </div>

        <div style="margin-top:14px"><x-input type="textarea" name="notes" label="Preparation / BOM Notes" rows="2" :value="old('notes')" /></div>

        <div style="display:flex;gap:10px;margin-top:20px">
            <button type="submit" class="btn btn-primary">Save Recipe</button>
            <a href="{{ route('tenant.inventory.recipes.index') }}" class="btn btn-secondary">Cancel</a>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    (() => {
        const tbody = document.getElementById('recipe-lines-body');
        const addBtn = document.getElementById('add-line-btn');
        const filterInput = document.getElementById('ingredient-filter-input');
        const previewBtn = document.getElementById('preview-cost-btn');
        const previewOutput = document.getElementById('cost-preview-output');
        let lineIdx = 1;

        const wireRow = (row) => {
            const compSelect = row.querySelector('.component-select');
            const unitSelect = row.querySelector('.unit-select');
            if (compSelect && unitSelect) {
                compSelect.addEventListener('change', () => {
                    const defaultUnit = compSelect.options[compSelect.selectedIndex]?.dataset?.unit;
                    if (defaultUnit && !unitSelect.value) unitSelect.value = defaultUnit;
                });
            }
            const removeBtn = row.querySelector('.remove-line-btn');
            if (removeBtn) {
                removeBtn.addEventListener('click', () => {
                    if (tbody.querySelectorAll('.recipe-line-row').length > 1) {
                        row.remove();
                    }
                });
            }
        };

        tbody.querySelectorAll('.recipe-line-row').forEach(wireRow);

        addBtn?.addEventListener('click', () => {
            const template = tbody.querySelector('.recipe-line-row');
            const clone = template.cloneNode(true);
            clone.querySelectorAll('select, input').forEach((el) => {
                if (el.name) el.name = el.name.replace(/\[\d+\]/, `[${lineIdx}]`);
                if (el.type === 'checkbox') el.checked = false;
                else if (el.classList.contains('wastage-input')) el.value = '0';
                else if (el.classList.contains('qty-input')) el.value = '1';
                else el.value = '';
            });
            lineIdx++;
            tbody.appendChild(clone);
            wireRow(clone);
        });

        filterInput?.addEventListener('input', () => {
            const term = filterInput.value.trim().toLowerCase();
            tbody.querySelectorAll('.component-select option').forEach((opt) => {
                if (!opt.value) return;
                opt.hidden = term !== '' && !opt.textContent.toLowerCase().includes(term);
            });
        });

        previewBtn?.addEventListener('click', async () => {
            window.ActionButtonStates?.start(previewBtn, 'Calculating cost…');
            const lines = [];
            tbody.querySelectorAll('.recipe-line-row').forEach((row) => {
                const compId = row.querySelector('.component-select')?.value;
                const qty = row.querySelector('.qty-input')?.value;
                const unitId = row.querySelector('.unit-select')?.value;
                const wastage = row.querySelector('.wastage-input')?.value || 0;
                if (compId && qty) {
                    lines.push({ component_product_id: Number(compId), quantity: qty, unit_id: unitId ? Number(unitId) : null, wastage_percent: wastage });
                }
            });
            if (!lines.length) {
                previewOutput.textContent = 'Select at least one ingredient.';
                window.ActionButtonStates?.failure(previewBtn, 'Try Again');
                return;
            }
            previewOutput.textContent = 'Calculating...';
            try {
                const res = await fetch('{{ route('tenant.inventory.recipes.preview-cost') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({
                        product_id: document.getElementById('parent-product-select')?.value || null,
                        output_quantity: document.getElementById('output-quantity-input')?.value || 1,
                        lines,
                    }),
                });
                const data = await res.json();
                if (!res.ok) {
                    previewOutput.textContent = data.message || 'Unable to compute recipe cost (check unit compatibility).';
                    window.ActionButtonStates?.failure(previewBtn, 'Try Again');
                    return;
                }
                previewOutput.textContent = `Batch cost: KES ${data.total_batch_cost} · Unit cost: KES ${data.unit_cost} · Selling price: KES ${data.selling_price} · Gross profit: KES ${data.gross_profit}`;
                window.ActionButtonStates?.success(previewBtn, 'Cost Updated', false);
            } catch (err) {
                previewOutput.textContent = 'Cost preview failed.';
                window.ActionButtonStates?.failure(previewBtn, 'Try Again');
            }
        });
    })();
</script>
@endpush
