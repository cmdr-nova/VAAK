//! Home discovery: popular out-of-network posts mixed into the ranked head.
//!
//! An account's Home only had its own follow graph plus a handful of
//! recommendations, so a ~200-account active graph read as a quiet feed while
//! the server took in ~15k public posts a day. With the algorithm on, Home now
//! fills about [`DEFAULT_SHARE`] of the head with posts from accounts the
//! viewer does not follow: fediverse posts ranked by how many distinct
//! accounts VAAK saw boost them, then fresh public relay posts, and Bluesky
//! posts VAAK cached for anyone ranked by likes and reposts. Blocks, mutes,
//! Bluesky hide lists, muted words and Deprioritize all apply, one post per
//! author, a few per fediverse host. Picks on both networks are marked
//! `recommendation`, so a post the viewer likes, boosts or replies to drops
//! out at paint time. `VAAK_HOME_DISCOVERY_SHARE` sets the share (0 turns it
//! off, at most 0.6); the account's Algorithm toggle turns it off per account.

use std::collections::{HashMap, HashSet};

use anyhow::{Context, Result};
use serde_json::{json, Value};
use tokio_postgres::Client;

use crate::hidden;

/// 2026-12-21: Valerie chose about a third of Home.
pub(crate) const DEFAULT_SHARE: f64 = 1.0 / 3.0;
const MAX_SHARE: f64 = 0.6;
/// Ceiling on discovery rows added in one rebuild.
pub(crate) const MAX_ADDED: usize = 400;
const PER_HOST: usize = 4;
/// Window searched when the head has no horizon (no follow hit its cap).
pub(crate) const DEFAULT_WINDOW_SECS: i64 = 24 * 3600;
/// Never reach further back than this, whatever the horizon says.
pub(crate) const MAX_WINDOW_SECS: i64 = 48 * 3600;

pub(crate) fn share_from_env(raw: Option<&str>) -> f64 {
    match raw.map(str::trim).filter(|s| !s.is_empty()) {
        None => DEFAULT_SHARE,
        Some(v) => match v.parse::<f64>() {
            Ok(x) if x.is_finite() => x.clamp(0.0, MAX_SHARE),
            _ => DEFAULT_SHARE,
        },
    }
}

pub(crate) mod adaptive;

/// Discovery rows that make them `share` of the head next to `in_network` rows.
pub(crate) fn target(in_network: usize, share: f64) -> usize {
    if share <= 0.0 || in_network == 0 {
        return 0;
    }
    let want = (in_network as f64 * share / (1.0 - share)).ceil() as usize;
    want.min(MAX_ADDED)
}

/// Oldest post time discovery may use: the head horizon (rows below it were
/// trimmed and would not survive) or the default window, never past 48 h.
pub(crate) fn window_start(horizon: Option<i64>, now: i64) -> i64 {
    horizon
        .unwrap_or(now - DEFAULT_WINDOW_SECS)
        .max(now - MAX_WINDOW_SECS)
        .min(now)
}

pub(crate) struct Viewer<'a> {
    pub following: HashSet<String>,
    pub head: HashSet<String>,
    pub self_actor: &'a str,
    pub own_did: Option<&'a str>,
    pub hidden: &'a hidden::HiddenSets,
    pub deprioritized: &'a HashSet<String>,
    pub muted: &'a [String],
}

impl Viewer<'_> {
    fn skip_actor(&self, actor: &str) -> bool {
        let a = actor.trim().trim_end_matches('/').to_ascii_lowercase();
        a.is_empty()
            || self.following.contains(&a)
            || a == self.self_actor.trim_end_matches('/').to_ascii_lowercase()
            || a.starts_with("https://mkultra.monster/")
            || self.deprioritized.contains(&a)
            || self.hidden.is_hidden(actor)
    }
}

pub(crate) fn following_set(following: &[String], bsky_follows: &[String]) -> HashSet<String> {
    following
        .iter()
        .chain(bsky_follows.iter())
        .map(|a| a.trim().trim_end_matches('/').to_ascii_lowercase())
        .filter(|a| !a.is_empty())
        .collect()
}

/// A discovery candidate before it becomes a ranked row.
#[derive(Debug, Clone)]
pub(crate) struct Pick {
    pub row: Value,
    pub author: String,
    pub text: String,
}

fn rfc3339(ts: i64) -> String {
    chrono::DateTime::from_timestamp(ts, 0)
        .unwrap_or_default()
        .format("%Y-%m-%dT%H:%M:%S+00:00")
        .to_string()
}

fn host_of(actor: &str) -> String {
    actor
        .split("://")
        .nth(1)
        .and_then(|rest| rest.split('/').next())
        .unwrap_or("")
        .to_ascii_lowercase()
}

/// Fediverse posts boosted by the most distinct accounts since `since`, then
/// fresh public Creates. Times are the latest boost (a popular post resurfaces
/// when it is boosted) or the post's own time.
pub(crate) async fn fediverse(
    db: &Client,
    viewer: &Viewer<'_>,
    since: i64,
    want: usize,
    super_parse_ts: fn(&str) -> i64,
    text_muted: fn(&str, &[String]) -> bool,
) -> Result<Vec<Pick>> {
    if want == 0 {
        return Ok(Vec::new());
    }
    let since_s = rfc3339(since);
    let boosted = db
        .query(
            "WITH b AS (
               SELECT rtrim(object_id, '/') AS o,
                      count(DISTINCT rtrim(actor_id, '/'))::bigint AS n,
                      max(created_at) AS last_at
               FROM events
               WHERE type = 'Announce' AND created_at >= $1
                 AND COALESCE(object_id, '') LIKE 'https://%'
                 AND object_id NOT LIKE 'https://mkultra.monster/%'
               GROUP BY 1
               ORDER BY n DESC, last_at DESC
               LIMIT 600
             )
             SELECT DISTINCT ON (b.o) e.id, rtrim(e.actor_id, '/'), b.o, COALESCE(e.summary, ''),
                    b.last_at, COALESCE(e.visibility, 'public'), COALESCE(e.host, ''), b.n,
                    COALESCE(e.media_urls, '')
             FROM b
             JOIN events e ON rtrim(e.object_id, '/') = b.o
              AND e.type = 'Create'
              AND e.action_taken = ANY(ARRAY['log', 'local_observe'])
             WHERE COALESCE(e.visibility, 'public') = ANY(ARRAY['public', 'unlisted'])
               AND COALESCE(e.in_reply_to, '') = ''
             ORDER BY b.o, e.id DESC",
            &[&since_s],
        )
        .await
        .context("select home discovery boosted")?;
    let fresh = db
        .query(
            "SELECT id, rtrim(actor_id, '/'), rtrim(COALESCE(object_id, ''), '/'), COALESCE(summary, ''),
                    created_at, COALESCE(visibility, 'public'), COALESCE(host, ''), 0::bigint,
                    COALESCE(media_urls, '')
             FROM events
             WHERE type = 'Create'
               AND action_taken = ANY(ARRAY['log', 'local_observe'])
               AND created_at >= $1
               AND visibility = 'public'
               AND COALESCE(in_reply_to, '') = ''
               AND actor_id NOT LIKE 'https://mkultra.monster/%'
             ORDER BY created_at DESC, id DESC
             LIMIT 800",
            &[&since_s],
        )
        .await
        .context("select home discovery fresh")?;
    let mut boosted_rows: Vec<_> = boosted.into_iter().collect();
    // DISTINCT ON orders by object; restore popularity order.
    boosted_rows.sort_by_key(|r| std::cmp::Reverse(r.get::<_, i64>(7)));
    let mut out = Vec::new();
    let mut authors = HashSet::new();
    let mut hosts: HashMap<String, usize> = HashMap::new();
    let mut objects = HashSet::new();
    for row in boosted_rows.iter().chain(fresh.iter()) {
        if out.len() >= want {
            break;
        }
        let id: i64 = row.get(0);
        let actor: String = row.try_get::<_, Option<String>>(1)?.unwrap_or_default();
        let object: String = row.try_get::<_, Option<String>>(2)?.unwrap_or_default();
        let summary: String = row.get(3);
        let at: String = row.try_get::<_, Option<String>>(4)?.unwrap_or_default();
        let host_col: String = row.get(6);
        let media: String = row.get(8);
        if summary.trim().is_empty() && matches!(media.trim(), "" | "[]") {
            continue;
        }
        // Claude: duplicates and stale rows must not spend an author or host slot.
        let sort = super_parse_ts(&at);
        if sort < since || overlaps(&viewer.head, &id.to_string(), &object)
            || viewer.skip_actor(&actor) || text_muted(&summary, viewer.muted)
        {
            continue;
        }
        let key = if object.is_empty() { id.to_string() } else { object.clone() };
        if !objects.insert(key) || !authors.insert(actor.to_ascii_lowercase()) {
            continue;
        }
        let host = if host_col.is_empty() { host_of(&actor) } else { host_col.to_ascii_lowercase() };
        let n = hosts.entry(host.clone()).or_insert(0);
        if *n >= PER_HOST {
            continue;
        }
        *n += 1;
        let mut entry = json!({"k": "event", "id": id.to_string(), "s": "recommendation", "sort": sort});
        if !object.is_empty() {
            entry["o"] = json!(object);
        }
        out.push(Pick { row: entry, author: actor, text: summary });
    }
    Ok(out)
}

/// k selects the Bluesky renderer. s controls owner-scoped consumption
/// at hydration and cached reads. Legacy bluesky rows remain ordinary posts.
pub(crate) fn ranked_bsky(uri: &str, fedi: &str, sort: i64, recommended: bool) -> Value {
    let source = if recommended { "recommendation" } else { "bluesky" };
    let mut entry = json!({"k": "bsky", "id": uri, "s": source, "sort": sort});
    let fedi = fedi.trim().trim_end_matches('/');
    if !fedi.is_empty() {
        entry["o"] = json!(fedi);
    }
    entry
}

/// Bluesky posts first cached since `since` by authors the viewer does not
/// follow, most liked and reposted first.
pub(crate) async fn bluesky(
    db: &Client,
    viewer: &Viewer<'_>,
    since: i64,
    want: usize,
    super_parse_ts: fn(&str) -> i64,
    text_muted: fn(&str, &[String]) -> bool,
    author_hidden: fn(&hidden::HiddenSets, &str, &str) -> bool,
) -> Result<Vec<Pick>> {
    if want == 0 {
        return Ok(Vec::new());
    }
    let since_s = rfc3339(since);
    let since_ts = chrono::DateTime::from_timestamp(since, 0).unwrap_or_default();
    let rows = db
        .query(
            "SELECT p.bsky_uri, COALESCE(l.fediverse_id, ''), p.author_did, COALESCE(p.author_handle, ''),
                    COALESCE(p.text, ''), COALESCE(p.indexed_at, ''),
                    COALESCE(p.like_count, 0) + 2 * COALESCE(p.repost_count, 0) + COALESCE(p.quote_count, 0) AS score
             FROM bsky_posts p
             LEFT JOIN bsky_post_links l ON l.bsky_uri = p.bsky_uri
             WHERE p.seen_at >= $1
               AND p.text IS NOT NULL
               AND COALESCE(p.reply_parent, '') = ''
               AND COALESCE(p.indexed_at, '') <> ''
               AND p.indexed_at::timestamptz >= $2
               AND p.author_did LIKE 'did:%'
             ORDER BY score DESC, p.indexed_at DESC
             LIMIT 900",
            &[&since_s, &since_ts],
        )
        .await
        .context("select home discovery bluesky")?;
    let mut out = Vec::new();
    let mut authors = HashSet::new();
    for row in rows {
        if out.len() >= want {
            break;
        }
        let uri: String = row.get(0);
        let fedi: String = row.get(1);
        let did: String = row.get(2);
        let handle: String = row.get(3);
        let text: String = row.get(4);
        let indexed: String = row.get(5);
        if !uri.starts_with("at://") || text.trim().is_empty() {
            continue;
        }
        let sort = super_parse_ts(&indexed);
        if sort < since || overlaps(&viewer.head, &uri, &fedi) {
            continue;
        }
        let did_l = did.to_ascii_lowercase();
        let profile = format!("https://bsky.app/profile/{did_l}");
        let handle_profile = format!("https://bsky.app/profile/{}", handle.to_ascii_lowercase());
        if viewer.following.contains(&did_l)
            || viewer.own_did.is_some_and(|own| own.eq_ignore_ascii_case(&did))
            || viewer.deprioritized.contains(&profile)
            || viewer.deprioritized.contains(&handle_profile)
            || viewer.deprioritized.contains(&did_l)
            || author_hidden(viewer.hidden, &did, &handle)
            || text_muted(&text, viewer.muted)
            || !authors.insert(did_l.clone())
        {
            continue;
        }
        let entry = ranked_bsky(&uri, &fedi, sort, true);
        out.push(Pick { row: entry, author: did, text });
    }
    Ok(out)
}

/// Rows already in the head, by id and object, so discovery never repeats one.
pub(crate) fn head_keys(ranked: &[Value]) -> HashSet<String> {
    let mut keys = HashSet::new();
    for row in ranked {
        for field in ["id", "o"] {
            if let Some(v) = row.get(field).and_then(Value::as_str) {
                let v = v.trim().trim_end_matches('/');
                if !v.is_empty() {
                    keys.insert(v.to_string());
                }
            }
        }
    }
    keys
}

fn overlaps(have: &HashSet<String>, id: &str, object: &str) -> bool {
    let id = id.trim().trim_end_matches('/');
    let object = object.trim().trim_end_matches('/');
    id.is_empty() || have.contains(id) || (!object.is_empty() && have.contains(object))
}

/// Reserve the first half for Fediverse, then fill from Bluesky and return
/// any shortfall to Fediverse. Only accepted IDs use slots or diversity keys.
/// Reuse the head index, including stored cross-network object identities.
pub(crate) fn select(
    want: usize,
    mut have: HashSet<String>,
    fedi: Vec<Pick>,
    bsky: Vec<Pick>,
) -> Vec<Pick> {
    let mut selected = Vec::with_capacity(want.min(fedi.len() + bsky.len()));
    let mut fedi = fedi.into_iter();
    let mut fill = |pool: &mut dyn Iterator<Item = Pick>, limit: usize| {
        while selected.len() < limit {
            let Some(pick) = pool.next() else { break };
            let key = |field: &str| pick.row.get(field).and_then(Value::as_str)
                .unwrap_or("").trim().trim_end_matches('/');
            let (id, object) = (key("id"), key("o"));
            if overlaps(&have, id, object) {
                continue;
            }
            have.insert(id.to_owned());
            if !object.is_empty() {
                have.insert(object.to_owned());
            }
            selected.push(pick);
        }
    };
    fill(&mut fedi, want.div_ceil(2));
    fill(&mut bsky.into_iter(), want);
    fill(&mut fedi, want);
    selected
}

/// Interleave the already deduplicated selection by placement time.
pub(crate) fn merge_selected(ranked: Vec<Value>, mut picks: Vec<Pick>) -> (Vec<Value>, usize) {
    let sort = |v: &Value| v.get("sort").and_then(Value::as_i64).unwrap_or(0);
    picks.sort_by_key(|p| std::cmp::Reverse(sort(&p.row)));
    let added = picks.len();
    if added == 0 {
        return (ranked, 0);
    }
    let mut out = Vec::with_capacity(ranked.len() + added);
    let mut queued = picks.into_iter().map(|p| p.row).peekable();
    for row in ranked {
        // Pinned/unsorted head rows (sort <= 0) keep their place at the end.
        while queued.peek().is_some_and(|q| sort(q) >= sort(&row) && sort(&row) > 0) {
            out.push(queued.next().unwrap());
        }
        out.push(row);
    }
    // Leftovers older than every sorted head row go before unsorted tail rows.
    let tail_start = out.iter().rposition(|r| sort(r) > 0).map(|i| i + 1).unwrap_or(0);
    let rest: Vec<Value> = queued.collect();
    out.splice(tail_start..tail_start, rest);
    (out, added)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn share_env_defaults_clamps_and_turns_off() {
        assert!((share_from_env(None) - DEFAULT_SHARE).abs() < 1e-9);
        assert!((share_from_env(Some("")) - DEFAULT_SHARE).abs() < 1e-9);
        assert!((share_from_env(Some("junk")) - DEFAULT_SHARE).abs() < 1e-9);
        assert_eq!(share_from_env(Some("0")), 0.0);
        assert_eq!(share_from_env(Some("0.9")), MAX_SHARE);
        assert_eq!(share_from_env(Some("-1")), 0.0);
        assert!((share_from_env(Some("0.25")) - 0.25).abs() < 1e-9);
    }

    #[test]
    fn target_makes_discovery_the_share_of_the_head() {
        assert_eq!(target(400, 1.0 / 3.0), 200);
        assert_eq!(target(0, 1.0 / 3.0), 0);
        assert_eq!(target(400, 0.0), 0);
        assert_eq!(target(10_000, 1.0 / 3.0), MAX_ADDED);
        let n = 300usize;
        let t = target(n, 1.0 / 3.0);
        let share = t as f64 / (n + t) as f64;
        assert!((share - 1.0 / 3.0).abs() < 0.01, "{share}");
    }

    #[test]
    fn window_follows_horizon_within_bounds() {
        let now = 1_000_000;
        assert_eq!(window_start(None, now), now - DEFAULT_WINDOW_SECS);
        assert_eq!(window_start(Some(now - 6 * 3600), now), now - 6 * 3600);
        assert_eq!(window_start(Some(now - 90 * 3600), now), now - MAX_WINDOW_SECS);
        assert_eq!(window_start(Some(now + 50), now), now);
    }

    #[test]
    fn split_halves_and_hands_over_shortfall() {
        let split = |want, f, b| {
            let pool = |prefix: &str, n: usize| (0..n)
                .map(|i| pick(&format!("{prefix}{i}"), "", 1)).collect();
            let picks = select(want, HashSet::new(), pool("f", f), pool("b", b));
            let nf = picks.iter().filter(|p| p.row["id"].as_str().unwrap().starts_with('f')).count();
            (nf, picks.len() - nf)
        };
        assert_eq!(split(200, 500, 500), (100, 100));
        assert_eq!(split(200, 30, 500), (30, 170));
        assert_eq!(split(200, 500, 10), (190, 10));
        assert_eq!(split(200, 20, 10), (20, 10));
        assert_eq!(split(5, 100, 100), (3, 2));
        assert_eq!(split(0, 100, 100), (0, 0));
    }

    fn row(id: &str, sort: i64) -> Value {
        json!({"k": "event", "id": id, "s": "fediverse", "sort": sort})
    }
    fn pick(id: &str, o: &str, sort: i64) -> Pick {
        let mut r = json!({"k": "event", "id": id, "s": "recommendation", "sort": sort});
        if !o.is_empty() {
            r["o"] = json!(o);
        }
        Pick { row: r, author: String::new(), text: String::new() }
    }

    #[test]
    fn mirrors_and_head_duplicates_do_not_spend_slots() {
        let head = vec![json!({"id":"1","o":"https://a/old/"})];
        let have = head_keys(&head);
        assert!(overlaps(&have, "at://did/old", "https://a/old"));
        let fedi = vec![pick("1", "", 9), pick("2", "https://a/new", 8),
                        pick("3", "", 7), pick("4", "", 6)];
        let bsky = vec![pick("at://did/old", "https://a/old", 8),
                        pick("at://did/mirror", "https://a/new/", 8),
                        pick("at://did/fresh", "", 5), pick("at://did/fresh", "", 4)];
        let chosen = select(4, have, fedi, bsky);
        let ids: Vec<_> = chosen.iter().map(|p| p.row["id"].as_str().unwrap()).collect();
        assert_eq!(ids, ["2", "3", "at://did/fresh", "4"]);
    }

    #[test]
    fn bluesky_can_replace_a_mirror_with_its_next_candidate() {
        let fedi = vec![pick("1", "https://a/1", 5)];
        let bsky = vec![pick("at://did/1", "https://a/1", 5), pick("at://did/2", "", 4)];
        let chosen = select(2, HashSet::new(), fedi, bsky);
        assert_eq!(chosen.len(), 2);
        assert_eq!(chosen[1].row["id"], "at://did/2");
    }

    #[test]
    fn merge_interleaves_by_time_and_skips_repeats() {
        let mut head = vec![row("a", 900), row("b", 700), row("c", 500)];
        head[1]["o"] = json!("https://x/notes/b");
        let chosen = select(
            5, head_keys(&head),
            vec![
                pick("p1", "", 800),
                pick("p2", "https://x/notes/b/", 750),
                pick("a", "", 600),
                pick("p3", "", 100),
                pick("p4", "", 950),
            ], vec![],
        );
        let (out, added) = merge_selected(head, chosen);
        let ids: Vec<&str> = out.iter().map(|r| r["id"].as_str().unwrap()).collect();
        assert_eq!(ids, vec!["p4", "a", "p1", "b", "c", "p3"]);
        assert_eq!(added, 3);
    }

    #[test]
    fn merge_keeps_unsorted_tail_last() {
        let head = vec![row("a", 900), row("pin", 0)];
        let (out, _) = merge_selected(head, vec![pick("old", "", 100)]);
        let ids: Vec<&str> = out.iter().map(|r| r["id"].as_str().unwrap()).collect();
        assert_eq!(ids, vec!["a", "old", "pin"]);
    }

    // Use session-local tables on a disposable PostgreSQL fixture. Each
    // network's best post is already in Home. Its author's next post must
    // remain eligible even when the requested pool size is only one.
    #[tokio::test]
    async fn head_twins_do_not_consume_author_slots() {
        let Ok(url) = std::env::var("LIBRARY_FIXTURE_DB") else { return };
        let db = crate::db::connect(&url).await.unwrap();
        db.batch_execute(
            "CREATE TEMP TABLE events (
                id bigint, type text, actor_id text, object_id text, summary text,
                created_at text, visibility text, action_taken text, host text,
                in_reply_to text, media_urls text
             );
             INSERT INTO events
             SELECT n, 'Create', 'https://a.test/u', 'https://a.test/' || n, 'hello',
                '2026-12-25T01:00:00+00:00', 'public', 'log', 'a.test', '', ''
             FROM generate_series(1,2) n;
             CREATE TEMP TABLE bsky_posts (
                bsky_uri text, author_did text, author_handle text, text text,
                indexed_at text, seen_at text, reply_parent text,
                like_count int, repost_count int, quote_count int
             );
             INSERT INTO bsky_posts
             SELECT 'at://did:plc:x/app.bsky.feed.post/' || n, 'did:plc:x', 'x.test',
                'hello', '2026-12-25T01:00:00+00:00', '2026-12-25T01:00:00+00:00',
                '', n, 0, 0 FROM generate_series(1,2) n;
             CREATE TEMP TABLE bsky_post_links (bsky_uri text, fediverse_id text);
             INSERT INTO bsky_post_links VALUES
                ('at://did:plc:x/app.bsky.feed.post/2', 'https://a.test/2/');"
        ).await.unwrap();
        let viewer = Viewer {
            head: head_keys(&[json!({"id":"2", "o":"https://a.test/2"})]),
            following: HashSet::new(),
            self_actor: "https://local.test/me",
            own_did: None,
            hidden: &hidden::HiddenSets::default(),
            deprioritized: &HashSet::new(),
            muted: &[],
        };
        let parse = |s: &str| chrono::DateTime::parse_from_rfc3339(s).unwrap().timestamp();
        let since = parse("2026-12-25T00:00:00+00:00");
        let f = fediverse(&db, &viewer, since, 1, parse, |_, _| false).await.unwrap();
        let b = bluesky(&db, &viewer, since, 1, parse, |_, _| false, |_, _, _| false).await.unwrap();
        assert_eq!(f[0].row["id"], "1");
        assert_eq!(b[0].row["id"], "at://did:plc:x/app.bsky.feed.post/1");
    }

    #[test]
    fn following_set_normalises_both_networks() {
        let s = following_set(&["https://m.example/users/A/".into()], &["did:plc:XYZ".into()]);
        assert!(s.contains("https://m.example/users/a"));
        assert!(s.contains("did:plc:xyz"));
    }
}
