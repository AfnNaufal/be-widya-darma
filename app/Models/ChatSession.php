<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class ChatSession extends Model
{
    use HasFactory;

    public const IDLE_MINUTES = 30;

    protected $primaryKey = 'session_id';

    public $timestamps = false;

    protected $fillable = [
        'visitor_token',
        'started_at',
        'ended_at',
        'last_activity_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    public function expiresAt(): ?Carbon
    {
        return $this->last_activity_at?->copy()->addMinutes(self::IDLE_MINUTES);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'session_id', 'session_id');
    }
}
