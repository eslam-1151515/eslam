<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StorefrontAiMessage extends Model
{
    protected $fillable = [
        'conversation_id',
        'tenant_id',
        'role',
        'content',
        'rich_payload',
        'tool_calls',
        'latency_ms',
        'tokens_in',
        'tokens_out',
        'model_used',
    ];

    protected $casts = [
        'rich_payload' => 'array',
        'tool_calls' => 'array',
        'latency_ms' => 'integer',
        'tokens_in' => 'integer',
        'tokens_out' => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(StorefrontAiConversation::class, 'conversation_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
