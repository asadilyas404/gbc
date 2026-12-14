<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerAddress extends Model
{
    protected $casts = [
        'user_id' => 'integer',
        'zone_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    /**
     * The existing customer_addresses table stores the saved-location label
     * in address_type. Keep the POS WhatsApp flow independent of a new column.
     */
    public function getLabelAttribute($value)
    {
        return $value ?: ($this->attributes['address_type'] ?? null);
    }
}
