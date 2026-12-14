<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappWebhookMessage extends Model
{
    protected $table = 'whatsapp_webhook_messages';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];

    protected $casts = [
        'processed_at' => 'datetime',
    ];
}
