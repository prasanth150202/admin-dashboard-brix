<?php

namespace App\Http\Controllers;

use App\Models\AutomationRun;
use App\Models\AutomationStep;
use App\Models\EmailAutomation;
use App\Models\EmailTemplate;
use App\Models\PartnerApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Admin: "when a store installs, send these emails, one after another". */
class AutomationsController extends Controller
{
    private const UNITS = ['minutes' => 1, 'hours' => 60, 'days' => 1440];

    public function index(): View
    {
        return view('automations.index', [
            'automations' => EmailAutomation::with(['app', 'steps.template'])->orderBy('name')->get(),
            'apps' => PartnerApp::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'partner_app_id' => ['nullable', 'exists:partner_apps,id'],
        ]);
        $automation = EmailAutomation::create($data + ['trigger' => 'app.installed', 'is_active' => false]);

        return redirect()->route('automations.show', $automation)->with('status', 'Automation created. It is off until you add a step and switch it on.');
    }

    public function show(EmailAutomation $automation): View
    {
        $stats = AutomationRun::whereIn('automation_step_id', $automation->steps()->pluck('id'))
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return view('automations.show', [
            'automation' => $automation->load(['steps.template']),
            'templates' => EmailTemplate::orderBy('name')->get(),
            'apps' => PartnerApp::orderBy('name')->get(),
            'stats' => $stats,
            'recent' => AutomationRun::with(['shop', 'step.template'])
                ->whereIn('automation_step_id', $automation->steps()->pluck('id'))->latest('id')->limit(15)->get(),
        ]);
    }

    public function update(Request $request, EmailAutomation $automation): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'partner_app_id' => ['nullable', 'exists:partner_apps,id'],
            'is_active' => ['nullable', 'boolean'],
            'steps' => ['nullable', 'array'],
            'steps.*.delay' => ['required', 'integer', 'min:0', 'max:5000'],
            'steps.*.unit' => ['required', Rule::in(array_keys(self::UNITS))],
            'steps.*.template_id' => ['required', 'exists:email_templates,id'],
        ]);

        $active = (bool) ($data['is_active'] ?? false);
        if ($active && ! $automation->steps()->exists()) {
            return back()->with('error', 'Add at least one step before switching it on.');
        }

        $automation->update(['name' => $data['name'], 'partner_app_id' => $data['partner_app_id'] ?? null, 'is_active' => $active]);

        foreach ($data['steps'] ?? [] as $id => $row) {
            AutomationStep::where('id', $id)->where('email_automation_id', $automation->id)->update([
                'delay_minutes' => (int) $row['delay'] * self::UNITS[$row['unit']],
                'email_template_id' => $row['template_id'],
            ]);
        }

        // Keep steps in time order.
        $position = 1;
        foreach ($automation->steps()->reorder()->orderBy('delay_minutes')->orderBy('id')->get() as $step) {
            $step->update(['position' => $position++]);
        }

        return back()->with('status', $active
            ? 'Saved. This automation is ON: stores that install from now on get these emails. Stores that already installed are not included.'
            : 'Saved. This automation is OFF, so nothing is sent.');
    }

    public function addStep(Request $request, EmailAutomation $automation): RedirectResponse
    {
        $data = $request->validate(['template_id' => ['required', 'exists:email_templates,id']]);
        $last = (int) $automation->steps()->max('delay_minutes');

        $automation->steps()->create([
            'position' => (int) $automation->steps()->max('position') + 1,
            'delay_minutes' => $automation->steps()->exists() ? $last + 1440 : 0,
            'email_template_id' => $data['template_id'],
        ]);

        return back()->with('status', 'Step added. Set when it goes out, then save.');
    }

    public function destroyStep(EmailAutomation $automation, AutomationStep $step): RedirectResponse
    {
        abort_unless($step->email_automation_id === $automation->id, 404);
        $step->delete();
        if (! $automation->steps()->exists() && $automation->is_active) {
            $automation->update(['is_active' => false]);
        }

        return back()->with('status', 'Step removed. Emails already queued for it were removed too.');
    }

    public function destroy(EmailAutomation $automation): RedirectResponse
    {
        $automation->delete();

        return redirect()->route('automations.index')->with('status', 'Automation deleted.');
    }
}
