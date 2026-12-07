<?php

namespace App\Services;

use App\Models\TenantAuditIssue;
use App\Models\TenantAuditIssueEvent;
use App\Models\CashierShift;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\WorkspaceAlert;
use Illuminate\Support\Facades\DB;

class TenantAuditIssueService
{
    public function reportCashShiftVariance(CashierShift $shift, ?int $closedByUserId = null): TenantAuditIssue
    {
        $shop = Shop::withoutGlobalScopes()->where('tenant_id', $shift->tenant_id)->find($shift->shop_id);
        $variance = (string) $shift->variance;
        $shortage = bccomp($variance, '0.00', 2) < 0;
        $label = $shortage ? 'Cash shortage' : 'Cash overage';

        return $this->reportFinding(
            evidence: [
                'kind' => 'cash_shift_variance',
                'tenant_id' => (int) $shift->tenant_id,
                'shop_id' => (int) $shift->shop_id,
                'shift_id' => (int) $shift->id,
                'shift_number' => $shift->shift_number,
                'cashier_user_id' => (int) $shift->user_id,
                'closed_by_user_id' => $closedByUserId,
                'expected_cash' => (string) $shift->expected_cash,
                'actual_cash' => (string) $shift->actual_cash,
                'variance' => $variance,
                'closing_notes' => $shift->closing_notes,
                'detected_at' => $shift->closed_at?->toIso8601String(),
            ],
            ruleKey: 'cash.shift_variance',
            title: $label.' · '.$shift->shift_number,
            summary: "Expected KES {$shift->expected_cash} · Counted KES {$shift->actual_cash} · Difference KES {$variance}. Review shift.",
            severity: $shortage ? 'high' : 'medium',
            module: 'cash',
        );
    }

    /** @param array<string, mixed> $evidence */
    public function reportInventoryDiscrepancy(array $evidence, string $ruleKey, string $title, string $summary, string $severity = 'high'): TenantAuditIssue
    {
        return $this->reportFinding($evidence, $ruleKey, $title, $summary, $severity, 'inventory');
    }

    /** @param array<string, mixed> $evidence */
    public function reportFinding(array $evidence, string $ruleKey, string $title, string $summary, string $severity = 'high', ?string $module = null): TenantAuditIssue
    {
        $tenantId = (int) $evidence['tenant_id'];
        $shopId = isset($evidence['shop_id']) ? (int) $evidence['shop_id'] : null;
        $subjectId = $this->subjectId($evidence);
        $key = $this->issueKey($evidence, $ruleKey);
        $module ??= explode('.', $ruleKey, 2)[0];
        $now = now();

        return DB::transaction(function () use ($tenantId, $shopId, $subjectId, $key, $ruleKey, $title, $summary, $severity, $evidence, $now, $module): TenantAuditIssue {
            $issue = TenantAuditIssue::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('issue_key', $key)
                ->lockForUpdate()
                ->first();

            if (! $issue) {
                $issue = TenantAuditIssue::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'issue_key' => $key,
                    'rule_key' => $ruleKey,
                    'module' => $module,
                    'severity' => $severity,
                    'status' => 'open',
                    'title' => $title,
                    'summary' => $summary,
                    'evidence' => $evidence,
                    'subject_type' => $this->subjectType($evidence),
                    'subject_id' => $subjectId,
                    'first_detected_at' => $now,
                    'last_detected_at' => $now,
                    'version' => 1,
                ]);

                $this->appendEvent($issue, 'detected', null, 'open', 'The system detected this '.$module.' audit finding.', $evidence);
                DB::afterCommit(fn () => $this->notifyAdministratorsOfIssue($issue));

                return $issue;
            }

            $wasResolved = $issue->status === 'resolved';
            $fromStatus = $issue->status;
            $issue->forceFill([
                'shop_id' => $shopId,
                'severity' => $severity,
                'title' => $title,
                'summary' => $summary,
                'evidence' => $evidence,
                'last_detected_at' => $now,
                'status' => $wasResolved ? 'open' : $issue->status,
                'resolved_at' => $wasResolved ? null : $issue->resolved_at,
                'resolved_by_user_id' => $wasResolved ? null : $issue->resolved_by_user_id,
                'resolution_note' => $wasResolved ? null : $issue->resolution_note,
                'version' => (int) $issue->version + 1,
            ])->save();

            if ($wasResolved) {
                $this->appendEvent($issue, 'reopened', $fromStatus, 'open', 'The same discrepancy was detected again.', $evidence);
                DB::afterCommit(fn () => $this->notifyAdministratorsOfIssue($issue));
            }

            return $issue;
        });
    }

    /** @param array<string, mixed> $evidence */
    public function issueKey(array $evidence, string $ruleKey): string
    {
        $shopId = isset($evidence['shop_id']) ? (int) $evidence['shop_id'] : null;
        $subjectId = $this->subjectId($evidence);

        return hash('sha256', implode('|', [$ruleKey, $shopId ?? 'all', $subjectId ?? 'all']));
    }

    /** @param array<string, mixed> $evidence */
    private function subjectId(array $evidence): ?string
    {
        foreach (['product_id', 'sale_id', 'movement_id', 'latest_movement_id', 'shift_id', 'invoice_id', 'employee_id'] as $key) {
            if (isset($evidence[$key])) {
                return (string) $evidence[$key];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $evidence */
    private function subjectType(array $evidence): ?string
    {
        return match (true) {
            isset($evidence['product_id']) => \App\Models\Product::class,
            isset($evidence['sale_id']) => \App\Models\Sale::class,
            isset($evidence['movement_id']) => \App\Models\StockMovement::class,
            isset($evidence['shift_id']) => \App\Models\CashierShift::class,
            default => null,
        };
    }

    /** Close only findings absent from a completed full inventory verification report. */
    public function resolveVerifiedInventoryIssues(int $tenantId, array $observedIssueKeys): int
    {
        $resolved = 0;
        TenantAuditIssue::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('module', 'inventory')
            ->whereIn('status', ['open', 'investigating'])
            ->orderBy('id')
            ->chunkById(100, function ($issues) use ($observedIssueKeys, &$resolved): void {
                foreach ($issues as $issue) {
                    if (in_array($issue->issue_key, $observedIssueKeys, true)) {
                        continue;
                    }
                    DB::transaction(function () use ($issue, &$resolved): void {
                        $locked = TenantAuditIssue::withoutGlobalScopes()->whereKey($issue->id)->lockForUpdate()->first();
                        if (! $locked || ! in_array($locked->status, ['open', 'investigating'], true)) {
                            return;
                        }
                        $from = $locked->status;
                        $locked->forceFill([
                            'status' => 'resolved',
                            'resolved_at' => now(),
                            'resolved_by_user_id' => null,
                            'resolution_note' => 'A completed scheduled check no longer finds this discrepancy.',
                            'version' => (int) $locked->version + 1,
                        ])->save();
                        $this->appendEvent($locked, 'verified_resolved', $from, 'resolved', $locked->resolution_note, ['verification' => 'inventory:verify-ledger']);
                        DB::afterCommit(fn () => $this->notifyAdministratorsOfResolution($locked));
                        $resolved++;
                    });
                }
            });

        return $resolved;
    }

    public function transition(TenantAuditIssue $issue, User $actor, string $toStatus, ?string $note = null, array $details = []): void
    {
        $from = $issue->status;
        $issue->forceFill([
            'status' => $toStatus,
            'resolution_note' => $toStatus === 'resolved' ? $note : $issue->resolution_note,
            'resolved_by_user_id' => $toStatus === 'resolved' ? $actor->id : null,
            'resolved_at' => $toStatus === 'resolved' ? now() : null,
            'version' => (int) $issue->version + 1,
        ])->save();
        $this->appendEvent($issue, $toStatus, $from, $toStatus, $note, $details, $actor->id);
    }

    private function appendEvent(TenantAuditIssue $issue, string $event, ?string $from, ?string $to, ?string $note, array $details = [], ?int $actorId = null): void
    {
        TenantAuditIssueEvent::query()->create([
            'tenant_id' => $issue->tenant_id,
            'issue_id' => $issue->id,
            'actor_user_id' => $actorId,
            'event_name' => $event,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note,
            'details' => $details === [] ? null : $details,
            'created_at' => now(),
        ]);
    }

    public function notifyAdministratorsOfIssue(TenantAuditIssue $issue): void
    {
        $action = app(TenantAuditIssueActionRegistry::class)->for($issue);
        $display = app(TenantAuditIssueActionRegistry::class)->concise($issue);
        $this->activeTenantAdministrators($issue)
            ->filter(fn (User $user): bool => $this->isTenantAdministrator($user))
            ->each(fn (User $user) => $user->notify(new WorkspaceAlert([
                'title' => $display['title'],
                'message' => $display['summary'],
                'url' => $action['url'],
                'action_label' => $action['label'],
                'kind' => 'audit_issue',
                'severity' => $issue->severity,
                'status' => $issue->status,
                'shop_id' => $issue->shop_id,
                'detected_at' => $issue->last_detected_at?->toIso8601String(),
            ])));
    }

    public function notifyCorrectionApproval(TenantAuditIssue $issue, int $proposalEventId, int $proposerId): void
    {
        $action = app(TenantAuditIssueActionRegistry::class)->for($issue);
        $display = app(TenantAuditIssueActionRegistry::class)->concise($issue);
        $this->activeTenantAdministrators($issue)
            ->where('id', '!=', $proposerId)
            ->filter(fn (User $user): bool => $this->isTenantAdministrator($user) && $user->hasPermission('inventory.adjust'))
            ->each(fn (User $user) => $user->notify(new WorkspaceAlert([
                'title' => 'Count correction needs approval',
                'message' => $display['title'].'. Review the proposed count and delta.',
                'url' => $action['url'],
                'action_label' => $action['label'],
                'kind' => 'audit_issue',
                'severity' => $issue->severity,
                'status' => $issue->status,
                'shop_id' => $issue->shop_id,
                'detected_at' => $issue->last_detected_at?->toIso8601String(),
                'proposal_event_id' => $proposalEventId,
            ])));
    }

    public function notifyCorrectionFailure(TenantAuditIssue $issue): void
    {
        $action = app(TenantAuditIssueActionRegistry::class)->for($issue);
        $display = app(TenantAuditIssueActionRegistry::class)->concise($issue);
        $this->activeTenantAdministrators($issue)
            ->filter(fn (User $user): bool => $this->isTenantAdministrator($user))
            ->each(fn (User $user) => $user->notify(new WorkspaceAlert([
                'title' => 'Count correction failed',
                'message' => $display['title'].'. It was rolled back; review the current stock and retry only if appropriate.',
                'url' => $action['url'],
                'action_label' => $action['label'],
                'kind' => 'audit_issue',
                'severity' => 'critical',
                'status' => $issue->status,
                'shop_id' => $issue->shop_id,
            ])));
    }

    private function notifyAdministratorsOfResolution(TenantAuditIssue $issue): void
    {
        $action = app(TenantAuditIssueActionRegistry::class)->for($issue);
        $display = app(TenantAuditIssueActionRegistry::class)->concise($issue);
        $this->activeTenantAdministrators($issue)
            ->filter(fn (User $user): bool => $this->isTenantAdministrator($user))
            ->each(fn (User $user) => $user->notify(new WorkspaceAlert([
                'title' => 'Audit flag cleared',
                'message' => $display['title'].'. A scheduled check found no remaining discrepancy.',
                'url' => $action['url'],
                'action_label' => $action['label'],
                'kind' => 'audit_issue',
                'severity' => 'low',
                'status' => $issue->status,
                'shop_id' => $issue->shop_id,
            ])));
    }

    private function isTenantAdministrator(User $user): bool
    {
        return $user->hasRole('owner') || $user->isTenantOwner() || $user->hasPermission('users.manage');
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, User> */
    private function activeTenantAdministrators(TenantAuditIssue $issue): \Illuminate\Database\Eloquent\Collection
    {
        $previousTenant = TenantContext::getTenant();
        $previousAllowsAll = TenantContext::allowsAllTenants();
        $tenant = Tenant::withoutGlobalScopes()->find($issue->tenant_id);
        if (! $tenant) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        TenantContext::setTenant($tenant);
        try {
            return User::withoutGlobalScopes()->where('tenant_id', $issue->tenant_id)->where('status', 'active')
                ->with(['roles.permissions', 'tenant'])->get();
        } finally {
            if ($previousTenant) {
                TenantContext::setTenant($previousTenant);
            } elseif ($previousAllowsAll) {
                TenantContext::allowAllTenants();
            } else {
                TenantContext::clear();
            }
        }
    }
}
