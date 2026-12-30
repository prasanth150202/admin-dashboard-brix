<x-layout title="Yearly report">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-xl font-semibold">Yearly report</h1>
            <p class="mt-1 text-sm text-ink-2">Published apps, reviews and stores, {{ $from->format('M Y') }} – {{ $to->format('M Y') }}.</p>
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
        <div class="card mt-6 px-4 py-3 text-sm" role="status">The Shopify App Store could not be read, so apps and reviews are missing. Reload in 10 minutes to try again.</div>
    @endif

    <div class="mt-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <x-stat label="Published apps" :value="$listed ? $listed->count() : 'Unavailable'" :hint="$listed ? $launched.' launched in this period' : null" />
        <x-stat label="Reviews received" :value="$reviews ? number_format($reviews->count()) : 'Unavailable'" :hint="$listed ? number_format($totalReviews).' in total across all apps' : null" />
        <x-stat label="Average rating" :value="$reviews ? ($reviews->isEmpty() ? 'No reviews' : number_format($reviews->avg('rating'), 1).' / 5') : 'Unavailable'" :hint="$reviews?->isNotEmpty() ? 'From reviews in this period' : null" />
        <x-stat label="Active stores now" :value="number_format($activeStores)" :hint="'Including '.number_format($devStores).' development'" :href="route('stores.index', ['status' => 'installed'])" />
    </div>

    <div class="mt-8 grid gap-4 xl:grid-cols-2">
        @if ($reviewChart)
            <x-chart title="Reviews by month" :spec="$reviewChart" />
        @endif
        <x-chart title="Installs and uninstalls by month" :spec="$installChart" />
    </div>

    <section class="card mt-6">
        <div class="px-4 pt-4">
            <h2 class="text-sm font-semibold">Stores by app</h2>
            <p class="mt-0.5 text-xs text-ink-2">A store using several apps is counted once for each, so rows can add up to more than the active stores total</p>
        </div>
        <div class="mt-2 overflow-x-auto">
            <table class="data-table">
                <thead>
                <tr>
                    <th>App</th>
                    <th class="r">Active now</th>
                    <th class="r">Development</th>
                    <th class="r">Paying now</th>
                    <th class="r">Installs in period</th>
                    <th class="r">Uninstalls in period</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($apps as $app)
                    <tr>
                        <td class="font-medium"><a href="{{ route('overview', ['app' => $app->id]) }}" class="hover:underline">{{ $app->name }}</a></td>
                        <td class="r"><a href="{{ route('stores.index', ['app' => $app->id, 'status' => 'installed']) }}" class="hover:underline">{{ number_format($app->active) }}</a></td>
                        <td class="r">{{ number_format($app->dev) }}</td>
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
                This dashboard tracks {{ $apps->count() }} of {{ $listed->count() }} published apps. <a href="{{ route('settings') }}" class="underline">Add the others in Settings</a> to count their stores.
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
                        <th class="r">Reviews in period</th>
                        <th class="r">Total reviews</th>
                        <th class="r">Overall rating</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($listed as $app)
                        <tr>
                            <td class="font-medium"><a href="{{ $app['url'] }}" target="_blank" rel="noopener" class="hover:underline">{{ $app['name'] }}</a></td>
                            <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($app['launched_on'])->format('M j, Y') }}</td>
                            <td class="r">{{ number_format($app['period_reviews']->count()) }}</td>
                            <td class="r">{{ number_format($app['review_count']) }}</td>
                            <td class="r whitespace-nowrap">{{ $app['rating'] !== null ? number_format($app['rating'], 1).' / 5' : 'No reviews' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <p class="mt-4 text-xs text-ink-2">
        @if ($fetchedAt)
            Apps and reviews are from the Shopify App Store, read {{ $fetchedAt->diffForHumans() }}.
            @if ($reviewsMismatch)
                Shopify’s total differs from the number of reviews it lists for at least one app, so the monthly figures may not add up to it.
            @endif
        @endif
        @if ($lastSync)
            Stores were last synced {{ $lastSync->started_at->diffForHumans() }}@if ($lastSync->status === 'failed') with errors, <a href="{{ route('settings') }}" class="underline">see Settings</a>@endif.
        @else
            Stores have not been synced yet.
        @endif
        Installs include reinstalls. Development means only test charges, or marked as test by hand.
    </p>
</x-layout>
