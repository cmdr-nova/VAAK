//! Claude handoff, 2026-12-25. Keep this experiment in the background Home
//! rebuild. Never recompute the budget on mobile reads or on each cursor.
//! See docs/12.25-adaptive-discovery.md for shadow sampling and rollback.
use super::{share_from_env, target, DEFAULT_WINDOW_SECS};
use serde_json::Value;

#[derive(Debug)]
struct Trial {
    mode: &'static str,
    activity: usize,
    base: usize,
    existing: usize,
    share: f64,
    proposed: usize,
}

pub(crate) struct Plan {
    pub(crate) want: usize,
    fixed: usize,
    trial: Option<Trial>,
}

// Interpolate between experimental anchors to avoid sudden jumps as rows age out.
fn fraction(n: usize) -> f64 {
    match n {
        0..=10 => 0.45 - n as f64 * 0.01,
        11..=40 => 0.35 - (n - 10) as f64 / 300.0,
        41..=99 => 0.25 - (n - 40) as f64 / 480.0,
        _ => 0.125,
    }
}

impl Plan {
    pub(crate) fn load(owner: i64, rows: &[Value], now: i64) -> Self {
        let share = std::env::var("VAAK_HOME_DISCOVERY_SHARE").ok();
        let mode = std::env::var("VAAK_HOME_DISCOVERY_MODE").unwrap_or_default();
        let selected = std::env::var("VAAK_HOME_DISCOVERY_OWNER_ID")
            .ok()
            .and_then(|s| s.trim().parse::<i64>().ok());
        Self::build(owner, rows, now, share.as_deref(), mode.trim(), selected)
    }

    fn build(
        owner: i64,
        rows: &[Value],
        now: i64,
        raw: Option<&str>,
        mode: &str,
        selected: Option<i64>,
    ) -> Self {
        let baseline = share_from_env(raw);
        let fixed = target(rows.len(), baseline);
        let mut plan = Self {
            want: fixed,
            fixed,
            trial: None,
        };
        if baseline == 0.0 || owner <= 0 || selected != Some(owner) {
            return plan;
        }
        let mode = match mode {
            "shadow" => "shadow",
            "adaptive" => "adaptive",
            _ => return plan,
        };
        // Use deduplicated placement times, including ranking adjustments.
        // The federated floor can support a cold head but must never make a
        // quiet graph look busy. Existing taste picks spend the budget first.
        let cutoff = now.saturating_sub(DEFAULT_WINDOW_SECS);
        let (mut activity, mut base, mut existing) = (0, 0, 0);
        for row in rows {
            if !row
                .get("sort")
                .and_then(Value::as_i64)
                .is_some_and(|t| t >= cutoff)
            {
                continue;
            }
            match row.get("s").and_then(Value::as_str) {
                Some("recommendation") => existing += 1,
                Some("fediverse" | "bluesky" | "nostr") => {
                    activity += 1;
                    base += 1;
                }
                Some("federated" | "local" | "boost") => base += 1,
                _ => {}
            }
        }
        let ceiling = if raw.is_some_and(|s| !s.trim().is_empty()) {
            baseline
        } else {
            1.0
        };
        let share = fraction(activity).min(ceiling);
        let proposed = target(base, share).saturating_sub(existing);
        if mode == "adaptive" {
            plan.want = proposed;
        }
        plan.trial = Some(Trial {
            mode,
            activity,
            base,
            existing,
            share,
            proposed,
        });
        plan
    }

    pub(crate) fn report(&self, rows: &[Value]) -> String {
        let Some(t) = &self.trial else {
            return String::new();
        };
        let head = &rows[..rows.len().min(40)];
        let count = |source: &str| {
            head.iter()
                .filter(|row| row.get("s").and_then(Value::as_str) == Some(source))
                .count()
        };
        format!(" discovery_mode={} activity24={} base24={} existing24={} target_pct={:.2} fixed_want={} adaptive_want={} head_recs={} head_floor={} head_n={}",
            t.mode, t.activity, t.base, t.existing, t.share * 100.0, self.fixed, t.proposed,
            count("recommendation"), count("federated"), head.len())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    fn rows(source: &str, n: usize) -> Vec<Value> {
        vec![json!({"s":source,"sort":100000}); n]
    }

    #[test]
    fn replay() {
        for (activity, floor, picks, expected) in [
            (0, 40, 0, 33),
            (10, 30, 3, 19),
            (40, 0, 4, 10),
            (100, 0, 0, 15),
            (1000, 0, 0, 143),
        ] {
            let mut head = rows("fediverse", activity);
            head.extend(rows("federated", floor));
            head.extend(rows("recommendation", picks));
            let shadow = Plan::build(7, &head, 100000, None, "shadow", Some(7));
            let live = Plan::build(7, &head, 100000, None, "adaptive", Some(7));
            println!("{}", shadow.report(&head));
            assert_eq!(shadow.want, target(head.len(), super::super::DEFAULT_SHARE));
            assert_eq!(shadow.trial.unwrap().proposed, live.want);
            assert_eq!(live.want, expected);
        }
    }

    #[test]
    fn fixed_unless_explicitly_selected() {
        let head = rows("bluesky", 100);
        for (mode, selected) in [
            ("", Some(7)),
            ("adaptive", None),
            ("adaptive", Some(8)),
            ("typo", Some(7)),
        ] {
            let plan = Plan::build(7, &head, 100000, None, mode, selected);
            assert_eq!(plan.want, 50);
            assert!(plan.report(&head).is_empty());
        }
        for (raw, want) in [("0", 0), ("-1", 0), ("0.05", 6)] {
            assert_eq!(
                Plan::build(7, &head, 100000, Some(raw), "adaptive", Some(7)).want,
                want
            );
        }
    }

    #[test]
    fn placement_window_and_sources() {
        let mut head = rows("bluesky", 5);
        head.extend(rows("nostr", 4));
        head.extend(rows("local", 2));
        head.extend(rows("federated", 50));
        head.extend([
            json!({"s":"fediverse","sort":13600}),
            json!({"s":"fediverse","sort":13599}),
            json!({"s":"recommendation","sort":1}),
            json!({"s":"bluesky"}),
        ]);
        let t = Plan::build(7, &head, 100000, None, "adaptive", Some(7))
            .trial
            .unwrap();
        assert_eq!((t.activity, t.base, t.existing), (10, 62, 0));
        let report = Plan::build(7, &head, 100000, None, "shadow", Some(7)).report(&head);
        assert!(report.contains("head_recs=0 head_floor=29 head_n=40"));
    }

    #[test]
    fn bounded_and_no_double_fill() {
        let mut head = Vec::new();
        for n in [0, 1, 4000] {
            head.extend(rows("fediverse", n));
            head.extend(rows("recommendation", n));
            assert_eq!(
                Plan::build(7, &head, 100000, None, "adaptive", Some(7)).want,
                0
            );
        }
        assert_eq!(
            Plan::build(7, &rows("bluesky", 4000), 100000, None, "adaptive", Some(7)).want,
            400
        );
        for n in 1..=1000 {
            assert!(fraction(n) <= fraction(n - 1));
            assert!((0.125..=0.45).contains(&fraction(n)));
        }
    }
}
