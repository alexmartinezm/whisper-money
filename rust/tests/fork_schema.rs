//! What the fork's own features add to the schema dump, and the models that read it.

use app::models::{Account, BudgetPeriod, ForecastTransferAdjustment, ForecastTransferAdjustmentPolicy, Space, User};
use laravel::db::{self, col};
use laravel::model::{create, update};
use laravel::testing::prelude::*;

const MIGRATION: &str = "2026_12_28_162931_add_net_worth_flag_regular_allocation_and_transfer_adjustments";

const TRANSFER_ADJUSTMENTS: &str = "\
CREATE TABLE `forecast_transfer_adjustments` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `space_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `from_account_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `to_account_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `starts_on` date NOT NULL,
  `ends_on` date DEFAULT NULL,
  `amount` bigint DEFAULT NULL,
  `new_from_account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_to_account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `forecast_transfer_adjustments_from_account_id_foreign` (`from_account_id`),
  KEY `forecast_transfer_adjustments_to_account_id_foreign` (`to_account_id`),
  KEY `forecast_transfer_adjustments_new_from_account_id_foreign` (`new_from_account_id`),
  KEY `forecast_transfer_adjustments_new_to_account_id_foreign` (`new_to_account_id`),
  KEY `forecast_transfer_adjustments_user_id_space_id_index` (`user_id`,`space_id`),
  KEY `forecast_transfer_adjustments_space_id_index` (`space_id`),
  CONSTRAINT `forecast_transfer_adjustments_from_account_id_foreign` FOREIGN KEY (`from_account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `forecast_transfer_adjustments_new_from_account_id_foreign` FOREIGN KEY (`new_from_account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `forecast_transfer_adjustments_new_to_account_id_foreign` FOREIGN KEY (`new_to_account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `forecast_transfer_adjustments_to_account_id_foreign` FOREIGN KEY (`to_account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `forecast_transfer_adjustments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

#[derive(db::FromRow)]
struct CreateTable {
    #[db(rename = "Create Table")]
    sql: String,
}

async fn definitions() -> laravel::Result<Vec<String>> {
    let tables = [
        db::query!("SHOW CREATE TABLE accounts"),
        db::query!("SHOW CREATE TABLE budget_periods"),
        db::query!("SHOW CREATE TABLE forecast_transfer_adjustments"),
    ];
    let mut definitions = Vec::new();
    for table in tables {
        definitions.extend(
            table
                .select_as::<CreateTable>()
                .await?
                .into_iter()
                .map(|table| table.sql),
        );
    }

    Ok(definitions)
}

/// A test database starts empty, and `migrate` builds it.
#[laravel::test]
async fn migrating_an_empty_database_adds_the_forks_columns_and_table(_app: Application) -> laravel::Result<()> {
    let definitions = definitions().await?;
    let [accounts, periods, adjustments] = definitions.as_slice() else {
        panic!("{definitions:?}");
    };

    assert!(
        accounts.contains(
            "`hidden_on_dashboard` tinyint(1) NOT NULL DEFAULT '0',\n  \
             `include_in_net_worth` tinyint(1) NOT NULL DEFAULT '1',\n"
        ),
        "{accounts}"
    );
    assert!(
        periods.contains(
            "`allocated_amount` bigint NOT NULL DEFAULT '0',\n  \
             `regular_allocated_amount` bigint DEFAULT NULL,\n"
        ),
        "{periods}"
    );
    assert_eq!(adjustments, TRANSFER_ADJUSTMENTS);

    Ok(())
}

#[laravel::test]
async fn migrating_a_database_that_already_has_them_keeps_their_rows_and_records_the_migration(
    app: Application,
) -> laravel::Result<()> {
    let account = create!(Account::factory() { include_in_net_worth: false }).await?;
    let period = create!(BudgetPeriod::factory() { regular_allocated_amount: Some(12_300_i64) }).await?;
    let adjustment = create!(ForecastTransferAdjustment::factory() { amount: Some(4_500_i64) }).await?;
    let before = definitions().await?;
    db::table("migrations")
        .filter(col("migration").eq(MIGRATION))
        .delete()
        .await?;

    app.command("migrate --force")
        .await
        .assert_successful()
        .assert_error_output_missing("Loading schema dump");

    assert_eq!(definitions().await?, before);
    app.assert_database_has("accounts", json!({ "id": account.id, "include_in_net_worth": false }))
        .await;
    app.assert_database_has(
        "budget_periods",
        json!({ "id": period.id, "regular_allocated_amount": 12_300 }),
    )
    .await;
    app.assert_database_has(
        "forecast_transfer_adjustments",
        json!({ "id": adjustment.id, "amount": 4_500 }),
    )
    .await;
    app.assert_database_has("migrations", json!({ "migration": MIGRATION }))
        .await;

    Ok(())
}

#[laravel::test]
async fn new_accounts_count_in_net_worth_and_new_periods_have_no_other_regular_amount(
    _app: Application,
) -> laravel::Result<()> {
    let account = Account::factory().create().await?;
    let period = BudgetPeriod::factory().create().await?;

    assert!(account.include_in_net_worth);
    assert_eq!(period.regular_allocated_amount, None);

    Ok(())
}

/// Until a feature reads the columns, no page or API answer may change.
#[laravel::test]
async fn the_new_columns_stay_out_of_the_json(_app: Application) -> laravel::Result<()> {
    let account = serde_json::to_value(Account::factory().create().await?)?;
    let period = serde_json::to_value(BudgetPeriod::factory().create().await?)?;

    assert_eq!(account.get("include_in_net_worth"), None);
    assert_eq!(period.get("regular_allocated_amount"), None);

    Ok(())
}

#[laravel::test]
async fn a_transfer_adjustment_takes_its_owners_space_and_only_the_owner_may_touch_it(
    _app: Application,
) -> laravel::Result<()> {
    let mut owner = User::factory().create().await?;
    let mut member = User::factory().create().await?;
    let space = create!(Space::factory() { owner_id: owner.id }).await?;
    update!(owner {
        current_space_id: Some(space.id)
    })
    .await?;
    update!(member {
        current_space_id: Some(space.id)
    })
    .await?;

    let adjustment = ForecastTransferAdjustment::factory().recycle(&owner).create().await?;

    assert_eq!(adjustment.space_id, Some(space.id));
    assert_eq!(adjustment.starts_on, laravel::now().date().first_of_month());
    assert_eq!((adjustment.ends_on, adjustment.amount), (None, Some(0)));
    let from = adjustment.from_account().first_or_fail().await?;
    let to = adjustment.to_account().first_or_fail().await?;
    assert_ne!(from.id, to.id);
    assert_eq!((from.user_id, to.user_id), (owner.id, owner.id));
    for (user, allowed) in [(&owner, true), (&member, false)] {
        assert_eq!(
            user.can(ForecastTransferAdjustmentPolicy::view, &adjustment).await?,
            allowed
        );
        assert_eq!(
            user.can(ForecastTransferAdjustmentPolicy::update, &adjustment).await?,
            allowed
        );
        assert_eq!(
            user.can(ForecastTransferAdjustmentPolicy::delete, &adjustment).await?,
            allowed
        );
    }

    Ok(())
}
