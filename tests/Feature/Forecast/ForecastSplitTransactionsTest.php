<?php

use App\Enums\ForecastConfidence;
use App\Enums\ForecastFrequency;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Forecast\Data\CategoryEstimate;
use App\Services\Forecast\Data\ForecastCandidate;
use App\Services\Forecast\ForecastHistory;
use App\Services\Forecast\ForecastPlanBuilder;
use App\Services\Forecast\ForecastSuggestions;
use App\Services\Forecast\SpikeDetector;
use App\Services\Forecast\TransferPairer;
use App\Services\TransactionSplitter;

/*
 * A split replaces a transaction with its parts (rows carrying
 * `split_parent_id`) and soft-deletes the original. Everything the forecast
 * learns from comes through ForecastHistory, which reads live rows: the parts,
 * never the original as well. Each test asserts an exact figure that the
 * trashed original, read on top of its parts, would change.
 */

beforeEach(function () {
    $this->user = User::factory()->create(['currency_code' => 'EUR']);
    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'currency_code' => 'EUR']);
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

    $candidates = collect(app(ForecastSuggestions::class)->for($this->user, $this->user->current_space_id, '2026-11-26')['recurring'])
        ->filter(fn (ForecastCandidate $candidate): bool => $candidate->fingerprint === 'netflix')
        ->values();

    // The two parts are two charges of the same day: one gap of zero days
    // among six, so five of six gaps fit a month (the original, read as well,
    // would make it four of seven, and no candidate at all).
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
