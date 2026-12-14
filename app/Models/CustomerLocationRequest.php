<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerLocationRequest extends Model
{
    protected $table = 'customer_location_requests';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'branch_id' => 'integer',
        'expires_at' => 'datetime',
        'superseded_at' => 'datetime',
        'received_latitude' => 'float',
        'received_longitude' => 'float',
        'selected_location_id' => 'string',
        'attempt_count' => 'integer',
    ];

    public function savedLocation()
    {
        return $this->belongsTo(CustomerAddress::class, 'selected_location_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
