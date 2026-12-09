<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MpesaTransaction extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_UNKNOWN = 'unknown';

    public const STATUS_SUCCEEDED_PENDING_RECEIPT = 'succeeded_pending_receipt';

    public const STATUS_MANUAL_REVIEW = 'manual_review';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_TIMED_OUT = 'timed_out';

    public const STATUS_REFUND_REQUIRED = 'refund_required';

    /** States in which another STK prompt must not be created for the same sale. */
    public const RETRY_BLOCKING_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_UNKNOWN,
        self::STATUS_SUCCEEDED_PENDING_RECEIPT,
        self::STATUS_MANUAL_REVIEW,
        self::STATUS_TIMED_OUT,
    ];

    /** States from which a valid late STK callback can still settle a payment. */
    public const CALLBACK_SETTLEABLE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_UNKNOWN,
        self::STATUS_SUCCEEDED_PENDING_RECEIPT,
        self::STATUS_MANUAL_REVIEW,
        self::STATUS_FAILED,
        self::STATUS_TIMED_OUT,
    ];

    protected $guarded = ['id'];

    public function setProviderReceiptAttribute(?string $value): void
    {
        $normalized = $value === null ? null : strtoupper(trim($value));
        $this->attributes['provider_receipt'] = $value;
        $this->attributes['receipt_hash'] = $normalized === null || $normalized === ''
            ? null
            : hash('sha256', $normalized);
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'reconciled_at' => 'datetime',
            'manual_review_at' => 'datetime',
            'provider_transaction_at' => 'datetime',
            'operation_completed_at' => 'datetime',
            'refund_recorded_at' => 'datetime',
        ];
    }

    public function credential(): BelongsTo
    {
        return $this->belongsTo(MpesaCredential::class, 'mpesa_credential_id');
    }

    public function platformPayment(): BelongsTo
    {
        return $this->belongsTo(PlatformPayment::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
