@extends('tenant.layout')

@section('title', 'Table Management')

@push('styles')
<style>
    .floor-table-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
        gap: 16px;
    }

    .floor-table-card {
        --table-color: #15803d;
        --table-border: #15803d;
        min-height: 270px;
        padding: 18px;
        border: 1px solid var(--table-color);
        border-radius: 14px;
        background: var(--clr-surface);
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        transition: background-color .18s ease, border-color .18s ease, transform .18s ease;
    }

    .floor-table-card--occupied {
        --table-color: #dc2626;
        --table-border: #dc2626;
    }

    .floor-table-card--reserved {
        --table-color: #2563eb;
        --table-border: #2563eb;
    }

    .floor-table-card--cleaning {
        --table-color: #d97706;
        --table-border: #d97706;
    }

    .floor-table-card__heading {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 10px;
    }

    .floor-table-card__name {
        display: block;
        color: #0f172a;
        font-size: 16px;
    }

    .floor-table-card__meta {
        color: #64748b;
        font-size: 12px;
    }

    .floor-table-status {
        flex: none;
        padding: 4px 9px;
        border: 1px solid var(--table-border);
        border-radius: 999px;
        background: #fff;
        color: var(--table-color);
        font-size: 10px;
        font-weight: 700;
        text-transform: uppercase;
    }

    .floor-table-visual {
        position: relative;
        display: grid;
        place-items: center;
        height: 106px;
        margin: 12px 0;
    }

    .floor-tabletop {
        z-index: 1;
        display: grid;
        place-items: center;
        width: 104px;
        height: 64px;
        border: 2px solid var(--table-color);
        border-radius: 18px;
        background: #fff;
        color: var(--table-color);
        box-shadow: 0 5px 12px rgb(15 23 42 / 10%);
        font-size: 24px;
    }

    .floor-table-chair {
        position: absolute;
        width: var(--seat-size, 18px);
        height: var(--seat-size, 18px);
        border: 2px solid var(--table-color);
        border-radius: 6px;
        background: #fff;
    }

    .floor-table-card__details {
        display: flex;
        flex-direction: column;
        gap: 4px;
        margin: 0 0 12px;
        color: #334155;
        font-size: 13px;
    }

    .floor-table-card__actions {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        padding-top: 12px;
        border-top: 1px solid var(--table-border);
    }

    .floor-table-card__actions form { flex: 1; }
    .floor-table-card__actions button { width: 100%; }

    @media (max-width: 520px) {
        .floor-table-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .floor-table-card { min-height: 255px; padding: 13px; }
    }
</style>
@endpush

@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px;">
    <div>
        <h1 style="font-size: 22px; font-weight: 600; margin: 0; color: #0f172a;">Floor Plan &amp; Table Management</h1>
        <p style="font-size: 13px; color: #64748b; margin: 4px 0 0 0;">Monitor dining room zones, live guest seating, orders, and table availability.</p>
    </div>
    <div style="display: flex; gap: 10px;">
        <a href="{{ route('tenant.pos.checkout') }}" class="btn btn-secondary" style="text-decoration:none;">
            <i class="bi bi-display"></i> Open POS Terminal
        </a>
        @if(auth()->user()->hasPermission('users.manage'))
            <button type="button" class="btn" onclick="window.BleMotion.openModal(document.getElementById('add-table-modal'))">
                <i class="bi bi-plus-lg"></i> Add Dining Tables
            </button>
        @endif
    </div>
</div>

{{-- Live Status KPI Cards --}}
<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; margin-bottom: 20px;">
    <div class="card" style="padding: 16px; border-left: 4px solid #16a34a;">
        <span style="font-size: 12px; color: #64748b; text-transform: uppercase; font-weight: 600;">Available Tables</span>
        <div style="font-size: 24px; font-weight: 700; color: #16a34a; margin-top: 4px;">{{ $stats['available'] }}</div>
        <span style="font-size: 11px; color: #94a3b8;">Ready for seating</span>
    </div>
    <div class="card" style="padding: 16px; border-left: 4px solid #dc2626;">
        <span style="font-size: 12px; color: #64748b; text-transform: uppercase; font-weight: 600;">Occupied (Dine-in)</span>
        <div style="font-size: 24px; font-weight: 700; color: #dc2626; margin-top: 4px;">{{ $stats['occupied'] }}</div>
        <span style="font-size: 11px; color: #94a3b8;">Guests dining now</span>
    </div>
    <div class="card" style="padding: 16px; border-left: 4px solid #2563eb;">
        <span style="font-size: 12px; color: #64748b; text-transform: uppercase; font-weight: 600;">Reserved</span>
        <div style="font-size: 24px; font-weight: 700; color: #2563eb; margin-top: 4px;">{{ $stats['reserved'] }}</div>
        <span style="font-size: 11px; color: #94a3b8;">Upcoming reservations</span>
    </div>
    <div class="card" style="padding: 16px; border-left: 4px solid #64748b;">
        <span style="font-size: 12px; color: #64748b; text-transform: uppercase; font-weight: 600;">Seating Capacity</span>
        <div style="font-size: 24px; font-weight: 700; color: #0f172a; margin-top: 4px;">{{ $stats['total_seats'] }}</div>
        <span style="font-size: 11px; color: #94a3b8;">Across {{ $stats['total'] }} tables</span>
    </div>
</div>

{{-- Zone Tabs / Filter Bar --}}
<div class="card" style="margin-bottom: 20px; padding: 12px 18px;">
    <form method="get" action="{{ route('tenant.tables.index') }}" style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
        <div style="width: 200px;">
            <x-input type="select" name="zone" label="Dining Zone" onchange="this.form.submit()">
                <option value="">All Dining Zones</option>
                @foreach($zones as $z)
                    <option value="{{ $z }}" @selected(request('zone') === $z)>{{ $z }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="width: 180px;">
            <x-input type="select" name="status" label="Status" onchange="this.form.submit()">
                <option value="">All Statuses</option>
                <option value="available" @selected(request('status') === 'available')>Available</option>
                <option value="occupied" @selected(request('status') === 'occupied')>Occupied</option>
                <option value="reserved" @selected(request('status') === 'reserved')>Reserved</option>
                <option value="cleaning" @selected(request('status') === 'cleaning')>Cleaning</option>
            </x-input>
        </div>
        @if(request()->hasAny(['zone', 'status']))
            <a href="{{ route('tenant.tables.index') }}" class="btn btn-outline btn-sm" style="text-decoration:none;">Clear Filters</a>
        @endif
    </form>
</div>

{{-- Visual Floor Plan Grid --}}
<div class="floor-table-grid">
    @forelse($tables as $table)
        <div class="floor-table-card floor-table-card--{{ $table->status }}" style="--table-color: {{ $table->color ?: '#15803d' }}; --table-border: {{ $table->color ?: '#15803d' }};">
            <div>
                <div class="floor-table-card__heading">
                    <div>
                        <strong class="floor-table-card__name">{{ $table->name }}</strong>
                        <span class="floor-table-card__meta">Code: {{ $table->code }} &bull; {{ $table->zone }}</span>
                    </div>
                    <span class="floor-table-status">
                        {{ $table->status }}
                    </span>
                </div>

                <div class="floor-table-visual" aria-hidden="true">
                    @php
                        $seatCount = max(0, (int) $table->seating_capacity);
                        $seatSize = $seatCount > 16 ? '10px' : ($seatCount > 8 ? '14px' : '18px');
                    @endphp
                    @for($seat = 0; $seat < $seatCount; $seat++)
                        @php $angle = ($seat * 360 / max(1, $seatCount)) - 90; @endphp
                        <span class="floor-table-chair" style="--seat-size: {{ $seatSize }}; left: {{ 50 + cos(deg2rad($angle)) * 34 }}%; top: {{ 50 + sin(deg2rad($angle)) * 34 }}%; transform: translate(-50%, -50%) rotate({{ $angle + 90 }}deg);"></span>
                    @endfor
                    <span class="floor-tabletop"><i class="bi bi-people-fill"></i></span>
                </div>

                <div class="floor-table-card__details">
                    <div><i class="bi bi-people" style="color: var(--table-color);"></i> <strong>{{ $table->seating_capacity }}</strong> Seats</div>
                    @if($table->isOccupied())
                        <div><i class="bi bi-person-check" style="color: var(--table-color);"></i> <strong>{{ $table->guest_count ?? $table->seating_capacity }}</strong> Guests seated</div>
                        <div style="font-size: 12px; color: #64748b;">Seated at: {{ $table->occupied_at?->format('H:i') ?? 'Just now' }}</div>
                    @endif
                    @if($table->notes)
                        <div style="font-size: 12px; color: #64748b; font-style: italic; margin-top: 4px;">"{{ $table->notes }}"</div>
                    @endif
                </div>
            </div>

            <div class="floor-table-card__actions">
                @if($table->isAvailable())
                    <form method="post" action="{{ route('tenant.tables.status', $table) }}" style="flex: 1;">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="status" value="occupied">
                        <button type="submit" class="btn btn-sm" style="width: 100%; background: #16a34a;">
                            <i class="bi bi-person-plus"></i> Seat Guests
                        </button>
                    </form>
                @elseif($table->isOccupied())
                    <form method="post" action="{{ route('tenant.tables.status', $table) }}" style="flex: 1;">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="status" value="available">
                        <button type="submit" class="btn btn-secondary btn-sm" style="width: 100%;">
                            <i class="bi bi-check-circle"></i> Free Table
                        </button>
                    </form>
                    <a href="{{ route('tenant.pos.checkout') }}?table_id={{ $table->id }}" class="btn btn-primary btn-sm" style="text-decoration:none;">
                        <i class="bi bi-cart3"></i> Order
                    </a>
                @else
                    <form method="post" action="{{ route('tenant.tables.status', $table) }}" style="flex: 1;">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="status" value="available">
                        <button type="submit" class="btn btn-secondary btn-sm" style="width: 100%;">
                            Set Available
                        </button>
                    </form>
                @endif
            </div>
        </div>
    @empty
        <div class="card" style="grid-column: 1 / -1; padding: 40px; text-align: center; color: #64748b;">
            <i class="bi bi-grid-3x3" style="font-size: 32px; display: block; margin-bottom: 8px; color: #94a3b8;"></i>
            No dining tables registered yet. Click <strong>Add Dining Tables</strong> to create your floor layout.
        </div>
    @endforelse
</div>

@if(auth()->user()->hasPermission('users.manage'))
{{-- Add Table Modal --}}
<div id="add-table-modal" class="modal-overlay" style="display: none;" aria-hidden="true">
        <div class="card motion-modal-panel" role="dialog" aria-modal="true" aria-label="Add dining tables" tabindex="-1" style="width: 100%; max-width: 680px; padding: 24px; max-height:90vh; overflow:auto;">
        <h2 style="font-size: 18px; font-weight: 600; margin: 0 0 8px 0; color: #0f172a;">Create Numbered Tables</h2>
        <p class="muted" style="font-size:13px;margin:0 0 16px;">Enter how many tables to add at once. Each table gets numbered sequentially from 1 to max (or continues after your existing tables).</p>
        <form method="post" action="{{ route('tenant.tables.store') }}">
            @csrf

            @php
                $selectedShopId = (int) old('shop_id', $shops->first()?->id ?? 0);
                $initialNextNumber = (int) ($nextTableNumbersByShop[$selectedShopId] ?? 1);
            @endphp

            <div style="margin-bottom: 14px;">
                <x-input type="select" id="table-batch-shop-id" name="shop_id" label="Restaurant, Hotel or Bar Branch" required>
                    @foreach($shops as $shop)
                        <option value="{{ $shop->id }}" @selected($selectedShopId === (int) $shop->id)>{{ $shop->name }}</option>
                    @endforeach
                </x-input>
            </div>

            <div style="margin-bottom: 14px;">
                <x-input type="number" id="number-of-tables" name="number_of_tables" label="Number of tables" :value="old('number_of_tables', 10)" min="1" max="200" required />
            </div>

            <div id="table-configurations" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:10px;margin-bottom:14px;">
                @php
                    $tableCount = min(200, max(0, (int) old('number_of_tables', 10)));
                    $tableConfigs = old('tables', []);
                @endphp
                @for($i = 1; $i <= $tableCount; $i++)
                    @php $tableNumber = $initialNextNumber + $i - 1; @endphp
                    <div data-table-config-index="{{ $i }}" style="display:grid;grid-template-columns:1fr auto;gap:10px;align-items:end;padding:10px;border:1px solid var(--clr-border);border-radius:8px;">
                        <div>
                            <label for="table-{{ $i }}-seats" style="display:block;font-size:12px;font-weight:600;margin-bottom:4px;">Table {{ $tableNumber }} seat count</label>
                            <input id="table-{{ $i }}-seats" class="form-control" type="number" name="tables[{{ $i }}][seating_capacity]" value="{{ $tableConfigs[$i]['seating_capacity'] ?? 4 }}" min="1" max="50" required>
                            @error("tables.$i.seating_capacity") <small class="ui-error-text">{{ $message }}</small> @enderror
                        </div>
                        <div>
                            <label for="table-{{ $i }}-color" style="display:block;font-size:12px;font-weight:600;margin-bottom:4px;">Color</label>
                            <input id="table-{{ $i }}-color" type="color" name="tables[{{ $i }}][color]" value="{{ $tableConfigs[$i]['color'] ?? '#15803d' }}" aria-label="Color for Table {{ $tableNumber }}" style="width:54px;height:38px;padding:3px;border:1px solid var(--clr-border);border-radius:6px;background:var(--clr-surface);" required>
                            @error("tables.$i.color") <small class="ui-error-text">{{ $message }}</small> @enderror
                        </div>
                    </div>
                @endfor
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px;">
                <x-input type="select" name="zone" label="Dining Zone" required>
                    <option value="Main Dining" @selected(old('zone', 'Main Dining') === 'Main Dining')>Main Dining</option>
                    <option value="Terrace & Garden" @selected(old('zone') === 'Terrace & Garden')>Terrace &amp; Garden</option>
                    <option value="VIP Lounge" @selected(old('zone') === 'VIP Lounge')>VIP Lounge</option>
                    <option value="Bar Counter" @selected(old('zone') === 'Bar Counter')>Bar Counter</option>
                </x-input>
                <x-input type="select" name="status" label="Initial Status" required>
                    <option value="available" @selected(old('status', 'available') === 'available')>Available</option>
                    <option value="occupied" @selected(old('status') === 'occupied')>Occupied</option>
                    <option value="reserved" @selected(old('status') === 'reserved')>Reserved</option>
                </x-input>
            </div>

            <x-input type="textarea" name="notes" label="Notes (optional)" rows="2" />

            <div style="display: flex; gap: 10px; justify-content: flex-end;">
                <button type="button" class="btn btn-secondary" onclick="window.BleMotion.closeModal(document.getElementById('add-table-modal'))">Cancel</button>
                <button type="submit" class="btn">Create Tables</button>
            </div>
        </form>
    </div>
</div>
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    (() => {
        const shopSelect = document.getElementById('table-batch-shop-id');
        const countInput = document.getElementById('number-of-tables');
        const configurations = document.getElementById('table-configurations');
        const nextNumbersByShop = @json($nextTableNumbersByShop ?? []);
        if (!countInput || !configurations) return;

        const rebuildConfigurations = () => {
            const saved = new Map();
            configurations.querySelectorAll('[data-table-config-index]').forEach(row => {
                const index = row.dataset.tableConfigIndex;
                saved.set(index, {
                    seating_capacity: row.querySelector('[name$="[seating_capacity]"]')?.value || '4',
                    color: row.querySelector('[name$="[color]"]')?.value || '#15803d',
                });
            });

            const startNumber = Number.parseInt(nextNumbersByShop[shopSelect?.value] || '1', 10) || 1;
            const count = Math.min(200, Math.max(0, Number.parseInt(countInput.value || '0', 10) || 0));
            configurations.replaceChildren();
            for (let index = 1; index <= count; index++) {
                const tableNumber = startNumber + index - 1;
                const values = saved.get(String(index)) || { seating_capacity: '4', color: '#15803d' };
                const row = document.createElement('div');
                row.dataset.tableConfigIndex = String(index);
                row.style.cssText = 'display:grid;grid-template-columns:1fr auto;gap:10px;align-items:end;padding:10px;border:1px solid var(--clr-border);border-radius:8px;';

                const seatsWrap = document.createElement('div');
                const seatsLabel = document.createElement('label');
                seatsLabel.htmlFor = `table-${index}-seats`;
                seatsLabel.textContent = `Table ${tableNumber} seat count`;
                seatsLabel.style.cssText = 'display:block;font-size:12px;font-weight:600;margin-bottom:4px;';
                const seats = document.createElement('input');
                seats.id = `table-${index}-seats`;
                seats.className = 'form-control';
                seats.type = 'number';
                seats.name = `tables[${index}][seating_capacity]`;
                seats.value = values.seating_capacity;
                seats.min = '1';
                seats.max = '50';
                seats.required = true;
                seatsWrap.append(seatsLabel, seats);

                const colorWrap = document.createElement('div');
                const colorLabel = document.createElement('label');
                colorLabel.htmlFor = `table-${index}-color`;
                colorLabel.textContent = 'Color';
                colorLabel.style.cssText = 'display:block;font-size:12px;font-weight:600;margin-bottom:4px;';
                const color = document.createElement('input');
                color.id = `table-${index}-color`;
                color.type = 'color';
                color.name = `tables[${index}][color]`;
                color.value = values.color;
                color.setAttribute('aria-label', `Color for Table ${tableNumber}`);
                color.style.cssText = 'width:54px;height:38px;padding:3px;border:1px solid var(--clr-border);border-radius:6px;background:var(--clr-surface);';
                color.required = true;
                colorWrap.append(colorLabel, color);
                row.append(seatsWrap, colorWrap);
                configurations.append(row);
            }
        };

        countInput.addEventListener('input', rebuildConfigurations);
        shopSelect?.addEventListener('change', rebuildConfigurations);

        const errors = @json($errors->keys());
        const tableFormFields = ['shop_id', 'number_of_tables', 'zone', 'status', 'notes'];
        if (errors.some(key => tableFormFields.includes(key) || key.startsWith('tables.'))) {
            window.BleMotion.openModal(document.getElementById('add-table-modal'));
        }
    })();
</script>
@endif
@endsection
