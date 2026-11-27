<?php

namespace App\Http\Controllers;

use App\Models\OutboundDelivery;
use App\Models\PartnerApp;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\Webhook;
use App\Services\Outbound\BrevoClient;
use App\Services\Outbound\DeliveryException;
use App\Services\Outbound\Outbound;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Settings → Webhooks and Brevo. Admins only (see routes). */
class IntegrationsController extends Controller
{
    public function storeWebhook(Request $request)
    {
        $data = $this->validateWebhook($request);

        $hook = Webhook::create($data + ['secret' => Webhook::newSecret(), 'is_active' => true, 'created_by' => $request->user()->id]);

        return $this->back('webhooks')->with('status', "Added the “{$hook->name}” webhook. Use Send test to check it.");
    }

    public function updateWebhook(Request $request, Webhook $webhook)
    {
        if ($request->has('is_active') && ! $request->has('url')) {
            $webhook->update(['is_active' => $request->boolean('is_active')]);

            return $this->back('webhooks')->with('status', $webhook->is_active ? "Turned “{$webhook->name}” on." : "Paused “{$webhook->name}”. Nothing is sent to it until you turn it back on.");
        }

        $webhook->update($this->validateWebhook($request));

        return $this->back('webhooks')->with('status', "Saved “{$webhook->name}”.");
    }

    public function destroyWebhook(Webhook $webhook)
    {
        $webhook->delete();

        return $this->back('webhooks')->with('status', "Deleted the “{$webhook->name}” webhook.");
    }

    public function rotateSecret(Webhook $webhook)
    {
        $webhook->update(['secret' => Webhook::newSecret()]);

        return $this->back('webhooks')->with('status', "New signing secret for “{$webhook->name}”. Update it wherever the old one was used.");
    }

    public function testWebhook(Webhook $webhook, Outbound $outbound)
    {
        $delivery = $outbound->ping($webhook);

        return $delivery->status === 'sent'
            ? $this->back('webhooks')->with('status', "Test sent to “{$webhook->name}”: HTTP {$delivery->response_code}.")
            : $this->back('webhooks')->with('error', "Test to “{$webhook->name}” failed: {$delivery->error}");
    }

    public function retryDelivery(OutboundDelivery $delivery, Outbound $outbound)
    {
        $delivery = $outbound->retry($delivery);

        return $delivery->status === 'sent'
            ? $this->back('deliveries')->with('status', "Sent {$delivery->event} to {$delivery->targetLabel()}.")
            : $this->back('deliveries')->with('error', "Still failing: {$delivery->error}");
    }

    /** Who is emailed about new support messages (every source, chats the AI is answering included). */
    public function saveNotifications(Request $request)
    {
        $data = $request->validate(['emails' => ['nullable', 'string', 'max:2000']]);
        $bad = collect(preg_split('/[\s,;]+/', (string) ($data['emails'] ?? '')))->filter()->reject(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
        if ($bad->isNotEmpty()) {
            return $this->back('notifications')->withErrors(['emails' => 'Not an email address: '.$bad->implode(', ')])->withInput();
        }

        Setting::put('support.notify_emails', implode(', ', collect(preg_split('/[\s,;]+/', (string) ($data['emails'] ?? '')))->filter()->map(fn ($e) => strtolower($e))->unique()->all()));
        $to = Setting::notifyEmails();

        return $this->back('notifications')->with('status', $to ? 'Support notifications go to '.implode(', ', $to).'.' : 'Support notifications are off.');
    }

    public function testNotification()
    {
        $to = Setting::notifyEmails();
        if (! $to) {
            return $this->back('notifications')->with('error', 'Add at least one email address first.');
        }

        try {
            \Illuminate\Support\Facades\Mail::raw("This is a test from the Brix Partner Dashboard.\n\nYou'll get an email like this for new support messages: chats (including ones the AI is answering), emails, the support form and team tickets. Messages are grouped per conversation, about 2 minutes apart.", function ($m) use ($to) {
                $m->to($to)->subject('Test: Brix support notifications');
            });
        } catch (\Throwable $e) {
            return $this->back('notifications')->with('error', 'The email didn’t send: '.$e->getMessage());
        }

        return $this->back('notifications')->with('status', 'Test email sent to '.implode(', ', $to).'.');
    }

    /** Saves which Brevo list each app's stores are kept on. */
    public function saveBrevo(Request $request)
    {
        $data = $request->validate([
            'lists' => ['array'],
            'lists.*' => ['nullable', 'integer', 'min:1'],
        ]);

        foreach (PartnerApp::all() as $app) {
            $app->update(['brevo_list_id' => $data['lists'][$app->id] ?? null]);
        }

        return $this->back('brevo')->with('status', 'Saved the Brevo lists. Stores join them on their next install or update.');
    }

    /** Checks the key and creates the contact attributes the dashboard fills. */
    public function testBrevo(BrevoClient $brevo)
    {
        if (! $brevo->isConfigured()) {
            return $this->back('brevo')->with('error', 'Add BREVO_API_KEY to .env on the server first.');
        }

        try {
            $account = $brevo->account();
            $created = $brevo->ensureAttributes();
        } catch (DeliveryException $e) {
            return $this->back('brevo')->with('error', $e->getMessage());
        }

        $who = $account['companyName'] ?? $account['email'] ?? 'your account';

        return $this->back('brevo')->with('status', "Connected to Brevo ({$who}).".($created ? ' Added contact attributes: '.implode(', ', $created).'.' : ' Contact attributes are in place.'));
    }

    /** Sends every store that has an email to Brevo, e.g. after first setting it up. */
    public function pushAllToBrevo(Outbound $outbound)
    {
        $count = 0;
        Shop::where(fn ($q) => $q->whereNotNull('email')->orWhereNotNull('contact_email'))
            ->each(function (Shop $shop) use ($outbound, &$count) {
                $count += $outbound->syncContact($shop) ? 1 : 0;
            });

        return $this->back('brevo')->with('status', $count ? "Sending {$count} stores to Brevo. They go out over the next few minutes." : 'No stores with an email yet, or Brevo isn’t set up.');
    }

    private function validateWebhook(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'url' => ['required', 'url:http,https', 'max:2000'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => [Rule::in(['*', ...array_keys(Outbound::EVENTS)])],
        ], ['events.required' => 'Pick at least one event.']);

        if (in_array('*', $data['events'], true)) {
            $data['events'] = ['*'];
        }

        return $data;
    }

    private function back(string $anchor)
    {
        return redirect()->to(route('settings').'#'.$anchor);
    }
}
