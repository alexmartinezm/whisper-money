use laravel::db::Transaction;

/// The fork's production database already has all three, from the PHP app, with data in them: what
/// exists is left as it is.
pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    if !tx.schema().has_column("accounts", "include_in_net_worth").await? {
        tx.schema()
            .alter("accounts", |table| {
                table
                    .boolean("include_in_net_worth")
                    .default(true)
                    .after("hidden_on_dashboard");
            })
            .await?;
    }

    if !tx.schema().has_column("budget_periods", "regular_allocated_amount").await? {
        tx.schema()
            .alter("budget_periods", |table| {
                table
                    .big_integer("regular_allocated_amount")
                    .nullable()
                    .after("allocated_amount");
            })
            .await?;
    }

    if !tx.schema().has_table("forecast_transfer_adjustments").await? {
        tx.schema()
            .create("forecast_transfer_adjustments", |table| {
                // The accounts and users keys are in this collation, and a foreign key needs its own to match.
                table.charset("utf8mb4");
                table.collation("utf8mb4_unicode_ci");

                table.uuid("id").primary();
                table.foreign_uuid("user_id").constrained().cascade_on_delete();
                table.uuid("space_id").nullable();
                table
                    .foreign_uuid("from_account_id")
                    .references("accounts")
                    .cascade_on_delete();
                table
                    .foreign_uuid("to_account_id")
                    .references("accounts")
                    .cascade_on_delete();
                table.date("starts_on");
                table.date("ends_on").nullable();
                table.big_integer("amount").nullable();
                table
                    .foreign_uuid("new_from_account_id")
                    .nullable()
                    .references("accounts")
                    .cascade_on_delete();
                table
                    .foreign_uuid("new_to_account_id")
                    .nullable()
                    .references("accounts")
                    .cascade_on_delete();
                // `timestamps()` would make them `datetime(6)`, unlike every other table's.
                table.raw_column("created_at", "timestamp").nullable();
                table.raw_column("updated_at", "timestamp").nullable();

                table.index(["user_id", "space_id"]);
                table.index("space_id");
            })
            .await?;
    }

    Ok(())
}
