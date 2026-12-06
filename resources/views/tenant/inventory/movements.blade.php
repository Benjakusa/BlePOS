@extends('tenant.layout')

@section('title', 'Stock Movement Audit Ledger')

@section('content')
<header>
    <div>
        <h1>Stock Movement Audit Ledger</h1>
        <div class="muted">Immutable cryptographic record of every inventory change across all branches</div>
    </div>
    <div style="display: flex; gap: 8px;">
        <a href="{{ route('tenant.inventory.index') }}" class="btn btn-secondary">Stock Levels</a>
        <a href="{{ route('tenant.inventory.adjust') }}" class="btn btn-secondary">New Adjustment</a>
    </div>
</header>

<div class="panel" style="margin-bottom: 20px;">
    <form action="{{ route('tenant.inventory.movements') }}" method="GET" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-end;">
        <div style="min-width: 180px;">
            <x-input type="select" name="shop_id" label="Shop" :selected="request('shop_id')">
                <option value="">All Shops</option>
                @foreach($shops as $s)
                    <option value="{{ $s->id }}" {{ request('shop_id') == $s->id ? 'selected' : '' }}>{{ $s->name }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="min-width: 180px;">
            <x-input type="select" name="type" label="Movement Type" :selected="request('type')">
                <option value="">All Types</option>
                @foreach(($movementTypes ?? \App\Enums\StockMovementType::cases()) as $movementType)
                    <option value="{{ $movementType->value }}" {{ request('type') === $movementType->value ? 'selected' : '' }}>{{ $movementType->label() }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="min-width: 220px;">
            <x-input name="movement_group_id" label="Movement Group ID" :value="request('movement_group_id')" placeholder="Filter by group..." />
        </div>
        <div>
            <button type="submit" class="btn btn-secondary">Filter</button>
            @if(request()->hasAny(['shop_id', 'type', 'movement_group_id', 'product_id']))
                <a href="{{ route('tenant.inventory.movements') }}" class="btn btn-secondary" style="margin-left: 4px;">Reset</a>
            @endif
        </div>
    </form>
</div>

<div class="table-container">
    <table>
        <thead>
            <tr>
                <th>Date / Time</th>
                <th>Shop</th>
                <th>Product</th>
                <th>Type</th>
                <th style="text-align: right;">Before</th>
                <th style="text-align: right;">Change</th>
                <th style="text-align: right;">After</th>
                <th style="text-align: right;">Cost Snapshot</th>
                <th>User</th>
                <th>Reason / Group</th>
            </tr>
        </thead>
        <tbody>
            @forelse($movements as $m)
                <tr>
                    <td style="font-size: 13px; color: #64748b;">{{ $m->created_at->format('Y-m-d H:i:s') }}</td>
                    <td>{{ $m->shop->name }}</td>
                    <td><strong>{{ $m->product->name }}</strong><br><small class="muted">{{ $m->product->sku }}</small></td>
                    <td>
                        @php
                            $resolvedType = \App\Enums\StockMovementType::tryFromLegacy((string) $m->type);
                        @endphp
                        @if(in_array($m->type, ['sale', 'reserve_consume'], true))
                            <span class="badge badge-secondary">{{ $resolvedType?->label() ?? ucfirst($m->type) }}</span>
                        @elseif(in_array($m->type, ['receipt', 'purchase', 'batch_intake', 'return', 'reusable_return'], true))
                            <span class="badge badge-success">{{ $resolvedType?->label() ?? ucfirst($m->type) }}</span>
                        @elseif(in_array($m->type, ['void', 'void_return', 'reserve', 'reserve_release'], true))
                            <span class="badge badge-info">{{ $resolvedType?->label() ?? ucfirst($m->type) }}</span>
                        @elseif(in_array($m->type, ['damage', 'waste'], true))
                            <span class="badge badge-danger">{{ $resolvedType?->label() ?? ucfirst($m->type) }}</span>
                        @else
                            <span class="badge badge-warning">{{ $resolvedType?->label() ?? ucfirst($m->type) }}</span>
                        @endif
                    </td>
                    <td style="text-align: right;">{{ number_format((float) $m->balance_before, 4) }}</td>
                    <td style="text-align: right; font-weight: 700; color: {{ (float) $m->quantity >= 0 ? 'var(--clr-green)' : '#dc2626' }};">
                        {{ (float) $m->quantity >= 0 ? '+' : '' }}{{ number_format((float) $m->quantity, 4) }}
                        <small class="muted">{{ $m->product->baseUnit?->code ?? $m->product->unit_of_measure }}</small>
                        @if($m->unit_id && $m->quantity_in_unit !== null && (int)$m->unit_id !== (int)$m->product->base_unit_id)
                            <br><small class="muted">({{ number_format((float) $m->quantity_in_unit, 2) }} {{ $m->unit?->code }})</small>
                        @endif
                    </td>
                    <td style="text-align: right; font-weight: 650;">{{ number_format((float) $m->balance_after, 4) }}</td>
                    <td style="text-align: right;">
                        @if($m->cost_total !== null)
                            KES {{ number_format((float) $m->cost_total, 2) }}
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                    <td>{{ $m->user->name ?? 'System' }}</td>
                    <td>
                        {{ $m->reason ?: '—' }}
                        @if($m->reference_type)
                            <br><small class="muted">{{ $m->reference_type }} #{{ $m->reference_id }}</small>
                        @endif
                        @if($m->movement_group_id)
                            <br><a href="{{ route('tenant.inventory.movements', ['movement_group_id' => $m->movement_group_id]) }}" class="muted" style="font-size:11px">Group: {{ Str::limit($m->movement_group_id, 14) }}</a>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="10" style="text-align: center; color: #64748b; padding: 24px;">No stock movements recorded.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

<div style="margin-top: 16px;">
    {{ $movements->links() }}
</div>
@endsection
