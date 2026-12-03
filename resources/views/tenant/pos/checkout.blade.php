@extends('tenant.layout')

@section('title', 'POS Checkout')

@push('styles')
<style>
    .pos-grid {
        display: grid;
        grid-template-columns: minmax(0, 1fr) 340px;
        gap: 12px;
        height: calc(100dvh - 128px);
        min-height: 600px;
        overflow: hidden;
    }
    .pos-main {
        display: grid;
        grid-template-rows: auto minmax(0, 1fr) 80px;
        gap: 12px;
        height: 100%;
        min-height: 0;
        min-width: 0;
        overflow: hidden;
    }
    .catalog-panel {
        background: var(--clr-surface, #fff);
        border-radius: var(--radius-card, 12px);
        box-shadow: var(--shadow-sm);
        padding: 8px;
        display: flex;
        flex-direction: column;
        gap: 6px;
        min-height: 0;
        overflow: visible;
        position: relative;
    }
    .catalog-panel:has(.is-open) {
        z-index: 100 !important;
    }
    .pos-search-row {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        gap: 8px;
        align-items: center;
        flex: 0 0 auto;
    }
    .catalog-panel .ui-field { margin-bottom: 0; }
    .catalog-panel .ui-meta-row { min-height: 0; margin-top: 0; }
    .category-filter { position: relative; }
    .category-filter.is-open { z-index: 1000 !important; }
    .category-filter-toggle { display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 36px; white-space: nowrap; }
    .category-filter-menu { display: none; position: absolute; z-index: 99999 !important; top: calc(100% + 6px); right: 0; width: min(280px, 85vw); max-height: 320px; overflow-y: auto; padding: 6px; border-radius: 12px; border: none; background: var(--clr-surface); box-shadow: 0 14px 36px rgba(0, 0, 0, 0.18), 0 4px 12px rgba(0, 0, 0, 0.08); }
    .category-filter.is-open .category-filter-menu { display: grid; gap: 2px; }
    .cat-pill {
        display: flex;
        align-items: center;
        justify-content: space-between;
        width: 100%;
        min-height: 34px;
        padding: 6px 10px;
        border: 0;
        border-radius: 8px;
        background: transparent;
        color: var(--clr-text);
        text-align: left;
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
    }
    .cat-pill:hover { background: transparent; box-shadow: var(--shadow-sm); }
    .cat-pill.active { color: var(--clr-green); }
    .product-cards-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(155px, 1fr));
        grid-auto-rows: minmax(232px, auto);
        gap: 10px;
        overflow-y: auto;
        overflow-x: hidden;
        padding: 0 4px 2px 0;
        flex: 1 1 auto;
        min-height: 0;
        align-content: start;
        scrollbar-width: thin;
        scrollbar-color: var(--clr-border) var(--clr-grey-tint);
    }
    .product-card-btn {
        border: none;
        border-radius: 10px;
        padding: 9px;
        background: var(--clr-surface);
        box-shadow: var(--shadow-sm);
        cursor: pointer;
        text-align: left;
        display: flex;
        flex-direction: column;
        justify-content: flex-start;
        gap: 7px;
        min-width: 0;
        width: 100%;
        min-height: 232px;
        box-sizing: border-box;
        overflow: hidden;
        transition: box-shadow var(--dur-fast), transform var(--dur-fast);
    }
    .product-card-btn:hover {
        box-shadow: var(--shadow-md);
        transform: translateY(-1px);
    }
    .product-card-thumb {
        width: 100%;
        height: 128px;
        min-height: 128px;
        flex: 0 0 128px;
        aspect-ratio: 4 / 3;
        border-radius: 8px;
        background: var(--clr-header-tint);
        overflow: hidden;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        padding: 8px;
    }
    .product-card-thumb img {
        width: 100%;
        height: 100%;
        object-fit: contain;
        display: block;
    }
    .product-card-body {
        min-width: 0;
        width: 100%;
        flex: 1 0 auto;
    }
    .product-card-name {
        font-size: 12px;
        font-weight: 600;
        color: #0f172a;
        line-height: 1.2;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .product-card-cat {
        font-size: 11px;
        color: #64748b;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        display: block;
        margin-top: 1px;
        line-height: 1.2;
    }
    .product-card-price {
        font-weight: 700;
        color: #16a34a;
        font-size: 12px;
        line-height: 1.2;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .product-card-stock {
        display: block;
        color: var(--industry-supporting, #176b3a);
        font-size: 12px;
        font-weight: 700;
        line-height: 1.25;
        white-space: normal;
    }
    .product-card-stock.unavailable { color: var(--industry-highlight, #b94d00); }
    .pos-cart {
        min-height: 0;
        overflow-y: auto;
        overflow-x: hidden;
        background: var(--clr-surface, #fff);
        border-radius: var(--radius-card, 12px);
        box-shadow: var(--shadow-sm);
    }
    .pos-summary {
        background: var(--clr-surface, #fff);
        border-radius: var(--radius-card, 12px);
        box-shadow: var(--shadow-sm);
        padding: 18px;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        min-height: 0;
        overflow-y: visible;
        position: relative;
    }
    .pos-summary:has(.is-open) {
        z-index: 100 !important;
        overflow: visible !important;
    }
    .totals-line { display: flex; justify-content: space-between; padding: 5px 0; font-size: 13.5px; }
    .totals-grand { font-size: 18px; font-weight: 700; color: var(--clr-green, #16a34a); border-top: 2px dashed var(--clr-border, #d4d4d8); padding-top: 10px; margin-top: 8px; }
    .qty-btn { width: 28px; height: 28px; border: none; background: transparent; box-shadow: var(--shadow-sm); border-radius: var(--radius-sm, 6px); cursor: pointer; font-weight: 600; display: inline-flex; align-items: center; justify-content: center; }
    .qty-btn:hover { background: transparent; box-shadow: var(--shadow-md); }
    .qty-input { width: 72px; min-height: 32px; padding: 4px 6px; border: 1px solid var(--clr-border, #d4d4d8); border-radius: var(--radius-sm, 6px); background: var(--clr-surface, #fff); color: var(--clr-text, #0f172a); text-align: center; font: inherit; }
    .modal-overlay { display: none; position: fixed; inset: 0; z-index: 999; align-items: center; justify-content: center; }
    .modal-box { background: var(--clr-surface, #fff); border-radius: var(--radius-card, 12px); padding: 24px; width: 100%; max-width: 480px; box-shadow: var(--shadow-lg); }

    @media (max-width: 900px) {
        .pos-grid { grid-template-columns: 1fr; height: auto; min-height: 0; overflow: visible; }
        .pos-main { height: auto; overflow: visible; grid-template-rows: auto minmax(400px, 58vh) 140px; }
        .catalog-panel { min-height: 0; }
        .product-cards-grid { min-height: 300px; }
        .pos-summary { min-height: 320px; }
    }
    @media (max-width: 480px) {
        .pos-grid { gap: 8px; }
        .category-filter-toggle .filter-button-label { display: none; }
        .product-cards-grid { gap: 6px; }
        .product-card-btn { padding: 8px; }
    }
</style>
@endpush

@section('content')
{{-- POS Terminal Mode Switcher Toolbar --}}
<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; gap: 8px; flex-wrap: wrap;">
    <div style="display: flex; gap: 6px; overflow-x: auto; padding-bottom: 2px;">
        @foreach($availableModes as $mKey => $mConfig)
            @if(count($availableModes) > 1)
                <a href="{{ route('tenant.pos.checkout', ['mode' => $mKey]) }}"
                   class="btn btn-sm {{ $mode === $mKey ? 'btn-primary' : 'btn-outline' }}"
                   style="text-decoration: none; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; font-size: 0.825rem;">
                    <i class="bi {{ $mConfig['icon'] }}"></i>
                    <span>{{ $mConfig['label'] }}</span>
                </a>
            @else
                <span class="badge badge-primary" style="display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; font-size: 0.825rem;">
                    <i class="bi {{ $mConfig['icon'] }}"></i>
                    <span>{{ $mConfig['label'] }}</span>
                </span>
            @endif
        @endforeach
    </div>
    <div class="muted" style="font-size: 0.75rem;">
        Shift: <strong>{{ $openShift->shift_number }}</strong> &bull; Cashier: <strong>{{ auth()->user()->name }}</strong>
    </div>
</div>

@if($mode === 'parcels')
    @include('tenant.pos.modes.parcels')
@elseif($mode === 'gym')
    @include('tenant.pos.modes.gym')
@elseif($mode === 'fleet')
    @include('tenant.pos.modes.fleet')
@elseif($mode === 'garage')
    @include('tenant.pos.modes.garage')
@else
<div class="pos-grid">
    <div class="pos-main">
        {{-- Compact Header Bar --}}
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; flex-shrink: 0;">
            <div>
                <h1 class="page-title" style="font-size: 18px; margin: 0;">POS Terminal</h1>
                <div class="muted" style="font-size: 12px;">
                    Shift: <strong>{{ $openShift->shift_number }}</strong> &bull;
                    Shop: <strong>{{ $openShift->shop->name }}</strong> &bull;
                    Cashier: <strong>{{ auth()->user()->name }}</strong>
                </div>
            </div>
            <div style="display: flex; gap: 8px;">
                <a href="{{ route('tenant.tables.index') }}" class="btn btn-outline btn-sm">
                    <i class="bi bi-grid-3x3"></i>
                    <span>Floor Tables</span>
                </a>
                <a href="{{ route('tenant.shifts.show', $openShift) }}" class="btn btn-secondary btn-sm">
                    <i class="bi bi-clock-history"></i>
                    <span>Shift Details</span>
                </a>
            </div>
        </div>

        {{-- Unified barcode and product search with category dropdown --}}
        <div class="catalog-panel">
            <div class="pos-search-row">
                <x-input
                    type="search"
                    id="barcode-scan-input"
                    name="barcode_scan"
                    label="Scan barcode or search products"
                    leadingIcon="bi-upc-scan"
                    autocomplete="off"
                    autofocus
                />

                <div class="category-filter" id="category-filter">
                    <button type="button" id="category-filter-toggle" class="btn btn-secondary category-filter-toggle" aria-expanded="false" aria-controls="category-filter-menu">
                        <i class="bi bi-list" aria-hidden="true"></i>
                        <span class="filter-button-label">Filters</span>
                        <span id="selected-category-label">All Categories</span>
                    </button>
                    <div class="category-filter-menu" id="category-filter-menu" role="radiogroup" aria-label="Filter products by category">
                        <button type="button" class="cat-pill active" data-category="" data-category-label="All Categories" role="radio" aria-checked="true">
                            <span>All Categories</span><i class="bi bi-check2" aria-hidden="true"></i>
                        </button>
                        @foreach($categories as $category)
                            <button type="button" class="cat-pill" data-category="{{ $category->id }}" data-category-label="{{ $category->name }}" role="radio" aria-checked="false">
                                <span>{{ $category->name }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- Vertical Product Cards Grid (no slider) --}}
            <div class="product-cards-grid" id="product-cards-container">
                <div style="grid-column: 1 / -1; text-align: center; color: #64748b; padding: 20px;">
                    Loading product catalog...
                </div>
            </div>
        </div>

        {{-- Active Cart --}}
        <div class="pos-cart table-container">
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th style="width: 110px; text-align: center;">Qty</th>
                            <th style="width: 95px; text-align: right;">Price</th>
                            <th style="width: 75px; text-align: right;">Tax %</th>
                            <th style="width: 100px; text-align: right;">Total</th>
                            <th style="width: 44px; text-align: center;"></th>
                        </tr>
                    </thead>
                    <tbody id="cart-rows">
                        <tr id="empty-cart-row">
                            <td colspan="6" style="text-align: center; color: var(--clr-muted); padding: 28px 16px;">
                                <i class="bi bi-cart3" style="font-size: 22px; display: block; margin-bottom: 6px;"></i>
                                Cart is empty. Click any product card or scan a barcode to add.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- Order Summary & Checkout Sidebar --}}
    <div class="pos-summary">
        <div>
            <h2 class="section-title" style="margin-bottom: 12px; border-bottom: 1px solid var(--clr-header-tint); padding-bottom: 8px; font-size: 16px;">
                Order Summary
            </h2>

            <div style="margin-bottom: 10px;">
                <x-input type="select" id="register-select" name="register_id" label="Till / Register">
                    @foreach($registers as $reg)
                        <option value="{{ $reg->id }}" {{ $openShift->register_id == $reg->id ? 'selected' : '' }}>{{ $reg->name }} ({{ $reg->code }})</option>
                    @endforeach
                </x-input>
            </div>

            @if($tables->isNotEmpty())
            <div style="margin-bottom: 12px;">
                <x-input type="select" id="table-select" name="dining_table_id" label="Dining Table (Dine-in)">
                    <option value="">Takeaway / Walk-in / Bar Counter</option>
                    @foreach($tables as $tbl)
                        <option value="{{ $tbl->id }}" @selected(request('table_id') == $tbl->id)>
                            {{ $tbl->name }} ({{ $tbl->zone }} &bull; {{ $tbl->status }})
                        </option>
                    @endforeach
                </x-input>
            </div>
            @endif

            <div class="totals-line">
                <span class="muted">Subtotal (Excl. Tax):</span>
                <strong id="summary-subtotal">KES 0.00</strong>
            </div>
            <div class="totals-line">
                <span class="muted">Tax (VAT 16%):</span>
                <strong id="summary-tax">KES 0.00</strong>
            </div>
            <div class="totals-line">
                <span class="muted">Discount:</span>
                <span id="summary-discount" class="muted">KES 0.00</span>
            </div>
            <div class="totals-line totals-grand">
                <span>Grand Total:</span>
                <span id="summary-grand">KES 0.00</span>
            </div>
        </div>

        <div style="display: flex; flex-direction: column; gap: 8px; margin-top: 12px;">
            <button type="button" id="pay-btn" class="btn btn-primary" style="height: 44px; font-size: 15px;" disabled>
                <i class="bi bi-wallet2"></i>
                <span>Complete Payment</span>
            </button>
            <button type="button" id="clear-btn" class="btn btn-outline btn-sm">
                <i class="bi bi-x-circle"></i> Clear Cart
            </button>
        </div>
    </div>
</div>

{{-- Payment Modal --}}
<div id="payment-modal" class="modal-overlay" aria-hidden="true">
    <div class="modal-box" role="dialog" aria-modal="true" aria-label="Complete payment" tabindex="-1">
        <h2 style="font-size: 18px; margin-bottom: 14px; color: var(--clr-text);">Complete Sale Payment</h2>

        <div style="background: transparent; padding: 12px; border-radius: var(--radius-md); margin-bottom: 16px; text-align: center; box-shadow: var(--shadow-sm);">
            <span class="muted" style="font-size: 12.5px;">Total Amount Due</span>
            <div id="modal-due" style="font-size: 24px; font-weight: 700; color: var(--clr-green); margin-top: 4px;">KES 0.00</div>
        </div>

        <div style="display: flex; flex-direction: column; gap: 12px; margin-bottom: 18px;">
            <x-input type="select" id="payment-method" name="payment_method" label="Payment Method">
                <option value="cash">Cash Tendered</option>
                <option value="mpesa">M-Pesa (STK Push / Till)</option>
                <option value="card">Credit / Debit Card</option>
            </x-input>

            <x-input type="number" step="0.01" id="tender-amount" name="amount" label="Tendered Amount (KES)" value="" />

            {{-- M-Pesa STK Push Box --}}
            <div id="mpesa-stk-box" style="display: none; background: transparent; box-shadow: var(--shadow-sm); border-radius: 10px; padding: 12px; flex-direction: column; gap: 10px;">
                <div style="display: flex; gap: 8px; align-items: center;">
                    <div style="flex: 1;">
                        <x-input type="tel" id="mpesa-phone" name="mpesa_phone" label="Customer M-Pesa Phone (e.g. 0712345678)" />
                    </div>
                    <button type="button" id="send-stk-btn" class="btn btn-primary" style="height: 40px; flex-shrink: 0;">
                        <i class="bi bi-phone"></i> Send STK Push
                    </button>
                </div>
                <div style="font-size: 12px; color: #92400e;">If a previous attempt timed out, its prompt may still be live. Ask the customer to check M-Pesa status and enter their PIN only once before retrying.</div>
                <div id="stk-status" style="display: none; font-size: 12px; padding: 8px 10px; border-radius: 8px;"></div>
            </div>

            <div id="ref-field" style="display: none;">
                <x-input type="text" id="payment-ref" name="reference" label="M-Pesa Receipt / Checkout Ref" placeholder="e.g. QDF8912KLM" />
            </div>

            <div class="totals-line" id="change-line" style="display: flex; padding: 10px 14px; background: transparent; border-radius: var(--radius-md); box-shadow: var(--shadow-sm);">
                <span class="muted">Change Due:</span>
                <strong id="modal-change" class="text-blue" style="font-size: 16px;">KES 0.00</strong>
            </div>
        </div>

        <div style="display: flex; gap: 10px; justify-content: flex-end;">
            <button type="button" id="cancel-pay-btn" class="btn btn-secondary">Cancel</button>
            <button type="button" id="submit-sale-btn" class="btn btn-primary">
                <i class="bi bi-printer"></i>
                <span>Finish &amp; Print Receipt</span>
            </button>
        </div>
    </div>
</div>
@endif
@endsection

@push('scripts')
@if($mode === 'retail')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    const shiftId = {{ $openShift->id }};
    const shopId = {{ $openShift->shop_id }};
    let cart = [];
    let activeCategoryId = '';
    let searchQuery = '';
    const catalogProducts = new Map();
    let mpesaIdempotencyKey = null;
    let mpesaPolling = false;

    const barcodeInput = document.getElementById('barcode-scan-input');
    const searchInput = barcodeInput;
    const categoryFilter = document.getElementById('category-filter');
    const categoryFilterToggle = document.getElementById('category-filter-toggle');
    const selectedCategoryLabel = document.getElementById('selected-category-label');
    const cardsContainer = document.getElementById('product-cards-container');
    const cartRows = document.getElementById('cart-rows');
    const payBtn = document.getElementById('pay-btn');
    const clearBtn = document.getElementById('clear-btn');
    const tableSelect = document.getElementById('table-select');
    const modal = document.getElementById('payment-modal');
    const modalDue = document.getElementById('modal-due');
    const tenderAmount = document.getElementById('tender-amount');
    const paymentMethod = document.getElementById('payment-method');
    const refField = document.getElementById('ref-field');
    const mpesaStkBox = document.getElementById('mpesa-stk-box');
    const mpesaPhone = document.getElementById('mpesa-phone');
    const sendStkBtn = document.getElementById('send-stk-btn');
    const stkStatus = document.getElementById('stk-status');
    const modalChange = document.getElementById('modal-change');
    const cancelPayBtn = document.getElementById('cancel-pay-btn');
    const submitSaleBtn = document.getElementById('submit-sale-btn');

    function escapeHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, s => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[s]));
    }

    async function fetchCatalog() {
        try {
            const params = new URLSearchParams();
            params.append('shop_id', shopId);
            if (activeCategoryId) params.append('category_id', activeCategoryId);
            if (searchQuery) params.append('q', searchQuery);

            const res = await fetch(`{{ route('tenant.products.lookup') }}?${params.toString()}`);
            const data = await res.json();

            if (data.found && data.products && data.products.length > 0) {
                renderProductCards(data.products);
            } else {
                cardsContainer.innerHTML = `
                    <div style="grid-column: 1 / -1; text-align: center; color: #94a3b8; padding: 24px;">
                        No products found${searchQuery ? ' matching "' + escapeHtml(searchQuery) + '"' : ''}.
                    </div>
                `;
            }
        } catch (e) {
            cardsContainer.innerHTML = '<div style="grid-column: 1 / -1; color: #dc2626; text-align: center;">Failed to load catalog.</div>';
        }
    }

    function renderProductCards(products) {
        catalogProducts.clear();
        cardsContainer.innerHTML = products.map(p => {
            catalogProducts.set(String(p.id), p);
            const thumb = p.image_url
                ? `<img src="${escapeHtml(p.image_url)}" alt="${escapeHtml(p.name)}" loading="lazy">`
                : `<i class="bi bi-box-seam" style="font-size: 24px; color: #94a3b8;"></i>`;
            const stockLabel = p.track_stock
                ? `${Number(p.available_quantity || 0).toLocaleString(undefined, { maximumFractionDigits: 3 })} ${escapeHtml(p.unit_of_measure || 'units')} available`
                : 'Stock not tracked';
            return `
                <button type="button" class="product-card-btn" title="${escapeHtml(p.name)}" data-product-id="${Number(p.id)}">
                    <div class="product-card-thumb">${thumb}</div>
                    <div class="product-card-body">
                        <div class="product-card-name">${escapeHtml(p.name)}</div>
                        <span class="product-card-cat">${escapeHtml(p.category_name)}</span>
                    </div>
                    <span class="product-card-stock">${stockLabel}</span>
                    <div class="product-card-price">KES ${parseFloat(p.selling_price).toFixed(2)}</div>
                </button>
            `;
        }).join('');
        cardsContainer.querySelectorAll('[data-product-id]').forEach(card => {
            card.addEventListener('click', () => {
                const product = catalogProducts.get(card.dataset.productId);
                if (product) addToCart(product);
            });
        });
    }

    async function lookupBarcode(code) {
        if (!code.trim()) return;
        try {
            const res = await fetch(`{{ route('tenant.products.lookup') }}?barcode=${encodeURIComponent(code.trim())}&shop_id=${shopId}`);
            const data = await res.json();
            const matchedBarcode = String(data.product?.barcode ?? '').trim() === code.trim();
            const matchedSku = String(data.product?.sku ?? '').trim().toLowerCase() === code.trim().toLowerCase();
            if (data.found && (matchedBarcode || matchedSku)) {
                addToCart(data.product);
                barcodeInput.value = '';
                searchQuery = '';
                barcodeInput.dispatchEvent(new Event('input', { bubbles: true }));
                fetchCatalog();
                barcodeInput.focus();
            }
        } catch (e) {
            alert('Barcode lookup failed.');
        }
    }

    function addToCart(product) {
        if (product.track_stock && Number(product.available_quantity || 0) <= 0) {
            alert('This product is out of stock.');
            fetchCatalog();
            return;
        }
        mpesaIdempotencyKey = null;
        const prescriptionId = product.requires_prescription ? prompt('Enter the active prescription ID for ' + product.name + ':') : null;
        if (product.requires_prescription && !prescriptionId) return;
        const pharmacistUserId = product.is_controlled_substance ? prompt('Enter the verifying pharmacist user ID:') : null;
        if (product.is_controlled_substance && !pharmacistUserId) return;
        const existing = cart.find(i => i.id === product.id);
        if (existing) {
            if (existing.track_stock && existing.qty + 1 > existing.available_quantity) {
                alert(`Only ${existing.available_quantity} ${existing.unit_of_measure} available for ${existing.name}.`);
                return;
            }
            existing.qty += 1;
        } else {
            cart.push({
                id: product.id,
                name: product.name,
                sku: product.sku,
                price: parseFloat(product.selling_price),
                tax_rate: String(product.tax_rate || '0'),
                tax_type: product.tax_type || 'none',
                track_stock: Boolean(product.track_stock),
                available_quantity: product.track_stock ? Number(product.available_quantity) : null,
                unit_of_measure: product.unit_of_measure || 'units',
                prescription_id: prescriptionId ? parseInt(prescriptionId, 10) : null,
                pharmacist_user_id: pharmacistUserId ? parseInt(pharmacistUserId, 10) : null,
                qty: 1
            });
        }
        renderCart();
    }
    window.addToCart = addToCart;

    window.updateQty = function(id, delta) {
        mpesaIdempotencyKey = null;
        const item = cart.find(i => i.id === id);
        if (!item) return;
        if (delta > 0 && item.track_stock && item.qty + delta > item.available_quantity) {
            alert(`Only ${item.available_quantity} ${item.unit_of_measure} available for ${item.name}.`);
            return;
        }
        item.qty += delta;
        if (item.qty <= 0) cart = cart.filter(i => i.id !== id);
        renderCart();
    };

    window.setQty = function(id, value) {
        const item = cart.find(i => i.id === id);
        if (!item) return;
        const quantity = Number(value);
        if (!Number.isFinite(quantity) || quantity < 0.001) {
            alert('Quantity must be at least 0.001.');
            renderCart();
            return;
        }
        if (item.track_stock && quantity > item.available_quantity) {
            alert(`Only ${item.available_quantity} ${item.unit_of_measure} available for ${item.name}.`);
            renderCart();
            return;
        }
        mpesaIdempotencyKey = null;
        item.qty = Math.round(quantity * 10000) / 10000;
        renderCart();
    };

    window.removeItem = function(id) {
        mpesaIdempotencyKey = null;
        cart = cart.filter(i => i.id !== id);
        renderCart();
    };

    function decimalToScaled(value, scale) {
        const text = String(value ?? '0').trim();
        const match = text.match(/^(-?)(\d+)(?:\.(\d+))?$/);
        if (!match) return 0n;
        const factor = 10n ** BigInt(scale);
        const fraction = (match[3] || '').padEnd(scale, '0').slice(0, scale);
        const scaled = BigInt(match[2]) * factor + BigInt(fraction || '0');
        return match[1] ? -scaled : scaled;
    }

    function calculateTotals() {
        let taxCents = 0n;
        let grandCents = 0n;
        cart.forEach(item => {
            const priceAtScale4 = decimalToScaled(item.price, 4);
            const quantityAtScale4 = decimalToScaled(item.qty, 4);
            const discountCents = decimalToScaled(item.discount || '0', 2);
            // Match SaleService: multiply at scale 4, then truncate the line subtotal to cents.
            const lineSubCents = (priceAtScale4 * quantityAtScale4 / 1000000n) - discountCents;
            const rateAtScale4 = decimalToScaled(item.tax_rate, 2);
            let lineTaxCents = 0n;
            let lineTotalCents = lineSubCents;

            if (rateAtScale4 > 0n && item.tax_type === 'exclusive') {
                lineTaxCents = lineSubCents * rateAtScale4 / 10000n;
                lineTotalCents += lineTaxCents;
            } else if (rateAtScale4 > 0n && item.tax_type === 'inclusive') {
                const divisorAtScale4 = 10000n + rateAtScale4;
                const netCents = lineSubCents * 10000n / divisorAtScale4;
                lineTaxCents = lineSubCents - netCents;
            }

            taxCents += lineTaxCents;
            grandCents += lineTotalCents;
        });

        const subtotalCents = grandCents - taxCents;
        return {
            subtotal: Number(subtotalCents) / 100,
            tax: Number(taxCents) / 100,
            grand: Number(grandCents) / 100
        };
    }

    function renderCart() {
        if (cart.length === 0) {
            cartRows.innerHTML = `
                <tr id="empty-cart-row">
                    <td colspan="6" style="text-align: center; color: var(--clr-muted); padding: 28px 16px;">
                        <i class="bi bi-cart3" style="font-size: 22px; display: block; margin-bottom: 6px;"></i>
                        Cart is empty. Click any product card or scan a barcode to add.
                    </td>
                </tr>
            `;
            payBtn.disabled = true;
            document.getElementById('summary-subtotal').textContent = 'KES 0.00';
            document.getElementById('summary-tax').textContent = 'KES 0.00';
            document.getElementById('summary-grand').textContent = 'KES 0.00';
            return;
        }

        payBtn.disabled = false;
        cartRows.innerHTML = cart.map(item => `
            <tr>
                <td title="${escapeHtml(item.name)}"><strong>${escapeHtml(item.name)}</strong><br><small class="muted">${escapeHtml(item.sku)}</small>${item.track_stock ? `<br><small class="muted">${Number(item.available_quantity).toLocaleString(undefined, { maximumFractionDigits: 3 })} ${escapeHtml(item.unit_of_measure)} available</small>` : ''}</td>
                <td style="text-align: center;">
                    <button type="button" class="qty-btn" onclick="updateQty(${item.id}, -1)">-</button>
                    <input class="qty-input" type="number" min="0.001" step="0.001" value="${item.qty}" onchange="setQty(${item.id}, this.value)" aria-label="Quantity for ${escapeHtml(item.name)}" ${item.track_stock ? `max="${item.available_quantity}"` : ''}>
                    <button type="button" class="qty-btn" onclick="updateQty(${item.id}, 1)" ${item.track_stock && item.qty >= item.available_quantity ? 'disabled title="Maximum available quantity reached"' : ''}>+</button>
                </td>
                <td style="text-align: right;">${Number(item.price).toFixed(2)}</td>
                <td style="text-align: right;">${Number(item.tax_rate).toFixed(1)}%</td>
                <td style="text-align: right; font-weight: 600;" class="text-green">${(item.price * item.qty).toFixed(2)}</td>
                <td style="text-align: center;">
                    <button type="button" class="btn-ghost danger" onclick="removeItem(${item.id})" aria-label="Remove item">
                        <i class="bi bi-trash"></i>
                    </button>
                </td>
            </tr>
        `).join('');

        const totals = calculateTotals();
        document.getElementById('summary-subtotal').textContent = `KES ${totals.subtotal.toFixed(2)}`;
        document.getElementById('summary-tax').textContent = `KES ${totals.tax.toFixed(2)}`;
        document.getElementById('summary-grand').textContent = `KES ${totals.grand.toFixed(2)}`;
    }

    function buildMpesaCheckoutPayload(phone) {
        return {
            shift_id: shiftId,
            shop_id: shopId,
            register_id: parseInt(document.getElementById('register-select').value, 10),
            dining_table_id: tableSelect?.value ? parseInt(tableSelect.value, 10) : null,
            items: cart.map(item => ({
                product_id: item.id,
                quantity: item.qty,
                batch_id: item.batch_id ?? null,
                prescription_id: item.prescription_id,
                pharmacist_user_id: item.pharmacist_user_id,
                discount: item.discount || 0
            })),
            phone_number: phone
        };
    }

    async function watchMpesaSale(transactionId) {
        if (mpesaPolling) return;
        mpesaPolling = true;
        const statusUrl = @json(route('tenant.pos.mpesa.status', ['transaction' => '__TRANSACTION__']));
        const startedAt = Date.now();
        try {
            while (Date.now() - startedAt < 11 * 60 * 1000) {
                await new Promise(resolve => setTimeout(resolve, 2000));
                const response = await fetch(statusUrl.replace('__TRANSACTION__', String(transactionId)), {
                    headers: { 'Accept': 'application/json' }
                });
                if (!response.ok) continue;
                const result = await response.json();
                if (result.sale_status === 'completed' && result.receipt_url) {
                    window.location.href = result.receipt_url;
                    return;
                }
                if (['failed', 'timed_out'].includes(result.transaction_status)) {
                    stkStatus.style.background = '#92400e';
                    stkStatus.style.color = '#ffffff';
                    stkStatus.textContent = result.transaction_status === 'timed_out'
                        ? 'No confirmation arrived. Check M-Pesa before retrying; this checkout remains open.'
                        : 'M-Pesa did not complete this payment. You can retry this checkout.';
                    sendStkBtn.disabled = false;
                    return;
                }
            }
            stkStatus.textContent = 'Still waiting for Safaricom confirmation. Check M-Pesa status before retrying.';
            sendStkBtn.disabled = false;
        } finally {
            mpesaPolling = false;
        }
    }

    searchInput.addEventListener('ui:search', function (event) {
        searchQuery = String(event.detail?.value ?? '').trim();
        fetchCatalog();
    });

    barcodeInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            if (barcodeInput.value.trim()) lookupBarcode(barcodeInput.value);
        }
    });

    document.querySelectorAll('.cat-pill').forEach(btn => {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.cat-pill').forEach(b => {
                b.classList.remove('active');
                b.setAttribute('aria-checked', 'false');
            });
            this.classList.add('active');
            this.setAttribute('aria-checked', 'true');
            activeCategoryId = this.getAttribute('data-category');
            selectedCategoryLabel.textContent = this.getAttribute('data-category-label');
            categoryFilter.classList.remove('is-open');
            categoryFilterToggle.setAttribute('aria-expanded', 'false');
            fetchCatalog();
        });
    });

    categoryFilterToggle.addEventListener('click', function () {
        const isOpen = categoryFilter.classList.toggle('is-open');
        categoryFilterToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });
    document.addEventListener('click', function (event) {
        if (!categoryFilter.contains(event.target)) {
            categoryFilter.classList.remove('is-open');
            categoryFilterToggle.setAttribute('aria-expanded', 'false');
        }
    });
    categoryFilter.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            categoryFilter.classList.remove('is-open');
            categoryFilterToggle.setAttribute('aria-expanded', 'false');
            categoryFilterToggle.focus();
        }
    });

    clearBtn.addEventListener('click', function () {
        window.BleMotion.confirm('Clear all items in the cart?').then(function (confirmed) {
            if (confirmed) { cart = []; mpesaIdempotencyKey = null; renderCart(); }
        });
    });

    payBtn.addEventListener('click', function () {
        const totals = calculateTotals();
        modalDue.textContent = `KES ${totals.grand.toFixed(2)}`;
        tenderAmount.value = totals.grand.toFixed(2);
        modalChange.textContent = 'KES 0.00';
        stkStatus.style.display = 'none';
        window.BleMotion.openModal(modal);
        tenderAmount.focus();
        tenderAmount.select();
    });

    cancelPayBtn.addEventListener('click', function () {
        window.BleMotion.closeModal(modal);
    });

    tenderAmount.addEventListener('input', function () {
        const totals = calculateTotals();
        const tendered = parseFloat(tenderAmount.value) || 0;
        modalChange.textContent = `KES ${Math.max(0, tendered - totals.grand).toFixed(2)}`;
    });

    paymentMethod.addEventListener('change', function () {
        const isMpesa = this.value === 'mpesa';
        const isCard = this.value === 'card';
        refField.style.display = (isMpesa || isCard) ? 'block' : 'none';
        mpesaStkBox.style.display = isMpesa ? 'flex' : 'none';
        submitSaleBtn.disabled = isMpesa;
    });

    sendStkBtn.addEventListener('click', async function () {
        const phone = mpesaPhone.value.trim();
        const totals = calculateTotals();
        if (!phone) {
            alert('Enter customer M-Pesa phone number.');
            return;
        }
        sendStkBtn.disabled = true;
        if (!mpesaIdempotencyKey) mpesaIdempotencyKey = crypto.randomUUID();
        stkStatus.style.display = 'block';
        stkStatus.style.background = '#f4f4f5';
        stkStatus.style.color = '#334155';
        stkStatus.textContent = 'Sending STK Push prompt to ' + phone + '...';

        try {
            const res = await fetch("{{ route('tenant.pos.mpesa.stk-push') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                    'Accept': 'application/json',
                    'Idempotency-Key': mpesaIdempotencyKey
                },
                body: JSON.stringify(buildMpesaCheckoutPayload(phone))
            });
            const data = await res.json();
            stkStatus.style.background = 'transparent';
            stkStatus.style.boxShadow = 'var(--shadow-sm)';
            stkStatus.style.color = data.success ? '#166534' : '#991b1b';
            stkStatus.textContent = data.customer_message || (data.success ? 'STK Push sent!' : 'STK Push failed.');
            if (data.success && data.transaction_id) {
                stkStatus.textContent = 'STK Push sent. Waiting for the customer to complete payment...';
                watchMpesaSale(data.transaction_id);
            } else {
                sendStkBtn.disabled = false;
            }
        } catch (e) {
            stkStatus.style.background = 'transparent';
            stkStatus.style.boxShadow = '0 4px 14px rgba(220, 38, 38, 0.14), 0 1px 3px rgba(15, 23, 42, 0.06)';
            stkStatus.style.color = '#991b1b';
            stkStatus.textContent = 'Network error sending STK Push.';
        } finally {
            if (!mpesaPolling) sendStkBtn.disabled = false;
        }
    });

    submitSaleBtn.addEventListener('click', async function () {
        const totals = calculateTotals();
        const tendered = parseFloat(tenderAmount.value) || 0;

        if (tendered < totals.grand && paymentMethod.value === 'cash') {
            alert('Tendered cash is less than the grand total amount.');
            return;
        }

        submitSaleBtn.disabled = true;
        submitSaleBtn.textContent = 'Processing...';

        const payload = {
            shift_id: shiftId,
            shop_id: shopId,
            register_id: parseInt(document.getElementById('register-select').value),
            dining_table_id: tableSelect ? (tableSelect.value ? parseInt(tableSelect.value) : null) : null,
            items: cart.map(i => ({
                product_id: i.id,
                quantity: i.qty,
                prescription_id: i.prescription_id,
                pharmacist_user_id: i.pharmacist_user_id
            })),
            payments: [{
                method: paymentMethod.value,
                amount: paymentMethod.value === 'cash' ? tendered : totals.grand,
                reference: document.getElementById('payment-ref')?.value || null
            }]
        };

        try {
            const res = await fetch("{{ route('tenant.pos.process') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                    'Accept': 'application/json',
                    'Idempotency-Key': crypto.randomUUID()
                },
                body: JSON.stringify(payload)
            });

            const data = await res.json();
            if (data.success) {
                window.location.href = `/tenant/pos/receipt/${data.sale_id}`;
            } else {
                alert('Sale failed: ' + (data.message || 'Unknown error'));
                submitSaleBtn.disabled = false;
                submitSaleBtn.innerHTML = '<i class="bi bi-printer"></i> <span>Finish &amp; Print Receipt</span>';
            }
        } catch (e) {
            alert('Sale processing failed.');
            submitSaleBtn.disabled = false;
            submitSaleBtn.innerHTML = '<i class="bi bi-printer"></i> <span>Finish &amp; Print Receipt</span>';
        }
    });

    fetchCatalog();
</script>
@endif
@endpush

@push('scripts')
@if($mode !== 'retail')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(function () {
    const startUrl = @json(route('tenant.pos.mpesa.module-stk-push'));
    const statusTemplate = @json(route('tenant.pos.mpesa.status', ['transaction' => '__TRANSACTION__']));
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    document.querySelectorAll('form[data-mpesa-purpose]').forEach(function (form) {
        const method = form.querySelector('[name="payment_method"], [name="method"]');
        const submitButton = form.querySelector('button[type="submit"], input[type="submit"]');
        if (!method || !submitButton) return;

        const panel = document.createElement('div');
        panel.hidden = true;
        panel.style.cssText = 'display:none; margin-top:12px; padding:14px; border-radius:8px; background:transparent; box-shadow: var(--shadow-sm);';
        panel.innerHTML = '<label style="display:block;font-weight:600;margin-bottom:6px">M-Pesa phone number</label><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><input type="tel" name="stk_phone" autocomplete="tel" placeholder="0712345678" style="flex:1;min-width:180px"/><button type="button" class="btn btn-primary">Send STK Push</button></div><p data-stk-status role="status" aria-live="polite" style="display:none;margin:8px 0 0;font-size:13px"></p>';
        form.appendChild(panel);

        const phoneInput = panel.querySelector('[name="stk_phone"]');
        const sendButton = panel.querySelector('button');
        const status = panel.querySelector('[data-stk-status]');
        let confirmedTransactionId = '';
        let active = false;

        function showStatus(message, color) {
            status.textContent = message;
            status.style.display = 'block';
            status.style.color = color || '#334155';
        }

        function syncPaymentControls() {
            const isMpesa = method.value === 'mpesa';
            panel.hidden = !isMpesa;
            panel.style.display = isMpesa ? 'block' : 'none';
            submitButton.disabled = isMpesa;
            submitButton.title = isMpesa ? 'Send and confirm the M-Pesa payment before issuing the receipt.' : '';
        }

        method.addEventListener('change', syncPaymentControls);
        syncPaymentControls();

        form.addEventListener('submit', function (event) {
            if (method.value !== 'mpesa' || confirmedTransactionId) return;
            event.preventDefault();
            showStatus('Use Send STK Push and wait for payment confirmation before issuing the receipt.', '#92400e');
        });

        async function waitForConfirmation(transactionId) {
            const statusUrl = statusTemplate.replace('__TRANSACTION__', encodeURIComponent(transactionId));
            const deadline = Date.now() + 5 * 60 * 1000;
            while (Date.now() < deadline) {
                await new Promise(resolve => setTimeout(resolve, 2000));
                const response = await fetch(statusUrl, { headers: { 'Accept': 'application/json' } });
                if (!response.ok) continue;
                const result = await response.json();
                if (result.transaction_status === 'confirmed') return true;
                if (['failed', 'timed_out'].includes(result.transaction_status)) {
                    showStatus('M-Pesa payment did not complete. You can send a new prompt.', '#991b1b');
                    return false;
                }
            }
            showStatus('Still waiting for Safaricom. Check the phone before retrying.', '#92400e');
            return false;
        }

        sendButton.addEventListener('click', async function () {
            if (active || !form.reportValidity()) return;
            const phone = phoneInput.value.trim();
            if (!phone) {
                phoneInput.focus();
                showStatus('Enter the phone that should receive the M-Pesa prompt.', '#991b1b');
                return;
            }

            const payload = Object.fromEntries(new FormData(form).entries());
            delete payload.stk_phone;
            delete payload.mpesa_transaction_id;
            active = true;
            sendButton.disabled = true;
            showStatus('Sending the STK prompt…');

            try {
                const response = await fetch(startUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                    body: JSON.stringify({ operation: form.dataset.mpesaPurpose, phone_number: phone, payload })
                });
                const result = await response.json();
                if (!response.ok || !result.success || !result.transaction_id) {
                    showStatus(result.message || result.customer_message || 'M-Pesa request could not be started.', '#991b1b');
                    return;
                }

                showStatus(`Prompt for KES ${result.amount} sent. Waiting for approval on the phone…`);
                if (!await waitForConfirmation(result.transaction_id)) return;

                confirmedTransactionId = String(result.transaction_id);
                let transactionInput = form.querySelector('[name="mpesa_transaction_id"]');
                if (!transactionInput) {
                    transactionInput = document.createElement('input');
                    transactionInput.type = 'hidden';
                    transactionInput.name = 'mpesa_transaction_id';
                    form.appendChild(transactionInput);
                }
                transactionInput.value = confirmedTransactionId;
                showStatus('Payment confirmed. Issuing the receipt…', '#166534');
                form.requestSubmit();
            } catch (error) {
                showStatus('Could not check M-Pesa status. Check the payment before retrying.', '#991b1b');
            } finally {
                active = false;
                if (!confirmedTransactionId) sendButton.disabled = false;
            }
        });
    });
})();
</script>
@endif
@endpush
