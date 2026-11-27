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
