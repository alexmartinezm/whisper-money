<?php

namespace App\Models;

use App\Enums\ChartColorScheme;
use Database\Factories\UserSettingFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property ChartColorScheme $chart_color_scheme
 * @property bool $include_loans_in_net_worth_chart
 * @property bool $include_real_estate_in_net_worth_chart
 * @property bool $notify_on_bank_transactions_synced
 * @property bool $notify_on_inactive_no_bank
 * @property bool $budget_notify_on_new_transaction
 * @property bool $budget_notify_on_close_to_limit
 * @property bool $budget_notify_on_over_limit
 * @property bool $savings_goal_notify_on_month_end_reminder
 * @property bool $forecast_notify_email
 */
class UserSetting extends Model
{
    /** @use HasFactory<UserSettingFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
        'chart_color_scheme',
        'include_loans_in_net_worth_chart',
        'include_real_estate_in_net_worth_chart',
        'notify_on_bank_transactions_synced',
        'notify_on_inactive_no_bank',
        'budget_notify_on_new_transaction',
        'budget_notify_on_close_to_limit',
        'budget_notify_on_over_limit',
        'savings_goal_notify_on_month_end_reminder',
        'forecast_notify_email',
    ];

    /**
     * Columns the retired recurring model left behind. Nothing reads them, and
     * the shared Inertia props load this row with the signed-in user, so they
     * would otherwise reach the browser. They go with the columns when the
     * second retirement PR drops them.
     *
     * @var list<string>
     */
    protected $hidden = [
        'notify_upcoming_recurring',
        'notify_runway_shortfall',
        'runway_alerted_low_on',
        'notify_price_changes',
    ];

    protected function casts(): array
    {
        return [
            'chart_color_scheme' => ChartColorScheme::class,
            'include_loans_in_net_worth_chart' => 'boolean',
            'include_real_estate_in_net_worth_chart' => 'boolean',
            'notify_on_bank_transactions_synced' => 'boolean',
            'notify_on_inactive_no_bank' => 'boolean',
            'budget_notify_on_new_transaction' => 'boolean',
            'budget_notify_on_close_to_limit' => 'boolean',
            'budget_notify_on_over_limit' => 'boolean',
            'savings_goal_notify_on_month_end_reminder' => 'boolean',
            'forecast_notify_email' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
