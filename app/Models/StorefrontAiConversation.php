<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StorefrontAiConversation extends Model
{
    protected $fillable = [
        'tenant_id',
        'visitor_token',
        'persona_name',
        'persona_avatar',
        'dialect',
        'currency',
        'status',
        'customer_name',
        'customer_phone',
        'order_id',
        'order_reference',
        'ip_address',
        'message_count',
        'off_topic_count',
        'last_message_at',
    ];

    protected $casts = [
        'message_count' => 'integer',
        'off_topic_count' => 'integer',
        'last_message_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(StorefrontAiMessage::class, 'conversation_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
