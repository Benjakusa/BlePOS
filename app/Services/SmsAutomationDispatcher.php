<?php

namespace App\Services;

use App\Models\SmsAutomation;
use App\Models\SmsCampaign;
use App\Models\SmsContact;
use App\Models\Tenant;
use Illuminate\Validation\ValidationException;
use Throwable;

class SmsAutomationDispatcher
{
    private const EVENTS = ['gym_membership_expiring', 'parcel_received', 'parcel_arrived'];

    public function __construct(private readonly SmsCampaignService $campaigns) {}

    /** @param array<string, string> $values */
    public function dispatch(Tenant $tenant, string $event, int $subjectId, string $phone, array $values = [], ?int $actorId = null): ?SmsCampaign
    {
        if (! in_array($event, self::EVENTS, true) || ! preg_match('/^\+[1-9]\d{7,14}$/', $phone)) {
            return null;
        }
        $automation = SmsAutomation::query()->where('tenant_id', $tenant->id)->where('event_key', $event)->where('is_active', true)->first();
        if (! $automation) {
            return null;
        }
        $contact = SmsContact::query()->where('account_type', 'tenant')->where('tenant_id', $tenant->id)
            ->where('phone_e164', $phone)->where('consent_status', 'opted_in')
            ->whereIn('consent_purpose', ['transactional', 'both'])->first();
        if (! $contact) {
            return null;
        }

        $body = preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/i', function (array $match) use ($values): string {
            $key = strtolower($match[1]);

            return array_key_exists($key, $values) ? $values[$key] : $match[0];
        }, $automation->message_template) ?? $automation->message_template;
        $idempotencyKey = $this->idempotencyKey($tenant->id, $event, $subjectId, (string) ($values['trigger_key'] ?? today()->toDateString()));

        try {
            return $this->campaigns->create(
                'tenant', $tenant->id, $actorId,
                ucfirst(str_replace('_', ' ', $event)).' · '.$subjectId,
                'transactional', $body, [$contact->id], $idempotencyKey,
            );
        } catch (Throwable $exception) {
            if (! $exception instanceof ValidationException) {
                report($exception);
            }

            return null;
        }
    }

    private function idempotencyKey(int $tenantId, string $event, int $subjectId, string $triggerKey): string
    {
        $suffix = substr(hash('sha256', implode(':', [$tenantId, $event, $subjectId, $triggerKey])), 0, 12);

        return '00000000-0000-4000-8000-'.$suffix;
    }
}
