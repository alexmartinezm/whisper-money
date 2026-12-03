<?php

use App\Enums\AccountType;
use App\Enums\ForecastConfidence;
use App\Enums\ForecastFrequency;
use App\Features\Forecast;
use App\Jobs\MatchTransactionsToForecast;
use App\Models\Account;
use App\Models\ForecastItem;
use App\Models\ForecastMatch;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Forecast\Data\CategoryEstimate;
use App\Services\Forecast\Data\ForecastCandidate;
use App\Services\Forecast\DescriptionFingerprint;
use App\Services\Forecast\ForecastHistory;
use App\Services\Forecast\ForecastMatcher;
use App\Services\Forecast\ForecastPlanBuilder;
use App\Services\Forecast\RecurringDetector;
use App\Services\Forecast\Refresh\RematchRecentTransactions;
use App\Services\Forecast\SpikeDetector;
use App\Services\Forecast\TransferPairer;
use App\Services\TransactionSplitter;
use Laravel\Pennant\Feature;

/*
 * A split replaces a transaction with its parts (rows carrying
 * `split_parent_id`) and soft-deletes the original. Everything the forecast
 * learns from comes through ForecastHistory, which reads live rows: the parts,
 * never the original as well. Each test asserts an exact figure that the
 * trashed original, read on top of its parts, would change.
 */

beforeEach(function () {
    $this->user = User::factory()->create(['currency_code' => 'EUR']);
    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    $this->food = forecastExpenseCategory($this->user);
    $this->groceries = forecastExpenseCategory($this->user, $this->food);
    $this->home = forecastExpenseCategory($this->user);

    $this->split = fn (Transaction $transaction, array $parts) => app(TransactionSplitter::class)->split($transaction, $parts);
});

it('estimates each category from the parts of a split, never from its original as well', function () {
    $past = forecastCharge($this->account, '2026-10-12', -40000, 'EL CORTE INGLES', $this->groceries);
    ($this->split)($past, [
        ['amount' => -30000, 'category_id' => $this->groceries->id],
        ['amount' => -10000, 'category_id' => $this->home->id],
    ]);
    $thisMonth = forecastCharge($this->account, '2026-11-03', -5000, 'EL CORTE INGLES', $this->groceries);
    ($this->split)($thisMonth, [
        ['amount' => -3000, 'category_id' => $this->groceries->id],
        ['amount' => -2000, 'category_id' => $this->home->id],
    ]);

    $estimates = collect(app(ForecastPlanBuilder::class)->build($this->user, $this->user->current_space_id, horizonMonths: 2, startDate: '2026-11-10')->categoryEstimates)
        ->mapWithKeys(fn (CategoryEstimate $estimate): array => [$estimate->categoryId.'|'.$estimate->month => $estimate->amount])
        ->sortKeys()
        ->all();

    // October is the account's only complete month: its median is October.
    // November is that, less what the parts already spent this month.
    expect($estimates)->toBe(collect([
        $this->food->id.'|2026-11' => 27000,
        $this->food->id.'|2026-12' => 30000,
        $this->home->id.'|2026-11' => 8000,
        $this->home->id.'|2026-12' => 10000,
    ])->sortKeys()->all());
});

it('judges spikes on the parts of a split, never on its original as well', function () {
    $charges = [];
    foreach (['2026-08-10', '2026-09-10', '2026-10-10'] as $date) {
        $charges[$date] = forecastCharge($this->account, $date, -10000, 'MERCADONA', $this->groceries);
    }
    foreach (['2026-09-10', '2026-10-10'] as $date) {
        ($this->split)($charges[$date], [
            ['amount' => -6000, 'category_id' => $this->groceries->id],
            ['amount' => -4000, 'category_id' => $this->groceries->id],
        ]);
    }
    $big = forecastCharge($this->account, '2026-11-20', -100000, 'EL CORTE INGLES', $this->groceries);
    [$spikePart] = ($this->split)($big, [
        ['amount' => -70000, 'category_id' => $this->groceries->id],
        ['amount' => -30000, 'category_id' => $this->groceries->id],
    ]);

    $spikes = app(SpikeDetector::class)->detect($this->user, $this->user->current_space_id, '2026-11-26');

    // Baseline charges 10000, 6000, 4000, 6000, 4000: the 95th percentile is
    // 9200 and every month spent 10000. Only the 70000 part is above three
    // times that; the 30000 part is not above it.
    expect($spikes)->toHaveCount(1)
        ->and($spikes[0]->transactionId)->toBe($spikePart->id)
        ->and($spikes[0]->amount)->toBe(70000)
        ->and($spikes[0]->categoryP95)->toBe(9200)
        ->and($spikes[0]->categoryMonthlyMedian)->toBe(10000);
});

it('detects a recurring charge one of whose charges was split, from its parts', function () {
    $subscriptions = forecastExpenseCategory($this->user);
    $charges = forecastMonthlyCharges($this->account, '2026-06-05', 6, -1500, 'NETFLIX', $subscriptions);
    $parts = ($this->split)($charges[0], [
        ['amount' => -1000, 'category_id' => $subscriptions->id],
        ['amount' => -500, 'category_id' => null],
    ]);

    // What the recurring detector reads (the "What you pay every month"
    // card): since #1432 the review suggests yearly payments only.
    $transactions = app(ForecastHistory::class)->transactions($this->user, $this->user->current_space_id, '2025-05-01', '2026-11-26');
    $candidates = collect(app(RecurringDetector::class)->detect(app(DescriptionFingerprint::class)->groups($transactions), app(TransferPairer::class)->pair($transactions), '2026-11-26'))
        ->filter(fn (ForecastCandidate $candidate): bool => $candidate->fingerprint === 'netflix')
        ->values();

    // The two parts are two charges of the same day: one gap of zero days
    // among six, so five of six gaps fit a month (the original, read as well,
    // would make it five of seven, and no candidate at all).
    expect($candidates)->toHaveCount(1)
        ->and($candidates[0]->frequency)->toBe(ForecastFrequency::Monthly)
        ->and($candidates[0]->confidence)->toBe(ForecastConfidence::Review)
        ->and($candidates[0]->amount)->toBe(-1500)
        ->and($candidates[0]->categoryId)->toBe($subscriptions->id)
        ->and($candidates[0]->transactionIds)->toEqualCanonicalizing([
            ...$parts->pluck('id')->all(),
            ...array_map(fn (Transaction $charge): string => $charge->id, array_slice($charges, 1)),
        ]);
});

it('pairs transfer legs from the parts of a split, never from its original', function () {
    $card = Account::factory()->creditCard()->create(['user_id' => $this->user->id, 'currency_code' => 'EUR']);
    $pairs = [];
    foreach (['2026-08-02', '2026-09-02', '2026-10-02'] as $date) {
        $pairs[$date] = [forecastCharge($this->account, $date, -60000, 'PAGO TARJETA'), forecastCharge($card, $date, 60000, 'PAGO RECIBIDO')];
    }
    ($this->split)($pairs['2026-10-02'][0], [
        ['amount' => -40000, 'category_id' => null],
        ['amount' => -20000, 'category_id' => null],
    ]);

    $legs = app(TransferPairer::class)->pair(app(ForecastHistory::class)->transactions($this->user, $this->user->current_space_id, '2026-08-01', '2026-11-26'));

    // October's card payment was split: neither part carries its amount, so
    // the card's incoming leg that month stays unpaired.
    expect(array_keys($legs))->toEqualCanonicalizing([
        $pairs['2026-08-02'][0]->id, $pairs['2026-08-02'][1]->id,
        $pairs['2026-09-02'][0]->id, $pairs['2026-09-02'][1]->id,
    ])
        ->and($legs[$pairs['2026-09-02'][0]->id]->counterpartAccountId)->toBe($card->id);
});

/**
 * Every pairing the forecast holds, as `transaction id => occurrence date`.
 *
 * @return array<string, string>
 */
function forecastPairings(): array
{
    return ForecastMatch::query()->get()
        ->mapWithKeys(fn (ForecastMatch $match): array => [$match->transaction_id => $match->occurrence_date->toDateString()])
        ->all();
}

it('moves a match from a split original to the part that pays the occurrence, and pays it once', function () {
    $this->travelTo('2026-11-10 12:00:00');
    Feature::for($this->user)->activate(Forecast::class);
    ForecastItem::factory()->amount(-90000)->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'anchor_date' => '2026-01-01',
        'date_window_days' => 3,
        'amount_tolerance' => 10000,
    ]);
    // Rent and the building's fees in one transfer: within the line's
    // tolerance, so the listener pairs it as it is booked.
    $original = forecastCharge($this->account, '2026-11-01', -100000, 'ALQUILER Y COMUNIDAD', $this->home);
    expect(forecastPairings())->toBe([$original->id => '2026-11-01']);

    [$rent, $fees] = ($this->split)($original, [
        ['amount' => -90000, 'category_id' => $this->home->id],
        ['amount' => -10000, 'category_id' => $this->home->id],
    ]);

    // Splitting soft-deletes the original, which fires the event that drops
    // its pairing: the occurrence is free again.
    expect(ForecastMatch::query()->where('transaction_id', $original->id)->exists())->toBeFalse();

    // Every way matching runs again, whatever the listener did with the
    // parts. The trashed original first, handed straight to the matcher and
    // to the bulk job while the occurrence may still be free, then the
    // hourly rematch.
    ForecastMatch::query()->delete();
    $trashed = Transaction::withTrashed()->findOrFail($original->id);
    expect(app(ForecastMatcher::class)->match($trashed))->toBeNull();
    MatchTransactionsToForecast::dispatchSync([$original->id]);
    expect(forecastPairings())->toBe([]);

    MatchTransactionsToForecast::dispatchSync([$original->id, $rent->id, $fees->id]);
    app(RematchRecentTransactions::class)->run($this->user->fresh());

    expect(forecastPairings())->toBe([$rent->id => '2026-11-01']);
});

it('gives the occurrence back to the original when a split is merged, and pays it once', function () {
    $this->travelTo('2026-11-10 12:00:00');
    Feature::for($this->user)->activate(Forecast::class);
    ForecastItem::factory()->amount(-90000)->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'anchor_date' => '2026-01-01',
        'date_window_days' => 3,
        'amount_tolerance' => 10000,
    ]);
    $original = forecastCharge($this->account, '2026-11-01', -100000, 'ALQUILER Y COMUNIDAD', $this->home);
    [$rent] = ($this->split)($original, [
        ['amount' => -90000, 'category_id' => $this->home->id],
        ['amount' => -10000, 'category_id' => $this->home->id],
    ]);
    app(RematchRecentTransactions::class)->run($this->user->fresh());
    expect(forecastPairings())->toBe([$rent->id => '2026-11-01']);

    app(TransactionSplitter::class)->merge($rent);

    // Deleting the parts drops the rent part's pairing. The original comes
    // back quietly, without the event that would match it, so the hourly
    // rematch is what pairs it again.
    expect(forecastPairings())->toBe([]);

    app(RematchRecentTransactions::class)->run($this->user->fresh());

    expect(forecastPairings())->toBe([$original->id => '2026-11-01']);
});
