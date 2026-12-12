@extends('tenant.layout')

@section('title', 'Stock Levels')

@section('content')
<div class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; flex-wrap: wrap; gap: 16px;">
        <div>
            <h2 class="section-title" style="font-size: 18px;">Inventory Stock Levels</h2>
            <p class="muted" style="margin-top: 2px;">Quantities on hand, weighted average unit costs, and stock valuation by shop location</p>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            @if(auth()->user()->hasPermission('inventory.receive'))
            <a href="{{ route('tenant.inventory.products.create') }}" class="btn btn-primary">
                <i class="bi bi-plus-lg"></i>
                <span>Register Inventory Product</span>
            </a>
            @endif
            <a href="{{ route('tenant.inventory.receive') }}" class="btn btn-primary">
                <i class="bi bi-box-arrow-in-down"></i>
                <span>Receive Stock</span>
            </a>
            <a href="{{ route('tenant.inventory.adjust') }}" class="btn btn-secondary">
                <i class="bi bi-pencil-square"></i>
                <span>Adjust Stock</span>
            </a>
            <a href="{{ route('tenant.inventory.movements') }}" class="btn btn-secondary">
                <i class="bi bi-arrow-left-right"></i>
                <span>Audit Ledger</span>
            </a>
            @if(($tenantCapabilities['inventory.recipes'] ?? false) || ($tenantCapabilities['inventory.bom'] ?? false) || ($tenantCapabilities['inventory.service_consumption'] ?? false))
            <a href="{{ route('tenant.inventory.recipes.index') }}" class="btn btn-secondary">
                <i class="bi bi-diagram-3"></i>
                <span>Recipes &amp; BOM</span>
            </a>
            @endif
        </div>
    </div>

    <form action="{{ route('tenant.inventory.index') }}" method="GET" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: end; margin-bottom: 24px;">
        <div style="flex: 1; min-width: 220px; max-width: 300px;">
            <x-input type="search" name="q" label="Search by name, SKU, or barcode..." :value="request('q')" />
        </div>
        <div style="min-width: 170px;">
            <x-input type="select" name="shop_id" label="Shop Location" :selected="request('shop_id')">
                <option value="">All Shop Locations</option>
                @foreach($shops as $s)
                    <option value="{{ $s->id }}" {{ request('shop_id') == $s->id ? 'selected' : '' }}>{{ $s->name }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="min-width: 170px;">
            <x-input type="select" name="item_type" label="Classification" :selected="request('item_type')">
                <option value="">All Classifications</option>
                @foreach($itemTypes as $type)
                    <option value="{{ $type->value }}" {{ request('item_type') === $type->value ? 'selected' : '' }}>{{ $type->label() }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="display: flex; align-items: center; padding-bottom: 8px;">
            <x-input type="checkbox" name="low_stock" value="1" :checked="(bool) request('low_stock')" label="Low stock only" />
        </div>
        <button type="submit" class="btn btn-secondary">
            <i class="bi bi-funnel"></i>
            <span>Filter</span>
        </button>
        @if(request()->hasAny(['q', 'shop_id', 'low_stock', 'item_type']))
            <a href="{{ route('tenant.inventory.index') }}" class="btn btn-ghost" aria-label="Reset filters">
                <i class="bi bi-x-circle"></i>
                <span>Reset</span>
            </a>
        @endif
    </form>

    <div class="table-container">
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Type</th>
                        <th>Shop Branch</th>
                        <th style="text-align: right;">On Hand</th>
                        <th style="text-align: right;">Avg Cost</th>
                        <th style="text-align: right;">Valuation</th>
                        <th style="text-align: right;">Reorder Point</th>
                        <th>Stock Status</th>
                        <th style="text-align: right;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($stocks as $stock)
                        @php
                            $isLow = (float) $stock->quantity <= (float) ($stock->product->reorder_level ?? 0);
                            $unitCost = (float) ($stock->avg_cost > 0 ? $stock->avg_cost : $stock->product->cost_price);
                            $valuation = (float) $stock->quantity * $unitCost;
                        @endphp
                        <tr>
                            <td title="{{ $stock->product->name }}">
                                <a href="{{ route('tenant.inventory.products.edit', $stock->product) }}" class="text-blue">
                                    <strong>{{ $stock->product->name }}</strong>
                                </a>
                                <br><code style="background: transparent; padding: 2px 4px; font-size: 11px;">{{ $stock->product->sku }}</code>
                            </td>
                            <td>
                                <span class="badge badge-secondary">{{ $stock->product->itemTypeEnum()->label() }}</span>
                            </td>
                            <td title="{{ $stock->shop->name }}">{{ $stock->shop->name }}</td>
                            <td style="text-align: right; font-weight: 600;" class="{{ $isLow ? 'text-red' : 'text-green' }}">
                                {{ number_format((float) $stock->quantity, 2) }} <small class="muted">{{ $stock->product->baseUnit?->code ?? $stock->product->unit_of_measure ?? 'pcs' }}</small>
                                @if((float) $stock->reserved_quantity > 0)
                                    <br><small class="muted">{{ number_format((float) $stock->reserved_quantity, 2) }} reserved</small>
                                @endif
                            </td>
                            <td style="text-align: right;">KES {{ number_format($unitCost, 2) }}</td>
                            <td style="text-align: right; font-weight: 600;">KES {{ number_format($valuation, 2) }}</td>
                            <td style="text-align: right;">{{ number_format((float) ($stock->product->reorder_level ?? 0), 2) }}</td>
                            <td>
                                @if($isLow)
                                    <span class="badge badge-danger">
                                        <i class="bi bi-exclamation-triangle"></i>
                                        Low Stock
                                    </span>
                                @else
                                    <span class="badge badge-success">
                                        <i class="bi bi-check-circle"></i>
                                        Normal
                                    </span>
                                @endif
                            </td>
                            <td style="text-align: right;">
                                <div class="table-actions" style="justify-content: flex-end;">
                                    <a href="{{ route('tenant.inventory.adjust', ['product_id' => $stock->product_id, 'shop_id' => $stock->shop_id]) }}" class="btn-ghost" data-tooltip="Adjust Stock" aria-label="Adjust Stock">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <a href="{{ route('tenant.inventory.movements', ['product_id' => $stock->product_id, 'shop_id' => $stock->shop_id]) }}" class="btn-ghost" data-tooltip="Movement History" aria-label="Movement History">
                                        <i class="bi bi-clock-history"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" style="text-align: center; padding: 32px;" class="muted">
                                <i class="bi bi-layers" style="font-size: 20px; display: block; margin-bottom: 8px;"></i>
                                No stock inventory records found.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div style="margin-top: 20px;">
        {{ $stocks->links() }}
    </div>
</div>

<div class="card" style="margin-top:22px">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:16px">
        <div><h2 class="section-title" style="font-size:18px">Inventory Products</h2><p class="muted">Register and manage product records here. Add selected products to Catalogue when ready for POS.</p></div>
        <span class="badge badge-info">{{ $cataloguedCount }} in Catalogue · {{ $uncataloguedCount }} not catalogued</span>
    </div>
    <form method="GET" action="{{ route('tenant.inventory.index') }}" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:16px">
        <div style="flex:1;min-width:220px"><x-input type="search" name="q" label="Find Inventory products" :value="request('q')" /></div>
        <div style="min-width:170px"><x-input type="select" name="catalog_status" label="Catalogue status" :selected="request('catalog_status')"><option value="">All products</option><option value="uncatalogued">Not catalogued</option><option value="catalogued">In Catalogue</option></x-input></div>
        <button class="btn btn-secondary" type="submit">Filter</button>
    </form>
    <div class="table-container"><div class="table-scroll"><table>
        <thead><tr><th>Product</th><th>SKU</th><th>Classification &amp; Policy</th><th>Availability</th><th>Cost</th><th>Sale setup</th><th>Catalogue</th><th>Actions</th></tr></thead>
        <tbody>
        @forelse($products as $product)
            @php
                $avail = $recipeAvailability[$product->id] ?? null;
            @endphp
            <tr>
                <td>
                    <div style="display: flex; align-items: center; gap: 10px;">
                        @if($product->image_path)
                            <img src="{{ $product->imageUrl() }}" alt="{{ $product->name }}" style="width: 40px; height: 40px; object-fit: cover; border-radius: 4px; border: 1px solid #e2e8f0;" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"><div style="display: none; width: 40px; height: 40px; background: #f1f5f9; border-radius: 4px; align-items: center; justify-content: center; color: #94a3b8; border: 1px solid #e2e8f0;"><i class="bi bi-image"></i></div>
                        @else
                            <div style="width: 40px; height: 40px; background: #f1f5f9; border-radius: 4px; display: flex; align-items: center; justify-content: center; color: #94a3b8; border: 1px solid #e2e8f0;"><i class="bi bi-image"></i></div>
                        @endif
                        <div>
                            <strong>{{ $product->name }}</strong><br>
                            <small class="muted">({{ $product->baseUnit?->code ?? $product->unit_of_measure }})</small>
                        </div>
                    </div>
                </td>
                <td>{{ $product->sku }}</td>
                <td>
                    <span class="badge badge-secondary">{{ $product->itemTypeEnum()->label() }}</span>
                    <br><small class="muted">{{ $product->consumptionPolicyEnum()->label() }}</small>
                </td>
                <td>
                    @if($product->consumption_policy === 'recipe' && $avail !== null)
                        <strong>{{ $avail['available_servings'] }} servings</strong>
                        @if($avail['limiting_ingredient'])
                            <br><small class="muted">Limited by {{ $avail['limiting_ingredient']['name'] }}</small>
                        @endif
                    @elseif($product->track_stock)
                        {{ number_format((float) $product->stocks->sum('quantity'), 2) }} {{ $product->baseUnit?->code ?? $product->unit_of_measure }}
                    @else
                        <span class="muted">Unlimited / Service</span>
                    @endif
                </td>
                <td>KES {{ number_format((float)$product->cost_price, 2) }}</td>
                <td>{{ $product->catalogItem ? 'KES '.number_format((float)$product->catalogItem->selling_price, 2) : 'Not configured' }}</td>
                <td>@if($product->catalogItem?->is_active && $product->is_active)<span class="badge badge-success">Available in POS</span>@elseif($product->catalogItem)<span class="badge badge-secondary">Removed / inactive</span>@else<span class="badge badge-warning">Not added</span>@endif</td>
                <td style="white-space:nowrap"><a class="btn btn-secondary" href="{{ route('tenant.inventory.products.edit', $product) }}">Edit Inventory</a>
                    @if($product->defaultRecipe)
                        <a class="btn btn-ghost" href="{{ route('tenant.inventory.recipes.show', $product->defaultRecipe) }}">Recipe</a>
                    @endif
                    @if(!$product->catalogItem && auth()->user()->hasPermission('catalog.products.manage'))<a class="btn btn-ghost" href="{{ route('tenant.products.create', ['product_id' => $product->id]) }}">Add to Catalogue</a>@endif
                </td>
            </tr>
        @empty
            <tr><td colspan="8" class="muted" style="text-align:center;padding:24px">No products registered in Inventory yet.</td></tr>
        @endforelse
        </tbody>
    </table></div></div>
    <div style="margin-top:16px">{{ $products->links() }}</div>
</div>
@endsection
