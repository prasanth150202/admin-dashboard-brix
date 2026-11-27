<?php

namespace Tests\Feature;

use App\Mail\SupportNotification;
use App\Models\OutboundDelivery;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Outbound\Outbound;
use App\Services\Support\TicketIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['support.api_token' => 'app-secret']);
        Mail::fake();
        Http::fake();
    }

    private function chat(array $body)
    {
        return $this->withHeaders(['Authorization' => 'Bearer app-secret'])->postJson('/api/tickets', $body + ['conversation_id' => 'cartninja-chat-1', 'name' => 'Althaf', 'shop_domain' => 'elther']);
    }

    public function test_an_ai_handled_chat_shows_up_without_needing_a_reply_until_handed_over(): void
    {
        Webhook::create(['name' => 'Cart Ninja', 'url' => 'https://cart.test/h', 'secret' => 's', 'events' => ['*']]);
        $user = User::factory()->team()->create(['name' => 'Priya']);

        $id = $this->chat(['message' => 'How do I add upsells?', 'ai_handling' => true])->assertCreated()->json('data.id');
        $this->chat(['message' => 'Go to Upsells → Add product.', 'from' => 'ai'])->assertOk();

        $ticket = Ticket::find($id);
        $this->assertTrue($ticket->ai_active);
        $feed = $this->actingAs($user)->getJson(route('chats.feed', ['ticket' => $id]));
        $feed->assertJsonPath('chats.0.ai', true)->assertJsonPath('chats.0.waiting', false)->assertJsonPath('waiting', 0)->assertJsonPath('chats.0.last_from', 'ai');
        $this->assertSame([['merchant', 'How do I add upsells?'], ['ai', 'Go to Upsells → Add product.']], collect($feed->json('thread.bubbles'))->map(fn ($b) => [$b['kind'], $b['body']])->all());
        $this->actingAs($user)->getJson(route('chats.feed', ['filter' => 'ai']))->assertJsonCount(1, 'chats');
        $this->actingAs($user)->getJson(route('chats.feed', ['filter' => 'waiting']))->assertJsonCount(0, 'chats');

        // The AI's answer is never sent back to the app as a reply.
        $this->assertSame(0, OutboundDelivery::where('event', 'ticket.replied')->count());

        // Handed to a person: now it needs a reply.
        $this->chat(['message' => 'Someone from the team will reply here.', 'from' => 'system', 'ai_handling' => false]);
        $this->chat(['message' => 'It still does not work']);
        $this->assertFalse($ticket->fresh()->ai_active);
        $this->actingAs($user)->getJson(route('chats.feed'))->assertJsonPath('chats.0.waiting', true)->assertJsonPath('waiting', 1);

        // Replying to an AI chat takes it over.
        $id2 = $this->chat(['message' => 'Hi', 'ai_handling' => true, 'conversation_id' => 'cartninja-chat-2'])->json('data.id');
        $this->actingAs($user)->postJson(route('chats.send', $id2), ['body' => 'Hi, Priya here'])->assertOk();
        $this->assertFalse(Ticket::find($id2)->ai_active);
    }

    public function test_the_team_is_emailed_about_every_support_message_grouped_per_conversation(): void
    {
        Setting::put('support.notify_emails', 'support@thebrix.io, priya@thebrix.io');

        $this->chat(['message' => 'How do I add upsells?', 'ai_handling' => true]);
        $this->chat(['message' => 'Go to Upsells → Add product.', 'from' => 'ai']);
        $this->chat(['message' => 'Thanks, and bundles?']);

        // One email waiting for this chat, sent 2 minutes later with everything new.
        $this->assertSame(1, OutboundDelivery::where('target', 'email')->count());
        app(Outbound::class)->sendDue();
        Mail::assertNothingSent();

        $this->travel(3)->minutes();
        app(Outbound::class)->sendDue();
        Mail::assertSent(SupportNotification::class, function (SupportNotification $mail) {
            return $mail->hasTo('support@thebrix.io') && $mail->hasTo('priya@thebrix.io')
                && $mail->messages->pluck('body')->all() === ['How do I add upsells?', 'Go to Upsells → Add product.', 'Thanks, and bundles?']
                && str_contains($mail->envelope()->subject, 'AI chat');
        });
        $this->assertSame('sent', OutboundDelivery::where('target', 'email')->sole()->status);

        // The next email only has what's new; other sources notify too; team replies and AI answers alone don't.
        $this->chat(['message' => 'Hello?']);
        app(TicketIntake::class)->open('form', ['message' => 'Billing question', 'email' => 'a@b.com']);
        app(TicketIntake::class)->addMessage(Ticket::first(), 'On it', User::factory()->create());
        $this->assertSame(3, OutboundDelivery::where('target', 'email')->count());
        $this->travel(3)->minutes();
        app(Outbound::class)->sendDue();
        Mail::assertSent(SupportNotification::class, fn ($m) => $m->messages->pluck('body')->all() === ['Hello?', 'On it']);
        Mail::assertSent(SupportNotification::class, fn ($m) => $m->messages->pluck('body')->all() === ['Billing question']);

        // No one on the list: nothing is queued.
        Setting::put('support.notify_emails', '');
        $this->chat(['message' => 'More']);
        $this->assertSame(3, OutboundDelivery::where('target', 'email')->count());
    }

    public function test_settings_save_and_test_the_notification_list(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->put(route('settings.notifications.save'), ['emails' => 'Support@TheBrix.io; priya@thebrix.io'])->assertRedirect();
        $this->assertSame(['support@thebrix.io', 'priya@thebrix.io'], Setting::notifyEmails());
        $this->actingAs($admin)->put(route('settings.notifications.save'), ['emails' => 'nope'])->assertSessionHasErrors('emails');
        $this->assertSame(['support@thebrix.io', 'priya@thebrix.io'], Setting::notifyEmails());

        $this->actingAs($admin)->post(route('settings.notifications.test'))->assertSessionHas('status');
        $this->actingAs($admin)->get(route('settings'))->assertOk()->assertSee('Support notifications')->assertSee('priya@thebrix.io');
        $this->actingAs(User::factory()->team()->create())->put(route('settings.notifications.save'), ['emails' => 'x@y.com'])->assertForbidden();
    }
}
