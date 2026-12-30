<x-layout title="Yearly report">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-xl font-semibold">Yearly report</h1>
            <p class="mt-1 text-sm text-ink-2">Revenue, stores and published apps, {{ $from->format('M Y') }} – {{ $to->format('M Y') }}.</p>
        </div>
        <form method="GET" class="flex items-center gap-2">
            <label for="year" class="text-sm text-ink-2">Period</label>
            <select id="year" name="year" class="field" onchange="this.form.submit()">
                <option value="">Last 12 months</option>
                @foreach ($years as $option)
                    <option value="{{ $option }}" @selected($year === $option)>{{ $option }}</option>
                @endforeach
            </select>
            <noscript><button class="btn">Apply</button></noscript>
        </form>
    </div>

    @if ($listed === null)
        <div class="card mt-6 px-4 py-3 text-sm" role="status">The Shopify App Store could not be read, so published apps are missing. Reload in 10 minutes to try again.</div>
    @endif

    <div class="mt-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <x-stat label="Net revenue" :value="money($net)" :hint="'After Shopify’s fee, from '.money($gross).' gross'" />
        <x-stat label="Active stores now" :value="number_format($activeStores)" hint="With any app installed" />
        <x-stat label="Paying stores now" :value="number_format($payingStores)" hint="On an active paid plan" />
        <x-stat label="Published apps" :value="$listed ? $listed->count() : 'Unavailable'" :hint="$listed ? $launched.' launched in this period' : null" />
    </div>

    <div class="mt-8 grid gap-4 xl:grid-cols-2">
        <x-chart title="Net revenue by month" :spec="$revenueChart" />
        <x-chart title="Installs and uninstalls by month" :spec="$installChart" />
    </div>

    <section class="card mt-6">
        <div class="px-4 pt-4">
            <h2 class="text-sm font-semibold">Revenue and stores by app</h2>
            <p class="mt-0.5 text-xs text-ink-2">A store using several apps is counted once for each, so store rows can add up to more than the totals above</p>
        </div>
        <div class="mt-2 overflow-x-auto">
            <table class="data-table">
                <thead>
                <tr>
                    <th>App</th>
                    <th class="r">Net revenue in period</th>
                    <th class="r">Active now</th>
                    <th class="r">Paying now</th>
                    <th class="r">Installs in period</th>
                    <th class="r">Uninstalls in period</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($apps as $app)
                    <tr>
                        <td class="font-medium"><a href="{{ route('overview', ['app' => $app->id]) }}" class="hover:underline">{{ $app->name }}</a></td>
                        <td class="r">{{ money($app->period_net) }}</td>
                        <td class="r">{{ number_format($app->active) }}</td>
                        <td class="r">{{ number_format($app->paying) }}</td>
                        <td class="r">{{ number_format($app->period_installs) }}</td>
                        <td class="r">{{ number_format($app->period_uninstalls) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-ink-2">No apps yet. <a href="{{ route('settings') }}" class="underline">Add one in Settings</a>.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($listed && $apps->count() < $listed->count())
            <p class="border-t border-line px-4 py-3 text-xs text-ink-2">
                This dashboard tracks {{ $apps->count() }} of {{ $listed->count() }} published apps. <a href="{{ route('settings') }}" class="underline">Add the others in Settings</a> to count their stores and revenue.
            </p>
        @endif
    </section>

    @if ($listed)
        <section class="card mt-6">
            <h2 class="px-4 pt-4 text-sm font-semibold">Published apps</h2>
            <div class="mt-2 overflow-x-auto">
                <table class="data-table">
                    <thead>
                    <tr>
                        <th>App Store listing</th>
                        <th>Launched</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($listed as $app)
                        <tr>
                            <td class="font-medium"><a href="{{ $app['url'] }}" target="_blank" rel="noopener" class="hover:underline">{{ $app['name'] }}</a></td>
                            <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($app['launched_on'])->format('M j, Y') }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <p class="mt-4 text-xs text-ink-2">
        @if ($fetchedAt)
            Published apps are from the Shopify App Store, read {{ $fetchedAt->diffForHumans() }}.
        @endif
        @if ($lastSync)
            Revenue and stores were last synced {{ $lastSync->started_at->diffForHumans() }}@if ($lastSync->status === 'failed') with errors, <a href="{{ route('settings') }}" class="underline">see Settings</a>@endif.
        @else
            Revenue and stores have not been synced yet.
        @endif
        Installs include reinstalls. Development stores are left out: those with only test charges, or marked as test by hand.
    </p>
</x-layout>
