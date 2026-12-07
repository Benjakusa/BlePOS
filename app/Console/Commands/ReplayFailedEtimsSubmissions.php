<?php

namespace App\Console\Commands;

use App\Jobs\SubmitEtimsInvoiceJob;
use App\Models\PlatformUser;
use App\Models\Sale;
use App\Notifications\WorkspaceAlert;
use App\Services\Etims\EtimsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

class ReplayFailedEtimsSubmissions extends Command
{
    protected $signature = 'etims:replay-failed-submissions';

    protected $description = 'Reconcile and replay failed or pending DigiTax invoice submissions.';

    public function handle(EtimsService $etims): int
    {
        $maxAttempts = max(1, (int) config('digitax.replay_max_attempts', 5));
        $interval = max(1, (int) config('digitax.replay_interval_minutes', 15));
        $cutoff = now()->subMinutes($interval);
        $sales = Sale::withoutGlobalScopes()
            ->where('status', 'completed')
            ->whereIn('etims_status', ['pending', 'failed'])
            ->where(function ($query) use ($cutoff): void {
                $query->whereNull('etims_replay_at')->orWhere('etims_replay_at', '<=', $cutoff);
            })
            ->orderBy('id')
            ->limit(500)
            ->get();
        $dispatched = 0;
        $alerted = 0;

        foreach ($sales as $sale) {
            if ((int) $sale->etims_replay_attempts >= $maxAttempts) {
                $alerted += $this->alertAtCap($sale) ? 1 : 0;

                continue;
            }

            $claimed = DB::transaction(function () use ($sale, $cutoff): ?Sale {
                $locked = Sale::withoutGlobalScopes()->lockForUpdate()->find($sale->id);
                if (! $locked || ($locked->etims_replay_at && $locked->etims_replay_at->gt($cutoff))) {
                    return null;
                }

                $locked->forceFill([
                    'etims_replay_attempts' => (int) $locked->etims_replay_attempts + 1,
                    'etims_replay_at' => now(),
                ])->save();

                return $locked;
            });
            if (! $claimed) {
                continue;
            }

            $outcome = $etims->reconcileExistingInvoice((int) $claimed->tenant_id, $claimed);
            if ($outcome === 'not_found') {
                // The per-sale replay timestamp is claimed under a row lock above; dispatch through
                // the bus directly so this replay's DB claim remains its single-enqueue guard.
                Bus::dispatch(new SubmitEtimsInvoiceJob((int) $claimed->tenant_id, (int) $claimed->id));
                $dispatched++;
            }

            $claimed->refresh();
            if ((int) $claimed->etims_replay_attempts >= $maxAttempts
                && in_array($outcome, ['not_found', 'retryable_error', 'error'], true)) {
                $alerted += $this->alertAtCap($claimed) ? 1 : 0;
            }
        }

        $this->info("DigiTax replay complete: {$dispatched} invoice job(s) queued; {$alerted} cap alert(s) sent.");

        return self::SUCCESS;
    }

    private function alertAtCap(Sale $sale): bool
    {
        $claimed = Sale::withoutGlobalScopes()
            ->whereKey($sale->id)
            ->whereNull('etims_replay_alerted_at')
            ->update(['etims_replay_alerted_at' => now()]);
        if (! $claimed) {
            return false;
        }

        PlatformUser::query()->where('status', 'active')->get()
            ->filter(fn (PlatformUser $user): bool => $user->hasPermission('platform.integrations.etims.manage'))
            ->each(fn (PlatformUser $user) => $user->notify(new WorkspaceAlert([
                'title' => 'DigiTax invoice needs manual review',
                'message' => "Sale {$sale->sale_number} remains unsynchronized after {$sale->etims_replay_attempts} replay checks. Verify the invoice in DigiTax before taking action.",
                'url' => route('platform.etims-settings.index'),
                'kind' => 'compliance',
            ])));

        return true;
    }
}
