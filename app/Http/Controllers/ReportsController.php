<?php

namespace App\Http\Controllers;

use App\Models\AppEvent;
use App\Models\AppInstall;
use App\Models\PartnerApp;
use App\Models\Shop;
use App\Models\SyncRun;
use App\Models\Transaction;
use App\Services\AppStore\AppStoreListings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The yearly report: revenue and stores from the synced Partner API data,
 * published apps from the public App Store. Development stores (kind "test")
 * are left out of every store and install figure. If the App Store has never
 * been read, its figures are null and shown as "Unavailable", never as zero.
 */
class ReportsController extends Controller
{
    /** Chart colors come in 8 fixed slots; past that, the rest fold into "Other apps". */
    private const MAX_SERIES = 7;

    public function index(Request $request, AppStoreListings $listings)
    {
        $store = $listings->get();
        $listed = $store ? collect($store['apps'])->sortBy('launched_on')->values() : null;

        $firstYear = (int) substr((string) collect([$listed?->min('launched_on'), Transaction::min('occurred_at'), now()->toDateString()])->filter()->min(), 0, 4);
        $years = range(now()->year, $firstYear);
        $year = in_array($request->integer('year'), $years, true) ? $request->integer('year') : null;

        // Whole calendar months, so the figures and the monthly bars cover the same days.
        $from = $year ? Carbon::create($year)->startOfYear() : now()->startOfMonth()->subMonths(11);
        $to = $year ? $from->copy()->endOfYear()->min(now()->endOfDay()) : now()->endOfDay();
        $months = [];
        for ($month = $from->copy(); $month->lte($to); $month->addMonth()) {
            $months[$month->format('Y-m')] = $month->format('M Y');
        }

        $realStores = fn ($q) => $q->where('kind', '!=', Shop::KIND_TEST);

        $events = AppEvent::query()
            ->whereIn('type', [AppEvent::INSTALLED, AppEvent::UNINSTALLED])
            ->whereBetween('occurred_at', [$from, $to])
            ->whereHas('shop', $realStores)
            ->toBase()
            ->get(['partner_app_id', 'type', 'occurred_at']);
        $transactions = Transaction::query()
            ->whereBetween('occurred_at', [$from, $to])
            ->toBase()
            ->get(['partner_app_id', 'occurred_at', 'gross_amount', 'net_amount']);

        $installed = fn ($q) => $q->where('status', AppInstall::STATUS_INSTALLED)->whereHas('shop', $realStores);
        $paying = fn ($q) => $q->payingNow()->whereHas('shop', $realStores);

        $apps = PartnerApp::query()
            ->withCount(['installs as active' => $installed, 'installs as paying' => $paying])
            ->orderBy('id')->get()
            ->each(function (PartnerApp $app) use ($events, $transactions) {
                $own = $events->where('partner_app_id', $app->id)->countBy('type');
                $app->period_installs = $own[AppEvent::INSTALLED] ?? 0;
                $app->period_uninstalls = $own[AppEvent::UNINSTALLED] ?? 0;
                $app->period_net = round((float) $transactions->where('partner_app_id', $app->id)->sum('net_amount'), 2);
            });

        return view('reports.index', [
            'years' => $years,
            'year' => $year,
            'from' => $from,
            'to' => $to,
            'listed' => $listed,
            'launched' => $listed?->filter(fn ($app) => Carbon::parse($app['launched_on'])->between($from, $to))->count(),
            'fetchedAt' => $store ? Carbon::parse($store['fetched_at']) : null,
            'lastSync' => SyncRun::latest('started_at')->first(),

            // A store with two apps is one active store, but counts in both apps' rows.
            'activeStores' => $installed(AppInstall::query())->distinct()->count('shop_id'),
            'payingStores' => $paying(AppInstall::query())->distinct()->count('shop_id'),
            'net' => round((float) $transactions->sum('net_amount'), 2),
            'gross' => round((float) $transactions->sum('gross_amount'), 2),
            'apps' => $apps->sortByDesc('period_net')->values(),

            'revenueChart' => $this->revenueChart($months, $apps, $transactions),
            'installChart' => [
                'labels' => array_values($months),
                'format' => 'count',
                'series' => [
                    ['label' => 'Installs', 'data' => $this->byMonth($months, $events->where('type', AppEvent::INSTALLED))],
                    ['label' => 'Uninstalls', 'data' => $this->byMonth($months, $events->where('type', AppEvent::UNINSTALLED))],
                ],
            ],
        ]);
    }

    /** One stacked series per app, in the same order (and so colors) as the overview. */
    private function revenueChart(array $months, Collection $apps, Collection $transactions): array
    {
        $named = $apps->take(self::MAX_SERIES);
        $series = $named->map(fn (PartnerApp $app) => [
            'label' => $app->name,
            'data' => $this->byMonth($months, $transactions->where('partner_app_id', $app->id), 'net_amount'),
        ])->all();

        $other = $transactions->whereNotIn('partner_app_id', $named->pluck('id'));
        if ($other->isNotEmpty()) {
            $series[] = ['label' => 'Other apps', 'data' => $this->byMonth($months, $other, 'net_amount')];
        }

        return ['labels' => array_values($months), 'format' => 'money', 'stacked' => true, 'series' => $series];
    }

    /**
     * Row count per month, or the sum of $column.
     *
     * @param  array<string, string>  $months  label by "Y-m"
     * @return list<int|float>
     */
    private function byMonth(array $months, Collection $rows, ?string $column = null): array
    {
        $groups = $rows->groupBy(fn ($row) => substr($row->occurred_at, 0, 7));

        return array_map(function (string $month) use ($groups, $column) {
            $group = $groups->get($month, collect());

            return $column ? round((float) $group->sum($column), 2) : $group->count();
        }, array_keys($months));
    }
}
