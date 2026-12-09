<?php

namespace App\Services;

use App\Jobs\SendSmsCampaignRecipient;
use App\Models\PlatformSmsSetting;
use App\Models\SmsCampaign;
use App\Models\SmsContact;
use App\Models\SmsWallet;
use App\Models\SmsWalletTransaction;
use App\Models\TenantSmsAccount;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SmsCampaignService
{
    public function __construct(private readonly SmsSegmentCalculator $segments) {}

    /** @param list<int> $contactIds */
    public function create(string $scope, ?int $tenantId, ?int $actorId, string $name, string $purpose, string $body, array $contactIds, string $idempotencyKey): SmsCampaign
    {
        if (! in_array($scope, ['platform', 'tenant'], true) || ($scope === 'tenant' && ! $tenantId) || ($scope === 'platform' && $tenantId)) {
            throw ValidationException::withMessages(['scope' => 'Invalid SMS account scope.']);
        }
        if (! in_array($purpose, ['transactional', 'marketing'], true)) {
            throw ValidationException::withMessages(['purpose' => 'Choose transactional or marketing messaging.']);
        }
        if (preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/i', $body, $matches) > 0) {
            $unknown = array_diff(array_map('strtolower', $matches[1]), ['name', 'first_name', 'company', 'account_number']);
            if ($unknown !== []) {
                throw ValidationException::withMessages(['body' => 'Unknown template placeholder: {{'.reset($unknown).'}}.']);
            }
        }

        $contacts = SmsContact::query()
            ->where('account_type', $scope)
            ->where('consent_status', 'opted_in')
            ->whereIn('id', array_unique($contactIds))
            ->when($scope === 'tenant', fn ($query) => $query->where('tenant_id', $tenantId), fn ($query) => $query->whereNull('tenant_id'))
            ->when($purpose === 'marketing', fn ($query) => $query->whereIn('consent_purpose', ['marketing', 'both']))
            ->get();

        if ($contacts->isEmpty()) {
            throw ValidationException::withMessages(['contacts' => 'Select at least one contact with recorded consent for this message type.']);
        }
        if ($contacts->count() !== count(array_unique($contactIds))) {
            throw ValidationException::withMessages(['contacts' => 'Some selected contacts are outside this account or lack the required consent.']);
        }
        if ($scope === 'platform') {
            $limit = (int) (PlatformSmsSetting::query()->first()?->max_campaign_recipients ?? 5000);
            abort_if($contacts->count() > $limit, 422, 'The campaign exceeds the platform recipient limit.');
        } else {
            abort_if($contacts->count() > 1000, 422, 'Tenant campaigns are limited to 1,000 contacts at a time.');
        }

        $rows = $contacts->map(function (SmsContact $contact) use ($body): array {
            $attributes = (array) $contact->attributes;
            $firstName = (string) (preg_split('/\s+/', trim($contact->name))[0] ?? '');
            $values = [
                'name' => $contact->name,
                'first_name' => $firstName,
                'company' => (string) ($attributes['company'] ?? ''),
                'account_number' => (string) ($attributes['account_number'] ?? ''),
            ];
            $rendered = preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/i', fn (array $match): string => $values[strtolower($match[1])] ?? '', $body) ?? $body;

            return [
                'contact' => $contact,
                'body' => $rendered,
                'segments' => max(1, $this->segments->count($rendered)),
            ];
        })->unique(fn (array $row): string => $row['contact']->phone_e164)->values();
        $estimatedSegments = (int) $rows->sum('segments');

        try {
            return DB::transaction(function () use ($scope, $tenantId, $actorId, $name, $purpose, $body, $rows, $estimatedSegments, $idempotencyKey): SmsCampaign {
                $existing = SmsCampaign::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
                if ($existing) {
                    abort_unless($existing->scope === $scope && $existing->tenant_id === $tenantId && $existing->created_by === $actorId
                        && $existing->name === $name && $existing->purpose === $purpose && $existing->body === $body, 409, 'This campaign submission key was already used for different content.');

                    return $existing;
                }
                if ($scope === 'platform') {
                    $settings = PlatformSmsSetting::query()->lockForUpdate()->first();
                    abort_unless($settings && $settings->connection_status === 'connected', 403, 'Platform Twilio must be verified before sending.');
                    $todayEstimate = SmsCampaign::query()->where('scope', 'platform')->whereDate('created_at', today())->whereNotIn('status', ['cancelled'])->sum('estimated_segments');
                    abort_if($todayEstimate + $estimatedSegments > $settings->daily_segment_limit, 422, 'The platform daily SMS segment limit would be exceeded.');
                }
                $wallet = null;
                if ($scope === 'tenant') {
                    $account = TenantSmsAccount::query()->where('tenant_id', $tenantId)->where('status', 'active')->firstOrFail();
                    $wallet = SmsWallet::query()->where('tenant_id', $tenantId)->lockForUpdate()->first();
                    $todayEstimate = SmsCampaign::query()->where('scope', 'tenant')->where('tenant_id', $tenantId)->whereDate('created_at', today())->whereNotIn('status', ['cancelled'])->sum('estimated_segments');
                    abort_if($todayEstimate + $estimatedSegments > $account->daily_segment_limit, 422, 'The tenant daily SMS segment limit would be exceeded.');
                    abort_unless($wallet && $wallet->available_segments >= $estimatedSegments, 422, 'The SMS wallet does not have enough available segments. Ask the platform administrator to add credits.');
                }
                $campaign = SmsCampaign::query()->create([
                    'scope' => $scope,
                    'tenant_id' => $tenantId,
                    'created_by' => $actorId,
                    'name' => $name,
                    'purpose' => $purpose,
                    'body' => $body,
                    'status' => 'queued',
                    'idempotency_key' => $idempotencyKey,
                    'recipient_count' => $rows->count(),
                    'estimated_segments' => $estimatedSegments,
                    'queued_at' => now(),
                ]);

                if ($scope === 'tenant') {
                    abort_unless($wallet, 500, 'The SMS wallet could not be locked.');
                    $wallet->decrement('available_segments', $estimatedSegments);
                    $wallet->increment('reserved_segments', $estimatedSegments);
                    SmsWalletTransaction::query()->create([
                        'tenant_id' => $tenantId,
                        'sms_wallet_id' => $wallet->id,
                        'type' => 'reserve',
                        'segments' => $estimatedSegments,
                        'reference' => 'campaign:'.$campaign->id.':reserve',
                        'reason' => 'Reserve credits for SMS campaign '.$campaign->name,
                        'actor_id' => $actorId,
                    ]);
                }

                foreach ($rows as $row) {
                    /** @var SmsContact $contact */
                    $contact = $row['contact'];
                    $recipient = $campaign->recipients()->create([
                        'tenant_id' => $tenantId,
                        'contact_id' => $contact->id,
                        'phone_e164' => $contact->phone_e164,
                        'recipient_name' => $contact->name,
                        'body' => $row['body'],
                        'segments' => $row['segments'],
                        'status' => 'queued',
                    ]);
                    SendSmsCampaignRecipient::dispatch($recipient->id)->afterCommit();
                }

                return $campaign;
            });
        } catch (QueryException $exception) {
            $existing = SmsCampaign::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing && $existing->scope === $scope && $existing->tenant_id === $tenantId && $existing->created_by === $actorId
                && $existing->name === $name && $existing->purpose === $purpose && $existing->body === $body) {
                return $existing;
            }
            throw $exception;
        }
    }
}
