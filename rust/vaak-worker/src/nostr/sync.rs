//! `vaak-worker nostr-sync`: refresh linked users' follow lists, their
//! follows' profiles and write relays, and the follows' recent notes.
//!
//! Read-only on Nostr: this never publishes an event. One run is bounded by
//! a deadline (`--budget-secs`), a relay cap and per-relay timeouts, and the
//! systemd timer (deploy/vaak-nostr-sync.timer) runs it as a oneshot so two
//! runs never overlap.
//!
//! Per run:
//!  1. Links due (`next_sync_at`): newest kind 3 / 0 / 10000 / 10002 of the
//!     linked key from the index relays and the key's own write relays. A
//!     kind 3 replaces that user's `nostr_follows`, and a kind 10000 (mute
//!     list) their Nostr mutes, only if newer than the one stored.
//!     Rechecked every 10 minutes.
//!  2. Followed keys, and authors of notes they reposted, without fresh
//!     metadata (daily): kind 0 and kind 10002.
//!  3. Notes: kind 1 and reposts (kind 6) from each followed key's write
//!     relays (NIP-65 outbox), since that key's last good sync (at most 48 h
//!     back), plus the notes those reposts point at. Every event's id and
//!     signature are checked before it is stored.
//!  4. Quoted notes (`quote`): notes recent quotes point at that VAAK has
//!     no copy of, asked for by id so the quote paints as a card instead of
//!     a "Quoted note" link.
//!  5. Notifications (`notif`): events tagging each linked key, staged and
//!     handed to PHP's `ap_mention_store`.
//!  6. Backup (`archive`): linked keys' own events, kept with no retention
//!     for the backup relay.
//!  7. Clean-up: notes older than the retention window, notes and profiles
//!     nobody follows any more, follows of removed links. Notes a VAAK user
//!     boosted, quoted, bookmarked or liked stay (and their authors' profiles),
//!     as do notes a stored repost points at.

use std::collections::{BTreeMap, HashMap, HashSet};
use std::time::Duration;

use anyhow::{Context, Result};
use futures_util::StreamExt;
use serde_json::Value;
use tokio::time::Instant;
use tokio_postgres::Client;

use super::event::{self, Event};
use super::relay::{self, Query};
use super::relay_book;
use crate::config::Config;

/// Under the notification overlap (notif::OVERLAP_SECS, 15 min), so a
/// mention from someone just followed in another client is still in the
/// rescan window once their follow is known here.
const LINK_REFRESH_SECS: i64 = 600;
const META_REFRESH_SECS: i64 = 86_400;
const NOTES_MAX_BACK_SECS: i64 = 48 * 3600;
/// Overlap with the previous sync so a late relay write is not missed.
const NOTES_OVERLAP_SECS: i64 = 900;
const FUTURE_SLACK_SECS: i64 = 900;
const AUTHORS_PER_QUERY: usize = 200;
const LINKS_PER_RUN: i64 = 20;
const META_AUTHORS_PER_RUN: i64 = 1500;
const RELAY_TIMEOUT: Duration = Duration::from_secs(25);

const DEFAULT_INDEX_RELAYS: &str = "wss://purplepag.es,wss://relay.damus.io,wss://relay.primal.net,wss://nos.lol";
const DEFAULT_FALLBACK_RELAYS: &str = "wss://relay.damus.io,wss://relay.primal.net,wss://nos.lol";

#[derive(Debug, Clone)]
pub struct Settings {
    /// Relays that keep kind 0 / 3 / 10002 for most keys.
    pub index_relays: Vec<String>,
    /// Where notes are read for keys with no usable kind 10002.
    pub fallback_relays: Vec<String>,
    pub retention_days: i64,
    pub max_relays: usize,
    pub concurrency: usize,
    pub budget: Duration,
    /// Relays an admin removed (`nostr_relays.removed_at`); never contacted.
    pub skip: HashSet<String>,
}

fn relay_list_env(name: &str, default: &str) -> Vec<String> {
    let raw = std::env::var(name).unwrap_or_else(|_| default.to_string());
    let mut out: Vec<String> = Vec::new();
    for url in raw.split(',').filter_map(relay::normalize_relay_url) {
        if !out.contains(&url) {
            out.push(url);
        }
    }
    out
}

impl Settings {
    pub fn from_env(budget_secs: u64) -> Self {
        let num = |name: &str, default: i64, lo: i64, hi: i64| {
            std::env::var(name).ok().and_then(|v| v.trim().parse::<i64>().ok()).unwrap_or(default).clamp(lo, hi)
        };
        Self {
            index_relays: relay_list_env("VAAK_NOSTR_INDEX_RELAYS", DEFAULT_INDEX_RELAYS),
            fallback_relays: relay_list_env("VAAK_NOSTR_FALLBACK_RELAYS", DEFAULT_FALLBACK_RELAYS),
            retention_days: num("VAAK_NOSTR_RETENTION_DAYS", 30, 1, 90),
            max_relays: num("VAAK_NOSTR_MAX_RELAYS", 24, 1, 60) as usize,
            concurrency: num("VAAK_NOSTR_RELAY_CONCURRENCY", 6, 1, 16) as usize,
            budget: Duration::from_secs(budget_secs.clamp(10, 600)),
            skip: HashSet::new(),
        }
    }
}

pub fn disabled_by_env() -> bool {
    std::env::var("VAAK_NOSTR").map(|v| v.trim() == "0").unwrap_or(false)
}

pub async fn tables_ready(db: &Client) -> bool {
    db.query_one("SELECT to_regclass('nostr_links') IS NOT NULL AND to_regclass('nostr_events') IS NOT NULL", &[])
        .await
        .map(|r| r.get::<_, bool>(0))
        .unwrap_or(false)
}

/// Which relays to ask for whose notes. Each author goes to at most
/// `per_author` of their own write relays, preferring relays many authors
/// share, so a few hundred follows collapse onto a few dozen connections.
/// Relays past `max_relays` (least shared first) are dropped and their
/// authors fall back to `fallback`.
pub fn plan_relays(
    authors: &[(String, Vec<String>)],
    fallback: &[String],
    max_relays: usize,
    per_author: usize,
) -> BTreeMap<String, Vec<String>> {
    let mut popularity: HashMap<&str, usize> = HashMap::new();
    for (_, relays) in authors {
        for r in relays {
            *popularity.entry(r.as_str()).or_default() += 1;
        }
    }
    let mut ranked: Vec<(&str, usize)> = popularity.iter().map(|(k, v)| (*k, *v)).collect();
    ranked.sort_by(|a, b| b.1.cmp(&a.1).then(a.0.cmp(b.0)));
    let fallback_n = fallback.len().min(max_relays);
    let room = max_relays.saturating_sub(fallback_n);
    let mut allowed: HashSet<&str> = ranked.iter().take(room).map(|(r, _)| *r).collect();
    allowed.extend(fallback.iter().take(fallback_n).map(String::as_str));
    let mut plan: BTreeMap<String, Vec<String>> = BTreeMap::new();
    for (author, relays) in authors {
        let mut picks: Vec<&str> = relays.iter().map(String::as_str).filter(|r| allowed.contains(r)).collect();
        picks.sort_by(|a, b| popularity[b].cmp(&popularity[a]).then(a.cmp(b)));
        picks.truncate(per_author);
        if picks.is_empty() {
            picks = fallback.iter().take(fallback_n.min(2)).map(String::as_str).collect();
        }
        for r in picks {
            plan.entry(r.to_string()).or_default().push(author.clone());
        }
    }
    plan
}

/// Run `queries` against several relays at once, `s.concurrency` at a
/// time, skipping removed relays and recording each relay's outcome.
/// Returns (relay, result) pairs; a failed relay is an Err.
pub(super) async fn fan_out(
    db: &Client,
    s: &Settings,
    jobs: Vec<(String, Vec<Query>)>,
    run_deadline: Instant,
) -> Vec<(String, Result<relay::FetchResult>)> {
    let jobs: Vec<(String, Vec<Query>)> = jobs.into_iter().filter(|(url, _)| !s.skip.contains(url)).collect();
    let results: Vec<(String, Result<relay::FetchResult>)> = futures_util::stream::iter(jobs.into_iter().map(|(url, queries)| async move {
        let deadline = (Instant::now() + RELAY_TIMEOUT).min(run_deadline);
        let res = relay::fetch(&url, &queries, deadline).await;
        match &res {
            Err(e) => tracing::warn!(relay = %url, "nostr relay failed: {e:#}"),
            Ok(r) if r.completed == 0 => tracing::warn!(
                relay = %url,
                events = r.events.len(),
                "nostr relay never finished a query: {}",
                r.notices.join(" | ")
            ),
            Ok(_) => {}
        }
        (url, res)
    }))
    .buffer_unordered(s.concurrency.max(1))
    .collect()
    .await;
    let outcomes: Vec<relay_book::Outcome> = results.iter().map(|(url, res)| relay_book::outcome(url, res)).collect();
    relay_book::record(db, &outcomes, chrono::Utc::now().timestamp()).await;
    results
}

/// Verified events only; one copy per id.
pub(super) fn verified(events: impl IntoIterator<Item = Event>, now: i64, rejected: &mut usize) -> Vec<Event> {
    let mut seen = HashSet::new();
    let mut out = Vec::new();
    for ev in events {
        if !seen.insert(ev.id.clone()) {
            continue;
        }
        if ev.created_at > now + FUTURE_SLACK_SECS || ev.verify().is_err() {
            *rejected += 1;
            continue;
        }
        out.push(ev);
    }
    out
}

fn chunk_queries(authors: &[String], kinds: &[i64], since: Option<i64>, per_author_limit: i64) -> Vec<Query> {
    authors
        .chunks(AUTHORS_PER_QUERY)
        .map(|chunk| {
            let limit = (chunk.len() as i64 * per_author_limit).clamp(50, 1000);
            Query::new(chunk.to_vec(), kinds.to_vec(), since, limit)
        })
        .collect()
}

pub(super) async fn upsert_meta(db: &Client, pubkey: &str, profile: Option<&Event>, relays: Option<&Event>, fetched_at: i64) -> Result<()> {
    db.execute(
        "INSERT INTO nostr_profiles (pubkey, meta_fetched_at) VALUES ($1, $2)
         ON CONFLICT (pubkey) DO UPDATE SET meta_fetched_at = EXCLUDED.meta_fetched_at",
        &[&pubkey, &fetched_at],
    )
    .await
    .context("nostr profile touch")?;
    if let Some(ev) = profile {
        let p = event::parse_profile(&ev.content);
        db.execute(
            "UPDATE nostr_profiles SET name = $2, display_name = $3, picture = $4, nip05 = $5, profile_at = $6
             WHERE pubkey = $1 AND profile_at < $6",
            &[&pubkey, &p.name, &p.display_name, &p.picture, &p.nip05, &ev.created_at],
        )
        .await
        .context("nostr profile update")?;
        // Best effort: a zap address problem never stops profile sync.
        if let Err(e) = super::zap::store_addr(db, pubkey, &p.zap_url, ev.created_at).await {
            tracing::debug!(pubkey, error = %format!("{e:#}"), "nostr zap address not stored");
        }
    }
    if let Some(ev) = relays {
        let list = serde_json::to_value(ev.write_relays()).unwrap_or(Value::Array(Vec::new()));
        db.execute(
            "UPDATE nostr_profiles SET write_relays = $2, relays_at = $3 WHERE pubkey = $1 AND relays_at < $3",
            &[&pubkey, &list, &ev.created_at],
        )
        .await
        .context("nostr relays update")?;
    }
    Ok(())
}

struct LinkRow {
    owner: i64,
    pubkey: String,
    follow_list_at: i64,
    failures: i32,
}

async fn sync_links(db: &mut Client, s: &Settings, now: i64, deadline: Instant, log: &mut Vec<String>) -> Result<()> {
    let rows = db
        .query(
            "SELECT l.owner_user_id, l.pubkey, l.follow_list_at, l.failures
             FROM nostr_links l JOIN ap_users u ON u.id = l.owner_user_id
             WHERE l.next_sync_at <= $1 AND u.disabled_at IS NULL
             ORDER BY l.next_sync_at, l.owner_user_id LIMIT $2",
            &[&now, &LINKS_PER_RUN],
        )
        .await
        .context("nostr due links")?;
    let links: Vec<LinkRow> = rows
        .iter()
        .map(|r| LinkRow { owner: r.get(0), pubkey: r.get(1), follow_list_at: r.get(2), failures: r.get(3) })
        .filter(|l| event::is_hex64(&l.pubkey))
        .collect();
    if links.is_empty() {
        return Ok(());
    }
    let keys: Vec<String> = links.iter().map(|l| l.pubkey.clone()).collect::<HashSet<_>>().into_iter().collect();
    let mut relays = s.index_relays.clone();
    let known = db
        .query("SELECT write_relays FROM nostr_profiles WHERE pubkey = ANY($1)", &[&keys])
        .await
        .context("nostr link relays")?;
    for row in known {
        let list: Value = row.get(0);
        for r in list.as_array().into_iter().flatten().filter_map(Value::as_str).filter_map(relay::normalize_relay_url) {
            if !relays.contains(&r) && !s.skip.contains(&r) {
                relays.push(r);
            }
        }
    }
    relays.truncate(8);
    let queries = vec![Query::new(keys.clone(), vec![0, 3, 10000, 10002], None, (keys.len() as i64 * 8).max(20))];
    let mutes_ready = moderation_ready(db).await;
    let asked = relays.len();
    let jobs = relays.into_iter().map(|r| (r, queries.clone())).collect();
    let mut all = Vec::new();
    let mut answered = 0usize;
    for (_, res) in fan_out(db, s, jobs, deadline).await {
        if let Ok(res) = res {
            answered += usize::from(res.completed > 0);
            all.extend(res.events);
        }
    }
    let mut rejected = 0usize;
    let newest = relay::newest_by_author_kind(verified(all, now, &mut rejected));
    for link in &links {
        upsert_meta(
            db,
            &link.pubkey,
            newest.get(&(link.pubkey.clone(), 0)),
            newest.get(&(link.pubkey.clone(), 10002)),
            now,
        )
        .await?;
        let mut error = String::new();
        let mut follows: Option<(Vec<String>, i64)> = None;
        match newest.get(&(link.pubkey.clone(), 3)) {
            Some(k3) if k3.created_at >= link.follow_list_at => follows = Some((k3.follow_list(), k3.created_at)),
            Some(_) => {}
            None if answered == 0 => error = "no relay answered".into(),
            None if link.follow_list_at == 0 => error = "no follow list found on public relays yet".into(),
            None => {}
        }
        let tx = db.transaction().await?;
        if let Some((list, at)) = &follows {
            tx.execute("DELETE FROM nostr_follows WHERE owner_user_id = $1", &[&link.owner]).await?;
            tx.execute(
                "INSERT INTO nostr_follows (owner_user_id, pubkey) SELECT $1, unnest($2::text[]) ON CONFLICT DO NOTHING",
                &[&link.owner, list],
            )
            .await?;
            tx.execute(
                "UPDATE nostr_links SET follow_count = $2, follow_list_at = $3 WHERE owner_user_id = $1",
                &[&link.owner, &(list.len() as i32), at],
            )
            .await?;
        }
        if mutes_ready {
            if let Some(list) = newest.get(&(link.pubkey.clone(), 10000)) {
                store_mute_list(&tx, link.owner, list).await?;
            }
        }
        let failed = answered == 0;
        let failures = if failed { link.failures.saturating_add(1) } else { 0 };
        let next = if failed { now + (300i64 << failures.clamp(0, 4)).min(LINK_REFRESH_SECS) } else { now + LINK_REFRESH_SECS };
        tx.execute(
            "UPDATE nostr_links SET next_sync_at = $2, failures = $3, last_error = $4 WHERE owner_user_id = $1",
            &[&link.owner, &next, &failures, &error],
        )
        .await?;
        tx.commit().await?;
        log.push(format!(
            "link owner={} follows={} answered={answered}/{asked}{}",
            link.owner,
            follows.map(|(l, _)| l.len().to_string()).unwrap_or_else(|| "kept".into()),
            if error.is_empty() { String::new() } else { format!(" error=\"{error}\"") }
        ));
    }
    Ok(())
}

pub async fn moderation_ready(db: &Client) -> bool {
    db.query_one("SELECT to_regclass('nostr_mutes') IS NOT NULL AND to_regclass('nostr_mute_lists') IS NOT NULL", &[])
        .await
        .map(|r| r.get::<_, bool>(0))
        .unwrap_or(false)
}

/// Mirror the public part of a linked user's NIP-51 mute list (kind 10000)
/// into `nostr_mutes.on_nostr`, unless it is older than the stored one.
/// VAAK-only hides are left alone; encrypted (private) entries are not read.
pub async fn store_mute_list(db: &impl tokio_postgres::GenericClient, owner: i64, list: &Event) -> Result<()> {
    let stored: i64 = db
        .query_opt("SELECT list_at FROM nostr_mute_lists WHERE owner_user_id = $1", &[&owner])
        .await?
        .map(|r| r.get(0))
        .unwrap_or(0);
    // Equal stamps re-apply (idempotent): a mute and an unmute signed in
    // the same second must both land.
    if list.created_at < stored {
        return Ok(());
    }
    let keys = list.follow_list();
    let now = chrono::Utc::now().timestamp();
    db.execute(
        "INSERT INTO nostr_mute_lists (owner_user_id, list_at) VALUES ($1, $2)
         ON CONFLICT (owner_user_id) DO UPDATE SET list_at = EXCLUDED.list_at",
        &[&owner, &list.created_at],
    )
    .await?;
    db.execute(
        "UPDATE nostr_mutes SET on_nostr = FALSE WHERE owner_user_id = $1 AND on_nostr AND NOT (pubkey = ANY($2))",
        &[&owner, &keys],
    )
    .await?;
    db.execute(
        "INSERT INTO nostr_mutes (owner_user_id, pubkey, on_nostr, created_at) SELECT $1, unnest($2::text[]), TRUE, $3
         ON CONFLICT (owner_user_id, pubkey) DO UPDATE SET on_nostr = TRUE",
        &[&owner, &keys, &now],
    )
    .await?;
    db.execute("DELETE FROM nostr_mutes WHERE owner_user_id = $1 AND NOT on_nostr AND NOT hidden_vaak", &[&owner]).await?;
    Ok(())
}

/// Keys whose kind 0 never turned up are asked again after this long
/// instead of waiting a whole day.
const META_MISS_RETRY_SECS: i64 = 2 * 3600;
/// Most relays a missing profile is chased on (its own write relays and the
/// relays its notes came from).
const META_CHASE_RELAYS: usize = 8;

/// Each key's own relays: its NIP-65 write relays plus the relays VAAK
/// stored its notes from, most notes first.
pub(super) async fn own_relays(db: &Client, keys: &[String]) -> Result<Vec<(String, Vec<String>)>> {
    let rows = db
        .query(
            "SELECT k.pubkey,
                    COALESCE((SELECT write_relays FROM nostr_profiles p WHERE p.pubkey = k.pubkey), '[]'::jsonb),
                    COALESCE((SELECT array_agg(relay ORDER BY n DESC) FROM (
                        SELECT relay, COUNT(*) AS n FROM nostr_events e
                        WHERE e.pubkey = k.pubkey AND e.relay <> '' GROUP BY relay) r), '{}')
             FROM unnest($1::text[]) AS k(pubkey)",
            &[&keys],
        )
        .await
        .context("nostr own relays")?;
    Ok(rows
        .iter()
        .map(|r| {
            let listed: Value = r.get(1);
            let seen: Vec<String> = r.get(2);
            let mut relays: Vec<String> = Vec::new();
            let urls = listed.as_array().into_iter().flatten().filter_map(Value::as_str).map(str::to_string).chain(seen);
            for url in urls.filter_map(|u| relay::normalize_relay_url(&u)) {
                if !relays.contains(&url) {
                    relays.push(url);
                }
            }
            (r.get(0), relays)
        })
        .collect())
}

/// When a key is next due: tomorrow if its profile was found, sooner if not
/// (a relay timing out or a profile kept off the index relays).
fn meta_stamp(found: bool, now: i64) -> i64 {
    if found {
        now
    } else {
        now - META_REFRESH_SECS + META_MISS_RETRY_SECS
    }
}

/// `only_new`: just keys VAAK has never asked about (no nostr_profiles row),
/// for the pass after notes, so a reposted or quoted stranger gets a name
/// and avatar in the same run instead of showing as an npub until the next.
async fn sync_followee_meta(db: &Client, s: &Settings, now: i64, deadline: Instant, only_new: bool) -> Result<usize> {
    let stale = now - META_REFRESH_SECS;
    // People who notified someone stay fresh too, once that table exists.
    let notifiers = if super::notif::ready(db).await { "UNION SELECT n.actor FROM nostr_notifs n" } else { "" };
    // Authors of notes a quote points at: nobody need follow them, but
    // their card wants a name and an avatar.
    let quoted = if super::quote::ready(db).await {
        "UNION SELECT t.pubkey FROM nostr_events t JOIN nostr_quote_links ql ON ql.quoted_id = t.id"
    } else {
        ""
    };
    // Profiles read before zaps shipped have no nostr_zap_addrs row yet
    // (not even an empty one): read them again now rather than in a day,
    // so their ⚡ shows. Keys with no kind 0 (profile_at 0) wait for the
    // normal refresh, and one whose profile didn't turn up is asked again
    // at most hourly.
    let zap_backfill = if super::zap::ready(db).await {
        format!(
            "OR (p.profile_at > 0 AND p.meta_fetched_at < $1 + {}
                 AND NOT EXISTS (SELECT 1 FROM nostr_zap_addrs z WHERE z.pubkey = p.pubkey))",
            META_REFRESH_SECS - 3600
        )
    } else {
        String::new()
    };
    let rows = db
        .query(
            &format!("WITH wanted AS (
               SELECT f.pubkey FROM nostr_follows f
               JOIN nostr_links l ON l.owner_user_id = f.owner_user_id AND l.show_in_home
               UNION
               SELECT t.pubkey FROM nostr_events r JOIN nostr_events t ON t.id = r.reply_to AND t.kind = 1 WHERE r.kind = 6
               {notifiers}
               {quoted}
             )
             SELECT w.pubkey FROM wanted w
             LEFT JOIN nostr_profiles p ON p.pubkey = w.pubkey
             WHERE p.pubkey IS NULL OR (NOT $3 AND (p.meta_fetched_at < $1 {zap_backfill}))
             ORDER BY COALESCE(p.meta_fetched_at, 0), w.pubkey
             LIMIT $2"),
            &[&stale, &META_AUTHORS_PER_RUN, &only_new],
        )
        .await
        .context("nostr stale profiles")?;
    let keys: Vec<String> = rows.iter().map(|r| r.get::<_, String>(0)).filter(|k| event::is_hex64(k)).collect();
    if keys.is_empty() {
        return Ok(0);
    }
    let queries = chunk_queries(&keys, &[0, 10002], None, 3);
    let jobs = s.index_relays.iter().map(|r| (r.clone(), queries.clone())).collect();
    let mut all = Vec::new();
    for (_, res) in fan_out(db, s, jobs, deadline).await {
        if let Ok(res) = res {
            all.extend(res.events);
        }
    }
    let mut rejected = 0usize;
    let mut newest = relay::newest_by_author_kind(verified(all, now, &mut rejected));

    // Profiles the index relays do not carry: ask each key's own relays.
    let missing: Vec<String> = keys.iter().filter(|k| !newest.contains_key(&((*k).clone(), 0))).cloned().collect();
    if !missing.is_empty() && Instant::now() < deadline {
        let own = own_relays(db, &missing).await?;
        let hints = repost_hint_relays(db, &missing).await.unwrap_or_else(|e| {
            tracing::warn!(error = %format!("{e:#}"), "nostr repost relay hints failed");
            HashMap::new()
        });
        let own = chase_relays(own, &newest, &hints);
        let plan = plan_relays(&own, &[], META_CHASE_RELAYS, 3);
        let jobs = plan
            .iter()
            .filter(|(url, _)| !s.index_relays.contains(url))
            .map(|(url, ks)| (url.clone(), chunk_queries(ks, &[0, 10002], None, 3)))
            .collect();
        let mut more = Vec::new();
        for (_, res) in fan_out(db, s, jobs, deadline).await {
            if let Ok(res) = res {
                more.extend(res.events);
            }
        }
        for (key, ev) in relay::newest_by_author_kind(verified(more, now, &mut rejected)) {
            match newest.get(&key) {
                Some(have) if have.created_at >= ev.created_at => {}
                _ => {
                    newest.insert(key, ev);
                }
            }
        }
    }
    for key in &keys {
        let profile = newest.get(&(key.clone(), 0));
        upsert_meta(db, key, profile, newest.get(&(key.clone(), 10002)), meta_stamp(profile.is_some(), now)).await?;
    }
    Ok(keys.len())
}

/// Relays that point at a key whose profile is missing: relay hints in
/// reposts of its notes (`e`/`p` tags), the relays those reposts came from,
/// and the reposters' write relays. Someone who boosts a stranger usually
/// shares relays with them, which the index relays often do not carry
/// (regional relays especially).
async fn repost_hint_relays(db: &Client, keys: &[String]) -> Result<HashMap<String, Vec<String>>> {
    let rows = db
        .query(
            "SELECT t.pubkey, h.url, COUNT(*) AS n
             FROM nostr_events t
             JOIN nostr_events r ON r.reply_to = t.id AND r.kind = 6
             LEFT JOIN nostr_profiles rp ON rp.pubkey = r.pubkey
             CROSS JOIN LATERAL (
                 SELECT r.relay AS url
                 UNION ALL SELECT tag->>2 FROM jsonb_array_elements(CASE WHEN jsonb_typeof(r.tags) = 'array' THEN r.tags ELSE '[]'::jsonb END) tag
                     WHERE jsonb_typeof(tag) = 'array' AND tag->>0 IN ('e', 'p') AND COALESCE(tag->>2, '') <> ''
                 UNION ALL SELECT jsonb_array_elements_text(CASE WHEN jsonb_typeof(rp.write_relays) = 'array' THEN rp.write_relays ELSE '[]'::jsonb END)
             ) h
             WHERE t.pubkey = ANY($1) AND t.kind = 1 AND COALESCE(h.url, '') <> ''
             GROUP BY t.pubkey, h.url
             ORDER BY t.pubkey, n DESC
             LIMIT 2000",
            &[&keys],
        )
        .await
        .context("nostr repost relay hints")?;
    let mut out: HashMap<String, Vec<String>> = HashMap::new();
    for r in rows {
        let key: String = r.get(0);
        let url: String = r.get(1);
        out.entry(key).or_default().push(url);
    }
    Ok(out)
}

/// Relays to chase a missing profile on: the key's own relays, a relay
/// list (kind 10002) the index relays returned this run, then repost hints.
/// Normalized and de-duplicated, in that order.
fn chase_relays(
    own: Vec<(String, Vec<String>)>,
    newest: &HashMap<(String, i64), Event>,
    hints: &HashMap<String, Vec<String>>,
) -> Vec<(String, Vec<String>)> {
    own.into_iter()
        .map(|(key, relays)| {
            let listed = newest.get(&(key.clone(), 10002)).map(|ev| ev.write_relays()).unwrap_or_default();
            let hinted = hints.get(&key).cloned().unwrap_or_default();
            let mut out: Vec<String> = Vec::new();
            for url in relays.into_iter().chain(listed).chain(hinted).filter_map(|u| relay::normalize_relay_url(&u)) {
                if !out.contains(&url) {
                    out.push(url);
                }
            }
            (key, out)
        })
        .collect()
}

/// Store one fetched note, if it is not stored already.
pub(super) async fn store_note(db: &Client, ev: &Event, relay: &str, now: i64) -> Result<u64> {
    let (is_reply, parent, pks) = ev.reply_info();
    let tags = serde_json::to_value(&ev.tags).unwrap_or(Value::Array(Vec::new()));
    let kind = ev.kind as i32;
    db.execute(
        "INSERT INTO nostr_events (id, pubkey, kind, created_at, content, tags, is_reply, reply_pubkeys, reply_to, relay, ingested_at)
         VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11) ON CONFLICT (id) DO NOTHING",
        &[&ev.id, &ev.pubkey, &kind, &ev.created_at, &ev.content, &tags, &is_reply, &pks, &parent, &relay, &now],
    )
    .await
    .context("nostr quoted note")
}

struct NotesReport {
    authors: usize,
    relays: usize,
    relays_ok: usize,
    stored: u64,
    rejected: usize,
    /// Authors (or reposters) with at least one newly stored row this run.
    fresh_authors: HashSet<String>,
}

async fn sync_notes(db: &mut Client, s: &Settings, now: i64, deadline: Instant) -> Result<NotesReport> {
    let rows = db
        .query(
            "SELECT DISTINCT f.pubkey, COALESCE(p.write_relays, '[]'::jsonb), COALESCE(p.notes_synced_at, 0)
             FROM nostr_follows f
             JOIN nostr_links l ON l.owner_user_id = f.owner_user_id AND l.show_in_home
             JOIN ap_users u ON u.id = l.owner_user_id AND u.disabled_at IS NULL
             LEFT JOIN nostr_profiles p ON p.pubkey = f.pubkey",
            &[],
        )
        .await
        .context("nostr followed keys")?;
    let mut authors: Vec<(String, Vec<String>)> = Vec::new();
    let mut synced_at: HashMap<String, i64> = HashMap::new();
    for row in rows {
        let key: String = row.get(0);
        if !event::is_hex64(&key) {
            continue;
        }
        let list: Value = row.get(1);
        // A removed relay is dropped here, so its authors fall back instead.
        let relays = list
            .as_array()
            .into_iter()
            .flatten()
            .filter_map(Value::as_str)
            .filter_map(relay::normalize_relay_url)
            .filter(|r| !s.skip.contains(r))
            .collect();
        synced_at.insert(key.clone(), row.get(2));
        authors.push((key, relays));
    }
    let mut report = NotesReport { authors: authors.len(), relays: 0, relays_ok: 0, stored: 0, rejected: 0, fresh_authors: HashSet::new() };
    if authors.is_empty() {
        return Ok(report);
    }
    let floor = now - NOTES_MAX_BACK_SECS;
    let plan = plan_relays(&authors, &s.fallback_relays, s.max_relays, 2);
    report.relays = plan.len();
    let jobs: Vec<(String, Vec<Query>)> = plan
        .iter()
        .map(|(url, keys)| {
            let since = keys
                .iter()
                .map(|k| synced_at.get(k).copied().unwrap_or(0))
                .min()
                .map(|t| (t - NOTES_OVERLAP_SECS).max(floor))
                .unwrap_or(floor);
            (url.clone(), chunk_queries(keys, &[1, 6], Some(since), 6))
        })
        .collect();
    let mut events = Vec::new();
    let mut good_authors: HashSet<String> = HashSet::new();
    for (url, res) in fan_out(db, s, jobs, deadline).await {
        match res {
            Ok(res) => {
                if res.completed > 0 {
                    report.relays_ok += 1;
                    good_authors.extend(plan.get(&url).into_iter().flatten().cloned());
                }
                events.extend(res.events.into_iter().map(|e| (url.clone(), e)));
            }
            Err(e) => tracing::debug!(relay = %url, error = %format!("{e:#}"), "nostr relay failed"),
        }
    }
    let keep_after = now - s.retention_days * 86_400;
    let mut relay_of: HashMap<String, String> = HashMap::new();
    let mut plain = Vec::with_capacity(events.len());
    for (url, ev) in events {
        relay_of.entry(ev.id.clone()).or_insert(url);
        plain.push(ev);
    }
    let good = verified(plain, now, &mut report.rejected);
    let reposted = reposted_notes(db, s, &good, &relay_of, keep_after, now, deadline, &mut report.rejected).await?;
    let tx = db.transaction().await?;
    let insert = tx
        .prepare(
            "INSERT INTO nostr_events (id, pubkey, kind, created_at, content, tags, is_reply, reply_pubkeys, reply_to, relay, ingested_at)
             VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11) ON CONFLICT (id) DO NOTHING",
        )
        .await?;
    // Notes, then the notes followed people reposted (any age: the repost
    // keeps them), then the reposts whose note is now stored.
    let notes = good.iter().filter(|e| e.kind == 1 && e.created_at >= keep_after).chain(reposted.notes.iter());
    for ev in notes {
        let (is_reply, parent, pks) = ev.reply_info();
        let tags = serde_json::to_value(&ev.tags).unwrap_or(Value::Array(Vec::new()));
        let kind = ev.kind as i32;
        let relay = relay_of.get(&ev.id).cloned().unwrap_or_default();
        let n = tx
            .execute(&insert, &[&ev.id, &ev.pubkey, &kind, &ev.created_at, &ev.content, &tags, &is_reply, &pks, &parent, &relay, &now])
            .await?;
        if n > 0 {
            report.fresh_authors.insert(ev.pubkey.clone());
        }
        report.stored += n;
    }
    let no_pks: Vec<String> = Vec::new();
    for ev in &reposted.reposts {
        let Some((target, _)) = ev.repost_target() else { continue };
        let tags = serde_json::to_value(&ev.tags).unwrap_or(Value::Array(Vec::new()));
        let relay = relay_of.get(&ev.id).cloned().unwrap_or_default();
        // The embedded copy is stored as its own row; keep the repost small.
        let n = tx
            .execute(&insert, &[&ev.id, &ev.pubkey, &6i32, &ev.created_at, &"", &tags, &false, &no_pks, &target, &relay, &now])
            .await?;
        if n > 0 {
            report.fresh_authors.insert(ev.pubkey.clone());
        }
        report.stored += n;
    }
    let good_list: Vec<String> = good_authors.into_iter().collect();
    if !good_list.is_empty() {
        tx.execute(
            "INSERT INTO nostr_profiles (pubkey, notes_synced_at) SELECT unnest($1::text[]), $2
             ON CONFLICT (pubkey) DO UPDATE SET notes_synced_at = EXCLUDED.notes_synced_at",
            &[&good_list, &now],
        )
        .await?;
    }
    tx.commit().await?;
    Ok(report)
}

struct Reposted {
    /// Reposts (kind 6) whose note is stored or arrives in `notes`.
    reposts: Vec<Event>,
    /// Reposted notes to store: embedded in the repost, or fetched by id.
    notes: Vec<Event>,
}

/// Most reposted notes fetched by id per run, and relays asked for them.
const REPOSTED_LOOKUPS: usize = 100;
const REPOSTED_RELAYS: usize = 4;

/// Reposts from followed people and the notes they point at. A note
/// carried in the repost is used when its signature checks out; the rest
/// are asked for by id on the repost's relay hint, the relay the repost
/// came from and the fallback relays. A repost whose note can't be found
/// is dropped (it would paint as an empty card).
#[allow(clippy::too_many_arguments)]
async fn reposted_notes(
    db: &Client,
    s: &Settings,
    good: &[Event],
    relay_of: &HashMap<String, String>,
    keep_after: i64,
    now: i64,
    deadline: Instant,
    rejected: &mut usize,
) -> Result<Reposted> {
    let reposts: Vec<&Event> = good.iter().filter(|e| e.kind == 6 && e.created_at >= keep_after).collect();
    let mut out = Reposted { reposts: Vec::new(), notes: Vec::new() };
    if reposts.is_empty() {
        return Ok(out);
    }
    let mut have: HashSet<String> = good.iter().filter(|e| e.kind == 1 && e.created_at >= keep_after).map(|e| e.id.clone()).collect();
    for r in &reposts {
        if let Some(inner) = r.embedded_repost().filter(|n| n.created_at <= now + FUTURE_SLACK_SECS) {
            if have.insert(inner.id.clone()) {
                out.notes.push(inner);
            }
        }
    }
    let wanted: Vec<String> = reposts.iter().filter_map(|r| r.repost_target()).map(|(id, _)| id).filter(|id| !have.contains(id)).collect();
    if !wanted.is_empty() {
        for row in db.query("SELECT id FROM nostr_events WHERE id = ANY($1)", &[&wanted]).await.context("stored reposted notes")? {
            have.insert(row.get(0));
        }
    }
    let mut missing: Vec<String> = Vec::new();
    let mut ask: Vec<String> = Vec::new();
    for r in &reposts {
        let Some((id, hint)) = r.repost_target() else { continue };
        if have.contains(&id) || missing.contains(&id) || missing.len() >= REPOSTED_LOOKUPS {
            continue;
        }
        missing.push(id);
        for url in [relay::normalize_relay_url(&hint), relay_of.get(&r.id).cloned()].into_iter().flatten() {
            if !ask.contains(&url) && !s.skip.contains(&url) {
                ask.push(url);
            }
        }
    }
    if !missing.is_empty() && Instant::now() < deadline {
        ask.truncate(REPOSTED_RELAYS.saturating_sub(1).max(1));
        for url in &s.fallback_relays {
            if ask.len() >= REPOSTED_RELAYS {
                break;
            }
            if !ask.contains(url) {
                ask.push(url.clone());
            }
        }
        let query = vec![Query::by_ids(missing.clone(), vec![1])];
        let jobs = ask.into_iter().map(|u| (u, query.clone())).collect();
        let mut found = Vec::new();
        for (_, res) in fan_out(db, s, jobs, deadline).await {
            if let Ok(res) = res {
                found.extend(res.events);
            }
        }
        for ev in verified(found, now, rejected) {
            if ev.kind == 1 && missing.contains(&ev.id) && have.insert(ev.id.clone()) {
                out.notes.push(ev);
            }
        }
    }
    out.reposts = reposts
        .into_iter()
        .filter(|r| r.repost_target().is_some_and(|(id, _)| have.contains(&id)))
        .cloned()
        .collect();
    Ok(out)
}

/// Notes a VAAK user boosted, quoted (both their quote and the quoted
/// note), bookmarked or liked (Favourites) stay past retention and
/// unfollows, like a boosted remote post outlives media clean-up, and so
/// does a note while a stored repost (kind 6) points at it. `e` is the
/// nostr_events row.
const KEPT_NOTE_SQL: &str = "EXISTS (SELECT 1 FROM masto_reblogs r WHERE r.status_id = 'nostr:' || e.id)
    OR EXISTS (SELECT 1 FROM masto_bookmarks b WHERE b.status_id = 'nostr:' || e.id)
    OR EXISTS (SELECT 1 FROM nostr_shares s WHERE s.event_id = e.id OR s.note_id = e.id)
    OR EXISTS (SELECT 1 FROM nostr_reactions x WHERE x.note_id = e.id)
    OR EXISTS (SELECT 1 FROM nostr_events r WHERE r.kind = 6 AND r.reply_to = e.id)";

async fn shares_ready(db: &Client) -> bool {
    db.query_one("SELECT to_regclass('nostr_shares') IS NOT NULL", &[])
        .await
        .map(|r| r.get::<_, bool>(0))
        .unwrap_or(false)
}

async fn cleanup(db: &Client, s: &Settings, now: i64) -> Result<u64> {
    let cutoff = now - s.retention_days * 86_400;
    // Until the nostr_shares migration has run nothing can be shared yet.
    let mut kept: Vec<&str> = Vec::new();
    if shares_ready(db).await {
        kept.push(KEPT_NOTE_SQL);
    }
    let notifs = super::notif::ready(db).await;
    if notifs {
        kept.push(super::notif::KEPT_SQL);
    }
    let quotes = super::quote::ready(db).await;
    if quotes {
        kept.push(super::quote::KEPT_SQL);
    }
    let keep = if kept.is_empty() { String::new() } else { format!(" AND NOT ({})", kept.join(" OR ")) };
    let mut n = db.execute(&format!("DELETE FROM nostr_events e WHERE e.created_at < $1{keep}"), &[&cutoff]).await?;
    n += db
        .execute("DELETE FROM nostr_follows f WHERE NOT EXISTS (SELECT 1 FROM nostr_links l WHERE l.owner_user_id = f.owner_user_id)", &[])
        .await?;
    n += db
        .execute(
            &format!("DELETE FROM nostr_events e WHERE NOT EXISTS (SELECT 1 FROM nostr_follows f WHERE f.pubkey = e.pubkey){keep}"),
            &[],
        )
        .await?;
    // Shares of a removed link go with it; their VAAK boosts stay as rows
    // until the user undoes them, so keep the notes those rows show.
    n += db
        .execute(
            "DELETE FROM nostr_shares s WHERE NOT EXISTS (SELECT 1 FROM nostr_links l WHERE l.owner_user_id = s.owner_user_id)",
            &[],
        )
        .await
        .unwrap_or(0);
    // Added by a later migration; skip quietly until it has run.
    n += db
        .execute(
            "DELETE FROM nostr_reactions r WHERE r.created_at < $1
               OR NOT EXISTS (SELECT 1 FROM nostr_links l WHERE l.owner_user_id = r.owner_user_id)",
            &[&cutoff],
        )
        .await
        .unwrap_or(0);
    n += super::notif::cleanup(db, cutoff).await;
    if quotes {
        n += super::quote::cleanup(db).await;
    }
    let notifiers = if notifs { " AND NOT EXISTS (SELECT 1 FROM nostr_notifs n WHERE n.actor = p.pubkey)" } else { "" };
    n += db
        .execute(
            &format!(
                "DELETE FROM nostr_profiles p WHERE NOT EXISTS (SELECT 1 FROM nostr_follows f WHERE f.pubkey = p.pubkey)
                   AND NOT EXISTS (SELECT 1 FROM nostr_links l WHERE l.pubkey = p.pubkey)
                   AND NOT EXISTS (SELECT 1 FROM nostr_events e WHERE e.pubkey = p.pubkey){notifiers}"
            ),
            &[],
        )
        .await?;
    Ok(n)
}

/// Most owners one sync run asks to rebuild Home for.
const HOME_REWARM_MAX_OWNERS: usize = 20;

/// Home's ranked list only re-reads Nostr when its churn gate opens (at most
/// every 5 minutes), on top of this timer's ~3 minute cadence. When a run
/// stores new notes, ask the timeline-fanout worker for an `owner_rewarm` of
/// each owner who follows one of those authors with Nostr in Home, the same
/// rebuild a Deprioritize change uses. `VAAK_NOSTR_HOME_LIVE=0` turns it off.
async fn rewarm_homes_with_fresh_notes(cfg: &Config, db: &Client, fresh: &HashSet<String>) -> Result<usize> {
    if fresh.is_empty() || std::env::var("VAAK_NOSTR_HOME_LIVE").is_ok_and(|v| matches!(v.trim(), "0" | "off" | "false" | "no")) {
        return Ok(0);
    }
    let owners = home_owners_following(db, fresh).await?;
    if owners.is_empty() {
        return Ok(0);
    }
    let mut q = crate::redis_util::connect(&cfg.redis_queue_url).await?;
    for owner in &owners {
        let job = serde_json::json!({"op": "owner_rewarm", "owner": owner}).to_string();
        crate::redis_util::queue_push(&mut q, crate::timeline_fanout::QUEUE_NAME, &job).await?;
    }
    Ok(owners.len())
}

/// Active owners with Nostr in Home who follow any of `authors`.
async fn home_owners_following(db: &Client, authors: &HashSet<String>) -> Result<Vec<i64>> {
    let authors: Vec<String> = authors.iter().cloned().collect();
    let owners: Vec<i64> = db
        .query(
            "SELECT DISTINCT f.owner_user_id::bigint
             FROM nostr_follows f
             JOIN nostr_links l ON l.owner_user_id = f.owner_user_id AND l.show_in_home
             JOIN ap_users u ON u.id = l.owner_user_id AND u.disabled_at IS NULL
             WHERE f.pubkey = ANY($1)
             ORDER BY 1
             LIMIT $2",
            &[&authors, &(HOME_REWARM_MAX_OWNERS as i64)],
        )
        .await
        .context("owners following fresh nostr authors")?
        .iter()
        .map(|r| r.get(0))
        .collect();
    Ok(owners)
}

pub async fn run_once(cfg: &Config, budget_secs: u64) -> Result<String> {
    if disabled_by_env() {
        return Ok("nostr-sync skipped=disabled".into());
    }
    let started = Instant::now();
    let mut s = Settings::from_env(budget_secs);
    let deadline = started + s.budget;
    let mut db = crate::db::connect(&cfg.database_url).await?;
    if !tables_ready(&db).await {
        return Ok("nostr-sync skipped=no-tables".into());
    }
    let now = chrono::Utc::now().timestamp();
    relay_book::apply(&db, &mut s, now).await?;
    let mut log = Vec::new();
    sync_links(&mut db, &s, now, deadline, &mut log).await?;
    let meta = sync_followee_meta(&db, &s, now, deadline, false).await?;
    let notes = sync_notes(&mut db, &s, now, deadline).await?;
    // Quoted notes nobody follows the author of, so the quote paints as a
    // card. A failure here never holds up the rest of the run.
    let (quotes, quoters) = super::quote::warm(&db, &s, now, deadline).await.unwrap_or_else(|e| {
        tracing::warn!(error = %format!("{e:#}"), "nostr quote warm failed");
        (super::quote::Report::default(), HashSet::new())
    });
    // Authors first seen this run (reposted or quoted strangers): read their
    // profiles now, before Home is rewarmed, so cards show names, not npubs.
    let meta_new = sync_followee_meta(&db, &s, now, deadline, true).await.unwrap_or_else(|e| {
        tracing::warn!(error = %format!("{e:#}"), "nostr new-author profiles failed");
        0
    });
    let mut fresh = notes.fresh_authors.clone();
    fresh.extend(quoters);
    let rewarmed = rewarm_homes_with_fresh_notes(cfg, &db, &fresh).await.unwrap_or_else(|e| {
        tracing::warn!(error = %format!("{e:#}"), "nostr home rewarm enqueue failed");
        0
    });
    let notifs = super::notif::sync(&mut db, &s, now, deadline).await?;
    // The backup copy never holds up Home, notifications or clean-up.
    let archive = super::archive::pull(&db, &s, now, deadline).await.unwrap_or_else(|e| {
        tracing::warn!(error = %format!("{e:#}"), "nostr archive pull failed");
        super::archive::PullReport::default()
    });
    // Trending counts never hold up the rest either.
    let counts = super::counts::refresh(&db, &s, now, deadline).await.unwrap_or_else(|e| {
        tracing::warn!(error = %format!("{e:#}"), "nostr trending counts failed");
        super::counts::Report::default()
    });
    db.execute(
        "UPDATE nostr_links SET synced_at = $1 WHERE show_in_home AND follow_list_at > 0",
        &[&now],
    )
    .await?;
    let cleaned = cleanup(&db, &s, now).await?;
    relay_book::prune(&db, now).await?;
    Ok(format!(
        "nostr-sync {}meta={meta} meta_new={meta_new} authors={} relays={}/{} stored={} rejected={} {}rewarm={rewarmed} notifs={}/{} ingest={} {} {} cleaned={cleaned} ms={}",
        if log.is_empty() { String::new() } else { format!("{} ", log.join(" ")) },
        notes.authors,
        notes.relays_ok,
        notes.relays,
        notes.stored,
        notes.rejected,
        quotes.summary(),
        notifs.staged,
        notifs.owners,
        if notifs.ingest.is_empty() { "-" } else { notifs.ingest.as_str() },
        archive.summary(),
        counts.summary(),
        started.elapsed().as_millis()
    ))
}

#[cfg(test)]
mod tests {
    use super::*;

    /// Runs where a disposable fixture database is configured; skipped otherwise.
    #[tokio::test]
    async fn fresh_notes_rewarm_only_active_owners_with_nostr_in_home() {
        let Ok(url) = std::env::var("LIBRARY_FIXTURE_DB") else { return };
        let db = crate::db::connect(&url).await.unwrap();
        db.batch_execute(
            "CREATE TEMP TABLE nostr_follows (owner_user_id BIGINT, pubkey TEXT);
             CREATE TEMP TABLE nostr_links (owner_user_id BIGINT, show_in_home BOOLEAN);
             CREATE TEMP TABLE ap_users (id BIGINT, disabled_at TEXT);
             INSERT INTO ap_users VALUES (1, NULL), (2, NULL), (3, '2026-01-01'), (4, NULL);
             INSERT INTO nostr_links VALUES (1, true), (2, false), (3, true), (4, true);
             INSERT INTO nostr_follows VALUES (1, 'aa'), (2, 'aa'), (3, 'aa'), (4, 'bb'), (1, 'bb');",
        ).await.unwrap();
        let fresh: HashSet<String> = ["aa".to_string()].into_iter().collect();
        assert_eq!(home_owners_following(&db, &fresh).await.unwrap(), vec![1]);
        let both: HashSet<String> = ["aa".to_string(), "bb".to_string()].into_iter().collect();
        assert_eq!(home_owners_following(&db, &both).await.unwrap(), vec![1, 4]);
    }

    #[test]
    fn missing_profiles_are_chased_on_relay_lists_and_repost_hints() {
        let ev = crate::nostr::event::tests::signed(7, 10, 10002, vec![
            vec!["r".into(), "wss://listed.example".into()],
            vec!["r".into(), "wss://own.example/".into()],
        ], "");
        let key = ev.pubkey.clone();
        let mut newest = HashMap::new();
        newest.insert((key.clone(), 10002), ev);
        let mut hints = HashMap::new();
        hints.insert(key.clone(), vec!["wss://yabu.example".to_string(), "not a relay".to_string()]);
        let out = chase_relays(vec![(key.clone(), vec!["wss://own.example".into()])], &newest, &hints);
        assert_eq!(out, vec![(key, vec!["wss://own.example".to_string(), "wss://listed.example".to_string(), "wss://yabu.example".to_string()])]);
        let bare = chase_relays(vec![("k".into(), vec![])], &HashMap::new(), &HashMap::new());
        assert_eq!(bare, vec![("k".to_string(), vec![])]);
    }

    fn a(name: &str, relays: &[&str]) -> (String, Vec<String>) {
        (name.to_string(), relays.iter().map(|r| r.to_string()).collect())
    }

    #[test]
    fn plan_prefers_shared_relays_and_caps_count() {
        let fallback = vec!["wss://fb1.example".to_string(), "wss://fb2.example".to_string()];
        let authors = vec![
            a("k1", &["wss://big.example", "wss://solo1.example"]),
            a("k2", &["wss://big.example", "wss://mid.example"]),
            a("k3", &["wss://mid.example", "wss://big.example", "wss://solo3.example"]),
            a("k4", &[]),
            a("k5", &["wss://solo5.example"]),
        ];
        let plan = plan_relays(&authors, &fallback, 4, 2);
        // Room for 2 shared relays (4 minus 2 fallback): big and mid.
        assert_eq!(plan.get("wss://big.example").unwrap(), &vec!["k1", "k2", "k3"]);
        assert_eq!(plan.get("wss://mid.example").unwrap(), &vec!["k2", "k3"]);
        assert!(!plan.contains_key("wss://solo1.example"));
        // No relays, or only relays cut by the cap: fallback.
        assert_eq!(plan.get("wss://fb1.example").unwrap(), &vec!["k4", "k5"]);
        assert!(plan.len() <= 4);
    }

    #[test]
    fn verified_drops_forgeries_duplicates_and_future_posts() {
        use super::super::event::tests::signed;
        let now = 1_800_000_000;
        let good = signed(3, now - 10, 1, vec![], "ok");
        let mut forged = signed(3, now - 10, 1, vec![], "forged");
        forged.content = "changed".into();
        let future = signed(3, now + FUTURE_SLACK_SECS + 5, 1, vec![], "later");
        let mut rejected = 0;
        let out = verified(vec![good.clone(), good.clone(), forged, future], now, &mut rejected);
        assert_eq!(out, vec![good]);
        assert_eq!(rejected, 2);
    }

    #[test]
    fn a_missing_profile_is_retried_within_hours() {
        let now = 1_800_000_000;
        assert_eq!(meta_stamp(true, now), now);
        let due = meta_stamp(false, now) + META_REFRESH_SECS;
        assert_eq!(due - now, META_MISS_RETRY_SECS);
    }

    #[test]
    fn queries_are_chunked() {
        let keys: Vec<String> = (0..450).map(|i| format!("{i:064x}")).collect();
        let qs = chunk_queries(&keys, &[1], Some(5), 5);
        assert_eq!(qs.len(), 3);
        assert_eq!(qs[0].authors.len(), AUTHORS_PER_QUERY);
        assert_eq!(qs[0].filter["limit"], 1000);
        assert_eq!(qs[2].filter["since"], 5);
    }
}
