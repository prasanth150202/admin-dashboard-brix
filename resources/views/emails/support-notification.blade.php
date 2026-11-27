{{ $ticket->source === 'chatbot' ? ($ticket->ai_active ? 'New messages in a chat the AI is answering' : 'New messages in a chat') : 'New messages on a ticket' }}: {{ $ticket->subject }}

Store: {{ $ticket->shop?->displayName() ?? ($ticket->shop_domain ?: '—') }}@if ($ticket->app) · {{ $ticket->app->name }}@endif

From: {{ $ticket->requesterLabel() }}@if ($ticket->requester_email && $ticket->requester_email !== $ticket->requesterLabel()) <{{ $ticket->requester_email }}>@endif


@foreach ($messages as $m)
{{ $m->sender === 'ai' ? 'AI' : ($m->sender === 'system' ? 'Note' : ($m->user_id ? $m->authorLabel().' (team)' : $m->authorLabel())) }} · {{ $m->created_at?->format('M j, H:i') }}
{{ $m->body }}

@endforeach
{{ $ticket->source === 'chatbot' ? 'Open the chat' : 'Open the ticket' }}: {{ $ticket->source === 'chatbot' ? route('chats.index', ['ticket' => $ticket->id]) : route('tickets.show', $ticket) }}
