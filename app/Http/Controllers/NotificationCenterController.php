<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\View\View;

class NotificationCenterController extends Controller
{
    public function index(Request $request): View
    {
        $user = $this->user($request);
        $notifications = $user->notifications()->latest();
        if (! $this->canManageAuditIssues($user)) {
            $notifications->where(fn ($query) => $query->whereNull('data->kind')->orWhere('data->kind', '!=', 'audit_issue'));
        }

        return view('notifications.index', [
            'notifications' => $notifications->paginate(30),
            'platform' => $request->routeIs('platform.*'),
        ]);
    }

    public function poll(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $unread = $user->unreadNotifications();
        if (! $this->canManageAuditIssues($user)) {
            $unread->where(fn ($query) => $query->whereNull('data->kind')->orWhere('data->kind', '!=', 'audit_issue'));
        }
        $unreadCount = (clone $unread)->count();

        $popups = $unread
            ->latest()
            ->limit(15)
            ->get()
            ->filter(fn (DatabaseNotification $item): bool => in_array($item->data['kind'] ?? null, ['support', 'announcement', 'audit_issue'], true))
            ->take(5)
            ->map(function (DatabaseNotification $item) use ($request): array {
                $prefix = $request->routeIs('platform.*') ? 'platform' : 'tenant';

                return [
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
                    'read_url' => route("{$prefix}.notifications.read", $item->id),
                    'dismiss_url' => route("{$prefix}.notifications.dismiss", $item->id),
                ];
            })
            ->values();

        return response()->json([
            'unread_count' => $unreadCount,
            'popups' => $popups,
        ]);
    }

    public function read(Request $request, string $notification): RedirectResponse
    {
        $user = $this->user($request);
        $item = $user->notifications()->whereKey($notification)->firstOrFail();
        abort_if(($item->data['kind'] ?? null) === 'audit_issue' && ! $this->canManageAuditIssues($user), 403);
        $item->markAsRead();

        return $this->destination($request, $item);
    }

    public function dismiss(Request $request, string $notification): JsonResponse
    {
        $user = $this->user($request);
        $item = $user->notifications()->whereKey($notification)->firstOrFail();
        abort_if(($item->data['kind'] ?? null) === 'audit_issue' && ! $this->canManageAuditIssues($user), 403);
        $item->markAsRead();

        return response()->json([
            'ok' => true,
            'unread_count' => $user->unreadNotifications()->count(),
        ]);
    }

    public function readAll(Request $request): RedirectResponse
    {
        $this->user($request)->unreadNotifications()->update(['read_at' => now()]);

        return redirect()->route($request->routeIs('platform.*') ? 'platform.notifications.index' : 'tenant.notifications.index');
    }

    private function user(Request $request): object
    {
        $user = $request->routeIs('platform.*') ? $request->user('platform') : $request->user();
        abort_unless($user, 403);

        return $user;
    }

    private function canManageAuditIssues(object $user): bool
    {
        return $user instanceof User
            && ($user->isTenantOwner() || $user->hasRole('owner') || $user->hasPermission('users.manage'));
    }

    private function destination(Request $request, DatabaseNotification $notification): RedirectResponse
    {
        $url = $notification->data['url'] ?? null;
        $fallback = $request->routeIs('platform.*') ? 'platform.notifications.index' : 'tenant.notifications.index';

        if (is_string($url)) {
            $host = parse_url($url, PHP_URL_HOST);
            $path = parse_url($url, PHP_URL_PATH);
            if (is_string($path) && ($host === null || $host === $request->getHost())) {
                $query = parse_url($url, PHP_URL_QUERY);
                $fragment = parse_url($url, PHP_URL_FRAGMENT);

                return redirect($path.($query ? '?'.$query : '').($fragment ? '#'.$fragment : ''));
            }
        }

        return redirect()->route($fallback);
    }
}
