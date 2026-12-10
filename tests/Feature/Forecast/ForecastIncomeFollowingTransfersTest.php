<?php

use App\Enums\AccountType;
use App\Enums\ForecastFrequency;
use App\Features\Forecast;
use App\Mcp\Servers\WhisperMoneyServer;
use App\Mcp\Tools\GetForecast;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\ForecastAccountSetting;
use App\Models\ForecastItem;
use App\Models\ForecastMatch;
use App\Models\User;
use App\Services\Forecast\Data\CategoryEstimate;
use App\Services\Forecast\Data\FollowingTransfer;
use App\Services\Forecast\Data\ForecastPlan;
use App\Services\Forecast\Data\Occurrence;
use App\Services\Forecast\Data\TransferEstimate;
use App\Services\Forecast\FollowingIncomeLedger;
use App\Services\Forecast\ForecastAlertEvaluator;
use App\Services\Forecast\ForecastPlanBuilder;
use App\Services\Forecast\ForecastPresenter;
use App\Services\Forecast\ForecastProjector;
use App\Services\Forecast\ForecastRestOfMonth;
use Laravel\Pennant\Feature;

/*
 * Sync adaptation. A pass-through account: every income that lands in it is
 * moved on to a savings account the same day or the day after, and only a
 * small float stays for the business spend. Upstream's estimator put the
 * whole month's transfers on one day (the 29th), a day before the last income
 * of the month (the 30th), so the forecast drew a negative balance nobody
 * would ever see and offered a transfer to cover it. It also projected the
 * transfer at a median of its own, so over the months the account piled up
 * the difference between that median and the incomes'.
 *
 * The clock is fixed on 9 Dec 2026, with 602.00 in the account.
 */

const SWEEP_SALARY = 250000;
const SWEEP_FREELANCE = 120000;
const SWEEP_BENEFIT = 270000;
const SWEEP_BUDGET = 60000;
const SWEEP_ONE_OFF_BUDGET = 45000;
const SWEEP_SPENT_IN_DECEMBER = 5000;
const SWEEP_BALANCE = 60200;

/**
 * What the account received and what it moved on to savings over the three
 * complete months before today's: the share of each income the forecast
 * moves on.
 */
const SWEEP_RECEIVED = 3 * SWEEP_SALARY + 2 * SWEEP_FREELANCE + 3 * SWEEP_BENEFIT;
const SWEEP_MOVED = 3 * (SWEEP_SALARY - SWEEP_BUDGET + SWEEP_BENEFIT) + 2 * SWEEP_FREELANCE;

/**
 * The part of an income landing in the account that is moved on.
 */
function swept(int $income): int
{
    return intdiv($income * intdiv(SWEEP_MOVED * 1_000_000, SWEEP_RECEIVED), 1_000_000);
}

/**
 * What leaves $from and lands in $to, as two bank rows.
 */
function sweepBetween(Account $from, Account $to, string $date, int $amount): void
{
    forecastCharge($from, $date, -$amount, 'To '.$to->name);
    forecastCharge($to, $date, $amount, 'From '.$from->name);
}

function sweepPlan(User $user, int $horizonMonths = 13): ForecastPlan
{
    return app(ForecastPlanBuilder::class)->build($user, $user->current_space_id, horizonMonths: $horizonMonths);
}

/**
 * The account's projected months, by `Y-m`.
 *
 * @return array<string, array<string, int|string|null>>
 */
function sweepMonths(ForecastPlan $plan, Account $account): array
{
    $projected = collect(app(ForecastProjector::class)->project($plan->input)['accounts'])->firstWhere('accountId', $account->id);

    return collect($projected['months'])->keyBy('month')->all();
}

/**
 * What the plan moves out of the account towards $to, by date.
 *
 * @return array<string, int>
 */
function sweepLandings(ForecastPlan $plan, Account $from, Account $to, string $month): array
{
    return collect($plan->input->occurrences)
        ->filter(fn (Occurrence $occurrence): bool => $occurrence->accountId === $from->id
            && $occurrence->destinationAccountId === $to->id
            && str_starts_with($occurrence->date, $month))
        ->mapWithKeys(fn (Occurrence $occurrence): array => [$occurrence->date => -$occurrence->amount])
        ->all();
}

beforeEach(function () {
    $this->travelTo('2026-12-09 12:00:00');
    config(['subscriptions.enabled' => true]);
    $this->user = User::factory()->onboarded()->subscribed()->create(['currency_code' => 'EUR']);
    Feature::for($this->user)->activate(Forecast::class);

    $account = fn (string $name, AccountType $type, int $balance): Account => tap(
        Account::factory()->create(['user_id' => $this->user->id, 'name' => $name, 'type' => $type, 'currency_code' => 'EUR']),
        fn (Account $account) => AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => '2026-12-08', 'balance' => $balance]),
    );
    $this->business = $account('Business', AccountType::Checking, SWEEP_BALANCE);
    $this->savings = $account('Savings', AccountType::Savings, 1500000);
    $this->shared = $account('Shared savings', AccountType::Savings, 800000);

    $this->salary = forecastIncomeCategory($this->user, name: 'Salary');
    $this->freelance = forecastIncomeCategory($this->user, name: 'Freelance');
    $this->benefit = forecastIncomeCategory($this->user, name: 'Other income');
    $this->company = forecastExpenseCategory($this->user, name: 'Company');

    // Three months of history: the salary on the 28th, a client that pays
    // two months out of three, and a benefit on the 30th. What came in on
    // the 28th leaves on the 29th, less the month's business spend; the
    // benefit leaves the day it lands.
    foreach (['2026-09' => true, '2026-10' => false, '2026-11' => true] as $month => $invoiced) {
        forecastCharge($this->business, "{$month}-28", SWEEP_SALARY, 'PAYROLL', $this->salary);
        forecastCharge($this->business, "{$month}-30", SWEEP_BENEFIT, 'BENEFIT', $this->benefit);
        sweepBetween($this->business, $this->savings, "{$month}-29", SWEEP_SALARY - SWEEP_BUDGET + ($invoiced ? SWEEP_FREELANCE : 0));
        sweepBetween($this->business, $this->savings, "{$month}-30", SWEEP_BENEFIT);

        if ($invoiced) {
            forecastCharge($this->business, "{$month}-28", SWEEP_FREELANCE, 'CLIENT INVOICE', $this->freelance);
        }

        foreach ([5 => 20000, 15 => 20000, 30 => 20000] as $day => $amount) {
            forecastCharge($this->business, sprintf('%s-%02d', $month, $day), -$amount, 'SUPPLIER', $this->company);
        }
    }
    forecastCharge($this->business, '2026-12-03', -SWEEP_SPENT_IN_DECEMBER, 'SUPPLIER', $this->company);

    // The budget's regular month is 600; December holds a one-off 450, and
    // January is already generated ahead at the regular amount.
    $budget = Budget::factory()->create(['user_id' => $this->user->id, 'period_type' => 'monthly', 'period_start_day' => 1]);
    $budget->categories()->sync([$this->company->id]);
    BudgetPeriod::factory()->create(['budget_id' => $budget->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'allocated_amount' => SWEEP_BUDGET]);
    BudgetPeriod::factory()->create(['budget_id' => $budget->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'allocated_amount' => SWEEP_ONE_OFF_BUDGET, 'regular_allocated_amount' => SWEEP_BUDGET]);
    BudgetPeriod::factory()->create(['budget_id' => $budget->id, 'start_date' => '2027-01-01', 'end_date' => '2027-01-31', 'allocated_amount' => SWEEP_BUDGET]);
});

it('learns the figures the page shows from the median of the three months before', function () {
    $plan = sweepPlan($this->user);
    $december = collect($plan->categoryEstimates)->where('month', '2026-12')->keyBy('categoryId');
    $transfer = collect($plan->transferEstimates)->firstWhere('month', '2026-12');

    expect($december[$this->salary->id])->amount->toBe(SWEEP_SALARY)->day->toBe(28)
        ->and($december[$this->freelance->id])->amount->toBe(SWEEP_FREELANCE)->day->toBe(28)
        ->and($december[$this->benefit->id])->amount->toBe(SWEEP_BENEFIT)->day->toBe(30)
        ->and($transfer)->fromAccountId->toBe($this->business->id)->toAccountId->toBe($this->savings->id)
        ->and($transfer->incomeSharePpm)->toBe(intdiv(SWEEP_MOVED * 1_000_000, SWEEP_RECEIVED))
        ->and($transfer->planned)->toBe(swept(SWEEP_SALARY + SWEEP_FREELANCE) + swept(SWEEP_BENEFIT));
});

it('moves its share of each income on the day the income lands, never before it', function () {
    $plan = sweepPlan($this->user);

    expect(sweepLandings($plan, $this->business, $this->savings, '2026-12'))->toBe([
        '2026-12-28' => swept(SWEEP_SALARY + SWEEP_FREELANCE),
        '2026-12-30' => swept(SWEEP_BENEFIT),
    ])
        // February has no 30th: everything lands, and moves, on the 28th.
        ->and(sweepLandings($plan, $this->business, $this->savings, '2027-02'))->toBe([
            '2027-02-28' => swept(SWEEP_SALARY + SWEEP_FREELANCE + SWEEP_BENEFIT),
        ]);
});

it('raises no alert and offers no transfer for the account the income passes through', function () {
    $plan = sweepPlan($this->user);
    $months = sweepMonths($plan, $this->business);
    $pending = SWEEP_ONE_OFF_BUDGET - SWEEP_SPENT_IN_DECEMBER;
    $swept = swept(SWEEP_SALARY + SWEEP_FREELANCE) + swept(SWEEP_BENEFIT);
    $income = SWEEP_SALARY + SWEEP_FREELANCE + SWEEP_BENEFIT;

    expect($months['2026-12'])->toMatchArray([
        'income' => $income,
        'expenses' => $pending,
        'transfers' => -$swept,
        'close' => SWEEP_BALANCE + $income - $pending - $swept,
    ])
        ->and($months['2026-12']['min'])->toBeGreaterThan(0)
        ->and($months['2026-12']['pessimisticMin'])->toBeGreaterThan(0)
        ->and(app(ForecastAlertEvaluator::class)->evaluate(array_values($months), 0))->toMatchArray(['level' => 'ok', 'month' => null, 'softMonths' => []]);

    $forecast = app(ForecastPresenter::class)->present($this->user, $this->user->current_space_id, $this->business->id, 12)['forecast'];

    expect($forecast['alert'])->toMatchArray(['level' => 'ok', 'transfer' => null])
        ->and(collect($forecast['accounts'])->firstWhere('id', $this->business->id)['hasAlert'])->toBeFalse();
});

it('sends the page the mark, so the client engine draws the same months after an edit', function () {
    $input = app(ForecastPresenter::class)->present($this->user, $this->user->current_space_id, $this->business->id, 12)['projectionInput'];
    $estimated = collect($input['occurrences'])->filter(fn (array $occurrence): bool => str_starts_with($occurrence['itemId'], 'transfer-estimate:'));

    expect($estimated)->not->toBeEmpty()
        ->and($estimated->every(fn (array $occurrence): bool => ($occurrence['followsIncome'] ?? false) === true))->toBeTrue()
        ->and($input['followingTransfers'])->toBe([[
            'itemId' => 'transfer-estimate:'.$this->business->id.':'.$this->savings->id,
            'accountId' => $this->business->id,
            'destinationAccountId' => $this->savings->id,
            'sharePpm' => intdiv(SWEEP_MOVED * 1_000_000, SWEEP_RECEIVED),
            'pending' => 0,
        ]]);
});

it('shows the transfer in the plan with what it will move each month', function () {
    $forecast = app(ForecastPresenter::class)->present($this->user, $this->user->current_space_id, $this->business->id, 12)['forecast'];
    $row = collect($forecast['plan']['transfers'])->firstWhere('source', 'estimate');
    $swept = swept(SWEEP_SALARY + SWEEP_FREELANCE) + swept(SWEEP_BENEFIT);

    expect($row)->toMatchArray(['direction' => 'out', 'counterpartyName' => 'Savings'])
        ->and($row['amounts'])->toMatchArray(['2026-12' => -$swept, '2027-01' => -$swept])
        ->and($row['current'])->toMatchArray(['planned' => -$swept, 'real' => null, 'date' => '2026-12-28', 'status' => 'pending']);
});

it('keeps the float about level over the year instead of piling up a surplus that is swept in real life', function () {
    $closes = array_values(array_column(sweepMonths(sweepPlan($this->user), $this->business), 'close'));
    $income = SWEEP_SALARY + SWEEP_FREELANCE + SWEEP_BENEFIT;
    $kept = $income - swept(SWEEP_SALARY + SWEEP_FREELANCE) - swept(SWEEP_BENEFIT);
    $changes = array_map(fn (int $index): int => $closes[$index] - $closes[$index - 1], range(1, 12));

    // Each month keeps what the income leaves behind less the budget: a
    // few euros, where a median of the transfers on its own drifts apart
    // from the incomes' medians by hundreds.
    expect($closes)->toHaveCount(13)
        ->and($closes[0])->toBe(SWEEP_BALANCE + $kept - (SWEEP_ONE_OFF_BUDGET - SWEEP_SPENT_IN_DECEMBER))
        ->and($changes)->each->toBeBetween($kept - SWEEP_BUDGET - 1, $kept - SWEEP_BUDGET + 1)
        ->and($kept - SWEEP_BUDGET)->toBeLessThan(5000);
});

it('reads the one-off amount of a budget period in its month, and the regular one in every other', function () {
    $company = collect(sweepPlan($this->user)->categoryEstimates)
        ->filter(fn (CategoryEstimate $estimate): bool => $estimate->categoryId === $this->company->id)
        ->keyBy('month');

    expect($company['2026-12'])->planned->toBe(SWEEP_ONE_OFF_BUDGET)->spent->toBe(SWEEP_SPENT_IN_DECEMBER)->amount->toBe(SWEEP_ONE_OFF_BUDGET - SWEEP_SPENT_IN_DECEMBER)->budgetAmount->toBe(SWEEP_ONE_OFF_BUDGET)
        ->and($company['2027-01'])->amount->toBe(SWEEP_BUDGET)->budgetAmount->toBe(SWEEP_BUDGET)
        ->and($company['2027-06'])->amount->toBe(SWEEP_BUDGET);
});

it('does not sweep an income that does not come', function () {
    // The user says the benefit ends: nothing from January on.
    $this->actingAs($this->user)->post(route('forecast.estimates.store'), [
        'account_id' => $this->business->id,
        'category_id' => $this->benefit->id,
        'month' => '2027-01',
        'amount' => 0,
        'scope' => 'from_here',
    ])->assertSessionHasNoErrors();

    $plan = sweepPlan($this->user);
    $january = collect($plan->transferEstimates)->firstWhere('month', '2027-01');

    expect(sweepLandings($plan, $this->business, $this->savings, '2027-01'))->toBe(['2027-01-28' => swept(SWEEP_SALARY + SWEEP_FREELANCE)])
        ->and($january)->amount->toBe(swept(SWEEP_SALARY + SWEEP_FREELANCE))
        ->and(sweepMonths($plan, $this->business)['2027-01']['min'])->toBeGreaterThan(0);
});

it('tells get_forecast the same: no strong month, no soft month', function () {
    $response = WhisperMoneyServer::actingAs($this->user)->tool(GetForecast::class, ['account' => $this->business->id])->assertOk()->assertHasNoErrors();
    $forecast = json_decode((string) (fn () => $this->response->toArray()['result']['content'][0]['text'])->call($response), true);
    $account = $forecast['accounts'][0];

    expect($account['alert'])->toMatchArray(['level' => 'ok', 'strong_month' => null, 'soft_months' => []])
        ->and($account['months'][0])->toMatchArray(['month' => '2026-12', 'alert_level' => 'ok', 'estimated_expenses' => SWEEP_ONE_OFF_BUDGET - SWEEP_SPENT_IN_DECEMBER]);
});

it('offers no transfer in the view of every account either, on the page or in get_forecast', function () {
    $response = WhisperMoneyServer::actingAs($this->user)->tool(GetForecast::class)->assertOk()->assertHasNoErrors();
    $forecast = json_decode((string) (fn () => $this->response->toArray()['result']['content'][0]['text'])->call($response), true);
    $page = app(ForecastPresenter::class)->present($this->user, $this->user->current_space_id, ForecastPresenter::ALL_ACCOUNTS, 12)['forecast'];

    expect($forecast['all_accounts']['alert'])->toMatchArray(['level' => 'ok', 'account_id' => null, 'transfer' => null])
        ->and(collect($forecast['accounts'])->pluck('alert.level')->unique()->all())->toBe(['ok'])
        ->and($page['alert'])->toMatchArray(['level' => 'ok', 'transfer' => null]);
});

it('still moves on, the first day, the income that landed in the last days and has not left yet', function () {
    $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);

    // Paid on the 20th, moved on the 22nd. Today is the 21st: December's
    // pay is in, and has not left yet.
    foreach (['2026-09', '2026-10', '2026-11'] as $month) {
        forecastCharge($checking, "{$month}-20", 100000, 'PAYROLL', $this->salary);
        sweepBetween($checking, $this->shared, "{$month}-22", 100000);
    }
    forecastCharge($checking, '2026-12-20', 100000, 'PAYROLL', $this->salary);
    AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-20', 'balance' => 110000]);
    $this->travelTo('2026-12-21 12:00:00');

    $plan = sweepPlan($this->user);
    $december = collect($plan->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2026-12');

    expect($december)->incomeSharePpm->toBe(1_000_000)->incomePending->toBe(100000)->amount->toBe(100000)
        ->and(sweepLandings($plan, $checking, $this->shared, '2026-12'))->toBe(['2026-12-21' => 100000])
        ->and(sweepMonths($plan, $checking)['2026-12']['close'])->toBe(10000);
});

it('leaves out of the rest-of-the-month card what followed a line already paid', function () {
    $user = User::factory()->onboarded()->subscribed()->create(['currency_code' => 'EUR']);
    Feature::for($user)->activate(Forecast::class);
    $salary = forecastIncomeCategory($user, name: 'Salary');
    $checking = Account::factory()->create(['user_id' => $user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    $side = Account::factory()->create(['user_id' => $user->id, 'name' => 'Side', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 5000]);
    ForecastAccountSetting::factory()->create(['account_id' => $side->id, 'included' => false]);
    $line = ForecastItem::factory()->amount(100000)->create(['user_id' => $user->id, 'account_id' => $checking->id, 'space_id' => $checking->space_id, 'name' => 'Salary', 'frequency' => ForecastFrequency::Monthly, 'anchor_date' => '2026-01-25', 'category_id' => $salary->id]);

    // December's pay came early, on the 5th, and left the same day.
    foreach (['2026-09-25' => '2026-09-25', '2026-10-25' => '2026-10-25', '2026-11-25' => '2026-11-25', '2026-12-05' => '2026-12-25'] as $paid => $occurrence) {
        $payment = forecastCharge($checking, $paid, 100000, 'PAYROLL', $salary);
        ForecastMatch::query()->where('transaction_id', $payment->id)->delete();
        ForecastMatch::factory()->create(['forecast_item_id' => $line->id, 'transaction_id' => $payment->id, 'occurrence_date' => $occurrence]);
        sweepBetween($checking, $side, $paid, 100000);
    }

    $plan = app(ForecastPlanBuilder::class)->build($user, $user->current_space_id, horizonMonths: 1);
    $card = app(ForecastRestOfMonth::class)->for($user);

    // The plan still holds the line's occurrence of the 25th and what follows it.
    expect(sweepLandings($plan, $checking, $side, '2026-12'))->toBe(['2026-12-25' => 100000])
        ->and($card['lines'])->toBe([])
        ->and($card['endBalance'])->toBe(5000);
});

it('moves on nothing that another transfer out of the account already took', function () {
    $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    $fund = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Fund', 'type' => AccountType::Savings, 'currency_code' => 'EUR']);

    // Half of each pay goes to one account and half to the other.
    foreach (['2026-09', '2026-10', '2026-11'] as $month) {
        forecastCharge($checking, "{$month}-20", 100000, 'PAYROLL', $this->salary);
        sweepBetween($checking, $this->shared, "{$month}-20", 50000);
        sweepBetween($checking, $fund, "{$month}-21", 50000);
    }
    // December's pay went whole to the first one.
    forecastCharge($checking, '2026-12-20', 100000, 'PAYROLL', $this->salary);
    sweepBetween($checking, $this->shared, '2026-12-20', 100000);
    AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-20', 'balance' => 0]);
    $this->travelTo('2026-12-21 12:00:00');

    $plan = sweepPlan($this->user);
    $pending = collect($plan->input->followingTransfers)
        ->map(fn (FollowingTransfer $transfer): array => $transfer->toArray())
        ->where('accountId', $checking->id)
        ->pluck('pending', 'destinationAccountId')
        ->all();

    expect($pending)->toBe([$this->shared->id => 0, $fund->id => 0])
        ->and(sweepMonths($plan, $checking)['2026-12']['min'])->toBe(0);
});

it('keeps the transfer for the page to work out when the horizon expects no income at all', function () {
    foreach ([$this->salary, $this->freelance, $this->benefit] as $category) {
        $this->actingAs($this->user)->post(route('forecast.estimates.store'), [
            'account_id' => $this->business->id,
            'category_id' => $category->id,
            'month' => '2026-12',
            'amount' => 0,
            'scope' => 'from_here',
        ])->assertSessionHasNoErrors();
    }

    $plan = sweepPlan($this->user);

    // Nothing to move, so no row; the definition stays, for an income the user adds.
    expect(collect($plan->transferEstimates)->where('fromAccountId', $this->business->id))->toBeEmpty()
        ->and(array_map(fn (FollowingTransfer $transfer): string => $transfer->itemId, $plan->input->followingTransfers))
        ->toBe(['transfer-estimate:'.$this->business->id.':'.$this->savings->id]);
});

it('works a share out of amounts whose product with a million passes the top of an integer', function () {
    $ledger = new FollowingIncomeLedger('2026-09-01', '2026-11-30');

    foreach (['2026-09-20', '2026-10-20', '2026-11-20'] as $date) {
        $ledger->land('a', $date, 4_000_000_000_000);
    }
    foreach (['2026-09-20', '2026-10-20', '2026-11-20'] as $date) {
        $ledger->move('a', 'b', $date, 4_000_000_000_000, true);
    }

    expect($ledger->following('2026-12-09'))->toBe(['a|b' => ['sharePpm' => 1_000_000, 'pending' => 0]]);
});

describe('a transfer that does not follow income stays as upstream projects it', function () {
    it('keeps a transfer that leaves the first day learnt from, whose income an earlier one had already moved', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 50000]);

        // August's pay left the day it came; the transfer of 1 September
        // moved older money, in one of the two months the pair moved anything.
        forecastCharge($checking, '2026-08-31', 10000, 'PAYROLL', $this->salary);
        sweepBetween($checking, $this->shared, '2026-08-31', 10000);
        sweepBetween($checking, $this->shared, '2026-09-01', 10000);
        forecastCharge($checking, '2026-10-15', 10000, 'PAYROLL', $this->salary);
        sweepBetween($checking, $this->shared, '2026-10-15', 10000);

        $january = collect(sweepPlan($this->user)->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBeNull()->amount->toBe(10000);
    });

    it('leaves out the one month of three whose transfer took more than had come in, as the median does', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 50000]);

        // September's transfer moved 4,000 of older money on top of the pay.
        foreach (['2026-09' => 500000, '2026-10' => 100000, '2026-11' => 100000] as $month => $moved) {
            forecastCharge($checking, "{$month}-15", 100000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $this->shared, "{$month}-15", $moved);
        }

        $plan = sweepPlan($this->user);
        $january = collect($plan->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBe(1_000_000)->amount->toBe(100000)
            ->and(sweepLandings($plan, $checking, $this->shared, '2027-01'))->toBe(['2027-01-15' => 100000]);
    });

    it('keeps a pair whole when two of its three months took more than had come in', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 50000]);

        foreach (['2026-09' => 101000, '2026-10' => 100000, '2026-11' => 102000] as $month => $moved) {
            forecastCharge($checking, "{$month}-15", 100000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $this->shared, "{$month}-15", $moved);
        }

        $january = collect(sweepPlan($this->user)->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBeNull()->amount->toBe(101000)->date->toBe('2027-01-15');
    });

    it('projects what comes back as a transfer of its own, so the account keeps the net of the two', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 50000]);

        // 1,000 goes on the day it is paid, and 900 of it comes back a few days later.
        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($checking, "{$month}-10", 100000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $this->shared, "{$month}-10", 100000);
            sweepBetween($this->shared, $checking, "{$month}-15", 90000);
        }

        $plan = sweepPlan($this->user);
        $january = collect($plan->transferEstimates)->where('month', '2027-01');
        $months = sweepMonths($plan, $checking);

        // The pay moves on whole with the income, and the 900 come back on
        // their own day: moving the 1,000 alone would close 900 a month short.
        expect($january->firstWhere('fromAccountId', $checking->id))->incomeSharePpm->toBe(1_000_000)->amount->toBe(100000)
            ->and($january->firstWhere('toAccountId', $checking->id))->fromAccountId->toBe($this->shared->id)->incomeSharePpm->toBeNull()->amount->toBe(90000)->date->toBe('2027-01-15')
            ->and(sweepLandings($plan, $checking, $this->shared, '2027-01'))->toBe(['2027-01-10' => 100000])
            ->and(sweepLandings($plan, $this->shared, $checking, '2027-01'))->toBe(['2027-01-15' => 90000])
            ->and($months['2027-01'])->toMatchArray(['income' => 100000, 'transfers' => -10000, 'close' => $months['2026-12']['close'] + 90000]);
    });

    it('keeps the net of a pair one way of which follows income in too few months to have a median of its own', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        $second = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Second', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 500000]);

        // A standing order out each month; the other account is paid on
        // the 20th, and once sent 900 of its pay back.
        foreach (['2026-09' => 90000, '2026-10' => 100000, '2026-11' => 110000] as $month => $moved) {
            sweepBetween($checking, $second, "{$month}-05", $moved);
            forecastCharge($second, "{$month}-20", 100000, 'PAYROLL', $this->salary);
        }
        sweepBetween($second, $checking, '2026-11-20', 90000);

        $january = collect(sweepPlan($this->user)->transferEstimates)->filter(fn (TransferEstimate $estimate): bool => $estimate->touches($checking->id) && $estimate->month === '2027-01')->values();

        // 900, 1,000 and 1,100 less the 900: the middle month nets 900.
        expect($january)->toHaveCount(1)
            ->and($january[0])->fromAccountId->toBe($checking->id)->incomeSharePpm->toBeNull()->amount->toBe(90000)->date->toBe('2027-01-05');
    });

    it('reads far enough back for a transfer from before the months to take its own income, not what a later one moved', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 50000]);

        // Two pays in August: the first left for another account on the
        // 23rd, the second waited and left with the 500 of 1 September.
        forecastCharge($checking, '2026-08-21', 100000, 'PAYROLL', $this->salary);
        forecastCharge($checking, '2026-08-22', 100000, 'PAYROLL', $this->salary);
        forecastCharge($checking, '2026-09-01', 50000, 'CLIENT INVOICE', $this->freelance);
        sweepBetween($checking, $this->savings, '2026-08-23', 100000);
        sweepBetween($checking, $this->shared, '2026-09-01', 150000);
        foreach (['2026-10' => 100000, '2026-11' => 110000] as $month => $moved) {
            forecastCharge($checking, "{$month}-15", 100000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $this->shared, "{$month}-15", $moved);
        }

        $january = collect(sweepPlan($this->user)->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        expect($january)->toAccountId->toBe($this->shared->id)->incomeSharePpm->toBe(1_000_000);
    });

    it('keeps the net of a pair whose money also comes back when neither way follows income', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 100000]);

        // A standing order on the 10th, before the pay of the 25th, and 200 of it back on the 15th.
        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($checking, "{$month}-25", 200000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $this->shared, "{$month}-10", 50000);
            sweepBetween($this->shared, $checking, "{$month}-15", 20000);
        }

        $january = collect(sweepPlan($this->user)->transferEstimates)->filter(fn (TransferEstimate $estimate): bool => $estimate->touches($checking->id) && $estimate->month === '2027-01')->values();

        expect($january)->toHaveCount(1)
            ->and($january[0])->fromAccountId->toBe($checking->id)->incomeSharePpm->toBeNull()->amount->toBe(30000)->date->toBe('2027-01-10');
    });

    it('keeps a standing order that leaves before the salary on its usual day, whole', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 100000]);

        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($checking, "{$month}-25", 200000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $this->shared, "{$month}-10", 50000);
        }

        $plan = sweepPlan($this->user);
        $january = collect($plan->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBeNull()->amount->toBe(50000)->date->toBe('2027-01-10')
            ->and(sweepLandings($plan, $checking, $this->shared, '2027-01'))->toBe(['2027-01-10' => 50000]);
    });

    it('keeps a transfer that takes a little more than the income whole, so the shortfall it causes still shows', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 5000]);

        // 1,000 comes in and 1,100 leaves the next day: nine tenths of it
        // is the income's, but more goes than comes.
        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($checking, "{$month}-20", 100000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $this->shared, "{$month}-21", 110000);
        }

        $plan = sweepPlan($this->user);
        $january = collect($plan->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBeNull()->amount->toBe(110000)->date->toBe('2027-01-21')
            ->and(sweepMonths($plan, $checking)['2027-01']['min'])->toBeLessThan(0);
    });

    it('keeps it whole too when later income of the month would make up for the difference', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 5000]);

        // Over the month as much comes in as goes out, but on the 21st
        // 1,100 leaves an account that only got 1,000.
        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($checking, "{$month}-20", 100000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $this->shared, "{$month}-21", 110000);
            forecastCharge($checking, "{$month}-28", 10000, 'CLIENT INVOICE', $this->freelance);
        }

        $plan = sweepPlan($this->user);
        $january = collect($plan->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBeNull()->amount->toBe(110000)->date->toBe('2027-01-21')
            ->and(sweepMonths($plan, $checking)['2027-01']['min'])->toBeLessThan(0);
    });

    it('learns the share from the complete months only, whatever the month in progress brought', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 1100000]);

        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($checking, "{$month}-20", 100000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $this->shared, "{$month}-20", 100000);
        }
        // A one-off 10,000 this month that stayed in the account.
        forecastCharge($checking, '2026-12-02', 1000000, 'INHERITANCE', $this->freelance);

        $plan = sweepPlan($this->user);
        $january = collect($plan->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBe(1_000_000)->amount->toBe(100000)
            ->and(sweepLandings($plan, $checking, $this->shared, '2027-01'))->toBe(['2027-01-20' => 100000]);
    });

    it('counts the income of the last day of a month for the transfer that moved it on the first of the next', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 10000]);

        // Paid on the last day of August to November, moved on the 1st.
        foreach (['2026-08-31' => '2026-09-01', '2026-09-30' => '2026-10-01', '2026-10-31' => '2026-11-01', '2026-11-30' => '2026-12-01'] as $paid => $moved) {
            forecastCharge($checking, $paid, 100000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $this->shared, $moved, 100000);
        }

        $january = collect(sweepPlan($this->user)->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBe(1_000_000)->amount->toBe(100000);
    });

    it('keeps a transfer that moves more than the income that landed before it', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 900000]);

        // 500 comes in and 3,000 leaves the next day: under three quarters
        // of it is the income's, so it is not the income being moved on.
        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($checking, "{$month}-14", 50000, 'REFUND OF TAXES', $this->freelance);
            sweepBetween($checking, $this->shared, "{$month}-15", 300000);
        }

        $january = collect(sweepPlan($this->user)->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBeNull()->amount->toBe(300000)->date->toBe('2027-01-15');
    });

    it('keeps a transfer out of an account the forecast leaves out, which has no projected income to move with', function () {
        $payroll = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Payroll', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        $daily = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $daily->id, 'balance_date' => '2026-12-08', 'balance' => 100000]);
        ForecastAccountSetting::factory()->create(['account_id' => $payroll->id, 'included' => false]);

        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($payroll, "{$month}-25", 200000, 'PAYROLL', $this->salary);
            sweepBetween($payroll, $daily, "{$month}-25", 200000);
        }

        $plan = sweepPlan($this->user);
        $january = collect($plan->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->toAccountId === $daily->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBeNull()->amount->toBe(200000)->date->toBe('2027-01-25')
            ->and(sweepMonths($plan, $daily)['2027-01']['transfers'])->toBe(200000);
    });

    it('follows income that paid a line the user made, which the estimates leave out', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 100000]);
        $line = ForecastItem::factory()->amount(200000)->create(['user_id' => $this->user->id, 'account_id' => $checking->id, 'space_id' => $checking->space_id, 'name' => 'Salary', 'frequency' => ForecastFrequency::Monthly, 'anchor_date' => '2026-01-25', 'category_id' => $this->salary->id]);

        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            $payment = forecastCharge($checking, "{$month}-25", 200000, 'PAYROLL', $this->salary);
            // The listener matches a payment it recognises as soon as it is booked.
            ForecastMatch::query()->where('transaction_id', $payment->id)->exists()
                || ForecastMatch::factory()->create(['forecast_item_id' => $line->id, 'transaction_id' => $payment->id, 'occurrence_date' => "{$month}-25"]);
            sweepBetween($checking, $this->shared, "{$month}-26", 150000);
        }

        expect(ForecastMatch::query()->where('forecast_item_id', $line->id)->count())->toBe(3);

        $plan = sweepPlan($this->user);
        $january = collect($plan->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $checking->id && $estimate->month === '2027-01');

        // The line lands on the 25th, so the transfer moves that day.
        expect($january)->incomeSharePpm->toBe(750000)->amount->toBe(150000)
            ->and(sweepLandings($plan, $checking, $this->shared, '2027-01'))->toBe(['2027-01-25' => 150000]);
    });

    it('keeps a card payment whole even when it is charged right after the salary', function () {
        $checking = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        $card = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Card', 'type' => AccountType::CreditCard, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 100000]);

        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($checking, "{$month}-25", 200000, 'PAYROLL', $this->salary);
            sweepBetween($checking, $card, "{$month}-26", 90000);
        }

        $january = collect(sweepPlan($this->user)->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->toAccountId === $card->id && $estimate->month === '2027-01');

        expect($january)->incomeSharePpm->toBeNull()->amount->toBe(90000)->date->toBe('2027-01-26');
    });
});

/*
 * A pass-through account that also gets a monthly budget back: each income
 * is moved on to savings, now the day it lands, now a week later with the
 * next one, once with a little more than had come in; and on the last days
 * of the month savings sends back what the next month may spend.
 */
describe('an account that moves its income on and gets a monthly budget back', function () {
    beforeEach(function () {
        $this->daily = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Daily', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        AccountBalance::factory()->create(['account_id' => $this->daily->id, 'balance_date' => '2026-12-08', 'balance' => 60000]);
        $food = forecastExpenseCategory($this->user, name: 'Food');

        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($this->daily, "{$month}-23", 300000, 'PAYROLL', $this->salary);
            forecastCharge($this->daily, "{$month}-30", 260000, 'BENEFIT', $this->benefit);

            foreach ([5, 15, 25] as $day) {
                forecastCharge($this->daily, sprintf('%s-%02d', $month, $day), -12000, 'MARKET', $food);
            }
        }
        forecastCharge($this->daily, '2026-12-03', -10000, 'MARKET', $food);

        // September: each income leaves the day it lands, the second with 90 more.
        sweepBetween($this->daily, $this->shared, '2026-09-23', 300000);
        sweepBetween($this->daily, $this->shared, '2026-09-30', 269000);
        sweepBetween($this->shared, $this->daily, '2026-09-30', 40000);
        // October: the pay waits a week and leaves with the benefit.
        sweepBetween($this->daily, $this->shared, '2026-10-30', 560000);
        sweepBetween($this->shared, $this->daily, '2026-10-31', 250000);
        // November: each the day it lands.
        sweepBetween($this->daily, $this->shared, '2026-11-23', 300000);
        sweepBetween($this->daily, $this->shared, '2026-11-30', 260000);
        sweepBetween($this->shared, $this->daily, '2026-11-30', 38000);
    });

    it('follows the income one way and brings the budget back the other, each on its own row', function () {
        $december = collect(sweepPlan($this->user)->transferEstimates)->filter(fn (TransferEstimate $estimate): bool => $estimate->touches($this->daily->id) && $estimate->month === '2026-12');

        // Every pay and benefit went on, the 90 of older money apart; of
        // what came back, 400 is the middle month.
        expect($december)->toHaveCount(2)
            ->and($december->firstWhere('fromAccountId', $this->daily->id))->toAccountId->toBe($this->shared->id)->incomeSharePpm->toBe(1_000_000)->amount->toBe(560000)
            ->and($december->firstWhere('toAccountId', $this->daily->id))->fromAccountId->toBe($this->shared->id)->incomeSharePpm->toBeNull()->amount->toBe(40000)->date->toBe('2026-12-30');
    });

    it('draws no shortfall in the month in progress', function () {
        $plan = sweepPlan($this->user);
        $months = sweepMonths($plan, $this->daily);

        expect(sweepLandings($plan, $this->daily, $this->shared, '2026-12'))->toBe(['2026-12-23' => 300000, '2026-12-30' => 260000])
            ->and(sweepLandings($plan, $this->shared, $this->daily, '2026-12'))->toBe(['2026-12-30' => 40000])
            // 600.00 to start with, less the 260.00 still to spend, until the 400.00 come back.
            ->and($months['2026-12'])->toMatchArray(['income' => 560000, 'expenses' => 26000, 'transfers' => -520000, 'min' => 34000, 'close' => 74000])
            ->and($months['2026-12']['pessimisticMin'])->toBeGreaterThan(0)
            ->and(app(ForecastAlertEvaluator::class)->evaluate(array_values($months), 0))->toMatchArray(['level' => 'ok', 'month' => null, 'softMonths' => []]);
    });

    it('shows both ways in the plan and tells get_forecast the same', function () {
        $rows = collect(app(ForecastPresenter::class)->present($this->user, $this->user->current_space_id, $this->daily->id, 12)['forecast']['plan']['transfers'])->where('source', 'estimate')->keyBy('direction');
        $response = WhisperMoneyServer::actingAs($this->user)->tool(GetForecast::class, ['account' => $this->daily->id])->assertOk()->assertHasNoErrors();
        $account = json_decode((string) (fn () => $this->response->toArray()['result']['content'][0]['text'])->call($response), true)['accounts'][0];

        expect($rows['out']['amounts'])->toMatchArray(['2026-12' => -560000, '2027-01' => -560000])
            ->and($rows['in']['amounts'])->toMatchArray(['2026-12' => 40000, '2027-01' => 40000])
            ->and($account['alert'])->toMatchArray(['level' => 'ok', 'strong_month' => null, 'soft_months' => []])
            ->and($account['months'][0])->toMatchArray(['month' => '2026-12', 'alert_level' => 'ok']);
    });
});

describe('the income a transfer reaches', function () {
    /**
     * A pay of 1,000 on 10 September, and what the ledger says of the
     * transfers that followed it.
     *
     * @param  array<string, int>  $transfers  By date.
     * @param  array<string, int>  $laterIncome  By date.
     * @return array<string, array{sharePpm: int, pending: int}>
     */
    function followingAfterPay(array $transfers, array $laterIncome = []): array
    {
        $ledger = new FollowingIncomeLedger('2026-09-01', '2026-09-30');

        foreach (['2026-09-10' => 100000, ...$laterIncome] as $date => $amount) {
            $ledger->land('a', $date, $amount);
        }

        foreach ($transfers as $date => $amount) {
            $ledger->move('a', 'b', $date, $amount, true);
        }

        return $ledger->following('2026-10-15');
    }

    it('reaches an income that waited up to ten days and left with the next one', function () {
        expect(followingAfterPay(['2026-09-20' => 150000], ['2026-09-20' => 50000]))->toBe(['a|b' => ['sharePpm' => 1_000_000, 'pending' => 0]])
            ->and(followingAfterPay(['2026-09-21' => 150000], ['2026-09-21' => 50000]))->toBe([]);
    });

    it('does not reach it for a transfer that moves on no income of its own days: that is a standing order', function () {
        expect(followingAfterPay(['2026-09-16' => 100000]))->toBe([])
            ->and(followingAfterPay(['2026-09-16' => 60000]))->toBe([]);
    });

    it('reaches an income that waited only whole', function () {
        expect(followingAfterPay(['2026-09-20' => 120000], ['2026-09-20' => 50000]))->toBe([]);
    });

    it('leaves what a transfer left behind to a later one only for three days', function () {
        expect(followingAfterPay(['2026-09-10' => 40000, '2026-09-13' => 60000]))->toBe(['a|b' => ['sharePpm' => 1_000_000, 'pending' => 0]])
            ->and(followingAfterPay(['2026-09-10' => 40000, '2026-09-14' => 60000]))->toBe([]);
    });

    it('takes a transfer of the first days after the months for the share, never as a month of its own', function () {
        $ledger = new FollowingIncomeLedger('2026-09-01', '2026-11-30');

        // September took 100 more than had come in. November's pay waited
        // and left with the 200 of 7 December: it is no third month to
        // outvote September.
        foreach (['2026-09-10' => 110000, '2026-10-10' => 100000] as $date => $moved) {
            $ledger->land('a', $date, 100000);
            $ledger->move('a', 'b', $date, $moved, true);
        }
        $ledger->land('a', '2026-11-30', 100000);
        $ledger->land('a', '2026-12-07', 20000);
        $ledger->move('a', 'b', '2026-12-07', 120000, true);

        expect($ledger->following('2026-12-09'))->toBe([]);
    });

    it('does not count in the share an income that came and left before the months learnt from', function () {
        $ledger = new FollowingIncomeLedger('2026-09-01', '2026-09-30');
        $ledger->land('a', '2026-08-30', 100000);
        $ledger->land('a', '2026-09-10', 100000);
        $ledger->move('a', 'b', '2026-08-30', 100000, false);
        $ledger->move('a', 'b', '2026-09-10', 100000, true);

        expect($ledger->following('2026-10-15'))->toBe(['a|b' => ['sharePpm' => 1_000_000, 'pending' => 0]]);
    });

    it('still asks, the first day, only for the income no transfer of the pair has gone by', function () {
        $ledger = new FollowingIncomeLedger('2026-09-01', '2026-09-30');

        // Half of September's pay stays, each month; October's came six
        // days ago and nothing has left since.
        foreach (['2026-09-10', '2026-10-09'] as $date) {
            $ledger->land('a', $date, 100000);
        }
        $ledger->move('a', 'b', '2026-09-10', 50000, true);

        expect($ledger->following('2026-10-15'))->toBe(['a|b' => ['sharePpm' => 500000, 'pending' => 50000]]);

        // Once the pair moved its half that day, the other half is there to stay.
        $ledger = new FollowingIncomeLedger('2026-09-01', '2026-09-30');
        foreach (['2026-09-10', '2026-10-09'] as $date) {
            $ledger->land('a', $date, 100000);
            $ledger->move('a', 'b', $date, 50000, true);
        }

        expect($ledger->following('2026-10-15'))->toBe(['a|b' => ['sharePpm' => 500000, 'pending' => 0]]);
    });
});
