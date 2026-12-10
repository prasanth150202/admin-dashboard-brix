<?php

namespace Tests\Feature;

use App\Models\AppInstall;
use App\Models\AutomationRun;
use App\Models\EmailAutomation;
use App\Models\PartnerApp;
use App\Models\Shop;
use App\Services\Automation\Automations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Welcome emails for installs found by the sync, and waiting for the store's email address. */
class AutomationEnrollTest extends TestCase
{
    use RefreshDatabase;

    private PartnerApp $partnerApp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['automations.mailer' => 'array', 'automations.from_address' => 'hello@thebrix.io']);
        $this->partnerApp = PartnerApp::create(['partner_app_id' => '2', 'name' => 'Brix-TryOn']);
        // The migration's TryOn automation, switched on and tied to this app.
        EmailAutomation::where('name', 'Welcome email on install - Brix TryOn')->update(['is_active' => true, 'partner_app_id' => $this->partnerApp->id]);
    }

    private function install(string $domain, $when, array $shop = []): Shop
    {
        $shop = Shop::create(['myshopify_domain' => $domain, 'name' => $domain] + $shop);
        AppInstall::create(['partner_app_id' => $this->partnerApp->id, 'shop_id' => $shop->id, 'status' => 'installed', 'last_installed_at' => $when]);

        return $shop;
    }

    public function test_only_fresh_installs_are_queued_and_only_once(): void
    {
        $this->install('new.myshopify.com', now()->subHour());
        $this->install('old.myshopify.com', now()->subDays(3));

        $this->assertSame(1, app(Automations::class)->enrollRecentInstalls());
        $this->assertSame(0, app(Automations::class)->enrollRecentInstalls());
        $this->assertSame(1, AutomationRun::count());
    }

    public function test_a_store_without_an_email_waits_then_sends_once_it_has_one(): void
    {
        $shop = $this->install('new.myshopify.com', now());
        app(Automations::class)->enrollRecentInstalls();
        AutomationRun::query()->update(['run_at' => now()->subMinute()]);

        $this->assertSame(1, app(Automations::class)->runDue()['waiting']);
        $run = AutomationRun::firstOrFail();
        $this->assertSame('pending', $run->status);
        $this->assertTrue($run->run_at->isFuture());

        $shop->update(['contact_email' => 'owner@example.com']);
        $run->update(['run_at' => now()->subMinute()]);
        $this->assertSame(1, app(Automations::class)->runDue()['sent']);
        $this->assertSame('sent', $run->fresh()->status);
    }

    public function test_it_gives_up_after_a_few_days_without_an_email(): void
    {
        $this->install('new.myshopify.com', now());
        app(Automations::class)->enrollRecentInstalls();
        AutomationRun::query()->update(['run_at' => now()->subMinute(), 'created_at' => now()->subDays(4)]);

        $this->assertSame(1, app(Automations::class)->runDue()['skipped']);
        $this->assertSame('skipped', AutomationRun::firstOrFail()->status);
    }
}
