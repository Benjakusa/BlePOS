<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsDeliveryEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }
}
