<?php

namespace App\Http\Controllers;

use App\Models\EmailTemplate;
use App\Services\Automation\Automations;
use App\Services\Automation\TemplateRenderer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/** Admin: write and edit the emails the automations send. */
class EmailTemplatesController extends Controller
{
    public function index(): View
    {
        return view('templates.index', ['templates' => EmailTemplate::withCount('steps')->orderBy('name')->get()]);
    }

    public function create(): View
    {
        return view('templates.form', ['template' => new EmailTemplate]);
    }

    public function store(Request $request): RedirectResponse
    {
        $template = EmailTemplate::create($this->validated($request));

        return redirect()->route('templates.edit', $template)->with('status', 'Template saved.');
    }

    public function edit(EmailTemplate $template): View
    {
        return view('templates.form', ['template' => $template]);
    }

    public function update(Request $request, EmailTemplate $template): RedirectResponse
    {
        $template->update($this->validated($request, $template));

        return back()->with('status', 'Template saved. Emails sent from now on use this text.');
    }

    public function destroy(EmailTemplate $template): RedirectResponse
    {
        if ($template->steps()->exists()) {
            return back()->with('error', 'This template is used by an automation. Remove it from there first.');
        }
        $template->delete();

        return redirect()->route('templates.index')->with('status', 'Template deleted.');
    }

    /** Sends the saved template, with sample details, to the person who pressed the button only. */
    public function test(Request $request, EmailTemplate $template): RedirectResponse
    {
        $to = $request->user()->email;
        $mail = TemplateRenderer::render($template, TemplateRenderer::SAMPLE);

        try {
            Automations::deliver($to, '[Test] '.$mail['subject'], $mail['text'], $mail['html']);
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'The test email could not be sent: '.$e->getMessage());
        }

        return back()->with('status', "Test email sent to {$to}. Nothing went to any store.");
    }

    /** The editor sends HTML; it is cleaned here and the plain-text version is made from it. */
    private function validated(Request $request, ?EmailTemplate $template = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190', Rule::unique('email_templates', 'name')->ignore($template?->id)],
            'subject' => ['required', 'string', 'max:190'],
            'body_html' => ['required', 'string', 'max:100000'],
        ]);

        $html = TemplateRenderer::sanitize($data['body_html']);
        $text = TemplateRenderer::htmlToText($html);
        if ($text === '' && ! str_contains($html, '<img')) {
            throw ValidationException::withMessages(['body_html' => 'The message is empty.']);
        }

        return ['name' => $data['name'], 'subject' => $data['subject'], 'body_html' => $html, 'body' => $text];
    }
}
