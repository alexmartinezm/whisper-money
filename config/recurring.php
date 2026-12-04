<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Looking ahead
    |--------------------------------------------------------------------------
    |
    | How far the cash-flow projection runs by default.
    |
    */
    'forecast_days' => 30,

    /*
    |--------------------------------------------------------------------------
    | Everyday spending
    |--------------------------------------------------------------------------
    |
    | Recurring charges are a minority of what leaves an account: groceries,
    | restaurants, fuel and presents are not subscriptions. A projection built
    | from recurring charges alone is optimistic every single month, so it also
    | estimates the rest from what the user actually spends.
    |
    | The estimate is the median of the last `spending_lookback_months` complete
    | months of non-recurring, expense-side outflow. A median rather than a mean
    | so one unusual month cannot set the pace; complete months only, so the one
    | in progress does not read as a cheap month; and a minimum below which
    | nothing is shown at all, because a confident figure drawn from two weeks
    | of history is worse than admitting there is not enough to go on.
    |
    */
    'spending_lookback_months' => 3,
    'spending_min_months' => 3,

    /*
    |--------------------------------------------------------------------------
    | Outlook
    |--------------------------------------------------------------------------
    |
    | How many months past the forecast window to list. A quarterly premium or
    | an annual renewal never lands inside 30 days, so without this they are
    | known but shown against no date at all.
    |
    | Only charges that do not come round every month appear here. Listing the
    | monthly ones too would restate the projection above twelve times over and
    | bury the irregular charges this list exists for.
    |
    */
    'outlook_months' => 12,
];
