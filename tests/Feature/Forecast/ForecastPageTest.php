<?php

use App\Enums\AccountType;
use App\Enums\CategoryType;
use App\Enums\ForecastFrequency;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\Category;
use App\Models\ForecastAccountSetting;
use App\Models\ForecastItem;
use App\Models\ForecastMatch;
use App\Models\Space;
use App\Models\User;
use App\Services\Forecast\ForecastPresenter;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;

/**
 * A checking account with 1,000 on 26 Nov 2026, paid 3,000 on the 1st of
 * each month, rent of 1,900 on the 5th, and a yearly insurance of 7,000 every
 * April: April 2027 is the only month it runs short (down to −500).
 */
beforeEach(function () {
    $this->travelTo('2026-11-26 12:00:00');

    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    Feature::for($this->user)->activate(Forecast::class);

    $this->checking = forecastPageAccount($this->user, 'Checking', AccountType::Checking, 100000);
    $this->savings = forecastPageAccount($this->user, 'Savings', AccountType::Savings, 900000);

    $this->salary = forecastPageLine($this->user, $this->checking, 'Salary', 300000, '2026-01-01');
    $this->rent = forecastPageLine($this->user, $this->checking, 'Rent', -190000, '2026-01-05');
    $this->insurance = forecastPageLine($this->user, $this->checking, 'Car insurance', -700000, '2026-04-10', ForecastFrequency::Yearly);
});

function forecastPageAccount(User $user, string $name, AccountType $type, int $balance): Account
{
    $account = Account::factory()->create(['user_id' => $user->id, 'name' => $name, 'type' => $type, 'currency_code' => 'EUR']);
    AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => '2026-11-20', 'balance' => $balance]);

    return $account;
}

function forecastPageLine(User $user, Account $account, string $name, int $amount, string $anchor, ForecastFrequency $frequency = ForecastFrequency::Monthly, array $attributes = []): ForecastItem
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
function forecastPageProps(TestResponse $response): array
{
    return $response->viewData('page')['props'];
}

describe('with the Forecast flag off', function () {
    beforeEach(function () {
        Feature::for($this->user)->deactivate(Forecast::class);
    });

    it('does not have the page', function (array $query) {
        $this->actingAs($this->user)->get(route('forecast.index', $query))->assertNotFound();
    })->with([
        'no query' => [[]],
        'a valid query' => [['horizon' => 6]],
        'an invalid query' => [['horizon' => 'nope', 'account' => 'x']],
    ]);

    it('shares the flag as off, so the sidebar shows no Forecast item', function () {
        $this->actingAs($this->user)->get(route('cashflow'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('features.forecast', false));
    });
});

it('sends guests to register', function () {
    $this->get(route('forecast.index'))->assertRedirect(route('register'));
});

it('shares the flag as on, so the sidebar shows the Forecast item', function () {
    $this->actingAs($this->user)->get(route('cashflow'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('features.forecast', true));
});

it('shows the month in progress and the twelve after it', function () {
    $response = $this->actingAs($this->user)->get(route('forecast.index'))->assertOk();

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->component('forecast/index')
        ->where('forecast.horizon', 12)
        ->missing('forecast.isPro')
        ->missing('forecast.lockedAlertCount')
        ->has('forecast.months', 13)
        ->has('forecast.projection', 13)
        ->where('forecast.months.0', ['month' => '2026-11', 'status' => 'current'])
        ->where('forecast.months.12', ['month' => '2027-11', 'status' => 'future'])
        ->where('projectionInput.horizonMonths', 13)
        ->where('projectionInput.startDate', '2026-11-26'));
});

it('draws the real months before today only where the balance history reaches', function () {
    forecastCharge($this->checking, '2026-10-03', -4000, 'BAKERY');
    forecastCharge($this->checking, '2026-10-28', 300000, 'PAYROLL', Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Income]));

    $past = forecastPageProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->checking->id])))['forecast']['past'];

    expect(array_column($past, 'month'))->toBe(['2026-09', '2026-10', '2026-11'])
        ->and($past[0])->toMatchArray(['income' => 0, 'expenses' => 0, 'close' => null, 'min' => null])
        ->and($past[1])->toMatchArray(['income' => 300000, 'expenses' => 4000])
        ->and($past[2]['close'])->toBe(100000);
});

it('follows the horizon asked for', function (int $horizon) {
    $this->actingAs($this->user)->get(route('forecast.index', ['horizon' => $horizon]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('forecast.horizon', $horizon)
            ->has('forecast.months', $horizon + 1)
            ->has('forecast.projection', $horizon + 1));
})->with([3, 6, 12]);

it('reads a horizon it does not offer as the default, so a stale link still opens', function (string $horizon) {
    $this->actingAs($this->user)->get(route('forecast.index', ['horizon' => $horizon]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('forecast.horizon', 12));
})->with(['5', 'nope', '']);

it('shows a user without a subscription the same months: nothing depends on the plan (sync adaptation)', function () {
    config(['subscriptions.enabled' => true]);
    expect($this->user->hasProPlan())->toBeFalse();

    ['forecast' => $forecast, 'projectionInput' => $input] = app(ForecastPresenter::class)
        ->present($this->user, $this->user->activeSpace()->id, null, 12);

    expect(array_column($forecast['months'], 'status'))->toBe(['current', ...array_fill(0, 12, 'future')])
        ->and($forecast['projection'])->toHaveCount(13)
        ->and($forecast)->not->toHaveKeys(['isPro', 'lockedAlertCount'])
        ->and($forecast['alert']['month'])->toBe('2027-04')
        ->and($input['horizonMonths'])->toBe(13);
});

describe('the account shown', function () {
    it('is by default every account but the projection-only ones together', function () {
        forecastPageAccount($this->user, 'A broker', AccountType::Investment, 500000);

        $this->actingAs($this->user)->get(route('forecast.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('forecast.scope', 'mine')
                ->where('forecast.account', null)
                ->where('forecast.kpis.balanceToday', 1000000)
                ->where('forecast.accountForecasts', fn ($accounts): bool => collect($accounts)->pluck('id')->all() === [$this->checking->id, $this->savings->id])
                ->where('forecast.accounts', fn ($accounts): bool => count($accounts) === 3));
    });

    it('warns about the account with a problem, with the charges behind it', function () {
        $this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->checking->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('forecast.account.id', $this->checking->id)
                ->where('forecast.alert.level', 'strong')
                ->where('forecast.alert.month', '2027-04')
                ->where('forecast.alert.min', -50000)
                ->where('forecast.alert.minDate', '2027-04-10')
                ->where('forecast.alert.causes', [['name' => 'Car insurance', 'amount' => 700000]])
                ->where('forecast.accounts', [
                    ['id' => $this->checking->id, 'name' => 'Checking', 'type' => 'checking', 'currencyCode' => 'EUR', 'projectionOnly' => false, 'trend' => null, 'hasAlert' => true],
                    ['id' => $this->savings->id, 'name' => 'Savings', 'type' => 'savings', 'currencyCode' => 'EUR', 'projectionOnly' => false, 'trend' => null, 'hasAlert' => false],
                ]));
    });

    it('never warns about a credit card living below zero', function () {
        $card = forecastPageAccount($this->user, 'A card', AccountType::CreditCard, -45000);
        ForecastAccountSetting::factory()->create(['account_id' => $card->id, 'included' => true]);

        $this->actingAs($this->user)->get(route('forecast.index', ['account' => $card->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('forecast.account.alertThreshold', null)
                ->where('forecast.alert.level', 'ok')
                ->where('forecast.accounts.0.hasAlert', false));
    });

    it('is the one asked for', function () {
        $this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->savings->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('forecast.account.id', $this->savings->id)
                ->where('forecast.kpis.balanceToday', 900000)
                ->where('forecast.alert.level', 'ok')
                ->where('projectionInput.accounts.0.id', $this->savings->id));
    });

    it('is never another user\'s, which reads like one that does not exist', function () {
        $other = forecastPageAccount(User::factory()->create(), 'Theirs', AccountType::Checking, 500);

        $this->actingAs($this->user)->get(route('forecast.index', ['account' => $other->id]))->assertNotFound();
        $this->actingAs($this->user)->get(route('forecast.index', ['account' => 'not-a-uuid']))->assertNotFound();
    });

    it('marks every account with a problem in the filter', function () {
        $joint = forecastPageAccount($this->user, 'A joint account', AccountType::Checking, 0);
        forecastPageLine($this->user, $joint, 'Tax bill', -1500000, '2026-12-03', ForecastFrequency::Once);

        $this->actingAs($this->user)->get(route('forecast.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('forecast.accounts.0.hasAlert', true)
                ->where('forecast.accounts.1.hasAlert', true));
    });

    it('is never one outside the forecast or the active space', function () {
        $excluded = forecastPageAccount($this->user, 'Left out', AccountType::Checking, 500);
        ForecastAccountSetting::factory()->create(['account_id' => $excluded->id, 'included' => false]);
        $elsewhere = Account::factory()->create(['type' => AccountType::Checking, 'user_id' => $this->user->id, 'space_id' => Space::factory()->create()->id]);

        $this->actingAs($this->user)->get(route('forecast.index', ['account' => $excluded->id]))->assertNotFound();
        $this->actingAs($this->user)->get(route('forecast.index', ['account' => $elsewhere->id]))->assertNotFound();
        $this->actingAs($this->user)->get(route('forecast.index', ['account' => '9b1f0000-0000-4000-8000-000000000000']))->assertNotFound();
    });

    it('shows an empty page when there is no account to forecast', function () {
        Account::query()->where('user_id', $this->user->id)->get()->each->delete();

        $this->actingAs($this->user)->get(route('forecast.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('forecast.account', null)
                ->where('projectionInput', null));
    });
});

describe('the plan', function () {
    it('groups the lines and the estimated rest under their parent category', function () {
        $home = forecastExpenseCategory($this->user, name: 'Home');
        $power = forecastExpenseCategory($this->user, $home, 'Power');
        $this->rent->update(['category_id' => $home->id]);
        forecastPageLine($this->user, $this->checking, 'Iberdrola', -7500, '2026-01-05', attributes: ['category_id' => $power->id]);
        foreach (['2026-08-14', '2026-09-14', '2026-10-14'] as $date) {
            forecastCharge($this->checking, $date, -6000, 'HARDWARE STORE', $power);
        }
        forecastCharge($this->checking, '2026-11-14', -2000, 'HARDWARE STORE', $power);

        $plan = forecastPageProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->checking->id])))['forecast']['plan'];
        $group = collect($plan['expenses'])->firstWhere('key', $home->id);

        expect($group['name'])->toBe('Home')
            ->and(array_column($group['items'], 'name'))->toBe(['Rent', 'Iberdrola'])
            ->and($group['items'][1]['kind'])->toBe('monthly')
            ->and($group['items'][1]['amounts']['2026-12'])->toBe(-7500)
            ->and($group['estimate']['basis'])->toBe('median')
            ->and($group['estimate']['amounts']['2026-12'])->toBe(-6000)
            ->and($group['estimate']['current'])->toBe(['spent' => 2000, 'planned' => 6000, 'left' => 4000])
            ->and(collect($plan['expenses'])->pluck('key')->all())->not->toContain($power->id)
            ->and(array_column(collect($plan['income'])->flatMap(fn (array $income): array => $income['items'])->all(), 'name'))->toBe(['Salary']);
    });

    it('estimates income per category, positive, and counts it in the projection', function () {
        $freelance = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Income, 'name' => 'Freelance']);
        foreach (['2026-08-15', '2026-09-14', '2026-10-16'] as $date) {
            forecastCharge($this->checking, $date, 50000, 'INVOICE PAID', $freelance);
        }

        $props = forecastPageProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->checking->id])));
        $group = collect($props['forecast']['plan']['income'])->firstWhere('key', $freelance->id);
        $estimate = collect($props['projectionInput']['estimates'])->first(fn (array $estimate): bool => $estimate['categoryId'] === $freelance->id && $estimate['month'] === '2026-12');

        expect($group)->toMatchArray(['section' => 'income', 'name' => 'Freelance'])
            ->and($group['estimate'])->toMatchArray(['kind' => 'income', 'basis' => 'median'])
            ->and($group['estimate']['amounts']['2026-12'])->toBe(50000)
            ->and($group['estimate']['current'])->toBe(['spent' => 0, 'planned' => 50000, 'left' => 50000])
            ->and(collect($props['forecast']['plan']['expenses'])->pluck('key'))->not->toContain($freelance->id)
            ->and($estimate)->toMatchArray(['kind' => 'income', 'amount' => 50000, 'day' => 15, 'profile' => null])
            ->and($props['forecast']['projection'][1])->toMatchArray(['month' => '2026-12', 'income' => 350000, 'estimatedIncome' => 50000]);
    });

    it('puts the transfers apart, signed from the account shown', function () {
        forecastPageLine($this->user, $this->checking, 'To savings', -30000, '2026-01-02', attributes: ['destination_account_id' => $this->savings->id]);

        $fromChecking = forecastPageProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->checking->id])))['forecast']['plan']['transfers'];
        $fromSavings = forecastPageProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->savings->id])))['forecast']['plan']['transfers'];

        expect(Arr::only($fromChecking[0], ['kind', 'direction', 'counterpartyName']))->toBe(['kind' => 'transfer', 'direction' => 'out', 'counterpartyName' => 'Savings'])
            ->and($fromChecking[0]['amounts']['2026-12'])->toBe(-30000)
            ->and(Arr::only($fromSavings[0], ['direction', 'counterpartyName']))->toBe(['direction' => 'in', 'counterpartyName' => 'Checking'])
            ->and($fromSavings[0]['amounts']['2026-12'])->toBe(30000);
    });

    it('says what paid each line this month and what is still to come', function () {
        $paid = forecastCharge($this->checking, '2026-11-05', -192000, 'RENT');

        ForecastMatch::factory()->create(['forecast_item_id' => $this->rent->id, 'occurrence_date' => '2026-11-05', 'transaction_id' => $paid->id]);

        $plan = forecastPageProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->checking->id])))['forecast']['plan'];
        $lines = collect([...$plan['income'], ...$plan['expenses']])->flatMap(fn (array $group): array => $group['items'])->keyBy('name');

        expect($lines['Rent']['current'])->toBe(['planned' => -190000, 'real' => -192000, 'date' => '2026-11-05', 'status' => 'matched'])
            ->and($lines['Salary']['current'])->toBe(['planned' => 300000, 'real' => null, 'date' => '2026-11-01', 'status' => 'pending'])
            ->and($lines['Car insurance']['current'])->toBe(['planned' => null, 'real' => null, 'date' => null, 'status' => 'none']);
    });
});

describe('an account name still encrypted on the device (sync adaptation)', function () {
    it('is sent empty, never as ciphertext, in the tabs, the account shown and a transfer', function () {
        $this->savings->update(['name' => 'U2FsdGVkX1+cipherSavings==', 'name_iv' => 'iv-savings', 'encrypted' => true]);
        forecastPageLine($this->user, $this->checking, 'To savings', -30000, '2026-01-02', attributes: ['destination_account_id' => $this->savings->id]);

        $fromChecking = forecastPageProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->checking->id])));
        $fromSavings = forecastPageProps($this->actingAs($this->user)->get(route('forecast.index', ['account' => $this->savings->id])));

        expect(collect($fromChecking['forecast']['accounts'])->pluck('name', 'id')->all())->toBe([$this->checking->id => 'Checking', $this->savings->id => ''])
            ->and(collect($fromChecking['forecast']['accountChoices'])->pluck('name', 'id')->all())->toEqual([$this->checking->id => 'Checking', $this->savings->id => ''])
            ->and($fromChecking['forecast']['plan']['transfers'][0]['counterpartyName'])->toBeNull()
            ->and($fromChecking['forecast']['plan']['transfers'][0]['name'])->toBe('To savings')
            ->and($fromSavings['forecast']['account']['name'])->toBe('')
            ->and($fromSavings['forecast']['plan']['transfers'][0]['counterpartyName'])->toBe('Checking');

        // The page's own props; the shared `accounts` prop carries the
        // ciphertext and its iv on purpose, for the browser to decrypt.
        foreach ([$fromChecking, $fromSavings] as $props) {
            $page = json_encode(Arr::only($props, ['forecast', 'projectionInput']));

            expect($page)->not->toContain('cipherSavings')
                ->and($page)->not->toContain('iv-savings');
        }
    });
});

describe('in a shared space (sync adaptation)', function () {
    it('shows a member only their own accounts there, and treats the owner\'s and another space\'s as missing', function () {
        $household = Space::factory()->create(['owner_id' => $this->user->id]);
        $member = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
        $household->members()->attach($member->id, ['id' => (string) Str::uuid(), 'role' => 'member']);
        $member->forceFill(['current_space_id' => $household->id])->save();
        Feature::for($member)->activate(Forecast::class);

        $ownersShared = Account::factory()->create(['user_id' => $this->user->id, 'space_id' => $household->id, 'name' => 'Owner joint', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        forecastPageLine($this->user, $ownersShared, 'Owner rent', -50000, '2026-01-05');
        $membersShared = Account::factory()->create(['user_id' => $member->id, 'space_id' => $household->id, 'name' => 'Member wallet', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
        $membersPersonal = Account::factory()->create(['user_id' => $member->id, 'space_id' => Space::factory()->create(['owner_id' => $member->id])->id, 'type' => AccountType::Checking]);
        $strangers = Account::factory()->create(['user_id' => User::factory()->create()->id, 'space_id' => Space::factory()->create()->id, 'type' => AccountType::Checking]);

        $props = forecastPageProps($this->actingAs($member)->get(route('forecast.index'))->assertOk());

        expect(array_column($props['forecast']['accounts'], 'id'))->toBe([$membersShared->id])
            ->and($props['forecast']['account']['id'])->toBe($membersShared->id)
            ->and(json_encode(Arr::only($props, ['forecast', 'projectionInput'])))->not->toContain('Owner rent');

        foreach ([$ownersShared, $this->checking, $membersPersonal, $strangers] as $notShown) {
            $this->actingAs($member)->get(route('forecast.index', ['account' => $notShown->id]))->assertNotFound();
        }
    });
});

describe('today (sync adaptation)', function () {
    it('is the owner\'s, on either side of UTC at their midnight', function (string $timezone, string $utcNow, string $today, string $month) {
        $this->user->update(['timezone' => $timezone]);
        $this->travelTo($utcNow);

        $this->actingAs($this->user)->get(route('forecast.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('forecast.today', $today)
                ->where('forecast.months.0', ['month' => $month, 'status' => 'current'])
                ->where('forecast.past.2.month', $month)
                ->where('projectionInput.startDate', $today));
    })->with([
        'east of UTC, just past its midnight' => ['Pacific/Auckland', '2026-11-30 11:30:00', '2026-12-01', '2026-12'],
        'east of UTC, just before its midnight' => ['Pacific/Auckland', '2026-11-30 10:30:00', '2026-11-30', '2026-11'],
        'west of UTC, just before its midnight' => ['America/Los_Angeles', '2026-12-01 07:30:00', '2026-11-30', '2026-11'],
        'west of UTC, just past its midnight' => ['America/Los_Angeles', '2026-12-01 08:30:00', '2026-12-01', '2026-12'],
    ]);
});
