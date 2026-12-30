<?php

namespace Tests\Feature;

use App\Models\AppEvent;
use App\Models\AppInstall;
use App\Models\PartnerApp;
use App\Models\Shop;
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

    private function review(int $id, string $date, int $stars = 5, ?string $reply = null): string
    {
        return "<div data-merchant-review=\"\" data-review-content-id=\"{$id}\"><div><div><div aria-label=\"{$stars} out of 5 stars\"></div><div> {$date} </div></div><p>Good on May 1, 2020</p></div>"
            .($reply ? "<div>Dev replied {$reply}</div>" : '').'</div>';
    }

    private function listing(string $launched, ?int $count): string
    {
        $rating = $count ? ',"aggregateRating":{"ratingValue":4.5,"ratingCount":'.$count.'}' : '';

        return '<script type="application/ld+json">{"@type":"SoftwareApplication"'.$rating."}</script><div><p> Launched </p><p> {$launched} </p></div>";
    }

    private function fakeAppStore(): void
    {
        Http::fake(fn (Request $request) => Http::response(match (true) {
            str_contains($request->url(), '/partners/') => '<div data-app-card-handle-value="alpha" data-app-card-name-value="Alpha &amp; Co"></div><div data-app-card-handle-value="beta" data-app-card-name-value="Beta"></div>',
            // Review 2 repeats (the list shifted between requests); review 3 predates the period.
            str_contains($request->url(), '/alpha/reviews') => str_contains($request->url(), 'page=2')
                ? $this->review(2, 'November 1, 2026', 3).$this->review(3, 'December 31, 2025', 1)
                : $this->review(1, 'November 2, 2026', 5, 'December 9, 2026').$this->review(2, 'November 1, 2026', 3).'<a rel="next" href="#">2</a>',
            str_contains($request->url(), '/beta/reviews') => '<p>No reviews</p>',
            str_contains($request->url(), '/alpha') => $this->listing('June 3, 2025', 3),
            default => $this->listing('January 8, 2026', null),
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

    public function test_it_reports_apps_reviews_and_stores_for_the_last_twelve_months(): void
    {
        $this->fakeAppStore();
        $cart = PartnerApp::create(['partner_app_id' => '1', 'name' => 'Cart']);
        $bundles = PartnerApp::create(['partner_app_id' => '2', 'name' => 'Bundles']);
        $shop = fn (string $name, string $kind = 'unknown') => Shop::create(['myshopify_domain' => "{$name}.myshopify.com", 'kind' => $kind]);
        $this->install($cart, $both = $shop('both'), 'installed', '2026-05-02 10:00:00');
        $this->install($bundles, $both, 'installed', '2026-08-02 10:00:00');
        $this->install($cart, $shop('dev', 'test'), 'installed', '2025-11-20 10:00:00');
        $this->install($cart, $shop('gone'), 'uninstalled', '2025-10-01 10:00:00', '2026-03-01 10:00:00');
        $this->install($bundles, $shop('closed'), 'deactivated', '2026-07-01 10:00:00');

        $response = $this->actingAs($this->admin())->get('/reports')->assertOk()
            ->assertSee('Alpha & Co')->assertSee('1 launched in this period')->assertSee('4.0 / 5')->assertDontSee('Unavailable');

        $this->assertCount(2, $response->viewData('listed'));
        $this->assertCount(2, $response->viewData('reviews'));
        $this->assertSame(3, $response->viewData('totalReviews'));
        $this->assertFalse($response->viewData('reviewsMismatch'));

        // Uninstalled and closed stores are not active, and two apps is still one store.
        $this->assertSame(2, $response->viewData('activeStores'));
        $this->assertSame(1, $response->viewData('devStores'));
        $this->assertSame(
            [['Cart', 2, 1, 1, 1], ['Bundles', 1, 0, 2, 0]],
            $response->viewData('apps')->map(fn ($a) => [$a->name, $a->active, $a->dev, $a->period_installs, $a->period_uninstalls])->all(),
        );

        $reviews = $response->viewData('reviewChart');
        $this->assertSame(['Jan 2026', 'Dec 2026'], [$reviews['labels'][0], $reviews['labels'][11]]);
        // By review date (November), not the December reply.
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 2, 0], $reviews['series'][0]['data']);
        $this->assertSame([0, 0, 0, 0, 1, 0, 1, 1, 0, 0, 0, 0], $response->viewData('installChart')['series'][0]['data']);
        $this->assertSame([0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0], $response->viewData('installChart')['series'][1]['data']);
    }

    public function test_a_calendar_year_can_be_chosen(): void
    {
        $this->fakeAppStore();
        $admin = $this->admin();

        $this->assertCount(1, $this->actingAs($admin)->get('/reports?year=2025')->assertOk()->viewData('reviews'));
        $this->assertNull($this->actingAs($admin)->get('/reports?year=1999')->assertOk()->viewData('year'));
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
