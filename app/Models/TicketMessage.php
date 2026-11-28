<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketMessage extends Model
{
    protected $fillable = ['ticket_id', 'user_id', 'sender', 'author_name', 'author_email', 'body', 'buttons', 'is_internal', 'email_message_id'];

    protected function casts(): array
    {
        return ['is_internal' => 'boolean', 'buttons' => 'array'];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function fromTeam(): bool
    {
        return $this->user_id !== null;
    }

    public function authorLabel(): string
    {
        // A teammate may have replied under another name (Chats → "Reply as"); that's what the merchant saw.
        return $this->author_name ?? $this->user?->name ?? $this->author_email ?? 'Merchant';
    }
}
