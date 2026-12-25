//! Claude: offline operator report only. Keep keys in sync with ap-masto-request.php.
//! The PHP counters cannot measure requests served entirely by Axum.
use anyhow::Result;
use chrono::{Duration, Utc};
use redis::AsyncCommands;
use std::collections::HashMap;

#[derive(Default)]
struct Stats {
    n: u64,
    ms: u64,
    max: u64,
    slow: u64,
    cut: u64,
    unknown: u64,
    limited: u64,
}

// Preserve Redis traversal order for ties, like PHP's stable uasort.
#[derive(Default)]
struct Report {
    routes: Vec<(String, Stats)>,
    index: HashMap<String, usize>,
}

impl Report {
    fn add(&mut self, field: &str, value: &str) {
        let Some((route, key)) = field.rsplit_once('|') else {
            return;
        };
        let Ok(v) = value.parse::<u64>() else { return };
        if !matches!(
            key,
            "n" | "ms" | "max" | "slow" | "cut" | "unknown" | "limited"
        ) {
            return;
        }
        let i = *self.index.entry(route.to_owned()).or_insert_with(|| {
            self.routes.push((route.to_owned(), Stats::default()));
            self.routes.len() - 1
        });
        let s = &mut self.routes[i].1;
        let slot = match key {
            "n" => &mut s.n,
            "ms" => &mut s.ms,
            "max" => {
                s.max = s.max.max(v);
                return;
            }
            "slow" => &mut s.slow,
            "cut" => &mut s.cut,
            "unknown" => &mut s.unknown,
            "limited" => &mut s.limited,
            _ => unreachable!(),
        };
        *slot = slot.saturating_add(v);
    }

    fn section(&self, title: &str, top: usize, rank: impl Fn(&Stats) -> (u64, u64)) {
        println!("{title}");
        let mut rows: Vec<_> = self.routes.iter().filter(|(_, s)| rank(s).0 > 0).collect();
        if rows.is_empty() {
            println!("  (none)\n");
            return;
        }
        rows.sort_by_key(|(_, s)| std::cmp::Reverse(rank(s)));
        println!(
            "  {:58} {:>7} {:>7} {:>8} {:>6} {:>5} {:>7} {:>7}",
            "route", "n", "avg ms", "max ms", "slow", "cut", "unknown", "limited"
        );
        for (route, s) in rows.into_iter().take(top) {
            println!(
                "  {:58.58} {:7} {:7} {:8} {:6} {:5} {:7} {:7}",
                route,
                s.n,
                s.ms.checked_div(s.n).unwrap_or(0),
                s.max,
                s.slow,
                s.cut,
                s.unknown,
                s.limited
            );
        }
        println!();
    }
}

pub(crate) async fn run(url: &str, days: u32, top: usize) -> Result<()> {
    let days = days.clamp(1, 15);
    let top = top.clamp(1, 100);
    let mut redis = crate::redis_util::connect(url).await?;
    let mut report = Report::default();
    let now = Utc::now();
    for i in 0..days {
        let date = now - Duration::days(i.into());
        let fields: Vec<(String, String)> = redis
            .hgetall(format!("vaak:masto:routes:v1:{}", date.format("%Y%m%d")))
            .await?;
        for (field, value) in fields {
            report.add(&field, &value);
        }
    }
    if report.routes.is_empty() {
        println!("No Mastodon API counters for the last {days} day(s).");
        return Ok(());
    }
    let recent: Vec<String> = redis
        .lrange("vaak:masto:slow:v1", 0, (top * 2 - 1) as isize)
        .await?;
    let total: u128 = report.routes.iter().map(|(_, s)| u128::from(s.n)).sum();
    let over = report.routes.iter().filter(|(_, s)| s.max >= 10000).count();
    println!("Mastodon API, last {days} day(s): {total} requests on {} routes; {over} route(s) had a request of 10 s or more.\n",report.routes.len());
    report.section("Slow routes (most slow requests first)", top, |s| {
        (s.slow, s.max)
    });
    report.section("Routes where the deadline cut a remote fetch", top, |s| {
        (s.cut, 0)
    });
    report.section(
        "Routes VAAK does not answer (catch-all [] or 404)",
        top,
        |s| (s.unknown, 0),
    );
    report.section("Routes over a rate limit", top, |s| (s.limited, 0));
    println!("\nNewest slow requests (query key names and VAAK stage headers)");
    if recent.is_empty() {
        println!("  (none)");
    }
    for line in recent {
        println!("  {line}");
    }
    Ok(())
}

#[test]
fn merge_days() {
    let mut r = Report::default();
    for (key, value) in [
        ("n", "2"),
        ("n", "3"),
        ("max", "11000"),
        ("max", "300"),
        ("ms", "12000"),
        ("cut", "1"),
        ("limited", "2"),
        ("unknown", "1"),
        ("slow", "3"),
    ] {
        r.add(&format!("GET | home|{key}"), value);
    }
    r.add("broken", "1");
    r.add("other|bogus", "1");
    assert_eq!(r.routes.len(), 1);
    let (name, s) = &r.routes[0];
    assert_eq!(name, "GET | home");
    assert_eq!(
        (s.n, s.max, s.ms, s.cut, s.limited, s.unknown, s.slow),
        (5, 11000, 12000, 1, 2, 1, 3)
    );
}
