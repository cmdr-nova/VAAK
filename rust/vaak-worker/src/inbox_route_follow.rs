//! Rust routes incoming follows of local accounts itself (cutover F6).
//!
//! With `VAAK_INBOX_ROUTE_FOLLOW=1`, a `Follow` the front door would spool
//! (signer is the actor) whose object is a local account is routed here. It
//! mirrors the Follow branch of `ap_route_verified_activity` with
//! `ap_local_accept_and_follow_back` for the common case, an account that
//! accepts follows automatically and does not follow back:
//!
//! - the follower's actor document comes from `ap_fetch_actor_doc`'s Redis
//!   cache, else a signed GET as the followed account, cached the same way;
//! - the `followers` row is written with `ap_follower_upsert` (canonical id,
//!   personal and shared inbox, username, host);
//! - the `Accept` PHP builds goes on `ap_fanout_delivery_queue` (priority 3,
//!   signed as the followed account) for this worker's delivery loop, to the
//!   personal inbox (else the shared one); PHP sent it inline and retried the
//!   shared inbox once instead;
//! - the `Follow` events row (`local_accept_followback`, target the account)
//!   and `ap_metrics_record`'s cache clears for the account's owner;
//! - the phone push stays PHP's: a `follow` job on `vaak:queue:inbox_webpush`.
//!
//! It defers to PHP (spooled as before, with the shadow prediction) for a
//! manually approved account, auto follow-back, a repeat Follow from an
//! existing follower (PHP collapses the notification), a local or Bridgy
//! follower, actor-block hosts, an actor document that cannot be had or
//! names another id, no https inbox, a Follow without an id, the delivery
//! loop not running (no fresh actions heartbeat), schema surprises and
//! errors.

use anyhow::Result;
use serde_json::{json, Value};
use tokio_postgres::Client;

use crate::inbox_route_delete::Routed;
use crate::inbox_route_shadow::as_id;

pub(crate) fn enabled() -> bool {
    std::env::var("VAAK_INBOX_ROUTE_FOLLOW").is_ok_and(|v| v.trim() == "1")
}

/// What the Follow needs once the cheap checks pass.
#[derive(Debug, PartialEq, Eq)]
pub(crate) struct Plan {
    pub actor: String,
    pub target: String,
    pub follow_id: String,
}

/// The follow to route, or the reason it stays PHP's.
pub(crate) fn plan(doc: &Value) -> std::result::Result<Plan, &'static str> {
    if doc.get("type").and_then(Value::as_str) != Some("Follow") {
        return Err("not_follow");
    }
    let actor = doc.get("actor").and_then(as_id).map(|a| a.trim().to_string()).ok_or("body")?;
    if !actor.starts_with("https://") {
        return Err("body");
    }
    let bare = actor.trim_end_matches('/');
    if bare.starts_with("https://mkultra.monster/") || bare == "https://mkultra.monster" {
        return Err("local_actor");
    }
    if bare.to_ascii_lowercase().contains("brid.gy/") {
        return Err("actor_host");
    }
    let target = crate::inbox_route_shadow::follow_target(doc).ok_or("not_local_target")?;
    let follow_id = as_id(doc).map(|i| i.trim().to_string()).filter(|i| !i.is_empty()).ok_or("no_id")?;
    Ok(Plan { actor, target, follow_id })
}

/// `ap_resolve_inbox_from_actor_doc` (shared) and
/// `ap_resolve_personal_inbox_from_actor_doc` (personal), PHP's fallbacks
/// included: the personal inbox falls back to the shared one.
pub(crate) fn inboxes(doc: &Value) -> Option<(String, Option<String>)> {
    let s = |v: Option<&Value>| v.and_then(Value::as_str).map(str::to_string);
    let shared = s(doc.get("endpoints").and_then(|e| e.get("sharedInbox"))).or_else(|| s(doc.get("inbox")));
    let personal = s(doc.get("inbox")).filter(|i| i.starts_with("https://")).or_else(|| shared.clone());
    let personal = personal.filter(|p| p.starts_with("https://"))?;
    Some((personal, shared))
}

/// PHP's Accept for a Follow (`ap_local_accept_and_follow_back`).
pub(crate) fn accept_doc(local: &str, follow_id: &str, follower: &str, suffix: &str) -> Value {
    json!({
        "@context": "https://www.w3.org/ns/activitystreams",
        "id": format!("{local}/accepts/{suffix}"),
        "type": "Accept",
        "actor": local,
        "object": {"id": follow_id, "type": "Follow", "actor": follower, "object": local},
        "to": [follower],
    })
}

/// The random tail of an Accept id (`bin2hex(random_bytes(10))`).
fn accept_suffix() -> String {
    use rand::TryRng;
    let mut b = [0u8; 10];
    rand::rngs::SysRng.try_fill_bytes(&mut b).expect("os rng");
    hex::encode(b)
}

/// `ap_fanout_rust_actions_active`: this worker's delivery loop takes queued actions.
async fn delivery_active(redis: &mut redis::aio::ConnectionManager) -> bool {
    let beat: Option<String> = redis::cmd("GET").arg(crate::fanout_delivery::ACTIONS_HEARTBEAT_KEY).query_async(redis).await.unwrap_or(None);
    beat.and_then(|b| b.trim().parse::<i64>().ok()).is_some_and(|b| crate::inbox_route_delete::now_unix() - b <= 30)
}

struct Account {
    owner: i64,
    actor_key: String,
    local: String,
}

/// `ap_local_user_by_actor_id`, then the profile flags that send it to PHP.
async fn account(db: &Client, target: &str) -> Result<std::result::Result<Account, &'static str>> {
    let slash = format!("{target}/");
    let base = target.rsplit('/').next().unwrap_or("");
    let Some(row) = db
        .query_opt(
            "SELECT id::bigint, actor_key FROM ap_users
             WHERE disabled_at IS NULL AND (actor_id = $1 OR actor_id = $2 OR lower(actor_key) = lower($3)) LIMIT 1",
            &[&target, &slash, &base],
        )
        .await?
    else {
        return Ok(Err("not_local_target"));
    };
    let owner: i64 = row.get(0);
    let actor_key: String = row.get::<_, Option<String>>(1).unwrap_or_default();
    // ap_request_actor_set's sanitising.
    let key: String = actor_key.trim().to_ascii_lowercase().chars().filter(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || *c == '_').collect();
    if key.is_empty() {
        return Ok(Err("not_local_target"));
    }
    let flags = db
        .query_opt(
            "SELECT COALESCE(manually_approves::text, '0') NOT IN ('0', 'false', 'f'),
                    COALESCE(auto_follow_back::text, '0') NOT IN ('0', 'false', 'f')
             FROM actor_profile WHERE actor_key = $1",
            &[&actor_key],
        )
        .await?;
    if let Some(f) = flags {
        if f.get::<_, bool>(0) {
            return Ok(Err("manual"));
        }
        if f.get::<_, bool>(1) {
            return Ok(Err("follow_back"));
        }
    }
    Ok(Ok(Account { owner, local: format!("https://mkultra.monster/users/{key}"), actor_key: key }))
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn route(
    db: &mut Client,
    redis: &mut redis::aio::ConnectionManager,
    queue_url: &str,
    cache_dir: &std::path::Path,
    ip: &str,
    key_id: &str,
    path: &str,
    sig_path: &str,
    kind: &str,
    body: &[u8],
) -> Routed {
    let Ok(doc) = serde_json::from_slice::<Value>(body) else { return Routed::Defer("body") };
    let p = match plan(&doc) {
        Ok(p) => p,
        Err(why) => return Routed::Defer(why),
    };
    let actor_host = crate::inbox_accept::host_of(&p.actor).unwrap_or_default();
    if actor_host.is_empty() || crate::inbox_route_delete::is_bridgy_host(&actor_host) {
        return Routed::Defer("actor_host");
    }
    if !crate::inbox_route_delete::schema_ok(db).await {
        return Routed::Defer("schema");
    }
    match crate::inbox_route_delete::actor_block_values(db).await {
        Ok(values) if !crate::inbox_route_delete::actor_block_defers(&values, &p.actor, &actor_host) => {}
        Ok(_) => return Routed::Defer("actor_block"),
        Err(_) => return Routed::Defer("db"),
    }
    let acct = match account(db, &p.target).await {
        Ok(Ok(a)) => a,
        Ok(Err(why)) => return Routed::Defer(why),
        Err(_) => return Routed::Defer("db"),
    };
    let follower = p.actor.trim_end_matches('/').to_string();
    let slash_follower = format!("{follower}/");
    let slash_local = format!("{}/", acct.local);
    // A repeat Follow: PHP marks the new row local_follow_repeat and skips the push.
    match db
        .query_opt(
            "SELECT 1 FROM events WHERE type = 'Follow' AND action_taken = 'local_accept_followback'
               AND actor_id IN ($1, $2) AND target_actor IN ($3, $4) LIMIT 1",
            &[&follower, &slash_follower, &acct.local, &slash_local],
        )
        .await
    {
        Ok(None) => {}
        Ok(Some(_)) => return Routed::Defer("repeat"),
        Err(_) => return Routed::Defer("db"),
    }
    if !delivery_active(redis).await {
        return Routed::Defer("delivery_off");
    }
    let Some(actor_doc) = crate::inbox_key_fetch::actor_doc(redis, &p.actor, Some(&acct.actor_key)).await else {
        return Routed::Defer("actor_doc");
    };
    // PHP switches to the document's id (Bridgy gateways and the like); keep those PHP's.
    if as_id(&actor_doc).is_some_and(|id| id.trim().trim_end_matches('/') != follower) {
        return Routed::Defer("canonical");
    }
    let Some((personal, shared)) = inboxes(&actor_doc) else { return Routed::Defer("no_inbox") };
    let username = actor_doc.get("preferredUsername").and_then(Value::as_str).map(str::to_string);
    let dir = std::env::var("VAAK_AP_KEY_DIR").unwrap_or_else(|_| "/etc/mkultra/ap-inbox".to_string());
    let Some((priv_path, sign_key_id)) = crate::inbox_key_fetch::actor_key_paths(&acct.actor_key, &dir) else {
        return Routed::Defer("no_signer");
    };
    let accept = accept_doc(&acct.local, &p.follow_id, &follower, &accept_suffix());
    let object_id = doc.get("object").and_then(as_id);
    let applied = apply(
        db,
        redis,
        &acct,
        &follower,
        &p.actor,
        object_id.as_deref(),
        &personal,
        shared.as_deref(),
        username.as_deref(),
        &accept,
        &sign_key_id,
        &priv_path,
        ip,
        key_id,
        path,
        sig_path,
        kind,
        body,
    )
    .await;
    match applied {
        Ok((spool_id, event_id, now)) => {
            crate::notif_invalidate::drop_owner_list_caches(redis, acct.owner).await;
            crate::notif_invalidate::unread_owners(redis, cache_dir, &[acct.owner]).await;
            let accept_id = accept.get("id").and_then(Value::as_str).unwrap_or_default().to_string();
            wake_delivery(queue_url, redis, &accept_id).await;
            push_job(queue_url, &p.actor, event_id, &now, acct.owner).await;
            crate::inbox_route_delete::notes_after_commit(db, key_id, kind, Some(kind), &p.actor, object_id.as_deref()).await;
            let line = format!(
                "local_follow follower={} accept=queued followback=skipped_opt_out actor={} owner={}",
                crate::inbox_route_delete::short(&follower),
                crate::inbox_route_delete::short(&acct.local),
                acct.owner
            );
            crate::inbox_route_delete::log_routed(spool_id, kind, body.len(), key_id, line);
            Routed::Done { spool_id, result: "local_accept_followback" }
        }
        Err(e) => {
            tracing::warn!(error = %e, "inbox Follow routing failed; spooling for PHP");
            Routed::Defer("error")
        }
    }
}

/// `ap_redis_queue_push('fanout-delivery', $activityKey)`.
async fn wake_delivery(queue_url: &str, redis: &mut redis::aio::ConnectionManager, activity_key: &str) {
    let Ok(mut c) = crate::inbox_accept::redis_conn(queue_url).await else { return };
    let key = "vaak:queue:fanout-delivery";
    let _: redis::RedisResult<()> = redis::pipe().lpush(key, activity_key).ignore().expire(key, 86_400).ignore().query_async(&mut c).await;
    let _: redis::RedisResult<()> =
        redis::pipe().incr("vaak:metric:queue_push", 1).ignore().expire("vaak:metric:queue_push", 604_800).ignore().query_async(redis).await;
}

/// `ap_webpush_notify_event('follow', …)` is PHP's; hand it the job.
async fn push_job(queue_url: &str, actor: &str, event_id: i64, created_at: &str, owner: i64) {
    let job = json!({"type": "follow", "actor": actor, "event_id": event_id, "created_at": created_at, "owner_user_id": owner}).to_string();
    let Ok(mut c) = crate::inbox_accept::redis_conn(queue_url).await else {
        tracing::warn!("follow push job not queued");
        return;
    };
    let q = crate::inbox_route_like::WEBPUSH_QUEUE;
    let r: redis::RedisResult<()> = redis::pipe().lpush(q, &job).ignore().expire(q, 86_400).ignore().query_async(&mut c).await;
    if let Err(e) = r {
        tracing::warn!(error = %e, "follow push job not queued");
    }
}

#[allow(clippy::too_many_arguments)]
async fn apply(
    db: &mut Client,
    redis: &mut redis::aio::ConnectionManager,
    acct: &Account,
    follower: &str,
    raw_actor: &str,
    object_id: Option<&str>,
    personal: &str,
    shared: Option<&str>,
    username: Option<&str>,
    accept: &Value,
    sign_key_id: &str,
    priv_path: &str,
    ip: &str,
    key_id: &str,
    path: &str,
    sig_path: &str,
    kind: &str,
    body: &[u8],
) -> Result<(i64, i64, String)> {
    let text = std::str::from_utf8(body)?;
    let now = crate::fanout_delivery::iso(crate::inbox_route_delete::now_unix());
    let host = crate::inbox_accept::host_of(follower);
    let slash = format!("{follower}/");
    let tx = db.transaction().await?;
    // ap_follower_upsert.
    let existing = tx
        .query_opt("SELECT actor_id FROM followers WHERE owner_actor_id = $1 AND (actor_id = $2 OR actor_id = $3) LIMIT 1", &[&acct.local, &follower, &slash])
        .await?;
    if existing.is_some() {
        tx.execute(
            "UPDATE followers SET inbox = COALESCE($1, inbox), shared_inbox = COALESCE($2, shared_inbox),
               last_seen = $3, username = COALESCE($4, username), host = COALESCE($5, host), actor_id = $6
             WHERE owner_actor_id = $7 AND (actor_id = $6 OR actor_id = $8)",
            &[&Some(personal), &shared, &now, &username, &host, &follower, &acct.local, &slash],
        )
        .await?;
    } else {
        tx.execute(
            "INSERT INTO followers (owner_actor_id, actor_id, inbox, shared_inbox, followed_at, last_seen, username, host)
             VALUES ($1, $2, $3, $4, $5, $5, $6, $7)",
            &[&acct.local, &follower, &personal, &shared, &now, &username, &host],
        )
        .await?;
    }
    // The Accept for this worker's delivery loop (ap_deliver_fanout_background, priority 3).
    let accept_id = accept.get("id").and_then(Value::as_str).unwrap_or_default();
    tx.execute(
        "INSERT INTO ap_fanout_delivery_queue
            (activity_key,inbox_url,activity_json,key_id,priv_path,status,priority,attempts,next_attempt_at,created_at,updated_at)
         VALUES ($1,$2,$3,$4,$5,'pending',3,0,$6,$6,$6) ON CONFLICT(activity_key,inbox_url) DO NOTHING",
        &[&accept_id, &personal, &accept.to_string(), &sign_key_id, &priv_path, &now],
    )
    .await?;
    // ap_metrics_record('Follow', …): the events row, then the owner's caches.
    let actor_host = crate::inbox_accept::host_of(raw_actor);
    let bytes = body.len() as i64;
    let event_id: i64 = tx
        .query_one(
            "INSERT INTO events (created_at, type, actor_id, object_id, target_actor, host, bytes, action_taken, summary, media_urls, in_reply_to, spoiler_text, sensitive, visibility)
             VALUES ($1, 'Follow', $2, $3, $4, $5, $6::bigint, 'local_accept_followback', NULL, NULL, NULL, '', 0, 'public') RETURNING id",
            &[&now, &raw_actor, &object_id, &acct.local, &actor_host, &bytes],
        )
        .await?
        .get(0);
    crate::notif_invalidate::bump_owner_epoch(redis, acct.owner).await;
    tx.execute("DELETE FROM ap_notification_projection WHERE owner_user_id = $1", &[&acct.owner]).await?;
    let spool_id = crate::inbox_route_delete::insert_spool_done(&tx, ip, key_id, path, sig_path, kind, text, "local_accept_followback").await?;
    tx.commit().await?;
    Ok((spool_id, event_id, now))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn follow(extra: Value) -> Value {
        let mut d = json!({"type": "Follow", "id": "https://m.test/f/1", "actor": "https://m.test/users/a",
            "object": "https://mkultra.monster/users/cmdr_nova"});
        if let (Value::Object(d), Value::Object(e)) = (&mut d, extra) {
            d.extend(e);
        }
        d
    }

    #[test]
    fn plain_follows_are_routed() {
        let p = plan(&follow(json!({}))).unwrap();
        assert_eq!(p.target, "https://mkultra.monster/users/cmdr_nova");
        assert_eq!(p.follow_id, "https://m.test/f/1");
    }

    #[test]
    fn other_shapes_stay_php() {
        assert_eq!(plan(&follow(json!({"type": "Like"}))).unwrap_err(), "not_follow");
        assert_eq!(plan(&follow(json!({"actor": "https://mkultra.monster/users/luna"}))).unwrap_err(), "local_actor");
        assert_eq!(plan(&follow(json!({"actor": "https://bsky.brid.gy/ap/did:plc:x"}))).unwrap_err(), "actor_host");
        assert_eq!(plan(&follow(json!({"object": "https://other.test/users/b"}))).unwrap_err(), "not_local_target");
        let mut no_id = follow(json!({}));
        no_id.as_object_mut().unwrap().remove("id");
        assert_eq!(plan(&no_id).unwrap_err(), "no_id");
    }

    #[test]
    fn inboxes_follow_php() {
        let both = json!({"inbox": "https://m.test/users/a/inbox", "endpoints": {"sharedInbox": "https://m.test/inbox"}});
        assert_eq!(inboxes(&both), Some(("https://m.test/users/a/inbox".into(), Some("https://m.test/inbox".into()))));
        let shared_only = json!({"endpoints": {"sharedInbox": "https://m.test/inbox"}});
        assert_eq!(inboxes(&shared_only), Some(("https://m.test/inbox".into(), Some("https://m.test/inbox".into()))));
        assert_eq!(inboxes(&json!({"inbox": "http://m.test/inbox"})), None);
        assert_eq!(inboxes(&json!({})), None);
    }

    #[test]
    fn accept_matches_php_shape() {
        let a = accept_doc("https://mkultra.monster/users/luna", "https://m.test/f/1", "https://m.test/users/a", "tail");
        assert_eq!(a["id"], "https://mkultra.monster/users/luna/accepts/tail");
        assert_eq!(a["object"]["object"], "https://mkultra.monster/users/luna");
        assert_eq!(a["to"], json!(["https://m.test/users/a"]));
        assert_eq!(accept_suffix().len(), 20);
    }
}
