use app::enums::CategoryType;
use app::jobs::budgets::RecountBudget;
use app::models::{Account, Budget, BudgetPeriod, BudgetTransaction, Category, Transaction, User};
use app::services::budget_transactions::BudgetTransactions;
use app::services::budgets::{self, BudgetChanges};
use laravel::config::database::{Database, Source};
use laravel::db;
use laravel::model::create;
use laravel::prelude::*;
use laravel::task;
use laravel::testing::prelude::*;
use laravel::time::civil::date;
use laravel::time::{Timestamp, ToSpan};

/// Named after the test database, so removing the worktree drops it too.
fn committed() -> String {
    let base = std::env::var("DB_DATABASE").unwrap_or_else(|_| "whisper_money_test".to_owned());

    format!("{base}_race")
}

/// A database of its own without `refresh_database()`: one test connection would share every lock.
fn racing() -> Application {
    app::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("APP_BASE_PATH", concat!(env!("CARGO_MANIFEST_DIR"), "/..")),
            ("APP_ENV", "testing"),
            ("CACHE_STORE", "memory"),
            ("DB_DATABASE", &committed()),
            ("FEATURE_STORE", "memory"),
            ("MAIL_MAILER", "log"),
            ("OTEL_SDK_DISABLED", "true"),
            ("QUEUE_CONNECTION", "database"),
            ("SESSION_DRIVER", "memory"),
        ])
        .create()
}

async fn on_the_server(sql: String) -> laravel::Result<()> {
    let name = db::default_connection()?.name().to_owned();
    let mut settings = laravel::config().section::<Database>().connections[&name].clone();
    if let Source::MySql(options) = &mut settings.source {
        options.database = None;
    }
    db::manager()
        .connect(settings)?
        .query(db::AssertSqlSafe(sql))
        .unprepared()
        .await?;

    Ok(())
}

struct World {
    user: User,
    account: Account,
    budget: Budget,
    period: BudgetPeriod,
}

async fn world() -> laravel::Result<(World, Category)> {
    let user = create!(User::factory() { currency_code: "USD" }).await?;
    let account = create!(Account::factory() { user_id: user.id, currency_code: "USD" }).await?;
    let budget = create!(Budget::factory().monthly() { user_id: user.id, period_start_day: Some(1) }).await?;
    let period = create!(BudgetPeriod::factory() {
        budget_id: budget.id,
        start_date: date(2026, 8, 1),
        end_date: date(2026, 8, 31),
        allocated_amount: 100_000,
    })
    .await?;
    let world = World {
        user,
        account,
        budget,
        period,
    };
    let food = world.category().await?;
    world.budget.categories().attach(food.id).await?;

    Ok((world, food))
}

impl World {
    async fn category(&self) -> laravel::Result<Category> {
        create!(Category::factory() { user_id: self.user.id, r#type: CategoryType::Expense }).await
    }

    async fn spend(&self, category: &Category) -> laravel::Result<Transaction> {
        create!(Transaction::factory() {
            user_id: self.user.id,
            account_id: self.account.id,
            category_id: Some(category.id),
            transaction_date: date(2026, 8, 10),
            amount: -500,
            currency_code: "USD",
        })
        .await
    }

    async fn track(&self, category: &Category) -> laravel::Result<()> {
        let changes = BudgetChanges {
            category_ids: Some(vec![category.id]),
            ..BudgetChanges::default()
        };

        budgets::update(&mut self.budget.clone(), changes, None).await
    }

    fn recount(&self) -> RecountBudget {
        RecountBudget {
            budget_id: self.budget.id,
        }
    }

    async fn counted(&self) -> laravel::Result<Vec<laravel::str::Uuid>> {
        BudgetTransaction::query()
            .filter(BudgetTransaction::budget_period_id.eq(self.period.id))
            .pluck(BudgetTransaction::transaction_id)
            .await
    }

    async fn is_processing(&self) -> laravel::Result<bool> {
        Ok(BudgetPeriod::find_or_fail(self.period.id).await?.processing_historical)
    }
}

async fn held_for(transaction: &Transaction, milliseconds: i64) -> laravel::Result<()> {
    db::transaction(async |_| {
        Transaction::query()
            .filter(Transaction::id.eq(transaction.id))
            .lock_for_update()
            .first()
            .await?;
        task::sleep(milliseconds.milliseconds()).await;

        Ok(())
    })
    .await
}

async fn after<T>(milliseconds: i64, then: impl Future<Output = T>) -> T {
    task::sleep(milliseconds.milliseconds()).await;

    then.await
}

#[laravel::test(app = racing)]
async fn edits_and_the_counting_under_way_agree_on_the_last_tracking(app: Application) -> laravel::Result<()> {
    on_the_server(format!("DROP DATABASE IF EXISTS {}", committed())).await?;
    on_the_server(format!("CREATE DATABASE {}", committed())).await?;
    app.command("migrate --force").await.assert_successful();
    app.travel_to("2026-08-15T12:00:00Z".parse::<Timestamp>()?);

    let (one, food) = world().await?;
    let travel = one.category().await?;
    let spent = one.spend(&food).await?;
    let (held, assigned, edited) = task::join!(
        held_for(&spent, 1_000),
        after(200, async {
            BudgetTransactions::default()
                .assign_transaction(spent.clone(), false)
                .await
        }),
        after(500, one.track(&travel)),
    );
    held.and(assigned).and(edited)?;
    app.job(one.recount()).await.assert_succeeded();
    let after_the_assignment = (one.counted().await?, one.is_processing().await?);

    let (two, _) = world().await?;
    let (second, third) = (two.category().await?, two.category().await?);
    let (blocked, wanted) = (two.spend(&second).await?, two.spend(&third).await?);
    two.track(&second).await?;
    let (held, counted, edited) = task::join!(
        held_for(&blocked, 1_000),
        after(200, async { app.job(two.recount()).await }),
        after(500, two.track(&third)),
    );
    held.and(edited)?;
    counted.assert_succeeded();
    let still_processing = two.is_processing().await?;
    app.job(two.recount()).await.assert_succeeded();
    let after_two_edits = (two.counted().await?, two.is_processing().await?);
    on_the_server(format!("DROP DATABASE {}", committed())).await?;

    assert!(still_processing, "the first run ended over the older tracking");
    assert_eq!(after_two_edits, (vec![wanted.id], false), "a recount under way");
    assert_eq!(after_the_assignment, (vec![], false), "an assignment under way");

    Ok(())
}
