<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Imports\AccountPurger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The retired recurring model's two tables stay until a later PR drops them,
 * with no model or code left to clean them up. Deleting what their rows point
 * at must keep working on its own: the app's soft deletes leave them alone,
 * and a row deleted for good lets the foreign keys of
 * 2026_07_31_090000_create_recurring_series_tables and
 * 2026_09_16_160711_add_merged_into_to_recurring_series_table do the rest.
 */

/**
 * One row of the retired series table, written by hand: no model writes it any more.
 *
 * @param  array<string, mixed>  $overrides
 */
function insertRetiredSeriesRow(User $user, array $overrides = []): string
{
    $id = (string) Str::uuid();

    DB::table('recurring_series')->insert([
        'id' => $id,
        'user_id' => $user->id,
        'space_id' => $user->activeSpace()->id,
        'match_field' => 'creditor_name',
        'merchant_key' => 'acme streaming '.$id,
        'display_name' => 'Acme Streaming',
        'cadence' => 'monthly',
        'interval_days' => 30,
        'expected_amount' => -1299,
        'amount_is_variable' => false,
        'currency_code' => 'EUR',
        'direction' => 'expense',
        'first_occurred_on' => '2026-08-21',
        'last_occurred_on' => '2026-11-21',
        'next_expected_on' => '2026-12-21',
        'occurrence_count' => 4,
        'status' => 'active',
        'user_state' => 'detected',
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ]);

    return $id;
}

function insertRetiredSeriesLink(string $seriesId, string $transactionId): void
{
    DB::table('recurring_series_transaction')->insert([
        'id' => (string) Str::uuid(),
        'recurring_series_id' => $seriesId,
        'transaction_id' => $transactionId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

beforeEach(function () {
    $this->user = User::factory()->onboarded()->create();
    $this->account = Account::factory()->create(['user_id' => $this->user->id]);
    $this->category = Category::factory()->create(['user_id' => $this->user->id]);
    $this->transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => $this->category->id,
    ]);
    $this->seriesId = insertRetiredSeriesRow($this->user, [
        'account_id' => $this->account->id,
        'category_id' => $this->category->id,
    ]);
    insertRetiredSeriesLink($this->seriesId, $this->transaction->id);

    // Someone else's rows, which no deletion below may reach.
    $stranger = User::factory()->onboarded()->create();
    $strangerTransaction = Transaction::factory()->create(['user_id' => $stranger->id]);
    $this->strangerSeriesId = insertRetiredSeriesRow($stranger);
    insertRetiredSeriesLink($this->strangerSeriesId, $strangerTransaction->id);
});

/**
 * @return array{account_id: ?string, category_id: ?string}|null
 */
function retiredSeriesPointers(string $seriesId): ?array
{
    $row = DB::table('recurring_series')->where('id', $seriesId)->first(['account_id', 'category_id']);

    return $row === null ? null : ['account_id' => $row->account_id, 'category_id' => $row->category_id];
}

function retiredSeriesLinkCount(string $seriesId): int
{
    return DB::table('recurring_series_transaction')->where('recurring_series_id', $seriesId)->count();
}

it('lets a user delete their account, and takes their series and links with the user row', function () {
    $this->actingAs($this->user)
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    // The app's deletion is soft: the rows stay, read by nobody.
    expect(User::withTrashed()->findOrFail($this->user->id)->trashed())->toBeTrue()
        ->and(retiredSeriesPointers($this->seriesId))->not->toBeNull()
        ->and(retiredSeriesLinkCount($this->seriesId))->toBe(1);

    // See the next case for a series that points at one of the user's accounts.
    DB::table('recurring_series')->where('id', $this->seriesId)->update(['account_id' => null]);
    User::withTrashed()->findOrFail($this->user->id)->forceDelete();

    expect(DB::table('recurring_series')->where('user_id', $this->user->id)->exists())->toBeFalse()
        ->and(retiredSeriesLinkCount($this->seriesId))->toBe(0)
        ->and(retiredSeriesPointers($this->strangerSeriesId))->not->toBeNull()
        ->and(retiredSeriesLinkCount($this->strangerSeriesId))->toBe(1);
});

it('cannot delete for good a user whose series points at one of their accounts, until the table is dropped', function () {
    // Known gap, not a contract: MySQL refuses the delete (error 1452, on the
    // series' own user foreign key) while a series of the user points at one
    // of their accounts. With that pointer cleared the same delete goes
    // through, the category pointer still set, as the previous case shows; why
    // the account path alone trips it was not pinned down. The app never
    // deletes a user for good (its deletion is soft), and dropping the table
    // removes the trap; this case goes with it.
    expect(fn () => DB::table('users')->where('id', $this->user->id)->delete())
        ->toThrow(QueryException::class, 'recurring_series_user_id_foreign');

    expect(DB::table('users')->where('id', $this->user->id)->exists())->toBeTrue()
        ->and(retiredSeriesPointers($this->seriesId))->toBe(['account_id' => $this->account->id, 'category_id' => $this->category->id]);
});

it('lets a user delete an account, and clears the series account once it is purged', function () {
    $this->actingAs($this->user)
        ->delete(route('accounts.destroy', $this->account))
        ->assertRedirect(route('accounts.list'));

    expect(Account::withTrashed()->findOrFail($this->account->id)->trashed())->toBeTrue()
        ->and(retiredSeriesPointers($this->seriesId))->toBe(['account_id' => $this->account->id, 'category_id' => $this->category->id])
        ->and(retiredSeriesLinkCount($this->seriesId))->toBe(1);

    // The app's own way to delete an account for good, with its movements.
    app(AccountPurger::class)->purge(collect([$this->account->id]));

    expect(Account::withTrashed()->find($this->account->id))->toBeNull()
        ->and(retiredSeriesPointers($this->seriesId))->toBe(['account_id' => null, 'category_id' => $this->category->id])
        ->and(retiredSeriesLinkCount($this->seriesId))->toBe(0)
        ->and(retiredSeriesLinkCount($this->strangerSeriesId))->toBe(1);
});

it('lets a user delete a category, and clears the series category once it is gone for good', function () {
    $this->actingAs($this->user)
        ->delete(route('categories.destroy', $this->category))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('categories.index'));

    expect(Category::withTrashed()->findOrFail($this->category->id)->trashed())->toBeTrue()
        ->and(retiredSeriesPointers($this->seriesId))->toBe(['account_id' => $this->account->id, 'category_id' => $this->category->id]);

    Category::withTrashed()->findOrFail($this->category->id)->forceDelete();

    expect(retiredSeriesPointers($this->seriesId))->toBe(['account_id' => $this->account->id, 'category_id' => null])
        ->and(retiredSeriesLinkCount($this->seriesId))->toBe(1);
});

it('lets a user delete a transaction, and drops its link once it is gone for good', function () {
    $this->actingAs($this->user)
        ->deleteJson(route('transactions.destroy', $this->transaction))
        ->assertSuccessful();

    $this->assertSoftDeleted('transactions', ['id' => $this->transaction->id]);
    expect(retiredSeriesLinkCount($this->seriesId))->toBe(1);

    // For good the way the app does it (an import undone, an account purged):
    // a query, with no model events.
    Transaction::withTrashed()->whereKey($this->transaction->id)->forceDelete();

    expect(retiredSeriesLinkCount($this->seriesId))->toBe(0)
        ->and(retiredSeriesPointers($this->seriesId))->toBe(['account_id' => $this->account->id, 'category_id' => $this->category->id])
        ->and(retiredSeriesLinkCount($this->strangerSeriesId))->toBe(1);
});

it('clears the merge pointer of a series whose target is deleted, and drops the target links', function () {
    $absorbedId = insertRetiredSeriesRow($this->user, ['merged_into_id' => $this->seriesId]);

    DB::table('recurring_series')->where('id', $this->seriesId)->delete();

    expect(DB::table('recurring_series')->where('id', $absorbedId)->value('merged_into_id'))->toBeNull()
        ->and(DB::table('recurring_series')->where('id', $absorbedId)->exists())->toBeTrue()
        ->and(retiredSeriesLinkCount($this->seriesId))->toBe(0)
        ->and(retiredSeriesLinkCount($this->strangerSeriesId))->toBe(1);
});
