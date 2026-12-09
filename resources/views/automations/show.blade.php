@php
    $splitDelay = function (int $minutes): array {
        return match (true) {
            $minutes > 0 && $minutes % 1440 === 0 => [$minutes / 1440, 'days'],
            $minutes > 0 && $minutes % 60 === 0 => [$minutes / 60, 'hours'],
            default => [$minutes, 'minutes'],
        };
    };
@endphp
<x-layout :title="$automation->name">
    <a href="{{ route('automations.index') }}" class="text-sm text-ink-2 hover:text-ink">&larr; Automations</a>
    <h1 class="mt-2 text-xl font-semibold">{{ $automation->name }}</h1>

    @if ($errors->any())
        <div class="card mt-4 px-4 py-3 text-sm" role="alert">{{ $errors->first() }}</div>
    @endif
    @if ($missing = \App\Services\Automation\Automations::missingSettings())
        <div class="card mt-4 px-4 py-3 text-sm" role="status">
            <b>These emails use their own mail account, and it isn't set up yet.</b> Add {{ implode(' and ', $missing) }} to <code>.env</code> on the server. Until then nothing is sent and due emails wait in the queue.
        </div>
    @endif

    <form method="POST" action="{{ route('automations.update', $automation) }}" class="card mt-5 max-w-3xl p-4">
        @csrf @method('PUT')

        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label for="name" class="block text-sm text-ink-2">Name</label>
                <input id="name" name="name" value="{{ old('name', $automation->name) }}" required maxlength="190" class="field mt-1 w-full">
            </div>
            <div>
                <label for="partner_app_id" class="block text-sm text-ink-2">For which app</label>
                <select id="partner_app_id" name="partner_app_id" class="field mt-1 w-full">
                    <option value="">Any app</option>
                    @foreach ($apps as $app)
                        <option value="{{ $app->id }}" @selected((string) old('partner_app_id', $automation->partner_app_id) === (string) $app->id)>{{ $app->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <p class="mt-4 text-sm text-ink-2">Starts when: <b>{{ \App\Models\EmailAutomation::TRIGGERS[$automation->trigger] ?? $automation->trigger }}</b></p>

        <h2 class="mt-5 font-semibold">Steps</h2>
        <p class="text-xs text-ink-2">Each step sends one email, counted from the moment the store installs.</p>
        <div class="mt-2 space-y-2">
            @forelse ($automation->steps as $step)
                @php([$value, $unit] = $splitDelay((int) $step->delay_minutes))
                <div class="flex flex-wrap items-center gap-2 rounded-lg border border-line p-2">
                    <span class="num w-6 text-sm text-muted">{{ $loop->iteration }}.</span>
                    <span class="text-sm text-ink-2">Send</span>
                    <select name="steps[{{ $step->id }}][template_id]" class="field" aria-label="Template for step {{ $loop->iteration }}">
                        @foreach ($templates as $template)
                            <option value="{{ $template->id }}" @selected($step->email_template_id === $template->id)>{{ $template->name }}</option>
                        @endforeach
                    </select>
                    <input type="number" min="0" max="5000" name="steps[{{ $step->id }}][delay]" value="{{ $value }}" class="field w-20" aria-label="Wait for step {{ $loop->iteration }}">
                    <select name="steps[{{ $step->id }}][unit]" class="field" aria-label="Unit for step {{ $loop->iteration }}">
                        @foreach (['minutes', 'hours', 'days'] as $u)
                            <option value="{{ $u }}" @selected($unit === $u)>{{ $u }}</option>
                        @endforeach
                    </select>
                    <span class="text-sm text-ink-2">after install (0 = right away)</span>
                    <button type="submit" form="remove-step-{{ $step->id }}" class="ml-auto text-sm text-ink-2 hover:text-ink">Remove</button>
                </div>
            @empty
                <p class="text-sm text-muted">No steps yet. Add one below.</p>
            @endforelse
        </div>

        <label class="mt-5 flex items-center gap-2 text-sm">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $automation->is_active))>
            <span><b>Switch on.</b> New installs get these emails. Stores that already installed are not included.</span>
        </label>

        <button class="btn mt-4">Save</button>
    </form>

    @foreach ($automation->steps as $step)
        <form id="remove-step-{{ $step->id }}" method="POST" action="{{ route('automations.steps.destroy', [$automation, $step]) }}" onsubmit="return confirm('Remove this step? Emails already queued for it are removed too.')">
            @csrf @method('DELETE')
        </form>
    @endforeach

    <form method="POST" action="{{ route('automations.steps.store', $automation) }}" class="card mt-4 max-w-3xl p-4">
        @csrf
        <h2 class="font-semibold">Add a step</h2>
        <div class="mt-3 flex flex-wrap items-end gap-2">
            <div>
                <label for="template_id" class="block text-sm text-ink-2">Which email</label>
                <select id="template_id" name="template_id" class="field mt-1" required>
                    @foreach ($templates as $template)
                        <option value="{{ $template->id }}">{{ $template->name }}</option>
                    @endforeach
                </select>
            </div>
            <button class="btn">Add step</button>
            <a href="{{ route('templates.create') }}" class="text-sm text-ink-2 underline">Write a new email</a>
        </div>
    </form>

    <div class="card mt-4 max-w-3xl p-4">
        <h2 class="font-semibold">What has happened</h2>
        <p class="mt-1 text-sm text-ink-2">
            Waiting {{ (int) ($stats['pending'] ?? 0) }} · Sent {{ (int) ($stats['sent'] ?? 0) }} · Skipped {{ (int) ($stats['skipped'] ?? 0) }} · Failed {{ (int) ($stats['failed'] ?? 0) }}
        </p>
        @if ($recent->isNotEmpty())
            <table class="data-table mt-3">
                <thead><tr><th>Store</th><th>Email</th><th>Due</th><th>Result</th></tr></thead>
                <tbody>
                @foreach ($recent as $run)
                    <tr>
                        <td>{{ $run->shop?->displayName() }}</td>
                        <td class="text-ink-2">{{ $run->step?->template?->name }}</td>
                        <td class="whitespace-nowrap text-ink-2">{{ $run->run_at->diffForHumans() }}</td>
                        <td>{{ ucfirst($run->status) }}@if ($run->error)<div class="text-xs text-muted">{{ $run->error }}</div>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>

    <form method="POST" action="{{ route('automations.destroy', $automation) }}" class="mt-4" onsubmit="return confirm('Delete this automation and its queue?')">
        @csrf @method('DELETE')
        <button class="text-sm text-ink-2 hover:text-ink">Delete this automation</button>
    </form>
</x-layout>
