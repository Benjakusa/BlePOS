@extends('tenant.layout')

@section('title', 'Recipe Details · '.$recipe->name)

@section('content')
<div class="card">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:20px">
        <div>
            <h2 class="section-title">{{ $recipe->name }}</h2>
            <p class="muted">
                Parent product: <strong>{{ $recipe->product->name }}</strong> ({{ $recipe->product->sku }}) ·
                Type: <span class="badge badge-secondary">{{ strtoupper(str_replace('_', ' ', $recipe->recipe_type)) }}</span> ·
                Status: <span class="badge {{ $recipe->status === 'active' ? 'badge-success' : 'badge-warning' }}">{{ ucfirst($recipe->status) }}</span>
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="{{ route('tenant.inventory.recipes.index') }}" class="btn btn-secondary">All Recipes</a>
            @if(auth()->user()->hasPermission('inventory.receive') || auth()->user()->hasPermission('inventory.adjust') || auth()->user()->hasPermission('catalog.products.manage'))
                <a href="{{ route('tenant.inventory.recipes.edit', $recipe) }}" class="btn btn-primary">Create New Version</a>
            @endif
        </div>
    </div>

    <form method="GET" action="{{ route('tenant.inventory.recipes.show', $recipe) }}" style="display:flex;gap:10px;align-items:end;margin-bottom:18px">
        <div style="min-width:200px">
            <x-input type="select" name="shop_id" label="Costing & Availability Shop" :selected="$activeShop?->id">
                @foreach($shops as $s)
                    <option value="{{ $s->id }}" @selected((int)$activeShop?->id === (int)$s->id)>{{ $s->name }}</option>
                @endforeach
            </x-input>
        </div>
        <button type="submit" class="btn btn-secondary">Update Shop View</button>
    </form>

    @if($breakdown)
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-bottom:20px">
            <div class="panel">
                <div class="muted" style="font-size:12px">Recipe Cost / Unit</div>
                <strong style="font-size:20px">KES {{ number_format((float)$breakdown['unit_cost'], 2) }}</strong>
            </div>
            <div class="panel">
                <div class="muted" style="font-size:12px">Selling Price</div>
                <strong style="font-size:20px">KES {{ number_format((float)$breakdown['selling_price'], 2) }}</strong>
            </div>
            <div class="panel">
                <div class="muted" style="font-size:12px">Gross Profit</div>
                <strong style="font-size:20px" class="{{ (float)$breakdown['gross_profit'] > 0 ? 'text-green' : 'text-red' }}">
                    KES {{ number_format((float)$breakdown['gross_profit'], 2) }}
                </strong>
            </div>
            <div class="panel">
                <div class="muted" style="font-size:12px">Ingredient Cost %</div>
                <strong style="font-size:20px">{{ $breakdown['ingredient_cost_percentage'] }}%</strong>
            </div>
            @if($availability !== null)
            <div class="panel">
                <div class="muted" style="font-size:12px">Available Servings ({{ $activeShop?->name }})</div>
                <strong style="font-size:20px">{{ $availability['available_servings'] }}</strong>
                @if($availability['limiting_ingredient'])
                    <div class="muted" style="font-size:11px">Limiting: {{ $availability['limiting_ingredient']['name'] }}</div>
                @endif
            </div>
            @endif
        </div>

        <h3 style="font-size:16px;margin-bottom:10px">
            Version v{{ $displayVersion->version_number }} Ingredients
            <small class="muted">(Yields {{ number_format((float)$displayVersion->output_quantity, 2) }} {{ $displayVersion->outputUnit?->code ?? $recipe->product->unit_of_measure }})</small>
        </h3>
        <div class="table-container"><div class="table-scroll"><table>
            <thead>
                <tr>
                    <th>Ingredient</th>
                    <th style="text-align:right">Recipe Qty</th>
                    <th style="text-align:right">Wastage %</th>
                    <th style="text-align:right">Base Unit Qty</th>
                    <th style="text-align:right">Avg Cost / Base</th>
                    <th style="text-align:right">Line Cost</th>
                    <th>Optional</th>
                </tr>
            </thead>
            <tbody>
                @foreach($breakdown['lines'] as $line)
                    <tr>
                        <td><strong>{{ $line['component_name'] }}</strong> <small class="muted">({{ $line['component_sku'] }})</small></td>
                        <td style="text-align:right">{{ number_format((float)$line['quantity_in_unit'], 4) }} {{ $line['unit_code'] }}</td>
                        <td style="text-align:right">{{ $line['wastage_percent'] }}%</td>
                        <td style="text-align:right">{{ number_format((float)$line['base_quantity'], 4) }} {{ $line['base_unit_code'] }}</td>
                        <td style="text-align:right">KES {{ number_format((float)$line['unit_cost'], 4) }}</td>
                        <td style="text-align:right;font-weight:600">KES {{ number_format((float)$line['line_cost'], 2) }}</td>
                        <td>{{ $line['is_optional'] ? 'Yes' : 'Required' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div></div>
    @endif
</div>

<div class="card" style="margin-top:20px">
    <h3 class="section-title" style="font-size:16px">Version History (Immutable Audit Trail)</h3>
    <div class="table-container" style="margin-top:12px"><div class="table-scroll"><table>
        <thead>
            <tr>
                <th>Version</th>
                <th>Status</th>
                <th>Yield</th>
                <th>Lines</th>
                <th>Activated At</th>
                <th>Notes</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            @foreach($recipe->versions as $version)
                <tr>
                    <td><strong>v{{ $version->version_number }}</strong></td>
                    <td>
                        @if($version->status === 'active')
                            <span class="badge badge-success">Active</span>
                        @elseif($version->status === 'superseded')
                            <span class="badge badge-secondary">Superseded</span>
                        @else
                            <span class="badge badge-warning">{{ ucfirst($version->status) }}</span>
                        @endif
                    </td>
                    <td>{{ number_format((float)$version->output_quantity, 2) }}</td>
                    <td>{{ $version->lines->count() }}</td>
                    <td>{{ $version->activated_at?->format('Y-m-d H:i') ?? '—' }}</td>
                    <td>{{ $version->notes ?: '—' }}</td>
                    <td>
                        @if($version->status !== 'active' && (auth()->user()->hasPermission('inventory.receive') || auth()->user()->hasPermission('inventory.adjust') || auth()->user()->hasPermission('catalog.products.manage')))
                            <form method="POST" action="{{ route('tenant.inventory.recipes.versions.activate', [$recipe, $version]) }}">@csrf
                                <button type="submit" class="btn btn-secondary">Activate v{{ $version->version_number }}</button>
                            </form>
                        @else
                            <span class="muted">Immutable snapshot</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table></div></div>
</div>
@endsection
