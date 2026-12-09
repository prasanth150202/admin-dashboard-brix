<x-layout title="Email templates">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-xl font-semibold">Email templates</h1>
            <p class="mt-1 text-sm text-ink-2">The emails your automations send. Change the text here and every email sent from then on uses it.</p>
        </div>
        <a href="{{ route('templates.create') }}" class="btn">New template</a>
    </div>

    <div class="card mt-6 overflow-x-auto">
        <table class="data-table">
            <thead><tr><th>Name</th><th>Subject</th><th class="r">Used in steps</th><th>Last edited</th><th></th></tr></thead>
            <tbody>
            @forelse ($templates as $template)
                <tr>
                    <td class="font-medium"><a href="{{ route('templates.edit', $template) }}" class="hover:underline">{{ $template->name }}</a></td>
                    <td class="text-ink-2">{{ $template->subject }}</td>
                    <td class="r">{{ $template->steps_count }}</td>
                    <td class="whitespace-nowrap text-ink-2">{{ $template->updated_at->diffForHumans() }}</td>
                    <td class="text-right"><a href="{{ route('templates.edit', $template) }}" class="text-sm hover:underline">View and edit</a></td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-ink-2">No templates yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <p class="mt-4 text-sm text-ink-2">Next: <a href="{{ route('automations.index') }}" class="underline">Automations</a> decide when each template is sent.</p>
</x-layout>
