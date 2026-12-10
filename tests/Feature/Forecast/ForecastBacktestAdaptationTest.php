<?php

use App\Models\ForecastExcludedTransaction;
use App\Models\ForecastItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Forecast\Backtest\ForecastBacktester;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Console\Exception\RuntimeException;

/*
 * forecast:backtest on this fork (sync adaptation): nothing schedules it,
 * it needs the one user it backtests, never reads anyone else's history,
 * and its cut-offs follow that user's today. backtestAdaptationUser() lives
 * in tests/Pest.php, since ForecastFlagOffTest runs the command for one too.
 */

it('is not scheduled', function () {
    $commands = collect(app(Schedule::class)->events())->map(fn (Event $event): string => (string) $event->command);

    expect($commands)->not->toBeEmpty()
        ->and($commands->filter(fn (string $command): bool => str_contains($command, 'forecast:backtest')))->toBeEmpty();
});

it('needs a user, and finds nobody it was not named', function () {
    $this->travelTo('2026-11-15 12:00:00');
    backtestAdaptationUser();
    $this->mock(ForecastBacktester::class)->shouldNotReceive('observe');

    expect(fn () => Artisan::call('forecast:backtest'))->toThrow(RuntimeException::class, 'Not enough arguments (missing: "user")')
        ->and(Artisan::call('forecast:backtest', ['user' => 'nobody@example.com', '--min-users' => 1]))->toBe(1)
        ->and(Artisan::output())->toContain('No user has that email or id.')->not->toContain('Eligible users');
});

it('measures only the user it is named, by email or by id, however many others qualify', function (string $by) {
    $this->travelTo('2026-11-15 12:00:00');
    $named = backtestAdaptationUser();
    backtestAdaptationUser();
    backtestAdaptationUser();
    $this->mock(ForecastBacktester::class)->shouldReceive('observe')->once()
        ->withArgs(fn (User $user): bool => $user->is($named))
        ->andReturn([]);

    Artisan::call('forecast:backtest', ['user' => $by === 'email' ? $named->email : $named->id, '--cutoffs' => 1, '--min-count' => 1, '--min-users' => 1]);

    expect(Artisan::output())
        ->toContain('Eligible users: 1 (1 active and well kept; left out: 0 who already set up a forecast, 0 with a budget created after the first cut-off)')
        ->toContain('Spaces measured: 1 of 1');
})->with(['email', 'id']);

it('reads the forecast rows, one-offs and budgets of the named user only', function () {
    $this->travelTo('2026-11-15 12:00:00');
    $named = backtestAdaptationUser();
    $other = backtestAdaptationUser();
    $otherCharge = Transaction::query()->where('user_id', $other->id)->firstOrFail();
    ForecastItem::factory()->create(['user_id' => $other->id, 'account_id' => $otherCharge->account_id]);
    ForecastExcludedTransaction::factory()->create(['transaction_id' => $otherCharge->id]);
    $this->mock(ForecastBacktester::class)->shouldReceive('observe')->andReturn([]);
    $tables = ['forecast_items', 'forecast_estimate_adjustments', 'forecast_transfer_adjustments', 'forecast_excluded_transactions', 'budgets'];
    $reads = [];
    DB::listen(function (QueryExecuted $query) use ($tables, &$reads): void {
        if (Str::contains($query->sql, $tables)) {
            $reads[] = $query;
        }
    });

    Artisan::call('forecast:backtest', ['user' => $named->email, '--cutoffs' => 1, '--min-count' => 1, '--min-users' => 1]);

    expect(Artisan::output())->toContain('Eligible users: 1 (1 active and well kept; left out: 0 who already set up a forecast')
        ->and($reads)->toHaveCount(5)
        ->and(collect($reads)->reject(fn (QueryExecuted $query): bool => in_array($named->id, $query->bindings, true)))->toBeEmpty();
});

it('sets its cut-offs on the user\'s today, at a moment when UTC is in another month', function (string $timezone, string $now, string $actualsEnd) {
    $this->travelTo($now);
    $user = User::factory()->create(['currency_code' => 'EUR', 'timezone' => $timezone]);

    Artisan::call('forecast:backtest', ['user' => $user->email, '--cutoffs' => 1]);

    expect(Artisan::output())->toContain("actuals up to {$actualsEnd}");
})->with([
    'Auckland, already 1 December there' => ['Pacific/Auckland', '2026-11-30 11:30:00', '2026-11-30'],
    'Los Angeles, still 30 November there' => ['America/Los_Angeles', '2026-12-01 07:30:00', '2026-10-31'],
]);
