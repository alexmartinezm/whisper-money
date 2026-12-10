<?php

use App\Models\Account;
use App\Models\ForecastAccountSetting;
use App\Models\ForecastAlert;
use App\Models\ForecastDismissal;
use App\Models\ForecastEstimateAdjustment;
use App\Models\ForecastExcludedTransaction;
use App\Models\ForecastItem;
use App\Models\ForecastItemOverride;
use App\Models\ForecastItemVersion;
use App\Models\ForecastMatch;
use App\Models\ForecastSnapshot;
use App\Models\ForecastTransferAdjustment;
use App\Models\Space;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/*
 * A forecast is its owner's alone, even inside a shared space: the other
 * member, attached to the space as a real member, can neither view, edit nor
 * delete any of the owner's forecast rows kept in that space.
 */

/**
 * Every forecast model, made by an owner inside a given space.
 *
 * @return array<string, array{0: Closure(User, Space): Model}>
 */
function forecastRowsInSharedSpace(): array
{
    $account = fn (User $owner, Space $space): Account => Account::factory()->create(['user_id' => $owner->id, 'space_id' => $space->id]);
    $item = fn (User $owner, Space $space): ForecastItem => ForecastItem::factory()->create([
        'user_id' => $owner->id,
        'space_id' => $space->id,
        'account_id' => $account($owner, $space)->id,
    ]);
    $owned = fn (string $model): Closure => fn (User $owner, Space $space): Model => $model::factory()->create(['user_id' => $owner->id, 'space_id' => $space->id]);

    return [
        'item' => [$item],
        'item version' => [fn (User $owner, Space $space) => ForecastItemVersion::factory()->for($item($owner, $space))->create()],
        'item override' => [fn (User $owner, Space $space) => ForecastItemOverride::factory()->for($item($owner, $space))->create()],
        'match' => [fn (User $owner, Space $space) => ForecastMatch::factory()->for($item($owner, $space))->create()],
        'estimate adjustment' => [$owned(ForecastEstimateAdjustment::class)],
        'transfer adjustment' => [$owned(ForecastTransferAdjustment::class)],
        'dismissal' => [$owned(ForecastDismissal::class)],
        'snapshot' => [$owned(ForecastSnapshot::class)],
        'alert' => [$owned(ForecastAlert::class)],
        'account setting' => [fn (User $owner, Space $space) => ForecastAccountSetting::factory()->for($account($owner, $space))->create()],
        'excluded transaction' => [fn (User $owner, Space $space) => ForecastExcludedTransaction::factory()->for(Transaction::factory()->create([
            'user_id' => $owner->id,
            'space_id' => $space->id,
            'account_id' => $account($owner, $space)->id,
        ]))->create()],
    ];
}

it('lets only the owner act on a forecast row kept in a space shared with another member', function (Closure $make) {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $space = Space::factory()->create(['owner_id' => $owner->id, 'name' => 'Household', 'personal' => false]);
    $space->members()->attach($member->id, ['id' => (string) Str::uuid(), 'role' => 'member']);
    $owner->forceFill(['current_space_id' => $space->id])->save();
    $member->forceFill(['current_space_id' => $space->id])->save();

    $row = $make($owner, $space);

    expect($space->hasMember($member))->toBeTrue()
        ->and($owner->can('view', $row))->toBeTrue()
        ->and($owner->can('update', $row))->toBeTrue()
        ->and($owner->can('delete', $row))->toBeTrue()
        ->and($member->can('view', $row))->toBeFalse()
        ->and($member->can('update', $row))->toBeFalse()
        ->and($member->can('delete', $row))->toBeFalse();
})->with(forecastRowsInSharedSpace());
