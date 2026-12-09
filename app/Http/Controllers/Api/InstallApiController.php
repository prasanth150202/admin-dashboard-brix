<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppInstall;
use App\Models\Shop;
use App\Services\Automation\Automations;
use App\Services\Outbound\ModelEvents;
use App\Services\Outbound\Outbound;
use App\Services\Outbound\Payloads;
use App\Services\Support\TicketIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Each app reports the merchant's details on install, since the Partner API
 * has none. Accepts the Admin API `shop` query result as-is (camelCase) or
 * the snake_case names below.
 */
class InstallApiController extends Controller
{
    public function store(Request $request, TicketIntake $intake, Outbound $outbound): JsonResponse
    {
        $in = $request->all();
        $plan = $in['shopify_plan'] ?? $in['plan'] ?? null;

        $data = validator([
            'app' => $in['app'] ?? null,
            'shop_domain' => $in['shop_domain'] ?? $in['myshopifyDomain'] ?? null,
            'name' => $in['name'] ?? $in['shop_name'] ?? null,
            'owner_name' => $in['owner_name'] ?? $in['shopOwnerName'] ?? null,
            'email' => $in['email'] ?? null,
            'contact_email' => $in['contact_email'] ?? $in['contactEmail'] ?? null,
            'phone' => $in['phone'] ?? data_get($in, 'billingAddress.phone'),
            'country' => $in['country'] ?? data_get($in, 'billingAddress.countryCodeV2') ?? data_get($in, 'billingAddress.countryCode'),
            'shopify_plan' => is_array($plan) ? ($plan['displayName'] ?? null) : $plan,
        ], [
            'app' => ['nullable', 'string', 'max:190'],
            'shop_domain' => ['required', 'string', 'max:190'],
            'name' => ['nullable', 'string', 'max:190'],
            'owner_name' => ['nullable', 'string', 'max:190'],
            'email' => ['nullable', 'email', 'max:190'],
            'contact_email' => ['nullable', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40'],
            'country' => ['nullable', 'string', 'alpha', 'size:2'],
            'shopify_plan' => ['nullable', 'string', 'max:120'],
        ])->validate();

        $domain = TicketIntake::normalizeDomain($data['shop_domain'])
            ?? throw ValidationException::withMessages(['shop_domain' => 'That isn’t a store domain.']);
        $app = $intake->resolveApp($data['app'] ?? null)
            ?? $request->attributes->get('api_key')?->app
            ?? throw ValidationException::withMessages(['app' => 'No app with this name or ID. Add it in Settings first, or pick the app on this API key.']);

        $shop = Shop::firstOrNew(['myshopify_domain' => $domain]);
        $shop->fill(array_filter([
            'name' => $data['name'] ?? null,
            'owner_name' => $data['owner_name'] ?? null,
            'email' => TicketIntake::normalizeEmail($data['email'] ?? null),
            'contact_email' => TicketIntake::normalizeEmail($data['contact_email'] ?? null),
            'phone' => isset($data['phone']) ? trim($data['phone']) : null,
            'country' => isset($data['country']) ? strtoupper($data['country']) : null,
            'shopify_plan' => $data['shopify_plan'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''));
        $shop->contact_updated_at = now();
        $shop->first_seen_at ??= now();
        $created = ! $shop->exists;
        $shop->save();

        // Apps call this on every OAuth, which includes re-logins. Only a real
        // (re)install sends app.installed; the rest just refresh the contact.
        $installedAlready = AppInstall::where(['shop_id' => $shop->id, 'partner_app_id' => $app->id])->value('status') === AppInstall::STATUS_INSTALLED;
        $isNew = ! $installedAlready && Cache::add(ModelEvents::installKey($shop->id, $app->id), true, now()->addDay());

        if ($isNew) {
            $outbound->emit('app.installed', ['app' => Payloads::app($app), 'store' => Payloads::store($shop)], $shop);
            // Queue the emails of any automation that is switched on (none are by default).
            try {
                app(Automations::class)->enroll('app.installed', $shop, $app);
            } catch (\Throwable $e) {
                report($e);   // never let an email problem fail the install report
            }
        } else {
            $outbound->syncContact($shop, 'contact.updated', $app->id);
        }

        return response()->json([
            'data' => ['store' => Payloads::store($shop), 'app' => Payloads::app($app)],
            'created' => $created,
            'install_event_sent' => $isNew,
        ], $created ? 201 : 200);
    }
}
