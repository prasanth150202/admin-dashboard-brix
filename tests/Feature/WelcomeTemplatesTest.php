<?php

namespace Tests\Feature;

use App\Models\EmailAutomation;
use App\Models\EmailTemplate;
use App\Services\Automation\TemplateRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The two welcome emails (BRIX Convert, Brix TryOn) and their install automations, as migrated. */
class WelcomeTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_app_has_a_designed_welcome_template_that_renders_cleanly(): void
    {
        foreach (['Welcome to BRIX Convert' => 'BRIX Convert', 'Welcome to Brix TryOn' => 'Brix TryOn'] as $name => $app) {
            $template = EmailTemplate::where('name', $name)->firstOrFail();
            $this->assertNotEmpty($template->body_html);

            $mail = TemplateRenderer::render($template, TemplateRenderer::SAMPLE);

            $this->assertStringContainsString("Welcome to {$app}!", $mail['html']);
            $this->assertStringContainsString('calendly.com', $mail['html']);
            $this->assertStringContainsString('mailto:hello@example.com', $mail['html']);
            $this->assertStringNotContainsString('{{', $mail['html'].$mail['text'].$mail['subject']);
            $this->assertStringContainsString("Welcome to {$app}!", $mail['text']);
        }
    }

    public function test_the_two_automations_are_off_and_send_one_template_each(): void
    {
        $convert = EmailAutomation::with('steps.template')->where('name', 'Welcome email on install')->firstOrFail();
        $tryon = EmailAutomation::with('steps.template')->where('name', 'Welcome email on install - Brix TryOn')->firstOrFail();

        foreach ([$convert, $tryon] as $automation) {
            $this->assertFalse($automation->is_active);
            $this->assertSame('app.installed', $automation->trigger);
            $this->assertCount(1, $automation->steps);
            $this->assertSame(0, (int) $automation->steps[0]->delay_minutes);
        }
        $this->assertSame('Welcome to BRIX Convert', $convert->steps[0]->template->name);
        $this->assertSame('Welcome to Brix TryOn', $tryon->steps[0]->template->name);
    }
}
