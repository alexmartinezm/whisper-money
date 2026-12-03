<?php

use App\Enums\AccountType;
use App\Enums\ForecastFrequency;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\ForecastAlert;
use App\Models\ForecastItem;
use App\Models\Space;
use App\Models\User;
use App\Services\Forecast\ForecastAlertService;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;

/*
 * What this fork changes in the dashboard's forecast warning and Cashflow's
 * rest-of-month card (sync adaptations of upstream #1416): no name encrypted
 * on the device is ever sent, both cards count only the user's own accounts
 * and lines in the space they are in, and "today", "this month" and "the
 * rest of the month" are the owner's.
 */

function entryAdaptAccount(User $user, string $name, int $balance, array $attributes = []): Account
{
    $account = Account::factory()->create(['user_id' => $user->id, 'name' => $name, 'type' => AccountType::Checking, 'currency_code' => 'EUR', ...$attributes]);
    AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => '2026-11-20', 'balance' => $balance]);

    return $account;
}

function entryAdaptLine(Account $account, string $name, int $amount, string $anchor, ForecastFrequency $frequency = ForecastFrequency::Monthly): ForecastItem
{
    return ForecastItem::factory()->amount($amount)->create([
        'user_id' => $account->user_id,
        'space_id' => $account->space_id,
        'account_id' => $account->id,
        'name' => $name,
        'frequency' => $frequency,
        'anchor_date' => $anchor,
    ]);
}

function entryAdaptOwner(string $timezone): User
{
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'timezone' => $timezone]);
    Feature::for($user)->activate(Forecast::class);

    return $user;
}

/**
 * The page's props as the client ends up with them, deferred ones loaded.
 *
 * @return array<string, mixed>
 */
function entryAdaptProps(User $user, string $route): array
{
    $props = [];

    test()->actingAs($user)->get(route($route))->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
        $props = $page->toArray()['props'];
        $page->loadDeferredProps(function (AssertableInertia $reload) use (&$props): void {
            $props = [...$props, ...$reload->toArray()['props']];
        });
    });

    return $props;
}

beforeEach(function () {
    $this->travelTo('2026-11-26 12:00:00');

    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'timezone' => 'Europe/Madrid']);
    Feature::for($this->user)->activate(Forecast::class);
});

describe('encrypted names', function () {
    it('sends the dashboard\'s warning with no account name while it is encrypted, and labels a cause with no name', function () {
        $account = entryAdaptAccount($this->user, 'U2FsdGVkX1+cipherChecking==', 100000, ['name_iv' => 'iv-checking', 'encrypted' => true]);
        ForecastAlert::factory()->create([
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'month' => '2027-04-01',
            'lowest_balance' => -50000,
            'lowest_on' => '2027-04-10',
            'causes' => [['name' => '', 'amount' => 700000], ['name' => 'Car insurance', 'amount' => 60000]],
        ]);

        $props = entryAdaptProps($this->user, 'dashboard');

        expect($props['forecastAlert']['accountName'])->toBe('')
            ->and($props['forecastAlert']['causes'])->toBe([['name' => 'Unnamed line', 'amount' => 700000], ['name' => 'Car insurance', 'amount' => 60000]])
            // The client decrypts the shared accounts; the card's own payload never carries the ciphertext.
            ->and(json_encode($props['forecastAlert']))->not->toContain('cipherChecking');
    });

    it('stores a cause with no name as it is, and the page and the card label it on the request', function () {
        $account = entryAdaptAccount($this->user, 'Checking', 100000);
        entryAdaptLine($account, 'Salary', 300000, '2026-01-01');
        entryAdaptLine($account, 'Rent', -190000, '2026-01-05');
        // Confirmed from charges whose description is still encrypted: no name.
        entryAdaptLine($account, '', -700000, '2026-04-10', ForecastFrequency::Yearly);

        app(ForecastAlertService::class)->refresh($this->user);

        expect(ForecastAlert::query()->sole()->causes)->toBe([['name' => '', 'amount' => 700000]])
            ->and(entryAdaptProps($this->user, 'dashboard')['forecastAlert']['causes'])->toBe([['name' => 'Unnamed line', 'amount' => 700000]]);

        $this->actingAs($this->user)->get(route('forecast.index', ['account' => $account->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('forecast.alert.causes', [['name' => 'Unnamed line', 'amount' => 700000]]));
    });

    it('labels a line with no name in the rest of the month', function () {
        $account = entryAdaptAccount($this->user, 'Checking', 100000);
        entryAdaptLine($account, '', -4000, '2026-01-28');

        expect(entryAdaptProps($this->user, 'cashflow')['forecastRestOfMonth']['lines'])
            ->toBe([['name' => 'Unnamed line', 'date' => '2026-11-28', 'amount' => -4000]]);
    });
});

/*
 * At 11:30 UTC on 30 November it is already 1 December in Auckland and
 * still 30 November in Los Angeles: each card follows its owner's day.
 */
describe('the owner\'s today', function () {
    beforeEach(function () {
        $this->travelTo('2026-11-30 11:30:00');
    });

    dataset('owners either side of UTC', [
        'Auckland, already in December' => ['Pacific/Auckland', '2026-12'],
        'Los Angeles, still in November' => ['America/Los_Angeles', '2026-11'],
    ]);

    it('shows the warning from the owner\'s month on', function (string $timezone, string $month) {
        $user = entryAdaptOwner($timezone);
        $account = entryAdaptAccount($user, 'Checking', 100000);
        foreach (['2026-11', '2027-01'] as $alertMonth) {
            ForecastAlert::factory()->create(['user_id' => $user->id, 'account_id' => $account->id, 'month' => $alertMonth.'-01']);
        }

        // November is past for Auckland: its first month left short is January.
        expect(entryAdaptProps($user, 'dashboard')['forecastAlert']['month'])->toBe($month === '2026-12' ? '2027-01' : '2026-11');
    })->with('owners either side of UTC');

    it('sends the owner\'s today, which names the year of a date outside it', function (string $timezone, string $month) {
        $user = entryAdaptOwner($timezone);
        ForecastAlert::factory()->create(['user_id' => $user->id, 'account_id' => entryAdaptAccount($user, 'Checking', 100000)->id, 'month' => '2027-01-01']);

        expect(entryAdaptProps($user, 'dashboard')['forecastAlert']['today'])->toBe($month === '2026-12' ? '2026-12-01' : '2026-11-30');
    })->with('owners either side of UTC');

    it('offers and takes a reminder only while its day is still ahead of the owner', function (string $timezone, string $month) {
        $user = entryAdaptOwner($timezone);
        $alert = ForecastAlert::factory()->create(['user_id' => $user->id, 'account_id' => entryAdaptAccount($user, 'Checking', 100000)->id, 'month' => '2027-01-01']);
        $due = $month === '2026-12';

        expect(entryAdaptProps($user, 'dashboard')['forecastAlert']['remindOn'])->toBe($due ? null : '2026-12-01');

        $this->actingAs($user)->post(route('forecast.alerts.snooze', $alert))->assertStatus($due ? 422 : 204);

        expect($alert->fresh()->snoozed_until?->toDateString())->toBe($due ? null : '2026-12-01');
    })->with('owners either side of UTC');

    it('brings a snoozed warning back on the owner\'s day', function (string $timezone, string $month) {
        $user = entryAdaptOwner($timezone);
        ForecastAlert::factory()->create(['user_id' => $user->id, 'account_id' => entryAdaptAccount($user, 'Checking', 100000)->id, 'month' => '2027-01-01', 'snoozed_until' => '2026-12-01']);

        // Back from 1 December on in Auckland; still put away in Los Angeles.
        expect(entryAdaptProps($user, 'dashboard')['forecastAlert']['month'] ?? null)->toBe($month === '2026-12' ? '2027-01' : null);
    })->with('owners either side of UTC');

    it('puts a month that turns short away with a snooze only while it runs for the owner', function (string $timezone, string $month) {
        $user = entryAdaptOwner($timezone);
        $account = entryAdaptAccount($user, 'Checking', 100000);
        entryAdaptLine($account, 'Salary', 300000, '2026-01-01');
        entryAdaptLine($account, 'Rent', -190000, '2026-01-05');
        entryAdaptLine($account, 'Car insurance', -700000, '2026-04-10', ForecastFrequency::Yearly);
        entryAdaptLine($account, 'Property tax', -900000, '2026-05-20', ForecastFrequency::Yearly);
        // April was put away until 1 December, before May turned short.
        ForecastAlert::factory()->create(['user_id' => $user->id, 'account_id' => $account->id, 'month' => '2027-04-01', 'snoozed_until' => '2026-12-01']);

        app(ForecastAlertService::class)->refresh($user);

        expect(ForecastAlert::query()->where('month', '2027-05-01')->sole()->snoozed_until?->toDateString())
            ->toBe($month === '2026-12' ? null : '2026-12-01');
    })->with('owners either side of UTC');

    it('forecasts the rest of the owner\'s month', function (string $timezone, string $month) {
        $user = entryAdaptOwner($timezone);
        $account = entryAdaptAccount($user, 'Checking', 100000);
        entryAdaptLine($account, 'Phone', -3000, '2026-01-30');

        $rest = entryAdaptProps($user, 'cashflow')['forecastRestOfMonth'];

        expect($rest['month'])->toBe($month)
            ->and($rest['lines'])->toBe([['name' => 'Phone', 'date' => $month.'-30', 'amount' => -3000]]);
    })->with('owners either side of UTC');
});

/*
 * The user is a member of a shared space, the one they are in; its owner
 * has accounts, lines and alerts there too. Neither card adds anything of
 * the owner's, nor of the member's other space.
 */
describe('a shared space', function () {
    beforeEach(function () {
        $owner = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
        Feature::for($owner)->activate(Forecast::class);
        $this->household = Space::factory()->create(['owner_id' => $owner->id]);
        $personal = $this->user->provisionPersonalSpace();
        $this->household->members()->attach($this->user->id, ['id' => (string) Str::uuid(), 'role' => 'member']);
        $this->user->forceFill(['current_space_id' => $this->household->id])->save();

        $this->ownersAccount = entryAdaptAccount($owner, 'Owner checking', 900000, ['space_id' => $this->household->id]);
        $this->mine = entryAdaptAccount($this->user, 'My checking', 100000, ['space_id' => $this->household->id]);
        $this->elsewhere = entryAdaptAccount($this->user, 'My personal checking', 500000, ['space_id' => $personal->id]);

        expect($this->user->fresh()->activeSpace()->id)->toBe($this->household->id);
    });

    it('warns the member only of their own accounts there', function () {
        // The soonest two are the owner's and the member's in their other space.
        ForecastAlert::factory()->create(['user_id' => $this->ownersAccount->user_id, 'space_id' => $this->household->id, 'account_id' => $this->ownersAccount->id, 'month' => '2027-02-01']);
        ForecastAlert::factory()->create(['user_id' => $this->user->id, 'space_id' => $this->elsewhere->space_id, 'account_id' => $this->elsewhere->id, 'month' => '2027-03-01']);

        expect(entryAdaptProps($this->user, 'dashboard')['forecastAlert'])->toBeNull();

        ForecastAlert::factory()->create(['user_id' => $this->user->id, 'space_id' => $this->household->id, 'account_id' => $this->mine->id, 'month' => '2027-04-01']);

        expect(entryAdaptProps($this->user, 'dashboard')['forecastAlert'])
            ->accountId->toBe($this->mine->id)
            ->month->toBe('2027-04');
    });

    it('forecasts the rest of the month from the member\'s own accounts and lines there only', function () {
        entryAdaptLine($this->ownersAccount, 'Owner gym', -4000, '2026-01-28');
        entryAdaptLine($this->elsewhere, 'Personal gym', -1000, '2026-01-28');
        entryAdaptLine($this->mine, 'My gym', -2000, '2026-01-28');

        $rest = entryAdaptProps($this->user, 'cashflow')['forecastRestOfMonth'];

        expect($rest['lines'])->toBe([['name' => 'My gym', 'date' => '2026-11-28', 'amount' => -2000]])
            ->and($rest['estimates'])->toBe([])
            ->and($rest['endBalance'])->toBe(100000 - 2000);
    });
});
