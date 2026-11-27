<?php

namespace App\Http\Controllers;

use App\Features\CustomDashboards;
use App\Models\Account;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Models\WidgetDefinition;
use App\Models\WidgetRevision;
use App\Services\AccountMetricsService;
use App\Services\BalanceLookup;
use App\Services\CashflowSummaryService;
use App\Services\CategorySpendingService;
use App\Services\CreditCards\CreditCardStatementService;
use App\Services\Forecast\ForecastAudience;
use App\Services\Forecast\ForecastDashboardAlert;
use App\Services\LabelSpendingService;
use App\Services\NetWorth\ProjectNetWorth;
use App\Services\PeriodComparator;
use App\Services\SavingsGoals\CurrentMonthSavings;
use App\Services\Widgets\WidgetDefinitionService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Pennant\Feature;

class DashboardController extends Controller
{
    /** The `?dashboard=` value that opens the system dashboard, whatever the default is; the picker's `SYSTEM_DASHBOARD_QUERY`. */
    private const SYSTEM_DASHBOARD = 'system';

    public function __construct(
        private AccountMetricsService $accountMetricsService,
        private CategorySpendingService $categorySpendingService,
        private ProjectNetWorth $projectNetWorth,
        private LabelSpendingService $labelSpendingService,
        private CashflowSummaryService $summaries,
        private CreditCardStatementService $creditCardStatementService,
        private CurrentMonthSavings $currentMonthSavings,
        private WidgetDefinitionService $widgetDefinitions,
        private ForecastDashboardAlert $forecastAlert,
        private ForecastAudience $forecastAudience,
    ) {}

    public function __invoke(Request $request): Response
    {
        return Inertia::render('dashboard', [
            'showEncryptionPrompt' => session('show_encryption_prompt', false),
            ...$this->customDashboardProps($request),
            // The window the top labels card reports on, so its links and
            // drill-downs ask for the same days the server summed.
            'spendingWindow' => fn (): array => $this->lastThirtyDays($request->user())->toDateStrings(),
            'netWorthEvolution' => Inertia::defer(fn () => $this->getNetWorthEvolution($request), 'dashboard'),
            'netWorthProjection' => Inertia::defer(fn () => $this->projectNetWorth->forUser($request->user()), 'dashboard'),
            'topCategories' => Inertia::defer(fn () => $this->getTopCategories($request), 'dashboard'),
            'topLabels' => Inertia::defer(fn () => $this->getTopLabels($request), 'dashboard'),
            'cashflowSummary' => Inertia::defer(fn () => $this->getCashflowSummary($request), 'dashboard'),
            'creditCardUsage' => Inertia::defer(fn () => $this->getCreditCardUsage($request), 'dashboard'),
            'monthlySavingsGoals' => Inertia::defer(fn () => $this->currentMonthSavings->runningGoals($request->user()), 'dashboard'),
            'monthlySavingsLastMonth' => Inertia::defer(fn () => $this->currentMonthSavings->lastMonth($request->user()), 'dashboard'),
            ...$this->forecastProps($request),
        ]);
    }

    /**
     * Behind the Forecast flag, the warning the dashboard opens with when an
     * account is about to run short; without the flag, no prop at all. Not
     * deferred: it is one indexed read of the stored alerts, and arriving
     * after the first paint it would push the whole dashboard down.
     *
     * @return array<string, mixed>
     */
    private function forecastProps(Request $request): array
    {
        if (! $this->forecastAudience->isActive($request->user())) {
            return [];
        }

        return [
            'forecastAlert' => fn (): ?array => $this->forecastAlert->for($request->user()),
        ];
    }

    /**
     * The user's own dashboards and the one on screen, only for users with
     * the CustomDashboards flag: without it the page gets exactly the props it
     * had before custom dashboards existed, and always draws the system one.
     *
     * @return array<string, mixed>
     */
    private function customDashboardProps(Request $request): array
    {
        if (! Feature::for($request->user())->active(CustomDashboards::class)) {
            return [];
        }

        return [
            // The user's own dashboards, for the picker. Deferred with the page's
            // data: the first paint only needs the dashboard on screen, and the
            // list rides the follow-up request the page already makes.
            'dashboards' => Inertia::defer(fn (): array => $request->user()->dashboards()
                ->orderBy('position')
                ->orderBy('created_at')
                ->get(['id', 'name', 'position'])
                ->toArray(), 'dashboard'),
            // The dashboard on screen, with its widgets. Null is the system
            // dashboard, which the page still draws until the picker ships.
            'defaultDashboardId' => fn (): ?string => $request->user()->default_dashboard_id,
            'selectedDashboard' => function () use ($request): ?array {
                $dashboard = $this->selectedDashboard($request);

                return $dashboard === null ? null : $this->presentDashboard($dashboard);
            },
            // The user widgets on the dashboard on screen, by id: the module to
            // run, the manifest, the revisions to go back to and the last error.
            // Deferred: the compiled modules are the heaviest part of the page.
            'userWidgets' => Inertia::defer(function () use ($request): array {
                $dashboard = $this->selectedDashboard($request);

                return $dashboard === null ? [] : $this->presentUserWidgets($dashboard);
            }, 'dashboard'),
            // Every widget the user's agent wrote, for edit mode to place:
            // names and sizes only, the modules load once placed. Only edit
            // mode reads it, and edit mode is behind the flag.
            'widgetDefinitions' => Inertia::defer(fn (): array => $this->presentWidgetDefinitions($request->user()), 'dashboard'),
        ];
    }

    /**
     * The dashboard asked for in `?dashboard=`, else the user's default. Null
     * is the system dashboard. A link to a dashboard that was deleted, or that
     * is not the user's, falls back to the default rather than a 404: an old
     * bookmark should still open the app. Only read with the CustomDashboards
     * flag on ({@see self::customDashboardProps()}).
     * `?dashboard=system` opens the system dashboard even when the default is
     * one of the user's: without it the picker could not get back to it.
     */
    private function selectedDashboard(Request $request): ?Dashboard
    {
        $user = $request->user();
        $requested = $request->query('dashboard');

        if ($requested === self::SYSTEM_DASHBOARD) {
            return null;
        }

        if (is_string($requested) && $requested !== '') {
            $dashboard = $user->dashboards()->find($requested);

            if ($dashboard !== null) {
                return $dashboard;
            }
        }

        return $user->defaultDashboard;
    }

    /**
     * @return array{id: string, name: string, widgets: list<array{id: string, system_widget: string|null, widget_definition_id: string|null, position: int, width: string, height: string, config: array<string, mixed>|null}>}
     */
    private function presentDashboard(Dashboard $dashboard): array
    {
        return [
            'id' => $dashboard->id,
            'name' => $dashboard->name,
            'widgets' => $dashboard->widgets()
                ->orderBy('position')
                ->get()
                ->map(fn (DashboardWidget $widget): array => [
                    'id' => $widget->id,
                    'system_widget' => $widget->system_widget?->value,
                    'widget_definition_id' => $widget->widget_definition_id,
                    'position' => $widget->position,
                    'width' => $widget->width->value,
                    'height' => $widget->height->value,
                    'config' => $widget->config,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Each widget is checked again first when it was saved under older widget
     * rules: one that no longer passes is served as an inert module, with
     * the reasons as its last error ({@see WidgetDefinitionService::recheck()}).
     *
     * @return array<string, array{id: string, name: string, revision: int, js: string, manifest: array<string, mixed>, state: object, last_error: array<string, mixed>|null, last_error_at: string|null, revisions: list<array{number: int, created_via: string, restored_from: int|null, created_at: string|null}>}>
     */
    private function presentUserWidgets(Dashboard $dashboard): array
    {
        return WidgetDefinition::query()
            ->onDashboard($dashboard)
            ->with(['revisions' => fn ($query) => $query->orderByDesc('number')->select(['id', 'widget_definition_id', 'number', 'created_via', 'restored_from', 'created_at'])])
            ->get()
            ->each(fn (WidgetDefinition $widget) => $this->widgetDefinitions->recheck($widget))
            ->mapWithKeys(fn (WidgetDefinition $widget): array => [$widget->id => [
                'id' => $widget->id,
                'name' => $widget->name,
                'revision' => $widget->revision,
                'js' => $widget->compiled_js,
                'manifest' => $widget->manifest,
                'state' => (object) $widget->stateValues(),
                'last_error' => $widget->last_error,
                'last_error_at' => $widget->last_error_at?->toIso8601String(),
                'revisions' => $widget->revisions->map(fn (WidgetRevision $revision): array => [
                    'number' => $revision->number,
                    'created_via' => $revision->created_via->value,
                    'restored_from' => $revision->restored_from,
                    'created_at' => $revision->created_at?->toIso8601String(),
                ])->values()->all(),
            ]])
            ->all();
    }

    /**
     * @return list<array{id: string, name: string, size: array{width: string, height: string, allowed_widths?: list<string>, allowed_heights?: list<string>}}>
     */
    private function presentWidgetDefinitions(User $user): array
    {
        return $user->widgetDefinitions()
            ->orderBy('name')
            ->get(['id', 'name', 'manifest'])
            ->map(fn (WidgetDefinition $widget): array => [
                'id' => $widget->id,
                'name' => $widget->name,
                'size' => $widget->manifest['size'],
            ])
            ->values()
            ->all();
    }

    /**
     * The last 12 months up to the user's own current month, not the server's
     * UTC one: at 21:00 on 31 October in Buenos Aires the server is already in
     * November, and the chart would end on a November that repeats October.
     *
     * Months before an account's first balance read null, so the chart leaves
     * them empty instead of drawing a zero nobody recorded.
     */
    private function getNetWorthEvolution(Request $request): array
    {
        $user = $request->user();
        $today = $user->localToday();
        $start = $today->copy()->subMonths(12);
        $end = $today->copy()->endOfDay();

        $accounts = Account::query()
            ->where('user_id', $user->id)
            ->with(['bank:id,name,logo', 'realEstateDetail:account_id,linked_loan_account_id'])
            ->withMin('balances', 'balance_date')
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        $evolution = $this->accountMetricsService->getNetWorthEvolution($user->currency_code, $accounts, $start, $end, $today, unknownAsNull: true);
        $accountsById = $accounts->keyBy('id');
        $evolution['accounts'] = collect($evolution['accounts'])
            ->map(fn (array $config, string $id): array => [
                ...$config,
                'balance_since' => $this->dayOf($accountsById->get($id)?->balances_min_balance_date),
                'tracked_since' => $this->trackedSince($accountsById->get($id)),
            ]);

        return $evolution;
    }

    /**
     * The first day the account's balance is known for, so a card only
     * compares against a month it has figures for. Balances are carried
     * forward only ({@see BalanceLookup::hasHistoryOn()}), so that is the
     * first recorded balance: movements older than it do not carry it back.
     * Null when no balance was ever recorded: the card asks for one instead
     * of showing 0.
     */
    private function trackedSince(?Account $account): ?string
    {
        return $this->dayOf($account?->balances_min_balance_date);
    }

    /**
     * A `withMin()` date as `YYYY-MM-DD`, whatever the driver returned it as.
     */
    private function dayOf(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }

    /**
     * What is in use of each live credit card, keyed by account id, which its
     * dashboard card shows instead of a balance.
     *
     * @return array<string, array<string, mixed>>
     */
    private function getCreditCardUsage(Request $request): array
    {
        return collect($this->creditCardStatementService->liveUsageFor($request->user()))
            ->mapWithKeys(fn (array $card): array => [$card['account']->id => $card['usage']])
            ->all();
    }

    /**
     * Where the owner's current month went, on the same days and by the same
     * rules as the cashflow card beside it, so its rows add up to that card's
     * expense: the categories, then what has no category yet. Compared with
     * the month before. `through` is the owner's today, for the card's
     * "1 – 24 Nov" label.
     *
     * @return array{period: array{from: string, to: string, through: string}, total: int, categories: list<array<string, mixed>>, uncategorized: array{amount: int, count: int}}
     */
    private function getTopCategories(Request $request): array
    {
        $user = $request->user();
        $today = $user->localToday();
        $period = new PeriodComparator($today->copy()->startOfMonth(), $today->copy()->endOfMonth());

        $spending = $this->categorySpendingService->comparedExpense($user, $period);

        return [
            'period' => [...$period->toDateStrings(), 'through' => $today->toDateString()],
            'total' => $spending['total'],
            'categories' => $spending['categories'],
            'uncategorized' => [
                'amount' => $spending['uncategorized'],
                'count' => $this->categorySpendingService->uncategorizedExpenseCount($user, $period),
            ],
        ];
    }

    private function getTopLabels(Request $request): array
    {
        return $this->labelSpendingService->topForPeriod(
            $request->user()->id,
            $this->lastThirtyDays($request->user()),
        );
    }

    /**
     * The owner's current month, read on their own clock: at 21:00 on 31
     * October in Buenos Aires the server is already in November, and the card
     * would show an empty November instead of the month still in progress.
     */
    private function getCashflowSummary(Request $request): array
    {
        $user = $request->user();
        $today = $user->localToday();
        $period = new PeriodComparator($today->copy()->startOfMonth(), $today->copy()->endOfMonth());

        return $this->summaries->forComparedPeriods($user->id, $user->currency_code, $period, $period->previous());
    }

    /**
     * The 30 days ending on the owner's today ({@see User::localToday()}), both
     * ends included, for the top labels card. Whole days:
     * `transaction_date` is a date, and the server's UTC date is a day off for
     * American users every evening and for Asian ones every morning.
     */
    private function lastThirtyDays(User $user): PeriodComparator
    {
        $today = $user->localToday();

        return new PeriodComparator($today->copy()->subDays(29), $today);
    }
}
