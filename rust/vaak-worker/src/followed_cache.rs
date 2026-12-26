//! Claude: shared identity rules for Search and the scheduled PHP cache adapter.
//! Keep the web reader in ap_bsky_followed_handle_map on its current connection.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Result};
use serde_json::{json, Value};
use std::collections::HashMap;
use tokio_postgres::{IsolationLevel, Transaction};

const BASE: &str = "https://bsky.app/profile/";

pub(crate) fn profile_keys(did: &str) -> [String; 3] {
    [
        did.to_owned(),
        format!("{BASE}{did}"),
        format!("{BASE}{}", crate::library::actions::query(did)),
    ]
}

pub(crate) fn profile_handle(did: &str, raw: &str) -> Option<String> {
    let profile: Value = serde_json::from_str(raw).ok()?;
    if profile
        .get("did")
        .is_some_and(|id| id.as_str() != Some(did))
    {
        return None;
    }
    let name = profile
        .get("handle")?
        .as_str()?
        .trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}'])
        .to_ascii_lowercase();
    (!name.is_empty() && !name.starts_with("did:")).then_some(name)
}

async fn build(tx: &Transaction<'_>, owner: i64) -> Result<HashMap<String, String>> {
    let graph = tx
        .query(
            "SELECT target_did FROM bsky_graph_sync
        WHERE owner_user_id=$1 AND kind='follow' AND target_did LIKE 'did:%'",
            &[&owner],
        )
        .await?
        .into_iter()
        .map(|row| row.try_get::<_, String>(0))
        .collect::<Result<Vec<_>, _>>()?;
    let mut claims = HashMap::new();
    for batch in graph.chunks(200) {
        let mut refs = HashMap::new();
        for did in batch {
            for (priority, key) in profile_keys(did).into_iter().enumerate() {
                refs.insert(key, (did.as_str(), priority));
            }
        }
        let keys: Vec<_> = refs.keys().collect();
        let rows = tx
            .query(
                "SELECT actor_ref,did,profile_json FROM bsky_actor_profiles
            WHERE actor_ref=ANY($1) OR did=ANY($2) ORDER BY updated_at DESC,actor_ref",
                &[&keys, &batch],
            )
            .await?;
        let mut best = HashMap::new();
        for row in &rows {
            let key: &str = row.try_get(0)?;
            let stored = row.try_get::<_, Option<&str>>(1)?.unwrap_or_default();
            let (did, priority) = refs.get(key).copied().unwrap_or((stored, 3));
            // Select before decoding. A mismatched or malformed canonical row
            // must suppress every lower-priority historical spelling.
            if best.get(did).is_some_and(|(prev, _)| *prev <= priority) {
                continue;
            }
            let raw: Option<&str> = row.try_get(2)?;
            best.insert(did, (priority, raw.filter(|_| did == stored)));
        }
        for did in batch {
            let Some((_, Some(raw))) = best.get(did.as_str()) else {
                continue;
            };
            if let Some(handle) = profile_handle(did, raw) {
                // An ambiguous claim stays ambiguous across all subsequent pages.
                claims
                    .entry(handle)
                    .and_modify(|value| *value = None)
                    .or_insert(Some(did));
            }
        }
    }
    let mut map: HashMap<String, String> = claims
        .into_iter()
        .filter_map(|(key, value)| value.map(|did| (key, did.clone())))
        .collect();
    let names: Vec<_> = map.keys().cloned().collect();
    for batch in names.chunks(400) {
        let aliases: Vec<_> = batch
            .iter()
            .flat_map(|name| [name.clone(), format!("{BASE}{name}")])
            .collect();
        for row in tx
            .query(
                "SELECT actor_ref,did FROM bsky_actor_profiles WHERE actor_ref=ANY($1)",
                &[&aliases],
            )
            .await?
        {
            let key: &str = row.try_get(0)?;
            let handle = key.strip_prefix(BASE).unwrap_or(key);
            let did: Option<&str> = row.try_get(1)?;
            if map.get(handle).map(String::as_str) != did {
                map.remove(handle);
            }
        }
    }
    Ok(map)
}

pub async fn run(backend: i32, table: i64, profiles: i64, owner: i64) -> Result<()> {
    ensure!(owner > 0, "positive owner required");
    let mut db = connect(backend, table, "bsky_graph_sync").await?;
    let tx = db
        .build_transaction()
        .read_only(true)
        .isolation_level(IsolationLevel::RepeatableRead)
        .start()
        .await?;
    tx.batch_execute("LOCK TABLE bsky_graph_sync,bsky_actor_profiles IN ACCESS SHARE MODE")
        .await?;
    let same: bool = tx
        .query_one(
            "SELECT 'bsky_graph_sync'::regclass::oid::bigint=$1
        AND 'bsky_actor_profiles'::regclass::oid::bigint=$2",
            &[&table, &profiles],
        )
        .await?
        .try_get(0)?;
    ensure!(same, "follow cache relations differ");
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let map = build(&tx, owner).await?;
    tx.commit().await?;
    send(json!({"done":{"owner":owner,"map":map,"count":map.len()}}))
}
