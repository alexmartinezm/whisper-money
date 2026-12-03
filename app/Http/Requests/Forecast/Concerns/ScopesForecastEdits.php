<?php

namespace App\Http\Requests\Forecast\Concerns;

use App\Models\Account;
use App\Models\ForecastItem;
use App\Services\Forecast\ForecastAccounts;
use App\Services\Forecast\ForecastEditWindow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;

/**
 * What every forecast edit checks: the row is the user's and lives in the
 * space they are in (anything else reads as a row that does not exist), the
 * accounts named are ones the forecast includes, the categories named are
 * the user's in that space, and the months touched are ones the user may
 * change.
 */
trait ScopesForecastEdits
{
    /**
     * The largest amount an edit takes, in minor units: far beyond any real
     * balance, well inside the columns.
     */
    protected const MAX_AMOUNT = 100_000_000_000_000;

    protected function abortUnlessOwned(Model $model, ?string $spaceId): void
    {
        abort_if($this->user()->cannot('update', $model) || $spaceId !== $this->user()->activeSpace()->id, 404);
    }

    protected function abortUnlessEditableItem(ForecastItem $item): void
    {
        $this->abortUnlessOwned($item, $item->space_id);
        abort_if($item->isArchived(), 404);
    }

    protected function abortUnlessEditableAccount(Account $account): void
    {
        $this->abortUnlessOwned($account, $account->space_id);
        abort_if($account->isArchived(), 404);
    }

    protected function includedAccount(): In
    {
        return Rule::in(app(ForecastAccounts::class)->included($this->user(), $this->user()->activeSpace()->id)->modelKeys());
    }

    /**
     * A live category of the user's in the space they are in. The forecast
     * policies allow any create() and the rows never check whose category
     * they point at, so this is the only guard (sync adaptation): without
     * the space and the trash, a line or an estimate could name a category
     * of another of the user's spaces, or a deleted one.
     */
    protected function categoryInSpace(): Exists
    {
        return Rule::exists('categories', 'id')
            ->where('user_id', $this->user()->id)
            ->where('space_id', $this->user()->activeSpace()->id)
            ->whereNull('deleted_at');
    }

    protected function editWindow(): ForecastEditWindow
    {
        return app(ForecastEditWindow::class);
    }
}
