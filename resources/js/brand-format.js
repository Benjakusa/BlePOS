const brandPattern = /\b(?:SangoPOS|SANGOPOS|sangoPOS)\b/g;

function canonicalBrandText(value) {
    return value.replace(/\b(?:SangoPOS|SANGOPOS|sangoPOS)\b/g, 'sangoPOS');
}

function formatBrandTextNode(node) {
    const parent = node.parentElement;
    if (!parent || parent.closest('.sango-brand-sango, .sango-brand-pos, script, style, noscript, textarea, input, code, pre, svg, option')) {
        return;
    }

    const text = node.nodeValue;
    if (!brandPattern.test(text)) {
        brandPattern.lastIndex = 0;

        return;
    }
    brandPattern.lastIndex = 0;

    const fragment = document.createDocumentFragment();
    let lastIndex = 0;
    let match;

    while ((match = brandPattern.exec(text)) !== null) {
        fragment.append(document.createTextNode(text.slice(lastIndex, match.index)));

        const sango = document.createElement('span');
        sango.className = 'sango-brand-sango';
        sango.textContent = 'sango';
        fragment.append(sango);

        const pos = document.createElement('span');
        pos.className = 'sango-brand-pos';
        pos.textContent = 'POS';
        fragment.append(pos);

        lastIndex = brandPattern.lastIndex;
    }

    fragment.append(document.createTextNode(text.slice(lastIndex)));
    node.parentNode.replaceChild(fragment, node);
    brandPattern.lastIndex = 0;
}

function formatBrandText(root) {
    if (root.nodeType === Node.TEXT_NODE) {
        formatBrandTextNode(root);

        return;
    }

    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    const nodes = [];
    while (walker.nextNode()) nodes.push(walker.currentNode);
    nodes.forEach(formatBrandTextNode);
}

function normalizeBrandLabels() {
    document.title = canonicalBrandText(document.title);
    document.querySelectorAll('[aria-label], [alt], [title], [placeholder]').forEach((element) => {
        for (const attribute of ['aria-label', 'alt', 'title', 'placeholder']) {
            if (element.hasAttribute(attribute)) {
                element.setAttribute(attribute, canonicalBrandText(element.getAttribute(attribute)));
            }
        }
    });
}

function initializeBrandFormatting() {
    if (!document.body) return;

    formatBrandText(document.body);
    normalizeBrandLabels();

    const observer = new MutationObserver((records) => {
        records.forEach((record) => {
            if (record.type === 'characterData') {
                formatBrandTextNode(record.target);
            } else {
                record.addedNodes.forEach(formatBrandText);
            }
        });
        normalizeBrandLabels();
    });
    observer.observe(document.body, { childList: true, subtree: true, characterData: true });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializeBrandFormatting, { once: true });
} else {
    initializeBrandFormatting();
}
