<?php

namespace App\Http\Controllers;

use App\Models\AppEvent;
use App\Models\AppInstall;
use App\Models\PartnerApp;
use App\Models\Shop;
use App\Models\SyncRun;
use App\Services\AppStore\AppStoreListings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The yearly report: published apps and reviews from the public App Store,
 * stores from the synced Partner API data. If the App Store has never been
 * read, its figures are null and shown as "Unavailable", never as zero.
 */
class ReportsController extends Controller
{
    public function index(Request $request, AppStoreListings $listings)
    {
        $store = $listings->get();
        $listed = $store ? collect($store['apps']) : null;

        $firstYear = $listed ? (int) substr((string) $listed->min('launched_on'), 0, 4) : now()->year;
        $years = range(now()->year, min($firstYear, now()->year));
        $year = in_array($request->integer('year'), $years, true) ? $request->integer('year') : null;

        // Whole calendar months, so the figures and the monthly bars cover the same days.
        $from = $year ? Carbon::create($year)->startOfYear() : now()->startOfMonth()->subMonths(11);
        $to = $year ? $from->copy()->endOfYear()->min(now()->endOfDay()) : now()->endOfDay();
        $months = [];
        for ($month = $from->copy(); $month->lte($to); $month->addMonth()) {
            $months[$month->format('Y-m')] = $month->format('M Y');
        }

        $inPeriod = fn (string $date) => Carbon::parse($date)->between($from, $to);
        $listed = $listed
            ?->map(fn (array $app) => $app + ['period_reviews' => collect($app['reviews'])->filter(fn ($r) => $inPeriod($r['date']))->values()])
            ->sortByDesc(fn (array $app) => [$app['period_reviews']->count(), $app['review_count']])
            ->values();
        $reviews = $listed?->pluck('period_reviews')->flatten(1);

        $events = AppEvent::query()
            ->whereIn('type', [AppEvent::INSTALLED, AppEvent::UNINSTALLED])
            ->whereBetween('occurred_at', [$from, $to])
            ->toBase()
            ->get(['partner_app_id', 'type', 'occurred_at']);

        $installedShops = fn () => Shop::whereHas('installs', fn ($q) => $q->where('status', AppInstall::STATUS_INSTALLED));
        $installed = fn ($q) => $q->where('status', AppInstall::STATUS_INSTALLED);

        return view('reports.index', [
            'years' => $years,
            'year' => $year,
            'from' => $from,
            'to' => $to,
            'listed' => $listed,
            'launched' => $listed?->filter(fn ($app) => $inPeriod($app['launched_on']))->count(),
            'reviews' => $reviews,
            'totalReviews' => $listed?->sum('review_count'),
            // Shopify's own total can differ from the reviews it lists; say so rather than hide it.
            'reviewsMismatch' => $listed?->contains(fn ($app) => count($app['reviews']) !== $app['review_count']) ?? false,
            'fetchedAt' => $store ? Carbon::parse($store['fetched_at']) : null,
            'lastSync' => SyncRun::latest('started_at')->first(),

            // A store with two apps is one active store, but counts in both apps' rows below.
            'activeStores' => $installedShops()->count(),
            'devStores' => $installedShops()->where('kind', Shop::KIND_TEST)->count(),
            'apps' => PartnerApp::query()
                ->withCount([
                    'installs as active' => $installed,
                    'installs as dev' => fn ($q) => $installed($q)->whereHas('shop', fn ($q) => $q->where('kind', Shop::KIND_TEST)),
                    'installs as paying' => fn ($q) => $q->payingNow(),
                ])
                ->orderByDesc('active')->orderBy('name')->get()
                ->each(function (PartnerApp $app) use ($events) {
                    $own = $events->where('partner_app_id', $app->id)->countBy('type');
                    $app->period_installs = $own[AppEvent::INSTALLED] ?? 0;
                    $app->period_uninstalls = $own[AppEvent::UNINSTALLED] ?? 0;
                }),

            'reviewChart' => $reviews ? $this->chart($months, ['Reviews' => $reviews->pluck('date')]) : null,
            'installChart' => $this->chart($months, [
                'Installs' => $events->where('type', AppEvent::INSTALLED)->pluck('occurred_at'),
                'Uninstalls' => $events->where('type', AppEvent::UNINSTALLED)->pluck('occurred_at'),
            ]),
        ]);
    }

    /**
     * @param  array<string, string>  $months  label by "Y-m"
     * @param  array<string, Collection<int, string>>  $series  dates by series name
     */
    private function chart(array $months, array $series): array
    {
        return [
            'labels' => array_values($months),
            'format' => 'count',
            'series' => collect($series)->map(function (Collection $dates, string $label) use ($months) {
                $counts = $dates->countBy(fn (string $date) => substr($date, 0, 7));

                return ['label' => $label, 'data' => array_map(fn (string $month) => $counts[$month] ?? 0, array_keys($months))];
            })->values()->all(),
        ];
    }
}
