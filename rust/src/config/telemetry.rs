use crate::config::env_values::EnvValues;

/// Whether the browser sends usage events to the PostHog the frontend's bundle was built with. The key
/// is in the bundle, so this is what turns it off without building the image again.
#[derive(Clone, Debug)]
pub struct Telemetry {
    pub enabled: bool,
}

impl Telemetry {
    /// `TELEMETRY_ENABLED`, off unless set. Anything but a clear yes (`off`, `no`, a typo) leaves it off.
    #[must_use]
    pub fn from_env_values(env: &EnvValues) -> Self {
        Self {
            enabled: env.value("TELEMETRY_ENABLED", false).to_filter_bool(),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::Telemetry;
    use crate::config::env_values::EnvValues;

    #[test]
    fn telemetry_is_off_unless_turned_on() {
        let enabled = |pairs: &[(&str, &str)]| Telemetry::from_env_values(&EnvValues::from_pairs(pairs)).enabled;

        assert!(!enabled(&[]));
        assert!(enabled(&[("TELEMETRY_ENABLED", "true")]));
        for off in ["false", "0", "off", "no", "disabled"] {
            assert!(!enabled(&[("TELEMETRY_ENABLED", off)]), "{off}");
        }
    }
}
