<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSpace;
use Carbon\Carbon;
use Database\Factories\ForecastTransferAdjustmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The user's own word on a usual transfer between two of their accounts
 * (see TransferEstimator), from `starts_on` until `ends_on` (open-ended
 * when null). The pair is the one the transfer's history is on. A row says
 * one thing: the month's figure (`amount`, zero stops the transfer), or the
 * accounts it moves between instead (`new_from_account_id` and
 * `new_to_account_id`). It only changes the forecast. This model is the
 * fork's own (see TransferAdjustments).
 *
 * @property string $id
 * @property string $user_id
 * @property string $from_account_id
 * @property string $to_account_id
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property int|null $amount
 * @property string|null $new_from_account_id
 * @property string|null $new_to_account_id
 */
class ForecastTransferAdjustment extends Model
{
    /** @use HasFactory<ForecastTransferAdjustmentFactory> */
    use BelongsToSpace, HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
        'space_id',
        'from_account_id',
        'to_account_id',
        'starts_on',
        'ends_on',
        'amount',
        'new_from_account_id',
        'new_to_account_id',
    ];

    /** @var list<string> */
    protected $hidden = [
        'space_id',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
            'amount' => 'integer',
        ];
    }

    /**
     * Whether the row moves the transfer to other accounts; else it sets
     * its figure.
     */
    public function changesAccounts(): bool
    {
        return $this->new_from_account_id !== null && $this->new_to_account_id !== null;
    }

    public function covers(string $month): bool
    {
        return $this->starts_on->toDateString() <= $month.'-31'
            && ($this->ends_on === null || $this->ends_on->toDateString() >= $month.'-01');
    }

    /**
     * The rows that move a transfer to other accounts (`true`), or those
     * that set its figure.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeChangingAccounts(Builder $query, bool $accounts = true): Builder
    {
        return $accounts ? $query->whereNotNull('new_from_account_id') : $query->whereNull('new_from_account_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'from_account_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }
}
