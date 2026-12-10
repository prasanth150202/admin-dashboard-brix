<?php

use App\Models\AppInstall;
use App\Models\EmailTemplate;
use App\Services\Automation\Automations;
use App\Services\Automation\TemplateRenderer;
use App\Models\OutboundDelivery;
use App\Models\PartnerApp;
use App\Models\Shop;
use App\Models\Transaction;
use Illuminate\Support\Facades\Mail;
use App\Services\Outbound\Outbound;
use App\Models\User;
use App\Services\Partner\PayoutPeriod;
use App\Services\Support\InboxFetcher;
use Illuminate\Support\Str;
use App\Services\Partner\SyncRunner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('partner:sync {--full : Re-read everything since PARTNER_BACKFILL_FROM} {--trigger=cli}', function (SyncRunner $runner) {
    $this->info($this->option('full') ? 'Running full sync…' : 'Running incremental sync…');

    $run = $runner->run((bool) $this->option('full'), $this->option('trigger'));

    $this->line("Events: {$run->events_fetched}, transactions: {$run->transactions_fetched}");
    $run->status === 'ok' ? $this->info($run->message) : $this->error($run->message);

    return $run->status === 'ok' ? 0 : 1;
})->purpose('Pull app events and transactions from the Shopify Partner API');

Artisan::command('partner:payout-periods', function () {
    $count = 0;

    Transaction::query()->chunkById(500, function ($rows) use (&$count) {
        foreach ($rows as $row) {
            [$start, $end] = PayoutPeriod::for($row->occurred_at);
            $row->forceFill(['payout_period_start' => $start, 'payout_period_end' => $end])->save();
            $count++;
        }
    });

    $this->info("Regrouped {$count} transactions using the '".config('partner.payout_schedule')."' schedule.");
})->purpose('Regroup transactions into payout periods after changing PARTNER_PAYOUT_SCHEDULE');

Artisan::command('admin:create {email} {--name=Admin} {--role=admin : admin or team}', function (string $email) {
    if (! array_key_exists($this->option('role'), User::ROLES)) {
        $this->error('Role must be admin or team.');

        return 1;
    }

    $password = $this->secret('Password (min 10 characters)');

    if (strlen((string) $password) < 10) {
        $this->error('Password must be at least 10 characters.');

        return 1;
    }

    User::updateOrCreate(['email' => strtolower($email)], ['name' => $this->option('name'), 'role' => $this->option('role'), 'password' => $password]);
    $this->info("Login {$email} saved ({$this->option('role')}).");
})->purpose('Create or reset a dashboard login');

Artisan::command('tickets:fetch-mail {--limit=50}', function (InboxFetcher $fetcher) {
    if (! InboxFetcher::isConfigured()) {
        $this->line('Support inbox not configured (SUPPORT_IMAP_* in .env) — skipping.');

        return 0;
    }

    try {
        $result = $fetcher->fetch((int) $this->option('limit'));
    } catch (Throwable $e) {
        report($e);
        $this->error("Couldn't read the support inbox: {$e->getMessage()}");

        return 1;
    }

    $this->info("Read {$result['read']} emails into {$result['tickets']} tickets.");
    foreach ($result['errors'] as $error) {
        $this->error($error);
    }

    return $result['errors'] === [] ? 0 : 1;
})->purpose('Turn unread support-inbox mail into tickets and replies');

Artisan::command('support:token', function () {
    $this->line('Add this to .env as SUPPORT_API_TOKEN, then give the same value to the chatbot:');
    $this->info(Str::random(48));
})->purpose('Generate a token for the chatbot ticket API');

Artisan::command('outbound:send', function (Outbound $outbound) {
    $tried = $outbound->sendDue(200);
    $this->info("Tried {$tried} deliveries.");
})->purpose('Send queued webhooks and Brevo updates, retrying failed ones');

Artisan::command('welcome:send {--app= : App name, Partner app ID or id (required)} {--send : Really send. Without it this is a dry run} {--limit=0 : Stop after this many emails (0 = all)} {--include-test : Also email test/development stores}', function () {
    $ref = trim((string) $this->option('app'));
    if ($ref === '') {
        $this->error('Say which app with --app="<name or Partner app ID>".');

        return 1;
    }

    $app = PartnerApp::where('partner_app_id', $ref)->orWhere('name', $ref)->when(ctype_digit($ref), fn ($q) => $q->orWhere('id', (int) $ref))->first();
    if (! $app) {
        $this->error("No app matches \"{$ref}\".");

        return 1;
    }

    // The text comes from Email templates in the dashboard, so edits there apply here too.
    $template = EmailTemplate::where('name', 'Welcome to BRIX Convert')->first();
    if (! $template) {
        $this->error('The template "Welcome to BRIX Convert" is missing. Run php artisan migrate, or create it under Email templates.');

        return 1;
    }

    $send = (bool) $this->option('send');
    if ($send && ($missing = Automations::missingSettings())) {
        $this->error('Automation emails are not set up yet. Add '.implode(' and ', $missing).' to .env (see config/automations.php).');

        return 1;
    }
    $limit = max(0, (int) $this->option('limit'));
    $sent = $skipped = $failed = 0;
    $seen = [];

    $installs = AppInstall::with('shop')
        ->where('partner_app_id', $app->id)
        ->where('status', AppInstall::STATUS_INSTALLED)
        ->whereNull('welcome_sent_at')
        ->orderBy('id')
        ->get();

    $this->info(($send ? 'SENDING' : 'DRY RUN (nothing is sent)')." — {$installs->count()} installed stores of \"{$app->name}\" have not had the welcome email.");

    foreach ($installs as $install) {
        $shop = $install->shop;
        $email = strtolower(trim((string) ($shop?->contact_email ?: $shop?->email)));
        $kind = $shop?->kind_override ?: $shop?->kind;

        if (! $shop || ! filter_var($email, FILTER_VALIDATE_EMAIL)
            || ($kind === Shop::KIND_TEST && ! $this->option('include-test'))
            || isset($seen[$email])) {
            $skipped++;

            continue;
        }
        $seen[$email] = true;

        if ($limit && $sent >= $limit) {
            break;
        }

        if (! $send) {
            $this->line("  would send to {$email}  ({$shop->displayName()})");
            $sent++;

            continue;
        }

        try {
            $mail = TemplateRenderer::render($template, TemplateRenderer::valuesFor($shop, $app));
            Automations::deliver($email, $mail['subject'], $mail['text'], $mail['html']);
            $install->forceFill(['welcome_sent_at' => now()])->save();
            $sent++;
            $this->line("  sent to {$email}");
            usleep(300000);
        } catch (Throwable $e) {
            report($e);
            $failed++;
            $this->error("  failed for {$email}: {$e->getMessage()}");
        }
    }

    $this->info(($send ? 'Sent' : 'Would send')." {$sent}, skipped {$skipped} (no valid email, test store or duplicate), failed {$failed}.");

    return $failed ? 1 : 0;
})->purpose('One-time BRIX Convert welcome email to stores that already installed (dry run unless --send)');

Artisan::command('outbound:prune {--days=30}', function () {
    $deleted = OutboundDelivery::where('status', 'sent')->where('sent_at', '<', now()->subDays((int) $this->option('days')))->delete();
    $this->info("Deleted {$deleted} old deliveries.");
})->purpose('Delete sent webhook and Brevo deliveries older than --days');

Artisan::command('automations:run {--limit=100}', function () {
    $r = app(Automations::class)->runDue(max(1, (int) $this->option('limit')));
    $this->info("Automation emails: sent {$r['sent']}, skipped {$r['skipped']}, failed {$r['failed']}, waiting for an email address {$r['waiting']}.");
    if ($missing = Automations::missingSettings()) {
        $this->warn('Not set up, so due emails are waiting: add '.implode(' and ', $missing).' to .env.');
    }
})->purpose('Send the automation emails that are due');

Schedule::command('automations:run')->everyMinute()->withoutOverlapping(10);
Schedule::command('outbound:send')->everyMinute()->withoutOverlapping(10);
Schedule::command('outbound:prune')->daily();
Schedule::command('partner:sync --trigger=schedule')->hourly()->withoutOverlapping(120);
Schedule::command('tickets:fetch-mail')->everyFiveMinutes()->withoutOverlapping(10);
