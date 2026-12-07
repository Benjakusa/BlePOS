<?php

namespace App\Console\Commands;

use App\Models\CashierShift;
use App\Models\TenantAuditIssue;
use App\Services\TenantAuditIssueService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('audit:reconcile-cash-shifts {--tenant= : Reconcile one tenant ID} {--json : Print a JSON summary}')]
#[Description('Create audit findings for closed cashier shifts with non-zero cash variances.')]
class ReconcileCashShiftAuditCommand extends Command
{
    public function handle(TenantAuditIssueService $issues): int
    {
        $query = DB::table('cashier_shifts as shifts')
            ->join('tenants', 'tenants.id', '=', 'shifts.tenant_id')
            ->whereIn('tenants.status', ['active', 'trial', 'provisioned'])
            ->where('shifts.status', 'closed')
            ->whereNotNull('shifts.variance')
            ->where('shifts.variance', '!=', '0.00')
            ->select('shifts.id', 'shifts.tenant_id');
        if ($this->option('tenant') !== null) {
            $query->where('shifts.tenant_id', (int) $this->option('tenant'));
        }

        $summary = ['shifts_checked' => 0, 'findings_open' => 0, 'resolved_skipped' => 0, 'errors' => []];
        $query->orderBy('shifts.id')->chunkById(100, function ($rows) use ($issues, &$summary): void {
            foreach ($rows as $row) {
                try {
                    $shift = CashierShift::withoutGlobalScopes()
                        ->where('tenant_id', $row->tenant_id)
                        ->findOrFail($row->id);
                    $evidence = [
                        'tenant_id' => (int) $shift->tenant_id,
                        'shop_id' => (int) $shift->shop_id,
                        'shift_id' => (int) $shift->id,
                    ];
                    $issueKey = $issues->issueKey($evidence, 'cash.shift_variance');
                    $existing = TenantAuditIssue::withoutGlobalScopes()
                        ->where('tenant_id', $shift->tenant_id)
                        ->where('issue_key', $issueKey)
                        ->first();

                    $summary['shifts_checked']++;
                    if ($existing?->status === 'resolved') {
                        $summary['resolved_skipped']++;

                        continue;
                    }

                    $issue = $issues->reportCashShiftVariance($shift);
                    if (in_array($issue->status, ['open', 'investigating'], true)) {
                        $summary['findings_open']++;
                    }
                } catch (Throwable $exception) {
                    report($exception);
                    $summary['errors'][] = "Shift {$row->id}: {$exception->getMessage()}";
                }
            }
        }, 'shifts.id', 'id');

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $this->info("Checked {$summary['shifts_checked']} closed shift(s); {$summary['findings_open']} cash variance finding(s) remain open.");
            foreach ($summary['errors'] as $error) {
                $this->error($error);
            }
        }

        return $summary['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
