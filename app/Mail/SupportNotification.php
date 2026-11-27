<?php

namespace App\Mail;

use App\Models\Ticket;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** Tells the team about new support messages on one ticket or chat, the AI's answers included. */
class SupportNotification extends Mailable
{
    /** @param  Collection<int, \App\Models\TicketMessage>  $messages  the new ones, oldest first */
    public function __construct(public readonly Ticket $ticket, public readonly Collection $messages) {}

    public function envelope(): Envelope
    {
        $where = $this->ticket->shop?->displayName() ?? $this->ticket->requesterLabel();
        $kind = $this->ticket->source === 'chatbot' ? ($this->ticket->ai_active ? 'AI chat' : 'Chat') : 'Ticket';

        return new Envelope(subject: "{$kind}: {$where}".($this->ticket->app ? " · {$this->ticket->app->name}" : '')." {$this->ticket->mailTag()}");
    }

    public function content(): Content
    {
        return new Content(text: 'emails.support-notification');
    }
}
