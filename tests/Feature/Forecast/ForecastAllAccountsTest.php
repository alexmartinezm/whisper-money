<?php

use App\Enums\AccountType;
use App\Enums\ForecastFrequency;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\ExchangeRate;
use App\Models\ForecastAccountSetting;
use App\Models\ForecastItem;
use App\Models\Space;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;

/**
 * Checking with 1,000 on 26 Nov 2026, paid 3,000 on the 1st, rent of 1,900 on
 * the 5th and a yearly insurance of 7,000 in April: April 2027 takes it to
 * −500. Savings holds 9,000, enough to cover it.
 */
beforeEach(function () {
    $this->travelTo('2026-11-26 12:00:00');
    config(['subscriptions.enabled' => true]);

    $this->user = User::factory()->onboarded()->subscribed()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    Feature::for($this->user)->activate(Forecast::class);

    $this->checking = allForecastAccount($this->user, 'Checking', AccountType::Checking, 100000);
    $this->savings = allForecastAccount($this->user, 'Savings', AccountType::Savings, 900000);

    allForecastLine($this->user, $this->checking, 'Salary', 300000, '2026-01-01');
    allForecastLine($this->user, $this->checking, 'Rent', -190000, '2026-01-05');
    allForecastLine($this->user, $this->checking, 'Car insurance', -700000, '2026-04-10', ForecastFrequency::Yearly);
});

function allForecastAccount(User $user, string $name, AccountType $type, int $balance, string $currency = 'EUR'): Account
{
    $account = Account::factory()->create(['user_id' => $user->id, 'name' => $name, 'type' => $type, 'currency_code' => $currency]);
    AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => '2026-11-20', 'balance' => $balance]);

    return $account;
}

function allForecastLine(User $user, Account $account, string $name, int $amount, string $anchor, ForecastFrequency $frequency = ForecastFrequency::Monthly, array $attributes = []): ForecastItem
{
    return ForecastItem::factory()->amount($amount)->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'name' => $name,
        'frequency' => $frequency,
        'anchor_date' => $anchor,
        ...$attributes,
    ]);
}

/**
 * @return array<string, mixed>
 */
function allForecastProps(TestResponse $response): array
{
    return $response->assertOk()->viewData('page')['props'];
}

/**
 * @return array<string, mixed>
 */
function allForecast(User $user, array $query = []): array
{
    return allForecastProps(test()->actingAs($user)->get(route('forecast.index', ['account' => 'all', ...$query])))['forecast'];
}

/**
 * @param  array<string, mixed>  $forecast
 * @return array<string, mixed>
 */
function allForecastAccountProjection(array $forecast, Account $account): array
{
    return collect($forecast['accountForecasts'])->firstWhere('id', $account->id);
}

describe('with the Forecast flag off', function () {
    it('does not have the view', function () {
        Feature::for($this->user)->deactivate(Forecast::class);

        $this->actingAs($this->user)->get(route('forecast.index', ['account' => 'all']))->assertNotFound();
    });
});

it('shows every account together in the user’s currency', function () {
    $forecast = allForecast($this->user);

    expect($forecast['scope'])->toBe('all')
        ->and($forecast['account'])->toBeNull()
        ->and($forecast['currencyCode'])->toBe('EUR')
        ->and(array_column($forecast['accounts'], 'name'))->toBe(['Checking', 'Savings'])
        ->and($forecast['months'])->toHaveCount(13)
        ->and($forecast['projection'])->toHaveCount(13)
        ->and($forecast['kpis']['balanceToday'])->toBe(1000000)
        ->and($forecast['kpis']['accountCount'])->toBe(2)
        ->and(array_column($forecast['accountForecasts'], 'name'))->toBe(['Checking', 'Savings']);

    $checking = allForecastAccountProjection($forecast, $this->checking);
    $savings = allForecastAccountProjection($forecast, $this->savings);

    foreach ($forecast['projection'] as $index => $month) {
        expect($month['close'])->toBe($checking['projection'][$index]['close'] + $savings['projection'][$index]['close']);
    }

    expect($forecast['kpis']['end'])->toMatchArray(['month' => '2027-11', 'close' => end($forecast['projection'])['close']])
        ->and($forecast['kpis']['saved'])->toBe(end($forecast['projection'])['close'] - 1000000);
});

it('keeps the single-account view as it was', function () {
    $forecast = allForecastProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->checking->id])))['forecast'];

    expect($forecast['scope'])->toBe('account')
        ->and($forecast['account']['id'])->toBe($this->checking->id)
        ->and($forecast)->not->toHaveKey('accountForecasts');
});

it('shows the empty state when there is no account', function () {
    $user = User::factory()->onboarded()->subscribed()->create(['paywall_seen_at' => now()]);
    Feature::for($user)->activate(Forecast::class);

    expect(allForecast($user))->toMatchArray(['scope' => 'all', 'account' => null, 'accounts' => []]);
});

it('leaves the transfers between the accounts out of the total', function () {
    $before = allForecast($this->user);
    allForecastLine($this->user, $this->checking, 'To savings', -50000, '2026-01-02', attributes: ['destination_account_id' => $this->savings->id]);

    $after = allForecast($this->user);

    expect(array_column($after['projection'], 'close'))->toBe(array_column($before['projection'], 'close'))
        ->and(array_unique(array_values($after['plan']['transferEffect'])))->toBe([0])
        // December to November 2027: twelve transfers of 500.
        ->and($after['kpis']['moved'])->toBe(12 * 50000)
        ->and($after['plan']['transfers'])->toHaveCount(1)
        ->and($after['plan']['transfers'][0])->toMatchArray(['accountId' => $this->checking->id, 'direction' => 'in', 'counterpartyName' => 'Checking'])
        ->and($after['plan']['transfers'][0]['amounts']['2026-12'])->toBe(50000)
        ->and(allForecastAccountProjection($after, $this->savings)['projection'][1]['close'])->toBe(950000);
});

it('adds the estimated growth of an account with a yearly rate', function () {
    ForecastAccountSetting::factory()->create(['account_id' => $this->savings->id, 'annual_rate_bps' => 1200]);

    $forecast = allForecast($this->user);

    // 1% a month on 9,000, compounded, from December on.
    expect($forecast['plan']['growth']['2026-11'])->toBe(0)
        ->and($forecast['plan']['growth']['2026-12'])->toBe(9000)
        ->and($forecast['plan']['growth']['2027-01'])->toBe(9090)
        ->and($forecast['kpis']['growth'])->toBe(array_sum($forecast['plan']['growth']))
        ->and(allForecastAccountProjection($forecast, $this->savings)['annualRateBps'])->toBe(1200);
});

it('converts an account in another currency for the total, and keeps its own figures in it', function () {
    ExchangeRate::factory()->create(['base_currency' => 'eur', 'date' => '2026-11-26', 'rates' => ['eur' => 1.0, 'usd' => 2.0]]);
    $dollars = allForecastAccount($this->user, 'Dollars', AccountType::Savings, 200000, 'USD');
    allForecastLine($this->user, $dollars, 'Side job', 20000, '2026-01-15');

    $forecast = allForecast($this->user);
    $own = allForecastAccountProjection($forecast, $dollars);

    expect($forecast['kpis']['balanceToday'])->toBe(1000000 + 100000)
        ->and($own['currencyCode'])->toBe('USD')
        ->and($own['projection'][1]['close'])->toBe(220000);

    $income = collect($forecast['plan']['income'])->first(fn (array $group): bool => collect($group['items'])->contains('name', 'Side job'));
    $sideJob = collect($income['items'])->firstWhere('name', 'Side job');

    // The line in dollars, the category's total in euros.
    expect($sideJob['amounts']['2026-12'])->toBe(20000)
        ->and($income['totals']['2026-12'])->toBe(300000 + 10000);
});

it('leaves out of the total an account whose currency has no rate today, and says so', function () {
    Http::fake(['*' => Http::response([], 404)]);
    $pesos = allForecastAccount($this->user, 'Pesos', AccountType::Savings, 50000000, 'COP');

    $forecast = allForecast($this->user);

    expect($forecast['unconvertedCurrencies'])->toBe(['COP'])
        ->and($forecast['kpis']['balanceToday'])->toBe(1000000)
        ->and($forecast['kpis']['accountCount'])->toBe(2)
        ->and(allForecastAccountProjection($forecast, $pesos)['projection'][0]['close'])->toBe(50000000);
});

it('sums each parent category across the accounts, every line saying its account', function () {
    $home = forecastExpenseCategory($this->user, name: 'Home');
    ForecastItem::query()->where('name', 'Rent')->update(['category_id' => $home->id]);
    allForecastLine($this->user, $this->savings, 'Cleaning', -10000, '2026-01-12', attributes: ['category_id' => $home->id]);

    $forecast = allForecast($this->user);
    $group = collect($forecast['plan']['expenses'])->firstWhere('key', $home->id);

    expect(collect($forecast['plan']['expenses'])->where('key', $home->id))->toHaveCount(1)
        ->and(collect($group['items'])->pluck('accountId', 'name')->all())->toBe(['Rent' => $this->checking->id, 'Cleaning' => $this->savings->id])
        ->and($group['totals']['2026-12'])->toBe(-200000)
        ->and($group['estimates'])->toBe([])
        ->and($group)->not->toHaveKey('estimate');
});

it('lists the estimated rest of each account under the category it belongs to', function () {
    $food = forecastExpenseCategory($this->user, name: 'Food');
    forecastMonthlyCharges($this->checking, '2026-08-14', 3, -6000, 'GROCER', $food);
    forecastMonthlyCharges($this->savings, '2026-08-16', 3, -5000, 'BAKERY', $food);

    $group = collect(allForecast($this->user)['plan']['expenses'])->firstWhere('key', $food->id);
    $estimates = collect($group['estimates'])->keyBy('accountId');

    expect($estimates)->toHaveCount(2)
        ->and($estimates[$this->checking->id]['amounts']['2026-12'])->toBe(-6000)
        ->and($estimates[$this->savings->id]['amounts']['2026-12'])->toBe(-5000)
        ->and($group['totals']['2026-12'])->toBe(-11000)
        ->and($group['current']['real'])->toBe(0);
});

describe('the warning', function () {
    it('says the money is in the wrong account when another one can cover it', function () {
        $alert = allForecast($this->user)['alert'];

        expect($alert)->toMatchArray(['level' => 'split', 'accountId' => $this->checking->id, 'month' => '2027-04', 'min' => -50000])
            ->and($alert['transfer'])->toMatchArray(['fromAccountId' => $this->savings->id, 'amount' => 50000, 'month' => '2027-04']);
    });

    it('says the total does not hold when no account can cover it', function () {
        AccountBalance::query()->where('account_id', $this->savings->id)->update(['balance' => 10000]);

        $alert = allForecast($this->user)['alert'];

        expect($alert)->toMatchArray(['level' => 'short', 'accountId' => $this->checking->id, 'month' => '2027-04', 'transfer' => null]);
    });

    it('still says the money is in the wrong place when the others cover it together, with no transfer to offer', function () {
        AccountBalance::query()->where('account_id', $this->savings->id)->update(['balance' => 30000]);
        allForecastAccount($this->user, 'Second savings', AccountType::Savings, 30000);

        $alert = allForecast($this->user)['alert'];

        expect($alert)->toMatchArray(['level' => 'split', 'accountId' => $this->checking->id, 'transfer' => null]);
    });

    it('says all is well when every account holds', function () {
        ForecastItem::query()->where('name', 'Car insurance')->delete();

        expect(allForecast($this->user)['alert'])->toMatchArray(['level' => 'ok', 'accountId' => null, 'softMonths' => []]);
    });
});

describe('without a subscription (sync adaptation)', function () {
    beforeEach(function () {
        $this->user->subscriptions()->delete();
        $this->user->refresh();

        expect($this->user->hasProPlan())->toBeFalse();
    });

    // This fork has no free-plan state: every month of the horizon, and its warnings, for everyone.
    it('sends every month of the horizon, with its warnings and no locked state', function () {
        $props = allForecastProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => 'all'])));
        $forecast = $props['forecast'];

        expect($forecast)->not->toHaveKey('isPro')
            ->and($forecast)->not->toHaveKey('lockedAlertCount')
            ->and(array_unique(array_column($forecast['months'], 'status')))->toBe(['current', 'future'])
            ->and($forecast['months'])->toHaveCount(13)
            ->and($forecast['projection'])->toHaveCount(13)
            ->and($forecast['kpis']['end']['month'])->toBe('2027-11')
            ->and($props['projectionInput']['horizonMonths'])->toBe(13)
            ->and($forecast['alert'])->toMatchArray(['level' => 'split', 'month' => '2027-04']);
    });
});

/*
 * Upstream has no data encrypted on the device; this instance may (sync
 * adaptation). Every place the view names an account (tabs, the account
 * rows and growth of the plan, the warnings, the other side of a transfer)
 * gets Account::readableName(), empty for one still encrypted, which the page
 * labels "Encrypted account"; a line without a readable name reads "Unnamed
 * line". The shared `accounts` prop keeps the ciphertext for the browser to
 * decrypt, as on every page, so the forecast and its projection input are
 * what is checked.
 */
describe('data encrypted on the device (sync adaptation)', function () {
    it('never sends an account name or a description still encrypted', function () {
        $this->savings->update(['name' => 'U2FsdGVkX1+cipherSavings==', 'name_iv' => 'iv-savings', 'encrypted' => true]);
        ForecastAccountSetting::factory()->create(['account_id' => $this->savings->id, 'annual_rate_bps' => 1200]);
        allForecastLine($this->user, $this->checking, 'To savings', -50000, '2026-01-02', attributes: ['destination_account_id' => $this->savings->id]);
        allForecastLine($this->user, $this->savings, '', -10000, '2026-01-12');
        forecastCharge($this->savings, '2026-11-02', -4500, 'U2FsdGVkX1+cipherCharge==', attributes: ['description_iv' => 'iv-charge']);
        $this->user->update(['locale' => 'en']);

        $props = allForecastProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => 'all'])));
        $forecast = $props['forecast'];
        $unnamed = collect($forecast['plan']['expenses'])->flatMap(fn (array $group): array => $group['items'])->firstWhere('accountId', $this->savings->id);

        expect(collect($forecast['accounts'])->firstWhere('id', $this->savings->id)['name'])->toBe('')
            ->and(allForecastAccountProjection($forecast, $this->savings)['name'])->toBe('')
            ->and($forecast['plan']['transfers'][0]['counterpartyName'])->toBe('Checking')
            ->and($unnamed['name'])->toBe('Unnamed line')
            ->and(json_encode([$props['forecast'], $props['projectionInput']]))->not->toContain('cipher');
    });

    it('sends no ciphertext when the transfer comes from the encrypted account', function () {
        $this->checking->update(['name' => 'U2FsdGVkX1+cipherChecking==', 'name_iv' => 'iv-checking', 'encrypted' => true]);
        allForecastLine($this->user, $this->checking, 'To savings', -50000, '2026-01-02', attributes: ['destination_account_id' => $this->savings->id]);

        $props = allForecastProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => 'all'])));

        expect($props['forecast']['plan']['transfers'][0]['counterpartyName'])->toBeNull()
            ->and($props['forecast']['alert']['accountId'])->toBe($this->checking->id)
            ->and(json_encode([$props['forecast'], $props['projectionInput']]))->not->toContain('cipher');
    });
});

/*
 * In a shared space the view adds up the user's own accounts there, like the
 * one-account view: another member's accounts, lines and charges are never
 * read (sync adaptation, ForecastAccounts::included()).
 */
it('adds up only the user\'s own accounts of the shared space they are in', function () {
    $owner = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $household = Space::factory()->create(['owner_id' => $owner->id]);
    $household->members()->attach($this->user->id, ['id' => (string) Str::uuid(), 'role' => 'member']);
    $this->user->forceFill(['current_space_id' => $household->id])->save();
    $mine = Account::factory()->create(['user_id' => $this->user->id, 'space_id' => $household->id, 'name' => 'Shared checking', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    AccountBalance::factory()->create(['account_id' => $mine->id, 'balance_date' => '2026-11-20', 'balance' => 50000]);
    $theirs = Account::factory()->create(['user_id' => $owner->id, 'space_id' => $household->id, 'name' => 'Owner checking', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    AccountBalance::factory()->create(['account_id' => $theirs->id, 'balance_date' => '2026-11-20', 'balance' => 7000000]);
    ForecastItem::factory()->amount(-300000)->create(['user_id' => $owner->id, 'space_id' => $household->id, 'account_id' => $theirs->id, 'name' => 'Owner rent', 'anchor_date' => '2026-01-05']);

    $props = allForecastProps($this->actingAs($this->user->fresh())->get(route('forecast.index', ['account' => 'all'])));
    $forecast = $props['forecast'];

    expect(array_column($forecast['accounts'], 'id'))->toBe([$mine->id])
        ->and(array_column($forecast['accountForecasts'], 'id'))->toBe([$mine->id])
        ->and($forecast['kpis']['balanceToday'])->toBe(50000)
        ->and($forecast['kpis']['accountCount'])->toBe(1)
        ->and(json_encode([$props['forecast'], $props['projectionInput']]))->not->toContain('Owner')
        ->and(json_encode([$props['forecast'], $props['projectionInput']]))->not->toContain($theirs->id);
});

/*
 * The view's months are the owner's (sync adaptation): the month in
 * progress, the real months before it and the rate date, at a moment when
 * UTC is on another day and another month.
 */
it('reads the months on the owner\'s today, on either side of UTC', function (string $timezone, string $now, string $today, array $past) {
    $this->user->update(['timezone' => $timezone]);
    $this->travelTo($now);

    $forecast = allForecast($this->user->fresh());

    expect($forecast['today'])->toBe($today)
        ->and($forecast['months'][0])->toBe(['month' => substr($today, 0, 7), 'status' => 'current'])
        ->and(array_column($forecast['past'], 'month'))->toBe($past)
        ->and($forecast['projection'][0]['month'])->toBe(substr($today, 0, 7));
})->with([
    // 30 Nov in UTC, already 1 Dec in Auckland.
    'ahead of UTC' => ['Pacific/Auckland', '2026-11-30 12:00:00', '2026-12-01', ['2026-10', '2026-11', '2026-12']],
    // 1 Dec in UTC, still 30 Nov in Los Angeles.
    'behind UTC' => ['America/Los_Angeles', '2026-12-01 05:00:00', '2026-11-30', ['2026-09', '2026-10', '2026-11']],
]);

it('opens on every account together when none is projection only', function () {
    expect(allForecastProps($this->actingAs($this->user)->get(route('forecast.index')))['forecast']['scope'])->toBe('all');
});

describe('"Available money"', function () {
    beforeEach(function () {
        $this->broker = allForecastAccount($this->user, 'Broker', AccountType::Investment, 2000000);
        allForecastLine($this->user, $this->broker, 'Dividend', 10000, '2026-01-15');
    });

    it('is what the page opens on, without the projection-only accounts', function () {
        $mine = allForecastProps($this->actingAs($this->user)->get(route('forecast.index')))['forecast'];
        $all = allForecast($this->user);

        expect($mine['scope'])->toBe('mine')
            ->and(array_column($mine['accounts'], 'name'))->toEqualCanonicalizing(['Checking', 'Savings', 'Broker'])
            ->and(array_column($mine['accountForecasts'], 'name'))->toBe(['Checking', 'Savings'])
            ->and($mine['kpis']['balanceToday'])->toBe(1000000)
            ->and($mine['kpis']['accountCount'])->toBe(2)
            ->and($all['kpis']['balanceToday'])->toBe(3000000)
            ->and($all['kpis']['accountCount'])->toBe(3);
    });

    it('leaves the projection-only accounts\' lines out of its plan', function () {
        $mine = allForecast($this->user, ['account' => 'mine']);
        $lines = collect([...$mine['plan']['income'], ...$mine['plan']['expenses']])->flatMap(fn (array $group): array => $group['items']);

        expect($lines->pluck('name'))->not->toContain('Dividend')
            ->and($lines->pluck('name'))->toContain('Salary');
    });

    it('keeps a transfer into a projection-only account, which leaves the money it counts', function () {
        $crypto = allForecastAccount($this->user, 'Crypto', AccountType::Investment, 100000);
        allForecastLine($this->user, $this->checking, '401(k) contribution', -20000, '2026-01-20', attributes: ['destination_account_id' => $this->broker->id]);
        allForecastLine($this->user, $this->broker, 'Rebalance', -5000, '2026-01-25', attributes: ['destination_account_id' => $crypto->id]);

        $names = array_column(allForecast($this->user, ['account' => 'mine'])['plan']['transfers'], 'name');

        expect($names)->toContain('401(k) contribution')
            ->and($names)->not->toContain('Rebalance');
    });

    it('still warns when an account it counts runs short', function () {
        expect(allForecast($this->user, ['account' => 'mine'])['alert'])->toMatchArray(['level' => 'split', 'accountId' => $this->checking->id, 'month' => '2027-04']);
    });
});
