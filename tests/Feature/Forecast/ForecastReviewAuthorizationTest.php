<?php

use App\Enums\AccountType;
use App\Enums\CategoryType;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\Category;
use App\Models\ForecastDismissal;
use App\Models\ForecastItem;
use App\Models\ForecastItemVersion;
use App\Models\ForecastMatch;
use App\Models\Space;
use App\Models\User;
use App\Services\Forecast\ForecastCalendar;
use App\Services\Forecast\ForecastReviewPresenter;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
 * The review's answers name rows by id in the body: suggestion keys (which
 * carry the account they are on), the account a one-sided transfer goes to,
 * the accounts typed-in payments go to, and the keys left out. The forecast
 * policies allow any create() and the rows never check whose account they
 * point at, so the request and the confirmation are the only guard (sync
 * adaptation). As in ForecastEditingAuthorizationTest, the user is a member
 * of a shared space, which is their active one, and each id is tried as a
 * stranger's, as the user's own in their personal space, and as the space
 * owner's in the shared space: each is refused and nothing is written, while
 * the same answers with the user's own ids go through.
 */

/**
 * A checking and a savings account of `$user` in `$space`, a rent charged on
 * the 1st for the last 12 months and a monthly transfer to a broker the app
 * does not see, with the keys of their suggestions as `$user` would get them
 * in `$space`.
 *
 * @return array{account: Account, savings: Account, rent: string, transfer: string}
 */
function reviewAuthzRows(User $user, Space $space): array
{
    $account = Account::factory()->create(['user_id' => $user->id, 'space_id' => $space->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    $savings = Account::factory()->create(['user_id' => $user->id, 'space_id' => $space->id, 'type' => AccountType::Savings, 'currency_code' => 'EUR']);
    $transfers = Category::factory()->create(['user_id' => $user->id, 'space_id' => $space->id, 'type' => CategoryType::Transfer]);

    for ($month = 0; $month < 12; $month++) {
        $date = ForecastCalendar::addMonths('2025-12-01', $month);
        forecastCharge($account, $date, -85000, 'ALQUILER PISO CENTRO', attributes: ['space_id' => $space->id]);
        forecastCharge($account, ForecastCalendar::addMonths('2025-12-03', $month), -20000, 'TRASPASO A BROKER', $transfers, ['space_id' => $space->id]);
    }

    $previous = $user->current_space_id;
    $user->forceFill(['current_space_id' => $space->id])->save();
    $review = app(ForecastReviewPresenter::class)->present($user->fresh(), $space->id);
    $user->forceFill(['current_space_id' => $previous])->save();

    $rent = collect($review['recurring'])->firstOrFail(fn (array $suggestion): bool => $suggestion['amount'] === -85000);
    $transfer = collect($review['recurring'])->firstOrFail(fn (array $suggestion): bool => $suggestion['kind'] === 'transfer');

    expect($transfer['destinationUnknown'])->toBeTrue();

    return ['account' => $account, 'savings' => $savings, 'rent' => $rent['key'], 'transfer' => $transfer['key']];
}

/**
 * Everything the review could write, so "nothing was written" is one
 * comparison.
 *
 * @return array<string, int>
 */
function reviewAuthzWrites(): array
{
    return [
        'items' => ForecastItem::query()->count(),
        'versions' => ForecastItemVersion::query()->count(),
        'matches' => ForecastMatch::query()->count(),
        'dismissals' => ForecastDismissal::query()->count(),
    ];
}

/**
 * @param  array<string, mixed>  $answers
 */
function postReviewAnswers(User $user, array $answers)
{
    return test()->actingAs($user)->from(route('forecast.index'))->post(route('forecast.review.store'), [
        'lines' => [],
        'dismissed' => [],
        'manual' => [],
        ...$answers,
    ]);
}

beforeEach(function () {
    $this->travelTo('2026-11-26 12:00:00');

    $owner = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $household = Space::factory()->create(['owner_id' => $owner->id]);
    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $personal = $this->user->provisionPersonalSpace();
    $household->members()->attach($this->user->id, ['id' => (string) Str::uuid(), 'role' => 'member']);
    $stranger = User::factory()->create(['currency_code' => 'EUR']);

    $this->rows = [
        'stranger' => reviewAuthzRows($stranger, $stranger->provisionPersonalSpace()),
        'elsewhere' => reviewAuthzRows($this->user, $personal),
        'member' => reviewAuthzRows($owner, $household),
        'mine' => reviewAuthzRows($this->user, $household),
    ];

    $this->user->forceFill(['current_space_id' => $household->id])->save();
    Feature::for($this->user)->activate(Forecast::class);

    expect($this->user->fresh()->activeSpace()->id)->toBe($household->id)
        ->and(reviewAuthzWrites())->toBe(['items' => 0, 'versions' => 0, 'matches' => 0, 'dismissals' => 0]);
});

dataset('foreign review rows', [
    'another user\'s' => 'stranger',
    'the user\'s own in another space' => 'elsewhere',
    'another member\'s in the same space' => 'member',
]);

/*
 * Each id the answers take, built from the user's own rows and one foreign
 * row, with the field the refusal lands on.
 */
dataset('review ids', [
    'a suggestion kept as a line (lines.*.keys)' => [fn (array $mine, array $theirs) => [['lines' => [['keys' => [$theirs['rent']], 'name' => 'Rent']]], 'lines']],
    'a suggestion merged into a line (lines.*.keys)' => [fn (array $mine, array $theirs) => [['lines' => [['keys' => array_values(array_unique([$mine['rent'], $theirs['rent']])), 'name' => 'Rent']]], 'lines']],
    'where a one-sided transfer goes (lines.*.destinationAccountId)' => [fn (array $mine, array $theirs) => [['lines' => [['keys' => [$mine['transfer']], 'destinationAccountId' => $theirs['savings']->id]]], 'lines.0.destinationAccountId']],
    'the account of a payment typed in (manual.*.accountId)' => [fn (array $mine, array $theirs) => [['manual' => [['name' => 'IBI', 'amount' => -48000, 'month' => 4, 'accountId' => $theirs['account']->id, 'frequency' => 'yearly']]], 'manual.0.accountId']],
]);

it('refuses an id of someone else, or of another space, in the answers, and writes nothing', function (Closure $answers, string $whose) {
    [$body, $field] = $answers($this->rows['mine'], $this->rows[$whose]);

    postReviewAnswers($this->user, $body)->assertSessionHasErrors($field);

    expect(reviewAuthzWrites())->toBe(['items' => 0, 'versions' => 0, 'matches' => 0, 'dismissals' => 0]);
})->with('review ids')->with('foreign review rows');

it('takes the same answers with the user\'s own ids', function (Closure $answers) {
    [$body] = $answers($this->rows['mine'], $this->rows['mine']);

    postReviewAnswers($this->user, $body)->assertSessionHasNoErrors();

    expect(ForecastItem::query()->where('user_id', $this->user->id)->count())->toBeGreaterThan(0);
})->with('review ids');

it('ignores a key of someone else, or of another space, among the ones left out, and dismisses nothing', function (string $whose) {
    postReviewAnswers($this->user, ['dismissed' => [$this->rows[$whose]['rent'], $this->rows[$whose]['transfer']]])->assertSessionHasNoErrors();

    expect(reviewAuthzWrites())->toBe(['items' => 0, 'versions' => 0, 'matches' => 0, 'dismissals' => 0]);

    // The same keys of the user's own are dismissed: the case is not vacuous.
    postReviewAnswers($this->user, ['dismissed' => [$this->rows['mine']['rent'], $this->rows['mine']['transfer']]])->assertSessionHasNoErrors();

    expect(ForecastDismissal::query()->where('user_id', $this->user->id)->count())->toBe(2);
})->with('foreign review rows');

it('shows only the user\'s own suggestions and accounts of the active space', function () {
    $review = app(ForecastReviewPresenter::class)->present($this->user, $this->user->activeSpace()->id);

    expect(collect($review['accounts'])->pluck('id')->all())->toEqualCanonicalizing([$this->rows['mine']['account']->id, $this->rows['mine']['savings']->id])
        ->and(collect([...$review['recurring'], ...$review['annual']])->pluck('accountId')->unique()->values()->all())->toBe([$this->rows['mine']['account']->id]);
});
