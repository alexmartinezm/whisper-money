use crate::config::env_values::EnvValues;

use crate::parity;

/// The model that writes the analysis opening a reader's monthly summary, and how hard the send
/// tries to reach it.
#[derive(Clone, Debug)]
pub struct AiMonthlySummary {
    /// `ai_monthly_summary.enabled`: off, no model is asked about anyone and the email drops the
    /// analysis block, unless one was already written.
    pub enabled: bool,
    /// `ai_monthly_summary.provider`: the provider's name. `AI_PROVIDER` is the shared fallback.
    pub provider: String,
    pub model: String,
    /// Seconds one attempt waits for the model.
    pub timeout: i64,
    /// Attempts inside one send, with a growing pause between them.
    pub attempts: i64,
    /// The longest analysis kept, ellipsis included.
    pub max_length: i64,
}

impl AiMonthlySummary {
    #[must_use]
    pub fn from_env_values(env: &EnvValues) -> Self {
        Self {
            enabled: env.value("AI_MONTHLY_SUMMARY_ENABLED", true).to_bool(),
            provider: env
                .first("AI_MONTHLY_SUMMARY_PROVIDER", "AI_PROVIDER", "gemini")
                .to_text(),
            model: env.value("AI_MONTHLY_SUMMARY_MODEL", "gemini-flash-latest").to_text(),
            timeout: env.value("AI_MONTHLY_SUMMARY_TIMEOUT", "30").to_int(),
            attempts: env.value("AI_MONTHLY_SUMMARY_ATTEMPTS", "3").to_int(),
            max_length: env.value("AI_MONTHLY_SUMMARY_MAX_LENGTH", "900").to_int(),
        }
    }

    /// The most an analysis can take: the client may try each attempt twice, up to ten seconds
    /// apart, and attempt `n` ends with a pause of `n` half seconds.
    #[must_use]
    pub const fn longest_seconds(&self) -> i64 {
        let attempts = if self.attempts > 1 { self.attempts } else { 1 };

        attempts * (2 * self.timeout + 10 + attempts)
    }

    /// Whether the analysis is written, with a test's override when the test hooks are on.
    ///
    /// # Errors
    ///
    /// Fails when an override doesn't deserialize.
    pub async fn enabled() -> laravel::Result<bool> {
        let enabled = laravel::config().section::<Self>().enabled;

        parity::config("ai_monthly_summary.enabled", || enabled).await
    }

    /// The section as a test may have changed it.
    ///
    /// # Errors
    ///
    /// Fails when an override doesn't deserialize.
    pub async fn current() -> laravel::Result<Self> {
        let config = laravel::config().section::<Self>().clone();

        Ok(Self {
            enabled: parity::config("ai_monthly_summary.enabled", || config.enabled).await?,
            provider: parity::config("ai_monthly_summary.provider", || config.provider).await?,
            model: parity::config("ai_monthly_summary.model", || config.model).await?,
            timeout: parity::config("ai_monthly_summary.timeout", || config.timeout).await?,
            attempts: parity::config("ai_monthly_summary.attempts", || config.attempts).await?,
            max_length: parity::config("ai_monthly_summary.max_length", || config.max_length).await?,
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_longest_analysis_follows_the_configured_timeout_and_attempts() {
        let config = |timeout, attempts| AiMonthlySummary {
            enabled: true,
            provider: "gemini".to_owned(),
            model: "model".to_owned(),
            timeout,
            attempts,
            max_length: 900,
        };

        assert_eq!(config(30, 3).longest_seconds(), 219);
        assert_eq!(config(360, 1).longest_seconds(), 731);
        assert_eq!(config(30, 0).longest_seconds(), 71);
    }
}
