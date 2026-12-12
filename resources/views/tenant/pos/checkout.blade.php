@extends('tenant.layout')

@section('title', 'POS Checkout')
@section('body_class', in_array($mode ?? null, ['retail', 'salon'], true) ? 'pos-terminal-layout' : '')

@push('styles')
<style>
    body.pos-terminal-layout { overflow: hidden; background: #f1f2f6; }
    body.pos-terminal-layout .sidebar, body.pos-terminal-layout .top-bar { display: none; }
    body.pos-terminal-layout .main-content, body.pos-terminal-layout .page-body { height: 100dvh; min-height: 0; overflow: hidden; }
    body.pos-terminal-layout .page-body { padding: 0; }
    body.pos-terminal-layout .page-body > .pos-mode-switcher { display: none; }
    .pos-grid {
        display: grid;
        grid-template-columns: 56px minmax(0, 1fr) minmax(310px, 355px);
        gap: 0;
        height: 100%;
        min-height: 0;
        background: #fff;
        overflow: hidden;
    }
    .pos-rail { display:flex; flex-direction:column; align-items:center; gap:9px; padding:12px 7px; border-right:1px solid #e8eaf0; background:#fff; }
    .pos-rail a { display:grid; width:38px; height:38px; place-items:center; border-radius:10px; color:#7c8493; font-size:17px; text-decoration:none; }
    .pos-rail a:hover, .pos-rail a.active { color:#fff; background:#3b82f6; }
    .pos-rail .spacer { flex:1; }
    .pos-main {
        display: grid;
        grid-template-rows: auto minmax(0, 1fr);
        gap: 0;
        height: 100%;
        min-height: 0;
        min-width: 0;
        overflow: hidden;
    }
    .catalog-panel {
        background: #f6f7fa;
        padding: 10px 16px 14px;
        display: flex;
        flex-direction: column;
        gap: 10px;
        min-height: 0;
        overflow: visible;
        position: relative;
    }
    .catalog-panel:has(.is-open) {
        z-index: 100 !important;
    }
    .pos-search-row {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(170px, 220px);
        gap: 8px;
        align-items: center;
        flex: 0 0 auto;
    }
    .catalog-panel .ui-field { margin-bottom: 0; }
    .catalog-panel .ui-meta-row { min-height: 0; margin-top: 0; }
    .scanner-feedback {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 8px 12px;
        border-radius: 10px;
        font-size: 12.5px;
        font-weight: 500;
        line-height: 1.35;
        border: 1px solid #cbd5e1;
        background: #f8fafc;
        color: #1e293b;
        flex: 0 0 auto;
    }
    .scanner-feedback[hidden] { display: none; }
    .scanner-feedback.is-success { border-color: #bbf7d0; background: #f0fdf4; color: #166534; }
    .scanner-feedback.is-warning { border-color: #fde68a; background: #fffbeb; color: #92400e; }
    .scanner-feedback.is-error { border-color: #fecaca; background: #fef2f2; color: #991b1b; }
    .category-select-wrap { position:relative; min-width:0; }
    .category-select-wrap > i { position:absolute; left:12px; top:50%; transform:translateY(-50%); color:#788292; pointer-events:none; }
    .category-select-wrap::after { content:""; position:absolute; right:14px; top:50%; width:7px; height:7px; border-right:1.5px solid #778191; border-bottom:1.5px solid #778191; transform:translateY(-70%) rotate(45deg); pointer-events:none; }
    .category-select { width:100%; height:42px; padding:0 34px 0 36px; appearance:none; border:1px solid #e1e5ec; border-radius:999px; background:#fff; color:#344054; font:inherit; font-size:13px; cursor:pointer; }
    .category-select:focus-visible { outline:3px solid rgba(59,130,246,.25); border-color:#3b82f6; }
    .product-cards-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(175px, 1fr));
        grid-auto-rows: max-content;
        gap: 14px;
        overflow-y: auto;
        overflow-x: hidden;
        padding: 2px 8px 8px 0;
        flex: 1 1 auto;
        min-height: 0;
        align-content: start;
        scrollbar-width: thin;
        scrollbar-color: var(--clr-border) var(--clr-grey-tint);
    }
    .product-card {
        display:flex;
        flex-direction:column;
        min-height:315px;
        height:max-content;
        overflow:hidden;
        border: 1px solid #e9ebf0;
        border-radius: 14px;
        background: #fff;
        box-shadow: 0 2px 8px rgba(15,23,42,.05);
        transition: box-shadow var(--dur-fast), transform var(--dur-fast);
    }
    .product-card-add {
        border:0;
        border-radius:0;
        padding:0 0 8px;
        background:transparent;
        cursor:pointer;
        text-align:left;
        display:flex;
        flex:1 1 auto;
        flex-direction:column;
        justify-content:flex-start;
        gap:6px;
        min-width:0;
        width:100%;
        box-sizing:border-box;
        overflow:visible;
    }
    .product-card:hover {
        box-shadow: var(--shadow-md);
        transform: translateY(-1px);
    }
    .product-card-add:focus-visible, .product-quick-btn:focus-visible { outline:3px solid rgba(59,130,246,.35); outline-offset:-3px; }
    .product-quick-controls { display:flex; align-items:center; justify-content:space-between; gap:8px; margin:0 12px 12px; height:34px; }
    .product-quick-btn { width:32px; height:32px; border:0; border-radius:50%; background:#f0f2f6; color:#202938; font-size:20px; line-height:1; cursor:pointer; }
    .product-quick-btn.plus { background:#3b82f6; color:#fff; }
    .product-quick-btn:disabled { opacity:.4; cursor:not-allowed; }
    .product-quick-count { min-width:24px; color:#202938; text-align:center; font-size:14px; font-weight:600; }
    .product-card-thumb {
        width: 100%;
        height: 160px;
        min-height: 160px;
        flex: 0 0 160px;
        aspect-ratio: 4 / 3;
        border-radius: 13px 13px 0 0;
        background: #eef1f5;
        overflow: hidden;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        padding: 0;
    }
    .product-card-thumb img {
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
    }
    .product-card-body {
        min-width: 0;
        width: 100%;
        flex: 1 0 auto;
    }
    .product-card-name {
        font-size: 14px;
        font-weight: 600;
        color: #0f172a;
        line-height: 1.2;
        white-space: normal;
        overflow-wrap: anywhere;
    }
    .product-card-cat {
        font-size: 11px;
        color: #64748b;
        white-space: normal;
        overflow-wrap: anywhere;
        display: block;
        margin: 3px 0 0;
        line-height: 1.2;
    }
    .product-card-price {
        font-weight: 700;
        color: #2563eb;
        font-size: 12px;
        line-height: 1.2;
        white-space: normal;
        overflow-wrap: anywhere;
    }
    .product-card-stock {
        display: block;
        color: #818894;
        font-size: 11px;
        font-weight: 500;
        line-height: 1.25;
        white-space: normal;
    }
    .product-card-stock.unavailable { color: #b94d00; }
    .product-card-body, .product-card-stock, .product-card-price { margin-left:12px; margin-right:12px; width:auto; }
    .pos-cart {
        min-height: 0;
        overflow-y: auto;
        overflow-x: hidden;
        background: #fff;
        border-left: 1px solid #e8eaf0;
    }
    .pos-summary {
        background: #fff;
        padding: 20px 16px 14px;
        display: flex;
        flex-direction: column;
        justify-content: flex-start;
        min-height: 0;
        height: 100%;
        overflow-y: auto;
        overscroll-behavior: contain;
        position: relative;
    }
    .pos-summary:has(.is-open) { z-index: 100 !important; }
    .totals-line { display: flex; justify-content: space-between; padding: 5px 0; font-size: 13.5px; }
    .totals-grand { font-size: 16px; font-weight: 700; color: #202938; border-top: 1px dashed #d9dde5; padding-top: 10px; margin-top: 8px; }
    .pos-summary > div:first-child { display:block; flex:0 0 auto; min-height:0; overflow:visible; }
    .pos-order-items { flex:0 0 auto; min-height:0; max-height:none; overflow:visible; margin:10px -4px 14px; }
    .pos-order-item { display:grid; grid-template-columns:54px minmax(0,1fr) auto; gap:10px; align-items:center; padding:8px 4px; border-bottom:1px solid #eff1f4; }
    .pos-order-thumb { width:54px; height:54px; display:grid; place-items:center; overflow:hidden; border-radius:10px; background:#f0f2f6; color:#9aa1ad; }
    .pos-order-thumb img { width:100%; height:100%; object-fit:cover; }
    .pos-order-name { white-space:normal; overflow-wrap:anywhere; font-size:13px; line-height:1.3; font-weight:600; color:#202938; }
    .pos-order-note { margin-top:3px; font-size:11px; color:#8a909c; }
    .pos-order-price { align-self:end; font-size:13px; font-weight:700; color:#2563eb; white-space:normal; overflow-wrap:anywhere; text-align:right; }
    .pos-order-controls { display:flex; align-items:center; gap:5px; margin-top:5px; }
    .pos-order-controls .qty-input { width:38px; min-height:24px; height:24px; border:0; padding:1px; font-size:12px; }
    .pos-order-controls .qty-btn { width:24px; height:24px; border-radius:50%; background:#f1f3f7; box-shadow:none; }
    .pos-order-controls .qty-btn.plus { color:#fff; background:#3b82f6; }
    .pos-order-controls .remove-item { border:0; padding:2px 4px; color:#8a909c; background:transparent; cursor:pointer; }
    .pos-summary-actions { position:sticky; bottom:0; z-index:2; flex:0 0 auto; margin:12px -16px -14px; padding:12px 16px calc(24px + env(safe-area-inset-bottom)); background:#fff; box-shadow:0 -6px 16px rgba(15,23,42,.06); }
    .pos-summary-actions #pay-btn { flex:0 0 44px; }
    .pos-summary-actions #clear-btn { flex:0 0 40px; min-height:40px; }
    .held-order-actions { display:grid; grid-template-columns:1fr 1fr; gap:8px; margin:0 0 12px; }
    .held-order-actions button { min-height:36px; padding:6px 8px; font-size:12px; }
    .held-order-feedback { min-height:0; margin:-4px 0 8px; color:#526174; font-size:12px; }
    .held-orders-panel { margin:0 0 12px; padding:12px; border:1px solid #dfe4ec; border-radius:10px; background:#fff; box-shadow:0 8px 20px rgba(15,23,42,.08); }
    .held-orders-panel[hidden] { display:none; }
    .held-orders-panel-title { display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:10px; }
    .held-orders-list { display:grid; gap:8px; max-height:min(60vh,520px); overflow:auto; }
    .held-order-row { display:flex; justify-content:space-between; align-items:center; gap:12px; padding:12px; border:1px solid #e5e9f0; border-radius:10px; }
    .held-order-select { flex:1; min-width:0; padding:0; border:0; background:transparent; text-align:left; cursor:pointer; }
    .held-order-select:disabled { opacity:.6; cursor:wait; }
    .held-order-row strong { display:block; color:#172033; }
    .held-order-row small { display:block; margin-top:3px; color:#738094; line-height:1.4; }
    .qty-btn { width: 28px; height: 28px; border: none; background: transparent; box-shadow: var(--shadow-sm); border-radius: var(--radius-sm, 6px); cursor: pointer; font-weight: 600; display: inline-flex; align-items: center; justify-content: center; }
    .qty-btn:hover { background: transparent; box-shadow: var(--shadow-md); }
    .qty-input { width: 72px; min-height: 32px; padding: 4px 6px; border: 1px solid var(--clr-border, #d4d4d8); border-radius: var(--radius-sm, 6px); background: var(--clr-surface, #fff); color: var(--clr-text, #0f172a); text-align: center; font: inherit; }
    .pos-main-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; flex-shrink: 0; padding: 10px 16px; border-bottom: 1px solid #eceef2; background: #fff; min-width: 0; }
    .pos-main-header-actions { display: flex; gap: 8px; flex-wrap: wrap; }
    .modal-overlay { display: none; position: fixed; inset: 0; z-index: 999; align-items: center; justify-content: center; }
    .modal-box { background: var(--clr-surface, #fff); border-radius: var(--radius-card, 12px); padding: 24px; width: 100%; max-width: 480px; box-shadow: var(--shadow-lg); }

    @media (max-width: 1024px) {
        .pos-grid { grid-template-columns: 52px minmax(0, 1fr) minmax(270px, 315px); }
        .product-cards-grid { grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; }
    }
    @media (max-width: 900px) {
        .pos-grid { grid-template-columns: 52px minmax(0, 1fr); grid-template-rows: minmax(0, 1fr) auto; height: 100dvh; min-height: 0; overflow: hidden; }
        .pos-rail { grid-row: 1 / span 2; }
        .pos-main { grid-row: 1; height: 100%; min-height: 0; overflow: hidden; grid-template-rows: auto minmax(0, 1fr); }
        .catalog-panel { min-height: 0; }
        .product-cards-grid { min-height: 0; }
        .pos-summary { grid-column: 2; grid-row: 2; height: auto; min-height: 200px; max-height: 42dvh; overflow-y: auto; border-left: 0; border-top: 1px solid #e8eaf0; }
    }
    @media (max-width: 900px) and (max-height: 700px) {
        body.pos-terminal-layout { overflow-y: auto; overflow-x: hidden; }
        body.pos-terminal-layout .main-content, body.pos-terminal-layout .page-body { height: auto; min-height: 100dvh; overflow: visible; }
        .pos-grid { height: auto; min-height: 100dvh; overflow: visible; grid-template-rows: auto auto; }
        .pos-main { height: auto; overflow: visible; }
        .product-cards-grid { max-height: 55dvh; }
        .pos-summary { max-height: none; overflow: visible; }
        .pos-summary-actions { position: static; margin: 12px 0 0; padding: 12px 0 0; box-shadow: none; }
    }
    @media (max-width: 767px) {
        body.pos-terminal-layout { overflow-y: auto; overflow-x: hidden; }
        body.pos-terminal-layout .main-content, body.pos-terminal-layout .page-body { height: auto; min-height: 100dvh; overflow: visible; }
        .pos-grid { display: flex; flex-direction: column; height: auto; min-height: 100dvh; overflow: visible; }
        .pos-rail { flex-direction: row; width: 100%; height: auto; justify-content: flex-start; overflow-x: auto; padding: 8px 10px; gap: 8px; border-right: 0; border-bottom: 1px solid #e8eaf0; position: sticky; top: 0; z-index: 30; flex-shrink: 0; }
        .pos-rail a { flex-shrink: 0; }
        .pos-rail .spacer { display: none; }
        .pos-main { display: flex; flex-direction: column; height: auto; min-height: 0; overflow: visible; flex: 0 0 auto; }
        .pos-main-header { padding: 10px 12px; }
        .catalog-panel { padding: 10px 12px 12px; min-height: 0; flex: 0 0 auto; }
        .pos-search-row { grid-template-columns: minmax(0, 1fr); }
        .product-cards-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; max-height: 56dvh; min-height: 180px; overflow-y: auto; padding: 2px 2px 8px; }
        .product-card-thumb { height: 112px; min-height: 112px; flex-basis: 112px; }
        .product-card { min-height: 255px; }
        .product-card-body, .product-card-stock, .product-card-price { margin-left: 8px; margin-right: 8px; }
        .product-quick-controls { margin: 0 8px 10px; }
        .pos-summary { width: 100%; height: auto; min-height: 0; max-height: none; overflow: visible; border-left: 0; border-top: 2px solid #e2e8f0; padding: 14px 12px 18px; }
        .pos-summary-actions { position: static; margin: 12px 0 0; padding: 12px 0 0; box-shadow: none; border-top: 1px solid #eceef2; }
    }
</style>
@endpush

@section('content')
{{-- POS Terminal Mode Switcher Toolbar --}}
<div class="pos-mode-switcher" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; gap: 8px; flex-wrap: wrap;">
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
    <nav class="pos-rail" aria-label="Point of sale navigation">
        <a href="{{ route('tenant.dashboard') }}" aria-label="Dashboard" title="Dashboard"><i class="bi bi-grid-1x2-fill"></i></a>
        @foreach($availableModes as $mKey => $mConfig)
            <a href="{{ route('tenant.pos.checkout', ['mode' => $mKey]) }}" class="{{ $mode === $mKey ? 'active' : '' }}" aria-label="{{ $mConfig['label'] }}" title="{{ $mConfig['label'] }}"><i class="bi {{ $mConfig['icon'] }}"></i></a>
        @endforeach
        @if(Route::has('tenant.tables.index'))<a href="{{ route('tenant.tables.index') }}" aria-label="Tables" title="Tables"><i class="bi bi-grid-3x3"></i></a>@endif
        @if(Route::has('tenant.pos.sales'))<a href="{{ route('tenant.pos.sales') }}" aria-label="Sales history" title="Sales history"><i class="bi bi-receipt"></i></a>@endif
        <a href="{{ route('tenant.shifts.show', $openShift) }}" aria-label="Cashier shift" title="Cashier shift"><i class="bi bi-clock-history"></i></a>
        <span class="spacer"></span>
        <a href="{{ route('tenant.dashboard') }}" aria-label="Back to dashboard" title="Back to dashboard"><i class="bi bi-box-arrow-left"></i></a>
    </nav>
    <div class="pos-main">
        {{-- Compact Header Bar --}}
        <div class="pos-main-header">
            <div style="min-width: 0;">
                <h1 class="page-title" style="font-size: 18px; margin: 0;">{{ $mode === 'salon' ? 'Salon Services Checkout' : 'POS Terminal' }}</h1>
                <div class="muted" style="font-size: 12px;">
                    Shift: <strong>{{ $openShift->shift_number }}</strong> &bull;
                    Shop: <strong>{{ $openShift->shop->name }}</strong> &bull;
                    Cashier: <strong>{{ auth()->user()->name }}</strong>
                </div>
                @if($mode === 'salon')
                    <div class="muted" style="font-size: 12px; margin-top: 5px;">Choose each service performed, adjust quantity if needed, then take payment to issue a receipt.</div>
                @endif
            </div>
            <div class="pos-main-header-actions">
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
                    label="{{ $mode === 'salon' ? 'Search salon services' : 'Scan barcode or search products' }}"
                    leadingIcon="bi-upc-scan"
                    autocomplete="off"
                    autofocus
                />
                <label class="category-select-wrap">
                    <i class="bi bi-funnel" aria-hidden="true"></i>
                    <select id="category-filter-select" class="category-select" aria-label="Filter products by category">
                        <option value="">All Categories</option>
                        @foreach($categories as $category)
                            <option value="{{ $category->id }}">{{ $category->name }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            <div id="scanner-feedback" class="scanner-feedback" role="status" aria-live="polite" hidden></div>

            {{-- Vertical Product Cards Grid (no slider) --}}
            <div class="product-cards-grid" id="product-cards-container">
                <div style="grid-column: 1 / -1; text-align: center; color: #64748b; padding: 20px;">
                    Loading product catalog...
                </div>
            </div>
        </div>

    </div>

    {{-- Order Summary & Checkout Sidebar --}}
    <div class="pos-summary">
        <div>
            <h2 class="section-title" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;border-bottom:1px solid #eceef2;padding-bottom:12px;font-size:15px;">
                <span>Current Order <strong id="order-number" style="display:block;font-size:19px;color:#111827;margin-top:5px;">New Sale</strong></span>
                <span style="text-align:right;font-size:12px;color:#6b7280;">No. Table <strong id="order-table-label" style="display:block;font-size:16px;color:#111827;margin-top:5px;">{{ request('table_id') ? $tables->firstWhere('id', request('table_id'))?->name : '—' }}</strong></span>
            </h2>

            <div class="held-order-actions">
                <button type="button" id="save-held-order-btn" class="btn btn-secondary" disabled><i class="bi bi-pause-circle"></i> Save &amp; New</button>
                <button type="button" id="open-held-orders-btn" class="btn btn-outline" aria-expanded="false" aria-controls="held-orders-panel"><i class="bi bi-inboxes"></i> Uncompleted <span id="held-order-count">0</span></button>
            </div>
            <div id="held-order-feedback" class="held-order-feedback" role="status" aria-live="polite"></div>
            <div id="held-orders-panel" class="held-orders-panel" hidden>
                <div class="held-orders-panel-title">
                    <strong>Choose an uncompleted order</strong>
                    <button type="button" id="close-held-orders-btn" class="btn btn-ghost btn-sm" aria-label="Close uncompleted orders">Close</button>
                </div>
                <div id="held-orders-list" class="held-orders-list" aria-live="polite"></div>
                <p id="held-orders-feedback" class="held-order-feedback" role="status" aria-live="polite" style="margin:10px 0 0"></p>
            </div>

            <div style="margin-bottom: 10px;">
                <x-input type="select" id="register-select" name="register_id" label="Till / Register">
                    @foreach($registers as $reg)
                        <option value="{{ $reg->id }}" {{ $openShift->register_id == $reg->id ? 'selected' : '' }}>{{ $reg->name }} ({{ $reg->code }})</option>
                    @endforeach
                </x-input>
            </div>

            @if($mode === 'salon')
            <div style="display:grid;grid-template-columns:1fr;gap:8px;margin-bottom:12px;">
                <x-input type="text" id="salon-client-name" name="salon_client_name" label="Client name (optional)" maxlength="120" />
                <x-input type="tel" id="salon-client-phone" name="salon_client_phone" label="Client phone (optional)" maxlength="32" />
                <x-input type="text" id="salon-stylist-name" name="salon_stylist_name" label="Stylist / therapist (optional)" maxlength="120" />
            </div>
            @endif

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

            <div id="cart-rows" class="pos-order-items" aria-live="polite">
                <div id="empty-cart-row" style="text-align:center;color:#89919e;padding:20px 8px;font-size:12px;">
                    <i class="bi bi-cart3" style="font-size:22px;display:block;margin-bottom:6px;"></i>
                    Add a product to start this order.
                </div>
            </div>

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

        <div class="pos-summary-actions" style="display: flex; flex-direction: column; gap: 8px; margin-top: 12px;">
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
                <option value="split">Split: Cash + M-Pesa</option>
                <option value="card">Credit / Debit Card</option>
            </x-input>

            <x-input type="number" step="0.01" min="0" id="tender-amount" name="amount" label="Cash Tendered / Cash Portion (KES)" value="" />
            <div id="split-payment-summary" style="display:none;font-size:13px;color:var(--clr-text);padding:8px 10px;border-radius:8px;box-shadow:var(--shadow-sm);"></div>

            {{-- M-Pesa STK Push Box --}}
            <div id="mpesa-stk-box" style="display: none; background: transparent; box-shadow: var(--shadow-sm); border-radius: 10px; padding: 12px; flex-direction: column; gap: 10px;">
                <div style="display: flex; gap: 8px; align-items: flex-end; flex-wrap: wrap;">
                    <div style="flex: 1 1 180px; min-width: 0;">
                        <x-input type="tel" id="mpesa-phone" name="mpesa_phone" label="Customer M-Pesa Phone (e.g. 0712345678)" />
                    </div>
                    <button type="button" id="send-stk-btn" class="btn btn-primary" style="height: 40px; flex: 0 1 auto;">
                        <i class="bi bi-phone"></i> <span>Send STK Push</span>
                    </button>
                    <button type="button" id="fetch-stk-btn" class="btn btn-secondary" style="height: 40px; flex: 0 1 auto;">
                        <i class="bi bi-arrow-clockwise"></i> <span>Fetch Status</span>
                    </button>
                </div>
                <div id="mpesa-amount-note" style="font-size:12px;color:#334155;"></div>
                <div style="font-size: 12px; color: #92400e;">If a previous attempt timed out, click <strong>Fetch Status</strong> to query Safaricom first, or enter a manual M-Pesa receipt code below to verify payment.</div>
                <div id="stk-status" style="display: none; font-size: 12px; padding: 8px 10px; border-radius: 8px;"></div>
            </div>

            <div id="ref-field" style="display: none;">
                <x-input type="text" id="payment-ref" name="reference" label="M-Pesa Receipt / Manual Payment Ref" placeholder="e.g. QDF8912KLM (optional — click Fetch Status to verify)" />
            </div>

            <div class="totals-line" id="change-line" style="display: flex; padding: 10px 14px; background: transparent; border-radius: var(--radius-md); box-shadow: var(--shadow-sm);">
                <span class="muted">Change Due:</span>
                <strong id="modal-change" class="text-blue" style="font-size: 16px;">KES 0.00</strong>
            </div>
        </div>

        <div style="display: flex; gap: 10px; justify-content: flex-end; flex-wrap: wrap;">
            <button type="button" id="continue-next-order-btn" class="btn btn-secondary" style="display:none;">Continue to Next Order</button>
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
@if(in_array($mode, ['retail', 'salon'], true))
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    const shiftId = {{ $openShift->id }};
    const shopId = {{ $openShift->shop_id }};
    let cart = [];
    let activeCategoryId = '';
    let searchQuery = '';
    const catalogProducts = new Map();
    // sessionStorage survives refresh in this tab only; closing the tab or opening a new tab loses/duplicates the client key. A server-side held-order checkout token is the follow-up for cross-tab recovery.
    const checkoutIdempotencyStorageKey = `blepos:checkout-idempotency:${shopId}:${shiftId}`;
    const checkoutAttemptStateStorageKey = `${checkoutIdempotencyStorageKey}:unresolved`;
    let mpesaIdempotencyKey = sessionStorage.getItem(checkoutIdempotencyStorageKey);
    let activePendingSaleId = null;
    let mpesaPolling = false;
    const mpesaPollingTransactions = new Set();

    function getCheckoutIdempotencyKey() {
        if (!mpesaIdempotencyKey) {
            mpesaIdempotencyKey = crypto.randomUUID();
            sessionStorage.setItem(checkoutIdempotencyStorageKey, mpesaIdempotencyKey);
        }
        return mpesaIdempotencyKey;
    }

    function resetCheckoutIdempotencyKey(force = false) {
        if (!force && sessionStorage.getItem(checkoutAttemptStateStorageKey) === '1') return;
        mpesaIdempotencyKey = null;
        if (force) activePendingSaleId = null;
        sessionStorage.removeItem(checkoutIdempotencyStorageKey);
    }

    function markMpesaAttemptUnresolved() {
        sessionStorage.setItem(checkoutAttemptStateStorageKey, '1');
    }

    function clearMpesaAttemptUnresolved() {
        sessionStorage.removeItem(checkoutAttemptStateStorageKey);
    }

    const barcodeInput = document.getElementById('barcode-scan-input');
    const searchInput = barcodeInput;
    const scannerFeedback = document.getElementById('scanner-feedback');
    let scannerFeedbackTimer = null;
    const categoryFilterSelect = document.getElementById('category-filter-select');
    const cardsContainer = document.getElementById('product-cards-container');
    const cartRows = document.getElementById('cart-rows');
    const payBtn = document.getElementById('pay-btn');
    const clearBtn = document.getElementById('clear-btn');
    const tableSelect = document.getElementById('table-select');
    const modal = document.getElementById('payment-modal');
    const modalDue = document.getElementById('modal-due');
    const tenderAmount = document.getElementById('tender-amount');
    const paymentMethod = document.getElementById('payment-method');
    const splitPaymentSummary = document.getElementById('split-payment-summary');
    const mpesaAmountNote = document.getElementById('mpesa-amount-note');
    const refField = document.getElementById('ref-field');
    const mpesaStkBox = document.getElementById('mpesa-stk-box');
    const mpesaPhone = document.getElementById('mpesa-phone');
    const sendStkBtn = document.getElementById('send-stk-btn');
    const fetchStkBtn = document.getElementById('fetch-stk-btn');
    const stkStatus = document.getElementById('stk-status');
    let activeMpesaTransactionId = null;
    const modalChange = document.getElementById('modal-change');
    const cancelPayBtn = document.getElementById('cancel-pay-btn');
    const continueNextOrderBtn = document.getElementById('continue-next-order-btn');
    const submitSaleBtn = document.getElementById('submit-sale-btn');
    const saveHeldOrderBtn = document.getElementById('save-held-order-btn');
    const openHeldOrdersBtn = document.getElementById('open-held-orders-btn');
    const heldOrderCount = document.getElementById('held-order-count');
    const heldOrderFeedback = document.getElementById('held-order-feedback');
    const heldOrdersPanel = document.getElementById('held-orders-panel');
    const heldOrdersList = document.getElementById('held-orders-list');
    const heldOrdersFeedback = document.getElementById('held-orders-feedback');
    const orderNumberLabel = document.getElementById('order-number');
    const orderTableLabel = document.getElementById('order-table-label');
    let activeHeldOrderId = null;
    let heldOrdersLoaded = false;
    const heldOrdersUrl = @json(route('tenant.pos.held-orders.index'));
    const saveHeldOrderUrl = @json(route('tenant.pos.held-orders.store'));
    const heldOrderShowTemplate = @json(route('tenant.pos.held-orders.show', ['heldOrder' => '__ORDER__']));
    const heldOrderCancelTemplate = @json(route('tenant.pos.held-orders.cancel', ['heldOrder' => '__ORDER__']));

    function heldOrderUrl(template, id) {
        return template.replace('__ORDER__', encodeURIComponent(String(id)));
    }

    function showHeldOrderFeedback(message, isError = false) {
        heldOrderFeedback.textContent = message;
        heldOrderFeedback.style.color = isError ? '#b42318' : '#526174';
        heldOrdersFeedback.textContent = message;
        heldOrdersFeedback.style.color = isError ? '#b42318' : '#526174';
    }

    async function refreshHeldOrders() {
        const response = await fetch(heldOrdersUrl, { headers: { 'Accept': 'application/json' } });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || 'Could not load uncompleted orders.');
        const orders = data.orders || [];
        heldOrdersLoaded = true;
        heldOrderCount.textContent = String(orders.length);
        if (!orders.length) {
            heldOrdersList.innerHTML = '<p class="muted" style="padding:18px;text-align:center">There are no uncompleted orders for this shop.</p>';
            return;
        }
        heldOrdersList.innerHTML = orders.map(order => {
            const savedAt = order.updated_at ? new Date(order.updated_at).toLocaleString() : '';
            const details = [
                `${Number(order.item_count)} line${Number(order.item_count) === 1 ? '' : 's'}`,
                `${Number(order.quantity_count)} item${Number(order.quantity_count) === 1 ? '' : 's'}`,
                order.table_name ? `Table ${escapeHtml(order.table_name)}` : 'Walk-in',
                order.cashier_name ? `Saved by ${escapeHtml(order.cashier_name)}` : '',
                savedAt,
            ].filter(Boolean).join(' · ');
            const actions = order.can_resume
                ? `<button type="button" class="btn btn-secondary btn-sm" data-cancel-held-order="${Number(order.id)}" aria-label="Cancel order ${escapeHtml(order.order_number)}" title="Cancel order"><i class="bi bi-x-circle"></i> Cancel</button>`
                : '<span class="badge badge-warning" title="Check the M-Pesa status before resuming">Payment pending</span>';
            const paymentNote = order.status === 'payment_pending' ? ' · Verify the customer payment before resuming' : '';
            const selection = order.can_resume
                ? `<button type="button" class="held-order-select" data-resume-held-order="${Number(order.id)}"><strong>#${escapeHtml(order.order_number)}</strong><small>${details}${paymentNote}</small><span class="btn btn-primary btn-sm" style="margin-top:8px">Select this order</span></button>`
                : `<div class="held-order-select"><strong>#${escapeHtml(order.order_number)}</strong><small>${details}${paymentNote}</small></div>`;
            return `<div class="held-order-row">${selection}<div style="display:flex;gap:6px;align-items:center;flex-shrink:0">${actions}</div></div>`;
        }).join('');
    }

    async function saveCurrentHeldOrder(startNew = true) {
        if (!cart.length) return null;
        saveHeldOrderBtn.disabled = true;
        saveHeldOrderBtn.innerHTML = '<i class="bi bi-hourglass-split"></i> Saving…';
        try {
            const response = await fetch(saveHeldOrderUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    held_order_id: activeHeldOrderId,
                    shift_id: shiftId,
                    shop_id: shopId,
                    register_id: Number(document.getElementById('register-select').value),
                    dining_table_id: tableSelect?.value ? Number(tableSelect.value) : null,
                    items: cart.map(item => ({
                        product_id: item.id,
                        quantity: item.qty,
                        batch_id: item.batch_id ?? null,
                        prescription_id: item.prescription_id,
                        pharmacist_user_id: item.pharmacist_user_id,
                        discount: item.discount || 0,
                    })),
                }),
            });
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.message || 'Could not save this order.');
            if (!startNew) {
                activeHeldOrderId = Number(data.order_id);
                orderNumberLabel.textContent = `#${data.order_number}`;
            }
            showHeldOrderFeedback(`Order #${data.order_number} saved. Stock will be checked when it is completed.`);
            if (startNew) {
                clearMpesaAttemptUnresolved();
                resetCheckoutIdempotencyKey(true);
                cart = [];
                activeHeldOrderId = null;
                renderCart();
                orderNumberLabel.textContent = 'New Sale';
                if (tableSelect) {
                    tableSelect.value = '';
                    tableSelect.dispatchEvent(new Event('change', { bubbles: true }));
                }
                updateOrderTableLabel();
            }
            await refreshHeldOrders();
            return data;
        } catch (error) {
            showHeldOrderFeedback(error.message || 'Could not save this order.', true);
            throw error;
        } finally {
            saveHeldOrderBtn.disabled = cart.length === 0;
            saveHeldOrderBtn.innerHTML = '<i class="bi bi-pause-circle"></i> Save &amp; New';
        }
    }

    async function loadHeldOrder(id) {
        const selectionButtons = heldOrdersList.querySelectorAll('[data-resume-held-order]');
        selectionButtons.forEach(button => { button.disabled = true; });
        showHeldOrderFeedback('Opening order…');
        try {
            if (Number(activeHeldOrderId) === Number(id)) {
                heldOrdersPanel.hidden = true;
                openHeldOrdersBtn.setAttribute('aria-expanded', 'false');
                return;
            }
            if (cart.length) await saveCurrentHeldOrder(true);
            const response = await fetch(heldOrderUrl(heldOrderShowTemplate, id), { headers: { 'Accept': 'application/json' } });
            const data = await response.json();
            if (!response.ok || !data.order) throw new Error(data.message || 'Could not resume this order.');
            const order = data.order;
            clearMpesaAttemptUnresolved();
            resetCheckoutIdempotencyKey(true);
            cart = order.items.map(item => ({
                id: Number(item.id), name: item.name, sku: item.sku,
                price: parseFloat(item.selling_price), tax_rate: String(item.tax_rate || '0'), tax_type: item.tax_type || 'none',
                track_stock: Boolean(item.track_stock), available_quantity: item.track_stock ? Number(item.available_quantity || 0) : null,
                unit_of_measure: item.unit_of_measure || 'units', image_url: item.image_url || null,
                requires_prescription: Boolean(item.requires_prescription), is_controlled_substance: Boolean(item.is_controlled_substance),
                prescription_id: item.prescription_id ? Number(item.prescription_id) : null,
                pharmacist_user_id: item.pharmacist_user_id ? Number(item.pharmacist_user_id) : null,
                batch_id: item.batch_id ? Number(item.batch_id) : null, discount: Number(item.discount || 0), qty: Number(item.qty),
            }));
            activeHeldOrderId = Number(order.id);
            orderNumberLabel.textContent = `#${order.order_number}`;
            const registerSelect = document.getElementById('register-select');
            if (order.register_id && registerSelect.querySelector(`option[value="${Number(order.register_id)}"]`)) registerSelect.value = String(order.register_id);
            if (tableSelect) {
                tableSelect.value = order.dining_table_id ? String(order.dining_table_id) : '';
                tableSelect.dispatchEvent(new Event('change', { bubbles: true }));
            }
            updateOrderTableLabel();
            renderCart();
            heldOrdersPanel.hidden = true;
            openHeldOrdersBtn.setAttribute('aria-expanded', 'false');
            showHeldOrderFeedback(`Resumed order #${order.order_number}.`);
        } catch (error) {
            showHeldOrderFeedback(error.message || 'Could not resume this order.', true);
        } finally {
            selectionButtons.forEach(button => { button.disabled = false; });
        }
    }

    async function cancelHeldOrder(id) {
        if (!await window.BleMotion.confirm('Cancel this uncompleted order?')) return;
        const response = await fetch(heldOrderUrl(heldOrderCancelTemplate, id), {
            method: 'DELETE',
            headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'), 'Accept': 'application/json' },
        });
        const data = await response.json();
        if (!response.ok || !data.success) {
            showHeldOrderFeedback(data.message || 'Could not cancel this order.', true);
            return;
        }
        showHeldOrderFeedback('Order cancelled.');
        await refreshHeldOrders();
    }

    function updateOrderTableLabel() {
        if (!orderTableLabel) return;
        const selected = tableSelect?.selectedOptions?.[0];
        orderTableLabel.textContent = tableSelect?.value ? (selected?.textContent.split(' (')[0] || 'Selected') : '—';
    }

    saveHeldOrderBtn.addEventListener('click', () => saveCurrentHeldOrder(true).catch(() => {}));
    openHeldOrdersBtn.addEventListener('click', async () => {
        const shouldOpen = heldOrdersPanel.hidden;
        heldOrdersPanel.hidden = !shouldOpen;
        openHeldOrdersBtn.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
        if (!shouldOpen) return;
        if (!heldOrdersLoaded) heldOrdersList.innerHTML = '<p class="muted" style="padding:18px;text-align:center">Loading uncompleted orders…</p>';
        heldOrdersFeedback.textContent = '';
        try {
            await refreshHeldOrders();
        } catch (error) {
            showHeldOrderFeedback(error.message || 'Could not load uncompleted orders.', true);
            if (!heldOrdersLoaded) heldOrdersList.innerHTML = '<p class="muted" style="padding:18px;text-align:center">Could not load the orders. Try again.</p>';
        }
    });
    heldOrdersList.addEventListener('click', event => {
        const resumeButton = event.target.closest('[data-resume-held-order]');
        if (resumeButton) {
            loadHeldOrder(resumeButton.dataset.resumeHeldOrder);
            return;
        }
        const cancelButton = event.target.closest('[data-cancel-held-order]');
        if (cancelButton) cancelHeldOrder(cancelButton.dataset.cancelHeldOrder);
    });
    document.getElementById('close-held-orders-btn').addEventListener('click', () => {
        heldOrdersPanel.hidden = true;
        openHeldOrdersBtn.setAttribute('aria-expanded', 'false');
    });
    tableSelect?.addEventListener('change', function () {
        resetCheckoutIdempotencyKey();
        updateOrderTableLabel();
    });
    document.getElementById('register-select')?.addEventListener('change', resetCheckoutIdempotencyKey);
    refreshHeldOrders().catch(() => { heldOrderCount.textContent = '0'; });

    function escapeHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, s => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[s]));
    }

    let catalogRequestController = null;
    let catalogRequestId = 0;

    async function fetchCatalog() {
        const requestId = ++catalogRequestId;
        catalogRequestController?.abort();
        const controller = new AbortController();
        catalogRequestController = controller;
        cardsContainer.setAttribute('aria-busy', 'true');
        try {
            const params = new URLSearchParams();
            params.append('shop_id', shopId);
            @if($mode === 'salon')
            params.append('salon_services', '1');
            @endif
            if (activeCategoryId) params.append('category_id', activeCategoryId);
            if (searchQuery) params.append('q', searchQuery);

            const res = await fetch(`{{ route('tenant.products.lookup') }}?${params.toString()}`, {
                headers: { 'Accept': 'application/json' },
                signal: controller.signal,
            });
            if (requestId !== catalogRequestId) return;
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const data = await res.json();
            if (requestId !== catalogRequestId) return;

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
            if (e.name === 'AbortError' || requestId !== catalogRequestId) return;
            cardsContainer.innerHTML = '<div style="grid-column: 1 / -1; color: #dc2626; text-align: center;">Failed to load catalog.</div>';
        } finally {
            if (requestId === catalogRequestId) {
                cardsContainer.removeAttribute('aria-busy');
                catalogRequestController = null;
            }
        }
    }

    function renderProductCards(products) {
        catalogProducts.clear();
        cardsContainer.innerHTML = products.map(p => {
            catalogProducts.set(String(p.id), p);
            const thumb = p.image_url
                ? `<img src="${escapeHtml(p.image_url)}" alt="${escapeHtml(p.name)}" loading="lazy" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"> <div style="display:none; width:100%; height:100%; align-items:center; justify-content:center; background:#f1f5f9; color:#94a3b8; border-radius:4px;"><i class="bi bi-image"></i></div>`
                : `<i class="bi bi-box-seam" style="font-size: 42px; color: #aeb6c3;"></i>`;
            const stockLabel = p.track_stock
                ? `${Number(p.available_quantity || 0).toLocaleString(undefined, { maximumFractionDigits: 3 })} ${escapeHtml(p.unit_of_measure || 'units')} available`
                : 'Stock not tracked';
            const quantity = cart.find(item => Number(item.id) === Number(p.id))?.qty ?? 0;
            return `
                <article class="product-card" data-product-id="${Number(p.id)}">
                    <button type="button" class="product-card-add" title="Add ${escapeHtml(p.name)} to the current order">
                    <div class="product-card-thumb">${thumb}</div>
                    <div class="product-card-body">
                        <div class="product-card-name">${escapeHtml(p.name)}</div>
                        <span class="product-card-cat">${escapeHtml(p.category_name)}</span>
                    </div>
                    <span class="product-card-stock">${stockLabel}</span>
                    <div class="product-card-price">KES ${parseFloat(p.selling_price).toFixed(2)}</div>
                    </button>
                    <div class="product-quick-controls" aria-label="Quantity controls for ${escapeHtml(p.name)}">
                        <button type="button" class="product-quick-btn minus" data-quick-action="decrease" aria-label="Remove one ${escapeHtml(p.name)}" ${quantity <= 0 ? 'disabled' : ''}>−</button>
                        <span class="product-quick-count" aria-live="polite">${quantity}</span>
                        <button type="button" class="product-quick-btn plus" data-quick-action="increase" aria-label="Add one ${escapeHtml(p.name)}">+</button>
                    </div>
                </article>
            `;
        }).join('');
        cardsContainer.querySelectorAll('.product-card').forEach(card => {
            const product = catalogProducts.get(card.dataset.productId);
            card.querySelector('.product-card-add').addEventListener('click', () => {
                if (product) addToCart(product);
            });
            card.querySelectorAll('[data-quick-action]').forEach(button => button.addEventListener('click', () => {
                const item = cart.find(entry => Number(entry.id) === Number(product?.id));
                if (button.dataset.quickAction === 'increase' && product) addToCart(product);
                if (button.dataset.quickAction === 'decrease' && item) updateQty(item.id, -1);
            }));
        });
        syncProductCards();
    }

    function syncProductCards() {
        cardsContainer.querySelectorAll('.product-card').forEach(card => {
            const item = cart.find(entry => Number(entry.id) === Number(card.dataset.productId));
            const quantity = item?.qty ?? 0;
            const count = card.querySelector('.product-quick-count');
            const decreaseButton = card.querySelector('[data-quick-action="decrease"]');
            if (count) count.textContent = String(quantity);
            if (decreaseButton) decreaseButton.disabled = quantity <= 0;
        });
    }

    function showScannerFeedback(message, tone = 'info') {
        if (!scannerFeedback) return;
        clearTimeout(scannerFeedbackTimer);
        scannerFeedback.textContent = message;
        scannerFeedback.className = `scanner-feedback is-${tone}`;
        scannerFeedback.hidden = false;
        scannerFeedbackTimer = setTimeout(() => {
            scannerFeedback.hidden = true;
        }, 4500);
    }

    function clearScannerInput() {
        barcodeInput.value = '';
        searchQuery = '';
        barcodeInput.dispatchEvent(new Event('input', { bubbles: true }));
    }

    async function lookupBarcode(code) {
        const trimmedCode = String(code ?? '').trim();
        if (!trimmedCode) return;
        try {
            const salonServiceFilter = @json($mode === 'salon' ? '&salon_services=1' : '');
            const res = await fetch(`{{ route('tenant.products.lookup') }}?code=${encodeURIComponent(trimmedCode)}&shop_id=${shopId}${salonServiceFilter}`, {
                headers: { 'Accept': 'application/json' },
            });
            if (!res.ok) {
                throw new Error(`HTTP ${res.status}`);
            }
            const data = await res.json();
            const matchedBarcode = String(data.product?.barcode ?? '').trim() === trimmedCode;
            const matchedSku = String(data.product?.sku ?? '').trim().toLowerCase() === trimmedCode.toLowerCase();
            if (data.found && data.product && (matchedBarcode || matchedSku)) {
                const added = addToCart(data.product);
                clearScannerInput();
                fetchCatalog();
                barcodeInput.focus();
                if (added) {
                    showScannerFeedback(`Added ${data.product.name} to order.`, 'success');
                }
                return;
            }

            clearScannerInput();
            fetchCatalog();
            barcodeInput.focus();
            if (data.reason === 'out_of_stock') {
                showScannerFeedback(`${data.product_name || trimmedCode} is out of stock at this shop.`, 'warning');
            } else {
                showScannerFeedback(`No product found for code "${trimmedCode}".`, 'error');
            }
        } catch (e) {
            barcodeInput.focus();
            showScannerFeedback('Barcode lookup failed. Please check connection and try again.', 'error');
        }
    }

    function addToCart(product) {
        if (product.track_stock && Number(product.available_quantity || 0) <= 0) {
            showScannerFeedback(`${product.name} is out of stock.`, 'warning');
            fetchCatalog();
            return false;
        }
        const prescriptionId = product.requires_prescription ? prompt('Enter the active prescription ID for ' + product.name + ':') : null;
        if (product.requires_prescription && !prescriptionId) return false;
        const pharmacistUserId = product.is_controlled_substance ? prompt('Enter the verifying pharmacist user ID:') : null;
        if (product.is_controlled_substance && !pharmacistUserId) return false;
        resetCheckoutIdempotencyKey();
        const existing = cart.find(i => i.id === product.id);
        if (existing) {
            if (existing.track_stock && existing.qty + 1 > existing.available_quantity) {
                showScannerFeedback(`Only ${existing.available_quantity} ${existing.unit_of_measure} available for ${existing.name}.`, 'warning');
                return false;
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
                image_url: product.image_url || null,
                track_stock: Boolean(product.track_stock),
                available_quantity: product.track_stock ? Number(product.available_quantity) : null,
                unit_of_measure: product.unit_of_measure || 'units',
                prescription_id: prescriptionId ? parseInt(prescriptionId, 10) : null,
                pharmacist_user_id: pharmacistUserId ? parseInt(pharmacistUserId, 10) : null,
                qty: 1
            });
        }
        renderCart();
        return true;
    }
    window.addToCart = addToCart;

    window.updateQty = function(id, delta) {
        resetCheckoutIdempotencyKey();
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
        resetCheckoutIdempotencyKey();
        item.qty = Math.round(quantity * 10000) / 10000;
        renderCart();
    };

    window.removeItem = function(id) {
        resetCheckoutIdempotencyKey();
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
        syncProductCards();
        saveHeldOrderBtn.disabled = cart.length === 0;
        if (cart.length === 0) {
            cartRows.innerHTML = `
                <div id="empty-cart-row" style="text-align:center;color:#89919e;padding:20px 8px;font-size:12px;">
                    <i class="bi bi-cart3" style="font-size:22px;display:block;margin-bottom:6px;"></i>
                    Add a product to start this order.
                </div>
            `;
            payBtn.disabled = true;
            document.getElementById('summary-subtotal').textContent = 'KES 0.00';
            document.getElementById('summary-tax').textContent = 'KES 0.00';
            document.getElementById('summary-grand').textContent = 'KES 0.00';
            return;
        }

        payBtn.disabled = false;
        cartRows.innerHTML = cart.map(item => `
            <div class="pos-order-item">
                <div class="pos-order-thumb">${item.image_url ? `<img src="${escapeHtml(item.image_url)}" alt="" loading="lazy" onerror="this.style.display='none'; this.nextElementSibling.style.display='inline-flex';"><i class="bi bi-basket2" aria-hidden="true" style="display:none;"></i>` : '<i class="bi bi-basket2" aria-hidden="true"></i>'}</div>
                <div style="min-width:0;">
                    <div class="pos-order-name" title="${escapeHtml(item.name)}">${escapeHtml(item.name)}</div>
                    <div class="pos-order-controls">
                        <button type="button" class="qty-btn" onclick="updateQty(${item.id}, -1)" aria-label="Decrease ${escapeHtml(item.name)} quantity">−</button>
                        <input class="qty-input" type="number" min="0.001" step="0.001" value="${item.qty}" onchange="setQty(${item.id}, this.value)" aria-label="Quantity for ${escapeHtml(item.name)}" ${item.track_stock ? `max="${item.available_quantity}"` : ''}>
                        <button type="button" class="qty-btn plus" onclick="updateQty(${item.id}, 1)" aria-label="Increase ${escapeHtml(item.name)} quantity" ${item.track_stock && item.qty >= item.available_quantity ? 'disabled title="Maximum available quantity reached"' : ''}>+</button>
                        <button type="button" class="remove-item" onclick="removeItem(${item.id})" aria-label="Remove ${escapeHtml(item.name)}"><i class="bi bi-trash3"></i></button>
                    </div>
                    ${item.track_stock ? `<div class="pos-order-note">${Number(item.available_quantity).toLocaleString(undefined, { maximumFractionDigits: 3 })} ${escapeHtml(item.unit_of_measure)} available</div>` : ''}
                </div>
                <div class="pos-order-price">KES ${(item.price * item.qty).toFixed(2)}</div>
            </div>
        `).join('');

        const totals = calculateTotals();
        document.getElementById('summary-subtotal').textContent = `KES ${totals.subtotal.toFixed(2)}`;
        document.getElementById('summary-tax').textContent = `KES ${totals.tax.toFixed(2)}`;
        document.getElementById('summary-grand').textContent = `KES ${totals.grand.toFixed(2)}`;
    }

    function buildMpesaCheckoutPayload(phone) {
        const cashAmount = paymentMethod.value === 'split' ? (parseFloat(tenderAmount.value) || 0) : 0;
        return {
            held_order_id: activeHeldOrderId,
            sale_id: activePendingSaleId,
            shift_id: shiftId,
            shop_id: shopId,
            register_id: parseInt(document.getElementById('register-select').value, 10),
            dining_table_id: tableSelect?.value ? parseInt(tableSelect.value, 10) : null,
            @if($mode === 'salon')
            notes: salonSaleNotes(),
            @endif
            items: cart.map(item => ({
                product_id: item.id,
                quantity: item.qty,
                batch_id: item.batch_id ?? null,
                prescription_id: item.prescription_id,
                pharmacist_user_id: item.pharmacist_user_id,
                discount: item.discount || 0
            })),
            cash_amount: cashAmount.toFixed(2),
            phone_number: phone
        };
    }

    function syncTenderSummary() {
        const totals = calculateTotals();
        const tendered = parseFloat(tenderAmount.value) || 0;
        const isSplit = paymentMethod.value === 'split';
        const needsMpesa = paymentMethod.value === 'mpesa' || isSplit;
        splitPaymentSummary.style.display = isSplit ? 'block' : 'none';
        if (isSplit) {
            const mpesaAmount = Math.max(0, totals.grand - tendered);
            splitPaymentSummary.textContent = `Cash: KES ${tendered.toFixed(2)} · M-Pesa prompt: KES ${mpesaAmount.toFixed(2)}`;
            mpesaAmountNote.textContent = `M-Pesa will collect the remaining KES ${mpesaAmount.toFixed(2)} after the cash portion.`;
        } else {
            splitPaymentSummary.textContent = '';
            mpesaAmountNote.textContent = needsMpesa ? `M-Pesa prompt amount: KES ${totals.grand.toFixed(2)}` : '';
        }
        modalChange.textContent = `KES ${paymentMethod.value === 'cash' ? Math.max(0, tendered - totals.grand).toFixed(2) : '0.00'}`;
    }

    @if($mode === 'salon')
    function salonSaleNotes() {
        const clientName = document.getElementById('salon-client-name')?.value.trim();
        const clientPhone = document.getElementById('salon-client-phone')?.value.trim();
        const stylistName = document.getElementById('salon-stylist-name')?.value.trim();
        return [
            clientName ? `Client: ${clientName}` : null,
            clientPhone ? `Phone: ${clientPhone}` : null,
            stylistName ? `Service provider: ${stylistName}` : null,
        ].filter(Boolean).join(' | ') || null;
    }
    @endif

    function showStkStatus(message, tone = 'info', receiptUrl = null) {
        const tones = {
            info: { bg: '#f4f4f5', color: '#334155' },
            success: { bg: '#dcfce7', color: '#166534' },
            warning: { bg: '#fef3c7', color: '#92400e' },
            error: { bg: '#fee2e2', color: '#991b1b' },
        };
        const palette = tones[tone] || tones.info;
        stkStatus.style.display = 'block';
        stkStatus.style.background = palette.bg;
        stkStatus.style.color = palette.color;
        stkStatus.replaceChildren();
        stkStatus.appendChild(document.createTextNode(message));
        if (receiptUrl) {
            stkStatus.appendChild(document.createTextNode(' '));
            const link = document.createElement('a');
            link.href = receiptUrl;
            link.textContent = 'Open Receipt';
            link.style.fontWeight = '700';
            link.style.textDecoration = 'underline';
            link.style.color = palette.color;
            stkStatus.appendChild(link);
        }
    }

    function setSendStkLabel(isResend) {
        sendStkBtn.innerHTML = isResend
            ? '<i class="bi bi-arrow-repeat"></i> <span>Resend STK Prompt</span>'
            : '<i class="bi bi-phone"></i> <span>Send STK Push</span>';
    }

    async function watchMpesaSale(transactionId, heldOrderId, pendingOrderNumber) {
        const pollingId = String(transactionId);
        activeMpesaTransactionId = transactionId;
        if (mpesaPollingTransactions.has(pollingId)) return;
        mpesaPollingTransactions.add(pollingId);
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
                    clearMpesaAttemptUnresolved();
                    resetCheckoutIdempotencyKey(true);
                    const refLabel = result.provider_receipt ? ` (M-Pesa Ref: ${result.provider_receipt})` : '';
                    window.ActionButtonStates?.success(sendStkBtn, 'Payment Confirmed ✓');
                    showStkStatus(`Payment confirmed${refLabel}! Opening receipt...`, 'success', result.receipt_url);
                    continueNextOrderBtn.style.display = 'none';
                    if (Number(activeHeldOrderId) === Number(heldOrderId)) {
                        setTimeout(() => { window.location.href = result.receipt_url; }, 600);
                    } else {
                        heldOrderFeedback.innerHTML = `<span style="color:#166534;font-weight:700">Payment confirmed${refLabel} for order #${escapeHtml(pendingOrderNumber)}. <a href="${escapeHtml(result.receipt_url)}" style="text-decoration:underline;color:#166534">Open Receipt</a></span>`;
                        refreshHeldOrders().catch(() => {});
                    }
                    return;
                }
                if (result.transaction_status === 'succeeded_pending_receipt') {
                    showStkStatus('Safaricom reports success. Waiting for receipt callback (or click Fetch Status); resend is blocked.', 'warning');
                    sendStkBtn.disabled = true;
                    continue;
                }
                if (result.transaction_status === 'manual_review') {
                    showStkStatus('This payment needs manual review. Stock remains reserved; click Fetch Status to re-check or review callbacks.', 'warning');
                    sendStkBtn.disabled = true;
                    continue;
                }
                if (['failed', 'timed_out'].includes(result.transaction_status)) {
                    clearMpesaAttemptUnresolved();
                    const detail = result.result_description ? ` (${result.result_description})` : '';
                    if (result.transaction_status === 'timed_out') {
                        showStkStatus(`No confirmation arrived${detail}. Click Fetch Status to query Safaricom before retrying.`, 'warning');
                    } else {
                        showStkStatus(`Payment failed${detail}. Click Resend STK Prompt to try again, or Fetch Status if paid manually.`, 'error');
                    }
                    sendStkBtn.disabled = result.retry_allowed === false;
                    if (result.transaction_status === 'failed') {
                        setSendStkLabel(true);
                        window.ActionButtonStates?.failure(sendStkBtn, 'Retry STK Push');
                        resetCheckoutIdempotencyKey(false);
                        continueNextOrderBtn.style.display = 'none';
                    }
                    refreshHeldOrders().catch(() => {});
                    return;
                }
            }
            showStkStatus('Still waiting for Safaricom confirmation. Click Fetch Status to check directly with Safaricom.', 'warning');
            sendStkBtn.disabled = true;
        } finally {
            mpesaPollingTransactions.delete(pollingId);
            mpesaPolling = mpesaPollingTransactions.size > 0;
        }
    }

    searchInput.addEventListener('ui:search', function (event) {
        searchQuery = String(event.detail?.value ?? '').trim();
        fetchCatalog();
    });

    const SCAN_MAX_KEY_INTERVAL_MS = 65;
    const SCAN_MIN_BURST_LENGTH = 3;
    let directInputBurstCount = 0;
    let directInputLastKeyAt = 0;
    let globalScanBuffer = '';
    let globalScanBurstStartAt = 0;
    let globalScanLastKeyAt = 0;
    let globalScanResetTimer = null;

    function isPosModalOpen() {
        if (document.body.classList.contains('motion-modal-open')) return true;
        if (modal && getComputedStyle(modal).display !== 'none') return true;
        return Boolean(document.querySelector('[role="dialog"][aria-modal="true"]')?.closest('.modal-overlay.motion-open'));
    }

    function isEditableElement(target) {
        if (!(target instanceof HTMLElement)) return false;
        return ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable;
    }

    function resetGlobalScanBuffer() {
        globalScanBuffer = '';
        globalScanBurstStartAt = 0;
        globalScanLastKeyAt = 0;
        clearTimeout(globalScanResetTimer);
    }

    barcodeInput.addEventListener('keydown', function (e) {
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        const now = performance.now();
        if (e.key.length === 1) {
            directInputBurstCount = (directInputLastKeyAt > 0 && (now - directInputLastKeyAt) <= SCAN_MAX_KEY_INTERVAL_MS)
                ? directInputBurstCount + 1
                : 1;
            directInputLastKeyAt = now;
            return;
        }

        const isScannerTab = e.key === 'Tab'
            && directInputBurstCount >= SCAN_MIN_BURST_LENGTH
            && (now - directInputLastKeyAt) <= 80;
        if (e.key === 'Enter' || isScannerTab) {
            e.preventDefault();
            directInputBurstCount = 0;
            directInputLastKeyAt = 0;
            if (barcodeInput.value.trim()) lookupBarcode(barcodeInput.value);
        } else {
            directInputBurstCount = 0;
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.ctrlKey || e.metaKey || e.altKey || isPosModalOpen()) {
            resetGlobalScanBuffer();
            return;
        }
        const activeTarget = document.activeElement;
        if (activeTarget === barcodeInput || isEditableElement(activeTarget)) {
            resetGlobalScanBuffer();
            return;
        }

        const now = performance.now();
        if (e.key.length === 1) {
            if (globalScanBuffer === '' || (now - globalScanLastKeyAt) > SCAN_MAX_KEY_INTERVAL_MS) {
                globalScanBuffer = e.key;
                globalScanBurstStartAt = now;
            } else {
                globalScanBuffer += e.key;
            }
            globalScanLastKeyAt = now;
            clearTimeout(globalScanResetTimer);
            globalScanResetTimer = setTimeout(resetGlobalScanBuffer, 150);
            return;
        }

        if (e.key === 'Enter' || e.key === 'Tab') {
            const trimmed = globalScanBuffer.trim();
            const keyIntervals = Math.max(1, globalScanBuffer.length - 1);
            const avgInterval = (globalScanLastKeyAt - globalScanBurstStartAt) / keyIntervals;
            const looksLikeScanner = trimmed.length >= SCAN_MIN_BURST_LENGTH
                && (now - globalScanLastKeyAt) <= 80
                && avgInterval <= SCAN_MAX_KEY_INTERVAL_MS;
            resetGlobalScanBuffer();
            if (looksLikeScanner) {
                e.preventDefault();
                barcodeInput.focus();
                lookupBarcode(trimmed);
            }
            return;
        }

        resetGlobalScanBuffer();
    }, true);

    categoryFilterSelect.addEventListener('change', function () {
        activeCategoryId = this.value;
        fetchCatalog();
    });

    clearBtn.addEventListener('click', function () {
        window.BleMotion.confirm('Clear all items in the cart?').then(function (confirmed) {
            if (confirmed) {
                cart = [];
                activeHeldOrderId = null;
                orderNumberLabel.textContent = 'New Sale';
                resetCheckoutIdempotencyKey();
                renderCart();
            }
        });
    });

    payBtn.addEventListener('click', function () {
        const totals = calculateTotals();
        modalDue.textContent = `KES ${totals.grand.toFixed(2)}`;
        tenderAmount.value = paymentMethod.value === 'split' ? '' : totals.grand.toFixed(2);
        modalChange.textContent = 'KES 0.00';
        stkStatus.style.display = 'none';
        continueNextOrderBtn.style.display = 'none';
        syncTenderSummary();
        window.BleMotion.openModal(modal);
        if (paymentMethod.value === 'cash' || paymentMethod.value === 'split') {
            tenderAmount.focus();
            tenderAmount.select();
        } else {
            mpesaPhone.focus();
        }
    });

    cancelPayBtn.addEventListener('click', function () {
        if (continueNextOrderBtn.style.display !== 'none') {
            stkStatus.textContent = 'The M-Pesa prompt is still being checked. Use Continue to Next Order to keep serving.';
            return;
        }
        window.BleMotion.closeModal(modal);
    });

    continueNextOrderBtn.addEventListener('click', function () {
        if (!activeHeldOrderId) return;
        const pendingOrderNumber = orderNumberLabel.textContent.replace(/^#/, '');
        orderNumberLabel.dataset.pendingOrderNumber = pendingOrderNumber;
        cart = [];
        activeHeldOrderId = null;
        clearMpesaAttemptUnresolved();
        resetCheckoutIdempotencyKey(true);
        orderNumberLabel.textContent = 'New Sale';
        if (tableSelect) {
            tableSelect.value = '';
            tableSelect.dispatchEvent(new Event('change', { bubbles: true }));
        }
        updateOrderTableLabel();
        renderCart();
        continueNextOrderBtn.style.display = 'none';
        sendStkBtn.disabled = false;
        window.BleMotion.closeModal(modal);
        showHeldOrderFeedback(`Order #${pendingOrderNumber} is waiting for M-Pesa confirmation. You can continue serving.`);
        refreshHeldOrders().catch(() => {});
    });

    tenderAmount.addEventListener('input', function () {
        resetCheckoutIdempotencyKey();
        syncTenderSummary();
    });

    paymentMethod.addEventListener('change', function () {
        resetCheckoutIdempotencyKey();
        const isMpesa = this.value === 'mpesa' || this.value === 'split';
        const isCard = this.value === 'card';
        if (this.value === 'split') tenderAmount.value = '';
        if (this.value === 'cash') tenderAmount.value = calculateTotals().grand.toFixed(2);
        refField.style.display = (isMpesa || isCard) ? 'block' : 'none';
        mpesaStkBox.style.display = isMpesa ? 'flex' : 'none';
        submitSaleBtn.disabled = isMpesa;
        tenderAmount.parentElement.style.display = this.value === 'cash' || this.value === 'split' ? 'block' : 'none';
        syncTenderSummary();
    });
    document.getElementById('payment-ref')?.addEventListener('input', resetCheckoutIdempotencyKey);
    @if($mode === 'salon')
    ['salon-client-name', 'salon-client-phone', 'salon-stylist-name'].forEach(id => {
        document.getElementById(id)?.addEventListener('input', resetCheckoutIdempotencyKey);
    });
    @endif

    sendStkBtn.addEventListener('click', async function () {
        const phone = mpesaPhone.value.trim();
        const totals = calculateTotals();
        if (!phone) {
            alert('Enter customer M-Pesa phone number.');
            return;
        }
        const cashAmount = paymentMethod.value === 'split' ? (parseFloat(tenderAmount.value) || 0) : 0;
        const grandCents = decimalToScaled(totals.grand.toFixed(2), 2);
        const cashCents = decimalToScaled(cashAmount.toFixed(2), 2);
        const mpesaCents = grandCents - cashCents;
        if (paymentMethod.value === 'split' && (cashAmount <= 0 || cashAmount >= totals.grand)) {
            alert('Enter a cash portion greater than zero and less than the bill total.');
            return;
        }
        if (mpesaCents <= 0n || mpesaCents % 100n !== 0n) {
            alert('The M-Pesa portion must be a whole number of shillings. Adjust the cash portion.');
            return;
        }
        window.ActionButtonStates?.start(sendStkBtn, 'Sending STK Push…');
        const checkoutKey = getCheckoutIdempotencyKey();
        stkStatus.style.display = 'block';
        stkStatus.style.background = '#f4f4f5';
        stkStatus.style.color = '#334155';
        stkStatus.textContent = 'Sending STK Push prompt to ' + phone + '...';

        try {
            await saveCurrentHeldOrder(false);
            const pendingOrderId = activeHeldOrderId;
            orderNumberLabel.dataset.pendingOrderNumber = orderNumberLabel.textContent.replace(/^#/, '');
            markMpesaAttemptUnresolved();
            const res = await fetch("{{ route('tenant.pos.mpesa.stk-push') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                    'Accept': 'application/json',
                    'Idempotency-Key': checkoutKey
                },
                body: JSON.stringify(buildMpesaCheckoutPayload(phone))
            });
            const data = await res.json();
            if (data.sale_id) activePendingSaleId = data.sale_id;
            if (data.transaction_id) activeMpesaTransactionId = data.transaction_id;
            if (data.transaction_id && ['initiated', 'unknown', 'confirmed'].includes(data.status)) {
                showStkStatus(
                    data.status === 'confirmed'
                        ? 'Payment confirmed. Loading receipt...'
                        : 'STK Push sent. Waiting for customer PIN on their phone (or click Fetch Status)...',
                    data.status === 'confirmed' ? 'success' : 'info'
                );
                continueNextOrderBtn.style.display = data.status === 'confirmed' ? 'none' : 'inline-flex';
                if (data.status === 'confirmed') window.ActionButtonStates?.success(sendStkBtn, 'Payment Confirmed ✓');
                else window.ActionButtonStates?.start(sendStkBtn, 'Waiting for M-Pesa confirmation…');
                watchMpesaSale(data.transaction_id, pendingOrderId, orderNumberLabel.dataset.pendingOrderNumber);
            } else {
                const failMsg = data.customer_message || data.message || 'STK Push request failed.';
                showStkStatus(`${failMsg} Click Resend STK Prompt to try again.`, 'error');
                setSendStkLabel(true);
                window.ActionButtonStates?.failure(sendStkBtn, 'Retry STK Push');
                if (data.status === 'failed' || (res.status === 422 && !data.transaction_id)) {
                    clearMpesaAttemptUnresolved();
                    mpesaIdempotencyKey = null;
                    sessionStorage.removeItem(checkoutIdempotencyStorageKey);
                }
                continueNextOrderBtn.style.display = 'none';
                refreshHeldOrders().catch(() => {});
            }
        } catch (e) {
            continueNextOrderBtn.style.display = 'none';
            window.ActionButtonStates?.failure(sendStkBtn, 'Retry STK Push');
            showStkStatus(e.message || 'Network error sending STK Push.', 'error');
        } finally {
            if (!mpesaPolling && !mpesaIdempotencyKey && sendStkBtn.dataset.actionState === 'loading') {
                window.ActionButtonStates?.reset(sendStkBtn);
            }
        }
    });

    fetchStkBtn?.addEventListener('click', async function () {
        const manualRef = (document.getElementById('payment-ref')?.value || '').trim();
        if (!activeMpesaTransactionId && !manualRef) {
            showStkStatus('Send an STK Push first or enter a manual M-Pesa receipt code below before clicking Fetch Status.', 'warning');
            return;
        }

        window.ActionButtonStates?.start(fetchStkBtn, 'Checking Status…');
        showStkStatus('Checking M-Pesa payment status with Safaricom...', 'info');
        try {
            const res = await fetch("{{ route('tenant.pos.mpesa.fetch') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    transaction_id: activeMpesaTransactionId,
                    sale_id: activePendingSaleId,
                    reference: manualRef || null
                })
            });
            const data = await res.json();
            if (data.transaction_id) activeMpesaTransactionId = data.transaction_id;

            if (data.transaction_status === 'confirmed' && data.receipt_url) {
                clearMpesaAttemptUnresolved();
                resetCheckoutIdempotencyKey(true);
                showStkStatus(data.message || 'Payment confirmed! Opening receipt...', 'success', data.receipt_url);
                window.ActionButtonStates?.success(fetchStkBtn, 'Payment Confirmed');
                setTimeout(() => { window.location.href = data.receipt_url; }, 600);
                return;
            }

            if (data.transaction_status === 'failed') {
                clearMpesaAttemptUnresolved();
                resetCheckoutIdempotencyKey(false);
                setSendStkLabel(true);
                window.ActionButtonStates?.failure(sendStkBtn, 'Retry STK Push');
                continueNextOrderBtn.style.display = 'none';
                showStkStatus(data.message || 'Payment failed. You can resend the STK prompt.', 'error');
                window.ActionButtonStates?.success(fetchStkBtn, 'Status Checked', false);
                refreshHeldOrders().catch(() => {});
                return;
            }

            if (res.status >= 400 || data.found === false) {
                showStkStatus(data.message || 'No confirmed payment found yet.', 'warning');
                window.ActionButtonStates?.reset(fetchStkBtn);
                return;
            }

            showStkStatus(data.message || 'Still waiting for M-Pesa confirmation.', 'warning');
            window.ActionButtonStates?.reset(fetchStkBtn);
        } catch (err) {
            showStkStatus('Could not check M-Pesa status right now. Try again shortly.', 'error');
            window.ActionButtonStates?.failure(fetchStkBtn, 'Try Again');
        } finally {
            if (fetchStkBtn.dataset.actionState === 'loading') window.ActionButtonStates?.reset(fetchStkBtn);
        }
    });

    submitSaleBtn.addEventListener('click', async function () {
        const totals = calculateTotals();
        const tendered = parseFloat(tenderAmount.value) || 0;

        if (tendered < totals.grand && paymentMethod.value === 'cash') {
            alert('Tendered cash is less than the grand total amount.');
            return;
        }
        if (paymentMethod.value === 'split') {
            alert('Send and confirm the M-Pesa prompt to complete a split payment.');
            return;
        }

        window.ActionButtonStates?.start(submitSaleBtn, 'Processing Sale…');

        const payload = {
            held_order_id: activeHeldOrderId,
            shift_id: shiftId,
            shop_id: shopId,
            register_id: parseInt(document.getElementById('register-select').value),
            dining_table_id: tableSelect ? (tableSelect.value ? parseInt(tableSelect.value) : null) : null,
            items: cart.map(i => ({
                product_id: i.id,
                quantity: i.qty,
                batch_id: i.batch_id ?? null,
                prescription_id: i.prescription_id,
                pharmacist_user_id: i.pharmacist_user_id,
                discount: i.discount || 0,
            })),
            payments: [{
                method: paymentMethod.value,
                amount: paymentMethod.value === 'cash' ? tendered : totals.grand,
                reference: document.getElementById('payment-ref')?.value || null
            }]
        };

        @if($mode === 'salon')
        payload.notes = salonSaleNotes();
        @endif

        try {
            const res = await fetch("{{ route('tenant.pos.process') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                    'Accept': 'application/json',
                    'Idempotency-Key': getCheckoutIdempotencyKey()
                },
                body: JSON.stringify(payload)
            });

            const data = await res.json();
            if (data.success) {
                window.ActionButtonStates?.success(submitSaleBtn, 'Sale Completed ✓');
                clearMpesaAttemptUnresolved();
                resetCheckoutIdempotencyKey(true);
                window.location.href = `/tenant/pos/receipt/${data.sale_id}`;
            } else {
                alert('Sale failed: ' + (data.message || 'Unknown error'));
                window.ActionButtonStates?.failure(submitSaleBtn, 'Try Again');
            }
        } catch (e) {
            alert('Sale processing failed.');
            window.ActionButtonStates?.failure(submitSaleBtn, 'Try Again');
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
    const moduleShopId = {{ (int) $openShift->shop_id }};
    const startUrl = @json(route('tenant.pos.mpesa.module-stk-push'));
    const statusTemplate = @json(route('tenant.pos.mpesa.status', ['transaction' => '__TRANSACTION__']));
    const fetchUrl = @json(route('tenant.pos.mpesa.fetch'));
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    document.querySelectorAll('form[data-mpesa-purpose]').forEach(function (form) {
        const method = form.querySelector('[name="payment_method"], [name="method"]');
        const submitButton = form.querySelector('button[type="submit"], input[type="submit"]');
        if (!method || !submitButton) return;

        const splitBox = form.querySelector('[data-split-box]');
        const cashInput = form.querySelector('[name="cash_amount"]');
        const splitSummary = form.querySelector('[data-split-summary]');

        const panel = document.createElement('div');
        panel.hidden = true;
        panel.style.cssText = 'display:none; margin-top:12px; padding:14px; border-radius:8px; background:transparent; box-shadow: var(--shadow-sm);';
        panel.innerHTML = '<label style="display:block;font-weight:600;margin-bottom:6px">M-Pesa phone number</label><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><input type="tel" name="stk_phone" autocomplete="tel" placeholder="0712345678" style="flex:1 1 180px;min-width:0"/><button type="button" data-send-stk class="btn btn-primary">Send STK Push</button><button type="button" data-fetch-stk class="btn btn-secondary">Fetch Status</button></div><div style="margin-top:8px"><input type="text" name="manual_mpesa_ref" placeholder="Already paid manually? Enter M-Pesa Ref (e.g. QDF8912KLM) &amp; click Fetch Status" style="width:100%;font-size:12.5px"/></div><p data-stk-status role="status" aria-live="polite" style="display:none;margin:8px 0 0;padding:8px 10px;border-radius:6px;font-size:13px"></p>';
        form.appendChild(panel);

        const phoneInput = panel.querySelector('[name="stk_phone"]');
        const manualRefInput = panel.querySelector('[name="manual_mpesa_ref"]');
        const sendButton = panel.querySelector('[data-send-stk]');
        const fetchButton = panel.querySelector('[data-fetch-stk]');
        const status = panel.querySelector('[data-stk-status]');
        const moduleKeyStorage = `blepos:module-stk:${moduleShopId}:${form.dataset.mpesaPurpose}`;
        let activeTransactionId = '';
        let confirmedTransactionId = '';
        let active = false;

        function moduleIdempotencyKey() {
            let key = sessionStorage.getItem(moduleKeyStorage);
            if (!key) {
                key = crypto.randomUUID();
                sessionStorage.setItem(moduleKeyStorage, key);
            }
            return key;
        }

        function clearModuleIdempotencyKey() {
            sessionStorage.removeItem(moduleKeyStorage);
        }

        function resetConfirmedTransaction() {
            activeTransactionId = '';
            confirmedTransactionId = '';
            const existing = form.querySelector('[name="mpesa_transaction_id"]');
            if (existing) existing.remove();
            clearModuleIdempotencyKey();
            sendButton.textContent = 'Send STK Push';
            sendButton.disabled = false;
        }

        function showStatus(message, tone = 'info') {
            const palette = {
                info: { bg: '#f4f4f5', color: '#334155' },
                success: { bg: '#dcfce7', color: '#166534' },
                warning: { bg: '#fef3c7', color: '#92400e' },
                error: { bg: '#fee2e2', color: '#991b1b' },
            }[tone] || { bg: '#f4f4f5', color: '#334155' };
            status.textContent = message;
            status.style.display = 'block';
            status.style.background = palette.bg;
            status.style.color = palette.color;
        }

        function completeWithConfirmedTransaction(transactionId, receiptCode = null) {
            clearModuleIdempotencyKey();
            confirmedTransactionId = String(transactionId);
            let transactionInput = form.querySelector('[name="mpesa_transaction_id"]');
            if (!transactionInput) {
                transactionInput = document.createElement('input');
                transactionInput.type = 'hidden';
                transactionInput.name = 'mpesa_transaction_id';
                form.appendChild(transactionInput);
            }
            transactionInput.value = confirmedTransactionId;
            submitButton.disabled = false;
            const refSuffix = receiptCode ? ` (M-Pesa Ref: ${receiptCode})` : '';
            showStatus(`Payment confirmed${refSuffix}! Issuing the receipt…`, 'success');
            setTimeout(() => form.requestSubmit(), 450);
        }

        function resolveTotalAmount() {
            const directField = form.querySelector('[name="amount"], [name="fee"], [name="deposit_amount"]');
            if (directField) {
                const parsed = parseFloat(directField.value || '0');
                return Number.isFinite(parsed) ? parsed : 0;
            }
            const planSelect = form.querySelector('[name="plan_id"]');
            const selected = planSelect?.selectedOptions?.[0];
            const parsed = parseFloat(selected?.dataset?.price || '0');
            return Number.isFinite(parsed) ? parsed : 0;
        }

        function updateSplitSummary() {
            if (!splitSummary) return;
            if (method.value !== 'split') {
                splitSummary.textContent = '';
                return;
            }
            const total = resolveTotalAmount();
            const cash = parseFloat(cashInput?.value || '0');
            if (!Number.isFinite(total) || total <= 0) {
                splitSummary.textContent = 'Select a plan or enter an amount to calculate split balance.';
                return;
            }
            const safeCash = Number.isFinite(cash) ? cash : 0;
            const remaining = Math.max(0, total - safeCash);
            splitSummary.textContent = `Cash: KES ${safeCash.toFixed(2)} · M-Pesa prompt: KES ${remaining.toFixed(2)}`;
        }

        function syncPaymentControls() {
            const isSplit = method.value === 'split';
            const isMpesa = method.value === 'mpesa' || isSplit;
            if (splitBox) {
                splitBox.style.display = isSplit ? 'block' : 'none';
            }
            if (cashInput) {
                cashInput.required = isSplit;
                if (!isSplit) cashInput.value = '';
            }
            updateSplitSummary();
            panel.hidden = !isMpesa;
            panel.style.display = isMpesa ? 'block' : 'none';
            submitButton.disabled = isMpesa && !confirmedTransactionId;
            submitButton.title = isMpesa ? 'Send and confirm the M-Pesa payment before issuing the receipt.' : '';
        }

        method.addEventListener('change', function () {
            resetConfirmedTransaction();
            syncPaymentControls();
        });
        form.querySelectorAll('[name="amount"], [name="cash_amount"], [name="plan_id"], [name="member_id"], [name="fee"], [name="deposit_amount"]').forEach(function (field) {
            field.addEventListener('input', function () {
                resetConfirmedTransaction();
                syncPaymentControls();
            });
            field.addEventListener('change', function () {
                resetConfirmedTransaction();
                syncPaymentControls();
            });
        });
        syncPaymentControls();

        form.addEventListener('submit', function (event) {
            if ((method.value !== 'mpesa' && method.value !== 'split') || confirmedTransactionId) return;
            event.preventDefault();
            showStatus('Use Send STK Push (or Fetch Status for manual payments) before issuing the receipt.', 'warning');
        });

        async function waitForConfirmation(transactionId) {
            activeTransactionId = String(transactionId);
            const statusUrl = statusTemplate.replace('__TRANSACTION__', encodeURIComponent(transactionId));
            const deadline = Date.now() + 5 * 60 * 1000;
            while (Date.now() < deadline) {
                await new Promise(resolve => setTimeout(resolve, 2000));
                const response = await fetch(statusUrl, { headers: { 'Accept': 'application/json' } });
                if (!response.ok) continue;
                const result = await response.json();
                if (result.transaction_status === 'confirmed') return result;
                if (['failed', 'timed_out'].includes(result.transaction_status)) {
                    const detail = result.result_description ? ` (${result.result_description})` : '';
                    if (result.transaction_status === 'failed') {
                        clearModuleIdempotencyKey();
                        sendButton.textContent = 'Resend STK Prompt';
                        sendButton.disabled = false;
                    }
                    showStatus(
                        result.transaction_status === 'timed_out'
                            ? `M-Pesa confirmation timed out${detail}. Click Fetch Status to query Safaricom before retrying.`
                            : `M-Pesa payment failed${detail}. Click Resend STK Prompt to try again, or Fetch Status if paid manually.`,
                        result.transaction_status === 'timed_out' ? 'warning' : 'error'
                    );
                    return null;
                }
            }
            showStatus('Still waiting for Safaricom. Click Fetch Status to check payment directly before retrying.', 'warning');
            return null;
        }

        sendButton.addEventListener('click', async function () {
            if (active || !form.reportValidity()) return;
            const phone = phoneInput.value.trim();
            if (!phone) {
                phoneInput.focus();
                showStatus('Enter the phone that should receive the M-Pesa prompt.', 'error');
                return;
            }
            if (method.value === 'split') {
                const total = resolveTotalAmount();
                const cash = parseFloat(cashInput?.value || '0');
                const mpesa = total - cash;
                if (!Number.isFinite(cash) || cash <= 0 || mpesa <= 0) {
                    cashInput?.focus();
                    showStatus('Enter a cash portion greater than zero and less than the total amount.', 'error');
                    return;
                }
                if (Math.abs(mpesa - Math.round(mpesa)) > 0.00001) {
                    cashInput?.focus();
                    showStatus('The remaining M-Pesa amount must be a whole number of shillings.', 'error');
                    return;
                }
            }

            const payload = Object.fromEntries(new FormData(form).entries());
            delete payload.stk_phone;
            delete payload.mpesa_transaction_id;
            delete payload.manual_mpesa_ref;
            if (method.value !== 'split') delete payload.cash_amount;
            active = true;
            sendButton.disabled = true;
            showStatus('Sending the STK prompt…', 'info');

            try {
                const response = await fetch(startUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'Accept': 'application/json',
                        'Idempotency-Key': moduleIdempotencyKey(),
                    },
                    body: JSON.stringify({ operation: form.dataset.mpesaPurpose, phone_number: phone, payload })
                });
                const result = await response.json();
                if (result.transaction_id) activeTransactionId = String(result.transaction_id);
                if (!result.transaction_id || !['initiated', 'unknown', 'confirmed'].includes(result.status)) {
                    if (result.status === 'failed' || (response.status === 422 && !result.transaction_id)) {
                        clearModuleIdempotencyKey();
                        sendButton.textContent = 'Resend STK Prompt';
                    }
                    showStatus(result.message || result.customer_message || 'M-Pesa request could not be started.', 'error');
                    return;
                }

                let confirmedResult = result.status === 'confirmed' ? result : null;
                if (!confirmedResult) {
                    showStatus(`Prompt for KES ${result.amount} sent. Waiting for customer approval (or click Fetch Status)…`, 'info');
                    confirmedResult = await waitForConfirmation(result.transaction_id);
                    if (!confirmedResult) return;
                }

                completeWithConfirmedTransaction(result.transaction_id, confirmedResult.provider_receipt || null);
            } catch (error) {
                showStatus('Could not check M-Pesa status. Click Fetch Status before retrying.', 'error');
            } finally {
                active = false;
                if (!confirmedTransactionId) sendButton.disabled = false;
            }
        });

        fetchButton.addEventListener('click', async function () {
            const manualRef = (manualRefInput?.value || '').trim();
            if (!activeTransactionId && !manualRef) {
                showStatus('Send an STK Push first or enter a manual M-Pesa receipt code before clicking Fetch Status.', 'warning');
                return;
            }

            const total = resolveTotalAmount();
            const cash = method.value === 'split' ? (parseFloat(cashInput?.value || '0') || 0) : 0;
            const expectedAmount = Math.max(0, total - cash);

            fetchButton.disabled = true;
            showStatus('Checking M-Pesa payment status with Safaricom…', 'info');
            try {
                const response = await fetch(fetchUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        transaction_id: activeTransactionId ? Number(activeTransactionId) : null,
                        operation: form.dataset.mpesaPurpose,
                        amount: expectedAmount,
                        reference: manualRef || null,
                    }),
                });
                const result = await response.json();
                if (result.transaction_id) activeTransactionId = String(result.transaction_id);

                if (result.transaction_status === 'confirmed' && result.transaction_id) {
                    completeWithConfirmedTransaction(result.transaction_id, result.provider_receipt || null);
                    return;
                }

                if (result.transaction_status === 'failed') {
                    clearModuleIdempotencyKey();
                    sendButton.textContent = 'Resend STK Prompt';
                    sendButton.disabled = false;
                    showStatus(result.message || 'M-Pesa payment failed. Click Resend STK Prompt to try again.', 'error');
                    return;
                }

                showStatus(result.message || 'Still awaiting M-Pesa confirmation.', response.status >= 400 || result.found === false ? 'warning' : 'info');
            } catch (error) {
                showStatus('Could not check M-Pesa status right now. Try again shortly.', 'error');
            } finally {
                fetchButton.disabled = false;
            }
        });
    });
})();
</script>
@endif
@endpush
