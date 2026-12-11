<script>
const quoteUrl = @json(route('tenant.printing.jobs.quote.preview'));
const designFeesByType = @json($designFeesByType ?? []);
const pricingModelsByType = @json($pricingModelsByType ?? []);
const initialItemTypes = @json($itemTypes ?? []);
const initialItems = @json($initialItems ?? []);
const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
let itemIndex = 0;

let availableItemTypes = Array.from(new Set(
    (Array.isArray(initialItemTypes) ? initialItemTypes : [])
        .map(t => String(t || '').trim())
        .filter(Boolean)
));
if (!availableItemTypes.some(t => t.toLowerCase() === 'other')) {
    availableItemTypes.push('other');
}

function formatItemTypeLabel(type) {
    if (String(type).toLowerCase() === 'other') return 'Other (Add New Item Type)';
    return String(type).replace(/_/g, ' ').replace(/\b\w/g, ch => ch.toUpperCase());
}

function registerCustomItemType(rawName) {
    const cleaned = String(rawName || '').trim().slice(0, 32);
    if (!cleaned || cleaned.toLowerCase() === 'other') return null;
    if (!/^[A-Za-z0-9][A-Za-z0-9 _-]*$/.test(cleaned)) return null;

    const existing = availableItemTypes.find(t => t.toLowerCase() === cleaned.toLowerCase());
    if (existing) return existing;

    const otherIdx = availableItemTypes.findIndex(t => t.toLowerCase() === 'other');
    if (otherIdx >= 0) {
        availableItemTypes.splice(otherIdx, 0, cleaned);
    } else {
        availableItemTypes.push(cleaned);
    }
    syncAllItemTypeSelects();
    return cleaned;
}

function syncAllItemTypeSelects() {
    document.querySelectorAll('select[data-item-type-select]').forEach(sel => {
        const current = sel.value;
        sel.innerHTML = availableItemTypes.map(t => {
            const escaped = t.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
            return `<option value="${escaped}">${formatItemTypeLabel(t)}</option>`;
        }).join('');
        if (current && availableItemTypes.includes(current)) {
            sel.value = current;
        }
    });
}

function specFieldsFor(type, idx, specs = {}) {
    const isAreaPriced = ['banner', 'poster', 'sticker', 'printing', 'mounting'].includes(type) || pricingModelsByType[type] === 'per_sqm';
    const w = specs.width_cm ?? 200;
    const h = specs.height_cm ?? 100;
    const mat = specs.material ?? 'vinyl';
    const sides = specs.sides ?? 'single';
    const finishing = Array.isArray(specs.finishing) ? specs.finishing : [];
    if (isAreaPriced) {
        return `
            <div style="flex:1 1 110px;"><label style="font-size:12px;">Width (cm)</label><input type="number" name="items[${idx}][specs][width_cm]" value="${w}" min="1" class="ui-plain-input" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"></div>
            <div style="flex:1 1 110px;"><label style="font-size:12px;">Height (cm)</label><input type="number" name="items[${idx}][specs][height_cm]" value="${h}" min="1" class="ui-plain-input" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"></div>
            ${type === 'banner' ? `
            <div style="flex:1 1 130px;"><label style="font-size:12px;">Material</label><select name="items[${idx}][specs][material]" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"><option value="vinyl" ${mat === 'vinyl' ? 'selected' : ''}>Vinyl</option><option value="mesh" ${mat === 'mesh' ? 'selected' : ''}>Mesh</option><option value="canvas" ${mat === 'canvas' ? 'selected' : ''}>Canvas</option></select></div>
            ` : ''}
            ${['banner', 'poster', 'printing'].includes(type) || pricingModelsByType[type] === 'per_sqm' ? `
            <div style="flex:1 1 120px;"><label style="font-size:12px;">Sides</label><select name="items[${idx}][specs][sides]" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"><option value="single" ${sides === 'single' ? 'selected' : ''}>Single</option><option value="double" ${sides === 'double' ? 'selected' : ''}>Double</option></select></div>
            <label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" name="items[${idx}][specs][finishing][]" value="mounting" ${finishing.includes('mounting') ? 'checked' : ''} onchange="previewServerQuote()"> Include mounting</label>
            ` : ''}
        `;
    }
    if (type === 'tshirt') {
        const size = specs.size ?? 'L';
        const method = specs.method ?? 'dtf';
        return `
            <div style="flex:1 1 100px;"><label style="font-size:12px;">Size</label><select name="items[${idx}][specs][size]" style="width:100%;padding:8px;border-radius:8px;"><option ${size === 'S' ? 'selected' : ''}>S</option><option ${size === 'M' ? 'selected' : ''}>M</option><option ${size === 'L' ? 'selected' : ''}>L</option><option ${size === 'XL' ? 'selected' : ''}>XL</option><option ${size === 'XXL' ? 'selected' : ''}>XXL</option></select></div>
            <div style="flex:1 1 120px;"><label style="font-size:12px;">Method</label><select name="items[${idx}][specs][method]" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"><option value="dtf" ${method === 'dtf' ? 'selected' : ''}>DTF</option><option value="screen" ${method === 'screen' ? 'selected' : ''}>Screen</option><option value="sublimation" ${method === 'sublimation' ? 'selected' : ''}>Sublimation</option></select></div>
        `;
    }
    if (type === 'business_card') {
        const finish = specs.finish ?? 'matte';
        const cardSides = String(specs.sides ?? '1');
        return `
            <div style="flex:1 1 110px;"><label style="font-size:12px;">Finish</label><select name="items[${idx}][specs][finish]" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"><option value="matte" ${finish === 'matte' ? 'selected' : ''}>Matte</option><option value="gloss" ${finish === 'gloss' ? 'selected' : ''}>Gloss</option></select></div>
            <div style="flex:1 1 110px;"><label style="font-size:12px;">Sides</label><select name="items[${idx}][specs][sides]" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;"><option value="1" ${cardSides === '1' ? 'selected' : ''}>1 Side</option><option value="2" ${cardSides === '2' ? 'selected' : ''}>2 Sides</option></select></div>
        `;
    }
    return '';
}

function addPrintItem(preset = null) {
    commitAllPendingCustomItemTypes();
    const idx = itemIndex++;
    const container = document.getElementById('items-container');
    const chosenType = preset?.item_type ? (registerCustomItemType(preset.item_type) || preset.item_type) : (availableItemTypes[0] || 'banner');
    const description = preset?.description ?? 'Print item';
    const quantity = preset?.quantity ?? 1;
    const artworkStatus = preset?.artwork_status ?? 'client_provided';
    const designFeeKes = preset?.design_fee_kes ?? (designFeesByType[chosenType] ?? designFeesByType['other'] ?? 500);
    const specs = preset?.specs ?? {};

    const row = document.createElement('div');
    row.className = 'card';
    row.dataset.printItemRow = String(idx);
    row.style.cssText = 'display:flex;flex-wrap:wrap;gap:12px;padding:14px;';
    row.innerHTML = `
        <div style="flex:1 1 165px;">
            <label style="font-size:12px;">Item Type</label>
            <select id="item-type-select-${idx}" name="items[${idx}][item_type]" data-item-type-select="${idx}" onchange="handleItemTypeChange(${idx}, this.value)" style="width:100%;padding:8px;border-radius:8px;">
                ${availableItemTypes.map(t => `<option value="${t.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;')}" ${t === chosenType ? 'selected' : ''}>${formatItemTypeLabel(t)}</option>`).join('')}
            </select>
        </div>
        <div id="custom-type-wrap-${idx}" style="flex:1 1 190px;display:none;">
            <label style="font-size:12px;">Custom Item Name</label>
            <div style="display:flex;gap:6px;align-items:center;">
                <input type="text" id="custom-type-input-${idx}" name="items[${idx}][custom_item_type]" maxlength="32" placeholder="e.g. Roll-Up Stand" onkeydown="if(event.key==='Enter'){event.preventDefault();commitCustomItemType(${idx});}" onblur="commitCustomItemType(${idx})" style="flex:1;padding:8px;border-radius:8px;">
                <button type="button" class="btn btn-sm btn-secondary" onclick="commitCustomItemType(${idx})">Save</button>
            </div>
        </div>
        <div style="flex:2 1 220px;">
            <label style="font-size:12px;">Description</label>
            <input type="text" name="items[${idx}][description]" value="${String(description).replace(/"/g, '&quot;')}" required style="width:100%;padding:8px;border-radius:8px;">
        </div>
        <div style="flex:1 1 90px;">
            <label style="font-size:12px;">Qty</label>
            <input type="number" name="items[${idx}][quantity]" value="${quantity}" min="1" required onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;">
        </div>
        <div style="flex:1 1 170px;">
            <label style="font-size:12px;">Artwork / Design</label>
            <select name="items[${idx}][artwork_status]" onchange="toggleItemDesignFee(${idx}, this.value)" style="width:100%;padding:8px;border-radius:8px;">
                <option value="client_provided" ${artworkStatus === 'client_provided' ? 'selected' : ''}>Client Provided (No Design Fee)</option>
                <option value="design_needed" ${artworkStatus === 'design_needed' ? 'selected' : ''}>Design Needed (+ Graphic Design Fee)</option>
            </select>
        </div>
        <div id="design-fee-wrap-${idx}" style="flex:1 1 140px;display:${artworkStatus === 'design_needed' ? 'block' : 'none'};">
            <label style="font-size:12px;">Design Fee (KES)</label>
            <input type="number" id="design-fee-input-${idx}" name="items[${idx}][design_fee_kes]" value="${designFeeKes}" min="0" step="0.01" onchange="previewServerQuote()" style="width:100%;padding:8px;border-radius:8px;">
        </div>
        <div id="specs-wrap-${idx}" style="flex:1 1 100%;display:flex;flex-wrap:wrap;gap:12px;">
            ${specFieldsFor(chosenType, idx, specs)}
        </div>
    `;
    container.appendChild(row);
    previewServerQuote();
}

function handleItemTypeChange(idx, type) {
    const customWrap = document.getElementById('custom-type-wrap-' + idx);
    const customInput = document.getElementById('custom-type-input-' + idx);
    if (String(type).toLowerCase() === 'other') {
        if (customWrap) customWrap.style.display = 'block';
        if (customInput) {
            customInput.required = true;
            customInput.focus();
        }
    } else {
        if (customWrap) customWrap.style.display = 'none';
        if (customInput) {
            customInput.required = false;
            customInput.value = '';
        }
    }
    updateItemSpecs(idx, type);
}

function commitCustomItemType(idx) {
    const select = document.getElementById('item-type-select-' + idx);
    const customInput = document.getElementById('custom-type-input-' + idx);
    const customWrap = document.getElementById('custom-type-wrap-' + idx);
    if (!select || !customInput || select.value.toLowerCase() !== 'other') return;

    const registered = registerCustomItemType(customInput.value);
    if (!registered) return;

    select.value = registered;
    customInput.value = '';
    customInput.required = false;
    if (customWrap) customWrap.style.display = 'none';
    updateItemSpecs(idx, registered);
}

function commitAllPendingCustomItemTypes() {
    document.querySelectorAll('select[data-item-type-select]').forEach(sel => {
        commitCustomItemType(Number(sel.dataset.itemTypeSelect));
    });
}

function updateItemSpecs(idx, type) {
    const wrap = document.getElementById('specs-wrap-' + idx);
    if (wrap) wrap.innerHTML = specFieldsFor(type, idx);
    const feeInput = document.getElementById('design-fee-input-' + idx);
    if (feeInput) {
        if (designFeesByType[type] !== undefined) feeInput.value = designFeesByType[type];
        else if (designFeesByType['other'] !== undefined) feeInput.value = designFeesByType['other'];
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
    if (!form) return;
    if (showButtonState) window.ActionButtonStates?.start(button, 'Refreshing quote…');
    const fd = new FormData(form);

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

document.getElementById('print-intake-form')?.addEventListener('submit', () => {
    commitAllPendingCustomItemTypes();
});

if (Array.isArray(initialItems) && initialItems.length > 0) {
    initialItems.forEach(item => addPrintItem(item));
} else {
    addPrintItem();
}
</script>
