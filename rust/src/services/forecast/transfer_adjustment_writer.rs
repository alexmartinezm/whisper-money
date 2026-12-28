//! Stores what the user says about a usual transfer between their accounts (see
//! [`transfer_adjustments`](super::transfer_adjustments), which reads it). A figure and the accounts
//! are kept apart, each over its own months, so stopping a transfer for one month leaves where it
//! goes alone. Setting the same month again replaces what was set, and "from this month on" replaces
//! what started later too. Run a write inside a transaction.

use laravel::db::Condition;
use laravel::model::create;
use laravel::str::Uuid;

use crate::locale::translate;
use crate::models::{Account, ForecastTransferAdjustment, User};
use crate::rules::RawInput;
use crate::services::forecast::calendar::{horizon_end, month_from_key, previous_day};
use crate::services::forecast::income_ledger::Pair;
use crate::services::forecast::plan;
use crate::services::forecast::transfers::{self, TransferEstimate};

/// Which adjustments of a transfer to go through.
#[derive(Clone, Copy)]
pub enum Kept {
    Figure,
    Accounts,
    Both,
}

/// A usual transfer of the user's in one space, under the pair its history is on.
pub struct AdjustableTransfer {
    user_id: Uuid,
    space_id: Uuid,
    pub learnt: TransferEstimate,
}

/// The usual transfer the history has from one account to the other, as the forecast works it out
/// now; `None` when it has none, so only a transfer between the user's own accounts in the space can
/// be adjusted.
///
/// # Errors
///
/// Fails when the accounts or the history can't be read.
pub async fn learnt(user: &User, space_id: Uuid, pair: Pair) -> laravel::Result<Option<AdjustableTransfer>> {
    let settings = plan::settings(user.id, space_id).await?;
    let included = plan::included(user.id, space_id, &settings).await?;
    // Two months: the one in progress drops a transfer with nothing left to move, the next never does.
    let estimates = transfers::estimate(user.id, space_id, &included, user.local_today(), 2).await?;

    Ok(estimates
        .into_iter()
        .find(|estimate| estimate.learnt_pair() == pair)
        .map(|learnt| AdjustableTransfer {
            user_id: user.id,
            space_id,
            learnt,
        }))
}

impl AdjustableTransfer {
    fn rows(&self, kept: Kept) -> Condition {
        let (from, to) = self.learnt.learnt_pair();
        let rows = ForecastTransferAdjustment::user_id.eq(self.user_id)
            & ForecastTransferAdjustment::space_id.eq(Some(self.space_id))
            & ForecastTransferAdjustment::from_account_id.eq(from)
            & ForecastTransferAdjustment::to_account_id.eq(to);

        match kept {
            Kept::Figure => rows & ForecastTransferAdjustment::new_from_account_id.is_null(),
            Kept::Accounts => rows & ForecastTransferAdjustment::new_from_account_id.is_not_null(),
            Kept::Both => rows,
        }
    }

    /// Its figure for a `Y-m` month, or from it on; zero stops it.
    ///
    /// # Errors
    ///
    /// Fails when the rows can't be written.
    pub async fn set_amount(&self, month: &str, from_here: bool, amount: i64) -> laravel::Result<()> {
        let starts_on = month_from_key(month);
        let replaced = if from_here {
            ForecastTransferAdjustment::starts_on.ge(starts_on)
        } else {
            ForecastTransferAdjustment::starts_on.eq(starts_on)
        };
        ForecastTransferAdjustment::query()
            .filter(self.rows(Kept::Figure) & replaced)
            .delete()
            .await?;

        let (from, to) = self.learnt.learnt_pair();
        create!(ForecastTransferAdjustment {
            user_id: self.user_id,
            space_id: Some(self.space_id),
            from_account_id: from,
            to_account_id: to,
            starts_on,
            ends_on: (!from_here).then(|| horizon_end(starts_on, 1)),
            amount: Some(amount),
        })
        .await?;

        Ok(())
    }

    /// The accounts it moves between in a `Y-m` month: the ones the user moved it to, else the pair
    /// it was learnt on.
    ///
    /// # Errors
    ///
    /// Fails when the rows can't be read.
    pub async fn accounts_in(&self, month: &str) -> laravel::Result<Pair> {
        let moved = ForecastTransferAdjustment::query()
            .filter(self.rows(Kept::Accounts))
            .order_by(ForecastTransferAdjustment::starts_on.desc())
            .order_by(ForecastTransferAdjustment::created_at.desc())
            .get()
            .await?
            .into_iter()
            .find(|adjustment| adjustment.covers(month))
            .and_then(|adjustment| adjustment.new_from_account_id.zip(adjustment.new_to_account_id));

        Ok(moved.unwrap_or_else(|| self.learnt.learnt_pair()))
    }

    /// Either side of the accounts it moves between from a `Y-m` month on; a side left `None` stays
    /// as it is in force that month. It takes the transfer's edits one at a time, so two sent at the
    /// same moment, one for each side, both count.
    ///
    /// # Errors
    ///
    /// Fails, as a `422`, when both sides end on the same account, or when the rows can't be written.
    pub async fn move_sides(&self, month: &str, from: Option<Uuid>, to: Option<Uuid>) -> laravel::Result<()> {
        let learnt = self.learnt.learnt_pair();
        // The account the history has it leave is always there: its row is the lock every edit of the
        // transfer waits on.
        Account::query()
            .filter(Account::id.eq(learnt.0))
            .lock_for_update()
            .value(Account::id)
            .await?;

        let in_force = self.accounts_in(month).await?;
        let moved = (from.unwrap_or(in_force.0), to.unwrap_or(in_force.1));
        if moved.0 == moved.1 {
            let field = if to.is_none() {
                "new_from_account_id"
            } else {
                "new_to_account_id"
            };
            let mut input = RawInput::default();
            input.reject(field, &translate("Choose two different accounts."));
            input.validated::<()>(None)?;
        }

        self.back_to_estimate(month, Kept::Accounts).await?;
        if moved != learnt {
            create!(ForecastTransferAdjustment {
                user_id: self.user_id,
                space_id: Some(self.space_id),
                from_account_id: learnt.0,
                to_account_id: learnt.1,
                starts_on: month_from_key(month),
                new_from_account_id: Some(moved.0),
                new_to_account_id: Some(moved.1),
            })
            .await?;
        }

        Ok(())
    }

    /// From a `Y-m` month on it is what the history says again: what the user set from then on is
    /// deleted, and what they set earlier ends the month before.
    ///
    /// # Errors
    ///
    /// Fails when the rows can't be written.
    pub async fn back_to_estimate(&self, month: &str, kept: Kept) -> laravel::Result<()> {
        let starts_on = month_from_key(month);
        ForecastTransferAdjustment::query()
            .filter(self.rows(kept) & ForecastTransferAdjustment::starts_on.ge(starts_on))
            .delete()
            .await?;
        let reaches_it =
            ForecastTransferAdjustment::ends_on.is_null() | ForecastTransferAdjustment::ends_on.ge(starts_on);
        ForecastTransferAdjustment::query()
            .filter(self.rows(kept) & reaches_it)
            .update()
            .ends_on(previous_day(starts_on))
            .await?;

        Ok(())
    }
}
