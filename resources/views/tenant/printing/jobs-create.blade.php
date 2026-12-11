@extends('tenant.layout')
@section('title', 'New Print Work Order')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">New Print Work Order</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Prices are computed strictly server-side from your active rate card.</p>
    </div>
    <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Back to Jobs</a>
</div>

@if($errors->any())
    <div class="alert alert-danger">
        <ul style="margin: 0; padding-left: 18px;">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif

<form id="print-intake-form" method="POST" action="{{ route('tenant.printing.jobs.store') }}" style="display: flex; flex-direction: column; gap: 16px;">
    @csrf
    <div class="card" style="display: flex; flex-wrap: wrap; gap: 16px;">
        <div style="flex: 1 1 100%; font-weight: 700; font-size: 15px;">1. Client &amp; Job Details</div>
        <div style="flex: 1 1 280px;">
            <x-input type="select" id="intake-client-id" name="client_id" label="Existing Client (or leave blank for new)" onchange="toggleNewClient()">
                <option value="">— Create New Client Inline —</option>
                @foreach($clients as $c)
                    <option value="{{ $c->id }}" @selected(old('client_id') == $c->id)>{{ $c->name }} ({{ $c->phone }})</option>
                @endforeach
            </x-input>
        </div>
        <div id="new-client-fields" style="flex: 2 1 420px; display: flex; flex-wrap: wrap; gap: 12px;">
            <div style="flex: 1 1 180px;"><x-input type="text" name="client_name" label="Client Name" value="{{ old('client_name') }}" /></div>
            <div style="flex: 1 1 160px;"><x-input type="tel" name="client_phone" label="Client Phone (07...)" value="{{ old('client_phone') }}" /></div>
            <div style="flex: 1 1 160px;"><x-input type="text" name="client_company" label="Company (Optional)" value="{{ old('client_company') }}" /></div>
        </div>
        <div style="flex: 1 1 280px;"><x-input type="text" name="title" label="Work Order Title" value="{{ old('title') }}" required /></div>
        <div style="flex: 1 1 220px;"><x-input type="datetime-local" id="intake-deadline" name="deadline_at" label="Deadline" value="{{ old('deadline_at') }}" onchange="previewServerQuote()" /></div>
        <div style="flex: 1 1 140px; display: flex; align-items: center; padding-top: 8px;">
            <label style="display: inline-flex; align-items: center; gap: 8px; font-weight: 600; cursor: pointer;">
                <input type="checkbox" id="intake-rush" name="rush" value="1" @checked(old('rush')) onchange="previewServerQuote()">
                Rush Order
            </label>
        </div>
        <div style="flex: 1 1 100%;"><x-input type="textarea" name="notes" label="Notes" value="{{ old('notes') }}" /></div>
    </div>

    <div class="card" style="display: flex; flex-direction: column; gap: 14px;">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
            <div style="font-weight: 700; font-size: 15px;">2. Line Items &amp; Specifications</div>
            <button type="button" class="btn btn-sm btn-secondary" onclick="addPrintItem()">+ Add Item</button>
        </div>
        <div id="items-container" style="display: flex; flex-direction: column; gap: 14px;"></div>

        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; padding-top: 10px;">
            <button type="button" id="refresh-print-quote" class="btn btn-secondary" onclick="previewServerQuote(true)">Refresh Server Quote</button>
            <div style="font-size: 18px; font-weight: 700; color: var(--clr-green);">
                Estimated Total: KES <span id="quote-total-preview">0.00</span>
            </div>
        </div>
        <div id="quote-preview-error" style="font-size: 13px; color: var(--clr-red); display: none;"></div>
    </div>

    <div style="display: flex; justify-content: flex-end; gap: 10px;">
        <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Cancel</a>
        <button type="submit" class="btn btn-primary">Create Work Order</button>
    </div>
</form>

<script>
const quoteUrl = @json(route('tenant.printing.jobs.quote.preview'));
const designFeesByType = @json($designFeesByType ?? []);
const pricingModelsByType = @json($pricingModelsByType ?? []);
const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
let itemIndex = 0;

function toggleNewClient() {
    const sel = document.getElementById('intake-client-id');
    const wrap = document.getElementById('new-client-fields');
    if (sel && wrap) wrap.style.display = sel.value ? 'none' : 'flex';
}

function specFieldsFor(type, idx) {
    const isAreaPriced = ['banner', 'poster', 'sticker', 'printing', 'mounting'].includes(type) || pricingModelsByType[type] === 'per_sqm';
    if (isAreaPriced) {
        return `
            <div style="flex:1 1 110px;"><label style="font-size:12px;">Width (cm)</label><input type="number" name="items[${idx}][specs][width_cm]" value="200" min="1" class="ui-plain-input" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"></div>
            <div style="flex:1 1 110px;"><label style="font-size:12px;">Height (cm)</label><input type="number" name="items[${idx}][specs][height_cm]" value="100" min="1" class="ui-plain-input" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"></div>
            ${type === 'banner' ? `
            <div style="flex:1 1 130px;"><label style="font-size:12px;">Material</label><select name="items[${idx}][specs][material]" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"><option value="vinyl">Vinyl</option><option value="mesh">Mesh</option><option value="canvas">Canvas</option></select></div>
            ` : ''}
            ${['banner', 'poster', 'printing'].includes(type) || pricingModelsByType[type] === 'per_sqm' ? `
            <div style="flex:1 1 120px;"><label style="font-size:12px;">Sides</label><select name="items[${idx}][specs][sides]" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"><option value="single">Single</option><option value="double">Double</option></select></div>
            <label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" name="items[${idx}][specs][finishing][]" value="mounting" onchange="previewServerQuote()"> Include mounting</label>
            ` : ''}
        `;
    }
    if (type === 'tshirt') {
        return `
            <div style="flex:1 1 100px;"><label style="font-size:12px;">Size</label><select name="items[${idx}][specs][size]" style="width:100%;padding:8px;border-radius:8px;"><option>S</option><option>M</option><option selected>L</option><option>XL</option><option>XXL</option></select></div>
            <div style="flex:1 1 120px;"><label style="font-size:12px;">Method</label><select name="items[${idx}][specs][method]" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"><option value="dtf">DTF</option><option value="screen">Screen</option><option value="sublimation">Sublimation</option></select></div>
        `;
    }
    if (type === 'business_card') {
        return `
            <div style="flex:1 1 110px;"><label style="font-size:12px;">Finish</label><select name="items[${idx}][specs][finish]" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"><option value="matte">Matte</option><option value="gloss">Gloss</option></select></div>
            <div style="flex:1 1 110px;"><label style="font-size:12px;">Sides</label><select name="items[${idx}][specs][sides]" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"><option value="1">1 Side</option><option value="2">2 Sides</option></select></div>
        `;
    }
    return '';
}

function addPrintItem() {
    const idx = itemIndex++;
    const container = document.getElementById('items-container');
    const row = document.createElement('div');
    row.className = 'card';
    row.style.cssText = 'display:flex;flex-wrap:wrap;gap:12px;padding:14px;';
    row.innerHTML = `
        <div style="flex:1 1 150px;">
            <label style="font-size:12px;">Item Type</label>
            <select name="items[${idx}][item_type]" onchange="updateItemSpecs(${idx}, this.value)" style="width:100%;padding:8px;border-radius:8px;">
                @foreach($itemTypes as $t)
                    <option value="{{ $t }}">{{ ucwords(str_replace('_', ' ', $t)) }}</option>
                @endforeach
            </select>
        </div>
        <div style="flex:2 1 220px;">
            <label style="font-size:12px;">Description</label>
            <input type="text" name="items[${idx}][description]" value="Print item" required style="width:100%;padding:8px;border-radius:8px;">
        </div>
        <div style="flex:1 1 90px;">
            <label style="font-size:12px;">Qty</label>
            <input type="number" name="items[${idx}][quantity]" value="1" min="1" required onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;">
        </div>
        <div style="flex:1 1 170px;">
            <label style="font-size:12px;">Artwork / Design</label>
            <select name="items[${idx}][artwork_status]" onchange="toggleItemDesignFee(${idx}, this.value)" style="width:100%;padding:8px;border-radius:8px;">
                <option value="client_provided">Client Provided (No Design Fee)</option>
                <option value="design_needed">Design Needed (+ Graphic Design Fee)</option>
            </select>
        </div>
        <div id="design-fee-wrap-${idx}" style="flex:1 1 140px;display:none;">
            <label style="font-size:12px;">Design Fee (KES)</label>
            <input type="number" id="design-fee-input-${idx}" name="items[${idx}][design_fee_kes]" value="${designFeesByType['banner'] ?? 500}" min="0" step="0.01" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;">
        </div>
        <div id="specs-wrap-${idx}" style="flex:1 1 100%;display:flex;flex-wrap:wrap;gap:12px;">
            ${specFieldsFor('banner', idx)}
        </div>
    `;
    container.appendChild(row);
    previewServerQuote();
}

function updateItemSpecs(idx, type) {
    const wrap = document.getElementById('specs-wrap-' + idx);
    if (wrap) wrap.innerHTML = specFieldsFor(type, idx);
    const feeInput = document.getElementById('design-fee-input-' + idx);
    if (feeInput && designFeesByType[type] !== undefined) {
        feeInput.value = designFeesByType[type];
    }
    previewServerQuote();
}

function toggleItemDesignFee(idx, status) {
    const wrap = document.getElementById('design-fee-wrap-' + idx);
    if (wrap) wrap.style.display = status === 'design_needed' ? 'block' : 'none';
    previewServerQuote();
}

async function previewServerQuote(showButtonState = false) {
    const form = document.getElementById('print-intake-form');
    const errEl = document.getElementById('quote-preview-error');
    const totalEl = document.getElementById('quote-total-preview');
    const button = document.getElementById('refresh-print-quote');
    if (showButtonState) window.ActionButtonStates?.start(button, 'Refreshing quote…');
    const fd = new FormData(form);

    // Build items array from form data
    const itemsMap = {};
    for (const [k, v] of fd.entries()) {
        const m = k.match(/^items\[(\d+)\]\[([^\]]+)\](?:\[([^\]]+)\])?$/);
        if (!m) continue;
        const [, idx, field, sub] = m;
        itemsMap[idx] = itemsMap[idx] || { specs: {} };
        if (field === 'specs' && sub) {
            itemsMap[idx].specs[sub] = v;
        } else {
            itemsMap[idx][field] = v;
        }
    }
    const items = Object.values(itemsMap);
    if (!items.length) {
        if (showButtonState) window.ActionButtonStates?.failure(button, 'Add an item first');
        return;
    }

    try {
        const res = await fetch(quoteUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            body: JSON.stringify({
                rush: document.getElementById('intake-rush')?.checked || false,
                deadline_at: document.getElementById('intake-deadline')?.value || null,
                items: items,
            }),
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            errEl.textContent = data.message || 'Unable to compute quote.';
            errEl.style.display = 'block';
            if (showButtonState) window.ActionButtonStates?.failure(button, 'Try Again');
            return;
        }
        errEl.style.display = 'none';
        totalEl.textContent = data.quoted_total_kes;
        if (showButtonState) window.ActionButtonStates?.success(button, 'Quote Updated', false);
    } catch (e) {
        if (showButtonState) window.ActionButtonStates?.failure(button, 'Try Again');
        errEl.textContent = 'Unable to refresh the quote. Check your connection and try again.';
        errEl.style.display = 'block';
    }
}

toggleNewClient();
addPrintItem();
</script>
@endsection
