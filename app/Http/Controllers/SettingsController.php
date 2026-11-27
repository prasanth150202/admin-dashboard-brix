<?php

namespace App\Http\Controllers;

use App\Models\ApiKey;
use App\Models\OutboundDelivery;
use App\Models\PartnerApp;
use App\Models\SyncRun;
use App\Models\Webhook;
use App\Services\Outbound\BrevoClient;
use App\Services\Outbound\Outbound;
use App\Services\Partner\PartnerApiException;
use App\Services\Partner\PartnerClient;
use App\Services\Partner\ShopRollup;
use App\Services\Partner\SyncRunner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SettingsController extends Controller
{
    public function index(BrevoClient $brevo)
    {
        return view('settings.index', [
            'apps' => PartnerApp::withCount('installs')->orderBy('name')->get(),
            'runs' => SyncRun::latest('started_at')->limit(15)->get(),
            'configured' => PartnerClient::fromConfig()->isConfigured(),
            'orgId' => config('partner.org_id'),
            'apiVersion' => config('partner.api_version'),
            'schedule' => config('partner.payout_schedule'),
            'backfillFrom' => config('partner.backfill_from'),
            'apiKeys' => ApiKey::with(['creator', 'app'])->latest('id')->get(),
            'notifyEmails' => \App\Models\Setting::get('support.notify_emails', ''),
            'webhooks' => Webhook::withCount(['deliveries as failed_count' => fn ($q) => $q->where('status', 'failed')])->orderBy('name')->get(),
            'events' => Outbound::EVENTS,
            'deliveries' => OutboundDelivery::with('webhook')->latest('id')->limit(25)->get(),
            'brevoConfigured' => $brevo->isConfigured(),
            'brevoListId' => config('services.brevo.list_id'),
            'brevoLists' => $this->brevoLists($brevo),
        ]);
    }

    /** Brevo's list names for the dropdowns; empty (type the ID instead) if Brevo can't be reached. */
    private function brevoLists(BrevoClient $brevo): array
    {
        if (! $brevo->isConfigured()) {
            return [];
        }

        try {
            return Cache::remember('brevo.lists.'.md5((string) config('services.brevo.key')), 300, fn () => $brevo->lists());
        } catch (Throwable) {
            return [];
        }
    }

    /** The plain key is flashed once for display; only its hash is stored. */
    public function storeApiKey(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'partner_app_id' => ['nullable', 'integer', 'exists:partner_apps,id'],
        ]);

        [$key, $token] = ApiKey::generate($data['name'], $request->user(), $data['partner_app_id'] ?? null);

        return redirect()->to(route('settings').'#api-keys')
            ->with('new_api_key', ['name' => $key->name, 'token' => $token]);
    }

    /** Which app a key belongs to: its chats and installs get that app. */
    public function updateApiKey(Request $request, ApiKey $key)
    {
        $data = $request->validate(['partner_app_id' => ['nullable', 'integer', 'exists:partner_apps,id']]);
        $key->update(['partner_app_id' => $data['partner_app_id'] ?? null]);

        return redirect()->to(route('settings').'#api-keys')->with('status', $key->app
            ? "“{$key->name}” now belongs to {$key->app->name}. Its chats and installs get that app."
            : "“{$key->name}” isn't tied to an app any more.");
    }

    public function destroyApiKey(ApiKey $key)
    {
        $key->delete();

        return redirect()->to(route('settings').'#api-keys')->with('status', "Revoked the “{$key->name}” key. Anything using it is now locked out.");
    }

    /** Adds an app by its Partner app ID, confirming it exists in the org first. */
    public function storeApp(Request $request, PartnerClient $client)
    {
        $data = $request->validate([
            'partner_app_id' => ['required', 'string', 'max:64'],
        ]);

        // Accept "1234", "gid://partners/App/1234" or a Partner Dashboard URL.
        preg_match('/(\d{3,})\D*$/', $data['partner_app_id'], $m);
        $id = $m[1] ?? null;

        if ($id === null) {
            return back()->withErrors(['partner_app_id' => 'That doesn’t look like a Partner app ID.'])->withInput();
        }

        try {
            $app = $client->query('query($id: ID!) { app(id: $id) { id name apiKey } }', ['id' => "gid://partners/App/{$id}"])['app'] ?? null;
        } catch (PartnerApiException $e) {
            return back()->withErrors(['partner_app_id' => $e->getMessage()])->withInput();
        }

        if ($app === null) {
            return back()->withErrors(['partner_app_id' => "No app {$id} in this Partner organization."])->withInput();
        }

        PartnerApp::updateOrCreate(['partner_app_id' => $id], ['name' => $app['name'], 'api_key' => $app['apiKey'] ?? null]);

        return back()->with('status', "Added {$app['name']}. Run a sync to pull its data.");
    }

    /** Renames an app here only (not in Shopify), e.g. to the short name the app's chat sends. */
    public function renameApp(Request $request, PartnerApp $app)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190', function ($attribute, $value, $fail) use ($app) {
                if (PartnerApp::whereKeyNot($app->id)->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($value))])->exists()) {
                    $fail('Another app already has this name.');
                }
            }],
        ]);

        $old = $app->name;
        $app->update(['name' => trim($data['name'])]);

        return back()->with('status', "Renamed “{$old}” to “{$app->name}”.");
    }

    public function destroyApp(PartnerApp $app, ShopRollup $rollup)
    {
        $shopIds = $app->installs()->pluck('shop_id')->all();
        $app->delete();
        $rollup->rebuild($shopIds);

        return back()->with('status', "Removed {$app->name} and its synced data.");
    }

    public function test(PartnerClient $client)
    {
        try {
            $client->query('{ transactions(first: 1) { edges { node { id } } } }');
        } catch (PartnerApiException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Connected — the token can read transactions.');
    }

    public function sync(Request $request, SyncRunner $runner)
    {
        // A first full backfill can take minutes; on most hosts it's
        // better run once over SSH with `php artisan partner:sync --full`.
        set_time_limit(0);

        $run = $runner->run($request->boolean('full'), 'manual');

        return $run->status === 'ok'
            ? back()->with('status', "Sync finished: {$run->events_fetched} events, {$run->transactions_fetched} transactions. {$run->message}")
            : back()->with('error', "Sync finished with errors: {$run->message}");
    }
}
