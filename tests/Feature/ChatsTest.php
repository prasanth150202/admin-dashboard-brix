<?php

namespace Tests\Feature;

use App\Models\OutboundDelivery;
use App\Models\PartnerApp;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Support\TicketIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ChatsTest extends TestCase
{
    use RefreshDatabase;

    private function chat(): Ticket
    {
        // What an app sends on hand-off: the chat so far as one message.
        return app(TicketIntake::class)->open('chatbot', [
            'message' => "Merchant: Cart drawer is blank\n\nBRIX AI: Is the app embed on?\n\nMerchant: Yes\n\nNote: A member of the team will reply here.",
            'external_ref' => 'cartninja-chat-5', 'name' => 'Althaf', 'email' => 'althaf@elther.com', 'shop_domain' => 'elther',
        ]);
    }

    public function test_inbox_lists_chats_and_splits_the_transcript_into_bubbles(): void
    {
        $ticket = $this->chat();
        app(TicketIntake::class)->open('email', ['message' => 'Not a chat', 'email' => 'x@y.com']);
        $user = User::factory()->team()->create();

        $this->actingAs($user)->get(route('chats.index'))->assertOk()->assertSee('Chats');

        $feed = $this->actingAs($user)->getJson(route('chats.feed', ['ticket' => $ticket->id]))->assertOk();
        $feed->assertJsonCount(1, 'chats')
            ->assertJsonPath('chats.0.waiting', true)
            ->assertJsonPath('waiting', 1)
            ->assertJsonPath('chats.0.preview', 'A member of the team will reply here.');
        $this->assertSame(
            [['merchant', 'Cart drawer is blank'], ['ai', 'Is the app embed on?'], ['merchant', 'Yes'], ['note', 'A member of the team will reply here.']],
            collect($feed->json('thread.bubbles'))->map(fn ($b) => [$b['kind'], $b['body']])->all(),
        );
        $this->assertSame('Althaf', $feed->json('thread.bubbles.0.author'));

        // Polling with ?after only returns what's new.
        $after = $feed->json('thread.bubbles.3.id');
        $this->actingAs($user)->getJson(route('chats.feed', ['ticket' => $ticket->id, 'after' => $after]))->assertJsonCount(0, 'thread.bubbles');
        app(TicketIntake::class)->addMessage($ticket, 'Still blank', name: 'Althaf');
        $this->actingAs($user)->getJson(route('chats.feed', ['ticket' => $ticket->id, 'after' => $after]))
            ->assertJsonPath('thread.bubbles.0.kind', 'merchant')->assertJsonPath('thread.bubbles.0.body', 'Still blank');
    }

    public function test_replying_goes_to_the_app_and_notes_stay_internal(): void
    {
        Http::fake();
        Mail::fake();
        Webhook::create(['name' => 'Cart Ninja', 'url' => 'https://cart.test/hook', 'secret' => 's', 'events' => ['ticket.replied']]);
        $ticket = $this->chat();
        $user = User::factory()->team()->create(['name' => 'Priya']);

        $this->actingAs($user)->postJson(route('chats.send', $ticket), ['body' => 'Turning it on for you now'])
            ->assertOk()->assertJsonPath('bubbles.0.kind', 'team')->assertJsonPath('bubbles.0.author', 'Priya');
        $this->actingAs($user)->postJson(route('chats.send', $ticket), ['body' => 'Their theme is custom', 'internal' => true])
            ->assertOk()->assertJsonPath('bubbles.0.kind', 'internal');

        // Only the reply went to the app; nothing was emailed unless asked.
        $this->assertSame(1, OutboundDelivery::where('event', 'ticket.replied')->count());
        Mail::assertNothingSent();
        $this->actingAs($user)->getJson(route('chats.feed'))->assertJsonPath('chats.0.waiting', false)->assertJsonPath('chats.0.last_from', 'team');

        $this->actingAs($user)->postJson(route('chats.send', $ticket), ['body' => 'Done, please check', 'email' => true])->assertJsonPath('emailed', true);
        Mail::assertSent(\App\Mail\TicketReply::class, fn ($m) => $m->hasTo('althaf@elther.com'));
    }

    public function test_a_short_app_name_finds_the_full_partner_app_name(): void
    {
        $cart = PartnerApp::create(['partner_app_id' => '11', 'name' => 'Cart Ninja ‑ Cart Drawer & Upsell']);
        PartnerApp::create(['partner_app_id' => '22', 'name' => 'Brix TryOn: Virtual Try-On']);
        PartnerApp::create(['partner_app_id' => '33', 'name' => 'Brix TryOn Lite']);
        $intake = app(TicketIntake::class);

        $this->assertSame($cart->id, $intake->resolveApp('cart ninja')?->id);
        $this->assertNull($intake->resolveApp('Brix TryOn')); // two matches: don't guess
        $this->assertSame('33', $intake->resolveApp('Brix TryOn Lite')?->partner_app_id);
        $this->assertSame('22', $intake->resolveApp('22')?->partner_app_id);
    }

    public function test_the_api_key_decides_the_app(): void
    {
        $cart = PartnerApp::create(['partner_app_id' => '11', 'name' => 'Brix Cart Drawer']);
        $admin = User::factory()->create();
        [$key, $token] = \App\Models\ApiKey::generate('Cart Ninja chat', $admin);
        $api = fn (array $body) => $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson('/api/tickets', $body);

        // A key without an app, and a name that matches nothing: no app yet.
        $id = $api(['message' => 'Hi', 'conversation_id' => 'cartninja-chat-9', 'app' => 'Cart Ninja'])->assertCreated()->json('data.id');
        $this->assertNull(Ticket::find($id)->partner_app_id);

        // Settings → API keys: this key is for Cart Ninja. The chat's next message fills the app in.
        $this->actingAs($admin)->patch(route('settings.api-keys.update', $key), ['partner_app_id' => $cart->id])->assertRedirect();
        $api(['message' => 'Hello?', 'conversation_id' => 'cartninja-chat-9', 'app' => 'Cart Ninja'])->assertOk();
        $this->assertSame($cart->id, Ticket::find($id)->partner_app_id);

        // New chats and installs with that key get the app straight away.
        $this->assertSame('Brix Cart Drawer', $api(['message' => 'New', 'conversation_id' => 'cartninja-chat-10', 'app' => 'Whatever'])->json('data.app.name'));
        $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson('/api/installs', ['myshopifyDomain' => 'elther.myshopify.com', 'email' => 'a@elther.com'])
            ->assertCreated()->assertJsonPath('data.app.name', 'Brix Cart Drawer');

        // A name that does match still wins, and the key's app is picked when the key is made.
        $tryon = PartnerApp::create(['partner_app_id' => '22', 'name' => 'Brix TryOn']);
        $this->assertSame('Brix TryOn', $api(['message' => 'x', 'conversation_id' => 'c-11', 'app' => 'Brix TryOn'])->json('data.app.name'));
        $this->actingAs($admin)->post(route('settings.api-keys.store'), ['name' => 'TryOn chat', 'partner_app_id' => $tryon->id]);
        $this->assertSame($tryon->id, \App\Models\ApiKey::where('name', 'TryOn chat')->value('partner_app_id'));
        $this->actingAs($admin)->get(route('settings'))->assertOk()->assertSee('For Brix TryOn');
    }

    public function test_admins_can_rename_an_app_so_chats_match_it(): void
    {
        $app = PartnerApp::create(['partner_app_id' => '11', 'name' => 'Brix ‑ Cart Drawer & Upsell']);
        PartnerApp::create(['partner_app_id' => '22', 'name' => 'Brix TryOn']);
        $admin = User::factory()->create();

        $this->actingAs($admin)->patch(route('settings.apps.update', $app), ['name' => '  Cart Ninja '])->assertRedirect()->assertSessionHas('status');
        $this->assertSame('Cart Ninja', $app->fresh()->name);
        $this->assertSame($app->id, app(TicketIntake::class)->resolveApp('Cart Ninja')?->id);

        $this->actingAs($admin)->patch(route('settings.apps.update', $app), ['name' => 'brix tryon'])->assertSessionHasErrors('name');
        $this->actingAs($admin)->patch(route('settings.apps.update', $app), ['name' => ''])->assertSessionHasErrors('name');
        $this->actingAs(User::factory()->team()->create())->patch(route('settings.apps.update', $app), ['name' => 'X'])->assertForbidden();
        $this->actingAs($admin)->get(route('settings'))->assertOk()->assertSee('Cart Ninja');
    }

    public function test_a_reply_can_go_out_under_another_name(): void
    {
        Http::fake();
        Webhook::create(['name' => 'Cart Ninja', 'url' => 'https://cart.test/hook', 'secret' => 's', 'events' => ['ticket.replied']]);
        $ticket = $this->chat();
        $user = User::factory()->team()->create(['name' => 'Priya']);

        $this->actingAs($user)->postJson(route('chats.send', $ticket), ['body' => 'Fixed it', 'as' => 'Brix Support'])
            ->assertOk()->assertJsonPath('bubbles.0.author', 'Brix Support');
        // The app gets that name, and the reply is still Priya's.
        $this->assertSame('Brix Support', OutboundDelivery::where('event', 'ticket.replied')->sole()->payload['message']['author']['name']);
        $this->assertSame($user->id, \App\Models\TicketMessage::where("ticket_id", $ticket->id)->orderByDesc("id")->value("user_id"));

        // Empty means her own name; internal notes always carry her own name.
        $this->actingAs($user)->postJson(route('chats.send', $ticket), ['body' => 'Hi', 'as' => ' '])->assertJsonPath('bubbles.0.author', 'Priya');
        $this->actingAs($user)->postJson(route('chats.send', $ticket), ['body' => 'Note', 'internal' => true, 'as' => 'Brix Support'])->assertJsonPath('bubbles.0.author', 'Priya');
    }

    public function test_the_team_shares_quick_replies(): void
    {
        $user = User::factory()->team()->create();

        // Starter replies come with the migration and show on the page.
        $this->actingAs($user)->get(route('chats.index'))->assertOk()->assertSee('Need access')->assertSee('Hi {name}', false);

        $id = $this->actingAs($user)->postJson(route('chats.quick-replies.store'), ['title' => 'Refund', 'body' => 'Hi {name}, the refund is on its way.'])
            ->assertCreated()->assertJsonPath('reply.title', 'Refund')->json('reply.id');
        $this->actingAs($user)->patchJson(route('chats.quick-replies.update', $id), ['title' => 'Refunded', 'body' => 'Done, {name}!'])->assertOk();
        $this->assertSame(['Refunded', 'Done, {name}!'], array_values(\App\Models\QuickReply::find($id)->only('title', 'body')));

        $this->actingAs($user)->postJson(route('chats.quick-replies.store'), ['title' => '', 'body' => 'x'])->assertUnprocessable();
        $this->actingAs($user)->deleteJson(route('chats.quick-replies.destroy', $id))->assertOk();
        $this->assertNull(\App\Models\QuickReply::find($id));
    }

    public function test_replies_and_quick_replies_can_carry_link_buttons(): void
    {
        Http::fake();
        Mail::fake();
        Webhook::create(['name' => 'TryOn', 'url' => 'https://tryon.test/hook', 'secret' => 's', 'events' => ['ticket.replied']]);
        $ticket = $this->chat();
        $user = User::factory()->team()->create();
        $calendly = ['label' => 'Schedule a call', 'url' => 'https://calendly.com/brix/onboarding'];

        // A quick reply that brings its button along.
        $this->actingAs($user)->postJson(route('chats.quick-replies.store'), ['title' => 'Onboarding call', 'body' => 'Book a call below.', 'buttons' => [$calendly]])
            ->assertCreated()->assertJsonPath('reply.buttons.0.url', $calendly['url']);
        $this->actingAs($user)->postJson(route('chats.quick-replies.store'), ['title' => 'Bad', 'body' => 'x', 'buttons' => [['label' => 'Go', 'url' => 'javascript:alert(1)']]])->assertUnprocessable();

        // The reply keeps it: in the thread, in the webhook to the app, and in the email.
        $this->actingAs($user)->postJson(route('chats.send', $ticket), ['body' => 'Book a call below.', 'buttons' => [$calendly], 'email' => true])
            ->assertOk()->assertJsonPath('bubbles.0.buttons.0.label', 'Schedule a call');
        $this->assertSame([$calendly], OutboundDelivery::where('event', 'ticket.replied')->sole()->payload['message']['buttons']);
        Mail::assertSent(\App\Mail\TicketReply::class, fn ($m) => str_contains($m->render(), 'Schedule a call: https://calendly.com/brix/onboarding'));

        // Notes never carry buttons; at most 3 per reply.
        $this->actingAs($user)->postJson(route('chats.send', $ticket), ['body' => 'n', 'internal' => true, 'buttons' => [$calendly]])->assertJsonPath('bubbles.0.buttons', []);
        $this->actingAs($user)->postJson(route('chats.send', $ticket), ['body' => 'x', 'buttons' => array_fill(0, 4, $calendly)])->assertUnprocessable();
    }

    public function test_an_earlier_chat_with_a_heading_is_split_and_not_waiting(): void
    {
        $ticket = app(TicketIntake::class)->open('chatbot', [
            'message' => "Earlier chat from Brix TryOn Help & Support, started 2026-11-28 10:39 (BRIX AI was answering).\n\nMerchant: Yes\n\nBrix AI: How can I assist you today?",
            'external_ref' => 'tryon-chat-7', 'email' => 'info@debele.shop', 'shop_domain' => '0mtkyg-qq',
        ]);
        $user = User::factory()->team()->create();

        $feed = $this->actingAs($user)->getJson(route('chats.feed', ['ticket' => $ticket->id]));
        $this->assertSame(
            [['note', 'Earlier chat from Brix TryOn Help & Support, started 2026-11-28 10:39 (BRIX AI was answering).'], ['merchant', 'Yes'], ['ai', 'How can I assist you today?']],
            collect($feed->json('thread.bubbles'))->map(fn ($b) => [$b['kind'], $b['body']])->all(),
        );
        $feed->assertJsonPath('chats.0.waiting', false)->assertJsonPath('chats.0.last_from', 'ai')
            ->assertJsonPath('chats.0.preview', 'How can I assist you today?')->assertJsonPath('waiting', 0);

        // A normal two-paragraph message stays one bubble.
        $plain = app(TicketIntake::class)->open('chatbot', ['message' => "Hello there\n\nMy drawer is broken", 'external_ref' => 'x-1']);
        $this->actingAs($user)->getJson(route('chats.feed', ['ticket' => $plain->id]))->assertJsonCount(1, 'thread.bubbles');
    }

    public function test_status_app_and_assignee_can_be_changed(): void
    {
        $ticket = $this->chat();
        $user = User::factory()->team()->create();
        $app = PartnerApp::create(['partner_app_id' => '99', 'name' => 'Cart Ninja: Cart Drawer']);

        $this->actingAs($user)->patchJson(route('chats.update', $ticket), ['partner_app_id' => $app->id, 'assignee_id' => $user->id])->assertOk();
        $this->actingAs($user)->patchJson(route('chats.update', $ticket), ['status' => 'resolved'])->assertOk();

        $ticket->refresh();
        $this->assertSame([$app->id, $user->id, 'resolved'], [$ticket->partner_app_id, $ticket->assignee_id, $ticket->status]);
        $this->assertNotNull($ticket->resolved_at);
        $this->actingAs($user)->getJson(route('chats.feed', ['filter' => 'resolved']))->assertJsonCount(1, 'chats')->assertJsonPath('chats.0.app', 'Cart Ninja: Cart Drawer');

        $this->actingAs($user)->patchJson(route('chats.update', $ticket), ['status' => 'bogus'])->assertUnprocessable();
        $this->get(route('chats.index'))->assertOk(); // still signed in
        auth()->logout();
        $this->getJson(route('chats.feed'))->assertUnauthorized();
    }
}
