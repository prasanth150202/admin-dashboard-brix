{{-- Event checkboxes for a webhook. "All events" overrides the rest. --}}
<fieldset x-data="{ all: @js(in_array('*', $selected, true)) }">
    <legend class="text-sm font-medium">Events</legend>
    <label class="mt-2 flex items-center gap-2 text-sm">
        <input type="checkbox" name="events[]" value="*" x-model="all" @checked(in_array('*', $selected, true))>
        <span>All events, including ones added later</span>
    </label>
    <div class="mt-2 grid gap-x-6 gap-y-1.5 sm:grid-cols-2" x-show="! all">
        @foreach ($events as $event => $label)
            <label class="flex items-start gap-2 text-sm" for="{{ $prefix }}-{{ $event }}">
                <input type="checkbox" id="{{ $prefix }}-{{ $event }}" name="events[]" value="{{ $event }}" class="mt-1" @checked(in_array($event, $selected, true))>
                <span><span class="num">{{ $event }}</span><span class="block text-xs text-ink-2">{{ $label }}</span></span>
            </label>
        @endforeach
    </div>
</fieldset>
