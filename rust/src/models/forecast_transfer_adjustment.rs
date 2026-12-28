use laravel::model::{BelongsTo, Draft, Faker, Hooks, IntoCreate, create, factory, model};
use laravel::str::Uuid;
use laravel::time::Timestamp;
use laravel::time::civil::Date;

use crate::models::concerns::{self, BelongsToSpace};
use crate::models::{Account, User, model_date};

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
    #[belongs_to]
    pub from_account: BelongsTo<Account>,
    #[belongs_to]
    pub to_account: BelongsTo<Account>,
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
