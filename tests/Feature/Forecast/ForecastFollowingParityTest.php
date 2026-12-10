<?php

use App\Services\Forecast\Data\Occurrence;
use App\Services\Forecast\Data\ProjectionInput;
use App\Services\Forecast\FollowingTransferOccurrences;
use App\Services\Forecast\ForecastProjector;

/**
 * Sync adaptation. Both engines work the transfers that follow income out
 * from the input's own income (`followingTransfers`) and mark them
 * (`followsIncome`); the income's part of the band then counts, in the
 * pessimistic minimum, only on the income that stays. Upstream's parity fixtures build
 * their occurrences from lines, which never carry the mark, so these have a
 * fixture of their own; resources/js/lib/forecast/following-parity.test.ts
 * reads the same file.
 *
 * @return array<string, array{0: array<string, mixed>}>
 */
function forecastFollowingFixtures(): array
{
    $fixtures = json_decode(
        file_get_contents(__DIR__.'/../../Fixtures/forecast-following-parity.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    return collect($fixtures)
        ->mapWithKeys(fn (array $fixture): array => [$fixture['name'] => [$fixture]])
        ->all();
}

it('works out and projects a transfer that follows income the same way the client engine does', function (array $fixture) {
    $input = ProjectionInput::fromArray($fixture['input']);
    $occurrences = array_map(fn (Occurrence $occurrence): array => $occurrence->toArray(), (new FollowingTransferOccurrences)->derive($input)['occurrences']);

    expect($occurrences)->toBe($fixture['expected']['occurrences'])
        ->and((new ForecastProjector)->project($input))->toBe($fixture['expected']['projection']);
})->with(forecastFollowingFixtures());

it('changes nothing when it works its own result out again', function (array $fixture) {
    $input = ProjectionInput::fromArray([...$fixture['input'], 'occurrences' => $fixture['expected']['occurrences']]);

    expect(array_map(fn (Occurrence $occurrence): array => $occurrence->toArray(), (new FollowingTransferOccurrences)->derive($input)['occurrences']))->toBe($fixture['expected']['occurrences']);
})->with(forecastFollowingFixtures());

it('keeps the worked-out transfers figured by hand', function () {
    $moved = fn (string $name): array => collect(forecastFollowingFixtures()[$name][0]['expected']['occurrences'])
        ->filter(fn (array $occurrence): bool => ($occurrence['followsIncome'] ?? false) && str_starts_with($occurrence['itemId'], 'transfer-estimate:'))
        ->map(fn (array $occurrence): string => $occurrence['date'].' '.substr($occurrence['destinationAccountId'], 0, 4).' '.-$occurrence['amount'])
        ->values()
        ->all();

    // 899,999 millionths of 3,000.00 is 2,699.99; April's 5th is gone by the 10th, June has no 31st.
    expect($moved('works a following transfer out from the income: estimates on their day, the start month\'s days left, an estimate without a day, a line\'s income'))->toBe([
        '2027-04-10 savi 269999',
        '2027-05-05 savi 269999',
        '2027-05-20 savi 89999',
        '2027-05-31 savi 45000',
        '2027-06-30 savi 269999',
    ])
        ->and($moved('two following transfers out of one account never move more than landed, the first one first'))->toBe(['2027-04-15 savi 70000', '2027-04-15 fund 30001'])
        ->and($moved('an income that is gone takes what followed it along: the stale occurrence is dropped'))->toBe([])
        // Half of the 400 landing on the 10th, and the 1,000 still to move.
        ->and($moved('what an income already received still has to move leaves on the start date, with what lands that day'))->toBe(['2027-04-10 savi 120000'])
        ->and($moved('a share stays exact on an amount whose product with a million passes 2^53'))->toBe(['2027-04-15 savi 9999990000'])
        // The 400 that come back that day are not income: only the 3,000 move on.
        ->and($moved('what comes back from the account the income moves on to is a transfer of its own, not income to move on again'))->toBe(['2027-04-28 savi 300000']);
});

it('keeps the figures worked out by hand', function () {
    $april = fn (string $name): array => forecastFollowingFixtures()[$name][0]['expected']['projection']['accounts'][0]['months'][0];

    // 500 less 27 days of a 200 month is 320. The band is 80 of spend and
    // 300 of income: a tenth of the 3,000 estimated, or of what stays of it.
    expect($april('the income\'s band counts only on the estimated income a following transfer leaves behind'))->toMatchArray(['min' => 32000, 'band' => 38000, 'pessimisticMin' => 32000 - 8000 - 3000])
        ->and($april('a small following transfer leaves most of the income\'s band in place'))->toMatchArray(['min' => 32000, 'band' => 38000, 'pessimisticMin' => 32000 - 8000 - 27000])
        ->and($april('a transfer that does not follow income leaves the band whole, and so does a marked one without its definition'))->toMatchArray(['min' => 32000, 'band' => 38000, 'pessimisticMin' => 32000 - 38000])
        // 5.00 to start with, a line's 1,000 half moved on, and an estimated 200 half moved on: 100 of estimate stays exposed.
        ->and($april('what follows a line\'s income takes nothing off the band of the income that is estimated'))->toMatchArray(['min' => 500, 'band' => 2000, 'pessimisticMin' => 500 - 1000])
        // 200 to start with and the same 200 month of spend; the 3,000 go on and 400 come back.
        ->and($april('what comes back from the account the income moves on to is a transfer of its own, not income to move on again'))->toMatchArray(['min' => 2000, 'transfers' => -260000, 'close' => 20000 + 300000 - 20000 - 260000]);
});

it('never narrows a total\'s band: there the money only changed accounts', function (array $fixture) {
    $total = $fixture['expected']['projection']['total'][0];

    expect($total['pessimisticMin'])->toBe($total['min'] - $total['band']);
})->with(forecastFollowingFixtures());

it('keeps upstream\'s occurrence shape unless the transfer follows income', function () {
    $plain = new Occurrence('line', 'current', 'savings', '2027-04-28', '2027-04-28', -1000);
    $following = new Occurrence('line', 'current', 'savings', '2027-04-28', '2027-04-28', -1000, true);

    expect($plain->toArray())->not->toHaveKey('followsIncome')
        ->and($following->toArray())->toMatchArray(['followsIncome' => true])
        ->and(Occurrence::fromArray($following->toArray())->followsIncome)->toBeTrue()
        ->and(Occurrence::fromArray($plain->toArray())->followsIncome)->toBeFalse();
});
