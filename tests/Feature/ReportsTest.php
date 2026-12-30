<?php

namespace Tests\Feature;

use App\Models\AppEvent;
use App\Models\AppInstall;
use App\Models\PartnerApp;
use App\Models\Shop;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 12:00:00');
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function fakeAppStore(): void
    {
        Http::fake(fn (Request $request) => Http::response(match (true) {
            str_contains($request->url(), '/partners/') => '<div data-app-card-handle-value="alpha" data-app-card-name-value="Alpha &amp; Co"></div><div data-app-card-handle-value="beta" data-app-card-name-value="Beta"></div>',
            str_contains($request->url(), '/alpha') => '<div><p> Launched </p><p> June 3, 2025 </p></div>',
            default => '<div><p> Launched </p><p> January 8, 2026 </p></div>',
        }));
    }

    private function install(PartnerApp $app, Shop $shop, string $status, string $on, ?string $left = null): void
    {
        AppInstall::create(['partner_app_id' => $app->id, 'shop_id' => $shop->id, 'status' => $status, 'first_installed_at' => $on, 'uninstalled_at' => $left]);
        foreach (array_filter([AppEvent::INSTALLED => $on, AppEvent::UNINSTALLED => $left]) as $type => $at) {
            AppEvent::create(['partner_app_id' => $app->id, 'shop_id' => $shop->id, 'type' => $type, 'occurred_at' => $at, 'dedupe_key' => uniqid('', true)]);
        }
    }

    public function test_only_admins_can_open_it(): void
    {
        $this->get('/reports')->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create(['role' => 'team']))->get('/reports')->assertForbidden();
    }

    private function sale(?PartnerApp $app, Shop $shop, string $on, float $gross, float $net): void
    {
        Transaction::create(['partner_transaction_id' => uniqid('', true), 'partner_app_id' => $app?->id, 'shop_id' => $shop->id, 'type' => 'AppSubscriptionSale', 'occurred_at' => $on, 'gross_amount' => $gross, 'shopify_fee' => $gross - $net, 'net_amount' => $net, 'currency' => 'USD', 'payout_period_start' => substr($on, 0, 10), 'payout_period_end' => substr($on, 0, 10)]);
    }

    public function test_it_reports_revenue_stores_and_apps_without_development_stores(): void
    {
        $this->fakeAppStore();
        $cart = PartnerApp::create(['partner_app_id' => '1', 'name' => 'Cart']);
        $bundles = PartnerApp::create(['partner_app_id' => '2', 'name' => 'Bundles']);
        $shop = fn (string $name, string $kind = 'unknown') => Shop::create(['myshopify_domain' => "{$name}.myshopify.com", 'kind' => $kind]);
        $this->install($cart, $both = $shop('both', 'client'), 'installed', '2026-05-02 10:00:00');
        $this->install($bundles, $both, 'installed', '2026-08-02 10:00:00');
        AppInstall::where('shop_id', $both->id)->update(['plan_status' => 'active', 'plan_test' => false, 'plan_amount' => 29]);
        $this->install($cart, $shop('dev', 'test'), 'installed', '2026-06-20 10:00:00', '2026-06-21 10:00:00');
        $this->install($cart, $shop('gone'), 'uninstalled', '2025-10-01 10:00:00', '2026-03-01 10:00:00');
        $this->install($bundles, $shop('closed'), 'deactivated', '2026-07-01 10:00:00');
        $this->sale($cart, $both, '2026-05-10 10:00:00', 29, 23.20);
        $this->sale($cart, $both, '2026-06-10 10:00:00', -29, -23.20);
        $this->sale($bundles, $both, '2026-12-01 00:00:00', 100, 80.10);
        $this->sale(null, $both, '2026-12-02 10:00:00', 10, 8);
        $this->sale($cart, $both, '2025-12-31 23:59:59', 500, 400);

        $response = $this->actingAs($this->admin())->get('/reports')->assertOk()
            ->assertSee('Alpha & Co')->assertSee('1 launched in this period')->assertSee('$88.10')->assertSee('$110.00 gross')
            ->assertDontSee('Unavailable')->assertDontSee('eviews');

        $this->assertCount(2, $response->viewData('listed'));
        // Not the development, uninstalled or closed stores; and two apps is still one store.
        $this->assertSame(1, $response->viewData('activeStores'));
        $this->assertSame(1, $response->viewData('payingStores'));
        $this->assertSame(
            [['Bundles', 80.1, 1, 1, 2, 0], ['Cart', 0.0, 1, 1, 1, 1]],
            $response->viewData('apps')->map(fn ($a) => [$a->name, $a->period_net, $a->active, $a->paying, $a->period_installs, $a->period_uninstalls])->all(),
        );

        $revenue = $response->viewData('revenueChart');
        $this->assertSame(['Jan 2026', 'Dec 2026'], [$revenue['labels'][0], $revenue['labels'][11]]);
        $this->assertSame(['Cart', 'Bundles', 'Other apps'], array_column($revenue['series'], 'label'));
        $this->assertSame([23.2, -23.2], array_slice($revenue['series'][0]['data'], 4, 2));
        $this->assertSame([80.1, 8.0], [$revenue['series'][1]['data'][11], $revenue['series'][2]['data'][11]]);
        $this->assertSame([0, 0, 0, 0, 1, 0, 1, 1, 0, 0, 0, 0], $response->viewData('installChart')['series'][0]['data']);
        $this->assertSame([0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0], $response->viewData('installChart')['series'][1]['data']);

        $this->assertSame(400.0, $this->get('/reports?year=2025')->assertOk()->viewData('net'));
        $this->assertNull($this->get('/reports?year=1999')->assertOk()->viewData('year'));
    }

    public function test_an_app_store_failure_shows_unavailable_then_the_last_good_figures(): void
    {
        Http::fake(['*' => Http::response('', 503)]);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/reports')->assertOk()->assertSee('Unavailable')->assertSee('Active stores now');
        // Backs off instead of asking Shopify again on every load.
        $this->actingAs($admin)->get('/reports');
        Http::assertSentCount(1);

        Cache::flush();
        Http::swap(new Factory);
        $this->fakeAppStore();
        $this->actingAs($admin)->get('/reports')->assertOk();

        Cache::forget('app-store-listings:fresh');
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('', 503)]);
        $this->assertCount(2, $this->actingAs($admin)->get('/reports')->assertOk()->viewData('listed'));
    }
}
