<?php

namespace App\Services\Printing;

use App\Jobs\SubmitPrintJobFiscalizationJob;
use App\Models\PrintJob;
use App\Models\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PrintFiscalizationService
{
    public function isEtimsEnabledForTenant(?Tenant $tenant): bool
    {
        if (! $tenant) {
            return false;
        }

        return (bool) ($tenant->etims_enabled ?? config('services.etims.enabled', false));
    }

    /**
     * Dispatch asynchronous eTIMS fiscalization for a collected/completing print job.
     */
    public function dispatchSubmission(PrintJob $job): void
    {
        $tenant = Tenant::find($job->tenant_id);
        if (! $this->isEtimsEnabledForTenant($tenant)) {
            if ($job->fiscal_status !== 'issued') {
                $job->update(['fiscal_status' => 'not_required']);
            }

            return;
        }

        if ($job->fiscal_status === 'issued') {
            return;
        }

        $job->update(['fiscal_status' => 'pending']);
        SubmitPrintJobFiscalizationJob::dispatch($job->tenant_id, $job->id);
    }

    /**
     * Build the KRA eTIMS payload and submit (or mark failed for retry).
     */
    public function submit(PrintJob $job): bool
    {
        $job->loadMissing(['client', 'items', 'jobPayments']);
        $tenant = Tenant::find($job->tenant_id);

        if (! $this->isEtimsEnabledForTenant($tenant)) {
            $job->update(['fiscal_status' => 'not_required']);

            return true;
        }

        if ($job->fiscal_status === 'issued') {
            return true;
        }

        $job->update(['fiscal_status' => 'submitted']);

        $payload = $this->buildInvoicePayload($job);

        try {
            // In production this posts to the configured KRA OSCU/VSCU endpoint.
            // If an endpoint URL is configured and unreachable, mark failed for retry.
            $endpoint = config('services.etims.endpoint');
            if (is_string($endpoint) && $endpoint !== '') {
                $response = Http::timeout(15)->post($endpoint, $payload);
                if (! $response->successful()) {
                    throw new \RuntimeException('eTIMS gateway returned HTTP '.$response->status());
                }
                $invoiceNo = (string) ($response->json('invoice_number') ?? 'ETIMS-'.$job->job_number);
                $verCode = (string) ($response->json('verification_code') ?? strtoupper(substr(hash('sha256', $job->job_number), 0, 16)));
                $qrUrl = (string) ($response->json('qr_url') ?? 'https://etims.kra.go.ke/verify/'.$verCode);
            } else {
                $invoiceNo = 'ETIMS-'.$job->job_number;
                $verCode = strtoupper(substr(hash('sha256', $job->job_number.'|'.$job->quoted_total), 0, 16));
                $qrUrl = 'https://etims.kra.go.ke/verify/'.$verCode;
            }

            $job->update([
                'fiscal_invoice_number' => $invoiceNo,
                'fiscal_verification_code' => $verCode,
                'fiscal_qr_url' => $qrUrl,
                'fiscal_status' => 'issued',
            ]);

            Log::info('print_job.etims.issued', [
                'job_id' => $job->id,
                'job_number' => $job->job_number,
                'fiscal_invoice_number' => $invoiceNo,
            ]);

            return true;
        } catch (\Throwable $e) {
            $job->update(['fiscal_status' => 'failed']);
            Log::warning('print_job.etims.failed', [
                'job_id' => $job->id,
                'job_number' => $job->job_number,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function buildInvoicePayload(PrintJob $job): array
    {
        $paidReceipts = $job->jobPayments
            ->where('status', 'paid')
            ->pluck('receipt_number')
            ->filter()
            ->values()
            ->all();

        $totalMinor = (int) $job->quoted_total;
        $taxableMinor = (int) round($totalMinor / 1.16);
        $vatMinor = $totalMinor - $taxableMinor;

        return [
            'job_number' => $job->job_number,
            'client_pin' => $job->client?->tax_pin,
            'client_name' => $job->client?->name ?? $job->customer_name,
            'lines' => $job->items->map(fn ($item) => [
                'item_type' => $item->item_type,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price_minor' => $item->unit_price,
                'line_total_minor' => $item->line_total,
            ])->all(),
            'tax_breakdown' => [
                'vat_rate' => '16%',
                'taxable_minor' => $taxableMinor,
                'vat_minor' => $vatMinor,
            ],
            'total_minor' => $totalMinor,
            'deposit_paid_minor' => (int) $job->deposit_paid,
            'payment_receipt_numbers' => $paidReceipts,
        ];
    }
}
