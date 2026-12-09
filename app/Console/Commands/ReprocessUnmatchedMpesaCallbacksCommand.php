<?php

namespace App\Console\Commands;

use App\Http\Controllers\MpesaCallbackController;
use App\Models\MpesaCredential;
use App\Models\UnmatchedMpesaCallback;
use App\Services\PlatformBillingService;
use App\Services\SaleService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('mpesa:reprocess-unmatched-callbacks {--id=} {--limit=100}')]
#[Description('Retry safely persisted M-Pesa callbacks that could not be matched or settled.')]
class ReprocessUnmatchedMpesaCallbacksCommand extends Command
{
    public function handle(PlatformBillingService $billing, SaleService $sales): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $query = UnmatchedMpesaCallback::query()
            ->whereNotNull('payload_ciphertext')
            ->where(function ($query): void {
                $query->where('processing_status', 'pending')
                    ->orWhere(fn ($query) => $query->where('processing_status', 'processing')->where('updated_at', '<=', now()->subMinutes(5)));
            })
            ->orderBy('id');
        if ($this->option('id') !== null) {
            $query->whereKey((int) $this->option('id'));
        }

        $processed = 0;
        $retried = 0;
        foreach ($query->limit($limit)->get() as $callback) {
            $claimed = DB::transaction(function () use ($callback): bool {
                $locked = UnmatchedMpesaCallback::query()->lockForUpdate()->find($callback->id);
                if (! $locked || ! $locked->payload_ciphertext || $locked->processing_status === 'processed') {
                    return false;
                }
                if ($locked->processing_status === 'processing' && $locked->updated_at?->gt(now()->subMinutes(5))) {
                    return false;
                }

                $locked->forceFill([
                    'processing_status' => 'processing',
                    'processing_attempts' => $locked->processing_attempts + 1,
                    'last_processing_error' => null,
                ])->save();

                return true;
            });
            if (! $claimed) {
                continue;
            }
            $retried++;

            try {
                $rawPayload = Crypt::decryptString((string) $callback->payload_ciphertext);
                $credential = MpesaCredential::withoutGlobalScopes()->findOrFail($callback->mpesa_credential_id);
                $request = Request::create(
                    '/api/mpesa/callback/'.$credential->callback_token,
                    'POST',
                    [],
                    [],
                    [],
                    ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                    $rawPayload,
                );
                $response = app(MpesaCallbackController::class)->handle($request, $credential->callback_token, $billing, $sales, internalReplay: true);
                $responseData = $response->getData(true);
                $settled = $response->isSuccessful() && (string) ($responseData['ResultCode'] ?? '') === '0';
                UnmatchedMpesaCallback::query()->whereKey($callback->id)->update([
                    'processing_status' => $settled ? 'processed' : 'pending',
                    'processed_at' => $settled ? now() : null,
                    'last_processing_error' => $settled ? null : 'Callback remains unresolved after replay.',
                ]);
                if ($settled) {
                    $processed++;
                }
            } catch (Throwable $exception) {
                UnmatchedMpesaCallback::query()->whereKey($callback->id)->update([
                    'processing_status' => 'pending',
                    'processed_at' => null,
                    'last_processing_error' => substr($exception::class, 0, 120),
                ]);
            }
        }

        $this->components->info("Replayed {$retried} encrypted M-Pesa callback(s); {$processed} were resolved.");

        return self::SUCCESS;
    }
}
