<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantSmsAccount extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['auth_token', 'api_key_secret'];

    protected function casts(): array
    {
        return [
            'auth_token' => 'encrypted',
            'api_key_secret' => 'encrypted',
            'provisioned_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
