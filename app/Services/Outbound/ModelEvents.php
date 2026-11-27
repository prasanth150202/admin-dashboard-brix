<?php

namespace App\Services\Outbound;

use App\Models\AppEvent;
use App\Models\FeatureRequest;
use App\Models\Setup;
use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Support\Facades\Cache;

/**
 * Turns changes in the dashboard into outbound events. Hooked on the models
 * so every path (web, REST API, email, support form, sync) sends the same thing.
 */
class ModelEvents
{
    /** Sync events older than this are history being backfilled, not news. */
    private const FRESH_DAYS = 3;

    public static function register(): void
    {
        AppEvent::created(function (AppEvent $e) {
            if ($e->type === AppEvent::UNINSTALLED) {
                // So a reinstall reported by the app counts as a new install again.
                Cache::forget(self::installKey($e->shop_id, $e->partner_app_id));
            }

            if ($e->occurred_at->lt(now()->subDays(self::FRESH_DAYS))) {
                return;
            }

            $event = match (true) {
                $e->type === AppEvent::UNINSTALLED => 'app.uninstalled',
                $e->type === 'SUBSCRIPTION_CHARGE_ACTIVATED' && ! $e->charge_test => 'app.subscribed',
                $e->type === 'SUBSCRIPTION_CHARGE_CANCELED' && ! $e->charge_test => 'app.subscription_cancelled',
                default => null,
            };
            if ($event === null) {
                return;
            }

            $data = ['app' => Payloads::app($e->app), 'store' => Payloads::store($e->shop), 'occurred_at' => $e->occurred_at->toIso8601String()];
            $data += $event === 'app.uninstalled'
                ? ['reason' => $e->reason]
                : ['plan' => ['name' => $e->charge_name, 'amount' => $e->charge_amount, 'currency' => $e->charge_currency, 'charge_id' => $e->charge_id]];

            self::emit($event, $data, $e->shop);
        });

        TicketMessage::created(function (TicketMessage $m) {
            if ($m->is_internal) {
                return;
            }

            if (! $m->user_id && ! $m->sender) {
                app(Outbound::class)->notifyTeam($m->ticket);
            }

            $first = ! TicketMessage::where('ticket_id', $m->ticket_id)->where('id', '<', $m->id)->exists();
            // The app's own AI answers and notes go back to no one: the app already has them.
            if ($m->sender && ! $first) {
                return;
            }
            $event = $first ? 'ticket.created' : ($m->user_id ? 'ticket.replied' : 'ticket.message_received');

            self::emit($event, ['ticket' => Payloads::ticket($m->ticket), 'message' => Payloads::message($m)]);
        });

        Ticket::updated(function (Ticket $t) {
            if ($t->wasChanged('status')) {
                self::emit('ticket.status_changed', ['ticket' => Payloads::ticket($t), 'from' => $t->getOriginal('status'), 'to' => $t->status]);
            }
        });

        Setup::created(fn (Setup $s) => self::emit('setup.created', ['setup' => Payloads::setup($s)]));

        Setup::updated(function (Setup $s) {
            if ($s->wasChanged('assignee_id') && $s->assignee_id) {
                self::emit('setup.assigned', ['setup' => Payloads::setup($s)]);
            }
            if ($s->wasChanged('status') && $s->status === 'done') {
                self::emit('setup.completed', ['setup' => Payloads::setup($s)]);
            }
        });

        FeatureRequest::created(fn (FeatureRequest $f) => self::emit('feature.created', ['feature' => Payloads::feature($f)]));

        FeatureRequest::updated(function (FeatureRequest $f) {
            if ($f->wasChanged('status')) {
                self::emit('feature.status_changed', ['feature' => Payloads::feature($f), 'from' => $f->getOriginal('status'), 'to' => $f->status]);
            }
        });
    }

    public static function installKey(int $shopId, int $appId): string
    {
        return "install-reported:{$shopId}:{$appId}";
    }

    private static function emit(string $event, array $data, $contactShop = null): void
    {
        app(Outbound::class)->emit($event, $data, $contactShop);
    }
}
