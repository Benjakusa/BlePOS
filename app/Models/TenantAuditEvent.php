<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantAuditEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array', 'occurred_at' => 'datetime'];
    }
}
