<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantAuditIssue;
use App\Services\TenantAuditIssueActionRegistry;
use App\Services\TenantAuditIssueService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('audit:reconcile-inventory {--tenant= : Reconcile one tenant ID} {--json : Print a JSON summary} ')]
#[Description('Create or refresh tenant audit issues from the deterministic inventory-ledger verifier.')]
class ReconcileTenantInventoryCommand extends Command
{
    public function handle(TenantAuditIssueService $issues, TenantAuditIssueActionRegistry $actions): int
    {
        $tenantIds = $this->option('tenant') !== null
            ? [(int) $this->option('tenant')]
            : Tenant::query()->whereIn('status', ['active', 'trial', 'provisioned'])->orderBy('id')->pluck('id')->all();

        $summary = ['tenants_checked' => 0, 'issues_detected' => 0, 'issues_verified_resolved' => 0, 'errors' => []];
        foreach ($tenantIds as $tenantId) {
            try {
                $exitCode = Artisan::call('inventory:verify-ledger', ['--tenant' => $tenantId, '--json' => true]);
                $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($report) || ! isset($report['discrepancies']) || ! is_array($report['discrepancies'])) {
                    throw new \UnexpectedValueException('The inventory verifier returned an invalid report.');
                }

                $summary['tenants_checked']++;
                $observedIssueKeys = [];
                foreach ($report['discrepancies'] as $discrepancy) {
                    $tenantIdFromEvidence = (int) ($discrepancy['tenant_id'] ?? $tenantId);
                    if ($tenantIdFromEvidence !== (int) $tenantId) {
                        report(new \RuntimeException('Skipped an inventory discrepancy with mismatched tenant ownership.'));
                        continue;
                    }
                    $shop = isset($discrepancy['shop_id']) ? Shop::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($discrepancy['shop_id']) : null;
                    $product = isset($discrepancy['product_id']) ? Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($discrepancy['product_id']) : null;
                    if ($product && $shop) {
                        $lastMovement = DB::table('stock_movements')->where('tenant_id', $tenantId)
                            ->where('shop_id', $shop->id)->where('product_id', $product->id)->latest('id')
                            ->first(['id', 'user_id', 'type', 'created_at']);
                        if ($lastMovement) {
                            $discrepancy['latest_movement_id'] = (int) $lastMovement->id;
                            $discrepancy['last_actor_user_id'] = $lastMovement->user_id !== null ? (int) $lastMovement->user_id : null;
                            $discrepancy['last_movement_type'] = $lastMovement->type;
                            $discrepancy['last_movement_at'] = $lastMovement->created_at;
                        }
                    }
                    $kind = (string) ($discrepancy['kind'] ?? 'integrity_check');
                    $ruleKey = 'inventory.'.$kind;
                    $observedIssueKeys[] = $issues->issueKey($discrepancy, $ruleKey);
                    $display = $actions->concise(new TenantAuditIssue(['rule_key' => $ruleKey, 'evidence' => $discrepancy]));

                    $issue = $issues->reportInventoryDiscrepancy(
                        evidence: $discrepancy,
                        ruleKey: $ruleKey,
                        title: $display['title'],
                        summary: $display['summary'],
                        severity: in_array($kind, ['movement_math_mismatch', 'chain_gap', 'duplicate_void_movement', 'missing_sale_movement'], true) ? 'critical' : 'high',
                    );
                    if (in_array($issue->status, ['open', 'investigating'], true)) {
                        $summary['issues_detected']++;
                    }
                }

                $summary['issues_verified_resolved'] += $issues->resolveVerifiedInventoryIssues((int) $tenantId, $observedIssueKeys);

                if ($exitCode !== self::SUCCESS && ($report['discrepancies'] ?? []) === []) {
                    $summary['errors'][] = "Tenant {$tenantId}: verifier exited with status {$exitCode}.";
                }
            } catch (Throwable $exception) {
                report($exception);
                $summary['errors'][] = "Tenant {$tenantId}: {$exception->getMessage()}";
            }
        }

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $this->info("Checked {$summary['tenants_checked']} tenant inventory ledger(s); found {$summary['issues_detected']} active discrepancy(ies).");
            foreach ($summary['errors'] as $error) {
                $this->error($error);
            }
        }

        return $summary['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }

}
