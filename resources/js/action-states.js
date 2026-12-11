/** Shared feedback for server-backed form actions and custom async controls. */
(function () {
    'use strict';

    const snapshots = new WeakMap();
    const pendingForms = new WeakSet();
    const pendingActionKey = 'blepos:pending-server-action';
    const completedActionsKey = 'blepos:completed-server-actions';

    function icon(kind) {
        const span = document.createElement('span');
        span.className = `action-state-icon action-state-icon--${kind}`;
        span.setAttribute('aria-hidden', 'true');
        if (kind === 'loading') span.innerHTML = '<svg viewBox="0 0 20 20"><circle cx="10" cy="10" r="7"/></svg>';
        else span.textContent = kind === 'success' ? '✓' : kind === 'error' ? '!' : '';
        return span;
    }

    function labelOf(button) {
        if (!button) return 'Submit';
        if (button instanceof HTMLInputElement) return button.dataset.actionLabel || button.value.trim() || 'Submit';
        return button.dataset.actionLabel || button.textContent.trim() || 'Submit';
    }

    function pendingLabel(button) {
        if (button.dataset.pendingLabel) return button.dataset.pendingLabel;
        const base = labelOf(button).replace(/\s+/g, ' ').trim();
        const [first, ...rest] = base.split(' ');
        const verbs = {
            save: 'Saving', update: 'Updating', delete: 'Deleting', remove: 'Removing', create: 'Creating',
            add: 'Adding', send: 'Sending', start: 'Starting', run: 'Running', retry: 'Retrying',
            approve: 'Approving', complete: 'Completing', mark: 'Marking', record: 'Recording',
            submit: 'Submitting', publish: 'Publishing', assign: 'Assigning', suspend: 'Suspending',
            activate: 'Activating', deactivate: 'Deactivating', apply: 'Applying', archive: 'Archiving',
            queue: 'Queuing', confirm: 'Confirming', cancel: 'Cancelling', pay: 'Processing payment',
            refund: 'Refunding', verify: 'Verifying', test: 'Testing', reconcile: 'Reconciling',
        };
        const verb = verbs[first?.toLowerCase()];
        return verb ? `${verb}${first.toLowerCase() === 'pay' ? '' : rest.length ? ` ${rest.join(' ')}` : ''}…` : `${base}…`;
    }

    function set(button, state, label, disable) {
        if (!button) return;
        if (!snapshots.has(button)) snapshots.set(button, {
            html: button instanceof HTMLInputElement ? null : button.innerHTML,
            value: button instanceof HTMLInputElement ? button.value : null,
            disabled: button.disabled,
        });
        if (button instanceof HTMLInputElement) {
            button.value = label;
            button.dataset.actionState = state;
            button.setAttribute('aria-busy', state === 'loading' ? 'true' : 'false');
            button.disabled = Boolean(disable);
            return;
        }
        button.replaceChildren(icon(state));
        const text = document.createElement('span');
        text.textContent = label;
        button.append(text);
        button.dataset.actionState = state;
        button.setAttribute('aria-busy', state === 'loading' ? 'true' : 'false');
        button.disabled = Boolean(disable);
    }

    const api = {
        start(button, label) { set(button, 'loading', label || button?.dataset.pendingLabel || `${labelOf(button)}…`, true); },
        success(button, label, terminal = true) { set(button, 'success', label || button?.dataset.successLabel || 'Completed', terminal); },
        failure(button, label) { set(button, 'error', label || button?.dataset.retryLabel || 'Try Again', false); },
        reset(button) {
            const original = snapshots.get(button);
            if (!button || !original) return;
            if (button instanceof HTMLInputElement) button.value = original.value;
            else button.innerHTML = original.html;
            button.disabled = original.disabled;
            button.removeAttribute('aria-busy');
            delete button.dataset.actionState;
            snapshots.delete(button);
        },
    };
    window.ActionButtonStates = api;

    // A redirect is the response for native forms. Reapply a terminal state only
    // when the server rendered its success/error feedback and the same action is
    // still present on the returned page.
    try {
        const pending = JSON.parse(sessionStorage.getItem(pendingActionKey) || 'null');
        if (pending) {
            const feedback = document.querySelector('.alert-success, .alert-danger');
            const matchingForm = Array.from(document.forms).find(form => {
                try { return new URL(form.action, location.href).href === pending.action && form.method.toLowerCase() === pending.method; } catch { return false; }
            });
            if (feedback && matchingForm) {
                const button = matchingForm.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
                if (feedback.classList.contains('alert-success')) {
                    const label = button?.dataset.successLabel || 'Completed Successfully';
                    api.success(button, label);
                    const completed = JSON.parse(sessionStorage.getItem(completedActionsKey) || '{}');
                    completed[pending.action + '|' + pending.method] = label;
                    sessionStorage.setItem(completedActionsKey, JSON.stringify(completed));
                    matchingForm.addEventListener('input', () => clearCompletedAction(pending.action, pending.method, button), { once: true });
                    matchingForm.addEventListener('change', () => clearCompletedAction(pending.action, pending.method, button), { once: true });
                } else {
                    api.failure(button, button?.dataset.retryLabel || 'Try Again');
                }
            }
            sessionStorage.removeItem(pendingActionKey);
        }
        const completed = JSON.parse(sessionStorage.getItem(completedActionsKey) || '{}');
        for (const form of document.forms) {
            let key;
            try { key = new URL(form.action, location.href).href + '|' + form.method.toLowerCase(); } catch { continue; }
            if (!completed[key]) continue;
            const button = form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
            api.success(button, button?.dataset.successLabel || completed[key]);
            const clear = () => clearCompletedAction(key.slice(0, key.lastIndexOf('|')), key.slice(key.lastIndexOf('|') + 1), button);
            form.addEventListener('input', clear, { once: true });
            form.addEventListener('change', clear, { once: true });
        }
    } catch (_) {
        sessionStorage.removeItem(pendingActionKey);
    }

    function clearCompletedAction(action, method, button) {
        const completed = JSON.parse(sessionStorage.getItem(completedActionsKey) || '{}');
        delete completed[action + '|' + method];
        sessionStorage.setItem(completedActionsKey, JSON.stringify(completed));
        api.reset(button);
    }

    // Native POST/PUT/PATCH/DELETE forms share the same immediate pending state.
    // A full response reloads from backend state (success flash, changed status, or validation errors).
    document.addEventListener('submit', function (event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented || form.dataset.skipActionState !== undefined) return;
        if ((form.method || 'get').toLowerCase() === 'get' || form.target === '_blank') return;
        if (pendingForms.has(form)) { event.preventDefault(); return; }

        const submitter = event.submitter instanceof HTMLButtonElement || event.submitter instanceof HTMLInputElement ? event.submitter : null;
        if (submitter?.name && !submitter.disabled) {
            const hidden = document.createElement('input');
            hidden.type = 'hidden'; hidden.name = submitter.name; hidden.value = submitter.value;
            hidden.dataset.actionSubmitter = 'true'; form.append(hidden);
        }

        pendingForms.add(form);
        form.dataset.actionPending = 'true';
        try {
            sessionStorage.setItem(pendingActionKey, JSON.stringify({ action: new URL(form.action, location.href).href, method: form.method.toLowerCase() }));
        } catch (_) {}
        const buttons = Array.from(form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]'));
        buttons.forEach(button => {
            set(button, 'loading', pendingLabel(button), true);
        });
    });

    // Restore transient states when a browser returns to a page from its back/forward cache.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        sessionStorage.removeItem(pendingActionKey);
        document.querySelectorAll('[data-action-pending="true"]').forEach(form => {
            form.removeAttribute('data-action-pending');
            pendingForms.delete(form);
            form.querySelectorAll('[data-action-state="loading"]').forEach(button => api.reset(button));
            form.querySelectorAll('[data-action-submitter="true"]').forEach(input => input.remove());
        });
    });
})();
