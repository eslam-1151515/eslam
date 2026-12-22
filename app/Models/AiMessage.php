<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiMessage extends Model
{
    protected $fillable = [
        'conversation_id',
        'tenant_id',
        'role',
        'content',
        'nav_links',
        'attachments',
        'tool_calls',
        'rating',
        'latency_ms',
        'tokens_in',
        'tokens_out',
        'model_used',
    ];

    protected $casts = [
        'nav_links' => 'array',
        'attachments' => 'array',
        'tool_calls' => 'array',
        'latency_ms' => 'integer',
        'tokens_in' => 'integer',
        'tokens_out' => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function actionLogs(): HasMany
    {
        return $this->hasMany(AiActionLog::class, 'message_id');
    }
}
