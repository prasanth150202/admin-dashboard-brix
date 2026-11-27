<?php

namespace App\Services\Outbound;

use App\Models\AppInstall;
use App\Models\PartnerApp;
use App\Models\Shop;

/**
 * Builds a store's Brevo contact from its current state: who to email,
 * which apps it has and pays for, and which per-app lists it belongs on.
 * Built when sending, so a retry always carries the latest details.
 */
class BrevoContact
{
    private const LAST_EVENT = [
        'app.installed' => 'Installed',
        'app.uninstalled' => 'Uninstalled',
        'app.subscribed' => 'Started paid plan on',
        'app.subscription_cancelled' => 'Cancelled plan on',
    ];

    /** @return array{email: string, attributes: array<string, mixed>, listIds: list<int>, unlinkListIds: list<int>}|null */
    public static function build(Shop $shop, string $event, ?int $appId): ?array
    {
        $email = $shop->email ?: $shop->contact_email;
        if (! $email) {
            return null;
        }

        $apps = PartnerApp::orderBy('name')->get()->keyBy('id');
        $installs = AppInstall::where('shop_id', $shop->id)->get();

        $installed = $installs->where('status', AppInstall::STATUS_INSTALLED)->pluck('partner_app_id')->all();
        $paying = $installs->where('status', AppInstall::STATUS_INSTALLED)->where('plan_status', 'active')
            ->filter(fn ($i) => ! $i->plan_test)->pluck('partner_app_id')->all();

        // The event may arrive before the hourly sync has rebuilt the installs, so apply it on top.
        if ($appId) {
            match ($event) {
                'app.installed' => $installed[] = $appId,
                'app.uninstalled' => [$installed, $paying] = [array_diff($installed, [$appId]), array_diff($paying, [$appId])],
                'app.subscribed' => $paying[] = $appId,
                'app.subscription_cancelled' => $paying = array_diff($paying, [$appId]),
                default => null,
            };
        }
        $installed = array_values(array_unique($installed));
        $paying = array_values(array_intersect(array_unique($paying), $installed));

        $names = fn (array $ids) => $apps->only($ids)->pluck('name')->sort()->implode(', ');
        [$first, $last] = array_pad(preg_split('/\s+/', trim((string) $shop->owner_name), 2), 2, null);

        $attributes = array_filter([
            'FIRSTNAME' => $first ?: null,
            'LASTNAME' => $last ?: null,
            'SMS' => Phone::e164($shop->phone, $shop->country),
            'STORE_NAME' => $shop->name,
            'SHOP_DOMAIN' => $shop->myshopify_domain,
            'PHONE' => $shop->phone,
            'COUNTRY' => $shop->country,
            'SHOPIFY_PLAN' => $shop->shopify_plan,
            'CONTACT_EMAIL' => $shop->contact_email,
            'LAST_APP_EVENT' => isset(self::LAST_EVENT[$event], $apps[$appId]) ? self::LAST_EVENT[$event].' '.$apps[$appId]->name : null,
        ], fn ($v) => $v !== null && $v !== '') + [
            // Always sent, so uninstalling the last app clears them.
            'APPS_INSTALLED' => $names($installed),
            'APPS_PAYING' => $names($paying),
        ];

        $listFor = fn (array $ids) => $apps->only($ids)->pluck('brevo_list_id')->filter()->map(fn ($id) => (int) $id);
        $general = config('services.brevo.list_id') ? [(int) config('services.brevo.list_id')] : [];
        $keep = $listFor($installed)->merge($general)->unique()->values()->all();

        return [
            'email' => strtolower($email),
            'attributes' => $attributes,
            'listIds' => $keep,
            'unlinkListIds' => $listFor(array_diff($apps->keys()->all(), $installed))->diff($keep)->unique()->values()->all(),
        ];
    }
}
