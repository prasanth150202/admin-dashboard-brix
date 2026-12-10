<?php

namespace App\Services\Automation;

use App\Models\AppInstall;
use App\Models\AutomationRun;
use App\Models\EmailAutomation;
use App\Models\PartnerApp;
use App\Models\Shop;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Email automations: when a store installs an app, every step of every ACTIVE
 * automation for that app is queued (delay 0 = next minute), and the scheduler
 * sends the due ones. Nothing is sent for automations that are off.
 */
class Automations
{
    /** How long a queued email waits for the store's email address before it is skipped. */
    private const WAIT_FOR_EMAIL_DAYS = 3;

    /** Queue the steps for a store that just installed. Returns how many were queued. */
    public function enroll(string $trigger, Shop $shop, PartnerApp $app): int
    {
        $queued = 0;

        $automations = EmailAutomation::with('steps')
            ->where('trigger', $trigger)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('partner_app_id')->orWhere('partner_app_id', $app->id))
            ->get();

        foreach ($automations as $automation) {
            foreach ($automation->steps as $step) {
                $run = AutomationRun::firstOrCreate(
                    ['automation_step_id' => $step->id, 'shop_id' => $shop->id],
                    ['partner_app_id' => $app->id, 'run_at' => now()->addMinutes($step->delay_minutes), 'status' => 'pending'],
                );
                $queued += $run->wasRecentlyCreated ? 1 : 0;
            }
        }

        return $queued;
    }

    /**
     * Queue the emails for stores that installed in the last day, as found by the Partner API sync.
     * This is the backstop for apps that do not report their installs. A store is queued once per
     * step, so a store the app also reported is never emailed twice. Older installs are left alone,
     * so switching an automation on never mails everyone who installed before.
     */
    public function enrollRecentInstalls(string $trigger = 'app.installed', int $hours = 24): int
    {
        $queued = 0;

        AppInstall::query()
            ->with(['shop', 'app'])
            ->where('status', AppInstall::STATUS_INSTALLED)
            ->whereNull('welcome_sent_at')
            ->where('last_installed_at', '>=', now()->subHours($hours))
            ->each(function (AppInstall $install) use ($trigger, &$queued) {
                if ($install->shop && $install->app) {
                    $queued += $this->enroll($trigger, $install->shop, $install->app);
                }
            });

        return $queued;
    }

    /** Send what is due. @return array{sent:int,skipped:int,failed:int,waiting:int} */
    public function runDue(int $limit = 100): array
    {
        $count = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'waiting' => 0];

        // Not set up yet: leave everything waiting rather than failing it.
        if (self::missingSettings()) {
            return $count;
        }

        $due = AutomationRun::with(['step.template', 'step.automation', 'shop'])
            ->where('status', 'pending')->where('run_at', '<=', now())
            ->orderBy('run_at')->limit($limit)->get();

        foreach ($due as $run) {
            // Claim it, so two overlapping runs never send the same email twice.
            if (AutomationRun::where('id', $run->id)->where('status', 'pending')->update(['status' => 'sending']) !== 1) {
                continue;
            }

            $outcome = $this->deliverRun($run);
            $count[$outcome]++;
        }

        return $count;
    }

    private function deliverRun(AutomationRun $run): string
    {
        $skip = function (string $why) use ($run) {
            $run->update(['status' => 'skipped', 'error' => $why]);

            return 'skipped';
        };

        $step = $run->step;
        $shop = $run->shop;
        $app = PartnerApp::find($run->partner_app_id);

        if (! $step || ! $step->template || ! $shop) {
            return $skip('Template or store no longer exists');
        }
        if (! $step->automation?->is_active) {
            return $skip('Automation was switched off');
        }
        if ($app && AppInstall::where(['shop_id' => $shop->id, 'partner_app_id' => $app->id])->value('status') !== AppInstall::STATUS_INSTALLED) {
            return $skip('Store is no longer installed');
        }
        if (($shop->kind_override ?: $shop->kind) === Shop::KIND_TEST) {
            return $skip('Test store');
        }
        $email = self::recipient($shop);
        if (! $email) {
            // The Partner API has no merchant email; the app reports it a little after install.
            // Keep the email waiting for a few days before giving up.
            if ($run->created_at && $run->created_at->gt(now()->subDays(self::WAIT_FOR_EMAIL_DAYS))) {
                // A query, not $run->update(): the model still says "pending", so it would not write the status back.
                AutomationRun::where('id', $run->id)->update(['status' => 'pending', 'run_at' => now()->addMinutes(15), 'error' => 'Waiting for the store’s email address', 'updated_at' => now()]);

                return 'waiting';
            }

            return $skip('No valid email for this store');
        }

        try {
            $mail = TemplateRenderer::render($step->template, TemplateRenderer::valuesFor($shop, $app));
            self::deliver($email, $mail['subject'], $mail['text'], $mail['html']);
            $run->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);

            return 'sent';
        } catch (Throwable $e) {
            report($e);
            $run->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);

            return 'failed';
        }
    }

    public static function recipient(Shop $shop): ?string
    {
        $email = strtolower(trim((string) ($shop->contact_email ?: $shop->email)));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** What is still missing in .env before these emails can go out (empty = ready). @return list<string> */
    public static function missingSettings(): array
    {
        $missing = [];
        if (config('automations.mailer') === 'automation' && ! trim((string) config('mail.mailers.automation.key'))) {
            $missing[] = 'AUTOMATION_BREVO_API_KEY';
        }
        if (! filter_var((string) config('automations.from_address'), FILTER_VALIDATE_EMAIL)) {
            $missing[] = 'AUTOMATION_FROM_ADDRESS';
        }

        return $missing;
    }

    /** Sends with the automation mail account only, never the support mail settings. */
    public static function deliver(string $to, string $subject, string $text, string $html): void
    {
        if ($missing = self::missingSettings()) {
            throw new \RuntimeException('Automation emails are not set up yet. Add '.implode(' and ', $missing).' to .env.');
        }

        $from = (string) config('automations.from_address');
        $name = (string) config('automations.from_name');
        $replyTo = config('automations.reply_to') ?: $from;

        Mail::mailer(config('automations.mailer'))->send([], [], function ($message) use ($to, $subject, $text, $html, $from, $name, $replyTo) {
            $message->from($from, $name)->to($to)->subject($subject)->text($text)->html($html)->replyTo($replyTo, $name);
        });
    }
}
