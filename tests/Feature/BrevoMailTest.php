<?php

namespace Tests\Feature;

use App\Mail\SupportNotification;
use App\Mail\TicketReply;
use App\Models\User;
use App\Services\Support\TicketIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** MAIL_MAILER=brevo: dashboard mail goes through Brevo's API with BREVO_API_KEY. */
class BrevoMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_mail_goes_through_the_brevo_api(): void
    {
        config(['mail.default' => 'brevo', 'services.brevo.key' => 'xkeysib-test', 'mail.from.address' => 'support@thebrix.io', 'mail.from.name' => 'Brix Support']);
        $fail = false;
        Http::fake(['api.brevo.com/*' => function () use (&$fail) {
            return $fail ? Http::response(['message' => 'Sender is not valid'], 400) : Http::response(['messageId' => '<abc@smtp-relay.mailin.fr>'], 201);
        }]);
        $intake = app(TicketIntake::class);
        $ticket = $intake->open('form', ['message' => 'Billing question', 'email' => 'a@b.com', 'name' => 'Asha']);

        Mail::to(['priya@thebrix.io'])->send(new SupportNotification($ticket, $ticket->messages));
        Http::assertSent(fn ($r) => $r->url() === 'https://api.brevo.com/v3/smtp/email'
            && $r->header('api-key')[0] === 'xkeysib-test'
            && $r['sender'] === ['email' => 'support@thebrix.io', 'name' => 'Brix Support']
            && $r['to'] === [['email' => 'priya@thebrix.io']]
            && str_contains($r['subject'], 'Ticket:')
            && str_contains($r['textContent'], 'Billing question'));

        // A reply to the merchant keeps its threading headers.
        $reply = $intake->addMessage($ticket, 'Sorted', User::factory()->create());
        $reply->forceFill(['email_message_id' => 'ticket-1-2-x@thebrix.io'])->save();
        Mail::to('a@b.com')->send(new TicketReply($reply));
        Http::assertSent(fn ($r) => ($r['to'][0]['email'] ?? null) === 'a@b.com' && str_contains($r['headers']['Message-Id'] ?? '', 'ticket-1-2-x@thebrix.io'));

        $fail = true;
        $this->expectExceptionMessage('Brevo 400: Sender is not valid');
        Mail::to('priya@thebrix.io')->send(new SupportNotification($ticket, $ticket->messages));
    }
}
