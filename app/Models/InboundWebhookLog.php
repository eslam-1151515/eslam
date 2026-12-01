<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Traits\BelongsToTenant;

class InboundWebhookLog extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'api_key_id',
        'endpoint',
        'method',
        'ip_address',
        'payload',
        'response_status',
        'response_body',
        'order_reference',
        'external_order_id',
        'duration_ms',
    ];

    protected $casts = [
        'payload' => 'array',
    ];
}
