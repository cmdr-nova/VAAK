//! Nostr actions sent in the background (likes, reposts, quotes, replies,
//! crossposts, deletes, reports): `act::publish` checks the signed event,
//! answers the page at once, and relays it from a spawned task.
//!
//! Each send has a row in `nostr_outbox` (api/migrations/
//! 20261220_nostr_outbox_postgres.sql) while it is out. Accepted: the row
//! goes. No relay took it: the row stays `failed` with the relays' answers.
//! A relay took it but VAAK couldn't write the like/share/etc. here: the row
//! stays `unrecorded` (with the relay), and its Try again redoes only that
//! local write (`recording`), so VAAK never drifts from what Nostr holds.
//! and Notifications shows it with the background-save failure notices
//! (Try again, Dismiss; api/ap-bg-saves.php, vaak-24.js). A row still `sending` after
//! STALE_SENDING_SECS (the worker restarted mid-send) counts as failed.
//!
//! Retry re-sends the same signed event, at most MAX_ATTEMPTS sends in all
//! and once per RETRY_GAP_SECS. Problems with the signer, the bunker or the
//! linked npub never get here: they are refused before anything is queued.

use anyhow::{Context, Result};
use serde_json::{json, Value};
use tokio_postgres::Client;

use super::act::Pending;
use super::event::Event;
use crate::config::Config;

pub const MAX_ATTEMPTS: i32 = 5;
pub const RETRY_GAP_SECS: i64 = 30;
pub const STALE_SENDING_SECS: i64 = 120;
/// Failed rows nobody retried or dismissed go after a week.
const KEEP_SECS: i64 = 7 * 86_400;
const MAX_ERROR_CHARS: usize = 600;

/// False until the migration ran: `publish` then stays in the foreground.
pub async fn available(db: &Client) -> bool {
    match db.query_one("SELECT to_regclass('public.nostr_outbox') IS NOT NULL", &[]).await {
        Ok(row) => row.get::<_, bool>(0),
        Err(_) => false,
    }
}

pub async fn insert_sending(db: &Client, owner: i64, pending: &Pending, ev: &Event, now: i64) -> Result<()> {
    let _ = db
        .execute("DELETE FROM nostr_outbox WHERE updated_at < $1", &[&(now - KEEP_SECS)])
        .await;
    db.execute(
        "INSERT INTO nostr_outbox (owner_user_id, event_id, purpose, target, event_json, pending_json, status, attempts, last_error, created_at, updated_at)
         VALUES ($1, $2, $3, $4, $5, $6, 'sending', 1, '', $7, $7)
         ON CONFLICT (owner_user_id, event_id) DO UPDATE SET status = 'sending', updated_at = EXCLUDED.updated_at",
        &[&owner, &ev.id, &pending.purpose, &pending.target, &serde_json::to_value(ev)?, &serde_json::to_value(pending)?, &now],
    )
    .await
    .context("nostr outbox insert")?;
    Ok(())
}

/// Short, readable summary of why no relay took it.
pub fn error_summary(problems: &[String]) -> String {
    let joined = if problems.is_empty() { "No relay answered.".to_string() } else { problems.join(" | ") };
    if joined.chars().count() > MAX_ERROR_CHARS {
        joined.chars().take(MAX_ERROR_CHARS).collect::<String>() + "…"
    } else {
        joined
    }
}

pub async fn mark_unrecorded(db: &Client, owner: i64, event_id: &str, accepted_by: &str, error: &str, now: i64) {
    let why: String = format!("A relay took it, but VAAK couldn't save it here: {error}").chars().take(MAX_ERROR_CHARS).collect();
    let r = db
        .execute(
            "UPDATE nostr_outbox SET status = 'unrecorded', accepted_by = $3, last_error = $4, updated_at = $5 WHERE owner_user_id = $1 AND event_id = $2",
            &[&owner, &event_id, &accepted_by, &why, &now],
        )
        .await;
    if let Err(e) = r {
        tracing::warn!(owner, error = %e, "nostr outbox mark unrecorded");
    }
}

pub async fn mark_failed(db: &Client, owner: i64, event_id: &str, problems: &[String], now: i64) {
    let r = db
        .execute(
            "UPDATE nostr_outbox SET status = 'failed', last_error = $3, updated_at = $4 WHERE owner_user_id = $1 AND event_id = $2",
            &[&owner, &event_id, &error_summary(problems), &now],
        )
        .await;
    if let Err(e) = r {
        tracing::warn!(owner, error = %e, "nostr outbox mark failed");
    }
}

/// Removes the row once a relay took it.
pub async fn finish(db: &Client, owner: i64, event_id: &str) {
    if let Err(e) = db.execute("DELETE FROM nostr_outbox WHERE owner_user_id = $1 AND event_id = $2", &[&owner, &event_id]).await {
        tracing::warn!(owner, error = %e, "nostr outbox finish");
    }
}

/// Why a Retry can't go now, or None when it can. `sending` and
/// `recording` rows older than STALE_SENDING_SECS lost their worker.
pub fn retry_refusal(status: &str, attempts: i32, updated_at: i64, now: i64) -> Option<String> {
    let busy = matches!(status, "sending" | "recording");
    let stale = busy && now - updated_at >= STALE_SENDING_SECS;
    if busy && !stale {
        return Some(if status == "recording" { "It's still being saved." } else { "It's still sending." }.into());
    }
    if !matches!(status, "failed" | "unrecorded") && !stale {
        return Some("That action is gone.".into());
    }
    if attempts >= MAX_ATTEMPTS {
        return Some(format!("VAAK already tried {MAX_ATTEMPTS} times. Dismiss it and do it again from the post."));
    }
    let wait = RETRY_GAP_SECS - (now - updated_at);
    if wait > 0 {
        return Some(format!("Wait {wait} s before trying again."));
    }
    None
}

/// The relay already took an `unrecorded` (or stale `recording`) row: its
/// Try again only redoes the local write.
pub fn retry_records_only(status: &str) -> bool {
    matches!(status, "unrecorded" | "recording")
}

/// Notifications > Retry: send the same signed event again in the background.
pub async fn retry(cfg: &Config, owner: i64, event_id: &str) -> Result<Value> {
    let refuse = |e: &str| Ok(json!({"ok": false, "error": e}));
    if !super::event::is_hex64(event_id) {
        return refuse("Unknown Nostr action.");
    }
    let db = crate::db::connect(&cfg.database_url).await?;
    if !available(&db).await {
        return refuse("Unknown Nostr action.");
    }
    let now = chrono::Utc::now().timestamp();
    let Some(row) = db
        .query_opt(
            "SELECT status, attempts, updated_at, event_json, pending_json, accepted_by FROM nostr_outbox WHERE owner_user_id = $1 AND event_id = $2",
            &[&owner, &event_id],
        )
        .await
        .context("nostr outbox read")?
    else {
        return refuse("That action is gone.");
    };
    let status: String = row.get(0);
    let accepted_by: String = row.get(5);
    let records_only = retry_records_only(&status);
    let attempts: i32 = row.get(1);
    let updated_at: i64 = row.get(2);
    if let Some(why) = retry_refusal(&status, attempts, updated_at, now) {
        return refuse(&why);
    }
    let (Ok(ev), Ok(pending)) = (serde_json::from_value::<Event>(row.get(3)), serde_json::from_value::<Pending>(row.get(4))) else {
        return refuse("That action can't be sent again.");
    };
    // The same key still has to be linked: a changed npub can't be sent for.
    let linked = super::act::linked_pubkey(&db, owner).await?;
    if linked.as_ref().map(|(pk, _, _)| pk.as_str()) != Some(ev.pubkey.as_str()) {
        return refuse("The npub linked in Settings > Profile changed. Dismiss this and do it again from the post.");
    }
    // Claim the row: two quick taps on Retry send it once.
    let claimed = db
        .execute(
            "UPDATE nostr_outbox SET status = $6, attempts = attempts + 1, updated_at = $3
             WHERE owner_user_id = $1 AND event_id = $2 AND attempts = $4 AND updated_at = $5",
            &[&owner, &event_id, &now, &attempts, &updated_at, &(if records_only { "recording" } else { "sending" })],
        )
        .await
        .context("nostr outbox claim")?;
    if claimed != 1 {
        return refuse("It's already being sent again.");
    }
    let purpose = pending.purpose.clone();
    let cfg2 = cfg.clone();
    tokio::spawn(async move {
        if records_only {
            match crate::db::connect(&cfg2.database_url).await {
                Ok(db) => super::act::record_in_background(&db, owner, &pending, &ev, &accepted_by).await,
                Err(e) => tracing::warn!(owner, error = %format!("{e:#}"), "nostr record retry: no database"),
            }
        } else {
            super::act::deliver_in_background(cfg2, owner, pending, ev).await;
        }
    });
    tracing::info!(owner, purpose = %purpose, attempt = attempts + 1, records_only, "nostr publish retry queued");
    Ok(json!({"ok": true, "queued": true, "records_only": records_only, "attempt": attempts + 1, "max": MAX_ATTEMPTS}))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn retry_waits_between_tries_and_stops_at_five() {
        assert_eq!(retry_refusal("failed", 1, 1000, 1000 + RETRY_GAP_SECS), None);
        assert!(retry_refusal("failed", 1, 1000, 1010).unwrap().starts_with("Wait 20 s"));
        assert!(retry_refusal("failed", MAX_ATTEMPTS, 0, 10_000).unwrap().contains("5 times"));
        assert_eq!(retry_refusal("failed", MAX_ATTEMPTS - 1, 0, 10_000), None);
    }

    #[test]
    fn a_send_in_flight_is_not_retried_until_it_goes_stale() {
        assert_eq!(retry_refusal("sending", 1, 1000, 1010).as_deref(), Some("It's still sending."));
        assert_eq!(retry_refusal("sending", 1, 1000, 1000 + STALE_SENDING_SECS), None);
        assert_eq!(retry_refusal("sent", 1, 1000, 1010).as_deref(), Some("That action is gone."));
    }

    #[test]
    fn unrecorded_rows_retry_only_the_local_write() {
        assert_eq!(retry_refusal("unrecorded", 1, 1000, 1000 + RETRY_GAP_SECS), None);
        assert!(retry_records_only("unrecorded"));
        assert!(!retry_records_only("failed"));
        assert_eq!(retry_refusal("recording", 2, 1000, 1010).as_deref(), Some("It's still being saved."));
        assert_eq!(retry_refusal("recording", 2, 1000, 1000 + STALE_SENDING_SECS), None);
        assert!(retry_records_only("recording"));
    }

    #[test]
    fn error_summary_is_short() {
        assert_eq!(error_summary(&[]), "No relay answered.");
        let long: Vec<String> = (0..100).map(|i| format!("wss://relay{i}.example: deadline")).collect();
        let s = error_summary(&long);
        assert!(s.chars().count() <= MAX_ERROR_CHARS + 1 && s.ends_with('…'));
    }

    /// Against a real Postgres with the migration applied:
    /// NOSTR_OUTBOX_TEST_DATABASE_URL=postgres://… cargo test outbox_rows_live -- --ignored
    #[tokio::test]
    #[ignore]
    async fn outbox_rows_live() {
        let Ok(url) = std::env::var("NOSTR_OUTBOX_TEST_DATABASE_URL") else { return };
        let db = crate::db::connect(&url).await.unwrap();
        assert!(available(&db).await);
        let owner = 900_000 + i64::from(std::process::id() % 1000);
        let ev = Event { id: "e".repeat(64), pubkey: "f".repeat(64), created_at: 1, kind: 7, tags: vec![], content: "+".into(), sig: String::new() };
        let pending = Pending {
            purpose: "like".into(),
            target: "1".repeat(64),
            kind: 7,
            tags: vec![],
            content: Some("+".into()),
            suffix: None,
            base: None,
            relays: vec!["wss://relay.example".into()],
            zap: None,
        };
        let now = chrono::Utc::now().timestamp();
        insert_sending(&db, owner, &pending, &ev, now).await.unwrap();
        mark_failed(&db, owner, &ev.id, &["wss://relay.example: deadline".into()], now).await;
        let row = db
            .query_one("SELECT status, attempts, last_error, pending_json FROM nostr_outbox WHERE owner_user_id = $1 AND event_id = $2", &[&owner, &ev.id])
            .await
            .unwrap();
        assert_eq!(row.get::<_, String>(0), "failed");
        assert_eq!(row.get::<_, i32>(1), 1);
        assert!(row.get::<_, String>(2).contains("deadline"));
        let back: Pending = serde_json::from_value(row.get(3)).unwrap();
        assert_eq!(back, pending);
        mark_unrecorded(&db, owner, &ev.id, "wss://relay.example", "db down", now).await;
        let row = db
            .query_one("SELECT status, accepted_by, last_error FROM nostr_outbox WHERE owner_user_id = $1 AND event_id = $2", &[&owner, &ev.id])
            .await
            .unwrap();
        assert_eq!(row.get::<_, String>(0), "unrecorded");
        assert_eq!(row.get::<_, String>(1), "wss://relay.example");
        assert!(row.get::<_, String>(2).contains("couldn't save it here"));
        finish(&db, owner, &ev.id).await;
        let left = db.query_opt("SELECT 1 FROM nostr_outbox WHERE owner_user_id = $1", &[&owner]).await.unwrap();
        assert!(left.is_none());
    }
}
