//! Who a VAAK user doesn't see on Nostr: their mutes (`nostr_mutes`, from
//! their NIP-51 list or VAAK-only hides) and keys an admin blocked for
//! everyone (`nostr_blocks`). Home leaves those keys out when it picks
//! notes, and every hydrated timeline drops cards by them, so boosts by
//! other VAAK users and quotes are covered too. Unavailable policy must never be treated as an empty set.

use std::collections::HashSet;

use serde_json::Value;
use tokio_postgres::Client;

/// Claude: one PostgreSQL snapshot, including active lists. Do not use the
/// best-effort list loader or readiness probes here. Missing tables and
/// failed reads must be distinct from a successful empty policy.
pub async fn hidden_keys(db: &Client, owner: i64) -> anyhow::Result<HashSet<String>> {
    anyhow::ensure!(owner > 0, "Nostr moderation needs a viewer");
    let rows = db.query(
        "SELECT pubkey FROM nostr_mutes WHERE owner_user_id = $1::bigint AND (on_nostr OR hidden_vaak)
         UNION ALL SELECT pubkey FROM nostr_blocks
         UNION ALL SELECT substr(trim(a.actor_id), 7)
           FROM masto_lists l JOIN masto_list_accounts a ON a.list_id = l.id
          WHERE l.owner_user_id = $1::bigint AND l.list_kind = 'moderation'
            AND l.bsky_moderation_action IN ('mute','block') AND trim(a.actor_id) LIKE 'nostr:%'",
        &[&owner],
    ).await?;
    rows.iter()
        .map(|row| {
            let key: &str = row.try_get(0)?;
            Ok(key.trim().trim_end_matches('/').to_ascii_lowercase())
        })
        .collect()
}

// Walk only status edges. Never inspect display text or external links.
// A path deeper than the supported card tree is unsafe to render.
fn matches_card(st: &Value, hidden: Option<&HashSet<String>>, depth: usize) -> bool {
    if depth > 16 {
        return true;
    }
    let key = st.get("vaak_nostr_pubkey").and_then(Value::as_str);
    let matched = match hidden {
        None => super::render::is_nostr_status(st) || key.is_some_and(|k| !k.is_empty()),
        Some(keys) => key.is_some_and(|k| keys.contains(k)),
    };
    matched
        || st
            .get("reblog")
            .filter(|v| v.is_object())
            .is_some_and(|v| matches_card(v, hidden, depth + 1))
        || st
            .get("quote")
            .and_then(|q| q.get("quoted_status"))
            .filter(|v| v.is_object())
            .is_some_and(|v| matches_card(v, hidden, depth + 1))
}

pub(super) fn contains_nostr(st: &Value) -> bool {
    matches_card(st, None, 0)
}

pub fn card_hidden(st: &Value, hidden: &HashSet<String>) -> bool {
    !hidden.is_empty() && matches_card(st, Some(hidden), 0)
}

/// Mixed Ice Cubes pages keep unrelated rows, even if policy is offline.
pub async fn filter_statuses(db: &Client, owner: i64, statuses: &mut Vec<Value>) {
    if !statuses.iter().any(contains_nostr) {
        return;
    }
    match hidden_keys(db, owner).await {
        Ok(hidden) => statuses.retain(|st| !card_hidden(st, &hidden)),
        Err(error) => {
            tracing::warn!(owner, %error, "Nostr policy unavailable, omitting Nostr cards");
            statuses.retain(|st| !contains_nostr(st));
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn mixed_card_detection_uses_markers_only() {
        assert!(!contains_nostr(
            &json!({"content":"nostr:hello","reblog":null})
        ));
        assert!(contains_nostr(
            &json!({"quote":{"quoted_status":{"id":"nostr:x"}}})
        ));
        assert!(contains_nostr(
            &json!({"reblog":{"quote":{"quoted_status":{"source":"nostr"}}}})
        ));
    }

    #[test]
    fn hides_authors_reposted_and_quoted_keys() {
        let hidden: HashSet<String> = ["bad".to_string()].into();
        assert!(card_hidden(&json!({"vaak_nostr_pubkey": "bad"}), &hidden));
        assert!(card_hidden(
            &json!({"vaak_nostr_pubkey": "ok", "reblog": {"vaak_nostr_pubkey": "bad"}}),
            &hidden
        ));
        assert!(card_hidden(
            &json!({"id": "x", "reblog": {"vaak_nostr_pubkey": "ok", "quote": {"quoted_status": {"vaak_nostr_pubkey": "bad"}}}}),
            &hidden
        ));
        assert!(card_hidden(
            &json!({"vaak_nostr_pubkey": "ok", "quote": {"quoted_status": {"vaak_nostr_pubkey": "bad"}}}),
            &hidden
        ));
        assert!(!card_hidden(
            &json!({"vaak_nostr_pubkey": "ok", "reblog": null}),
            &hidden
        ));
        assert!(!card_hidden(&json!({"id": "fedi"}), &hidden));
        assert!(!card_hidden(
            &json!({"vaak_nostr_pubkey": "bad"}),
            &HashSet::new()
        ));
    }

    #[tokio::test]
    #[ignore = "requires disposable PostgreSQL via NOSTR_POLICY_TEST_DB"]
    async fn moderation_outage_and_recovery() -> anyhow::Result<()> {
        let db = crate::db::connect(&std::env::var("NOSTR_POLICY_TEST_DB")?).await?;
        db.batch_execute("SET search_path TO pg_temp;
            CREATE TEMP TABLE nostr_mutes(owner_user_id bigint,pubkey text,on_nostr bool,hidden_vaak bool);
            CREATE TEMP TABLE nostr_blocks(pubkey text);
            CREATE TEMP TABLE masto_lists(id int,owner_user_id int,list_kind text,bsky_moderation_action text);
            CREATE TEMP TABLE masto_list_accounts(list_id int,actor_id text);").await?;
        assert!(hidden_keys(&db, 1).await?.is_empty());
        assert!(hidden_keys(&db, 0).await.is_err());
        let key = "ab".repeat(32);
        let actor = super::super::notif::actor_url(&key);
        let sender = json!({"actor_id":actor});
        let follow = json!({"type":"follow","account":{"uri":format!("nostr:{}", super::super::bech32::npub(&key))}});
        let quote = json!({"quote":{"quoted_status":{"id":"nostr:x","vaak_nostr_pubkey":key}}});
        let normal = json!({"id":"fedi"});
        let cards = vec![
            normal.clone(),
            quote.clone(),
            json!({"reblog":quote}),
            json!({"source":"nostr"}),
        ];
        let items = vec![sender, follow, json!({"status":quote}), normal.clone()];
        let mut empty = cards.clone();
        filter_statuses(&db, 1, &mut empty).await;
        assert_eq!(empty, cards);
        db.batch_execute("INSERT INTO nostr_mutes VALUES(1,'m',true,false),(1,'h',false,true),(1,'off',false,false),(2,'other',true,false);
            INSERT INTO nostr_blocks VALUES('global');
            INSERT INTO masto_lists VALUES(1,1,'moderation','mute'),(2,2,'moderation','block'),(3,1,'normal','block');
            INSERT INTO masto_list_accounts VALUES(1,'nostr:'||repeat('AB',32)||'/'),(1,'https://other.test'),(2,'nostr:other'),(3,'nostr:regular');").await?;
        let expected = HashSet::from(["m".into(), "h".into(), "global".into(), key]);
        assert_eq!(hidden_keys(&db, 1).await?, expected);
        let mut visible = items.clone();
        crate::hidden::drop_bsky_hidden_notifications(&db, 1, &mut visible).await?;
        assert_eq!(visible, vec![normal.clone()]);
        for table in [
            "nostr_mutes",
            "nostr_blocks",
            "masto_lists",
            "masto_list_accounts",
        ] {
            db.batch_execute(&format!(
                "ALTER TABLE pg_temp.{table} RENAME TO unavailable"
            ))
            .await?;
            assert!(hidden_keys(&db, 1).await.is_err());
            let mut page = cards.clone();
            filter_statuses(&db, 1, &mut page).await;
            assert_eq!(page, vec![normal.clone()]);
            let mut notifications = items.clone();
            super::super::notif::dress_entities(&db, 1, &mut notifications).await;
            assert_eq!(notifications, vec![normal.clone()]);
            db.batch_execute(&format!(
                "ALTER TABLE pg_temp.unavailable RENAME TO {table}"
            ))
            .await?;
            assert_eq!(hidden_keys(&db, 1).await?, expected);
        }
        Ok(())
    }
}
