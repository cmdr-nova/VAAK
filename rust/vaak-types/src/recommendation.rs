//! Ranked Home only. Match PHP ap_home_recommendation_bonus.

/// Five minutes per doubling of (1 + score), capped at thirty minutes.
pub fn bonus_seconds(score: f64) -> i64 {
    if !score.is_finite() || score <= 0.0 {
        return 0;
    }
    if score >= 63.0 {
        return 1800;
    }
    (300.0 * (1.0 + score).log2()).round() as i64
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn matches_php_bonus_seconds() {
        let cases: Vec<(f64, i64)> = serde_json::from_str(include_str!(
            "../../../api/fixtures/recommendations/bonus-seconds.json"
        ))
        .unwrap();
        for (score, seconds) in cases {
            assert_eq!(bonus_seconds(score), seconds, "score {score}");
        }
        for score in [f64::NAN, f64::INFINITY, f64::NEG_INFINITY] {
            assert_eq!(bonus_seconds(score), 0);
        }
    }
}
