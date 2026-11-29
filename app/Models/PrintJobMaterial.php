<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrintJobMaterial extends Model
{
    protected $fillable = [
        'print_job_id',
        'print_job_item_id',
        'inventory_item_id',
        'quantity_used',
        'unit',
        'unit_cost',
        'line_total',
        'wastage',
        'recorded_by',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity_used' => 'decimal:3',
            'wastage' => 'decimal:3',
            'unit_cost' => 'integer',
            'line_total' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }

    public function printJob(): BelongsTo
    {
        return $this->belongsTo(PrintJob::class, 'print_job_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PrintJobItem::class, 'print_job_item_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'inventory_item_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
