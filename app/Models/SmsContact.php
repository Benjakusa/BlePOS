<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsContact extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['attributes' => 'array', 'consented_at' => 'datetime', 'opted_out_at' => 'datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
