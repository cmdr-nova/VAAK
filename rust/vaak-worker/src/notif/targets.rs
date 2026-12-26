//! Shared badge and page reads. These predicates match idx_masto_statuses_rtrim_note
//! and idx_outbox_notes_rtrim_id from 20261015_cpu_load_indexes_postgres.sql.
//! Exact and single-slash probes alone miss older repeated-slash IDs.

use super::is_local_vaak_note;
use std::collections::{HashMap, HashSet};
use tokio_postgres::{error::SqlState, types::Type, Client};

const BATCH: usize = 200;
const PRESENCE: &str = "
    SELECT rtrim(note_id, '/') FROM masto_statuses WHERE rtrim(note_id, '/') = ANY($1)
    UNION ALL
    SELECT rtrim(id, '/') FROM outbox_notes WHERE rtrim(id, '/') = ANY($1)";
const TEXTS: &str = "
    SELECT rtrim(note_id, '/'), COALESCE(content_text, ''), COALESCE(spoiler_text, '')
    FROM masto_statuses WHERE rtrim(note_id, '/') = ANY($1)";
const COMBINED: &str = "
    SELECT rtrim(note_id, '/'), COALESCE(content_text, ''), COALESCE(spoiler_text, '')
    FROM masto_statuses WHERE rtrim(note_id, '/') = ANY($1)
    UNION ALL
    SELECT rtrim(id, '/'), NULL::text, NULL::text FROM outbox_notes WHERE rtrim(id, '/') = ANY($2)";

#[derive(Default)]
pub(crate) struct Targets {
    pub(crate) missing: HashSet<String>,
    texts: HashMap<String, Vec<(String, String)>>,
}

impl Targets {
    // A different index plan can change which slash variant is returned last.
    // Check each independently, including the mention itself for outbox-only rows.
    pub(crate) fn any_text(&self, uri: &str, mut matches: impl FnMut(&str, &str) -> bool) -> bool {
        match self.texts.get(uri) {
            Some(rows) => rows.iter().any(|(body, spoiler)| matches(body, spoiler)),
            None => matches("", ""),
        }
    }

    fn record(&mut self, rows: Vec<tokio_postgres::Row>) {
        for row in rows {
            let key: &str = row.get(0);
            self.missing.remove(key);
            if row.len() == 3 {
                if let Some(body) = row.get::<_, Option<String>>(1) {
                    self.texts
                        .entry(key.to_owned())
                        .or_default()
                        .push((body, row.get(2)));
                }
            }
        }
    }
}

fn keys(uris: &[String], with_text: bool) -> Vec<&str> {
    let mut keys: Vec<_> = uris
        .iter()
        .map(|uri| uri.trim().trim_end_matches('/'))
        .filter(|uri| {
            if with_text {
                uri.starts_with("https://")
            } else {
                is_local_vaak_note(uri)
            }
        })
        .collect();
    keys.sort_unstable();
    keys.dedup();
    keys
}

pub(crate) async fn load(db: &Client, uris: &[String], with_text: bool) -> Targets {
    let mut result = Targets::default();
    for batch in keys(uris, with_text).chunks(BATCH) {
        let local: Vec<_> = batch
            .iter()
            .copied()
            .filter(|uri| is_local_vaak_note(uri))
            .collect();
        result
            .missing
            .extend(local.iter().map(|uri| uri.to_string()));
        // Explicit text[] parameters let the driver issue one request without
        // preparing a separate named statement for every notification batch.
        let rows = if !with_text {
            db.query_typed(PRESENCE, &[(&batch, Type::TEXT_ARRAY)])
                .await
        } else if local.is_empty() {
            db.query_typed(TEXTS, &[(&batch, Type::TEXT_ARRAY)]).await
        } else {
            db.query_typed(
                COMBINED,
                &[(&batch, Type::TEXT_ARRAY), (&local, Type::TEXT_ARRAY)],
            )
            .await
        };
        match rows {
            Ok(rows) => result.record(rows),
            Err(err) => {
                tracing::warn!(error = %err, "notification target lookup failed");
                // Keep the old independent failure behavior. An unavailable outbox
                // must not bypass muted words, nor a missing text column hide notes.
                // Don't retry a slow or disconnected worker's entire batch.
                // Only split the query for incompatible schemas or permissions.
                let schema_error = matches!(
                    err.code(),
                    Some(&SqlState::UNDEFINED_TABLE)
                        | Some(&SqlState::UNDEFINED_COLUMN)
                        | Some(&SqlState::INSUFFICIENT_PRIVILEGE)
                );
                if with_text && !local.is_empty() && schema_error {
                    if let Ok(rows) = db.query_typed(TEXTS, &[(&batch, Type::TEXT_ARRAY)]).await {
                        result.record(rows);
                    }
                    if err.code() != Some(&SqlState::UNDEFINED_TABLE) {
                        if let Ok(rows) = db
                            .query_typed(PRESENCE, &[(&local, Type::TEXT_ARRAY)])
                            .await
                        {
                            result.record(rows);
                            continue;
                        }
                    }
                }
                for key in local {
                    result.missing.remove(key);
                }
            }
        }
    }
    result
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::hidden::texts_match_muted_phrases;
    use anyhow::Result;
    const BASE: &str = "https://mkultra.monster/users/a_b/notes/";

    #[test]
    fn only_muted_word_checks_need_remote_keys() {
        let local = format!("{BASE}one");
        let raw = vec![
            format!(" {local}/// "),
            local.clone(),
            "https://remote.test/n/".into(),
            "at://did:plc:test/r".into(),
        ];
        assert_eq!(keys(&raw, false), vec![local.as_str()]);
        assert_eq!(
            keys(&raw, true),
            vec![local.as_str(), "https://remote.test/n"]
        );
        assert!(keys(&raw[2..], false).is_empty());
    }

    #[test]
    fn duplicate_spellings_cannot_overwrite_mutes() {
        let mut targets = Targets::default();
        let muted = vec!["hidden phrase".to_owned()];
        for rows in [
            vec![
                ("hidden phrase".into(), String::new()),
                ("safe".into(), String::new()),
            ],
            vec![
                ("safe".into(), String::new()),
                ("".into(), "hidden phrase".into()),
            ],
        ] {
            targets.texts.insert("key".into(), rows);
            assert!(
                targets.any_text("key", |body, cw| texts_match_muted_phrases(
                    &muted,
                    &["mention", body, cw]
                ))
            );
        }
        assert!(
            targets.any_text("absent", |body, cw| texts_match_muted_phrases(
                &muted,
                &["hidden phrase", body, cw]
            ))
        );
    }

    #[tokio::test]
    #[ignore = "requires disposable NOTIF_TARGET_TEST_DATABASE_URL"]
    async fn indexed_targets() -> Result<()> {
        let db = crate::db::connect(&std::env::var("NOTIF_TARGET_TEST_DATABASE_URL")?).await?;
        db.batch_execute("
            SET search_path TO pg_temp, pg_catalog;
            CREATE TEMP TABLE masto_statuses(note_id text PRIMARY KEY, content_text text, spoiler_text text);
            CREATE TEMP TABLE outbox_notes(id text PRIMARY KEY);
            INSERT INTO masto_statuses SELECT 'https://mkultra.monster/users/a_b/notes/' || n,
                'content ' || n, NULL FROM generate_series(1,50000) n;
            INSERT INTO outbox_notes SELECT note_id FROM masto_statuses;
            INSERT INTO masto_statuses VALUES
                ('https://mkultra.monster/users/a_b/notes/legacy///',NULL,'hidden phrase'),
                ('https://mkultra.monster/users/a_b/notes/legacy','safe',NULL),
                ('https://remote.test/post/','remote',NULL);
            INSERT INTO outbox_notes VALUES ('https://mkultra.monster/users/a_b/notes/only//');
            CREATE INDEX idx_masto_statuses_rtrim_note ON masto_statuses (rtrim(note_id, '/'));
            CREATE INDEX idx_outbox_notes_rtrim_id ON outbox_notes (rtrim(id, '/'));
            ANALYZE masto_statuses;
            ANALYZE outbox_notes;
        ").await?;

        // Use the planner's defaults. A forced index scan wouldn't prove selectivity.
        const OLD_STATUS: &str =
            "SELECT rtrim(note_id, '/') FROM masto_statuses WHERE rtrim(note_id, '/') = ANY($1)";
        const OLD_OUTBOX: &str =
            "SELECT rtrim(id, '/') FROM outbox_notes WHERE rtrim(id, '/') = ANY($1)";
        for size in [80, BATCH] {
            let ids: Vec<_> = (1..=size).map(|n| format!("{BASE}{}", n * 197)).collect();
            let params: &[(&(dyn tokio_postgres::types::ToSql + Sync), Type)] =
                &[(&ids, Type::TEXT_ARRAY), (&ids, Type::TEXT_ARRAY)];
            for (label, sql, arity) in [
                ("old status", OLD_STATUS, 1),
                ("old outbox", OLD_OUTBOX, 1),
                ("text", TEXTS, 1),
                ("presence", PRESENCE, 1),
                ("combined", COMBINED, 2),
            ] {
                let explain = format!("EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) {sql}");
                let rows = db.query_typed(&explain, &params[..arity]).await?;
                let plan: serde_json::Value = rows[0].get(0);
                let root = &plan[0]["Plan"];
                let printed = root.to_string();
                assert!(
                    !printed.contains("Seq Scan"),
                    "{label} scanned a table at {size}"
                );
                for (table, index) in [
                    ("masto_statuses", "idx_masto_statuses_rtrim_note"),
                    ("outbox_notes", "idx_outbox_notes_rtrim_id"),
                ] {
                    if sql.contains(table) {
                        assert!(printed.contains(index), "{label} missed {index}");
                    }
                }
                let blocks = root["Local Hit Blocks"].as_u64().unwrap()
                    + root["Local Read Blocks"].as_u64().unwrap();
                println!("{label} {size}: {blocks} local buffer accesses");
            }
        }

        let legacy = format!("{BASE}legacy");
        let gone = format!("{BASE}gone");
        let mut keys: Vec<_> = (1..=BATCH + 1).map(|n| format!("{BASE}{n}")).collect();
        keys.extend([
            format!("{legacy}/"),
            format!("{BASE}only"),
            gone.clone(),
            "https://remote.test/post".into(),
        ]);
        let muted = load(&db, &keys, true).await;
        assert_eq!(muted.missing, HashSet::from([gone.clone()]));
        assert!(muted.any_text(&legacy, |_, cw| cw == "hidden phrase"));
        assert!(muted.any_text("https://remote.test/post", |text, _| text == "remote"));
        assert!(!muted.texts.contains_key(&format!("{BASE}only")));
        let plain = load(&db, &keys, false).await;
        assert_eq!(plain.missing, muted.missing);
        assert!(plain.texts.is_empty());

        db.batch_execute("ALTER TABLE masto_statuses RENAME COLUMN spoiler_text TO renamed")
            .await?;
        assert_eq!(load(&db, &keys, true).await.missing, plain.missing);
        db.batch_execute(
            "ALTER TABLE masto_statuses RENAME COLUMN renamed TO spoiler_text;
            DROP TABLE outbox_notes",
        )
        .await?;
        let degraded = load(&db, &keys, true).await;
        assert!(degraded.missing.is_empty());
        assert!(degraded.any_text(&legacy, |_, cw| cw == "hidden phrase"));
        Ok(())
    }
}
