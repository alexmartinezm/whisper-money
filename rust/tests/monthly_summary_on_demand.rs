use app::enums::CategoryType;
use app::models::{Account, Category, MonthlySummary, Transaction, User};
use app::services::monthly_summary::{analysis, summaries};
use laravel::cache;
use laravel::http::client as http;
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use laravel::time::civil::{Date, date};
use laravel::time::{Timestamp, ToSpan};
use serde_json::{Value, json};

const GEMINI: &str = "gemini.test/*";

fn on_new_year(app: &Application) {
    app.travel_to("2027-01-01T12:00:00Z".parse::<Timestamp>().unwrap());
}

fn with_gemini() -> Application {
    app::testing::configure()
        .with_env("GEMINI_API_KEY", "test-key")
        .with_env("GEMINI_URL", "https://gemini.test/v1beta/")
        .with_env("AI_MONTHLY_SUMMARY_ATTEMPTS", "1")
        .create()
}

fn written() -> http::FakeResponse {
    http::response().json(json!({
        "id": "interaction",
        "status": "completed",
        "steps": [{ "type": "model_output", "content": [{ "type": "text", "text": "Groceries drove it." }] }],
    }))
}

async fn reader() -> laravel::Result<User> {
    create!(User::factory().onboarded() {
        currency_code: "EUR",
        locale: Some("en".to_owned()),
        timezone: Some("Europe/Madrid".to_owned()),
    })
    .await
}

async fn spend(user: &User, on: Date) -> laravel::Result<()> {
    record(user, on, CategoryType::Expense).await
}

async fn record(user: &User, on: Date, kind: CategoryType) -> laravel::Result<()> {
    let account = create!(Account::factory() { user_id: user.id, currency_code: "EUR" }).await?;
    let category = create!(Category::factory() { user_id: user.id, r#type: kind }).await?;
    create!(Transaction::factory() {
        user_id: user.id,
        account_id: account.id,
        category_id: Some(category.id),
        currency_code: "EUR",
        amount: -50_000,
        transaction_date: on,
        created_at: Some(app::support::dates::utc(on.at(9, 0, 0, 0))),
    })
    .await?;

    Ok(())
}

async fn sent_summary(user: &mut User, period: &str) -> laravel::Result<MonthlySummary> {
    let space = user.active_space().await?;
    create!(MonthlySummary::factory().sent() { user_id: user.id, space_id: space.id, period }).await
}

async fn summaries_of(user: &User) -> laravel::Result<Vec<MonthlySummary>> {
    Ok(MonthlySummary::query()
        .filter(MonthlySummary::user_id.eq(user.id))
        .get()
        .await?
        .into_iter()
        .collect())
}

async fn state_of(app: &Application, user: &User, url: &str) -> (Value, Value) {
    let response = app.get(url).acting_as(user).await;
    let page = response.assert_ok().assert_inertia();
    page.component("monthly-summaries/month");
    let props = page.page().props.clone();

    (props["period"].clone(), props["state"].clone())
}

#[laravel::test]
async fn the_old_address_opens_the_report_of_its_month(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let mut user = reader().await?;
    for period in ["2026-11", "2026-12"] {
        let summary = sent_summary(&mut user, period).await?;

        app.get(format!("/monthly-summary?period={period}"))
            .acting_as(&user)
            .await
            .assert_redirect_to(format!("http://localhost/summaries/{}", summary.id));
    }

    Ok(())
}

#[laravel::test]
async fn a_guest_is_asked_to_sign_in(app: Application) -> laravel::Result<()> {
    app.get("/monthly-summary?period=2026-12").await.assert_redirect();

    Ok(())
}

#[laravel::test]
async fn a_month_without_a_report_is_offered_and_never_frozen_by_looking(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let user = reader().await?;
    spend(&user, date(2026, 12, 31)).await?;

    for (url, period, state) in [
        ("/monthly-summary?period=2026-12", "2026-12", "ready"),
        ("/monthly-summary", "2026-12", "ready"),
        ("/monthly-summary?period=2026-13", "2026-12", "ready"),
        ("/monthly-summary?period=nonsense", "2026-12", "ready"),
        ("/monthly-summary?period=2026-11", "2026-11", "empty"),
        ("/monthly-summary?period=2027-01", "2027-01", "open"),
    ] {
        assert_eq!(state_of(&app, &user, url).await, (json!(period), json!(state)), "{url}");
    }
    assert!(summaries_of(&user).await?.is_empty());

    Ok(())
}

#[laravel::test]
async fn the_month_closes_on_the_readers_calendar(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-12-31T23:30:00Z".parse::<Timestamp>().unwrap());
    let madrid = reader().await?;
    let mut bogota = reader().await?;
    update!(bogota {
        timezone: Some("America/Bogota".to_owned())
    })
    .await?;
    for user in [&madrid, &bogota] {
        spend(user, date(2026, 12, 5)).await?;
    }

    let url = "/monthly-summary?period=2026-12";
    assert_eq!(state_of(&app, &madrid, url).await.1, "ready");
    assert_eq!(state_of(&app, &bogota, url).await.1, "open");

    Ok(())
}

#[laravel::test]
async fn asking_for_a_settled_month_freezes_it_once_and_lists_it(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let user = reader().await?;
    spend(&user, date(2026, 12, 5)).await?;
    spend(&user, date(2027, 1, 1)).await?;
    app.get("/summaries")
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("pending", "2026-12");

    app.post("/monthly-summary")
        .acting_as(&user)
        .json(json!({ "period": "2026-12" }))
        .await
        .assert_redirect();
    let frozen = summaries_of(&user).await?;
    assert_eq!(frozen.len(), 1);
    assert!(frozen[0].complete && frozen[0].sent_at.is_some() && frozen[0].dismissed_at.is_some());
    assert_eq!(frozen[0].payload["cashflow"]["expense"], 50_000);

    spend(&user, date(2026, 12, 6)).await?;
    app.post("/monthly-summary")
        .acting_as(&user)
        .json(json!({ "period": "2026-12" }))
        .await
        .assert_redirect_to(format!("http://localhost/summaries/{}", frozen[0].id));
    let again = summaries_of(&user).await?;
    assert_eq!(again.len(), 1);
    assert_eq!(again[0].payload, frozen[0].payload);

    app.get(format!("/summaries/{}", frozen[0].id))
        .acting_as(&user)
        .await
        .assert_ok();
    app.get("/summaries")
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("pending", Value::Null)
        .satisfies("summaries", |rows: Vec<Value>| {
            rows.len() == 1 && rows[0]["period"] == "2026-12"
        });

    Ok(())
}

#[laravel::test]
async fn a_month_still_settling_is_frozen_again_once_it_settles(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let user = reader().await?;
    spend(&user, date(2026, 12, 5)).await?;
    let ask = async || {
        app.post("/monthly-summary")
            .acting_as(&user)
            .json(json!({ "period": "2026-12" }))
            .await
            .assert_redirect();
    };

    ask().await;
    let partial = summaries_of(&user).await?;
    assert!(!partial[0].complete && partial[0].sent_at.is_none());
    app.get("/summaries")
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("pending", "2026-12");

    spend(&user, date(2026, 12, 6)).await?;
    spend(&user, date(2027, 1, 1)).await?;
    ask().await;
    let settled = summaries_of(&user).await?;
    assert_eq!(settled.len(), 1);
    assert!(settled[0].complete && settled[0].sent_at.is_some());
    assert_eq!(settled[0].payload["cashflow"]["expense"], 100_000);

    Ok(())
}

#[laravel::test]
async fn a_month_that_is_open_malformed_or_empty_is_refused(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let user = reader().await?;
    spend(&user, date(2027, 1, 1)).await?;

    for period in ["2027-01", "2026-13", "nonsense"] {
        app.post("/monthly-summary")
            .acting_as(&user)
            .json(json!({ "period": period }))
            .await
            .assert_unprocessable();
    }
    app.post("/monthly-summary")
        .acting_as(&user)
        .json(json!({ "period": "2026-12" }))
        .await
        .assert_redirect();
    assert!(summaries_of(&user).await?.is_empty());

    Ok(())
}

#[laravel::test(app = with_gemini)]
async fn the_reader_asks_for_the_analysis_once(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let http = http::fake().with(GEMINI, written());
    let mut user = reader().await?;
    let stranger = reader().await?;
    let summary = sent_summary(&mut user, "2026-12").await?;
    let report = format!("/summaries/{}", summary.id);
    let analysis = format!("{report}/analysis");

    app.get(&report)
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("canAnalyse", false);
    app.post(&analysis).acting_as(&user).await.assert_redirect();
    http.assert_sent_count(0);

    user.record_ai_consent().await?;
    app.get(&report)
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("canAnalyse", true);
    app.post(&analysis).acting_as(&stranger).await.assert_not_found();
    for _ in 0..2 {
        app.post(&analysis).acting_as(&user).await.assert_redirect();
    }

    http.assert_sent_count(1);
    app.get(&report)
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("analysis", "Groceries drove it.")
        .equals("canAnalyse", false);

    Ok(())
}

#[laravel::test(app = with_gemini)]
async fn an_unreachable_model_leaves_the_report_as_it_was(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let http = http::fake().with(GEMINI, http::failed_connection());
    let mut user = reader().await?;
    user.record_ai_consent().await?;
    let summary = sent_summary(&mut user, "2026-12").await?;
    let before = MonthlySummary::find(summary.id).await?.unwrap();

    app.post(format!("/summaries/{}/analysis", summary.id))
        .acting_as(&user)
        .await
        .assert_redirect();

    http.assert_sent_count(1);
    let after = MonthlySummary::find(summary.id).await?.unwrap();
    assert_eq!(serde_json::to_value(&after)?, serde_json::to_value(&before)?);

    Ok(())
}

#[laravel::test(app = with_gemini)]
async fn a_month_frozen_again_loses_the_analysis_of_its_old_figures(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let _http = http::fake().with(GEMINI, written());
    let mut user = reader().await?;
    user.record_ai_consent().await?;
    spend(&user, date(2026, 12, 5)).await?;
    let december = date(2026, 12, 1);
    let mut partial = summaries::freeze(&mut user, december, false).await?.unwrap();
    assert!(analysis::write(&mut partial, &user).await?.is_some());

    spend(&user, date(2027, 1, 1)).await?;
    let settled = summaries::freeze(&mut user, december, true).await?.unwrap();

    assert_eq!(settled.id, partial.id);
    assert!(settled.ai_analysis.is_none() && settled.ai_generated_at.is_none());

    Ok(())
}

#[laravel::test(app = with_gemini)]
async fn two_tabs_at_once_share_one_report_and_one_analysis(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let http = http::fake().with(GEMINI, written());
    let user = reader().await?;
    user.record_ai_consent().await?;
    spend(&user, date(2026, 12, 5)).await?;
    let (mut first_tab, mut second_tab) = (user.clone(), user.clone());
    let december = date(2026, 12, 1);

    let (first, second) = laravel::task::join!(
        summaries::freeze(&mut first_tab, december, true),
        summaries::freeze(&mut second_tab, december, true),
    );
    let (mut first, mut second) = (first?.unwrap(), second?.unwrap());
    assert_eq!(first.id, second.id);

    let (one, other) = laravel::task::join!(analysis::write(&mut first, &user), analysis::write(&mut second, &user),);
    assert_eq!(one?.as_deref(), Some("Groceries drove it."));
    assert_eq!(other?.as_deref(), Some("Groceries drove it."));
    http.assert_sent_count(1);

    Ok(())
}

#[laravel::test(app = with_gemini)]
async fn a_consent_withdrawn_while_waiting_its_turn_sends_nothing(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let http = http::fake().with(GEMINI, written());
    let mut user = reader().await?;
    user.record_ai_consent().await?;
    let mut summary = sent_summary(&mut user, "2026-12").await?;
    let other_analysis = cache::lock(&format!("monthly-summary:{}", user.id), 1.minute())?;
    assert!(other_analysis.acquire().await?);

    let (answer, withdrawn) = laravel::task::join!(analysis::write(&mut summary, &user), async {
        laravel::task::sleep(300.milliseconds()).await;
        user.revoke_ai_consent().await?;
        other_analysis.release().await
    });
    withdrawn?;

    assert_eq!(answer?, None);
    http.assert_sent_count(0);

    Ok(())
}

#[laravel::test]
async fn a_month_of_transfers_alone_gets_its_report(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let mut user = reader().await?;
    record(&user, date(2026, 12, 5), CategoryType::Transfer).await?;
    spend(&user, date(2027, 1, 1)).await?;
    assert!(summaries::freeze(&mut user, date(2026, 12, 1), true).await?.is_none());

    app.post("/monthly-summary")
        .acting_as(&user)
        .json(json!({ "period": "2026-12" }))
        .await
        .assert_redirect();

    let frozen = summaries_of(&user).await?;
    assert_eq!(frozen.len(), 1);
    assert!(frozen[0].complete && frozen[0].sent_at.is_some());
    app.get(format!("/summaries/{}", frozen[0].id))
        .acting_as(&user)
        .await
        .assert_ok();

    Ok(())
}

#[laravel::test]
async fn a_final_report_outlives_the_transactions_of_its_month(app: Application) -> laravel::Result<()> {
    on_new_year(&app);
    let mut user = reader().await?;
    let summary = sent_summary(&mut user, "2026-12").await?;

    app.post("/monthly-summary")
        .acting_as(&user)
        .json(json!({ "period": "2026-12" }))
        .await
        .assert_redirect_to(format!("http://localhost/summaries/{}", summary.id));

    Ok(())
}
