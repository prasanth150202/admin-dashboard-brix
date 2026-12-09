@php
    $isNew = ! $template->exists;
    $variables = \App\Services\Automation\TemplateRenderer::VARIABLES;
    $sample = \App\Services\Automation\TemplateRenderer::SAMPLE;
    $starter = '<p>Hello {{owner_name}},</p><p>Write your message here.</p><p>Warm regards,<br>Team BRIX</p>';
    $initial = $isNew
        ? $starter
        : ($template->body_html ?: \App\Services\Automation\TemplateRenderer::textToHtml((string) $template->body));
@endphp
<x-layout :title="$isNew ? 'New template' : $template->name">
    <a href="{{ route('templates.index') }}" class="text-sm text-ink-2 hover:text-ink">&larr; Email templates</a>
    <h1 class="mt-2 text-xl font-semibold">{{ $isNew ? 'New template' : $template->name }}</h1>

    @if ($errors->any())
        <div class="card mt-4 px-4 py-3 text-sm" role="alert">{{ $errors->first() }}</div>
    @endif

    <div class="mt-5 grid gap-5 xl:grid-cols-2">
        <form id="tpl-form" method="POST" action="{{ $isNew ? route('templates.store') : route('templates.update', $template) }}" class="card p-4">
            @csrf
            @unless ($isNew) @method('PUT') @endunless

            <label for="name" class="block text-sm text-ink-2">Template name (only you see this)</label>
            <input id="name" name="name" value="{{ old('name', $template->name) }}" required maxlength="190" class="field mt-1 w-full">

            <label for="subject" class="mt-4 block text-sm text-ink-2">Subject</label>
            <input id="subject" name="subject" value="{{ old('subject', $template->subject) }}" required maxlength="190" class="field mt-1 w-full">

            <div class="mt-4 flex flex-wrap items-center justify-between gap-2">
                <span class="block text-sm text-ink-2">Message</span>
                <button type="button" id="toggle-source" class="text-sm text-ink-2 underline hover:text-ink">Edit HTML code</button>
            </div>

            <div id="toolbar" class="mt-1 flex flex-wrap items-center gap-1 rounded-t-lg border border-b-0 border-line bg-surface-2 p-1.5 text-sm">
                <button type="button" class="btn" data-cmd="bold" title="Bold"><b>B</b></button>
                <button type="button" class="btn" data-cmd="italic" title="Italic"><i>I</i></button>
                <button type="button" class="btn" data-cmd="underline" title="Underline"><u>U</u></button>
                <button type="button" class="btn" data-cmd="formatBlock" data-arg="h2" title="Heading">Heading</button>
                <button type="button" class="btn" data-cmd="formatBlock" data-arg="p" title="Normal text">Text</button>
                <button type="button" class="btn" data-cmd="insertUnorderedList" title="Bulleted list">List</button>
                <button type="button" class="btn" id="tb-link" title="Make the selected text a link">Link</button>
                <button type="button" class="btn" id="tb-button" title="Add a button that opens a web address">Button</button>
                <button type="button" class="btn" id="tb-image" title="Add a picture from a web address">Image</button>
                <button type="button" class="btn" data-cmd="removeFormat" title="Clear formatting">Clear</button>
                <select id="tb-var" class="field" aria-label="Insert a store detail">
                    <option value="">Insert store detail…</option>
                    @foreach ($variables as $key => $what)
                        <option value="{{ $key }}">{{ $what }}</option>
                    @endforeach
                </select>
            </div>

            <div id="editor" contenteditable="true" spellcheck="true" role="textbox" aria-multiline="true" aria-label="Message"
                 class="min-h-[20rem] w-full rounded-b-lg border border-line bg-white p-3 text-[15px] text-[#1a1a1a] focus:outline-none"
                 style="line-height:1.55"></div>
            <textarea id="source" name="body_html" rows="18" required spellcheck="false" class="field hidden w-full rounded-t-none font-mono text-xs">{{ old('body_html', $initial) }}</textarea>

            <p class="mt-3 text-xs text-ink-2">
                Pictures need a web address (https://…). Scripts and forms are removed for safety. A plain-text version is made for you and sent alongside.
            </p>

            <div class="mt-4 flex flex-wrap items-center gap-3">
                <button class="btn">Save template</button>
            </div>
        </form>

        <div>
            <div class="card p-4">
                <h2 class="font-semibold">Preview</h2>
                <p class="mt-1 text-xs text-ink-2">Shown with a sample store ({{ $sample['shop_name'] }}). Updates as you type.</p>
                <div class="mt-3 text-sm"><span class="text-ink-2">Subject:</span> <b id="pv-subject"></b></div>
                <iframe id="pv-frame" sandbox="" title="Email preview" class="mt-3 h-[26rem] w-full rounded-lg border border-line bg-white"></iframe>
            </div>

            @unless ($isNew)
                <div class="card mt-4 p-4">
                    <h2 class="font-semibold">Send a test</h2>
                    <p class="mt-1 text-xs text-ink-2">Sends the <b>saved</b> version to {{ auth()->user()->email }} only, with the sample store details. Save first if you changed anything.</p>
                    <form method="POST" action="{{ route('templates.test', $template) }}" class="mt-3">
                        @csrf
                        <button class="btn">Email me this template</button>
                    </form>
                </div>

                <form method="POST" action="{{ route('templates.destroy', $template) }}" class="mt-4" onsubmit="return confirm(@js('Delete the template “'.$template->name.'”?'))">
                    @csrf @method('DELETE')
                    <button class="text-sm text-ink-2 hover:text-ink">Delete this template</button>
                </form>
            @endunless
        </div>
    </div>

    <script>
        (function () {
            var sample = @js($sample);
            var OPEN = '{' + '{', CLOSE = '}' + '}';
            var esc = function (s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML.replace(/"/g, '&quot;'); };
            var fill = function (t) { return t.replace(/\{\{\s*(\w+)\s*\}\}/g, function (m, k) { return sample[k] !== undefined ? esc(sample[k]) : m; }); };

            var form = document.getElementById('tpl-form');
            var editor = document.getElementById('editor');
            var source = document.getElementById('source');
            var toggle = document.getElementById('toggle-source');
            var toolbar = document.getElementById('toolbar');
            var subject = document.getElementById('subject');
            var pvSubject = document.getElementById('pv-subject');
            var frame = document.getElementById('pv-frame');
            var sourceMode = false;

            editor.innerHTML = source.value;

            var html = function () { return sourceMode ? source.value : editor.innerHTML; };
            var sync = function () { if (!sourceMode) { source.value = editor.innerHTML; } };
            var draw = function () {
                pvSubject.textContent = subject.value.replace(/\{\{\s*(\w+)\s*\}\}/g, function (m, k) { return sample[k] !== undefined ? sample[k] : m; });
                frame.srcdoc = '<body style="margin:0;padding:16px;font:15px/1.55 Arial,Helvetica,sans-serif;color:#1a1a1a">' + fill(html()) + '</body>';
            };
            var changed = function () { sync(); draw(); };

            // Toolbar: keep the selection in the editor when a button is pressed.
            toolbar.addEventListener('mousedown', function (e) { if (e.target.closest('button')) { e.preventDefault(); } });
            toolbar.addEventListener('click', function (e) {
                var b = e.target.closest('button[data-cmd]');
                if (!b || sourceMode) { return; }
                editor.focus();
                document.execCommand(b.dataset.cmd, false, b.dataset.arg || null);
                changed();
            });

            var okUrl = function (u) { return /^(https?:\/\/|mailto:|\{\{)/i.test(u); };
            document.getElementById('tb-link').addEventListener('click', function () {
                if (sourceMode) { return; }
                editor.focus();
                var u = window.prompt('Web address for the link (https://…)', 'https://');
                if (u && okUrl(u.trim())) { document.execCommand('createLink', false, u.trim()); changed(); }
            });
            document.getElementById('tb-button').addEventListener('click', function () {
                if (sourceMode) { return; }
                editor.focus();
                var label = window.prompt('Text on the button', 'Book your session');
                if (!label) { return; }
                var u = window.prompt('Where should it go? (https://…)', 'https://');
                if (!u || !okUrl(u.trim())) { return; }
                document.execCommand('insertHTML', false,
                    '<a href="' + esc(u.trim()) + '" style="display:inline-block;padding:12px 22px;background:#111111;color:#ffffff;border-radius:6px;text-decoration:none;font-weight:bold">' + esc(label) + '</a>&nbsp;');
                changed();
            });
            document.getElementById('tb-image').addEventListener('click', function () {
                if (sourceMode) { return; }
                editor.focus();
                var u = window.prompt('Picture web address (https://…)', 'https://');
                if (u && /^https?:\/\//i.test(u.trim())) {
                    document.execCommand('insertHTML', false, '<img src="' + esc(u.trim()) + '" alt="" style="max-width:100%;height:auto">');
                    changed();
                }
            });
            document.getElementById('tb-var').addEventListener('change', function (e) {
                if (!e.target.value || sourceMode) { e.target.value = ''; return; }
                editor.focus();
                document.execCommand('insertText', false, OPEN + e.target.value + CLOSE);
                e.target.value = '';
                changed();
            });

            toggle.addEventListener('click', function () {
                if (sourceMode) {
                    editor.innerHTML = source.value;
                    source.classList.add('hidden'); editor.classList.remove('hidden'); toolbar.classList.remove('opacity-50');
                    toggle.textContent = 'Edit HTML code';
                } else {
                    source.value = editor.innerHTML;
                    editor.classList.add('hidden'); source.classList.remove('hidden'); toolbar.classList.add('opacity-50');
                    toggle.textContent = 'Back to the visual editor';
                }
                sourceMode = !sourceMode;
                draw();
            });

            editor.addEventListener('input', changed);
            source.addEventListener('input', draw);
            subject.addEventListener('input', draw);
            form.addEventListener('submit', sync);
            draw();
        })();
    </script>
</x-layout>
