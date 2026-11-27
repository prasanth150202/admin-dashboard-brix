<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutboundDelivery extends Model
{
    /** Minutes to wait before each retry; after the last one the delivery is marked failed (about 8 hours in all). */
    public const BACKOFF = [1, 5, 30, 120, 360];

    protected $fillable = ['uuid', 'target', 'webhook_id', 'event', 'payload', 'status', 'attempts', 'next_attempt_at', 'response_code', 'error', 'sent_at'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'next_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class);
    }

    public function targetLabel(): string
    {
        return $this->target === 'brevo' ? 'Brevo' : ($this->webhook?->name ?? 'Deleted webhook');
    }
}
