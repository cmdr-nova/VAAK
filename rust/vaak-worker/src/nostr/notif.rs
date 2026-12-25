//! Nostr notifications: replies, mentions, reposts and likes aimed at a
//! linked npub, shown in the Notifications tab with the other networks.
//!
//! Read-only, like the rest of `nostr-sync`. Each run asks the user's write
//! relays and the fallback relays for kind 1 / 6 / 7 events that tag the
//! linked key (`#p`), since the last good read. What notifies:
//!  - a note from someone the user follows on Nostr (mention or reply);
//!  - a reply to one of the user's own notes, from anyone;
//!  - a repost or like of one of the user's notes, from anyone (Notifications
//!    groups repeated likes and reposts of one note like any other post's).
//!
//! Keys the user muted or hid, and admin-blocked keys, never notify. Kept
//! events are staged in `nostr_notifs` with their `mentions` row already
//! built, and `api/bin/nostr-notif-ingest.php` stores them through
//! `ap_mention_store` (badge, cache invalidation, push), so the PHP and Rust
//! notification lists both see them. Notes that notify, and the user's notes
//! they point at, are kept in `nostr_events` so Reply and Like work from the
//! notification card.
//!
//! Zaps (NIP-57 kind 9735 receipts) notify as "zapped your post · N sats"
//! when they check out (`zap::receipt`) and were signed by the user's own
//! Lightning provider. The zapper (the zap request's key) is the notifier.
//!
//! Follows: a kind 3 contact list that names the linked key is a follow.
//! Every edit of that list names the user again, so `nostr_followers`
//! remembers who already did and only the first list notifies ("followed
//! you", stored in `events` as action `nostr_follow` like a Bluesky follow).
//! The first read for a linked key fills `nostr_followers` without
//! notifying, so existing followers don't show up as new.

use std::collections::{HashMap, HashSet};
use std::time::Duration;

use anyhow::{Context, Result};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use tokio::time::Instant;
use tokio_postgres::Client;

use super::bech32;
use super::event::{self, Event};
use super::relay::{self, Query};
use super::sync::{self, Settings};
use super::zap;

const KINDS: [i64; 4] = [1, 6, 7, zap::RECEIPT_KIND];
/// How far back the first read for a newly linked key goes.
const FIRST_LOOKBACK_SECS: i64 = 3 * 86_400;
const OVERLAP_SECS: i64 = 900;
/// Only events this recent buzz the phone; older ones just show up.
const PUSH_WINDOW_SECS: i64 = 6 * 3600;
const RELAYS_PER_LINK: usize = 6;
const PER_LINK_LIMIT: i64 = 300;
const TARGET_LOOKUPS: usize = 200;
const INGEST_TIMEOUT: Duration = Duration::from_secs(90);
const VIEWER: &str = "https://njump.me/";
const FOLLOW_KIND: i64 = 3;
/// Contact lists naming the user per relay on the silent first read.
const FOLLOWER_SEED_LIMIT: i64 = 500;
/// New contact lists naming the user per relay on a normal read.
const FOLLOWER_LIMIT: i64 = 100;

/// `nostr_followers` and `nostr_follower_seed` exist (migration
/// 20261103_nostr_followers). Without them follows don't notify.
pub async fn followers_ready(db: &Client) -> bool {
    db.query_one(
        "SELECT to_regclass('nostr_followers') IS NOT NULL AND to_regclass('nostr_follower_seed') IS NOT NULL",
        &[],
    )
    .await
    .map(|r| r.get::<_, bool>(0))
    .unwrap_or(false)
}

pub async fn ready(db: &Client) -> bool {
    db.query_one("SELECT to_regclass('nostr_notifs') IS NOT NULL AND to_regclass('nostr_notif_state') IS NOT NULL", &[])
        .await
        .map(|r| r.get::<_, bool>(0))
        .unwrap_or(false)
}

/// Why `ev` (which tags `me`) should notify, as the note it is about:
/// the replied-to, reposted or liked note ("" for a plain mention).
/// `None` when it shouldn't notify.
fn notifies(ev: &Event, me: &str, followed: bool, mine: &dyn Fn(&str) -> bool) -> Option<String> {
    if ev.pubkey == me {
        return None;
    }
    match ev.kind {
        1 => {
            let (is_reply, parent, _) = ev.reply_info();
            let parent = if is_reply { parent } else { String::new() };
            (followed || (!parent.is_empty() && mine(&parent))).then_some(parent)
        }
        6 => {
            let (target, _) = ev.repost_target()?;
            mine(&target).then_some(target)
        }
        // NIP-25: "-" is a dislike; it never notifies.
        7 if ev.content.trim() != "-" => {
            let target = ev.reaction_target()?;
            mine(&target).then_some(target)
        }
        _ => None,
    }
}

pub fn actor_url(pubkey: &str) -> String {
    format!("{VIEWER}{}", bech32::npub(pubkey))
}

pub fn note_url(id: &str) -> String {
    format!("{VIEWER}{}", bech32::note(id))
}

/// Same key as PHP `ap_mention_interaction_object_id`, so a like is stored once.
fn interaction_object_id(target: &str, actor: &str, kind: &str) -> String {
    let hash = hex::encode(Sha256::digest(format!("{actor}|{target}|{kind}").as_bytes()));
    format!("{target}#{kind}-{}", &hash[..12])
}

/// A zap's `object_id`: the zapped note plus the sats, unique per receipt
/// (one person can zap a note twice). Notifications read the sats back.
fn zap_object_id(target: &str, actor: &str, receipt_id: &str, sats: i64) -> String {
    let hash = hex::encode(Sha256::digest(format!("{actor}|{target}|zap|{receipt_id}").as_bytes()));
    format!("{target}#zap-{sats}s{}", &hash[..12])
}

fn iso(ts: i64) -> String {
    chrono::DateTime::from_timestamp(ts, 0)
        .unwrap_or_else(chrono::Utc::now)
        .format("%Y-%m-%dT%H:%M:%S+00:00")
        .to_string()
}

/// The `mentions` row for a kept event. Likes and reposts carry the liked
/// note's text, like Bluesky ones do.
fn mention_row(ev: &Event, target: &str, target_text: &str) -> Value {
    let actor = actor_url(&ev.pubkey);
    let (activity, kind) = match ev.kind {
        6 => ("Announce", "reblog"),
        7 => ("Like", "like"),
        _ => ("Create", ""),
    };
    let (object_id, content, in_reply_to) = if kind.is_empty() {
        (note_url(&ev.id), ev.content.clone(), if target.is_empty() { String::new() } else { note_url(target) })
    } else {
        (interaction_object_id(&note_url(target), &actor, kind), target_text.to_string(), String::new())
    };
    json!({
        "activity_id": format!("nostr:{}", ev.id),
        "actor_id": actor,
        "object_id": object_id,
        "activity_type": activity,
        "type": if kind.is_empty() { "Note" } else { activity },
        "content": content.chars().take(2000).collect::<String>(),
        "in_reply_to": in_reply_to,
        "created_at": iso(ev.created_at),
    })
}

/// The staged row for a new follower. Ingest stores it in `events`
/// (action `nostr_follow`), not `mentions`, like other follows.
fn follow_row(ev: &Event) -> Value {
    json!({
        "activity_id": format!("nostr:{}", ev.id),
        "actor_id": actor_url(&ev.pubkey),
        "object_id": format!("nostr:follow:{}", ev.pubkey),
        "activity_type": "Follow",
        "type": "Follow",
        "content": "",
        "in_reply_to": "",
        "created_at": iso(ev.created_at),
    })
}

/// Newest contact list per author among `events` that name `me` (not
/// `me`'s own list).
fn follower_lists<'a>(events: &'a [Event], me: &str) -> HashMap<&'a str, &'a Event> {
    let mut out: HashMap<&str, &Event> = HashMap::new();
    for ev in events.iter().filter(|ev| ev.kind == FOLLOW_KIND && ev.pubkey != me) {
        if !ev.follow_list().iter().any(|pk| pk == me) {
            continue;
        }
        let slot = out.entry(ev.pubkey.as_str()).or_insert(ev);
        if ev.created_at > slot.created_at {
            *slot = ev;
        }
    }
    out
}

/// The `mentions` row for a checked zap receipt, typed like a like and
/// carrying the zapped note's text.
fn zap_row(ev: &Event, zap: &zap::Receipt, target_text: &str) -> Value {
    let actor = actor_url(&zap.sender);
    json!({
        "activity_id": format!("nostr:{}", ev.id),
        "actor_id": actor,
        "object_id": zap_object_id(&note_url(&zap.target), &actor, &ev.id, zap.msats / 1000),
        "activity_type": "Zap",
        "type": "Zap",
        "content": target_text.chars().take(2000).collect::<String>(),
        "in_reply_to": "",
        "created_at": iso(ev.created_at),
    })
}

struct Link {
    owner: i64,
    pubkey: String,
    since_at: i64,
    relays: Vec<String>,
}

#[derive(Default)]
pub struct Report {
    pub owners: usize,
    pub staged: u64,
    pub ingest: String,
}

async fn store_note(tx: &tokio_postgres::Transaction<'_>, ev: &Event, relay: &str, now: i64) -> Result<u64> {
    let (is_reply, parent, pks) = ev.reply_info();
    let tags = serde_json::to_value(&ev.tags).unwrap_or(Value::Array(Vec::new()));
    let kind = ev.kind as i32;
    tx.execute(
        "INSERT INTO nostr_events (id, pubkey, kind, created_at, content, tags, is_reply, reply_pubkeys, reply_to, relay, ingested_at)
         VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11) ON CONFLICT (id) DO NOTHING",
        &[&ev.id, &ev.pubkey, &kind, &ev.created_at, &ev.content, &tags, &is_reply, &pks, &parent, &relay, &now],
    )
    .await
    .context("nostr notif note")
}

pub async fn sync(db: &mut Client, s: &Settings, now: i64, deadline: Instant) -> Result<Report> {
    let mut report = Report::default();
    if !ready(db).await {
        report.ingest = "no-tables".into();
        return Ok(report);
    }
    let rows = db
        .query(
            "SELECT l.owner_user_id, l.pubkey, COALESCE(st.since_at, 0), COALESCE(p.write_relays, '[]'::jsonb)
             FROM nostr_links l JOIN ap_users u ON u.id = l.owner_user_id AND u.disabled_at IS NULL
             LEFT JOIN nostr_notif_state st ON st.owner_user_id = l.owner_user_id
             LEFT JOIN nostr_profiles p ON p.pubkey = l.pubkey",
            &[],
        )
        .await
        .context("nostr notif links")?;
    let links: Vec<Link> = rows
        .iter()
        .map(|r| {
            let listed: Value = r.get(3);
            let mut relays: Vec<String> = Vec::new();
            let own = listed.as_array().into_iter().flatten().filter_map(Value::as_str).filter_map(relay::normalize_relay_url);
            for url in own.chain(s.fallback_relays.iter().cloned()) {
                if !relays.contains(&url) && !s.skip.contains(&url) {
                    relays.push(url);
                }
            }
            relays.truncate(RELAYS_PER_LINK);
            Link { owner: r.get(0), pubkey: r.get(1), since_at: r.get(2), relays }
        })
        .filter(|l| event::is_hex64(&l.pubkey))
        .collect();
    report.owners = links.len();
    if links.is_empty() {
        return Ok(report);
    }
    // Owners whose followers were read once for their current key.
    let followers_on = followers_ready(db).await;
    let seeded: HashMap<i64, String> = if followers_on {
        db.query("SELECT owner_user_id, pubkey FROM nostr_follower_seed", &[])
            .await
            .context("nostr follower seeds")?
            .iter()
            .map(|r| (r.get(0), r.get(1)))
            .collect()
    } else {
        HashMap::new()
    };
    let needs_seed = |l: &Link| followers_on && seeded.get(&l.owner) != Some(&l.pubkey);

    // One `#p` query per linked key on each of its relays.
    let mut jobs: HashMap<String, Vec<Query>> = HashMap::new();
    for l in &links {
        let floor = now - FIRST_LOOKBACK_SECS;
        let since = if l.since_at > 0 { (l.since_at - OVERLAP_SECS).max(floor) } else { floor };
        for url in &l.relays {
            jobs.entry(url.clone()).or_default().push(Query::tagging(&l.pubkey, KINDS.to_vec(), since, PER_LINK_LIMIT));
            // Contact lists are large; ask for them on their own, every list
            // ever on the first read and only recent edits after that.
            if needs_seed(l) {
                jobs.entry(url.clone()).or_default().push(Query::tagging(&l.pubkey, vec![FOLLOW_KIND], 0, FOLLOWER_SEED_LIMIT));
            } else if followers_on {
                jobs.entry(url.clone()).or_default().push(Query::tagging(&l.pubkey, vec![FOLLOW_KIND], since, FOLLOWER_LIMIT));
            }
        }
    }
    let asked: HashMap<String, usize> = jobs.iter().map(|(url, qs)| (url.clone(), qs.len())).collect();
    let mut answered: HashSet<String> = HashSet::new();
    // Relays that finished every query, contact lists included.
    let mut answered_all: HashSet<String> = HashSet::new();
    let mut relay_of: HashMap<String, String> = HashMap::new();
    let mut raw = Vec::new();
    for (url, res) in sync::fan_out(db, s, jobs.into_iter().collect(), deadline).await {
        if let Ok(res) = res {
            if res.completed > 0 {
                answered.insert(url.clone());
            }
            if asked.get(&url).is_some_and(|n| res.completed >= *n) {
                answered_all.insert(url.clone());
            }
            for ev in res.events {
                relay_of.entry(ev.id.clone()).or_insert_with(|| url.clone());
                raw.push(ev);
            }
        }
    }
    let mut rejected = 0usize;
    let events = sync::verified(raw, now, &mut rejected);
    let tags_key = |ev: &Event, key: &str| ev.tags.iter().any(|t| t.first().map(String::as_str) == Some("p") && t.get(1).map(String::as_str) == Some(key));

    // Notes the events point at: stored ones first, the rest by id.
    let mut wanted: Vec<String> = Vec::new();
    for ev in &events {
        let target = match ev.kind {
            1 => Some(ev.reply_info()).filter(|r| r.0).map(|r| r.1),
            6 => ev.repost_target().map(|t| t.0),
            7 => ev.reaction_target(),
            zap::RECEIPT_KIND => ev.tags.iter().find(|t| t.first().map(String::as_str) == Some("e")).and_then(|t| t.get(1)).filter(|id| event::is_hex64(id)).cloned(),
            _ => None,
        };
        if let Some(t) = target.filter(|t| !wanted.contains(t)) {
            wanted.push(t);
        }
    }
    let mut targets: HashMap<String, (String, String)> = HashMap::new();
    if !wanted.is_empty() {
        for r in db.query("SELECT id, pubkey, content FROM nostr_events WHERE id = ANY($1)", &[&wanted]).await.context("nostr notif targets")? {
            targets.insert(r.get(0), (r.get(1), r.get(2)));
        }
    }
    let linked: HashSet<&str> = links.iter().map(|l| l.pubkey.as_str()).collect();
    let mut fetched: Vec<Event> = Vec::new();
    let missing: Vec<String> = wanted.iter().filter(|id| !targets.contains_key(*id)).take(TARGET_LOOKUPS).cloned().collect();
    if !missing.is_empty() && Instant::now() < deadline {
        let mut ask: Vec<String> = Vec::new();
        for url in links.iter().flat_map(|l| l.relays.iter()) {
            if !ask.contains(url) && ask.len() < RELAYS_PER_LINK {
                ask.push(url.clone());
            }
        }
        let query = vec![Query::by_ids(missing.clone(), vec![1])];
        let mut found = Vec::new();
        for (_, res) in sync::fan_out(db, s, ask.into_iter().map(|u| (u, query.clone())).collect(), deadline).await {
            if let Ok(res) = res {
                found.extend(res.events);
            }
        }
        // Only the linked users' own notes matter (a reply to someone else
        // notifies only when its author is followed, target or not).
        for ev in sync::verified(found, now, &mut rejected) {
            if ev.kind == 1 && missing.contains(&ev.id) && linked.contains(ev.pubkey.as_str()) {
                targets.insert(ev.id.clone(), (ev.pubkey.clone(), ev.content.clone()));
                fetched.push(ev);
            }
        }
    }

    // Policy errors must propagate before the staging transaction or cursor advance.
    let mut staged: Vec<(i64, &Event, String, String, Value, bool)> = Vec::new();
    let mut keep_targets: HashSet<String> = HashSet::new();
    for l in &links {
        let mine_events: Vec<&Event> = events.iter().filter(|ev| tags_key(ev, &l.pubkey)).collect();
        if mine_events.is_empty() {
            continue;
        }
        // A zap's notifier is the zapper; its receipt is signed by the
        // user's Lightning provider, which must be the one their profile names.
        let zaps: HashMap<&str, zap::Receipt> =
            mine_events.iter().filter_map(|ev| zap::receipt(ev, &l.pubkey).map(|z| (ev.id.as_str(), z))).collect();
        let provider = if zaps.is_empty() {
            String::new()
        } else {
            match zap::pay_info_for(db, &l.pubkey, now, zap::RECEIPT_MAX_AGE_SECS).await {
                Ok(Some((_, info))) if info.allows_nostr => info.zap_pubkey,
                Ok(_) => String::new(),
                Err(e) => {
                    tracing::debug!(owner = l.owner, error = %format!("{e:#}"), "nostr zap provider check failed");
                    String::new()
                }
            }
        };
        let actor_of = |ev: &Event| zaps.get(ev.id.as_str()).map(|z| z.sender.clone()).unwrap_or_else(|| ev.pubkey.clone());
        let authors: Vec<String> = mine_events.iter().map(|ev| actor_of(ev)).collect();
        let followed: HashSet<String> = db
            .query("SELECT pubkey FROM nostr_follows WHERE owner_user_id = $1 AND pubkey = ANY($2)", &[&l.owner, &authors])
            .await
            .context("nostr notif follows")?
            .iter()
            .map(|r| r.get(0))
            .collect();
        let hidden = super::moderation::hidden_keys(db, l.owner).await?;
        let mine = |id: &str| targets.get(id).is_some_and(|(pk, _)| pk == &l.pubkey);
        for ev in mine_events {
            let actor = actor_of(ev);
            if hidden.contains(&actor) {
                continue;
            }
            let push = l.since_at > 0 && ev.created_at >= now - PUSH_WINDOW_SECS;
            if ev.kind == zap::RECEIPT_KIND {
                let Some(z) = zaps.get(ev.id.as_str()) else { continue };
                if provider.is_empty() || ev.pubkey != provider || z.sender == l.pubkey || !mine(&z.target) {
                    continue;
                }
                let text = targets.get(&z.target).map(|(_, c)| c.as_str()).unwrap_or("");
                keep_targets.insert(z.target.clone());
                staged.push((l.owner, ev, actor, z.target.clone(), zap_row(ev, z, text), push));
                continue;
            }
            let Some(target) = notifies(ev, &l.pubkey, followed.contains(&ev.pubkey), &mine) else { continue };
            let text = targets.get(&target).map(|(_, c)| c.as_str()).unwrap_or("");
            if mine(&target) {
                keep_targets.insert(target.clone());
            }
            staged.push((l.owner, ev, actor, target.clone(), mention_row(ev, &target, text), push));
        }
    }

    // New followers: authors of contact lists naming the user that VAAK
    // hasn't seen name them before. The first read only remembers them.
    let mut followers: Vec<(i64, String)> = Vec::new();
    let mut seeds: Vec<&Link> = Vec::new();
    let mut follow_staged: Vec<(i64, &Event, Value, bool)> = Vec::new();
    let lists_by_link: Vec<(&Link, HashMap<&str, &Event>)> =
        if followers_on { links.iter().map(|l| (l, follower_lists(&events, &l.pubkey))).collect() } else { Vec::new() };
    for (l, lists) in &lists_by_link {
        let seed = needs_seed(l);
        if seed {
            // Only a complete read counts, or followers it missed would show
            // up as new the next time they edit their list.
            if l.relays.iter().any(|r| answered_all.contains(r)) {
                seeds.push(l);
            } else {
                continue;
            }
        }
        if lists.is_empty() {
            continue;
        }
        let authors: Vec<String> = lists.keys().map(|k| k.to_string()).collect();
        let known: HashSet<String> = db
            .query("SELECT pubkey FROM nostr_followers WHERE owner_user_id = $1 AND pubkey = ANY($2)", &[&l.owner, &authors])
            .await
            .context("nostr known followers")?
            .iter()
            .map(|r| r.get(0))
            .collect();
        let hidden = if seed { HashSet::new() } else { super::moderation::hidden_keys(db, l.owner).await? };
        for (author, ev) in lists {
            if known.contains(*author) {
                continue;
            }
            let notify = !seed && !hidden.contains(*author) && ev.created_at >= now - FIRST_LOOKBACK_SECS;
            followers.push((l.owner, author.to_string()));
            if notify {
                let push = ev.created_at >= now - PUSH_WINDOW_SECS;
                follow_staged.push((l.owner, ev, follow_row(ev), push));
            }
        }
    }

    let tx = db.transaction().await?;
    for (owner, pubkey) in &followers {
        tx.execute(
            "INSERT INTO nostr_followers (owner_user_id, pubkey, seen_at) VALUES ($1, $2, $3) ON CONFLICT DO NOTHING",
            &[owner, pubkey, &now],
        )
        .await
        .context("nostr follower")?;
    }
    for l in &seeds {
        tx.execute(
            "INSERT INTO nostr_follower_seed (owner_user_id, pubkey, seeded_at) VALUES ($1, $2, $3)
             ON CONFLICT (owner_user_id) DO UPDATE SET pubkey = EXCLUDED.pubkey, seeded_at = EXCLUDED.seeded_at",
            &[&l.owner, &l.pubkey, &now],
        )
        .await
        .context("nostr follower seed")?;
    }
    for (owner, ev, row, push) in &follow_staged {
        let kind = ev.kind as i32;
        report.staged += tx
            .execute(
                "INSERT INTO nostr_notifs (owner_user_id, event_id, kind, actor, target_id, created_at, mention, push)
                 VALUES ($1, $2, $3, $4, '', $5, $6, $7) ON CONFLICT (owner_user_id, event_id) DO NOTHING",
                &[owner, &ev.id, &kind, &ev.pubkey, &ev.created_at, row, push],
            )
            .await
            .context("nostr follow stage")?;
    }
    for ev in fetched.iter().filter(|ev| keep_targets.contains(&ev.id)) {
        store_note(&tx, ev, relay_of.get(&ev.id).map(String::as_str).unwrap_or(""), now).await?;
    }
    for (owner, ev, actor, target, row, push) in &staged {
        if ev.kind == 1 {
            store_note(&tx, ev, relay_of.get(&ev.id).map(String::as_str).unwrap_or(""), now).await?;
        }
        let kind = ev.kind as i32;
        report.staged += tx
            .execute(
                "INSERT INTO nostr_notifs (owner_user_id, event_id, kind, actor, target_id, created_at, mention, push)
                 VALUES ($1, $2, $3, $4, $5, $6, $7, $8) ON CONFLICT (owner_user_id, event_id) DO NOTHING",
                &[owner, &ev.id, &kind, actor, target, &ev.created_at, row, push],
            )
            .await
            .context("nostr notif stage")?;
    }
    // Move a key's window forward only when one of its relays answered.
    for l in links.iter().filter(|l| l.relays.iter().any(|r| answered.contains(r))) {
        tx.execute(
            "INSERT INTO nostr_notif_state (owner_user_id, since_at) VALUES ($1, $2)
             ON CONFLICT (owner_user_id) DO UPDATE SET since_at = EXCLUDED.since_at",
            &[&l.owner, &now],
        )
        .await?;
    }
    tx.commit().await?;

    if Instant::now() < deadline {
        fetch_missing_profiles(db, s, now, deadline).await?;
    }
    report.ingest = ingest(db).await;
    Ok(report)
}

/// Names and avatars for people who notified and aren't followed (followed
/// keys get theirs from the followee pass).
async fn fetch_missing_profiles(db: &Client, s: &Settings, now: i64, deadline: Instant) -> Result<()> {
    let keys: Vec<String> = db
        .query(
            "SELECT DISTINCT n.actor FROM nostr_notifs n LEFT JOIN nostr_profiles p ON p.pubkey = n.actor
             WHERE p.pubkey IS NULL LIMIT 200",
            &[],
        )
        .await
        .context("nostr notif profiles")?
        .iter()
        .map(|r| r.get::<_, String>(0))
        .filter(|k| event::is_hex64(k))
        .collect();
    if keys.is_empty() {
        return Ok(());
    }
    let query = vec![Query::new(keys.clone(), vec![0, 10002], None, (keys.len() as i64 * 3).max(20))];
    let jobs = s.index_relays.iter().map(|r| (r.clone(), query.clone())).collect();
    let mut all = Vec::new();
    for (_, res) in sync::fan_out(db, s, jobs, deadline).await {
        if let Ok(res) = res {
            all.extend(res.events);
        }
    }
    let mut rejected = 0usize;
    let newest = relay::newest_by_author_kind(sync::verified(all, now, &mut rejected));
    for key in &keys {
        sync::upsert_meta(db, key, newest.get(&(key.clone(), 0)), newest.get(&(key.clone(), 10002)), now).await?;
    }
    Ok(())
}

/// Hand staged rows to PHP (`ap_mention_store`). A failure leaves them
/// staged for the next run.
async fn ingest(db: &Client) -> String {
    let pending: i64 = match db.query_one("SELECT COUNT(*) FROM nostr_notifs WHERE ingested_at = 0", &[]).await {
        Ok(r) => r.get(0),
        Err(e) => return format!("error:{e}"),
    };
    if pending == 0 {
        return "0".into();
    }
    let php = std::env::var("VAAK_PHP_BIN").unwrap_or_else(|_| "/usr/bin/php".to_string());
    let root = std::env::var("VAAK_API_ROOT").unwrap_or_else(|_| "/srv/mkultra/html/api".to_string());
    let mut cmd = tokio::process::Command::new(php);
    cmd.arg(format!("{root}/bin/nostr-notif-ingest.php"))
        .env("AP_DB_DSN", std::env::var("AP_DB_DSN").unwrap_or_else(|_| "pgsql:dbname=novalandia".to_string()))
        .stdin(std::process::Stdio::null())
        .stdout(std::process::Stdio::piped())
        .stderr(std::process::Stdio::piped());
    let budget = crate::php_child::Budget::from_env(
        "nostr-notif-ingest",
        Some("VAAK_NOSTR_INGEST_TIMEOUT_SECS"),
        INGEST_TIMEOUT.as_secs(),
        false,
    );
    match crate::php_child::output_bounded(&mut cmd, budget).await {
        Ok(out) if out.status.success() => String::from_utf8_lossy(&out.stdout).lines().last().unwrap_or("").trim().to_string(),
        Ok(out) => {
            let err = String::from_utf8_lossy(&out.stderr);
            tracing::warn!(pending, stderr = %err.trim(), "nostr notif ingest failed");
            format!("failed:{pending}")
        }
        Err(e) if crate::php_child::TimeoutExceeded::is(&e) => format!("timeout:{pending}"),
        Err(e) => {
            tracing::warn!(pending, error = %e, "nostr notif ingest did not start");
            format!("failed:{pending}")
        }
    }
}

/// Clean-up clauses for `nostr_events` (`e`): notes that notified, and the
/// user's notes they point at, stay while their notification row does.
pub const KEPT_SQL: &str =
    "EXISTS (SELECT 1 FROM nostr_notifs n WHERE n.event_id = e.id OR n.target_id = e.id)";

pub async fn cleanup(db: &Client, cutoff: i64) -> u64 {
    if !ready(db).await {
        return 0;
    }
    db.execute(
        "DELETE FROM nostr_notifs n WHERE n.created_at < $1
           OR NOT EXISTS (SELECT 1 FROM nostr_links l WHERE l.owner_user_id = n.owner_user_id)",
        &[&cutoff],
    )
    .await
    .unwrap_or(0)
        + db
            .execute("DELETE FROM nostr_notif_state st WHERE NOT EXISTS (SELECT 1 FROM nostr_links l WHERE l.owner_user_id = st.owner_user_id)", &[])
            .await
            .unwrap_or(0)
}

/// The hex key in a `https://njump.me/npub1…` actor URL.
pub fn actor_key(url: &str) -> Option<String> {
    let rest = url.trim_end_matches('/').strip_prefix(VIEWER)?;
    bech32::decode_entity(rest).filter(|(hrp, _)| hrp == "npub").map(|(_, hex)| hex)
}

/// The hex id in a `https://njump.me/note1…` URL (an interaction suffix is
/// already stripped by `notif::mention_target_object_id`).
pub fn note_key(url: &str) -> Option<String> {
    let rest = url.trim_end_matches('/').strip_prefix(VIEWER)?;
    bech32::decode_entity(rest).filter(|(hrp, _)| hrp == "note").map(|(_, hex)| hex)
}

// Raw rows and warm entities share this check with the unread badge.
// Only the sender fields identify the notifier, never a post's author.
fn sender_npub(e: &Value) -> Option<&str> {
    let account = e.get("account");
    [e.get("actor_id"), e.get("row").and_then(|r| r.get("actor_id")),
     account.and_then(|a| a.get("uri")), account.and_then(|a| a.get("url"))]
        .into_iter().flatten().filter_map(Value::as_str)
        .find_map(|uri| {
            let raw = uri.strip_prefix(VIEWER).or_else(|| uri.strip_prefix("nostr:"))?;
            raw.starts_with("npub1").then(|| raw.trim_end_matches('/'))
        })
}

fn sender_key(e: &Value) -> Option<String> {
    let (kind, key) = bech32::decode_entity(sender_npub(e)?)?;
    (kind == "npub").then_some(key)
}

fn is_follow(e: &Value) -> bool {
    e.get("type").and_then(Value::as_str) == Some("follow") && sender_npub(e).is_some()
}

fn is_nostr(e: &Value) -> bool {
    e.get("status").is_some_and(super::moderation::contains_nostr)
        || e.get("activity_id").and_then(Value::as_str).is_some_and(|id| id.starts_with("nostr:"))
        || sender_npub(e).is_some()
}

pub(crate) async fn filter_senders(db: &Client, owner: i64, entities: &mut Vec<Value>) -> Option<HashSet<String>> {
    if !entities.iter().any(is_nostr) { return None; }
    match super::moderation::hidden_keys(db, owner).await {
        Ok(hidden) => {
            entities.retain(|e| {
                if sender_npub(e).is_some() && sender_key(e).is_none_or(|k| hidden.contains(&k)) {
                    return false;
                }
                !e.get("status").is_some_and(|st| super::moderation::card_hidden(st, &hidden))
            });
            Some(hidden)
        }
        Err(error) => {
            tracing::warn!(owner, %error, "Nostr policy unavailable, omitting Nostr notifications");
            entities.retain(|e| !is_nostr(e));
            None
        }
    }
}

/// Paint Nostr cards and profiles without changing notification IDs.
pub async fn dress_entities(db: &Client, owner: i64, entities: &mut Vec<Value>) {
    let Some(hidden) = filter_senders(db, owner, entities).await else { return; };
    let actor_of = sender_key;
    // Follow back on Nostr reads the viewer's contact list, like card menus.
    let followers: Vec<String> = entities.iter().filter(|e| is_follow(e)).filter_map(actor_of).collect();
    let followed_back: HashSet<String> = if followers.is_empty() {
        HashSet::new()
    } else {
        db.query("SELECT pubkey FROM nostr_follows WHERE owner_user_id = $1 AND pubkey = ANY($2)", &[&owner, &followers])
            .await
            .map(|rows| rows.iter().map(|r| r.get(0)).collect())
            .unwrap_or_default()
    };
    let linked = !followers.is_empty() && super::act::linked_pubkey(db, owner).await.ok().flatten().is_some();
    for e in entities.iter_mut().filter(|e| is_follow(e)) {
        if let Some(key) = actor_of(e) {
            e["account"]["vaak_nostr_pubkey"] = json!(key);
            e["account"]["vaak_nostr_following"] = json!(followed_back.contains(&key));
            e["account"]["vaak_nostr_can_follow"] = json!(linked);
        }
    }
    let ids: Vec<String> = entities
        .iter()
        .filter(|e| is_nostr(e))
        .filter_map(|e| e["status"].get("vaak_nostr_event_id").and_then(Value::as_str).map(str::to_string))
        .collect();
    let rows = super::home::fetch_rows(db, &ids).await.unwrap_or_default();
    let mut painted: Vec<Value> = ids.iter().filter_map(|id| rows.get(id)).map(super::render::materialize).collect();
    super::share::attach_quotes(db, &mut painted).await;
    let painted: HashMap<String, Value> = painted
        .into_iter()
        .filter_map(|v| Some((v.get("vaak_nostr_event_id")?.as_str()?.to_string(), v)))
        .collect();
    let actors: Vec<String> = entities.iter().filter(|e| is_nostr(e)).filter_map(actor_of).collect();
    let profiles: HashMap<String, Value> = match db
        .query(
            "SELECT pubkey, name, display_name, picture, nip05 FROM nostr_profiles WHERE pubkey = ANY($1)",
            &[&actors],
        )
        .await
    {
        Ok(rows) => rows
            .iter()
            .map(|r| {
                let row = super::render::NostrRow {
                    pubkey: r.get(0),
                    name: r.get(1),
                    display_name: r.get(2),
                    picture: r.get(3),
                    nip05: r.get(4),
                    ..Default::default()
                };
                (row.pubkey.clone(), super::render::account(&row))
            })
            .collect(),
        Err(_) => HashMap::new(),
    };
    for e in entities.iter_mut().filter(|e| is_nostr(e)) {
        // uri becomes nostr:npub… like Home's Nostr cards, so no in-app
        // fediverse profile link is painted for a Nostr key.
        if let Some(key) = actor_of(e) {
            match profiles.get(&key) {
                Some(acct) => overlay(&mut e["account"], acct, &["username", "acct", "display_name", "avatar", "avatar_static", "url", "uri", "note"]),
                None => e["account"]["uri"] = json!(format!("nostr:{}", bech32::npub(&key))),
            }
        }
        let id = e["status"].get("vaak_nostr_event_id").and_then(Value::as_str).unwrap_or("").to_string();
        if let Some(card) = painted.get(&id) {
            overlay(
                &mut e["status"],
                card,
                &[
                    "created_at", "content", "media_attachments", "sensitive", "spoiler_text", "url", "uri", "account",
                    "application", "vaak_nostr_pubkey", "vaak_nostr_quote_id", "quote", "card",
                ],
            );
        }
    }
    // Hydration can introduce a quoted author after the sender check.
    entities.retain(|e| !e.get("status").is_some_and(|st| super::moderation::card_hidden(st, &hidden)));
}

fn overlay(into: &mut Value, from: &Value, keys: &[&str]) {
    for key in keys {
        if let Some(v) = from.get(*key) {
            into[*key] = v.clone();
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::nostr::event::tests::signed;

    fn tag(parts: &[&str]) -> Vec<String> {
        parts.iter().map(|s| s.to_string()).collect()
    }

    #[test]
    fn who_notifies() {
        let me = signed(1, 10, 1, vec![], "mine");
        let mine_note = me.id.clone();
        let other = "e".repeat(64);
        let p = tag(&["p", &me.pubkey]);
        let is_mine = |id: &str| id == mine_note;
        let mention = signed(2, 20, 1, vec![p.clone()], "hi @me");
        let reply = signed(2, 20, 1, vec![tag(&["e", &mine_note, "", "reply"]), p.clone()], "re");
        let thread_reply = signed(2, 20, 1, vec![tag(&["e", &other, "", "reply"]), p.clone()], "re other");
        // Followed: mentions and replies of any kind.
        assert_eq!(notifies(&mention, &me.pubkey, true, &is_mine), Some(String::new()));
        assert_eq!(notifies(&thread_reply, &me.pubkey, true, &is_mine), Some(other.clone()));
        // Not followed: only replies to my notes.
        assert_eq!(notifies(&mention, &me.pubkey, false, &is_mine), None);
        assert_eq!(notifies(&thread_reply, &me.pubkey, false, &is_mine), None);
        assert_eq!(notifies(&reply, &me.pubkey, false, &is_mine), Some(mine_note.clone()));
        // Likes and reposts: anyone, my notes only, no dislikes.
        let like = signed(2, 20, 7, vec![tag(&["e", &mine_note]), p.clone()], "+");
        let dislike = signed(2, 20, 7, vec![tag(&["e", &mine_note]), p.clone()], "-");
        let like_other = signed(2, 20, 7, vec![tag(&["e", &other]), p.clone()], "🔥");
        let repost = signed(2, 20, 6, vec![tag(&["e", &mine_note]), p.clone()], "");
        assert_eq!(notifies(&like, &me.pubkey, true, &is_mine), Some(mine_note.clone()));
        assert_eq!(notifies(&like, &me.pubkey, false, &is_mine), Some(mine_note.clone()));
        assert_eq!(notifies(&repost, &me.pubkey, false, &is_mine), Some(mine_note.clone()));
        assert_eq!(notifies(&like_other, &me.pubkey, false, &is_mine), None);
        assert_eq!(notifies(&dislike, &me.pubkey, true, &is_mine), None);
        assert_eq!(notifies(&like_other, &me.pubkey, true, &is_mine), None);
        assert_eq!(notifies(&repost, &me.pubkey, true, &is_mine), Some(mine_note.clone()));
        // My own events never notify me.
        let own_reply = signed(1, 30, 1, vec![tag(&["e", &mine_note, "", "reply"]), p], "self");
        assert_eq!(notifies(&own_reply, &me.pubkey, true, &is_mine), None);
    }

    #[test]
    fn follower_lists_keep_the_newest_list_naming_me() {
        let me = signed(1, 10, 0, vec![], "");
        let p = tag(&["p", &me.pubkey]);
        let other = tag(&["p", &"b".repeat(64)]);
        let older = signed(2, 100, 3, vec![p.clone()], "");
        let newer = signed(2, 200, 3, vec![other.clone(), p.clone()], "");
        let not_me = signed(3, 150, 3, vec![other.clone()], "");
        let note = signed(4, 150, 1, vec![p.clone()], "hi");
        let mine = signed(1, 150, 3, vec![p.clone()], "");
        let events = vec![older.clone(), newer.clone(), not_me, note, mine];
        let lists = follower_lists(&events, &me.pubkey);
        assert_eq!(lists.len(), 1, "only kind 3 lists by others that name me");
        assert_eq!(lists.get(older.pubkey.as_str()).map(|e| e.id.as_str()), Some(newer.id.as_str()));
        let row = follow_row(&newer);
        assert_eq!(row["activity_type"], "Follow");
        assert_eq!(row["actor_id"], actor_url(&newer.pubkey));
        assert_eq!(row["object_id"], format!("nostr:follow:{}", newer.pubkey));
        assert_eq!(row["activity_id"], format!("nostr:{}", newer.id));
    }

    #[test]
    fn mention_rows_match_the_php_shape() {
        let target = "a".repeat(64);
        let reply = signed(2, 1_800_000_000, 1, vec![tag(&["e", &target, "", "reply"])], "nice");
        let row = mention_row(&reply, &target, "");
        assert_eq!(row["activity_type"], "Create");
        assert_eq!(row["type"], "Note");
        assert_eq!(row["object_id"], note_url(&reply.id));
        assert_eq!(row["in_reply_to"], note_url(&target));
        assert_eq!(row["actor_id"], actor_url(&reply.pubkey));
        assert_eq!(row["activity_id"], format!("nostr:{}", reply.id));
        assert_eq!(row["created_at"], "2027-01-15T08:00:00+00:00");
        let like = signed(2, 1_800_000_000, 7, vec![tag(&["e", &target])], "+");
        let row = mention_row(&like, &target, "my note");
        assert_eq!(row["activity_type"], "Like");
        assert_eq!(row["content"], "my note");
        let object = row["object_id"].as_str().unwrap();
        assert!(object.starts_with(&format!("{}#like-", note_url(&target))));
        // sha256("actor|target|like")[..12], as in PHP.
        let expect = hex::encode(Sha256::digest(format!("{}|{}|like", actor_url(&like.pubkey), note_url(&target)).as_bytes()));
        assert!(object.ends_with(&expect[..12]));
        assert_eq!(note_key(&note_url(&target)), Some(target));
        assert_eq!(actor_key(&actor_url(&like.pubkey)), Some(like.pubkey.clone()));
        let repost = signed(2, 1, 6, vec![tag(&["e", &"b".repeat(64)])], "");
        assert_eq!(mention_row(&repost, &"b".repeat(64), "x")["type"], "Announce");
    }
}
