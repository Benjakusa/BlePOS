<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformSmsSetting extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['api_key_secret', 'auth_token'];

    protected function casts(): array
    {
        return [
            'api_key_secret' => 'encrypted',
            'auth_token' => 'encrypted',
            'verified_at' => 'datetime',
        ];
    }
}
