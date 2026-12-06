@extends('tenant.layout')

@section('title', 'New Recipe Version · '.$recipe->name)

@section('content')
<div class="card" style="max-width:980px;margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px">
        <div>
            <h2 class="section-title">Create New Version for {{ $recipe->name }}</h2>
            <p class="muted">Activated recipe versions are immutable so historical sales retain exact BOM snapshots. Save a new version to update ingredients.</p>
        </div>
        <a href="{{ route('tenant.inventory.recipes.show', $recipe) }}" class="btn btn-secondary">Back to Recipe</a>
    </div>

    <form method="POST" action="{{ route('tenant.inventory.recipes.versions.store', $recipe) }}">@csrf
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px">
            <x-input type="number" min="0.0001" step="0.0001" name="output_quantity" label="Output Yield Quantity" :value="old('output_quantity', $baseVersion?->output_quantity ?? $recipe->output_quantity)" required />
            <x-input type="select" name="output_unit_id" label="Output Yield Unit">
                <option value="">Product base unit</option>
                @foreach($units as $unit)
                    <option value="{{ $unit->id }}" @selected((int) old('output_unit_id', $baseVersion?->output_unit_id ?? $recipe->output_unit_id) === (int) $unit->id)>{{ $unit->name }} ({{ $unit->code }})</option>
                @endforeach
            </x-input>
        </div>

        <div style="margin-top:20px">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                <h3 style="margin:0;font-size:16px">Version Ingredients</h3>
                <button type="button" id="add-version-line-btn" class="btn btn-secondary">+ Add Ingredient</button>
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
                <tbody id="version-lines-body">
                    @foreach(($baseVersion?->lines ?? collect()) as $idx => $line)
                        <tr class="version-line-row">
                            <td>
                                <select name="lines[{{ $idx }}][component_product_id]" class="input" required>
                                    @foreach($ingredients as $ing)
                                        <option value="{{ $ing->id }}" @selected((int)$line->component_product_id === (int)$ing->id)>{{ $ing->name }} ({{ $ing->sku }})</option>
                                    @endforeach
                                </select>
                            </td>
                            <td><input type="number" name="lines[{{ $idx }}][quantity]" class="input" min="0.0001" step="0.0001" value="{{ $line->quantity }}" required /></td>
                            <td>
                                <select name="lines[{{ $idx }}][unit_id]" class="input">
                                    <option value="">Base unit</option>
                                    @foreach($units as $unit)
                                        <option value="{{ $unit->id }}" @selected((int)$line->unit_id === (int)$unit->id)>{{ $unit->name }} ({{ $unit->code }})</option>
                                    @endforeach
                                </select>
                            </td>
                            <td><input type="number" name="lines[{{ $idx }}][wastage_percent]" class="input" min="0" max="1000" step="0.01" value="{{ $line->wastage_percent }}" /></td>
                            <td style="text-align:center"><input type="checkbox" name="lines[{{ $idx }}][is_optional]" value="1" @checked($line->is_optional) /></td>
                            <td><button type="button" class="btn btn-ghost remove-version-line-btn">Remove</button></td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div></div>
        </div>

        <div style="margin-top:14px"><x-input type="textarea" name="notes" label="Version Notes" rows="2" :value="old('notes')" /></div>
        <div style="margin-top:12px"><x-input type="checkbox" name="activate" value="1" :checked="true" label="Activate this new version immediately" /></div>

        <div style="display:flex;gap:10px;margin-top:20px">
            <button type="submit" class="btn btn-primary">Create Version</button>
            <a href="{{ route('tenant.inventory.recipes.show', $recipe) }}" class="btn btn-secondary">Cancel</a>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    (() => {
        const tbody = document.getElementById('version-lines-body');
        const addBtn = document.getElementById('add-version-line-btn');
        let nextIdx = tbody.querySelectorAll('.version-line-row').length;

        const wire = (row) => {
            row.querySelector('.remove-version-line-btn')?.addEventListener('click', () => {
                if (tbody.querySelectorAll('.version-line-row').length > 1) row.remove();
            });
        };
        tbody.querySelectorAll('.version-line-row').forEach(wire);

        addBtn?.addEventListener('click', () => {
            const template = tbody.querySelector('.version-line-row');
            const clone = template.cloneNode(true);
            clone.querySelectorAll('select, input').forEach((el) => {
                if (el.name) el.name = el.name.replace(/\[\d+\]/, `[${nextIdx}]`);
                if (el.type === 'checkbox') el.checked = false;
                else if (el.type === 'number') el.value = el.name.includes('wastage') ? '0' : '1';
                else el.selectedIndex = 0;
            });
            nextIdx++;
            tbody.appendChild(clone);
            wire(clone);
        });
    })();
</script>
@endpush
