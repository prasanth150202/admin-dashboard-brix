<x-layout title="Settings">
    <h1 class="text-xl font-semibold">Settings</h1>

    <div class="mt-6 grid gap-4 lg:grid-cols-2">
        <section class="card p-4">
            <h2 class="font-semibold">Partner API connection</h2>
            <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
                <dt class="text-ink-2">Organization ID</dt><dd>{{ $orgId ?: '—' }}</dd>
                <dt class="text-ink-2">Access token</dt>
                <dd class="flex items-center gap-1.5">
                    <span class="h-2 w-2 rounded-full" style="background: {{ $configured ? 'var(--good)' : 'var(--critical)' }}"></span>
                    {{ $configured ? 'Set' : 'Missing' }}
                </dd>
                <dt class="text-ink-2">API version</dt><dd>{{ $apiVersion }}</dd>
                <dt class="text-ink-2">Backfill from</dt><dd>{{ $backfillFrom }}</dd>
                <dt class="text-ink-2">Payout schedule</dt><dd>{{ $schedule }}</dd>
            </dl>
            <p class="mt-3 text-xs text-ink-2">These come from <code>.env</code> on the server (<code>SHOPIFY_PARTNER_ORG_ID</code>, <code>SHOPIFY_PARTNER_API_TOKEN</code>). The token needs <b>View apps</b> and <b>View financials</b>.</p>
            <form method="POST" action="{{ route('settings.test') }}" class="mt-4">
                @csrf
                <button class="btn" @disabled(! $configured)>Test connection</button>
            </form>
        </section>

        <section class="card p-4">
            <h2 class="font-semibold">Sync</h2>
            <p class="mt-1 text-sm text-ink-2">Runs hourly via cron. An incremental sync re-reads the last {{ config('partner.overlap_days') }} days onward; a full sync re-reads everything since {{ $backfillFrom }}.</p>
            <div class="mt-4 flex flex-wrap gap-2">
                <form method="POST" action="{{ route('settings.sync') }}">
                    @csrf
                    <button class="btn btn-primary" @disabled(! $configured || $apps->isEmpty())>Sync now</button>
                </form>
                <form method="POST" action="{{ route('settings.sync') }}" onsubmit="return confirm('A full sync can take several minutes. Over SSH, `php artisan partner:sync --full` is safer. Run it here anyway?')">
                    @csrf
                    <input type="hidden" name="full" value="1">
                    <button class="btn" @disabled(! $configured || $apps->isEmpty())>Full resync</button>
                </form>
            </div>
        </section>
    </div>

    <section class="card mt-4 p-4">
        <h2 class="font-semibold">Apps</h2>
        <p class="mt-1 text-sm text-ink-2">The Partner API can't list your apps, so add each one by its app ID — the number in its Partner Dashboard URL (<code>…/apps/<b>1234567</b></code>).
            Use <b>Edit</b> to give an app a shorter name here, e.g. the name its chat sends (<code>Cart Ninja</code>); Shopify isn't changed.</p>

        <form method="POST" action="{{ route('settings.apps.store') }}" class="mt-4 flex flex-wrap items-start gap-2">
            @csrf
            <div>
                <input name="partner_app_id" value="{{ old('partner_app_id') }}" placeholder="App ID or URL" class="field w-64" aria-label="Partner app ID" required>
                @error('partner_app_id')<p class="mt-1 text-sm" style="color: var(--critical)">{{ $message }}</p>@enderror
            </div>
            <button class="btn btn-primary" @disabled(! $configured)>Add app</button>
        </form>

        <div class="mt-4 overflow-x-auto">
            <table class="data-table">
                <thead><tr><th>App</th><th>App ID</th><th class="r">Stores</th><th>Events synced to</th><th>Transactions synced to</th><th></th></tr></thead>
                <tbody>
                @forelse ($apps as $app)
                    <tr>
                        <td class="font-medium" x-data="{ editing: @js($errors->has('name') && old('rename_app') == $app->id) }">
                            <div x-show="! editing" class="flex items-center gap-2">
                                <span>{{ $app->name }}</span>
                                <button type="button" class="text-xs font-normal text-ink-2 underline hover:text-ink" x-on:click="editing = true; $nextTick(() => $refs.name.focus())">Edit</button>
                            </div>
                            <form x-show="editing" style="display: none" method="POST" action="{{ route('settings.apps.update', $app) }}" class="flex flex-wrap items-center gap-2">
                                @csrf @method('PATCH')
                                <input type="hidden" name="rename_app" value="{{ $app->id }}">
                                <input x-ref="name" name="name" value="{{ old('rename_app') == $app->id ? old('name') : $app->name }}" maxlength="190" required class="field w-56 py-1 text-sm" aria-label="App name" x-on:keydown.escape="editing = false">
                                <button class="btn btn-primary py-1 text-sm">Save</button>
                                <button type="button" class="text-sm font-normal text-ink-2 hover:text-ink" x-on:click="editing = false">Cancel</button>
                                @if (old('rename_app') == $app->id)
                                    @error('name')<p class="w-full text-sm font-normal" style="color: var(--critical)">{{ $message }}</p>@enderror
                                @endif
                            </form>
                        </td>
                        <td class="num text-ink-2">{{ $app->partner_app_id }}</td>
                        <td class="r">{{ number_format($app->installs_count) }}</td>
                        <td class="whitespace-nowrap">{{ $app->events_synced_until?->format('M j, Y H:i') ?? 'Never' }}</td>
                        <td class="whitespace-nowrap">{{ $app->transactions_synced_until?->format('M j, Y H:i') ?? 'Never' }}</td>
                        <td class="text-right">
                            <form method="POST" action="{{ route('settings.apps.destroy', $app) }}" onsubmit="return confirm(@js('Remove '.$app->name.' and all of its synced data?'))">
                                @csrf @method('DELETE')
                                <button class="text-sm text-ink-2 hover:text-ink">Remove</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-ink-2">No apps added yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section id="api-keys" class="card mt-4 p-4">
        <h2 class="font-semibold">API keys</h2>
        <p class="mt-1 text-sm text-ink-2">
            For the chatbot and anything else that calls the REST API at <code>{{ url('/api') }}</code>.
            Send the key as <code>Authorization: Bearer &lt;key&gt;</code>. Make one key per tool, so you can revoke one without breaking the others.
            Pick the app a key is for, and every chat and install sent with it is filed under that app.
        </p>

        @if ($new = session('new_api_key'))
            <div class="mt-4 rounded-lg border p-3" style="border-color: var(--good); background: var(--surface-2)" x-data="{ copied: false }">
                <p class="text-sm font-medium">New key “{{ $new['name'] }}” — copy it now. It won't be shown again.</p>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <code class="field num flex-1 select-all break-all" x-ref="key">{{ $new['token'] }}</code>
                    <button type="button" class="btn" x-on:click="navigator.clipboard.writeText($refs.key.textContent.trim()); copied = true; setTimeout(() => copied = false, 2000)">
                        <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
                    </button>
                </div>
            </div>
        @endif

        <form method="POST" action="{{ route('settings.api-keys.store') }}" class="mt-4 flex flex-wrap items-start gap-2">
            @csrf
            <div>
                <input name="name" value="{{ old('name') }}" placeholder="Name, e.g. Website chatbot" maxlength="120" required class="field w-64" aria-label="Key name">
                @error('name')<p class="mt-1 text-sm" style="color: var(--critical)">{{ $message }}</p>@enderror
            </div>
            <select name="partner_app_id" class="field" aria-label="App this key is for">
                <option value="">Not for one app</option>
                @foreach ($apps as $app)<option value="{{ $app->id }}" @selected(old('partner_app_id') == $app->id)>For {{ $app->name }}</option>@endforeach
            </select>
            <button class="btn btn-primary">Create key</button>
        </form>

        <div class="mt-4 overflow-x-auto">
            <table class="data-table">
                <thead><tr><th>Name</th><th>App</th><th>Key</th><th>Created</th><th>Last used</th><th></th></tr></thead>
                <tbody>
                @forelse ($apiKeys as $key)
                    <tr>
                        <td class="font-medium">{{ $key->name }}</td>
                        <td>
                            <form method="POST" action="{{ route('settings.api-keys.update', $key) }}">
                                @csrf @method('PATCH')
                                <select name="partner_app_id" class="field py-1 text-sm" aria-label="App for {{ $key->name }}" onchange="this.form.submit()">
                                    <option value="">Not for one app</option>
                                    @foreach ($apps as $app)<option value="{{ $app->id }}" @selected($key->partner_app_id === $app->id)>{{ $app->name }}</option>@endforeach
                                </select>
                            </form>
                        </td>
                        <td class="num text-ink-2">{{ $key->prefix }}…</td>
                        <td class="whitespace-nowrap">{{ short_date($key->created_at) }}@if ($key->creator)<span class="text-xs text-muted"> · {{ $key->creator->name }}</span>@endif</td>
                        <td class="whitespace-nowrap">{{ $key->last_used_at?->diffForHumans() ?? 'Never' }}</td>
                        <td class="text-right">
                            <form method="POST" action="{{ route('settings.api-keys.destroy', $key) }}" onsubmit="return confirm(@js('Revoke “'.$key->name.'”? Anything using it stops working immediately.'))">
                                @csrf @method('DELETE')
                                <button class="text-sm text-ink-2 hover:text-ink">Revoke</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-ink-2">No keys yet.@if (config('support.api_token')) The <code>SUPPORT_API_TOKEN</code> in .env also works.@endif</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section id="notifications" class="card mt-4 p-4">
        <h2 class="font-semibold">Support notifications</h2>
        <p class="mt-1 text-sm text-ink-2">
            Everyone here is emailed about new support messages: app chats (including ones the AI is answering), emails, the support form and team tickets.
            Messages are grouped per conversation, at most one email about every 2 minutes, with the new messages and a link to answer.
        </p>
        <form method="POST" action="{{ route('settings.notifications.save') }}" class="mt-4 flex flex-wrap items-start gap-2">
            @csrf @method('PUT')
            <div class="min-w-0 flex-1">
                <input name="emails" value="{{ old('emails', $notifyEmails) }}" placeholder="support@thebrix.io, priya@thebrix.io" class="field w-full" aria-label="Notification email addresses">
                @error('emails')<p class="mt-1 text-sm" style="color: var(--critical)">{{ $message }}</p>@enderror
                <p class="mt-1 text-xs text-muted">
                    Separate addresses with commas. Leave empty to turn notifications off.
                    @if (config('mail.default') === 'brevo')
                        Sent through Brevo from {{ config('mail.from.address') }}.
                    @else
                        Sent with the MAIL_* settings in .env ({{ config('mail.default') }}). To send through Brevo instead, set <code>MAIL_MAILER=brevo</code>.
                    @endif
                </p>
            </div>
            <button class="btn btn-primary">Save</button>
        </form>
        <form method="POST" action="{{ route('settings.notifications.test') }}" class="mt-2">
            @csrf
            <button class="btn" @disabled(! $notifyEmails)>Send test email</button>
        </form>
    </section>

    <section id="webhooks" class="card mt-4 p-4">
        <h2 class="font-semibold">Webhooks</h2>
        <p class="mt-1 text-sm text-ink-2">
            Send events to Zapier, Make, n8n, a CRM or your own server. Each one is a <code>POST</code> of JSON signed with the webhook's secret
            (<code>X-Brix-Signature: sha256=…</code>, an HMAC-SHA256 of the body). Failed sends are retried for about 8 hours.
        </p>

        @php
            $eventPicker = function (array $selected, string $prefix) use ($events) {
                return view('settings._events', ['events' => $events, 'selected' => $selected, 'prefix' => $prefix]);
            };
        @endphp

        <details class="mt-4 rounded-lg border border-line p-3" @if ($errors->hasAny(['url', 'events', 'name']) && ! old('webhook_id')) open @endif>
            <summary class="cursor-pointer text-sm font-medium">Add a webhook</summary>
            <form method="POST" action="{{ route('settings.webhooks.store') }}" class="mt-3 grid gap-3">
                @csrf
                <div class="flex flex-wrap gap-2">
                    <input name="name" value="{{ old('webhook_id') ? '' : old('name') }}" placeholder="Name, e.g. Zapier new installs" maxlength="120" required class="field w-64" aria-label="Webhook name">
                    <input name="url" type="url" value="{{ old('webhook_id') ? '' : old('url') }}" placeholder="https://hooks.zapier.com/…" required class="field min-w-0 flex-1" aria-label="Webhook URL">
                </div>
                @if (! old('webhook_id'))
                    @error('name')<p class="text-sm" style="color: var(--critical)">{{ $message }}</p>@enderror
                    @error('url')<p class="text-sm" style="color: var(--critical)">{{ $message }}</p>@enderror
                    @error('events')<p class="text-sm" style="color: var(--critical)">{{ $message }}</p>@enderror
                @endif
                {{ $eventPicker(old('webhook_id') ? ['app.installed'] : old('events', ['app.installed']), 'new') }}
                <div><button class="btn btn-primary">Add webhook</button></div>
            </form>
        </details>

        <div class="mt-4 grid gap-3">
            @forelse ($webhooks as $hook)
                <div class="rounded-lg border border-line p-3" x-data="{ secret: false }">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 font-medium">
                                <span class="h-2 w-2 rounded-full" style="background: {{ $hook->is_active ? 'var(--good)' : 'var(--muted)' }}"></span>
                                {{ $hook->name }}
                                @unless ($hook->is_active)<span class="text-xs font-normal text-muted">paused</span>@endunless
                                @if ($hook->failed_count)<a href="#deliveries" class="text-xs font-normal" style="color: var(--critical)">{{ $hook->failed_count }} failed</a>@endif
                            </div>
                            <div class="mt-0.5 break-all text-sm text-ink-2">{{ $hook->url }}</div>
                            <div class="mt-1 text-xs text-muted">
                                {{ $hook->events === ['*'] ? 'All events' : implode(', ', $hook->events) }}
                            </div>
                            <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                                <span class="text-ink-2">Secret</span>
                                <code class="num select-all break-all" x-show="secret" style="display: none">{{ $hook->secret }}</code>
                                <code class="num text-muted" x-show="! secret">whsec_••••••••</code>
                                <button type="button" class="text-ink-2 underline hover:text-ink" x-on:click="secret = ! secret" x-text="secret ? 'Hide' : 'Show'">Show</button>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <form method="POST" action="{{ route('settings.webhooks.test', $hook) }}">
                                @csrf
                                <button class="btn">Send test</button>
                            </form>
                            <form method="POST" action="{{ route('settings.webhooks.update', $hook) }}">
                                @csrf @method('PATCH')
                                <input type="hidden" name="is_active" value="{{ $hook->is_active ? 0 : 1 }}">
                                <button class="btn">{{ $hook->is_active ? 'Pause' : 'Turn on' }}</button>
                            </form>
                        </div>
                    </div>

                    <details class="mt-3" @if (old('webhook_id') == $hook->id) open @endif>
                        <summary class="cursor-pointer text-sm text-ink-2 hover:text-ink">Edit</summary>
                        <form method="POST" action="{{ route('settings.webhooks.update', $hook) }}" class="mt-3 grid gap-3">
                            @csrf @method('PATCH')
                            <input type="hidden" name="webhook_id" value="{{ $hook->id }}">
                            <div class="flex flex-wrap gap-2">
                                <input name="name" value="{{ old('webhook_id') == $hook->id ? old('name') : $hook->name }}" maxlength="120" required class="field w-64" aria-label="Webhook name">
                                <input name="url" type="url" value="{{ old('webhook_id') == $hook->id ? old('url') : $hook->url }}" required class="field min-w-0 flex-1" aria-label="Webhook URL">
                            </div>
                            @if (old('webhook_id') == $hook->id)
                                @foreach (['name', 'url', 'events'] as $field)
                                    @error($field)<p class="text-sm" style="color: var(--critical)">{{ $message }}</p>@enderror
                                @endforeach
                            @endif
                            {{ $eventPicker(old('webhook_id') == $hook->id ? old('events', []) : $hook->events, 'hook'.$hook->id) }}
                            <div class="flex flex-wrap items-center gap-2">
                                <button class="btn btn-primary">Save</button>
                            </div>
                        </form>
                        <div class="mt-3 flex flex-wrap gap-4 border-t border-line pt-3">
                            <form method="POST" action="{{ route('settings.webhooks.secret', $hook) }}" onsubmit="return confirm('Make a new signing secret? The receiver must be updated to the new one.')">
                                @csrf
                                <button class="text-sm text-ink-2 hover:text-ink">New secret</button>
                            </form>
                            <form method="POST" action="{{ route('settings.webhooks.destroy', $hook) }}" onsubmit="return confirm(@js('Delete the “'.$hook->name.'” webhook?'))">
                                @csrf @method('DELETE')
                                <button class="text-sm text-ink-2 hover:text-ink">Delete</button>
                            </form>
                        </div>
                    </details>
                </div>
            @empty
                <p class="text-sm text-ink-2">No webhooks yet.</p>
            @endforelse
        </div>
    </section>

    <section id="brevo" class="card mt-4 p-4">
        <h2 class="font-semibold">Brevo</h2>
        <p class="mt-1 text-sm text-ink-2">
            When an app reports an install (<code>POST /api/installs</code>), the merchant is added to Brevo, or updated if already there.
            The contact gets their name, email, phone (as SMS when it has a country code), store, Shopify plan, and the apps they have and pay for.
            Stores are kept on each installed app's list below and taken off it when they uninstall.
        </p>
        <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
            <dt class="text-ink-2">API key</dt>
            <dd class="flex items-center gap-1.5">
                <span class="h-2 w-2 rounded-full" style="background: {{ $brevoConfigured ? 'var(--good)' : 'var(--critical)' }}"></span>
                {{ $brevoConfigured ? 'Set' : 'Missing. Add BREVO_API_KEY to .env on the server.' }}
            </dd>
            <dt class="text-ink-2">List for every merchant</dt>
            <dd>{{ $brevoListId ? ($brevoLists[(int) $brevoListId] ?? '#'.$brevoListId) : 'None (optional, BREVO_LIST_ID in .env)' }}</dd>
        </dl>

        <form method="POST" action="{{ route('settings.brevo.save') }}" class="mt-4">
            @csrf @method('PUT')
            <div class="overflow-x-auto">
                <table class="data-table">
                    <thead><tr><th>App</th><th>Brevo list for stores with this app</th></tr></thead>
                    <tbody>
                    @forelse ($apps as $app)
                        <tr>
                            <td class="font-medium">{{ $app->name }}</td>
                            <td>
                                @if ($brevoLists)
                                    <select name="lists[{{ $app->id }}]" class="field" aria-label="Brevo list for {{ $app->name }}">
                                        <option value="">No list</option>
                                        @foreach ($brevoLists as $listId => $listName)
                                            <option value="{{ $listId }}" @selected($app->brevo_list_id == $listId)>{{ $listName }} (#{{ $listId }})</option>
                                        @endforeach
                                        @if ($app->brevo_list_id && ! isset($brevoLists[$app->brevo_list_id]))
                                            <option value="{{ $app->brevo_list_id }}" selected>#{{ $app->brevo_list_id }}</option>
                                        @endif
                                    </select>
                                @else
                                    <input name="lists[{{ $app->id }}]" value="{{ $app->brevo_list_id }}" inputmode="numeric" placeholder="List ID" class="field w-32" aria-label="Brevo list ID for {{ $app->name }}">
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="2" class="text-ink-2">Add an app above first.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @error('lists.*')<p class="mt-1 text-sm" style="color: var(--critical)">{{ $message }}</p>@enderror
            <div class="mt-3 flex flex-wrap gap-2">
                <button class="btn btn-primary" @disabled($apps->isEmpty())>Save lists</button>
            </div>
        </form>

        <div class="mt-4 flex flex-wrap gap-2 border-t border-line pt-4">
            <form method="POST" action="{{ route('settings.brevo.test') }}">
                @csrf
                <button class="btn" @disabled(! $brevoConfigured)>Test connection</button>
            </form>
            <form method="POST" action="{{ route('settings.brevo.push') }}" onsubmit="return confirm('Send every store that has an email to Brevo now?')">
                @csrf
                <button class="btn" @disabled(! $brevoConfigured)>Send all stores to Brevo</button>
            </form>
        </div>
    </section>

    <section id="deliveries" class="card mt-4 p-4">
        <h2 class="font-semibold">Recent deliveries</h2>
        <p class="mt-1 text-sm text-ink-2">The last 25 webhook calls and Brevo updates.</p>
        <div class="mt-3 overflow-x-auto">
            <table class="data-table">
                <thead><tr><th>When</th><th>Event</th><th>To</th><th>Result</th><th class="r">Tries</th><th>Details</th><th></th></tr></thead>
                <tbody>
                @forelse ($deliveries as $delivery)
                    <tr>
                        <td class="whitespace-nowrap">{{ $delivery->created_at->format('M j, H:i') }}</td>
                        <td class="num whitespace-nowrap">{{ $delivery->event }}</td>
                        <td>{{ $delivery->targetLabel() }}</td>
                        <td class="whitespace-nowrap">
                            <span class="inline-flex items-center gap-1.5">
                                <span class="h-2 w-2 rounded-full" style="background: {{ ['sent' => 'var(--good)', 'failed' => 'var(--critical)'][$delivery->status] ?? 'var(--warning)' }}"></span>
                                {{ ['sent' => 'Sent', 'failed' => 'Failed', 'pending' => $delivery->attempts ? 'Retrying' : 'Queued'][$delivery->status] }}
                                @if ($delivery->response_code)<span class="text-xs text-muted">{{ $delivery->response_code }}</span>@endif
                            </span>
                        </td>
                        <td class="r">{{ $delivery->attempts }}</td>
                        <td class="text-xs text-ink-2">
                            {{ $delivery->error ? \Illuminate\Support\Str::limit($delivery->error, 160) : '' }}
                            @if ($delivery->status === 'pending' && $delivery->next_attempt_at)<div class="text-muted">Next try {{ $delivery->next_attempt_at->diffForHumans() }}</div>@endif
                        </td>
                        <td class="text-right">
                            @if ($delivery->status !== 'sent' && ($delivery->target === 'brevo' || $delivery->webhook))
                                <form method="POST" action="{{ route('settings.deliveries.retry', $delivery) }}">
                                    @csrf
                                    <button class="text-sm text-ink-2 hover:text-ink">Retry now</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-ink-2">Nothing sent yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="card mt-4 p-4">
        <h2 class="font-semibold">Recent syncs</h2>
        <div class="mt-3 overflow-x-auto">
            <table class="data-table">
                <thead><tr><th>Started</th><th>Trigger</th><th>Mode</th><th>Result</th><th class="r">Events</th><th class="r">Transactions</th><th>Message</th></tr></thead>
                <tbody>
                @forelse ($runs as $run)
                    <tr>
                        <td class="whitespace-nowrap">{{ $run->started_at->format('M j, H:i') }}</td>
                        <td>{{ $run->trigger }}</td>
                        <td>{{ $run->mode }}</td>
                        <td class="whitespace-nowrap">
                            <span class="inline-flex items-center gap-1.5">
                                <span class="h-2 w-2 rounded-full" style="background: {{ ['ok' => 'var(--good)', 'failed' => 'var(--critical)'][$run->status] ?? 'var(--warning)' }}"></span>{{ $run->status }}
                            </span>
                        </td>
                        <td class="r">{{ number_format($run->events_fetched) }}</td>
                        <td class="r">{{ number_format($run->transactions_fetched) }}</td>
                        <td class="text-ink-2 whitespace-pre-line text-xs">{{ $run->message }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-ink-2">No syncs yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
</x-layout>
