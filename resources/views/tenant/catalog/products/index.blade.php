@extends('tenant.layout')

@section('title', 'Sales Catalogue')

@section('content')
<div class="card">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:22px">
        <div><h2 class="section-title" style="font-size:18px">Sales Catalogue</h2><p class="muted">Choose products already registered in Inventory and configure their sale price.</p></div>
        <a href="{{ route('tenant.products.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg"></i><span>Add Inventory Product</span></a>
    </div>
    <form method="GET" action="{{ route('tenant.products.index') }}" style="display:flex;gap:12px;align-items:end;flex-wrap:wrap;margin-bottom:20px">
        <div style="flex:1;min-width:220px"><x-input type="search" name="q" label="Search products" :value="request('q')" /></div>
        <div style="min-width:160px"><x-input type="select" name="status" label="Status" :selected="request('status')"><option value="">All</option><option value="active" @selected(request('status') === 'active')>Available in POS</option><option value="inactive" @selected(request('status') === 'inactive')>Removed from POS</option></x-input></div>
        <button class="btn btn-secondary" type="submit"><i class="bi bi-funnel"></i><span>Filter</span></button>
    </form>
    <div class="table-container"><div class="table-scroll"><table>
        <thead><tr><th>Product</th><th>SKU</th><th>Category</th><th style="text-align:right">Sale price</th><th>POS status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        @forelse($catalogItems as $item)
            <tr>
                <td><strong>{{ $item->product->name }}</strong> <small class="muted">({{ $item->product->unit_of_measure }})</small></td>
                <td>{{ $item->product->sku }}</td>
                <td>{{ $item->category?->name ?? 'General' }}</td>
                <td style="text-align:right">KES {{ number_format((float)$item->selling_price, 2) }}</td>
                <td>@if($item->is_active && $item->product->is_active)<span class="badge badge-success">Available in POS</span>@else<span class="badge badge-secondary">Removed from POS</span>@endif</td>
                <td style="text-align:right"><a class="btn btn-secondary" href="{{ route('tenant.products.edit', $item->product) }}"><i class="bi bi-pencil"></i><span>Configure</span></a>
                    @if($item->is_active)<form method="POST" action="{{ route('tenant.products.destroy', $item->product) }}" style="display:inline">@csrf @method('DELETE')<button class="btn btn-ghost" type="submit">Remove from POS</button></form>@endif
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted" style="text-align:center;padding:28px">No products are configured for sale. Add an Inventory product to the Catalogue when it is ready for POS.</td></tr>
        @endforelse
        </tbody>
    </table></div></div>
    <div style="margin-top:18px">{{ $catalogItems->links() }}</div>
</div>
@endsection
