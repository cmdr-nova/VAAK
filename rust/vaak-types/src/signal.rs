//! Same coefficients as PHP ap_signal_multiplier. Callers handle age and source limits.
pub fn multiplier(kind: &str) -> f64 {
    match kind {
        "like" => 1.4,
        "boost" => 1.2,
        "reply" => 1.0,
        "bookmark" => 1.1,
        "follow" => 0.6,
        "impression" => -0.03,
        "click" => 0.30,
        "dwell" => 0.12,
        _ => 0.5,
    }
}

#[cfg(test)]
mod tests {
    #[test]
    fn matches_php_signal_contributions() {
        let cases: Vec<(String, f64, f64)> = serde_json::from_str(include_str!(
            "../../../api/fixtures/recommendations/signal-weights.json"
        ))
        .unwrap();
        for (kind, base, expected) in cases {
            assert!(
                (base * super::multiplier(&kind) - expected).abs() < 1e-9,
                "{kind}"
            );
        }
    }
}
