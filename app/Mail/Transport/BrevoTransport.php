<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\MessageConverter;

/**
 * Sends mail through Brevo's transactional email API with BREVO_API_KEY,
 * so no SMTP password is needed. Used when MAIL_MAILER=brevo. The sender
 * (MAIL_FROM_ADDRESS) must be a verified sender or domain in Brevo.
 */
class BrevoTransport extends AbstractTransport
{
    /** Headers kept so merchant replies thread back to their ticket. */
    private const KEEP_HEADERS = ['Message-ID' => 'Message-Id', 'In-Reply-To' => 'In-Reply-To', 'References' => 'References'];

    public function __construct(private readonly string $key)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if ($this->key === '') {
            throw new TransportException('Brevo mail needs BREVO_API_KEY in .env.');
        }

        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $addr = fn (Address $a) => array_filter(['email' => $a->getAddress(), 'name' => $a->getName() ?: null]);
        $body = fn ($b) => is_resource($b) ? stream_get_contents($b) : $b;

        $headers = [];
        foreach (self::KEEP_HEADERS as $name => $as) {
            if ($email->getHeaders()->has($name)) {
                $headers[$as] = $email->getHeaders()->get($name)->getBodyAsString();
            }
        }

        $from = $email->getFrom()[0] ?? throw new TransportException('Brevo mail needs a sender (MAIL_FROM_ADDRESS).');
        $payload = array_filter([
            'sender' => $addr($from),
            'to' => array_map($addr, $email->getTo()),
            'cc' => array_map($addr, $email->getCc()) ?: null,
            'bcc' => array_map($addr, $email->getBcc()) ?: null,
            'replyTo' => ($r = $email->getReplyTo()[0] ?? null) ? $addr($r) : null,
            'subject' => $email->getSubject() ?: '(no subject)',
            'textContent' => $body($email->getTextBody()),
            'htmlContent' => $body($email->getHtmlBody()),
            'headers' => $headers ?: null,
        ], fn ($v) => $v !== null && $v !== '');

        $response = Http::withHeaders(['api-key' => $this->key])->acceptJson()->asJson()->timeout(15)
            ->post('https://api.brevo.com/v3/smtp/email', $payload);

        if ($response->failed()) {
            throw new TransportException('Brevo '.$response->status().': '.($response->json('message') ?? mb_strimwidth($response->body(), 0, 300)));
        }
    }

    public function __toString(): string
    {
        return 'brevo';
    }
}
