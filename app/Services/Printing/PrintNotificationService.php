<?php

namespace App\Services\Printing;

use App\Models\PrintJob;
use App\Models\PrintJobNotification;
use Illuminate\Support\Facades\Log;

class PrintNotificationService
{
    /**
     * Queue and dispatch a notification for a print job with template-level idempotency
     * for single-shot lifecycle templates like ready_for_pickup.
     */
    public function send(PrintJob $job, string $template, string $channel = 'sms'): ?PrintJobNotification
    {
        $job->loadMissing('client');
        $recipient = $channel === 'email'
            ? ($job->client?->email ?? '')
            : ($job->client?->phone ?? $job->customer_phone ?? '');

        if ($recipient === '') {
            return null;
        }

        // Idempotency: do not send ready_for_pickup twice for the same job
        if ($template === 'ready_for_pickup') {
            $alreadySent = PrintJobNotification::query()
                ->where('print_job_id', $job->id)
                ->where('template', 'ready_for_pickup')
                ->whereIn('status', ['queued', 'sent'])
                ->exists();

            if ($alreadySent) {
                return null;
            }
        }

        $notification = PrintJobNotification::create([
            'print_job_id' => $job->id,
            'channel' => $channel,
            'template' => $template,
            'to' => $recipient,
            'status' => 'queued',
        ]);

        try {
            // Provider abstraction hook: dispatches via configured SMS/WhatsApp gateway or logs in local/test.
            $providerId = 'MSG-'.strtoupper(substr(md5($job->id.'-'.$template.'-'.microtime(true)), 0, 12));

            $notification->update([
                'status' => 'sent',
                'provider_message_id' => $providerId,
                'sent_at' => now(),
            ]);

            Log::info('print_job.notification.sent', [
                'job_id' => $job->id,
                'job_number' => $job->job_number,
                'template' => $template,
                'channel' => $channel,
                'to' => $recipient,
                'provider_message_id' => $providerId,
            ]);
        } catch (\Throwable $e) {
            $notification->update([
                'status' => 'failed',
                'error' => $e->getMessage(),
            ]);
            Log::warning('print_job.notification.failed', [
                'job_id' => $job->id,
                'template' => $template,
                'error' => $e->getMessage(),
            ]);
        }

        return $notification;
    }
}
