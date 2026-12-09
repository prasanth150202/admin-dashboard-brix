@php
    $isNew = ! $template->exists;
    $variables = \App\Services\Automation\TemplateRenderer::VARIABLES;
    $sample = \App\Services\Automation\TemplateRenderer::SAMPLE;
@endphp
<x-layout :title="$isNew ? 'New template' : $template->name">
    <a href="{{ route('templates.index') }}" class="text-sm text-ink-2 hover:text-ink">&larr; Email templates</a>
    <h1 class="mt-2 text-xl font-semibold">{{ $isNew ? 'New template' : $template->name }}</h1>

    @if ($errors->any())
        <div class="card mt-4 px-4 py-3 text-sm" role="alert">{{ $errors->first() }}</div>
    @endif

    <div class="mt-5 grid gap-5 lg:grid-cols-2">
        <form method="POST" action="{{ $isNew ? route('templates.store') : route('templates.update', $template) }}" class="card p-4">
            @csrf
            @unless ($isNew) @method('PUT') @endunless

            <label for="name" class="block text-sm text-ink-2">Template name (only you see this)</label>
            <input id="name" name="name" value="{{ old('name', $template->name) }}" required maxlength="190" class="field mt-1 w-full">

            <label for="subject" class="mt-4 block text-sm text-ink-2">Subject</label>
            <input id="subject" name="subject" value="{{ old('subject', $template->subject) }}" required maxlength="190" class="field mt-1 w-full">

            <label for="body" class="mt-4 block text-sm text-ink-2">Message</label>
            <textarea id="body" name="body" rows="16" required class="field mt-1 w-full font-mono text-sm">{{ old('body', $template->body) }}</textarea>

            <div class="mt-3 text-xs text-ink-2">
                <p>Add details of the store by typing these where you want them:</p>
                <ul class="mt-1 space-y-0.5">
                    @foreach ($variables as $key => $what)
                        <li><code>&#123;&#123;{{ $key }}&#125;&#125;</code> &middot; {{ $what }}</li>
                    @endforeach
                </ul>
                <p class="mt-2">Web addresses become links. Line breaks are kept.</p>
            </div>

            <div class="mt-4 flex flex-wrap items-center gap-3">
                <button class="btn">Save template</button>
            </div>
        </form>

        <div>
            <div class="card p-4">
                <h2 class="font-semibold">Preview</h2>
                <p class="mt-1 text-xs text-ink-2">Shown with a sample store ({{ $sample['shop_name'] }}). Updates as you type.</p>
                <div class="mt-3 text-sm"><span class="text-ink-2">Subject:</span> <b id="pv-subject"></b></div>
                <div id="pv-body" class="mt-3 rounded-lg border border-line bg-white p-4 text-sm text-[#1a1a1a]" style="white-space:pre-wrap;line-height:1.55"></div>
            </div>

            @unless ($isNew)
                <div class="card mt-4 p-4">
                    <h2 class="font-semibold">Send a test</h2>
                    <p class="mt-1 text-xs text-ink-2">Sends the <b>saved</b> version to {{ auth()->user()->email }} only, with the sample store details. Save first if you changed the text.</p>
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
            var fill = function (t) { return t.replace(/\{\{\s*(\w+)\s*\}\}/g, function (m, k) { return sample[k] !== undefined ? sample[k] : m; }); };
            var subject = document.getElementById('subject'), body = document.getElementById('body');
            var pvS = document.getElementById('pv-subject'), pvB = document.getElementById('pv-body');
            var link = function (s) {
                var e = document.createElement('div'); e.textContent = s;
                return e.innerHTML.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" style="color:#2563eb;text-decoration:underline" target="_blank" rel="noopener">$1</a>');
            };
            var draw = function () { pvS.textContent = fill(subject.value); pvB.innerHTML = link(fill(body.value)); };
            subject.addEventListener('input', draw); body.addEventListener('input', draw); draw();
        })();
    </script>
</x-layout>
