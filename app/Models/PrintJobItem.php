<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrintJobItem extends Model
{
    use BelongsToShop, BelongsToTenant;

    public const ITEM_TYPES = [
        'banner',
        'tshirt',
        'business_card',
        'sticker',
        'poster',
        'mug',
        'printing',
        'mounting',
        'book',
        'diary',
        'other',
    ];

    protected $fillable = [
        'print_job_id',
        'job_id',
        'tenant_id',
        'shop_id',
        'item_type',
        'description',
        'quantity',
        'specs',
        'unit_price',
        'line_total',
        'total',
        'pricing_breakdown',
        'artwork_status',
        'artwork_file_id',
        'is_labour',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'specs' => 'array',
            'unit_price' => 'integer',
            'line_total' => 'integer',
            'total' => 'decimal:2',
            'pricing_breakdown' => 'array',
            'is_labour' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PrintJobItem $item): void {
            if ($item->print_job_id && ! $item->job_id) {
                $item->job_id = $item->print_job_id;
            } elseif ($item->job_id && ! $item->print_job_id) {
                $item->print_job_id = $item->job_id;
            }
            if (! isset($item->total)) {
                $item->total = round(($item->line_total ?? 0) / 100, 2);
            }
        });
    }

    public function printJob(): BelongsTo
    {
        return $this->belongsTo(PrintJob::class, 'print_job_id');
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(PrintJob::class, 'job_id');
    }
}
