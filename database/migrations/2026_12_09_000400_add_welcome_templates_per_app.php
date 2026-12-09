<?php

use App\Services\Automation\TemplateRenderer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One designed welcome email per app, each with its own install automation.
 *
 *   BRIX Convert  the existing "Welcome to BRIX Convert" template gets the designed (HTML) version,
 *                 only if nobody has already written one in the editor.
 *   Brix TryOn    a new template and a new automation.
 *
 * Both automations are left OFF. Nothing is sent until someone checks the app on each automation
 * and switches it on in the dashboard. The HTML lives in database/email-templates/.
 */
return new class extends Migration
{
    private const CONVERT_TEMPLATE = 'Welcome to BRIX Convert';

    private const TRYON_TEMPLATE = 'Welcome to Brix TryOn';

    private const CONVERT_AUTOMATION = 'Welcome email on install';

    private const TRYON_AUTOMATION = 'Welcome email on install - Brix TryOn';

    public function up(): void
    {
        $now = now();

        // BRIX Convert: add the designed version, never overwrite one that is already there.
        $convertHtml = $this->html('welcome-brix-convert.html');
        $convert = DB::table('email_templates')->where('name', self::CONVERT_TEMPLATE)->first();
        if (! $convert) {
            $convertId = $this->insertTemplate(self::CONVERT_TEMPLATE, 'Get Started with BRIX – We’ll Handle the Setup!', $convertHtml, $now);
        } else {
            $convertId = $convert->id;
            if (blank($convert->body_html)) {
                DB::table('email_templates')->where('id', $convertId)->update([
                    'body' => $this->text($convertHtml),
                    'body_html' => $convertHtml,
                    'updated_at' => $now,
                ]);
            }
        }

        // Brix TryOn: new template.
        $tryOn = DB::table('email_templates')->where('name', self::TRYON_TEMPLATE)->first();
        $tryOnId = $tryOn?->id ?? $this->insertTemplate(self::TRYON_TEMPLATE, 'Get Started with Brix TryOn – We’ll Handle the Setup!', $this->html('welcome-brix-tryon.html'), $now);

        $this->ensureAutomation(self::CONVERT_AUTOMATION, $convertId, $this->onlyApp('convert'), $now);
        $this->ensureAutomation(self::TRYON_AUTOMATION, $tryOnId, $this->onlyApp('tryon'), $now);
    }

    public function down(): void
    {
        // Remove only what this migration added. The Convert template and its automation came from
        // an earlier migration, so they stay; the designed HTML goes only if it was never edited.
        $automation = DB::table('email_automations')->where('name', self::TRYON_AUTOMATION)->value('id');
        if ($automation) {
            DB::table('email_automations')->where('id', $automation)->delete();
        }
        DB::table('email_templates')->where('name', self::TRYON_TEMPLATE)->delete();

        DB::table('email_templates')
            ->where('name', self::CONVERT_TEMPLATE)
            ->where('body_html', $this->html('welcome-brix-convert.html'))
            ->update(['body_html' => null]);
    }

    private function html(string $file): string
    {
        $path = database_path('email-templates/'.$file);
        if (! is_file($path)) {
            throw new RuntimeException("Email template file missing: {$path}");
        }

        return trim(TemplateRenderer::sanitize((string) file_get_contents($path)));
    }

    private function text(string $html): string
    {
        return TemplateRenderer::htmlToText($html);
    }

    private function insertTemplate(string $name, string $subject, string $html, $now): int
    {
        return DB::table('email_templates')->insertGetId([
            'name' => $name,
            'subject' => $subject,
            'body' => $this->text($html),
            'body_html' => $html,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** The app's id when exactly one app matches. Two matches (e.g. a "Lite" version) or none: null. */
    private function onlyApp(string $word): ?int
    {
        $ids = DB::table('partner_apps')
            ->whereRaw('LOWER(REPLACE(name, \' \', \'\')) LIKE ?', ['%'.$word.'%'])
            ->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    /** Creates the automation (OFF) with one step, right away. An existing one is left as it is, except it gets its app if it has none and is still off. */
    private function ensureAutomation(string $name, int $templateId, ?int $appId, $now): void
    {
        $existing = DB::table('email_automations')->where('name', $name)->first();

        if ($existing) {
            if ($appId && ! $existing->partner_app_id && ! $existing->is_active) {
                DB::table('email_automations')->where('id', $existing->id)->update(['partner_app_id' => $appId, 'updated_at' => $now]);
            }

            return;
        }

        $id = DB::table('email_automations')->insertGetId([
            'name' => $name,
            'trigger' => 'app.installed',
            'partner_app_id' => $appId,
            'is_active' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('automation_steps')->insert([
            'email_automation_id' => $id,
            'position' => 1,
            'delay_minutes' => 0,
            'email_template_id' => $templateId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
