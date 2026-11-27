<?php

namespace Tests\Feature;

use App\Models\AppEvent;
use App\Models\AppInstall;
use App\Models\OutboundDelivery;
use App\Models\PartnerApp;
use App\Models\Shop;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Outbound\Outbound;
use App\Services\Outbound\Phone;
use App\Services\Support\TicketIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OutboundTest extends TestCase
{
    use RefreshDatabase;

    private PartnerApp $cartNinja;

    /** What the fake receivers answer; tests change these mid-way. */
    private int $hookStatus = 200;

    /** @var \Closure(Request): \GuzzleHttp\Promise\PromiseInterface */
    private \Closure $brevo;

    /** Exactly what an app's afterAuth hook sends: the Admin API shop query, plus the app. */
    private const SHOP_QUERY_RESULT = [
        'app' => 'Cart Ninja',
        'name' => 'Cool Shop',
        'myshopifyDomain' => 'cool-shop.myshopify.com',
        'email' => 'Owner@CoolShop.com',
        'contactEmail' => 'hello@coolshop.com',
        'shopOwnerName' => 'Asha Rao',
        'billingAddress' => ['phone' => '098765 43210', 'countryCodeV2' => 'IN'],
        'plan' => ['displayName' => 'Basic'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.api_token' => 'app-secret', 'services.brevo.key' => null]);
        $this->cartNinja = PartnerApp::create(['partner_app_id' => '1234', 'name' => 'Cart Ninja']);
        $this->brevo = fn () => Http::response(null, 201);
        Http::fake([
            'hooks.example.test/*' => fn () => Http::response($this->hookStatus < 300 ? ['ok' => true] : 'down', $this->hookStatus),
            'api.brevo.com/*' => fn (Request $r) => ($this->brevo)($r),
        ]);
    }

    private function hook(array $events = ['*']): Webhook
    {
        return Webhook::create(['name' => 'Zapier', 'url' => 'https://hooks.example.test/in', 'secret' => 'whsec_test', 'events' => $events]);
    }

    private function reportInstall(array $override = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer app-secret'])->postJson('/api/installs', $override + self::SHOP_QUERY_RESULT);
    }

    public function test_install_report_saves_the_contact_and_sends_a_signed_webhook(): void
    {
        $this->hook(['app.installed']);

        $this->reportInstall()
            ->assertCreated()
            ->assertJsonPath('install_event_sent', true)
            ->assertJsonPath('data.store.email', 'owner@coolshop.com');

        $shop = Shop::sole();
        $this->assertSame('Asha Rao', $shop->owner_name);
        $this->assertSame('hello@coolshop.com', $shop->contact_email);
        $this->assertSame('098765 43210', $shop->phone);
        $this->assertSame('IN', $shop->country);
        $this->assertSame('Basic', $shop->shopify_plan);

        // Sent right after the response, not left for cron.
        $this->assertSame('sent', OutboundDelivery::sole()->status);
        Http::assertSent(function (Request $request) {
            $body = $request->body();

            return $request->url() === 'https://hooks.example.test/in'
                && $request->header('X-Brix-Event')[0] === 'app.installed'
                && $request->header('X-Brix-Signature')[0] === 'sha256='.hash_hmac('sha256', $body, 'whsec_test')
                && $request['data']['store']['email'] === 'owner@coolshop.com'
                && $request['data']['store']['phone'] === '098765 43210'
                && $request['data']['app']['name'] === 'Cart Ninja';
        });

        // The store page shows the contact to the team.
        $this->actingAs(User::factory()->team()->create())->get(route('stores.show', $shop))
            ->assertOk()->assertSee('Asha Rao')->assertSee('owner@coolshop.com')->assertSee('098765 43210');
    }

    public function test_re_logins_update_the_contact_without_a_second_install_event(): void
    {
        $this->hook();

        $this->reportInstall()->assertJsonPath('install_event_sent', true);
        $this->reportInstall(['shopOwnerName' => 'Asha R.'])->assertOk()->assertJsonPath('install_event_sent', false);
        $this->assertSame('Asha R.', Shop::sole()->owner_name);

        // Once the sync knows it's installed, reports are never treated as new installs.
        $this->assertSame(1, OutboundDelivery::where('event', 'app.installed')->count());

        // After an uninstall, the next report is a reinstall.
        $shop = Shop::sole();
        AppEvent::create(['partner_app_id' => $this->cartNinja->id, 'shop_id' => $shop->id, 'type' => AppEvent::UNINSTALLED, 'occurred_at' => now(), 'dedupe_key' => 'u1']);
        $this->reportInstall()->assertJsonPath('install_event_sent', true);
    }

    public function test_install_report_validation(): void
    {
        $this->reportInstall(['app' => 'Nope'])->assertUnprocessable()->assertJsonValidationErrors('app');
        $this->reportInstall(['myshopifyDomain' => ''])->assertUnprocessable()->assertJsonValidationErrors('shop_domain');
        $this->reportInstall(['email' => 'not-an-email'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->withHeaders(['Authorization' => 'Bearer wrong'])->postJson('/api/installs', self::SHOP_QUERY_RESULT)->assertUnauthorized();

        // snake_case works too.
        $this->withHeaders(['Authorization' => 'Bearer app-secret'])
            ->postJson('/api/installs', ['app' => '1234', 'shop_domain' => 'other-shop', 'email' => 'x@other.com', 'phone' => '+1 415 555 0100'])
            ->assertCreated()->assertJsonPath('data.store.domain', 'other-shop.myshopify.com');
    }

    public function test_brevo_contact_lists_and_sms(): void
    {
        config(['services.brevo.key' => 'xkeysib-test', 'services.brevo.list_id' => 2]);
        $this->cartNinja->update(['brevo_list_id' => 7]);
        $bundles = PartnerApp::create(['partner_app_id' => '5678', 'name' => 'Bundle Builder', 'brevo_list_id' => 9]);

        $this->reportInstall()->assertCreated();

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://api.brevo.com/v3/contacts'
            && $r->header('api-key')[0] === 'xkeysib-test'
            && $r['email'] === 'owner@coolshop.com'
            && $r['updateEnabled'] === true
            && $r['attributes']['FIRSTNAME'] === 'Asha'
            && $r['attributes']['LASTNAME'] === 'Rao'
            && $r['attributes']['SMS'] === '+919876543210'
            && $r['attributes']['APPS_INSTALLED'] === 'Cart Ninja'
            && $r['attributes']['LAST_APP_EVENT'] === 'Installed Cart Ninja'
            && $r['listIds'] === [7, 2]);
        // Taken off the lists of apps it doesn't have.
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['unlinkListIds'] === [9]);
        // Our custom attributes were created first.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/contacts/attributes/normal/APPS_INSTALLED'));
        $this->assertSame('sent', OutboundDelivery::where('target', 'brevo')->sole()->status);

        // Uninstalling (from the sync) takes it off the app's list.
        $this->brevo = fn () => Http::response(null, 204);
        AppEvent::create(['partner_app_id' => $this->cartNinja->id, 'shop_id' => Shop::sole()->id, 'type' => AppEvent::UNINSTALLED, 'occurred_at' => now(), 'dedupe_key' => 'u1']);
        app(Outbound::class)->sendDue();
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.brevo.com/v3/contacts' && ($r['attributes']['APPS_INSTALLED'] ?? null) === '' && $r['listIds'] === [2]);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && collect($r['unlinkListIds'] ?? [])->sort()->values()->all() === [7, 9]);
    }

    public function test_brevo_keeps_the_contact_when_it_rejects_the_phone(): void
    {
        config(['services.brevo.key' => 'xkeysib-test']);
        $this->brevo = fn (Request $r) => match (true) {
            $r->url() !== 'https://api.brevo.com/v3/contacts' => Http::response(['attributes' => []]),
            isset($r['attributes']['SMS']) => Http::response(['code' => 'duplicate_parameter', 'message' => 'SMS is already associated with another Contact'], 400),
            default => Http::response(null, 201),
        };

        $this->reportInstall()->assertCreated();

        $this->assertSame('sent', OutboundDelivery::sole()->status);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.brevo.com/v3/contacts' && ! isset($r['attributes']['SMS']) && $r['email'] === 'owner@coolshop.com');
    }

    public function test_failed_webhooks_retry_then_give_up(): void
    {
        $this->hookStatus = 503;
        $this->hook();
        $this->reportInstall();

        $delivery = OutboundDelivery::sole();
        $this->assertSame('pending', $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(503, $delivery->response_code);
        $this->assertTrue($delivery->next_attempt_at->isFuture());

        // Not due yet: nothing happens.
        $this->assertSame(0, app(Outbound::class)->sendDue());

        foreach (OutboundDelivery::BACKOFF as $i => $minutes) {
            $this->travel($minutes + 1)->minutes();
            $this->assertSame(1, app(Outbound::class)->sendDue());
        }

        $delivery->refresh();
        $this->assertSame('failed', $delivery->status);
        $this->assertSame(count(OutboundDelivery::BACKOFF) + 1, $delivery->attempts);

        // Retry from Settings once the receiver is back.
        $this->hookStatus = 200;
        $this->actingAs(User::factory()->create())->post(route('settings.deliveries.retry', $delivery))->assertRedirect();
        $this->assertSame('sent', $delivery->fresh()->status);
    }

    public function test_sync_events_ticket_setup_and_feature_events(): void
    {
        $hook = $this->hook();
        $shop = Shop::create(['myshopify_domain' => 'cool-shop.myshopify.com', 'name' => 'Cool Shop']);
        $event = fn (string $type, $at, array $extra = []) => AppEvent::create($extra + [
            'partner_app_id' => $this->cartNinja->id, 'shop_id' => $shop->id, 'type' => $type, 'occurred_at' => $at, 'dedupe_key' => uniqid(),
        ]);

        $event('SUBSCRIPTION_CHARGE_ACTIVATED', now(), ['charge_id' => '9', 'charge_name' => 'Pro', 'charge_amount' => 24.99, 'charge_currency' => 'USD', 'charge_test' => false]);
        $event('SUBSCRIPTION_CHARGE_ACTIVATED', now(), ['charge_id' => '8', 'charge_test' => true]); // dev store: not sent
        $event(AppEvent::UNINSTALLED, now()->subYear()); // backfilled history: not sent
        $event(AppEvent::UNINSTALLED, now(), ['reason' => 'Too expensive']);

        $intake = app(TicketIntake::class);
        $ticket = $intake->open('form', ['message' => 'Help', 'email' => 'a@coolshop.com', 'shop_domain' => 'cool-shop']);
        $agent = User::factory()->create();
        $intake->addMessage($ticket, 'Note', $agent, internal: true); // internal: not sent
        $intake->addMessage($ticket, 'Fixed it', $agent);
        $ticket->update(['status' => 'resolved']);
        $intake->addMessage($ticket, 'Thanks!'); // reopens it

        $setup = \App\Models\Setup::create(['shop_id' => $shop->id, 'partner_app_id' => $this->cartNinja->id]);
        $setup->assignTo($agent->id, null)->save();
        $setup->update(['status' => 'done']);

        $feature = \App\Models\FeatureRequest::create(['title' => 'Dark mode']);
        $feature->update(['status' => 'planned']);

        $this->assertSame([
            'app.subscribed', 'app.uninstalled',
            'ticket.created', 'ticket.replied', 'ticket.status_changed', 'ticket.message_received', 'ticket.status_changed',
            'setup.created', 'setup.assigned', 'setup.completed',
            'feature.created', 'feature.status_changed',
        ], OutboundDelivery::orderBy('id')->pluck('event')->all());

        $subscribed = OutboundDelivery::where('event', 'app.subscribed')->sole()->payload;
        $this->assertSame('Pro', $subscribed['plan']['name']);
        $this->assertSame('Too expensive', OutboundDelivery::where('event', 'app.uninstalled')->sole()->payload['reason']);
        $this->assertSame('Help', OutboundDelivery::where('event', 'ticket.created')->sole()->payload['message']['body']);

        // A chat ticket carries the app's conversation ID, so the app can put team replies back in that chat.
        $chat = $intake->open('chatbot', ['message' => 'Hi', 'external_ref' => 'cartninja-chat-12']);
        $intake->addMessage($chat, 'On it', $agent);
        $this->assertSame('cartninja-chat-12', OutboundDelivery::where('event', 'ticket.replied')->latest('id')->first()->payload['ticket']['conversation_id']);

        // Only the events a webhook picked; paused webhooks get nothing.
        OutboundDelivery::query()->delete();
        $hook->update(['events' => ['feature.created']]);
        \App\Models\FeatureRequest::create(['title' => 'A']);
        $ticket->update(['status' => 'pending']);
        $this->assertSame(['feature.created'], OutboundDelivery::pluck('event')->all());
        $hook->update(['is_active' => false]);
        \App\Models\FeatureRequest::create(['title' => 'B']);
        $this->assertSame(1, OutboundDelivery::count());
    }

    public function test_settings_manage_webhooks_and_brevo(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin)->get(route('settings'))->assertOk()->assertSee('Webhooks')->assertSee('Brevo')->assertSee('app.installed');

        $this->actingAs($admin)->post(route('settings.webhooks.store'), ['name' => 'n8n', 'url' => 'https://hooks.example.test/n8n', 'events' => ['app.installed', 'ticket.created']])
            ->assertRedirect();
        $hook = Webhook::sole();
        $this->assertSame(['app.installed', 'ticket.created'], $hook->events);
        $this->assertStringStartsWith('whsec_', $hook->secret);

        $this->actingAs($admin)->post(route('settings.webhooks.store'), ['name' => 'x', 'url' => 'not a url', 'events' => []])
            ->assertSessionHasErrors(['url', 'events']);

        $this->actingAs($admin)->post(route('settings.webhooks.test', $hook))->assertSessionHas('status');
        Http::assertSent(fn (Request $r) => $r->header('X-Brix-Event')[0] === 'ping');

        $this->actingAs($admin)->patch(route('settings.webhooks.update', $hook), ['name' => 'n8n', 'url' => 'https://hooks.example.test/n8n2', 'events' => ['*', 'app.installed']]);
        $this->assertSame(['*'], $hook->fresh()->events);
        $this->actingAs($admin)->patch(route('settings.webhooks.update', $hook), ['is_active' => 0]);
        $this->assertFalse($hook->fresh()->is_active);
        $old = $hook->fresh()->secret;
        $this->actingAs($admin)->post(route('settings.webhooks.secret', $hook));
        $this->assertNotSame($old, $hook->fresh()->secret);

        $this->actingAs($admin)->put(route('settings.brevo.save'), ['lists' => [$this->cartNinja->id => 12]])->assertRedirect();
        $this->assertSame(12, (int) $this->cartNinja->fresh()->brevo_list_id);
        $this->actingAs($admin)->get(route('settings'))->assertOk()->assertSee('n8n')->assertSee('ping');

        $this->actingAs($admin)->delete(route('settings.webhooks.destroy', $hook))->assertRedirect();
        $this->assertSame(0, Webhook::count());

        // Team members can't see or change any of it.
        $team = User::factory()->team()->create();
        $this->actingAs($team)->post(route('settings.webhooks.store'), ['name' => 'x', 'url' => 'https://a.test', 'events' => ['*']])->assertForbidden();
        $this->actingAs($team)->put(route('settings.brevo.save'), [])->assertForbidden();
    }

    public function test_phone_numbers_for_sms(): void
    {
        $this->assertSame('+919876543210', Phone::e164('098765 43210', 'IN'));
        $this->assertSame('+919876543210', Phone::e164('+91 98765-43210', null));
        $this->assertSame('+14155550100', Phone::e164('(415) 555-0100', 'US'));
        $this->assertSame('+14155550100', Phone::e164('1 415 555 0100', 'US'));
        $this->assertSame('+447700900123', Phone::e164('07700 900123', 'GB'));
        $this->assertSame('+447700900123', Phone::e164('0044 7700 900123', 'XX'));
        $this->assertNull(Phone::e164('555 0100', null));
        $this->assertNull(Phone::e164('', 'US'));
    }
}
