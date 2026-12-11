@php
    $popupPrefix = $isPlatform ?? false ? 'platform' : 'tenant';
    $popupUser = ($isPlatform ?? false) ? auth('platform')->user() : auth()->user();
    $initialPopups = collect();

    if ($popupUser) {
        $initialPopups = $popupUser->unreadNotifications()
            ->latest()
            ->limit(15)
            ->get()
            ->filter(fn ($item): bool => in_array($item->data['kind'] ?? null, ['support', 'announcement', 'audit_issue'], true))
            ->take(5)
            ->map(fn ($item): array => [
                'id' => $item->id,
                'kind' => $item->data['kind'] ?? 'general',
                'title' => $item->data['title'] ?? 'Notification',
                'message' => $item->data['message'] ?? '',
                'time' => $item->created_at?->diffForHumans() ?? 'Just now',
                'action_label' => $item->data['action_label'] ?? null,
                'severity' => $item->data['severity'] ?? null,
                'status' => $item->data['status'] ?? null,
                'shop_id' => $item->data['shop_id'] ?? null,
                'detected_at' => $item->data['detected_at'] ?? null,
                'read_url' => route("{$popupPrefix}.notifications.read", $item->id),
                'dismiss_url' => route("{$popupPrefix}.notifications.dismiss", $item->id),
            ])
            ->values();
    }
@endphp

@if($popupUser)
<div id="ble-notif-popup-backdrop" class="ble-popup-backdrop" role="dialog" aria-modal="true" aria-label="Important notifications" @if($initialPopups->isEmpty()) hidden @endif>
    <div id="ble-notif-popup-dialog" class="ble-popup-dialog">
        @foreach($initialPopups as $popup)
            @php
                $isAnnouncement = ($popup['kind'] ?? '') === 'announcement';
                $isAuditIssue = ($popup['kind'] ?? '') === 'audit_issue';
            @endphp
            <div class="ble-popup-card {{ $isAnnouncement ? 'kind-announcement' : ($isAuditIssue ? 'kind-audit' : 'kind-support') }}" data-popup-id="{{ $popup['id'] }}">
                <div class="ble-popup-header">
                    <span class="ble-popup-badge {{ $isAnnouncement ? 'announcement' : ($isAuditIssue ? 'audit' : 'support') }}">
                        <i class="bi {{ $isAnnouncement ? 'bi-megaphone-fill' : ($isAuditIssue ? 'bi-shield-exclamation' : 'bi-chat-dots-fill') }}"></i>
                        {{ $isAnnouncement ? 'Platform Announcement' : ($isAuditIssue ? 'Audit issue' : 'Support Ticket Feedback') }}
                    </span>
                    <button type="button"
                            class="ble-popup-close"
                            data-dismiss-url="{{ $popup['dismiss_url'] }}"
                            data-popup-dismiss
                            aria-label="Dismiss notification">
                        <i class="bi bi-x-lg"></i>
                    </button>
                </div>
                <div class="ble-popup-body">
                    <h3 class="ble-popup-title">{{ $popup['title'] }}</h3>
                    <p class="ble-popup-message">{{ $popup['message'] }}</p>
                    @if($isAuditIssue)
                        <p class="ble-popup-time">Severity: {{ ucfirst($popup['severity'] ?? 'high') }} · Status: {{ ucfirst(str_replace('_', ' ', $popup['status'] ?? 'open')) }}@if($popup['shop_id']) · Branch #{{ $popup['shop_id'] }}@endif · Detected {{ !empty($popup['detected_at']) ? \Illuminate\Support\Carbon::parse($popup['detected_at'])->format('d M Y, H:i') : $popup['time'] }}</p>
                    @endif
                    <div class="ble-popup-time">{{ $popup['time'] }}</div>
                </div>
                <div class="ble-popup-footer">
                    <button type="button"
                            class="btn btn-secondary btn-sm"
                            data-dismiss-url="{{ $popup['dismiss_url'] }}"
                            data-popup-dismiss>
                        Dismiss
                    </button>
                    <form method="post" action="{{ $popup['read_url'] }}" style="margin:0;">
                        @csrf
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="bi bi-box-arrow-up-right"></i>
                            {{ $isAnnouncement ? 'Read Announcement' : ($isAuditIssue ? ($popup['action_label'] ?: 'Investigate and Resolve') : 'View Ticket') }}
                        </button>
                    </form>
                </div>
            </div>
        @endforeach
    </div>
</div>

<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(function () {
    'use strict';

    const backdrop = document.getElementById('ble-notif-popup-backdrop');
    const dialog = document.getElementById('ble-notif-popup-dialog');
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const pollUrl = @json(route("{$popupPrefix}.notifications.poll"));
    const seenIds = new Set(Array.from(dialog?.querySelectorAll('[data-popup-id]') || []).map((card) => String(card.dataset.popupId)));
    let polling = false;

    function syncBellState(unreadCount) {
        document.querySelectorAll('[data-notif-bell]').forEach((bell) => {
            const icon = bell.querySelector('.notif-bell-icon');
            let badge = bell.querySelector('.notif-count-badge');

            if (unreadCount > 0) {
                bell.classList.add('has-unread');
                if (icon) {
                    icon.classList.remove('bi-bell');
                    icon.classList.add('bi-bell-fill');
                }
                if (!badge) {
                    badge = document.createElement('span');
                    badge.className = 'notif-count-badge';
                    badge.setAttribute('aria-label', 'Unread notifications');
                    bell.appendChild(badge);
                }
                badge.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
            } else {
                bell.classList.remove('has-unread');
                if (icon) {
                    icon.classList.remove('bi-bell-fill');
                    icon.classList.add('bi-bell');
                }
                if (badge) {
                    badge.remove();
                }
            }
        });
    }

    function checkBackdropVisibility() {
        if (!backdrop || !dialog) return;
        backdrop.hidden = dialog.querySelectorAll('.ble-popup-card').length === 0;
    }

    function appendPopup(popup) {
        if (!dialog || !backdrop || seenIds.has(String(popup.id))) return;
        seenIds.add(String(popup.id));

        const kind = popup.kind || 'support';
        const isAnnouncement = kind === 'announcement';
        const isAuditIssue = kind === 'audit_issue';
        const typeLabel = isAnnouncement ? 'Platform Announcement' : (isAuditIssue ? 'Audit issue' : 'Support Ticket Feedback');
        const actionLabel = isAnnouncement ? 'Read Announcement' : (isAuditIssue ? (popup.action_label || 'Investigate and Resolve') : 'View Ticket');
        const iconClass = isAnnouncement ? 'bi-megaphone-fill' : (isAuditIssue ? 'bi-shield-exclamation' : 'bi-chat-dots-fill');

        const card = document.createElement('div');
        card.className = `ble-popup-card ${isAnnouncement ? 'kind-announcement' : (isAuditIssue ? 'kind-audit' : 'kind-support')}`;
        card.dataset.popupId = String(popup.id);

        const header = document.createElement('div');
        header.className = 'ble-popup-header';
        const badge = document.createElement('span');
        badge.className = `ble-popup-badge ${isAnnouncement ? 'announcement' : (isAuditIssue ? 'audit' : 'support')}`;
        const icon = document.createElement('i');
        icon.className = `bi ${iconClass}`;
        badge.append(icon, document.createTextNode(typeLabel));
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'ble-popup-close';
        close.dataset.dismissUrl = popup.dismiss_url || '';
        close.dataset.popupDismiss = '';
        close.setAttribute('aria-label', 'Dismiss notification');
        close.innerHTML = '<i class="bi bi-x-lg"></i>';
        header.append(badge, close);

        const body = document.createElement('div');
        body.className = 'ble-popup-body';
        const title = document.createElement('h3');
        title.className = 'ble-popup-title';
        title.textContent = popup.title || 'Notification';
        const message = document.createElement('p');
        message.className = 'ble-popup-message';
        message.textContent = popup.message || '';
        if (isAuditIssue) {
            const details = document.createElement('div');
            details.className = 'ble-popup-time';
            const severity = popup.severity ? String(popup.severity).replace(/^./, (c) => c.toUpperCase()) : 'High';
            const status = popup.status ? String(popup.status).replaceAll('_', ' ').replace(/^./, (c) => c.toUpperCase()) : 'Open';
            const detected = popup.detected_at ? new Date(popup.detected_at).toLocaleString() : (popup.time || 'Just now');
            details.textContent = `Severity: ${severity} · Status: ${status}${popup.shop_id ? ` · Branch #${popup.shop_id}` : ''} · Detected ${detected}`;
            body.append(title, message, details);
        } else {
            body.append(title, message);
        }
        const time = document.createElement('div');
        time.className = 'ble-popup-time';
        time.textContent = popup.time || 'Just now';
        body.append(time);

        const footer = document.createElement('div');
        footer.className = 'ble-popup-footer';
        const dismissError = document.createElement('div');
        dismissError.className = 'ble-popup-dismiss-error';
        dismissError.setAttribute('role', 'alert');
        dismissError.style.color = '#b91c1c';
        dismissError.style.fontSize = '12px';
        dismissError.style.marginTop = '8px';
        const dismiss = document.createElement('button');
        dismiss.type = 'button';
        dismiss.className = 'btn btn-secondary btn-sm';
        dismiss.dataset.dismissUrl = popup.dismiss_url || '';
        dismiss.dataset.popupDismiss = '';
        dismiss.textContent = 'Dismiss';
        const form = document.createElement('form');
        form.method = 'post';
        form.action = popup.read_url || pollUrl;
        form.style.margin = '0';
        const token = document.createElement('input');
        token.type = 'hidden';
        token.name = '_token';
        token.value = csrfToken;
        const read = document.createElement('button');
        read.type = 'submit';
        read.className = 'btn btn-primary btn-sm';
        read.innerHTML = '<i class="bi bi-box-arrow-up-right"></i> ';
        read.append(document.createTextNode(actionLabel));
        form.append(token, read);
        footer.append(dismiss, form);
        body.append(dismissError);
        card.append(header, body, footer);
        dialog.prepend(card);
        backdrop.hidden = false;
    }

    async function pollNotifications() {
        if (polling || document.visibilityState === 'hidden') return;
        polling = true;
        try {
            const response = await fetch(pollUrl, {
                method: 'GET',
                cache: 'no-store',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) return;
            const payload = await response.json();
            if (typeof payload.unread_count === 'number') syncBellState(payload.unread_count);
            (Array.isArray(payload.popups) ? payload.popups : []).reverse().forEach(appendPopup);
        } catch (e) {
            // Keep the current page usable when the notification request cannot connect.
        } finally {
            polling = false;
        }
    }

    async function dismissCard(card, dismissUrl, button) {
        if (!dismissUrl) {
            card?.remove();
            checkBackdropVisibility();
            return;
        }
        window.ActionButtonStates?.start(button, 'Dismissing…');
        try {
            const res = await fetch(dismissUrl, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if (!res.ok) throw new Error('Could not dismiss this notification. Try again.');
            const payload = await res.json();
            window.ActionButtonStates?.success(button, 'Dismissed ✓');
            card?.remove();
            checkBackdropVisibility();
            if (typeof payload.unread_count === 'number') {
                syncBellState(payload.unread_count);
            }
        } catch (e) {
            window.ActionButtonStates?.failure(button, 'Try Again');
            const message = card?.querySelector('.ble-popup-dismiss-error');
            if (message) message.textContent = e.message || 'Could not dismiss this notification. Try again.';
        }
    }

    if (dialog) {
        dialog.addEventListener('click', function (event) {
            const btn = event.target.closest('[data-popup-dismiss]');
            if (!btn) return;
            const card = btn.closest('.ble-popup-card');
            dismissCard(card, btn.getAttribute('data-dismiss-url'), btn);
        });
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && backdrop && !backdrop.hidden) {
            const firstDismiss = dialog?.querySelector('[data-popup-dismiss]');
            if (firstDismiss) {
                firstDismiss.click();
            }
        }
    });

    // Check for new alerts without reloading the page or triggering the app's refresh animation.
    window.setInterval(pollNotifications, 30000);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') pollNotifications();
    });

})();
</script>
@endif
