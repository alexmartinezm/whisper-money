<?php

use App\Console\Commands\RefreshForecasts;
use App\Enums\AccountType;
use App\Enums\ForecastAlertLevel;
use App\Enums\ForecastFrequency;
use App\Enums\ForecastItemKind;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\ForecastAccountSetting;
use App\Models\ForecastAlert;
use App\Models\ForecastItem;
use App\Models\User;
use App\Services\Forecast\ForecastAlertService;
use App\Services\Forecast\Refresh\EvaluateForecastAlerts;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Pennant\Feature;

/*
 * This fork stores and resolves forecast alerts and shows them inside the
 * app: no email, no bell, no preference (upstream #1413's sending side is not
 * taken). Upstream's cases about what is sent are replaced by one that fails
 * if anything is sent, or if the sending side comes back.
 */

/**
 * A user whose checking account starts November with 1.000,00 and pays
 * 300,00 rent on the 15th: it drops below zero in February 2027, the fourth
 * month of the forecast, and stays there to its end (November 2027).
 */
function alertsUser(): User
{
    $user = User::factory()->onboarded()->create(['timezone' => 'Europe/Madrid', 'currency_code' => 'EUR', 'locale' => 'es']);
    Feature::for($user)->activate(Forecast::class);
    $account = Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR', 'name' => 'Cuenta Nómina Secreta']);
    AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => '2026-11-01', 'balance' => 100_000]);
    ForecastItem::factory()->amount(-30_000)->create(['user_id' => $user->id, 'account_id' => $account->id, 'anchor_date' => '2026-01-15']);

    return $user;
}

function alertsAccount(User $user): Account
{
    return Account::query()->where('user_id', $user->id)->firstOrFail();
}

/**
 * @return list<string>
 */
function openAlertMonths(User $user): array
{
    return ForecastAlert::query()
        ->where('user_id', $user->id)
        ->whereNull('resolved_at')
        ->orderBy('month')
        ->get()
        ->map(fn (ForecastAlert $alert): string => $alert->month->format('Y-m'))
        ->all();
}

beforeEach(function () {
    Mail::fake();
    Notification::fake();
    $this->travelTo('2026-11-10 12:00:00');
});

it('stores a strong alert for each month short', function () {
    $user = alertsUser();

    $this->artisan('forecast:refresh')->assertSuccessful();

    expect(openAlertMonths($user))->toBe(['2027-02', '2027-03', '2027-04', '2027-05', '2027-06', '2027-07', '2027-08', '2027-09', '2027-10', '2027-11'])
        ->and(ForecastAlert::query()->where('level', '!=', ForecastAlertLevel::Strong)->count())->toBe(0)
        ->and(ForecastAlert::query()->where('space_id', alertsAccount($user)->space_id)->count())->toBe(10);
});

it('raises alerts without sending any email or notification, and the sending side is not here (sync adaptation)', function () {
    $user = alertsUser();

    $this->artisan('forecast:refresh')->assertSuccessful();
    ForecastItem::factory()->amount(-50_000)->create([
        'user_id' => $user->id,
        'account_id' => alertsAccount($user)->id,
        'anchor_date' => '2027-01-03',
        'frequency' => ForecastFrequency::Once,
        'kind' => ForecastItemKind::OneOff,
    ]);
    app(ForecastAlertService::class)->refresh($user);

    $serviceDependencies = array_map(
        fn (ReflectionParameter $parameter): string => (string) $parameter->getType(),
        (new ReflectionMethod(ForecastAlertService::class, '__construct'))->getParameters(),
    );

    expect(openAlertMonths($user))->toHaveCount(11)
        ->and(ForecastAlert::query()->whereNotNull('notified_at')->count())->toBe(0)
        ->and(class_exists('App\\Mail\\ForecastAlertEmail'))->toBeFalse()
        ->and(class_exists('App\\Notifications\\ForecastAlertRaised'))->toBeFalse()
        ->and(class_exists('App\\Services\\Forecast\\ForecastAlertNotifier'))->toBeFalse()
        ->and(method_exists(User::class, 'wantsForecastAlertEmail'))->toBeFalse()
        ->and($serviceDependencies)->each->not->toContain('Notif')
        ->and(view()->exists('mail.forecast-alert'))->toBeFalse();
    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
});

it('stores nothing new while the problem stays', function () {
    alertsUser();

    $this->artisan('forecast:refresh')->assertSuccessful();
    $this->travelTo('2026-11-10 13:00:00');
    $this->artisan('forecast:refresh')->assertSuccessful();

    expect(ForecastAlert::query()->count())->toBe(10)
        ->and(ForecastAlert::query()->pluck('first_seen_at')->map->toDateTimeString()->unique()->all())->toBe(['2026-11-10 12:00:00']);
});

it('resolves an alert that goes away, and starts it over when it comes back', function () {
    $user = alertsUser();
    $this->artisan('forecast:refresh')->assertSuccessful();

    $bonus = ForecastItem::factory()->amount(500_000)->create([
        'user_id' => $user->id,
        'account_id' => alertsAccount($user)->id,
        'anchor_date' => '2027-01-20',
        'frequency' => ForecastFrequency::Once,
        'kind' => ForecastItemKind::OneOff,
    ]);
    $this->artisan('forecast:refresh')->assertSuccessful();

    expect(openAlertMonths($user))->toBe([])
        ->and(ForecastAlert::query()->whereNotNull('resolved_at')->count())->toBe(10);

    $bonus->update(['archived_at' => now()]);
    // A week later: November's rent is behind, so February no longer falls short.
    $this->travelTo('2026-11-18 14:00:00');
    $this->artisan('forecast:refresh')->assertSuccessful();

    expect(openAlertMonths($user))->toHaveCount(9)
        ->and(ForecastAlert::query()->count())->toBe(10)
        ->and(ForecastAlert::query()->whereNull('resolved_at')->pluck('first_seen_at')->map->toDateTimeString()->unique()->all())->toBe(['2026-11-18 14:00:00']);
});

it('reopens a problem that flickers back within a week as it was', function () {
    $user = alertsUser();
    $this->artisan('forecast:refresh')->assertSuccessful();

    $bonus = ForecastItem::factory()->amount(500_000)->create([
        'user_id' => $user->id,
        'account_id' => alertsAccount($user)->id,
        'anchor_date' => '2027-01-20',
        'frequency' => ForecastFrequency::Once,
        'kind' => ForecastItemKind::OneOff,
    ]);
    $this->artisan('forecast:refresh')->assertSuccessful();
    $bonus->update(['archived_at' => now()]);
    $this->travelTo('2026-11-13 09:00:00');
    $this->artisan('forecast:refresh')->assertSuccessful();

    expect(openAlertMonths($user))->toHaveCount(10)
        ->and(ForecastAlert::query()->value('first_seen_at')->toDateTimeString())->toBe('2026-11-10 12:00:00');
});

it('opens an alert for a month that turns short later, without touching the others', function () {
    $user = alertsUser();
    $this->artisan('forecast:refresh')->assertSuccessful();
    $this->travelTo('2026-11-10 13:00:00');

    ForecastItem::factory()->amount(-50_000)->create([
        'user_id' => $user->id,
        'account_id' => alertsAccount($user)->id,
        'anchor_date' => '2027-01-03',
        'frequency' => ForecastFrequency::Once,
        'kind' => ForecastItemKind::OneOff,
    ]);
    $this->artisan('forecast:refresh')->assertSuccessful();

    $firstSeen = ForecastAlert::query()->get()->mapWithKeys(fn (ForecastAlert $alert): array => [$alert->month->format('Y-m') => $alert->first_seen_at->toDateTimeString()]);

    expect(openAlertMonths($user))->toHaveCount(11)
        ->and($firstSeen['2027-01'])->toBe('2026-11-10 13:00:00')
        ->and($firstSeen->except('2027-01')->unique()->values()->all())->toBe(['2026-11-10 12:00:00']);
});

it('counts the month in progress and the twelve after it for every user, subscribed or not (sync adaptation)', function () {
    config(['subscriptions.enabled' => true]);
    $user = alertsUser();
    expect($user->hasProPlan())->toBeFalse();

    $this->artisan('forecast:refresh')->assertSuccessful();

    expect(openAlertMonths($user))->toBe(['2027-02', '2027-03', '2027-04', '2027-05', '2027-06', '2027-07', '2027-08', '2027-09', '2027-10', '2027-11']);
});

it('opens an alert in the month the balance falls under the wanted minimum', function () {
    $user = alertsUser();
    ForecastAccountSetting::factory()->create(['account_id' => alertsAccount($user)->id, 'minimum_balance' => 50_000]);

    $this->artisan('forecast:refresh')->assertSuccessful();

    expect(openAlertMonths($user)[0])->toBe('2026-12');
});

it('resolves the open alerts of a user who has no forecast line left', function () {
    $user = alertsUser();
    $this->artisan('forecast:refresh')->assertSuccessful();

    ForecastItem::query()->where('user_id', $user->id)->update(['archived_at' => now()]);
    $this->artisan('forecast:refresh')->assertSuccessful();

    expect(openAlertMonths($user))->toBe([]);
});

it('does nothing for a user without the flag', function () {
    $user = alertsUser();
    Feature::for($user)->deactivate(Forecast::class);

    $this->artisan('forecast:refresh')->assertSuccessful();

    expect(ForecastAlert::query()->count())->toBe(0);
    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
});

it('is one of the hourly refresh steps', function () {
    $steps = (new ReflectionClassConstant(RefreshForecasts::class, 'HOURLY_STEPS'))->getValue();

    expect($steps)->toContain(EvaluateForecastAlerts::class);
});

it('never raises an alert for a credit card without a wanted minimum, by the page\'s rule', function () {
    $user = alertsUser();
    alertsAccount($user)->update(['type' => AccountType::CreditCard]);
    // A card is left out by default (upstream #1441), which alone would raise
    // nothing: include it, so the rule itself is what keeps it quiet (sync adaptation).
    ForecastAccountSetting::factory()->create(['account_id' => alertsAccount($user)->id, 'included' => true]);

    $this->artisan('forecast:refresh')->assertSuccessful();

    expect(ForecastAlert::query()->count())->toBe(0);
});
