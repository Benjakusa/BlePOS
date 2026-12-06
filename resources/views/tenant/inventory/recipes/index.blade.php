@extends('tenant.layout')

@section('title', 'Recipes & Bills of Materials')

@section('content')
<div class="card">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:20px">
        <div>
            <h2 class="section-title" style="font-size:18px">Recipes &amp; Bills of Materials</h2>
            <p class="muted">Define ingredient compositions, service material templates, output yields, wastage, and live recipe costing.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="{{ route('tenant.inventory.index') }}" class="btn btn-secondary">Back to Inventory</a>
            @if(auth()->user()->hasPermission('inventory.receive') || auth()->user()->hasPermission('inventory.adjust') || auth()->user()->hasPermission('catalog.products.manage'))
                <a href="{{ route('tenant.inventory.recipes.create') }}" class="btn btn-primary">
                    <i class="bi bi-plus-lg"></i>
                    <span>Create Recipe / BOM</span>
                </a>
            @endif
        </div>
    </div>

    <form method="GET" action="{{ route('tenant.inventory.recipes.index') }}" style="display:flex;gap:12px;flex-wrap:wrap;align-items:end;margin-bottom:20px">
        <div style="flex:1;min-width:220px;max-width:320px">
            <x-input type="search" name="q" label="Search recipe or product" :value="request('q')" />
        </div>
        <div style="min-width:170px">
            <x-input type="select" name="recipe_type" label="Type" :selected="request('recipe_type')">
                <option value="">All types</option>
                <option value="recipe" @selected(request('recipe_type') === 'recipe')>Kitchen / Composite Recipe</option>
                <option value="bom" @selected(request('recipe_type') === 'bom')>Manufacturing BOM</option>
                <option value="service_template" @selected(request('recipe_type') === 'service_template')>Service Material Template</option>
            </x-input>
        </div>
        <div style="min-width:170px">
            <x-input type="select" name="shop_id" label="Availability Shop" :selected="$activeShop?->id">
                @foreach($shops as $s)
                    <option value="{{ $s->id }}" @selected((int)$activeShop?->id === (int)$s->id)>{{ $s->name }}</option>
                @endforeach
            </x-input>
        </div>
        <button type="submit" class="btn btn-secondary">Filter</button>
    </form>

    <div class="table-container">
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Sellable Product / Service</th>
                        <th>Recipe Name</th>
                        <th>Type</th>
                        <th>Active Version</th>
                        <th style="text-align:right">Recipe Cost</th>
                        <th style="text-align:right">Selling Price</th>
                        <th style="text-align:right">Gross Profit</th>
                        <th>Available Servings</th>
                        <th style="text-align:right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($recipes as $recipe)
                        @php
                            $cost = $costSummaries[$recipe->id] ?? null;
                            $avail = $availabilitySummaries[$recipe->id] ?? null;
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $recipe->product->name }}</strong>
                                <br><small class="muted">{{ $recipe->product->sku }}</small>
                            </td>
                            <td>
                                <a href="{{ route('tenant.inventory.recipes.show', $recipe) }}" class="text-blue">
                                    <strong>{{ $recipe->name }}</strong>
                                </a>
                            </td>
                            <td><span class="badge badge-secondary">{{ strtoupper(str_replace('_', ' ', $recipe->recipe_type)) }}</span></td>
                            <td>
                                @if($recipe->activeVersion)
                                    <span class="badge badge-success">v{{ $recipe->activeVersion->version_number }}</span>
                                    <small class="muted">{{ $recipe->activeVersion->lines->count() }} items</small>
                                @else
                                    <span class="badge badge-warning">Draft</span>
                                @endif
                            </td>
                            <td style="text-align:right">{{ $cost ? 'KES '.number_format((float)$cost['total_cost'], 2) : '—' }}</td>
                            <td style="text-align:right">{{ $cost ? 'KES '.number_format((float)$cost['selling_price'], 2) : '—' }}</td>
                            <td style="text-align:right;font-weight:600" class="{{ ($cost && (float)$cost['gross_profit'] > 0) ? 'text-green' : 'text-red' }}">
                                {{ $cost ? 'KES '.number_format((float)$cost['gross_profit'], 2) : '—' }}
                                @if($cost)
                                    <br><small class="muted">{{ $cost['ingredient_cost_percentage'] }}% cost</small>
                                @endif
                            </td>
                            <td>
                                @if($avail !== null)
                                    <strong>{{ $avail['available_servings'] }}</strong>
                                    @if($avail['limiting_ingredient'])
                                        <br><small class="muted">Limit: {{ $avail['limiting_ingredient']['name'] }}</small>
                                    @endif
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>
                            <td style="text-align:right;white-space:nowrap">
                                <a href="{{ route('tenant.inventory.recipes.show', $recipe) }}" class="btn btn-secondary">View</a>
                                @if(auth()->user()->hasPermission('inventory.receive') || auth()->user()->hasPermission('inventory.adjust') || auth()->user()->hasPermission('catalog.products.manage'))
                                    <a href="{{ route('tenant.inventory.recipes.edit', $recipe) }}" class="btn btn-ghost">New Version</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="muted" style="text-align:center;padding:28px">No recipes or bills of materials configured yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div style="margin-top:16px">{{ $recipes->links() }}</div>
</div>
@endsection
