//! The `forecast_transfer_adjustments` table.

use laravel::model::{BelongsTo, Draft, Faker, Hooks, IntoCreate, create, factory, model};
use laravel::str::Uuid;
use laravel::time::Timestamp;
use laravel::time::civil::Date;

use crate::models::concerns::{self, BelongsToSpace};
use crate::models::{Account, User, model_date};
use crate::services::forecast::calendar::month_key;

/// A row of `forecast_transfer_adjustments`: the user's own word on a usual transfer between two of
/// their accounts, from `starts_on` until `ends_on` (open-ended when null). The pair is the one the
/// transfer's history is on. A row says one thing: the month's figure (`amount`, zero stops the
/// transfer), or the accounts it moves between instead (`new_from_account_id` and
/// `new_to_account_id`). It only changes the forecast, never a transaction. Serializes without
/// `space_id`.
#[model(hooks)]
pub struct ForecastTransferAdjustment {
    pub id: Uuid,
    pub user_id: Uuid,
    #[serde(skip)]
    pub space_id: Option<Uuid>,
    pub from_account_id: Uuid,
    pub to_account_id: Uuid,
    pub starts_on: Date,
    pub ends_on: Option<Date>,
    pub amount: Option<i64>,
    pub new_from_account_id: Option<Uuid>,
    pub new_to_account_id: Option<Uuid>,
    #[serde(serialize_with = "model_date::serialize")]
    pub created_at: Option<Timestamp>,
    #[serde(serialize_with = "model_date::serialize")]
    pub updated_at: Option<Timestamp>,

    #[belongs_to]
    pub user: BelongsTo<User>,
    /// The account, deleted or not, as a required relation always has its row.
    #[belongs_to]
    pub from_account: BelongsTo<Account>,
    /// Deleted or not, like `from_account`.
    #[belongs_to]
    pub to_account: BelongsTo<Account>,
}

impl ForecastTransferAdjustment {
    /// Whether the row moves the transfer to other accounts; else it sets its figure.
    #[must_use]
    pub const fn changes_accounts(&self) -> bool {
        self.new_from_account_id.is_some() && self.new_to_account_id.is_some()
    }

    /// Whether it covers a `Y-m` month.
    #[must_use]
    pub fn covers(&self, month: &str) -> bool {
        month_key(self.starts_on).as_str() <= month
            && self.ends_on.is_none_or(|ends_on| month_key(ends_on).as_str() >= month)
    }
}

impl Hooks for ForecastTransferAdjustment {
    async fn creating(draft: &mut Draft<Self>) -> laravel::Result<()> {
        concerns::fill_default_space(draft).await
    }
}

impl BelongsToSpace for ForecastTransferAdjustment {
    const USER_ID: laravel::model::Column<Self, Uuid> = Self::user_id;
    const SPACE_ID: laravel::model::Column<Self, Option<Uuid>> = Self::space_id;
}

concerns::handles_forecast_ownership!(ForecastTransferAdjustmentPolicy for ForecastTransferAdjustment, owner: |row| Some(row.user_id));

/// The transfer stopped from this month on. Pass the owner with `.recycle(&user)` so the accounts
/// are theirs too.
#[factory(ForecastTransferAdjustment)]
pub struct ForecastTransferAdjustmentFactory;

impl ForecastTransferAdjustmentFactory {
    fn definition(_fake: &mut Faker) -> impl IntoCreate<ForecastTransferAdjustment> {
        create!(ForecastTransferAdjustment {
            user: User::factory(),
            from_account: Account::factory(),
            to_account: Account::factory(),
            starts_on: laravel::now().date().first_of_month(),
            amount: 0,
        })
    }
}
