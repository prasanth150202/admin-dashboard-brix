<?php

namespace App\Http\Controllers;

use App\Mail\TicketReply;
use App\Models\PartnerApp;
use App\Models\QuickReply;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\Support\TicketIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The live chat inbox: tickets from the apps' in-app chats (source "chatbot"),
 * shown as a messenger. The page polls feed() for the list and new messages.
 * Replies reach the merchant's chat through the ticket.replied webhook.
 */
class ChatsController extends Controller
{
    /** Up to 3 link buttons on a reply or quick reply. */
    private const BUTTON_RULES = [
        'buttons' => ['nullable', 'array', 'max:3'],
        'buttons.*.label' => ['required', 'string', 'max:40'],
        'buttons.*.url' => ['required', 'url:http,https', 'max:2000'],
    ];

    private static function cleanButtons(array $buttons): array
    {
        return collect($buttons)->map(fn ($b) => ['label' => trim($b['label']), 'url' => trim($b['url'])])->values()->all();
    }

    private const FILTERS = ['waiting', 'active', 'ai', 'resolved', 'all'];

    public function index(Request $request)
    {
        return view('chats.index', [
            'selected' => $request->integer('ticket') ?: null,
            'apps' => PartnerApp::orderBy('name')->get(['id', 'name']),
            'users' => User::orderBy('name')->get(['id', 'name']),
            'statuses' => Ticket::STATUSES,
            'quickReplies' => QuickReply::orderBy('position')->orderBy('id')->get(['id', 'title', 'body', 'buttons']),
        ]);
    }

    public function storeQuickReply(Request $request): JsonResponse
    {
        $reply = QuickReply::create($this->validateQuickReply($request) + ['position' => (int) QuickReply::max('position') + 1]);

        return response()->json(['reply' => $reply->only('id', 'title', 'body', 'buttons')], 201);
    }

    public function updateQuickReply(Request $request, QuickReply $quickReply): JsonResponse
    {
        $quickReply->update($this->validateQuickReply($request));

        return response()->json(['reply' => $quickReply->only('id', 'title', 'body', 'buttons')]);
    }

    public function destroyQuickReply(QuickReply $quickReply): JsonResponse
    {
        $quickReply->delete();

        return response()->json(['ok' => true]);
    }

    private function validateQuickReply(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:60'],
            'body' => ['required', 'string', 'max:5000'],
            ...self::BUTTON_RULES,
        ]);
        $data['buttons'] = self::cleanButtons($data['buttons'] ?? []) ?: null;

        return $data;
    }

    public function feed(Request $request): JsonResponse
    {
        $filter = in_array($request->input('filter'), self::FILTERS, true) ? $request->input('filter') : 'active';
        $search = trim((string) $request->input('q'));

        $chats = Ticket::where('source', 'chatbot')
            ->with(['shop', 'app', 'assignee', 'lastPublicMessage'])
            ->when(in_array($filter, ['active', 'waiting', 'ai'], true), fn ($q) => $q->active())
            ->when($filter === 'ai', fn ($q) => $q->where('ai_active', true))
            ->when($filter === 'resolved', fn ($q) => $q->where('status', 'resolved'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('subject', 'like', "%{$search}%")
                ->orWhere('shop_domain', 'like', "%{$search}%")
                ->orWhere('requester_name', 'like', "%{$search}%")
                ->orWhere('requester_email', 'like', "%{$search}%")))
            ->orderByDesc('last_activity_at')
            ->limit(150)
            ->get()
            ->map(fn (Ticket $t) => $this->summary($t))
            ->when($filter === 'waiting', fn ($c) => $c->where('waiting', true))
            ->values();

        $thread = null;
        if ($ticket = Ticket::with(['shop', 'app', 'assignee'])->find($request->integer('ticket'))) {
            $thread = [
                'ticket' => $this->summary($ticket->load('lastPublicMessage')) + [
                    'store_url' => $ticket->shop ? route('stores.show', $ticket->shop) : null,
                    'ticket_url' => route('tickets.show', $ticket),
                    'email' => $ticket->requester_email,
                    'app_id' => $ticket->partner_app_id,
                    'assignee_id' => $ticket->assignee_id,
                ],
                'bubbles' => $this->bubbles($ticket, $request->integer('after')),
            ];
        }

        return response()->json([
            'chats' => $chats,
            'waiting' => Ticket::where('source', 'chatbot')->active()->get()->load('lastPublicMessage')->filter(fn ($t) => $this->isWaiting($t))->count(),
            'thread' => $thread,
        ]);
    }

    public function send(Request $request, Ticket $ticket, TicketIntake $intake): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:20000'],
            'internal' => ['nullable', 'boolean'],
            'email' => ['nullable', 'boolean'],
            // The name the merchant sees on the reply; defaults to the teammate's own.
            'as' => ['nullable', 'string', 'max:80'],
            ...self::BUTTON_RULES,
        ]);
        $internal = (bool) ($data['internal'] ?? false);

        $message = $intake->addMessage($ticket, $data['body'], $request->user(), $internal, name: $internal ? null : ($data['as'] ?? null), buttons: self::cleanButtons($data['buttons'] ?? []));
        $emailed = false;

        // The reply reaches the app chat by webhook; email is optional, for a merchant who has left the app.
        if (! $internal && ($data['email'] ?? false) && $ticket->requester_email) {
            $message->forceFill(['email_message_id' => 'ticket-'.$ticket->id.'-'.$message->id.'-'.Str::random(8).'@'.(parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost')])->save();
            try {
                Mail::to($ticket->requester_email, $ticket->requester_name)->send(new TicketReply($message));
                $emailed = true;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return response()->json(['ok' => true, 'emailed' => $emailed, 'bubbles' => $this->bubbles($ticket, $message->id - 1)]);
    }

    public function update(Request $request, Ticket $ticket): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(array_keys(Ticket::STATUSES))],
            'assignee_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'partner_app_id' => ['sometimes', 'nullable', 'integer', 'exists:partner_apps,id'],
        ]);

        if (isset($data['status'])) {
            $data['resolved_at'] = $data['status'] === 'resolved' ? ($ticket->resolved_at ?? now()) : null;
        }
        $ticket->forceFill($data)->save();

        return response()->json(['ok' => true]);
    }

    private function summary(Ticket $t): array
    {
        $last = $t->lastPublicMessage;

        return [
            'id' => $t->id,
            'number' => $t->number(),
            'title' => $t->shop?->displayName() ?? ($t->requester_name ?: ($t->shop_domain ?: $t->subject)),
            'who' => $t->requester_name ?: $t->requester_email,
            'domain' => $t->shop_domain,
            'app' => $t->app?->name,
            'status' => $t->status,
            'assignee' => $t->assignee?->name,
            'preview' => $last ? Str::limit(Str::squish($this->lastBubble($last)['body'] ?? $last->body), 90) : '',
            'last_from' => $last ? ['team' => 'team', 'internal' => 'team', 'ai' => 'ai'][$this->lastBubble($last)['kind'] ?? ''] ?? 'merchant' : null,
            'ai' => (bool) $t->ai_active,
            'at' => $t->last_activity_at?->toIso8601String(),
            'waiting' => $this->isWaiting($t),
        ];
    }

    /** Open, not with the app's AI, and the merchant spoke last: someone should answer. */
    private function isWaiting(Ticket $t): bool
    {
        $last = $t->lastPublicMessage;

        // A chat whose last line is the AI's answer isn't waiting on the team; a hand-off note at the end is.
        return $t->status === 'open' && ! $t->ai_active && $last && ! $last->user_id
            && ! in_array($this->lastBubble($last)['kind'] ?? null, ['ai', 'team'], true);
    }

    private function lastBubble(TicketMessage $m): ?array
    {
        $bubbles = $this->split($m, $this->teamNames());

        return $bubbles ? end($bubbles) : null;
    }

    /** The thread after message $after, as chat bubbles (a pasted transcript becomes one bubble per line). */
    private function bubbles(Ticket $ticket, int $after = 0): array
    {
        $names = $this->teamNames();

        return TicketMessage::with('user')
            ->where('ticket_id', $ticket->id)
            ->where('id', '>', $after)
            ->orderBy('id')
            ->get()
            ->flatMap(fn (TicketMessage $m) => $this->split($m, $names))
            ->values()
            ->all();
    }

    /**
     * One message → bubbles. The apps send the chat so far as the first
     * message ("Merchant: …\n\nBRIX AI: …"); that is split back into the
     * conversation it came from. Anything else is one bubble.
     */
    private function split(TicketMessage $m, array $teamNames): array
    {
        $base = ['id' => $m->id, 'at' => $m->created_at?->toIso8601String()];

        if ($m->user_id) {
            return [$base + ['key' => "m{$m->id}", 'kind' => $m->is_internal ? 'internal' : 'team', 'author' => $m->authorLabel(), 'body' => $m->body, 'buttons' => $m->buttons ?? []]];
        }
        if ($m->sender) {
            return [$base + ['key' => "m{$m->id}", 'kind' => $m->sender === 'ai' ? 'ai' : 'note', 'author' => $m->authorLabel(), 'body' => $m->body]];
        }

        $speaker = '/^(Merchant|BRIX AI|Brix AI|Note|'.implode('|', array_map(fn ($n) => preg_quote($n, '/'), $teamNames)).'): /u';
        $blocks = preg_split('/\R{2,}/u', trim($m->body));

        $opens = fn (?string $b) => (bool) preg_match('/^(Merchant|BRIX AI|Brix AI|Note): /u', (string) $b);
        if (! $opens($blocks[0] ?? null) && ! (count($blocks) > 1 && $opens($blocks[1]))) {
            return [$base + ['key' => "m{$m->id}", 'kind' => 'merchant', 'author' => $m->authorLabel(), 'body' => $m->body]];
        }

        $out = [];
        foreach ($blocks as $block) {
            if (preg_match($speaker, $block, $hit)) {
                $who = $hit[1];
                $out[] = $base + [
                    'key' => "m{$m->id}-".count($out),
                    'kind' => match ($who) { 'Merchant' => 'merchant', 'BRIX AI', 'Brix AI' => 'ai', 'Note' => 'note', default => 'team' },
                    'author' => $who === 'Merchant' ? $m->authorLabel() : $who,
                    'body' => substr($block, strlen($hit[0])),
                ];
            } elseif ($out) {
                $out[count($out) - 1]['body'] .= "\n\n".$block;
            } else {
                // The heading an app puts above an earlier chat.
                $out[] = $base + ['key' => "m{$m->id}-0", 'kind' => 'note', 'author' => '', 'body' => $block];
            }
        }

        return $out;
    }

    private function teamNames(): array
    {
        static $names = null;

        return $names ??= [...User::pluck('name')->all(), 'BRIX team', 'Brix team'];
    }
}
