<?php

namespace App\Services\Outbound;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The few Brevo (v3) calls the dashboard needs: create-or-update a contact,
 * keep it on the right lists, and make sure our custom attributes exist.
 */
class BrevoClient
{
    private const BASE = 'https://api.brevo.com/v3';

    /** Custom contact attributes this dashboard fills (FIRSTNAME, LASTNAME and SMS are built in). */
    public const ATTRIBUTES = [
        'STORE_NAME' => 'text',
        'SHOP_DOMAIN' => 'text',
        'PHONE' => 'text',
        'COUNTRY' => 'text',
        'SHOPIFY_PLAN' => 'text',
        'CONTACT_EMAIL' => 'text',
        'APPS_INSTALLED' => 'text',
        'APPS_PAYING' => 'text',
        'LAST_APP_EVENT' => 'text',
    ];

    public function __construct(private readonly ?string $key) {}

    public static function fromConfig(): self
    {
        return new self(config('services.brevo.key'));
    }

    public function isConfigured(): bool
    {
        return (string) $this->key !== '';
    }

    /** @return array<string, mixed> the account, which proves the key works */
    public function account(): array
    {
        return $this->ok($this->http()->get('/account'))->json();
    }

    /** @return array<int, string> list ID => name */
    public function lists(): array
    {
        $lists = $this->ok($this->http()->get('/contacts/lists', ['limit' => 50, 'offset' => 0]))->json('lists') ?? [];

        return collect($lists)->mapWithKeys(fn ($l) => [(int) $l['id'] => $l['name']])->sort()->all();
    }

    /** Creates any of our attributes the account doesn't have yet. @return list<string> the ones created */
    public function ensureAttributes(): array
    {
        $existing = collect($this->ok($this->http()->get('/contacts/attributes'))->json('attributes') ?? [])
            ->pluck('name')->map(fn ($n) => strtoupper($n))->all();
        $created = [];

        foreach (self::ATTRIBUTES as $name => $type) {
            if (! in_array($name, $existing, true)) {
                $this->ok($this->http()->post("/contacts/attributes/normal/{$name}", ['type' => $type]));
                $created[] = $name;
            }
        }

        return $created;
    }

    /**
     * @param  array{email: string, attributes: array<string, mixed>, listIds: list<int>, unlinkListIds: list<int>}  $contact
     * @return int the HTTP status of the create-or-update call
     */
    public function upsert(array $contact): int
    {
        Cache::rememberForever('brevo.attributes.'.md5($this->key.json_encode(self::ATTRIBUTES)), function () {
            $this->ensureAttributes();

            return true;
        });

        $body = array_filter([
            'email' => $contact['email'],
            'attributes' => $contact['attributes'],
            'listIds' => $contact['listIds'],
            'updateEnabled' => true,
        ], fn ($v) => $v !== []);

        $response = $this->http()->post('/contacts', $body);

        // Brevo rejects a phone it can't parse, or one already on another contact. Keep the contact anyway.
        if ($response->status() === 400 && isset($body['attributes']['SMS']) && preg_match('/sms|phone/i', $response->body())) {
            unset($body['attributes']['SMS']);
            $response = $this->http()->post('/contacts', $body);
        }

        $this->ok($response);

        if ($contact['unlinkListIds'] !== []) {
            // A 400 here only means the contact wasn't on those lists.
            $unlink = $this->http()->put('/contacts/'.rawurlencode($contact['email']).'?identifierType=email_id', ['unlinkListIds' => $contact['unlinkListIds']]);
            if ($unlink->status() !== 400) {
                $this->ok($unlink);
            }
        }

        return $response->status();
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(self::BASE)
            ->withHeaders(['api-key' => (string) $this->key])
            ->acceptJson()
            ->asJson()
            ->timeout(15);
    }

    private function ok(Response $response): Response
    {
        if ($response->failed()) {
            $message = $response->json('message') ?? mb_strimwidth($response->body(), 0, 300);

            throw new DeliveryException("Brevo {$response->status()}: {$message}", $response->status(), permanent: $response->status() === 401);
        }

        return $response;
    }
}
