<?php

namespace App\Services\Outbound;

use App\Mail\SupportNotification;
use App\Models\OutboundDelivery;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\Shop;
use App\Models\Webhook;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Everything the dashboard sends out: webhook calls and Brevo contact
 * updates. emit() only records what to send; sendDue() sends it, right
 * after the current request and again every minute from cron, retrying
 * failures on OutboundDelivery::BACKOFF.
 */
class Outbound
{
    public const EVENTS = [
        'app.installed' => 'App installed, with the merchant’s email and phone',
        'app.uninstalled' => 'App uninstalled',
        'app.subscribed' => 'Paid plan started or changed',
        'app.subscription_cancelled' => 'Plan charge cancelled (also sent for the old charge on a plan change)',
        'ticket.created' => 'Ticket created',
        'ticket.message_received' => 'Merchant wrote on a ticket',
        'ticket.replied' => 'Team replied to the merchant',
        'ticket.status_changed' => 'Ticket status changed',
        'setup.created' => 'Setup started',
        'setup.assigned' => 'Setup assigned',
        'setup.completed' => 'Setup completed',
        'feature.created' => 'Feature request created',
        'feature.status_changed' => 'Feature request status changed',
    ];

    private bool $sendScheduled = false;

    public function __construct(private readonly BrevoClient $brevo) {}

    /**
     * Records $event for every webhook that wants it and, when $contactShop is
     * given, a Brevo update for that store. Never throws: sending out must not
     * break the ticket, sync or install that triggered it.
     */
    public function emit(string $event, array $data, ?Shop $contactShop = null): void
    {
        try {
            foreach (Webhook::where('is_active', true)->get() as $hook) {
                if ($hook->wants($event)) {
                    $this->record('webhook', $event, $data, $hook->id);
                }
            }

            if ($contactShop) {
                $this->syncContact($contactShop, $event, $data['app']['id'] ?? null);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Queues a Brevo create-or-update for the store, if Brevo is set up and the store has an email. */
    public function syncContact(Shop $shop, string $event = 'contact.updated', ?int $appId = null): bool
    {
        if (! $this->brevo->isConfigured() || ! ($shop->email || $shop->contact_email)) {
            return false;
        }

        $this->record('brevo', $event, ['shop_id' => $shop->id, 'app_id' => $appId, 'event' => $event]);

        return true;
    }

    /**
     * Emails the support notification list about new messages on $ticket.
     * Waits 2 minutes so a burst of messages arrives as one email, and
     * never queues a second email for a ticket while one is waiting.
     */
    public function notifyTeam(Ticket $ticket): void
    {
        try {
            if (Setting::notifyEmails() === []) {
                return;
            }
            $waiting = OutboundDelivery::where('target', 'email')->where('status', 'pending')
                ->where('payload->ticket_id', $ticket->id)->exists();
            if (! $waiting) {
                $this->record('email', 'support.message', ['ticket_id' => $ticket->id], schedule: false)
                    ->forceFill(['next_attempt_at' => now()->addMinutes(2)])->save();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Sends a test event to one webhook straight away. */
    public function ping(Webhook $hook): OutboundDelivery
    {
        $delivery = $this->record('webhook', 'ping', ['message' => 'Test from the Brix Partner Dashboard.', 'webhook' => $hook->name], $hook->id, schedule: false);
        $this->attempt($this->claim($delivery->id));

        return $delivery->fresh();
    }

    /** Puts a delivery back in line and tries it now. */
    public function retry(OutboundDelivery $delivery): OutboundDelivery
    {
        $delivery->forceFill(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()])->save();

        if ($claimed = $this->claim($delivery->id)) {
            $this->attempt($claimed);
        }

        return $delivery->fresh();
    }

    /** @return int how many deliveries were tried */
    public function sendDue(int $limit = 100): int
    {
        $ids = OutboundDelivery::where('status', 'pending')
            ->where('next_attempt_at', '<=', now())
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $tried = 0;
        foreach ($ids as $id) {
            if ($delivery = $this->claim($id)) {
                $this->attempt($delivery);
                $tried++;
            }
        }

        return $tried;
    }

    private function record(string $target, string $event, array $payload, ?int $webhookId = null, bool $schedule = true): OutboundDelivery
    {
        $delivery = OutboundDelivery::create([
            'uuid' => (string) Str::uuid(),
            'target' => $target,
            'webhook_id' => $webhookId,
            'event' => $event,
            'payload' => $payload,
            'status' => 'pending',
            'next_attempt_at' => now(),
        ]);

        // Send once the response is out, so the caller isn't kept waiting. Cron picks up anything left.
        if ($schedule && ! $this->sendScheduled) {
            $this->sendScheduled = true;
            app()->terminating(function () {
                $this->sendScheduled = false;
                try {
                    $this->sendDue(25);
                } catch (Throwable $e) {
                    report($e);
                }
            });
        }

        return $delivery;
    }

    /**
     * Takes a delivery for this process by bumping its attempt count only if
     * nobody else has, so cron and an after-request send never both send it.
     */
    private function claim(int $id): ?OutboundDelivery
    {
        $delivery = OutboundDelivery::find($id);
        if (! $delivery || $delivery->status !== 'pending') {
            return null;
        }

        $won = OutboundDelivery::whereKey($id)
            ->where('status', 'pending')
            ->where('attempts', $delivery->attempts)
            ->update(['attempts' => $delivery->attempts + 1, 'next_attempt_at' => now()->addMinutes(15), 'updated_at' => now()]);

        return $won ? $delivery->fresh() : null;
    }

    private function attempt(OutboundDelivery $delivery): void
    {
        $code = null;
        $error = null;
        $permanent = false;

        try {
            $code = match ($delivery->target) {
                'brevo' => $this->sendToBrevo($delivery),
                'email' => $this->sendNotification($delivery),
                default => $this->sendWebhook($delivery),
            };
        } catch (DeliveryException $e) {
            [$code, $error, $permanent] = [$e->status, $e->getMessage(), $e->permanent];
        } catch (Throwable $e) {
            $error = mb_strimwidth($e->getMessage(), 0, 500);
        }

        if ($error === null) {
            $delivery->forceFill(['status' => 'sent', 'response_code' => $code, 'error' => null, 'sent_at' => now(), 'next_attempt_at' => null])->save();

            return;
        }

        $wait = OutboundDelivery::BACKOFF[$delivery->attempts - 1] ?? null;
        $delivery->forceFill([
            'status' => $permanent || $wait === null ? 'failed' : 'pending',
            'response_code' => $code,
            'error' => $error,
            'next_attempt_at' => $permanent || $wait === null ? null : now()->addMinutes($wait),
        ])->save();
    }

    private function sendWebhook(OutboundDelivery $delivery): int
    {
        $hook = $delivery->webhook ?? throw DeliveryException::permanent('The webhook was deleted.');

        $body = json_encode([
            'id' => $delivery->uuid,
            'event' => $delivery->event,
            'created_at' => $delivery->created_at->toIso8601String(),
            'data' => $delivery->payload,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $response = Http::timeout(10)
            ->withHeaders([
                'User-Agent' => 'Brix-Partner-Dashboard',
                'X-Brix-Event' => $delivery->event,
                'X-Brix-Delivery' => $delivery->uuid,
                'X-Brix-Signature' => 'sha256='.hash_hmac('sha256', $body, $hook->secret),
            ])
            ->withBody($body, 'application/json')
            ->post($hook->url);

        if ($response->failed()) {
            throw new DeliveryException("HTTP {$response->status()}: ".mb_strimwidth(trim(strip_tags($response->body())), 0, 300), $response->status());
        }

        return $response->status();
    }

    private function sendNotification(OutboundDelivery $delivery): ?int
    {
        $ticket = Ticket::with(['shop', 'app'])->find($delivery->payload['ticket_id'] ?? 0) ?? throw DeliveryException::permanent('The ticket was deleted.');
        $to = Setting::notifyEmails() ?: throw DeliveryException::permanent('No one is on the notification list.');

        $messages = $ticket->messages()->with('user')->where('is_internal', false)
            ->where('id', '>', (int) $ticket->notified_message_id)->orderBy('id')->get();
        if ($messages->isEmpty()) {
            return null;
        }

        Mail::to($to)->send(new SupportNotification($ticket, $messages));
        $ticket->forceFill(['notified_message_id' => $messages->max('id')])->saveQuietly();

        return null;
    }

    private function sendToBrevo(OutboundDelivery $delivery): int
    {
        if (! $this->brevo->isConfigured()) {
            throw DeliveryException::permanent('Brevo isn’t set up: BREVO_API_KEY is empty.');
        }

        $shop = Shop::find($delivery->payload['shop_id'] ?? 0) ?? throw DeliveryException::permanent('The store was deleted.');
        $contact = BrevoContact::build($shop, $delivery->payload['event'] ?? $delivery->event, $delivery->payload['app_id'] ?? null)
            ?? throw DeliveryException::permanent('The store has no email.');

        return $this->brevo->upsert($contact);
    }
}
