//! "On this day": the signed-in account's own posts from today's date in
//! earlier years.
//!
//! PHP calls `/internal/onthisday/render` (admin-read token) with the owner,
//! the browser's UTC offset and a mode: `card` for the right-rail card (a few
//! memories, empty when there are none) or `page` for You > On this day.
//! Direct messages and blog teasers are left out; everything else the owner
//! posted counts, since only the owner sees this.
use anyhow::{bail, Result};
use axum::{body::Bytes, http::{HeaderMap, StatusCode}, response::{IntoResponse, Response}};
use chrono::{Datelike, Duration, NaiveDate, NaiveDateTime, Utc};
use serde::Deserialize;
use serde_json::json;
use std::collections::HashMap;
use std::sync::{LazyLock, Mutex};
use std::time::Instant;

use crate::blog::esc;

#[derive(Deserialize, Clone, Copy, PartialEq, Eq, Debug)]
#[serde(rename_all = "lowercase")]
enum Mode { Card, Page }

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Request {
    protocol_version: u8,
    owner_id: i64,
    /// JavaScript `getTimezoneOffset()`: minutes to add to local time for UTC.
    #[serde(default)]
    tz_offset_min: i32,
    mode: Mode,
}

pub(crate) async fn render_route(cfg: &crate::config::Config, headers: HeaderMap, bytes: Bytes) -> Response {
    if !crate::admin_read::token_ok(&headers) {
        return StatusCode::UNAUTHORIZED.into_response();
    }
    let Ok(req) = serde_json::from_slice::<Request>(&bytes) else {
        return StatusCode::BAD_REQUEST.into_response();
    };
    if req.protocol_version != 1 || req.owner_id < 1 || req.tz_offset_min.abs() > 14 * 60 {
        return StatusCode::BAD_REQUEST.into_response();
    }
    let today = local_today(Utc::now().naive_utc(), req.tz_offset_min);
    match memories(cfg, req.owner_id, today, req.tz_offset_min).await {
        Ok(rows) => {
            let html = match req.mode {
                Mode::Card => paint_card(&rows, today),
                Mode::Page => paint_page(&rows, today),
            };
            (StatusCode::OK, axum::Json(json!({"protocol_version": 1, "html": html, "count": rows.len()}))).into_response()
        }
        Err(e) => {
            tracing::info!(error = %e, "on this day render failed");
            (StatusCode::UNPROCESSABLE_ENTITY, axum::Json(json!({"fallback": true}))).into_response()
        }
    }
}

#[derive(Clone, Debug)]
pub(crate) struct Memory {
    id: String,
    year: i32,
    text: String,
    public: bool,
    reply: bool,
}

pub(crate) fn local_today(now_utc: NaiveDateTime, tz_offset_min: i32) -> NaiveDate {
    (now_utc - Duration::minutes(tz_offset_min as i64)).date()
}

/// The same month/day in earlier years (Feb 29 falls back to Feb 28).
fn same_day(today: NaiveDate, year: i32) -> Option<NaiveDate> {
    NaiveDate::from_ymd_opt(year, today.month(), today.day()).or_else(|| NaiveDate::from_ymd_opt(year, today.month(), today.day().saturating_sub(1)))
}

/// UTC text bounds of each earlier year's local day, as `outbox_notes.published`
/// sorts ("YYYY-MM-DDTHH:MM:SS").
pub(crate) fn day_bounds(today: NaiveDate, tz_offset_min: i32, first_year: i32) -> (Vec<String>, Vec<String>) {
    let (mut lo, mut hi) = (Vec::new(), Vec::new());
    for y in first_year..today.year() {
        let Some(d) = same_day(today, y) else { continue };
        let Some(start) = d.and_hms_opt(0, 0, 0) else { continue };
        let start = start + Duration::minutes(tz_offset_min as i64);
        lo.push(start.format("%Y-%m-%dT%H:%M:%S").to_string());
        hi.push((start + Duration::days(1)).format("%Y-%m-%dT%H:%M:%S").to_string());
    }
    (lo, hi)
}

type Cached = (Instant, Vec<Memory>);
type CacheKey = (i64, NaiveDate, i32);
static CACHE: LazyLock<Mutex<HashMap<CacheKey, Cached>>> = LazyLock::new(|| Mutex::new(HashMap::new()));

async fn memories(cfg: &crate::config::Config, owner: i64, today: NaiveDate, tz: i32) -> Result<Vec<Memory>> {
    let key = (owner, today, tz);
    if let Some((at, rows)) = CACHE.lock().ok().and_then(|c| c.get(&key).cloned()) {
        if at.elapsed().as_secs() < 1800 {
            return Ok(rows);
        }
    }
    let db = crate::db::connect(&cfg.database_url).await?;
    let Some(user) = db.query_opt("SELECT rtrim(actor_id,'/') FROM ap_users WHERE id=$1 AND disabled_at IS NULL", &[&owner]).await? else {
        bail!("on this day owner");
    };
    let actor: String = user.get(0);
    if !actor.starts_with("https://") {
        bail!("on this day actor");
    }
    let (lo, hi) = day_bounds(today, tz, 2010);
    let rows = db
        .query(
            "SELECT o.id, o.published, o.content, COALESCE(o.in_reply_to,''), COALESCE(o.visibility,'public')
               FROM outbox_notes o
               JOIN unnest($3::text[], $4::text[]) AS r(lo, hi) ON o.published >= r.lo AND o.published < r.hi
              WHERE (o.id LIKE $1 OR o.id LIKE $2)
                AND COALESCE(o.kind,'compose') <> 'blog'
                AND COALESCE(o.visibility,'public') <> 'direct'
              ORDER BY o.published DESC
              LIMIT 60",
            &[&format!("{actor}/notes/%"), &format!("{actor}/statuses/%"), &lo, &hi],
        )
        .await?;
    let out: Vec<Memory> = rows
        .iter()
        .filter_map(|r| {
            let published: String = r.get(1);
            let year = crate::wrapped::local_time(&published, tz)?.year();
            let content: String = r.get(2);
            let vis: String = r.get(4);
            Some(Memory {
                id: r.get::<_, String>(0).trim_end_matches('/').to_string(),
                year,
                text: plain(&content),
                public: vis == "public",
                reply: !r.get::<_, String>(3).is_empty(),
            })
        })
        .collect();
    if let Ok(mut c) = CACHE.lock() {
        c.retain(|_, (at, _)| at.elapsed().as_secs() < 1800);
        c.insert(key, (Instant::now(), out.clone()));
    }
    Ok(out)
}

fn plain(html: &str) -> String {
    crate::html_entities::decode(&crate::hashtags::strip_tags(html)).split_whitespace().collect::<Vec<_>>().join(" ")
}

fn excerpt(text: &str, max: usize) -> String {
    if text.chars().count() <= max {
        return text.to_string();
    }
    format!("{}…", text.chars().take(max).collect::<String>().trim_end())
}

pub(crate) fn years_ago(year: i32, today: NaiveDate) -> String {
    match today.year() - year {
        1 => "1 year ago".to_string(),
        n => format!("{n} years ago"),
    }
}

fn item(m: &Memory, today: NaiveDate, max: usize, show_when: bool) -> String {
    let href = crate::library::actions::in_app_status_href(&m.id, "onthisday");
    let text = if m.text.is_empty() { "(media post)".to_string() } else { excerpt(&m.text, max) };
    let when = match (show_when, m.reply) {
        (true, true) => format!("{} · reply", years_ago(m.year, today)),
        (true, false) => years_ago(m.year, today),
        (false, true) => "Reply".to_string(),
        (false, false) => String::new(),
    };
    let when = if when.is_empty() { String::new() } else { format!(r#"<span class="otd-when">{}</span>"#, esc(&when)) };
    let mut h = format!(r#"<li class="otd-item"><a class="otd-link" href="{}">{when}<span class="otd-text">{}</span></a>"#, esc(&href), esc(&text));
    if m.public {
        let share = format!("On this day, {}:\n{}", years_ago(m.year, today), m.id);
        h.push_str(&format!(r#"<button type="button" class="otd-share" data-vaak-compose-text="{}" title="Share this memory">Share</button>"#, esc(&share)));
    }
    h.push_str("</li>");
    h
}

fn date_label(today: NaiveDate) -> String {
    today.format("%B %-d").to_string()
}

pub(crate) fn paint_card(rows: &[Memory], today: NaiveDate) -> String {
    if rows.is_empty() {
        return String::new();
    }
    let mut h = format!(r#"<div class="side-card otd-card" data-otd-day="{}"><h3>On this day</h3><ul class="otd-list">"#, today.format("%Y-%m-%d"));
    for m in rows.iter().take(3) {
        h.push_str(&item(m, today, 110, true));
    }
    h.push_str("</ul>");
    if rows.len() > 3 {
        h.push_str(&format!(r#"<a class="otd-more" href="/vaak/?view=on_this_day">See all {} from {}</a>"#, rows.len(), esc(&date_label(today))));
    }
    h.push_str(r#"<button type="button" class="otd-hide" data-otd-hide>Hide for today</button></div>"#);
    h
}

pub(crate) fn paint_page(rows: &[Memory], today: NaiveDate) -> String {
    let mut h = format!(
        r#"<section class="otd-page"><header class="wrapped-hero"><p class="wrapped-kicker">On this day</p><h1>{}</h1><p class="meta">Your posts from this date in earlier years. Only you see this.</p></header>"#,
        esc(&date_label(today))
    );
    if rows.is_empty() {
        h.push_str(r#"<div class="empty">No posts from this date in earlier years. Check back tomorrow!</div></section>"#);
        return h;
    }
    let mut year = 0;
    for m in rows {
        if m.year != year {
            if year != 0 {
                h.push_str("</ul></div>");
            }
            year = m.year;
            h.push_str(&format!(r#"<div class="side-card otd-year"><h3>{} · {}</h3><ul class="otd-list">"#, m.year, esc(&years_ago(m.year, today))));
        }
        h.push_str(&item(m, today, 400, false));
    }
    h.push_str("</ul></div></section>");
    h
}

#[cfg(test)]
mod tests {
    use super::*;

    fn d(y: i32, m: u32, day: u32) -> NaiveDate { NaiveDate::from_ymd_opt(y, m, day).unwrap() }

    #[test]
    fn today_follows_the_browser_offset() {
        let now = d(2026, 12, 22).and_hms_opt(3, 0, 0).unwrap();
        assert_eq!(local_today(now, 300), d(2026, 12, 21));
        assert_eq!(local_today(now, -600), d(2026, 12, 22));
    }

    #[test]
    fn bounds_cover_each_earlier_local_day() {
        let (lo, hi) = day_bounds(d(2026, 12, 21), 300, 2024);
        assert_eq!(lo, vec!["2024-12-21T05:00:00", "2025-12-21T05:00:00"]);
        assert_eq!(hi, vec!["2024-12-22T05:00:00", "2025-12-22T05:00:00"]);
    }

    #[test]
    fn leap_day_falls_back() {
        let (lo, _) = day_bounds(d(2028, 2, 29), 0, 2027);
        assert_eq!(lo, vec!["2027-02-28T00:00:00"]);
    }

    #[test]
    fn card_is_empty_without_memories_and_escapes_text() {
        assert_eq!(paint_card(&[], d(2026, 1, 1)), "");
        let m = Memory { id: "https://mkultra.monster/users/a/notes/x".into(), year: 2023, text: "<img src=x>".into(), public: true, reply: false };
        let h = paint_card(&[m], d(2026, 1, 1));
        assert!(h.contains("3 years ago"));
        assert!(h.contains("&lt;img src=x&gt;"));
        assert!(h.contains("/vaak/@a/x"));
        assert!(h.contains("data-vaak-compose-text"));
    }

    #[test]
    fn private_memories_have_no_share_button() {
        let m = Memory { id: "https://mkultra.monster/users/a/notes/y".into(), year: 2025, text: "secret".into(), public: false, reply: true };
        let h = paint_page(&[m], d(2026, 1, 1));
        assert!(h.contains("2025 · 1 year ago"));
        assert!(h.contains("Reply"));
        assert!(!h.contains("data-vaak-compose-text"));
    }
}
