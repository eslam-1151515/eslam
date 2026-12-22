<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiActionLog extends Model
{
    protected $fillable = [
        'conversation_id',
        'message_id',
        'tenant_id',
        'user_id',
        'action_type',
        'entity_type',
        'entity_id',
        'summary',
        'status',
        'requires_confirmation',
        'payload',
        'before_data',
        'after_data',
        'target_url',
        'error_message',
        'confirmed_at',
    ];

    protected $casts = [
        'requires_confirmation' => 'boolean',
        'payload' => 'array',
        'before_data' => 'array',
        'after_data' => 'array',
        'confirmed_at' => 'datetime',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AiMessage::class, 'message_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
