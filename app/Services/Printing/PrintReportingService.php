<?php

namespace App\Services\Printing;

use App\Models\Client;
use App\Models\PrintJob;
use App\Models\PrintJobMaterial;
use App\Models\PrintJobPayment;
use App\Models\PrintJobStatusHistory;
use Illuminate\Support\Collection;

class PrintReportingService
{
    public function dailyJobBoard(int $tenantId, ?string $date = null): Collection
    {
        $targetDate = $date ?? now()->toDateString();

        return PrintJob::withoutGlobalScopes()
            ->with(['client'])
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($targetDate): void {
                $q->whereDate('created_at', $targetDate)
                    ->orWhereDate('deadline_at', $targetDate)
                    ->orWhereNotIn('status', [PrintJob::STATUS_COMPLETED, PrintJob::STATUS_CANCELLED]);
            })
            ->orderBy('deadline_at')
            ->get()
            ->groupBy('status');
    }

    public function clientStatement(int $tenantId, int $clientId): array
    {
        $client = Client::withoutGlobalScopes()->where('tenant_id', $tenantId)->findOrFail($clientId);
        $jobs = PrintJob::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('client_id', $clientId)
            ->orderByDesc('created_at')
            ->get();

        return [
            'client' => $client,
            'jobs' => $jobs,
            'total_quoted_minor' => (int) $jobs->where('status', '!=', PrintJob::STATUS_CANCELLED)->sum('quoted_total'),
            'total_paid_minor' => (int) $jobs->sum(fn ($j) => $j->deposit_paid + $j->final_paid),
            'total_outstanding_minor' => (int) $jobs->where('status', '!=', PrintJob::STATUS_CANCELLED)->sum('balance_due'),
        ];
    }

    public function revenueSummary(int $tenantId, ?string $from = null, ?string $to = null): array
    {
        $query = PrintJobPayment::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['paid', 'refunded']);

        if ($from) {
            $query->whereDate('paid_at', '>=', $from);
        }
        if ($to) {
            $query->whereDate('paid_at', '<=', $to);
        }

        $payments = $query->get();

        return [
            'deposits_minor' => (int) $payments->where('kind', 'deposit')->where('status', 'paid')->sum('amount'),
            'finals_minor' => (int) $payments->whereIn('kind', ['final', 'balance', 'full'])->where('status', 'paid')->sum('amount'),
            'refunds_minor' => abs((int) $payments->where('kind', 'refund')->sum('amount')),
            'by_method' => $payments->where('status', 'paid')->groupBy('method')->map(fn ($g) => (int) $g->sum('amount'))->all(),
        ];
    }

    public function jobMargins(int $tenantId): Collection
    {
        return PrintJob::withoutGlobalScopes()
            ->with('client')
            ->where('tenant_id', $tenantId)
            ->where('status', '!=', PrintJob::STATUS_CANCELLED)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(function (PrintJob $job): array {
                $margin = (int) $job->quoted_total - (int) $job->material_cost - (int) $job->labour_cost;

                return [
                    'job' => $job,
                    'quoted_total_minor' => (int) $job->quoted_total,
                    'material_cost_minor' => (int) $job->material_cost,
                    'labour_cost_minor' => (int) $job->labour_cost,
                    'margin_minor' => $margin,
                ];
            });
    }

    public function materialConsumption(int $tenantId, ?string $from = null, ?string $to = null): Collection
    {
        $query = PrintJobMaterial::query()
            ->with(['inventoryItem', 'printJob'])
            ->whereHas('printJob', fn ($q) => $q->where('tenant_id', $tenantId));

        if ($from) {
            $query->whereDate('recorded_at', '>=', $from);
        }
        if ($to) {
            $query->whereDate('recorded_at', '<=', $to);
        }

        return $query->get()
            ->groupBy('inventory_item_id')
            ->map(function (Collection $rows): array {
                $first = $rows->first();

                return [
                    'product' => $first?->inventoryItem,
                    'unit' => $first?->unit ?? 'pc',
                    'total_quantity_used' => (float) $rows->sum('quantity_used'),
                    'total_wastage' => (float) $rows->sum('wastage'),
                    'total_cost_minor' => (int) $rows->sum('line_total'),
                ];
            })
            ->values();
    }

    public function agedJobs(int $tenantId, int $olderThanDays = 7): Collection
    {
        return PrintJob::withoutGlobalScopes()
            ->with('client')
            ->where('tenant_id', $tenantId)
            ->whereNotIn('status', [PrintJob::STATUS_COMPLETED, PrintJob::STATUS_CANCELLED])
            ->where('created_at', '<=', now()->subDays($olderThanDays))
            ->orderBy('created_at')
            ->get();
    }

    public function staffContributions(int $tenantId): Collection
    {
        return PrintJobStatusHistory::query()
            ->with(['changer:id,name', 'printJob:id,tenant_id,job_number,title'])
            ->whereHas('printJob', fn ($query) => $query->where('tenant_id', $tenantId))
            ->latest('created_at')
            ->get()
            ->filter(fn (PrintJobStatusHistory $history) => $history->changed_by !== null)
            ->groupBy('changed_by')
            ->map(function (Collection $events): array {
                $user = $events->first()?->changer;
                $stageCompletions = $events->filter(fn ($event) => ($event->metadata['stage_action'] ?? null) === 'completed');

                return [
                    'staff' => $user?->name ?? 'Former staff member',
                    'jobs_touched' => $events->pluck('print_job_id')->unique()->count(),
                    'actions' => $events->count(),
                    'stages_completed' => $stageCompletions->count(),
                    'latest_activity' => $events->first()?->created_at,
                    'recent_events' => $events->take(5),
                ];
            })
            ->sortByDesc('stages_completed')
            ->values();
    }
}
