<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class PrintJob extends Model
{
    use BelongsToShop, BelongsToTenant, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_QUOTED = 'quoted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_IN_PRODUCTION = 'in_production';

    public const STATUS_FINISHING = 'finishing';

    public const STATUS_READY_FOR_PICKUP = 'ready_for_pickup';

    public const STATUS_COLLECTED = 'collected';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_ON_HOLD = 'on_hold';

    public const STATUS_REWORK = 'rework';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_QUOTED,
        self::STATUS_APPROVED,
        self::STATUS_IN_PRODUCTION,
        self::STATUS_FINISHING,
        self::STATUS_READY_FOR_PICKUP,
        self::STATUS_COLLECTED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_ON_HOLD,
        self::STATUS_REWORK,
    ];

    protected $fillable = [
        'uuid',
        'tenant_id',
        'shop_id',
        'job_number',
        'client_id',
        'customer_name',
        'customer_phone',
        'title',
        'status',
        'rush',
        'quoted_total',
        'deposit_required',
        'payment_plan',
        'deposit_paid',
        'final_paid',
        'balance_due',
        'material_cost',
        'labour_cost',
        'deposit_amount',
        'deposit_paid_at',
        'total_amount',
        'deadline_at',
        'quoted_at',
        'approved_at',
        'production_started_at',
        'production_stages',
        'current_production_stage',
        'ready_at',
        'collected_at',
        'completed_at',
        'cancelled_at',
        'delivered_at',
        'cancel_reason',
        'fiscal_invoice_number',
        'fiscal_verification_code',
        'fiscal_qr_url',
        'fiscal_status',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'rush' => 'boolean',
            'quoted_total' => 'integer',
            'deposit_required' => 'integer',
            'production_stages' => 'array',
            'deposit_paid' => 'integer',
            'final_paid' => 'integer',
            'balance_due' => 'integer',
            'material_cost' => 'integer',
            'labour_cost' => 'integer',
            'deposit_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'deposit_paid_at' => 'datetime',
            'delivered_at' => 'datetime',
            'deadline_at' => 'datetime',
            'quoted_at' => 'datetime',
            'approved_at' => 'datetime',
            'production_started_at' => 'datetime',
            'ready_at' => 'datetime',
            'collected_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PrintJob $job): void {
            if (empty($job->uuid)) {
                $job->uuid = (string) Str::uuid();
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PrintJobItem::class, 'print_job_id');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(PrintJobMaterial::class, 'print_job_id');
    }

    public function jobPayments(): HasMany
    {
        return $this->hasMany(PrintJobPayment::class, 'print_job_id');
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(PrintJobStatusHistory::class, 'print_job_id')->orderBy('created_at');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(PrintJobNotification::class, 'print_job_id');
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(PrintQuote::class, 'job_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PrintPayment::class, 'job_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(PrintRevision::class, 'job_id');
    }

    public function materialConsumptions(): HasMany
    {
        return $this->hasMany(PrintMaterialConsumption::class, 'job_id');
    }
}
