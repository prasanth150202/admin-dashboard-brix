<x-layout title="Automations">
    <h1 class="text-xl font-semibold">Automations</h1>
    <p class="mt-1 text-sm text-ink-2">Set up a series of emails that goes out when a store installs an app, one step after another. A new automation is <b>off</b> until you switch it on, and it only covers stores that install after that.</p>

    @if ($errors->any())
        <div class="card mt-4 px-4 py-3 text-sm" role="alert">{{ $errors->first() }}</div>
    @endif
    @if ($missing = \App\Services\Automation\Automations::missingSettings())
        <div class="card mt-4 px-4 py-3 text-sm" role="status">
            <b>These emails use their own mail account, and it isn't set up yet.</b> Add {{ implode(' and ', $missing) }} to <code>.env</code> on the server. Until then nothing is sent and due emails wait in the queue. This is separate from the support mail.
        </div>
    @endif

    <div class="card mt-6 overflow-x-auto">
        <table class="data-table">
            <thead><tr><th>Automation</th><th>Starts when</th><th>Steps</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse ($automations as $automation)
                <tr>
                    <td class="font-medium"><a href="{{ route('automations.show', $automation) }}" class="hover:underline">{{ $automation->name }}</a></td>
                    <td class="text-ink-2">{{ \App\Models\EmailAutomation::TRIGGERS[$automation->trigger] ?? $automation->trigger }}
                        <div class="text-xs text-muted">{{ $automation->app?->name ?? 'Any app' }}</div></td>
                    <td class="text-ink-2">
                        @forelse ($automation->steps as $step)
                            <div>{{ $loop->iteration }}. {{ $step->template->name }} <span class="text-xs text-muted">· {{ $step->delayLabel() }}</span></div>
                        @empty
                            <span class="text-muted">No steps</span>
                        @endforelse
                    </td>
                    <td>@if ($automation->is_active)<span class="text-good">On</span>@else<span class="text-muted">Off</span>@endif</td>
                    <td class="text-right"><a href="{{ route('automations.show', $automation) }}" class="text-sm hover:underline">Open</a></td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-ink-2">No automations yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <form method="POST" action="{{ route('automations.store') }}" class="card mt-4 max-w-2xl p-4">
        @csrf
        <h2 class="font-semibold">New automation</h2>
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <div>
                <label for="name" class="block text-sm text-ink-2">Name</label>
                <input id="name" name="name" value="{{ old('name') }}" required maxlength="190" class="field mt-1 w-full" placeholder="e.g. Onboarding series">
            </div>
            <div>
                <label for="partner_app_id" class="block text-sm text-ink-2">For which app</label>
                <select id="partner_app_id" name="partner_app_id" class="field mt-1 w-full">
                    <option value="">Any app</option>
                    @foreach ($apps as $app)
                        <option value="{{ $app->id }}" @selected((string) old('partner_app_id') === (string) $app->id)>{{ $app->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <button class="btn mt-4">Create</button>
    </form>
    <p class="mt-4 text-sm text-ink-2">Write or change the emails in <a href="{{ route('templates.index') }}" class="underline">Email templates</a>.</p>
</x-layout>
