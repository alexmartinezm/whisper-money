<?php

use App\Enums\AccountType;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\ForecastAccountSetting;
use App\Models\ForecastAlert;
use App\Models\ForecastItem;
use App\Models\ForecastTransferAdjustment;
use App\Models\User;
use App\Services\Forecast\Data\FollowingTransfer;
use App\Services\Forecast\Data\ForecastPlan;
use App\Services\Forecast\Data\Occurrence;
use App\Services\Forecast\Data\TransferEstimate;
use App\Services\Forecast\ForecastAlertService;
use App\Services\Forecast\ForecastPlanBuilder;
use App\Services\Forecast\ForecastPresenter;
use App\Services\Forecast\ForecastProjector;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;

/*
 * Sync adaptation: the fork's own. Upstream shows the usual transfers
 * between the user's accounts and lets nobody change them, so a transfer
 * the user stopped, or now makes from another account, kept being
 * projected for the three months its history takes to forget it. Here its
 * cells take the user's word: stopped, another figure or other accounts,
 * for one month or from it on, and back to what the history says.
 *
 * The clock is fixed on 10 Dec 2026.
 */

/**
 * What leaves $from and lands in $to, as two bank rows.
 */
function usualTransfer(Account $from, Account $to, string $date, int $amount): void
{
    forecastCharge($from, $date, -$amount, 'To '.$to->name);
    forecastCharge($to, $date, $amount, 'From '.$from->name);
}

function adjustedTransferPlan(User $user, int $horizonMonths = 4, ?string $startDate = null): ForecastPlan
{
    return app(ForecastPlanBuilder::class)->build($user, $user->current_space_id, horizonMonths: $horizonMonths, startDate: $startDate);
}

/**
 * The forecast page of one account over the month in progress and the three after it.
 *
 * @return array<string, mixed>
 */
function adjustedTransferPage(User $user, Account $account): array
{
    return app(ForecastPresenter::class)->present($user, $user->current_space_id, $account->id, 3)['forecast'];
}

/**
 * What the plan moves from one account to another, by date.
 *
 * @return array<string, int>
 */
function adjustedTransferMoves(ForecastPlan $plan, Account $from, Account $to): array
{
    return collect($plan->input->occurrences)
        ->filter(fn (Occurrence $occurrence): bool => $occurrence->accountId === $from->id && $occurrence->destinationAccountId === $to->id)
        ->sortBy('date')
        ->mapWithKeys(fn (Occurrence $occurrence): array => [$occurrence->date => -$occurrence->amount])
        ->all();
}

/**
 * The plan's projection: each account's months by `Y-m`, and the total's.
 *
 * @return array{accounts: array<string, array<string, array<string, int|string|null>>>, total: list<array<string, int|string|null>>}
 */
function adjustedTransferProjection(ForecastPlan $plan): array
{
    $projection = app(ForecastProjector::class)->project($plan->input);

    return [
        'accounts' => collect($projection['accounts'])->mapWithKeys(fn (array $account): array => [$account['accountId'] => collect($account['months'])->keyBy('month')->all()])->all(),
        'total' => $projection['total'],
    ];
}

/**
 * One column of an account's projected months, by `Y-m`.
 *
 * @param  array{accounts: array<string, array<string, array<string, int|string|null>>>}  $projection
 * @return array<string, int|string|null>
 */
function adjustedTransferColumn(array $projection, Account $account, string $column): array
{
    return array_map(fn (array $month): int|string|null => $month[$column], $projection['accounts'][$account->id]);
}

beforeEach(function () {
    $this->travelTo('2026-12-10 12:00:00');
    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    Feature::for($this->user)->activate(Forecast::class);

    $this->account = fn (string $name, AccountType $type, int $balance, string $currency = 'EUR'): Account => tap(
        Account::factory()->create(['user_id' => $this->user->id, 'name' => $name, 'type' => $type, 'currency_code' => $currency]),
        fn (Account $account) => AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => '2026-12-09', 'balance' => $balance]),
    );
    $this->adjust = fn (Account $from, Account $to, array $data): TestResponse => $this->actingAs($this->user)->post(route('forecast.transfers.store'), [
        'from_account_id' => $from->id,
        'to_account_id' => $to->id,
        'month' => '2026-12',
        'scope' => 'from_here',
        ...$data,
    ]);
    $this->undo = fn (Account $from, Account $to, string $month): TestResponse => $this->actingAs($this->user)->delete(route('forecast.transfers.destroy'), [
        'from_account_id' => $from->id,
        'to_account_id' => $to->id,
        'month' => $month,
    ]);
});

/*
 * A contribution of 200 on the 18th of each month, from a broker's cash
 * account that holds 30.00 to an index fund, which the user has stopped for
 * good. The history still has it in its three complete months, so the
 * forecast draws the account at -170.00 on 18 Dec, 200 lower each month
 * after, and offers a transfer from the daily account to cover it.
 */
describe('a usual transfer the user stopped', function () {
    beforeEach(function () {
        $this->cash = ($this->account)('Broker cash', AccountType::Savings, 3000);
        $this->fund = ($this->account)('Index fund', AccountType::Investment, 2000000);
        $this->daily = ($this->account)('Daily', AccountType::Checking, 500000);

        foreach (['2026-09-18', '2026-10-18', '2026-11-19'] as $date) {
            usualTransfer($this->cash, $this->fund, $date, 20000);
        }
    });

    it('warns about a contribution that will not happen, and offers a transfer to cover it, while nothing says it stopped', function () {
        $page = adjustedTransferPage($this->user, $this->cash);

        // -170.00 on 18 Dec, and 200 lower each month: the warning names the lowest month, the transfer covers it from the first.
        expect($page['projection'][0])->toMatchArray(['min' => 3000 - 20000, 'minDate' => '2026-12-18'])
            ->and($page['alert'])->toMatchArray(['level' => 'strong', 'month' => '2027-03', 'min' => 3000 - 4 * 20000])
            ->and($page['alert']['transfer'])->toMatchArray(['fromAccountId' => $this->daily->id, 'amount' => 80000, 'month' => '2026-12'])
            ->and($page['plan']['transfers'][0]['transfer'])->toBe([
                'fromAccountId' => $this->cash->id,
                'toAccountId' => $this->fund->id,
                'followsIncome' => false,
                'adjustedMonths' => [],
                'stoppedMonths' => [],
            ]);
    });

    it('drops the warning and the suggested transfer once the user stops it from December on', function () {
        ($this->adjust)($this->cash, $this->fund, ['amount' => 0])->assertRedirect()->assertSessionHasNoErrors();

        $page = adjustedTransferPage($this->user, $this->cash);
        $row = $page['plan']['transfers'][0];
        $months = ['2026-12', '2027-01', '2027-02', '2027-03'];

        expect($page['alert'])->toMatchArray(['level' => 'ok', 'month' => null, 'transfer' => null])
            ->and(array_column($page['projection'], 'min'))->toBe([3000, 3000, 3000, 3000])
            ->and(adjustedTransferMoves(adjustedTransferPlan($this->user), $this->cash, $this->fund))->toBe([])
            // The row stays, so the user can put it back.
            ->and($row['id'])->toBe('transfer-estimate:'.$this->cash->id.':'.$this->fund->id)
            ->and($row['amounts'])->toBe(array_fill_keys($months, 0))
            ->and($row['transfer'])->toMatchArray(['adjustedMonths' => $months, 'stoppedMonths' => $months])
            ->and(ForecastTransferAdjustment::query()->sole())
            ->starts_on->toDateString()->toBe('2026-12-01')
            ->ends_on->toBeNull()
            ->amount->toBe(0)
            ->space_id->toBe($this->user->current_space_id);
    });

    it('stops it for one month only, and the month after moves again', function () {
        ($this->adjust)($this->cash, $this->fund, ['amount' => 0, 'scope' => 'month'])->assertSessionHasNoErrors();

        $page = adjustedTransferPage($this->user, $this->cash);

        expect($page['alert'])->toMatchArray(['level' => 'strong', 'month' => '2027-03', 'min' => 3000 - 3 * 20000])
            ->and(array_column($page['projection'], 'min'))->toBe([3000, 3000 - 20000, 3000 - 2 * 20000, 3000 - 3 * 20000])
            ->and(array_keys(adjustedTransferMoves(adjustedTransferPlan($this->user), $this->cash, $this->fund)))->toBe(['2027-01-18', '2027-02-18', '2027-03-18'])
            ->and($page['plan']['transfers'][0]['transfer'])->toMatchArray(['adjustedMonths' => ['2026-12'], 'stoppedMonths' => ['2026-12']])
            ->and(ForecastTransferAdjustment::query()->sole()->ends_on->toDateString())->toBe('2026-12-31');
    });

    it('goes back to the estimate from a month on, and to the whole of it from the first one', function () {
        ($this->adjust)($this->cash, $this->fund, ['amount' => 0]);

        ($this->undo)($this->cash, $this->fund, '2027-02')->assertRedirect()->assertSessionHasNoErrors();

        expect(ForecastTransferAdjustment::query()->sole()->ends_on->toDateString())->toBe('2027-01-31')
            ->and(array_keys(adjustedTransferMoves(adjustedTransferPlan($this->user), $this->cash, $this->fund)))->toBe(['2027-02-18', '2027-03-18']);

        ($this->undo)($this->cash, $this->fund, '2026-12')->assertSessionHasNoErrors();

        expect(ForecastTransferAdjustment::query()->count())->toBe(0)
            ->and(adjustedTransferPage($this->user, $this->cash)['alert'])->toMatchArray(['level' => 'strong', 'month' => '2027-03', 'min' => 3000 - 4 * 20000]);
    });

    it('takes another figure for one month or from it on, the later start counting where both cover', function () {
        ($this->adjust)($this->cash, $this->fund, ['amount' => 100])->assertSessionHasNoErrors();
        ($this->adjust)($this->cash, $this->fund, ['amount' => 50, 'month' => '2027-02', 'scope' => 'month'])->assertSessionHasNoErrors();

        $page = adjustedTransferPage($this->user, $this->cash);

        expect(adjustedTransferMoves(adjustedTransferPlan($this->user), $this->cash, $this->fund))->toBe(['2026-12-18' => 100, '2027-01-18' => 100, '2027-02-18' => 50, '2027-03-18' => 100])
            ->and($page['alert']['level'])->toBe('ok')
            ->and($page['plan']['transfers'][0]['transfer'])->toMatchArray(['adjustedMonths' => ['2026-12', '2027-01', '2027-02', '2027-03'], 'stoppedMonths' => []]);

        // From January on replaces what started later, February's one month too.
        ($this->adjust)($this->cash, $this->fund, ['amount' => 70, 'month' => '2027-01'])->assertSessionHasNoErrors();

        expect(adjustedTransferMoves(adjustedTransferPlan($this->user), $this->cash, $this->fund))->toBe(['2026-12-18' => 100, '2027-01-18' => 70, '2027-02-18' => 70, '2027-03-18' => 70])
            ->and(ForecastTransferAdjustment::query()->count())->toBe(2);
    });

    it('leaves to move, in the month in progress, only what the figure has left after what already went', function () {
        usualTransfer($this->cash, $this->fund, '2026-12-05', 6000);
        ($this->adjust)($this->cash, $this->fund, ['amount' => 10000, 'scope' => 'month'])->assertSessionHasNoErrors();

        $december = collect(adjustedTransferPlan($this->user)->transferEstimates)->firstWhere('month', '2026-12');

        expect($december)->planned->toBe(10000)->moved->toBe(6000)->amount->toBe(4000)->adjusted->toBeTrue()->stopped->toBeFalse();

        // Stopped, what already went stays and nothing more leaves.
        ($this->adjust)($this->cash, $this->fund, ['amount' => 0, 'scope' => 'month']);
        $december = collect(adjustedTransferPlan($this->user)->transferEstimates)->firstWhere('month', '2026-12');

        expect($december)->planned->toBe(0)->moved->toBe(6000)->amount->toBe(0)->stopped->toBeTrue()
            ->and($december->toOccurrences())->toBe([]);
    });

    it('resolves the stored alert once the transfer is stopped', function () {
        // The hourly run only looks at a user who planned something.
        ForecastItem::factory()->amount(-1000)->create(['user_id' => $this->user->id, 'account_id' => $this->daily->id, 'anchor_date' => '2026-01-15']);
        app(ForecastAlertService::class)->refresh($this->user);

        expect(ForecastAlert::query()->where('account_id', $this->cash->id)->whereNull('resolved_at')->count())->toBeGreaterThan(0);

        ($this->adjust)($this->cash, $this->fund, ['amount' => 0]);
        app(ForecastAlertService::class)->refresh($this->user);

        expect(ForecastAlert::query()->where('account_id', $this->cash->id)->whereNull('resolved_at')->count())->toBe(0);
    });

    it('moves it to another account from a month on, keeping its day and its figure', function () {
        $other = ($this->account)('Other fund', AccountType::Investment, 0);

        ($this->adjust)($this->cash, $this->fund, ['amount' => null, 'month' => '2027-02', 'new_from_account_id' => $this->cash->id, 'new_to_account_id' => $other->id])->assertSessionHasNoErrors();

        $plan = adjustedTransferPlan($this->user);
        $rows = collect(adjustedTransferPage($this->user, $this->cash)['plan']['transfers'])->keyBy('id');
        $moved = 'transfer-estimate:'.$this->cash->id.':'.$other->id.':'.$this->cash->id.':'.$this->fund->id;

        expect(adjustedTransferMoves($plan, $this->cash, $this->fund))->toBe(['2026-12-18' => 20000, '2027-01-18' => 20000])
            ->and(adjustedTransferMoves($plan, $this->cash, $other))->toBe(['2027-02-18' => 20000, '2027-03-18' => 20000])
            // Two rows: the pair it was learnt on until January, the accounts it moves between after.
            ->and($rows->keys()->all())->toEqualCanonicalizing(['transfer-estimate:'.$this->cash->id.':'.$this->fund->id, $moved])
            ->and($rows[$moved])->toMatchArray(['name' => 'Other fund', 'amounts' => ['2027-02' => -20000, '2027-03' => -20000]])
            ->and($rows[$moved]['definition'])->toMatchArray(['accountId' => $this->cash->id, 'destinationAccountId' => $other->id])
            // Its adjustments stay under the pair the history is on.
            ->and($rows[$moved]['transfer'])->toMatchArray(['fromAccountId' => $this->cash->id, 'toAccountId' => $this->fund->id, 'adjustedMonths' => ['2027-02', '2027-03']])
            ->and($plan->occurrenceNames()[$moved])->toBe('Broker cash → Other fund');
    });

    it('keeps a figure and the accounts apart: stopping one month leaves where it goes alone', function () {
        $other = ($this->account)('Other fund', AccountType::Investment, 0);
        ($this->adjust)($this->cash, $this->fund, ['new_from_account_id' => $this->cash->id, 'new_to_account_id' => $other->id])->assertSessionHasNoErrors();
        ($this->adjust)($this->cash, $this->fund, ['amount' => 0, 'month' => '2027-01', 'scope' => 'month'])->assertSessionHasNoErrors();

        expect(array_keys(adjustedTransferMoves(adjustedTransferPlan($this->user), $this->cash, $other)))->toBe(['2026-12-18', '2027-02-18', '2027-03-18']);

        // Back to the estimate's figure, the accounts kept; then all of it.
        ($this->adjust)($this->cash, $this->fund, ['amount' => 0]);
        ($this->adjust)($this->cash, $this->fund, ['estimate' => true])->assertSessionHasNoErrors();

        expect(array_keys(adjustedTransferMoves(adjustedTransferPlan($this->user), $this->cash, $other)))->toBe(['2026-12-18', '2027-01-18', '2027-02-18', '2027-03-18'])
            ->and(ForecastTransferAdjustment::query()->sole()->new_to_account_id)->toBe($other->id);

        // The pair it was learnt on puts it back where the history has it.
        ($this->adjust)($this->cash, $this->fund, ['new_from_account_id' => $this->cash->id, 'new_to_account_id' => $this->fund->id])->assertSessionHasNoErrors();

        expect(ForecastTransferAdjustment::query()->count())->toBe(0);
    });

    it('counts, in the month in progress, what already went between the accounts it was moved to', function () {
        $other = ($this->account)('Other fund', AccountType::Investment, 0);
        // The user already made December's contribution to the new fund.
        usualTransfer($this->cash, $other, '2026-12-04', 20000);
        ($this->adjust)($this->cash, $this->fund, ['new_from_account_id' => $this->cash->id, 'new_to_account_id' => $other->id])->assertSessionHasNoErrors();

        $plan = adjustedTransferPlan($this->user);

        expect(collect($plan->transferEstimates)->firstWhere('month', '2026-12'))->moved->toBe(20000)->amount->toBe(0)
            ->and(array_keys(adjustedTransferMoves($plan, $this->cash, $other)))->toBe(['2027-01-18', '2027-02-18', '2027-03-18']);
    });

    it('counts a payment between the new accounts once, when two transfers were moved to them', function () {
        $other = ($this->account)('Other fund', AccountType::Investment, 0);
        $pension = ($this->account)('Pension', AccountType::Retirement, 0);

        // A second routine out of the same account, 300 on the 11th, still to come this month.
        foreach (['2026-09-11', '2026-10-11', '2026-11-11'] as $date) {
            usualTransfer($this->cash, $pension, $date, 30000);
        }

        // One payment of 200 to the new fund, then both routines are moved there.
        usualTransfer($this->cash, $other, '2026-12-04', 20000);
        ($this->adjust)($this->cash, $this->fund, ['new_to_account_id' => $other->id])->assertSessionHasNoErrors();
        ($this->adjust)($this->cash, $pension, ['new_to_account_id' => $other->id])->assertSessionHasNoErrors();

        $december = collect(adjustedTransferPlan($this->user)->transferEstimates)->where('month', '2026-12');

        // The 200 pay one of them, not both: 300 are still to move.
        expect($december->sum('moved'))->toBe(20000)
            ->and($december->sum('amount'))->toBe(30000)
            ->and(array_sum(adjustedTransferMoves(adjustedTransferPlan($this->user, 1), $this->cash, $other)))->toBe(30000);
    });

    it('takes either side of the accounts on its own, the other staying as it is in force', function () {
        $other = ($this->account)('Other fund', AccountType::Investment, 0);
        // As from a sheet opened before the first edit: each names only the side it changed.
        ($this->adjust)($this->cash, $this->fund, ['new_to_account_id' => $other->id])->assertSessionHasNoErrors();
        ($this->adjust)($this->cash, $this->fund, ['month' => '2027-01', 'new_from_account_id' => $this->daily->id])->assertSessionHasNoErrors();

        $plan = adjustedTransferPlan($this->user);

        expect(array_keys(adjustedTransferMoves($plan, $this->cash, $other)))->toBe(['2026-12-18'])
            ->and(array_keys(adjustedTransferMoves($plan, $this->daily, $other)))->toBe(['2027-01-18', '2027-02-18', '2027-03-18'])
            ->and(adjustedTransferMoves($plan, $this->daily, $this->fund))->toBe([]);
    });

    it('reads the side an account edit leaves alone when it writes, so two edits sent at the same moment both count', function (string $racedFrom, string $racedTo, ?string $error) {
        $other = ($this->account)('Other fund', AccountType::Investment, 0);
        $ids = ['cash' => $this->cash->id, 'fund' => $this->fund->id, 'daily' => $this->daily->id, 'other' => $other->id];
        // While this request waits its turn to write, another one, validated at the same moment, changes the other side.
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced, $ids, $racedFrom, $racedTo): void {
            if (! $raced && str_contains($query->sql, 'for update')) {
                $raced = true;
                ForecastTransferAdjustment::factory()->create([
                    'user_id' => $this->user->id,
                    'from_account_id' => $this->cash->id,
                    'to_account_id' => $this->fund->id,
                    'starts_on' => '2026-12-01',
                    'amount' => null,
                    'new_from_account_id' => $ids[$racedFrom],
                    'new_to_account_id' => $ids[$racedTo],
                ]);
            }
        });

        $response = ($this->adjust)($this->cash, $this->fund, ['new_to_account_id' => $other->id]);

        expect($raced)->toBeTrue();

        if ($error === null) {
            // Its source and this one's destination: neither edit is lost.
            $response->assertSessionHasNoErrors();
            $stored = ForecastTransferAdjustment::query()->sole();
            expect([$stored->new_from_account_id, $stored->new_to_account_id])->toBe([$this->daily->id, $other->id]);
        } else {
            // The two would meet on one account: this one is refused and writes nothing. (The other's row is
            // written here on this request's own connection, so its transaction takes it back with it.)
            $response->assertSessionHasErrors($error);
            expect(ForecastTransferAdjustment::query()->where('new_to_account_id', $other->id)->exists())->toBeFalse();
        }
    })->with([
        'the other moved where it leaves from' => ['daily', 'fund', null],
        'the other moved it to leave from the account this one sends it to' => ['other', 'fund', 'new_to_account_id'],
    ]);

    it('counts what already went between the new accounts against the figure the user set', function () {
        $other = ($this->account)('Other fund', AccountType::Investment, 0);
        // 300 already went to the new fund this month; the contribution of 200 is moved there and raised to 400.
        usualTransfer($this->cash, $other, '2026-12-04', 30000);
        ($this->adjust)($this->cash, $this->fund, ['new_to_account_id' => $other->id, 'amount' => 40000, 'scope' => 'month'])->assertSessionHasNoErrors();

        $plan = adjustedTransferPlan($this->user);

        // 100 are left of the 400, not the 200 the history gives less what it could take of the payment.
        expect(collect($plan->transferEstimates)->firstWhere('month', '2026-12'))->planned->toBe(40000)->moved->toBe(30000)->amount->toBe(10000)
            ->and(adjustedTransferMoves($plan, $this->cash, $other)['2026-12-18'])->toBe(10000);
    });

    it('gives a stopped transfer none of what already went between the accounts it shares with another', function () {
        $other = ($this->account)('Other fund', AccountType::Investment, 0);
        $pension = ($this->account)('Pension', AccountType::Retirement, 0);

        foreach (['2026-09-11', '2026-10-11', '2026-11-11'] as $date) {
            usualTransfer($this->cash, $pension, $date, 30000);
        }

        // Both routines are moved to the new fund; the first one is stopped this month, and 200 already went.
        usualTransfer($this->cash, $other, '2026-12-04', 20000);
        ($this->adjust)($this->cash, $pension, ['new_to_account_id' => $other->id, 'amount' => 0, 'scope' => 'month'])->assertSessionHasNoErrors();
        ($this->adjust)($this->cash, $this->fund, ['new_to_account_id' => $other->id])->assertSessionHasNoErrors();

        $december = collect(adjustedTransferPlan($this->user)->transferEstimates)->where('month', '2026-12')->keyBy('learntToAccountId');

        // The payment is the running contribution's: nothing is left of it, and the stopped one took nothing.
        expect($december[$pension->id])->stopped->toBeTrue()->moved->toBe(0)->amount->toBe(0)
            ->and($december[$this->fund->id])->moved->toBe(20000)->amount->toBe(0);
    });

    it('reads "this month" on the owner\'s calendar, on either side of UTC', function (string $timezone, string $now, string $over, string $inProgress) {
        $this->travelTo($now);
        $this->user->forceFill(['timezone' => $timezone])->save();
        usualTransfer($this->cash, $this->fund, '2026-08-18', 20000);

        // A month that is over for the owner cannot change; theirs in progress can.
        ($this->adjust)($this->cash, $this->fund, ['amount' => 0, 'month' => $over])->assertSessionHasErrors('month');
        ($this->adjust)($this->cash, $this->fund, ['amount' => 0, 'month' => $inProgress, 'scope' => 'month'])->assertSessionHasNoErrors();

        expect(ForecastTransferAdjustment::query()->sole()->starts_on->toDateString())->toBe($inProgress.'-01')
            ->and(collect(adjustedTransferPlan($this->user)->transferEstimates)->firstWhere('month', $inProgress))->stopped->toBeTrue();
    })->with([
        'Auckland, already 1 December there' => ['Pacific/Auckland', '2026-11-30 11:30:00', '2026-11', '2026-12'],
        'Los Angeles, still 30 November there' => ['America/Los_Angeles', '2026-12-01 07:30:00', '2026-10', '2026-11'],
    ]);

    it('refuses what cannot be saved, and writes nothing', function (array $data, string $field) {
        $dollars = ($this->account)('Dollars', AccountType::Savings, 0, 'USD');
        $leftOut = ($this->account)('Left out', AccountType::Savings, 0);
        ForecastAccountSetting::query()->create(['account_id' => $leftOut->id, 'included' => false]);
        $ids = ['cash' => $this->cash->id, 'fund' => $this->fund->id, 'dollars' => $dollars->id, 'left out' => $leftOut->id];

        ($this->adjust)($this->cash, $this->fund, array_map(fn (mixed $value): mixed => $ids[$value] ?? $value, $data))->assertSessionHasErrors($field);

        expect(ForecastTransferAdjustment::query()->count())->toBe(0);
    })->with([
        'nothing to change' => [[], 'amount'],
        'a negative figure' => [['amount' => -1], 'amount'],
        'a figure and the estimate\'s at once' => [['amount' => 100, 'estimate' => true], 'amount'],
        'a month that is over' => [['amount' => 0, 'month' => '2026-11'], 'month'],
        'no scope' => [['amount' => 0, 'scope' => 'always'], 'scope'],
        'the same account on both sides' => [['new_from_account_id' => 'cash', 'new_to_account_id' => 'cash'], 'new_to_account_id'],
        'the account it already leaves, as where it goes' => [['new_to_account_id' => 'cash'], 'new_to_account_id'],
        'the account it already goes to, as the one it leaves' => [['new_from_account_id' => 'fund'], 'new_from_account_id'],
        'an account in another currency' => [['new_from_account_id' => 'cash', 'new_to_account_id' => 'dollars'], 'new_to_account_id'],
        'an account the forecast leaves out' => [['new_from_account_id' => 'cash', 'new_to_account_id' => 'left out'], 'new_to_account_id'],
    ]);

    it('reads a pair the user moves nothing between as a transfer that does not exist', function () {
        // The other way round, and an account with no transfer at all.
        ($this->adjust)($this->fund, $this->cash, ['amount' => 0])->assertNotFound();
        ($this->adjust)($this->cash, $this->daily, ['amount' => 0])->assertNotFound();
        ($this->undo)($this->fund, $this->cash, '2026-12')->assertNotFound();

        expect(ForecastTransferAdjustment::query()->count())->toBe(0);
    });

    it('does nothing with an adjustment whose pair the history no longer moves', function () {
        ($this->adjust)($this->cash, $this->fund, ['amount' => 0]);
        $this->travelTo('2027-03-10 12:00:00');

        // Three complete months without the contribution: the estimate is gone, and its row with it.
        expect(adjustedTransferPlan($this->user)->transferEstimates)->toBe([])
            ->and(ForecastTransferAdjustment::query()->count())->toBe(1);
    });
});

/*
 * Every salary lands in a business account and is moved on to a broker's
 * cash account the same day; from there a monthly budget goes to the joint
 * account on the 25th and a smaller one comes back to the business account
 * on the 27th. From December the user does all of it through another
 * broker account, which the history knows nothing about yet.
 */
describe('a routine that moved to another account', function () {
    beforeEach(function () {
        $this->business = ($this->account)('Business', AccountType::Checking, 40000);
        $this->broker = ($this->account)('Broker personal', AccountType::Savings, 1000000);
        $this->newBroker = ($this->account)('Broker joint', AccountType::Savings, 200000);
        $this->joint = ($this->account)('Joint', AccountType::Checking, 100000);
        $this->salary = forecastIncomeCategory($this->user, name: 'Salary');
        $this->company = forecastExpenseCategory($this->user, name: 'Company');

        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            forecastCharge($this->business, "{$month}-20", 300000, 'PAYROLL', $this->salary);
            usualTransfer($this->business, $this->broker, "{$month}-20", 300000);
            usualTransfer($this->broker, $this->joint, "{$month}-25", 240000);
            usualTransfer($this->broker, $this->business, "{$month}-27", 45000);
            forecastCharge($this->business, "{$month}-12", -45000, 'SUPPLIER', $this->company);
        }

        $this->moveRoutine = function (string $month = '2026-12'): void {
            ($this->adjust)($this->business, $this->broker, ['month' => $month, 'new_from_account_id' => $this->business->id, 'new_to_account_id' => $this->newBroker->id])->assertSessionHasNoErrors();
            ($this->adjust)($this->broker, $this->joint, ['month' => $month, 'new_from_account_id' => $this->newBroker->id, 'new_to_account_id' => $this->joint->id])->assertSessionHasNoErrors();
            ($this->adjust)($this->broker, $this->business, ['month' => $month, 'new_from_account_id' => $this->newBroker->id, 'new_to_account_id' => $this->business->id])->assertSessionHasNoErrors();
        };
    });

    it('learns the three transfers from the history: the sweep follows the salary, the other two have their day', function () {
        $plan = adjustedTransferPlan($this->user);
        $sweep = collect($plan->transferEstimates)->first(fn (TransferEstimate $estimate): bool => $estimate->fromAccountId === $this->business->id);

        expect($sweep)->incomeSharePpm->toBe(1_000_000)
            ->and(adjustedTransferMoves($plan, $this->business, $this->broker))->toBe(['2026-12-20' => 300000, '2027-01-20' => 300000, '2027-02-20' => 300000, '2027-03-20' => 300000])
            ->and(adjustedTransferMoves($plan, $this->broker, $this->joint))->toBe(['2026-12-25' => 240000, '2027-01-25' => 240000, '2027-02-25' => 240000, '2027-03-25' => 240000])
            ->and(adjustedTransferMoves($plan, $this->broker, $this->business))->toBe(['2026-12-27' => 45000, '2027-01-27' => 45000, '2027-02-27' => 45000, '2027-03-27' => 45000])
            ->and(collect($plan->input->occurrences)->filter(fn (Occurrence $occurrence): bool => $occurrence->accountId === $this->newBroker->id || $occurrence->destinationAccountId === $this->newBroker->id))->toBeEmpty();
    });

    it('moves the sweep and the budgets back to the new account from December, with the same total and the same business account', function () {
        $before = adjustedTransferPlan($this->user);
        $was = adjustedTransferProjection($before);

        ($this->moveRoutine)();

        $after = adjustedTransferPlan($this->user);
        $now = adjustedTransferProjection($after);
        $sweep = 'transfer-estimate:'.$this->business->id.':'.$this->newBroker->id.':'.$this->business->id.':'.$this->broker->id;

        // The same days and amounts, through the new account; the old one moves nothing.
        expect(adjustedTransferMoves($after, $this->business, $this->newBroker))->toBe(adjustedTransferMoves($before, $this->business, $this->broker))
            ->and(adjustedTransferMoves($after, $this->newBroker, $this->joint))->toBe(adjustedTransferMoves($before, $this->broker, $this->joint))
            ->and(adjustedTransferMoves($after, $this->newBroker, $this->business))->toBe(adjustedTransferMoves($before, $this->broker, $this->business))
            ->and(collect($after->input->occurrences)->filter(fn (Occurrence $occurrence): bool => $occurrence->accountId === $this->broker->id || $occurrence->destinationAccountId === $this->broker->id))->toBeEmpty()
            // The total, the business account (its minimum included) and the joint one do not change.
            ->and($now['total'])->toBe($was['total'])
            ->and($now['accounts'][$this->business->id])->toBe($was['accounts'][$this->business->id])
            ->and($now['accounts'][$this->joint->id])->toBe($was['accounts'][$this->joint->id])
            // What the old broker account moved, the new one moves; the old one stays level.
            ->and(adjustedTransferColumn($now, $this->newBroker, 'transfers'))->toBe(adjustedTransferColumn($was, $this->broker, 'transfers'))
            ->and(adjustedTransferColumn($now, $this->broker, 'transfers'))->toBe(['2026-12' => 0, '2027-01' => 0, '2027-02' => 0, '2027-03' => 0])
            ->and(adjustedTransferColumn($now, $this->broker, 'close'))->toBe(array_fill_keys(['2026-12', '2027-01', '2027-02', '2027-03'], 1000000))
            // The sweep still follows the salary, at the share it learnt.
            ->and(array_map(fn (FollowingTransfer $transfer): array => $transfer->toArray(), $after->input->followingTransfers))->toBe([
                ['itemId' => $sweep, 'accountId' => $this->business->id, 'destinationAccountId' => $this->newBroker->id, 'sharePpm' => 1_000_000, 'pending' => 0],
            ]);
    });

    it('shows the moved transfers on the new account\'s page, each under the pair its history is on', function () {
        ($this->moveRoutine)();

        $rows = collect(adjustedTransferPage($this->user, $this->newBroker)['plan']['transfers']);

        expect($rows)->toHaveCount(3)
            ->and($rows->pluck('transfer')->map(fn (array $transfer): string => $transfer['fromAccountId'].'|'.$transfer['toAccountId'])->all())->toEqualCanonicalizing([
                $this->business->id.'|'.$this->broker->id,
                $this->broker->id.'|'.$this->joint->id,
                $this->broker->id.'|'.$this->business->id,
            ])
            ->and($rows->firstWhere('direction', 'in'))->toMatchArray(['counterpartyName' => 'Business', 'amounts' => ['2026-12' => 300000, '2027-01' => 300000, '2027-02' => 300000, '2027-03' => 300000]])
            ->and($rows->firstWhere('direction', 'in')['transfer'])->toMatchArray(['followsIncome' => true, 'adjustedMonths' => ['2026-12', '2027-01', '2027-02', '2027-03']])
            ->and(adjustedTransferPage($this->user, $this->broker)['plan']['transfers'])->toBe([]);
    });

    it('moves the routine from a later month, and until then it goes where the history has it', function () {
        ($this->moveRoutine)('2027-02');

        $plan = adjustedTransferPlan($this->user);
        $share = fn (FollowingTransfer $transfer): array => array_diff_key($transfer->toArray(), ['itemId' => true]);

        expect(array_keys(adjustedTransferMoves($plan, $this->business, $this->broker)))->toBe(['2026-12-20', '2027-01-20'])
            ->and(array_keys(adjustedTransferMoves($plan, $this->business, $this->newBroker)))->toBe(['2027-02-20', '2027-03-20'])
            ->and(array_keys(adjustedTransferMoves($plan, $this->broker, $this->joint)))->toBe(['2026-12-25', '2027-01-25'])
            ->and(array_keys(adjustedTransferMoves($plan, $this->newBroker, $this->joint)))->toBe(['2027-02-25', '2027-03-25'])
            // Each end of the sweep moves in its own months only.
            ->and(array_map($share, $plan->input->followingTransfers))->toBe([
                ['accountId' => $this->business->id, 'destinationAccountId' => $this->broker->id, 'sharePpm' => 1_000_000, 'pending' => 0, 'untilMonth' => '2027-01'],
                ['accountId' => $this->business->id, 'destinationAccountId' => $this->newBroker->id, 'sharePpm' => 1_000_000, 'pending' => 0, 'fromMonth' => '2027-02'],
            ]);
    });

    it('stops the sweep for one month: the salary stays in the business account and is swept nowhere', function () {
        $was = adjustedTransferProjection(adjustedTransferPlan($this->user));

        ($this->adjust)($this->business, $this->broker, ['amount' => 0, 'month' => '2027-01', 'scope' => 'month'])->assertSessionHasNoErrors();

        $plan = adjustedTransferPlan($this->user);
        $now = adjustedTransferProjection($plan);
        $january = fn (array $projection, Account $account): array => $projection['accounts'][$account->id]['2027-01'];
        $windows = fn (FollowingTransfer $transfer): array => [$transfer->toArray()['fromMonth'] ?? null, $transfer->toArray()['untilMonth'] ?? null];

        expect(array_keys(adjustedTransferMoves($plan, $this->business, $this->broker)))->toBe(['2026-12-20', '2027-02-20', '2027-03-20'])
            ->and(collect($plan->input->occurrences)->filter(fn (Occurrence $occurrence): bool => $occurrence->followsIncome && str_starts_with($occurrence->date, '2027-01')))->toBeEmpty()
            ->and($january($now, $this->business)['close'])->toBe($january($was, $this->business)['close'] + 300000)
            ->and($january($now, $this->business)['income'])->toBe($january($was, $this->business)['income'])
            ->and($january($now, $this->broker)['close'])->toBe($january($was, $this->broker)['close'] - 300000)
            ->and(array_column($now['total'], 'close'))->toBe(array_column($was['total'], 'close'))
            // The salary that stays is estimated income like any other: its band counts again.
            ->and($january($now, $this->business)['pessimisticMin'])->toBeLessThan($january($was, $this->business)['pessimisticMin'])
            ->and(array_map($windows, $plan->input->followingTransfers))->toBe([[null, '2026-12'], ['2027-02', null]])
            // The page's own input carries the same definitions, for the client engine.
            ->and(array_column(app(ForecastPresenter::class)->present($this->user, $this->user->current_space_id, $this->business->id, 3)['projectionInput']['followingTransfers'], 'untilMonth'))->toBe(['2026-12']);
    });

    it('stops the sweep from December on and keeps its row, which still says it follows income', function () {
        ($this->adjust)($this->business, $this->broker, ['amount' => 0])->assertSessionHasNoErrors();

        $plan = adjustedTransferPlan($this->user);
        $row = collect(adjustedTransferPage($this->user, $this->business)['plan']['transfers'])->firstWhere('direction', 'out');

        expect(adjustedTransferMoves($plan, $this->business, $this->broker))->toBe([])
            ->and($plan->input->followingTransfers)->toBe([])
            ->and($row['transfer'])->toMatchArray(['followsIncome' => true, 'stoppedMonths' => ['2026-12', '2027-01', '2027-02', '2027-03']]);
    });

    it('takes no figure for a transfer that follows income, and no other account for its income to land in', function () {
        ($this->adjust)($this->business, $this->broker, ['amount' => 100000])->assertSessionHasErrors('amount');
        ($this->adjust)($this->business, $this->broker, ['new_from_account_id' => $this->joint->id, 'new_to_account_id' => $this->newBroker->id])->assertSessionHasErrors('new_from_account_id');

        expect(ForecastTransferAdjustment::query()->count())->toBe(0);

        // One stored from when the pair did not follow income yet is left aside.
        ForecastTransferAdjustment::factory()->create(['user_id' => $this->user->id, 'from_account_id' => $this->business->id, 'to_account_id' => $this->broker->id, 'starts_on' => '2026-12-01', 'amount' => 100000]);
        ForecastTransferAdjustment::factory()->create(['user_id' => $this->user->id, 'from_account_id' => $this->business->id, 'to_account_id' => $this->broker->id, 'starts_on' => '2026-12-01', 'amount' => null, 'new_from_account_id' => $this->joint->id, 'new_to_account_id' => $this->newBroker->id]);

        $plan = adjustedTransferPlan($this->user);

        // The figure does nothing; the accounts keep the one the salary lands in.
        expect(adjustedTransferMoves($plan, $this->business, $this->newBroker))->toBe(['2026-12-20' => 300000, '2027-01-20' => 300000, '2027-02-20' => 300000, '2027-03-20' => 300000])
            ->and(adjustedTransferMoves($plan, $this->joint, $this->newBroker))->toBe([]);
    });
});

it('reads only the user\'s own adjustments in the space the forecast is of', function () {
    $cash = ($this->account)('Broker cash', AccountType::Savings, 3000);
    $fund = ($this->account)('Index fund', AccountType::Investment, 2000000);

    foreach (['2026-09-18', '2026-10-18', '2026-11-19'] as $date) {
        usualTransfer($cash, $fund, $date, 20000);
    }

    $pair = ['from_account_id' => $cash->id, 'to_account_id' => $fund->id, 'starts_on' => '2026-12-01', 'amount' => 0];
    // Someone else's row on the same pair, and the user's own under another space: neither counts.
    ForecastTransferAdjustment::factory()->create([...$pair, 'user_id' => User::factory()->create()->id]);
    ForecastTransferAdjustment::factory()->create([...$pair, 'user_id' => $this->user->id, 'space_id' => (string) Str::uuid()]);

    expect(array_keys(adjustedTransferMoves(adjustedTransferPlan($this->user), $cash, $fund)))->toBe(['2026-12-18', '2027-01-18', '2027-02-18', '2027-03-18']);
});
