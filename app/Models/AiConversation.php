<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiConversation extends Model
{
    protected $fillable = [
        'tenant_id',
        'user_id',
        'status',
        'title',
        'message_count',
        'actions_count',
        'last_message_at',
    ];

    protected $casts = [
        'message_count' => 'integer',
        'actions_count' => 'integer',
        'last_message_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiMessage::class, 'conversation_id');
    }

    public function actionLogs(): HasMany
    {
        return $this->hasMany(AiActionLog::class, 'conversation_id');
    }
}
