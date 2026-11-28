<x-layout title="Chats">
<script>
    // The chat inbox. Polls /chats/feed every few seconds while the tab is visible.
    window.chatInbox = (selected) => ({
        filter: 'active', q: '', chats: [], waiting: 0,
        current: selected, ticket: null, bubbles: [], after: 0,
        draft: '', internal: false, email: false, sending: false, error: '', loading: false,
        buttons: [], // link buttons on the reply: [{ label, url }]
        replyAs: (() => { try { return localStorage.getItem('chats.replyAs') || @js(auth()->user()->name); } catch (e) { return @js(auth()->user()->name); } })(),
        saveReplyAs() { try { localStorage.setItem('chats.replyAs', this.replyAs.trim()); } catch (e) {} },

        cleanButtons(list) { return list.map((b) => ({ label: b.label.trim(), url: b.url.trim() })).filter((b) => b.label && b.url); },

        // Quick replies: saved answers put into the box (not sent) so they can be edited first.
        quick: @js($quickReplies), managing: false, qForm: null,
        useQuick(q) {
            const who = this.ticket && this.ticket.who && ! this.ticket.who.includes('@') ? this.ticket.who.trim().split(/\s+/)[0] : 'there';
            const text = q.body
                .replaceAll('{name}', who.charAt(0).toUpperCase() + who.slice(1).toLowerCase())
                .replaceAll('{store}', this.ticket ? this.ticket.title : 'your store')
                .replaceAll('{agent}', this.replyAs.trim() || @js(auth()->user()->name));
            this.internal = false;
            this.draft = this.draft.trim() ? this.draft.trimEnd() + '\n\n' + text : text;
            (q.buttons || []).forEach((b) => { if (this.buttons.length < 3) this.buttons.push({ ...b }); });
            this.$nextTick(() => { const c = this.$refs.composer; if (c) { c.focus(); c.setSelectionRange(c.value.length, c.value.length); } });
        },
        editQuick(q) {
            const b = (q && q.buttons && q.buttons[0]) || { label: '', url: '' };
            this.qForm = { id: q ? q.id : null, title: q ? q.title : '', body: q ? q.body : '', btnLabel: b.label, btnUrl: b.url };
        },
        async saveQuick() {
            const f = this.qForm;
            const data = { title: f.title, body: f.body, buttons: this.cleanButtons([{ label: f.btnLabel, url: f.btnUrl }]) };
            try {
                const res = f.id
                    ? await this.call('PATCH', @js(url('/chats/quick-replies')) + '/' + f.id, data)
                    : await this.call('POST', @js(route('chats.quick-replies.store')), data);
                const i = this.quick.findIndex((q) => q.id === res.reply.id);
                i >= 0 ? this.quick.splice(i, 1, res.reply) : this.quick.push(res.reply);
                this.qForm = null;
            } catch (e) { this.error = e.message; }
        },
        async deleteQuick(q) {
            if (! confirm(`Delete the “${q.title}” quick reply for everyone?`)) return;
            try {
                await this.call('DELETE', @js(url('/chats/quick-replies')) + '/' + q.id, {});
                this.quick = this.quick.filter((x) => x.id !== q.id);
                this.qForm = null;
            } catch (e) { this.error = e.message; }
        },

        init() {
            this.load();
            setInterval(() => { if (! document.hidden) this.load(); }, 4000);
            document.addEventListener('visibilitychange', () => { if (! document.hidden) this.load(); });
        },

        async load() {
            if (this.loading) return;
            this.loading = true;
            const want = this.current;
            const params = new URLSearchParams({ filter: this.filter, q: this.q });
            if (want) { params.set('ticket', want); params.set('after', this.after); }
            try {
                const res = await fetch(@js(route('chats.feed')) + '?' + params, { headers: { Accept: 'application/json' } });
                if (res.status === 401 || res.status === 419) { location.reload(); return; }
                const data = await res.json();
                this.chats = data.chats;
                this.waiting = data.waiting;
                document.title = (data.waiting ? `(${data.waiting}) ` : '') + 'Chats · Brix Partner Dashboard';
                if (want && want === this.current && data.thread) {
                    this.ticket = data.thread.ticket;
                    this.add(data.thread.bubbles);
                }
            } catch (e) { /* offline for a moment: the next poll catches up */ }
            this.loading = false;
        },

        add(list) {
            const seen = new Set(this.bubbles.map((b) => b.key));
            const fresh = list.filter((b) => ! seen.has(b.key));
            if (! fresh.length) return;
            const box = this.$refs.thread;
            const atBottom = ! box || box.scrollHeight - box.scrollTop - box.clientHeight < 120;
            this.bubbles.push(...fresh);
            this.after = Math.max(this.after, ...fresh.map((b) => b.id));
            if (atBottom) this.$nextTick(() => this.scrollDown());
        },

        scrollDown() { const box = this.$refs.thread; if (box) box.scrollTop = box.scrollHeight; },

        open(id) {
            if (id === this.current) return;
            this.current = id; this.ticket = null; this.bubbles = []; this.after = 0; this.error = '';
            history.replaceState(null, '', '?ticket=' + id);
            this.load().then(() => { this.scrollDown(); this.$refs.composer?.focus(); });
        },

        back() { this.current = null; this.ticket = null; history.replaceState(null, '', location.pathname); },

        async send() {
            const body = this.draft.trim();
            if (! body || this.sending) return;
            this.sending = true; this.error = '';
            try {
                const res = await this.call('POST', @js(url('/chats')) + '/' + this.current + '/messages', { body, internal: this.internal, email: this.email, as: this.replyAs.trim(), buttons: this.internal ? [] : this.cleanButtons(this.buttons) });
                this.draft = ''; this.internal = false; this.buttons = [];
                this.add(res.bubbles);
                this.$nextTick(() => this.scrollDown());
                this.load();
            } catch (e) { this.error = e.message; }
            this.sending = false;
            this.$refs.composer?.focus();
        },

        async set(field, value) {
            try {
                await this.call('PATCH', @js(url('/chats')) + '/' + this.current, { [field]: value === '' ? null : (field === 'status' ? value : Number(value)) });
                this.load();
            } catch (e) { this.error = e.message; }
        },

        async call(method, url, data) {
            const res = await fetch(url, {
                method,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) },
                body: JSON.stringify(data),
            });
            const json = await res.json().catch(() => ({}));
            if (! res.ok) throw new Error(json.message || 'Could not save. Try again.');
            return json;
        },

        time(iso) { return iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : ''; },
        ago(iso) {
            if (! iso) return '';
            const s = (Date.now() - new Date(iso)) / 1000;
            if (s < 60) return 'now';
            if (s < 3600) return Math.floor(s / 60) + 'm';
            if (s < 86400) return Math.floor(s / 3600) + 'h';
            return new Date(iso).toLocaleDateString([], { month: 'short', day: 'numeric' });
        },
        day(i) {
            const d = (b) => b && b.at ? new Date(b.at).toDateString() : '';
            if (i > 0 && d(this.bubbles[i]) === d(this.bubbles[i - 1])) return '';
            const at = this.bubbles[i].at ? new Date(this.bubbles[i].at) : null;
            if (! at) return '';
            return at.toDateString() === new Date().toDateString() ? 'Today' : at.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' });
        },
    });
</script>

<div x-data="chatInbox(@js($selected))" class="-mx-4 -my-6 flex h-[calc(100dvh-7.5rem)] overflow-hidden border-line bg-surface sm:-mx-6 lg:-mx-8 lg:-my-8 lg:h-dvh">
    {{-- Conversation list --}}
    <section class="flex w-full flex-col border-line lg:w-80 lg:shrink-0 lg:border-r" :class="current ? 'hidden lg:flex' : 'flex'">
        <div class="border-b border-line p-3">
            <div class="flex items-center justify-between gap-2">
                <h1 class="text-lg font-semibold">Chats</h1>
                <span x-show="waiting" style="display: none" class="rounded-full px-2 py-0.5 text-xs font-medium" style="background: var(--accent); color: var(--accent-ink)" x-text="waiting + ' waiting'"></span>
            </div>
            <input type="search" x-model.debounce.300ms="q" @input.debounce.300ms="load()" placeholder="Search store, name, email" class="field mt-2 w-full" aria-label="Search chats">
            <div class="mt-2 flex gap-1 overflow-x-auto whitespace-nowrap text-sm">
                @foreach (['active' => 'Open', 'waiting' => 'Needs reply', 'ai' => 'AI', 'resolved' => 'Resolved', 'all' => 'All'] as $value => $label)
                    <button type="button" class="rounded-md px-2 py-1" :class="filter === '{{ $value }}' ? 'bg-surface-2 font-medium text-ink' : 'text-ink-2 hover:text-ink'" @click="filter = '{{ $value }}'; load()">{{ $label }}</button>
                @endforeach
            </div>
        </div>
        <div class="flex-1 overflow-y-auto">
            <template x-for="c in chats" :key="c.id">
                <button type="button" @click="open(c.id)" class="flex w-full gap-3 border-b border-line px-3 py-3 text-left hover:bg-surface-2" :class="c.id === current && 'bg-surface-2'">
                    <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full" :style="c.waiting ? 'background: var(--accent)' : (c.status === 'resolved' ? 'background: var(--line)' : 'background: transparent')"></span>
                    <span class="min-w-0 flex-1">
                        <span class="flex items-baseline justify-between gap-2">
                            <span class="flex min-w-0 items-center gap-1.5">
                                <span class="truncate" :class="c.waiting ? 'font-semibold' : 'font-medium'" x-text="c.title"></span>
                                <span x-show="c.ai" class="shrink-0 rounded px-1 text-[10px] font-medium uppercase tracking-wide text-ink-2" style="border: 1px solid var(--line)">AI</span>
                            </span>
                            <span class="shrink-0 text-xs text-muted" x-text="ago(c.at)"></span>
                        </span>
                        <span class="block truncate text-xs text-ink-2" x-text="[c.app, c.who].filter(Boolean).join(' · ')"></span>
                        <span class="mt-0.5 block truncate text-sm" :class="c.waiting ? 'text-ink' : 'text-ink-2'" x-text="({ team: 'You: ', ai: 'AI: ' }[c.last_from] || '') + c.preview"></span>
                    </span>
                </button>
            </template>
            <p x-show="! chats.length" class="p-6 text-center text-sm text-ink-2">No chats here. Chats arrive when a merchant asks for a person in an app.</p>
        </div>
    </section>

    {{-- Conversation --}}
    <section class="min-w-0 flex-1 flex-col" :class="current ? 'flex' : 'hidden lg:flex'">
        <template x-if="! current">
            <div class="m-auto p-6 text-center text-sm text-ink-2">Pick a chat on the left.</div>
        </template>

        <template x-if="current">
            <div class="flex min-h-0 flex-1 flex-col">
                <header class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-4 py-3">
                    <button type="button" class="text-ink-2 hover:text-ink lg:hidden" @click="back()" aria-label="Back to chats">←</button>
                    <div class="min-w-0 flex-1">
                        <div class="truncate font-semibold" x-text="ticket ? ticket.title : '…'"></div>
                        <div class="truncate text-xs text-ink-2">
                            <span x-text="ticket ? [ticket.who, ticket.email, ticket.domain].filter(Boolean).filter((v, i, a) => a.indexOf(v) === i).join(' · ') : ''"></span>
                            <template x-if="ticket && ticket.store_url"><a :href="ticket.store_url" class="ml-1 underline">Store</a></template>
                            <template x-if="ticket"><a :href="ticket.ticket_url" class="ml-1 underline" x-text="ticket.number"></a></template>
                        </div>
                    </div>
                    <template x-if="ticket">
                        <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto">
                            <span x-show="ticket.ai" class="text-xs text-ink-2">The AI is answering. Your reply takes over.</span>
                            <select class="field py-1 text-sm" aria-label="App" :value="ticket.app_id ?? ''" @change="set('partner_app_id', $event.target.value)">
                                <option value="">No app</option>
                                @foreach ($apps as $app)<option value="{{ $app->id }}">{{ $app->name }}</option>@endforeach
                            </select>
                            <select class="field py-1 text-sm" aria-label="Assignee" :value="ticket.assignee_id ?? ''" @change="set('assignee_id', $event.target.value)">
                                <option value="">Unassigned</option>
                                @foreach ($users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach
                            </select>
                            <button type="button" class="btn py-1 text-sm" x-show="ticket.status !== 'resolved'" @click="set('status', 'resolved')">Resolve</button>
                            <button type="button" class="btn py-1 text-sm" x-show="ticket.status === 'resolved'" @click="set('status', 'open')">Reopen</button>
                        </div>
                    </template>
                </header>

                <div x-ref="thread" class="flex-1 space-y-2 overflow-y-auto px-4 py-4" style="background: var(--surface-2)">
                    <template x-for="(b, i) in bubbles" :key="b.key">
                        <div>
                            <div x-show="day(i)" class="my-3 text-center text-xs text-muted" x-text="day(i)"></div>

                            <template x-if="b.kind === 'note'">
                                <div class="mx-auto max-w-md text-center text-xs text-ink-2" x-text="b.body"></div>
                            </template>

                            <template x-if="b.kind !== 'note'">
                                <div class="flex" :class="b.kind === 'team' || b.kind === 'internal' ? 'justify-end' : 'justify-start'">
                                    <div class="max-w-[78%]">
                                        <div class="mb-0.5 px-1 text-xs text-muted" :class="(b.kind === 'team' || b.kind === 'internal') && 'text-right'"
                                             x-text="b.kind === 'ai' ? 'AI assistant' : (b.kind === 'internal' ? 'Internal note · ' + b.author : b.author)"></div>
                                        <div class="whitespace-pre-wrap break-words rounded-2xl px-3.5 py-2 text-sm"
                                             :class="{
                                                 'rounded-bl-md bg-surface': b.kind === 'merchant',
                                                 'rounded-bl-md border border-line bg-surface text-ink-2': b.kind === 'ai',
                                                 'rounded-br-md': b.kind === 'team' || b.kind === 'internal',
                                             }"
                                             :style="b.kind === 'team' ? 'background: var(--accent); color: var(--accent-ink)' : (b.kind === 'internal' ? 'background: color-mix(in srgb, var(--warning) 22%, var(--surface)); border: 1px dashed var(--warning)' : '')"
                                             x-text="b.body"></div>
                                        <div class="mt-1.5 flex flex-wrap justify-end gap-1.5" x-show="b.buttons && b.buttons.length">
                                            <template x-for="(btn, j) in (b.buttons || [])" :key="j">
                                                <a :href="btn.url" target="_blank" rel="noopener noreferrer" class="rounded-full border border-line bg-surface px-3 py-1 text-xs font-medium hover:bg-surface-2" x-text="btn.label + ' ↗'"></a>
                                            </template>
                                        </div>
                                        <div class="mt-0.5 px-1 text-[11px] text-muted" :class="(b.kind === 'team' || b.kind === 'internal') && 'text-right'" x-text="time(b.at)"></div>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>

                <form class="border-t border-line p-3" @submit.prevent="send()">
                    <p x-show="error" x-text="error" class="mb-2 text-sm" style="color: var(--critical)"></p>

                    {{-- Quick replies --}}
                    <div class="mb-2 flex items-center gap-1.5 overflow-x-auto pb-1" x-show="! managing">
                        <template x-for="q in quick" :key="q.id">
                            <button type="button" class="shrink-0 rounded-full border border-line bg-surface px-3 py-1 text-xs hover:bg-surface-2" :title="q.body" @click="useQuick(q)" x-text="q.title"></button>
                        </template>
                        <button type="button" class="shrink-0 px-2 py-1 text-xs text-ink-2 underline hover:text-ink" @click="managing = true; qForm = null" x-text="quick.length ? 'Edit' : '+ Add quick reply'"></button>
                    </div>

                    <div x-show="managing" style="display: none" class="mb-3 rounded-lg border border-line p-3">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-sm font-medium">Quick replies</span>
                            <button type="button" class="text-xs text-ink-2 hover:text-ink" @click="managing = false; qForm = null">Done</button>
                        </div>
                        <p class="mt-1 text-xs text-muted">Shared with the whole team. <code>{name}</code> = the merchant's first name, <code>{store}</code> = the store, <code>{agent}</code> = your Reply as name.</p>
                        <div class="mt-2 max-h-48 space-y-1 overflow-y-auto" x-show="! qForm">
                            <template x-for="q in quick" :key="q.id">
                                <div class="flex items-start justify-between gap-3 rounded-md px-2 py-1.5 hover:bg-surface-2">
                                    <div class="min-w-0">
                                        <div class="text-sm font-medium"><span x-text="q.title"></span><span x-show="q.buttons && q.buttons.length" class="ml-1 text-xs font-normal text-muted" x-text="'· button: ' + (q.buttons && q.buttons[0] ? q.buttons[0].label : '')"></span></div>
                                        <div class="truncate text-xs text-ink-2" x-text="q.body"></div>
                                    </div>
                                    <div class="flex shrink-0 gap-3 text-xs">
                                        <button type="button" class="text-ink-2 hover:text-ink" @click="editQuick(q)">Edit</button>
                                        <button type="button" class="text-ink-2 hover:text-ink" @click="deleteQuick(q)">Delete</button>
                                    </div>
                                </div>
                            </template>
                            <button type="button" class="btn mt-1 py-1 text-xs" @click="editQuick(null)">+ New quick reply</button>
                        </div>
                        <div class="mt-2 grid gap-2" x-show="qForm">
                            <template x-if="qForm">
                                <div class="grid gap-2">
                                    <input x-model="qForm.title" maxlength="60" placeholder="Button text, e.g. Fixed" class="field text-sm" aria-label="Quick reply button text">
                                    <textarea x-model="qForm.body" rows="3" maxlength="5000" placeholder="The message, e.g. Hi {name}, all fixed now!" class="field text-sm" aria-label="Quick reply message"></textarea>
                                    <div class="flex flex-wrap gap-2">
                                        <input x-model="qForm.btnLabel" maxlength="40" placeholder="Button text (optional), e.g. Schedule a call" class="field w-56 text-sm" aria-label="Quick reply button text on the message">
                                        <input x-model="qForm.btnUrl" type="url" maxlength="2000" placeholder="Button link, e.g. https://calendly.com/…" class="field min-w-0 flex-1 text-sm" aria-label="Quick reply button link">
                                    </div>
                                    <div class="flex gap-2">
                                        <button type="button" class="btn btn-primary py-1 text-xs" :disabled="! qForm.title.trim() || ! qForm.body.trim()" @click="saveQuick()">Save</button>
                                        <button type="button" class="btn py-1 text-xs" @click="qForm = null">Cancel</button>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>

                    <div class="flex items-end gap-2">
                        <textarea x-ref="composer" x-model="draft" rows="2" maxlength="20000"
                                  @keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); send(); }"
                                  :placeholder="internal ? 'Internal note, only the team sees it' : 'Reply to the merchant (Enter to send, Shift+Enter for a new line)'"
                                  class="field min-h-[2.75rem] flex-1 resize-none" :style="internal && 'border-style: dashed; border-color: var(--warning)'" aria-label="Message"></textarea>
                        <button class="btn btn-primary" :disabled="sending || ! draft.trim()" x-text="sending ? 'Sending…' : (internal ? 'Add note' : 'Send')">Send</button>
                    </div>
                    <div class="mt-2 grid gap-1.5" x-show="buttons.length && ! internal">
                        <template x-for="(b, i) in buttons" :key="i">
                            <div class="flex flex-wrap items-center gap-2">
                                <input x-model="b.label" maxlength="40" placeholder="Button text, e.g. Schedule a call" class="field w-52 px-2 py-1 text-xs" aria-label="Button text">
                                <input x-model="b.url" type="url" maxlength="2000" placeholder="https://calendly.com/…" class="field min-w-0 flex-1 px-2 py-1 text-xs" aria-label="Button link">
                                <button type="button" class="text-xs text-ink-2 hover:text-ink" @click="buttons.splice(i, 1)" aria-label="Remove button">Remove</button>
                            </div>
                        </template>
                    </div>
                    <div class="mt-2 flex flex-wrap items-center gap-4 text-xs text-ink-2">
                        <button type="button" class="underline hover:text-ink" x-show="! internal && buttons.length < 3" @click="buttons.push({ label: '', url: '' })">+ Add button</button>
                        <label class="flex items-center gap-1.5" x-show="! internal">
                            Reply as
                            <input x-model="replyAs" @change="saveReplyAs()" maxlength="80" placeholder="Your name" class="field w-40 px-2 py-0.5 text-xs" aria-label="Name the merchant sees">
                        </label>
                        <label class="flex items-center gap-1.5"><input type="checkbox" x-model="internal"> Internal note</label>
                        <label class="flex items-center gap-1.5" x-show="! internal && ticket && ticket.email"><input type="checkbox" x-model="email"> Also email the merchant</label>
                    </div>
                </form>
            </div>
        </template>
    </section>
</div>
</x-layout>
