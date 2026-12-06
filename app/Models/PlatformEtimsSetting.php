<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformEtimsSetting extends Model
{
    protected $hidden = ['api_key'];

    protected $fillable = [
        'kra_pin',
        'etims_enabled',
        'mode',
        'branch_id',
        'digitax_business_id',
        'api_key',
        'verified_at',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'etims_enabled' => 'boolean',
            'api_key' => 'encrypted',
            'verified_at' => 'datetime',
        ];
    }
}
