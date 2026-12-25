//! Background ranking only. PHP applies current relationship and moderation
//! exclusions before serializing cards. See docs/12.25-account-suggestions.md.
use crate::{config::Config, redis_util};
use anyhow::{ensure, Result};
use chrono::{DateTime, Utc};
use serde::Serialize;
use serde_json::{json, Value};
use std::{collections::HashMap, time::Duration};
use tokio_postgres::Client;

const DAY: i64 = 86400;
const HALF_LIFE: i64 = 14 * DAY;
const TTL: u64 = 600;

pub(crate) enum History {
    Favourite,
    Boost,
    Mention,
}

// Match ap_interest_actor_weights. Only constant schema names enter the SQL.
pub(crate) async fn history(
    db: &Client,
    owner: i64,
    now: i64,
    source: History,
    limit: i64,
) -> Result<Vec<(String, f64)>> {
    let (table, actor, live) = match source {
        History::Favourite => ("masto_favourites", "target_actor", ""),
        History::Boost => ("masto_reblogs", "target_actor", ""),
        History::Mention => ("mentions", "actor_id", "AND deleted_at IS NULL"),
    };
    let since = cutoff(now, 140);
    let sql = format!("SELECT actor, SUM(POWER(0.5::float8,
            GREATEST(0.0, $3::bigint - EXTRACT(EPOCH FROM created_at::timestamptz)::float8) / $4::bigint)) AS score
        FROM (
            SELECT rtrim(trim({actor}), '/') AS actor, created_at FROM {table}
            WHERE owner_user_id = $1::bigint AND created_at >= $2
              AND {actor} IS NOT NULL AND {actor} <> '' {live}
            ORDER BY created_at DESC, id DESC LIMIT 2000
        ) recent
        WHERE pg_input_is_valid(created_at::text, 'timestamptz')
        GROUP BY actor ORDER BY score DESC, actor LIMIT $5::bigint");
    Ok(db
        .query(&sql, &[&owner, &since, &now, &HALF_LIFE, &limit])
        .await?
        .into_iter()
        .map(|r| (r.get(0), r.get(1)))
        .collect())
}

fn cutoff(now: i64, days: i64) -> String {
    DateTime::from_timestamp(now - days * DAY, 0)
        .expect("valid cutoff")
        .to_rfc3339()
}

#[derive(Serialize, Debug)]
struct Candidate {
    actor: String,
    score: f64,
    sources: Vec<&'static str>,
}

type Scores = HashMap<String, Candidate>;

fn add(scores: &mut Scores, actor: &str, weight: f64, source: &'static str) {
    let actor = actor.trim_end_matches('/');
    if !actor.starts_with("https://") || !weight.is_finite() {
        return;
    }
    if weight <= 0.0 {
        // Impressions alone never nominate an account.
        if let Some(c) = scores.get_mut(actor) {
            c.score += weight.max(-3.0);
        }
        return;
    }
    let c = scores.entry(actor.to_owned()).or_insert_with(|| Candidate {
        actor: actor.to_owned(),
        score: 0.0,
        sources: Vec::new(),
    });
    c.score += weight;
    if !c.sources.contains(&source) {
        if source == "recent_interactions" {
            c.sources.insert(0, source);
        } else {
            c.sources.push(source);
        }
    }
}

fn actor_for_signal(meta: &Value) -> Option<String> {
    for field in ["target_actor", "author_did"] {
        let actor = meta[field]
            .as_str()
            .unwrap_or("")
            .trim()
            .trim_end_matches('/');
        // PHP accepts HTTPS actors only. A raw DID is not a profile URL.
        if !actor.is_empty() {
            return actor.starts_with("https://").then(|| actor.to_owned());
        }
    }
    let handle = meta["author_handle"]
        .as_str()?
        .trim()
        .trim_start_matches('@');
    (!handle.is_empty()).then(|| {
        format!(
            "https://bsky.app/profile/{}",
            crate::library::actions::query(handle)
        )
    })
}

fn sorted(scores: Scores) -> Vec<Candidate> {
    let mut rows: Vec<_> = scores
        .into_values()
        .filter(|c| c.score > 0.0 && c.score.is_finite())
        .collect();
    rows.sort_by(|a, b| {
        b.score
            .total_cmp(&a.score)
            .then_with(|| a.actor.cmp(&b.actor))
    });
    rows
}

// Claude: match ap_account_global_weight. A global-only candidate stays
// below one fresh favourite while cold-start ordering remains monotonic.
fn global_weight(count: i64) -> f64 {
    let root = (count.max(0) as f64).sqrt();
    if root <= 2.0 {
        root
    } else {
        3.0 - 1.0 / (root - 1.0)
    }
}

async fn global(db: &Client, now: i64) -> Result<Vec<(String, f64)>> {
    // Shared once per sweep, never once per account.
    let rows = db
        .query(
            "SELECT actor_id, COUNT(*)::bigint AS c FROM events
        WHERE type IN ('Create','Announce') AND visibility='public'
        AND COALESCE(action_taken,'') NOT IN ('deleted','blocked','rejected')
        AND actor_id IS NOT NULL AND actor_id <> '' AND created_at >= $1
        GROUP BY actor_id ORDER BY c DESC, actor_id LIMIT 120",
            &[&cutoff(now, 14)],
        )
        .await?;
    let mut counts = HashMap::<String, i64>::new();
    for row in rows {
        let actor = row.try_get::<_, &str>(0)?.trim_end_matches('/');
        *counts.entry(actor.to_owned()).or_default() += row.try_get::<_, i64>(1)?;
    }
    Ok(counts
        .into_iter()
        .map(|(actor, n)| (actor, global_weight(n)))
        .collect())
}

async fn rank(
    db: &Client,
    owner: i64,
    now: i64,
    public: &[(String, f64)],
) -> Result<Vec<Candidate>> {
    let mut scores = Scores::new();
    for (source, multiplier) in [
        (History::Favourite, 3.),
        (History::Boost, 4.),
        (History::Mention, 2.),
    ] {
        for (actor, weight) in history(db, owner, now, source, 80).await? {
            add(
                &mut scores,
                &actor,
                weight * multiplier,
                "past_interactions",
            );
        }
    }
    for (actor, weight) in public {
        add(&mut scores, actor, *weight, "global");
    }
    let rows = db.query(
        "(SELECT signal_type,weight::float8,metadata_json::text,created_at::text FROM ap_user_signals
          WHERE owner_user_id=$1::bigint AND created_at >= $2 AND signal_type NOT IN ('impression','click','dwell')
          ORDER BY created_at DESC,id DESC LIMIT 1800)
         UNION ALL
         (SELECT signal_type,weight::float8,metadata_json::text,created_at::text FROM ap_user_signals
          WHERE owner_user_id=$1::bigint AND created_at >= $3 AND signal_type IN ('impression','click','dwell')
          ORDER BY created_at DESC,id DESC LIMIT 200)",
        &[&owner,&cutoff(now,90),&cutoff(now,14)]).await?;
    let mut deltas: HashMap<String, f64> = HashMap::new();
    for r in rows {
        let base: f64 = r.try_get(1)?;
        if base <= 0.0 || !base.is_finite() {
            continue;
        }
        let Ok(meta) = serde_json::from_str::<Value>(r.try_get(2)?) else {
            continue;
        };
        let Some(actor) = actor_for_signal(&meta) else {
            continue;
        };
        let Ok(created) = DateTime::parse_from_rfc3339(r.try_get(3)?) else {
            continue;
        };
        let age = (now - created.timestamp()).max(0) as f64;
        let kind = r.try_get::<_, &str>(0)?.to_ascii_lowercase();
        let delta = (base * vaak_types::signal::multiplier(&kind)).min(8.0);
        *deltas.entry(actor).or_default() += delta * (-age / HALF_LIFE as f64).exp2();
    }
    for (actor, delta) in deltas {
        add(&mut scores, &actor, delta, "recent_interactions");
    }
    Ok(sorted(scores))
}

async fn sweep(cfg: &Config, owner: i64) -> Result<()> {
    let db = crate::db::connect(&cfg.database_url).await?;
    db.batch_execute("SET statement_timeout='5s'").await?;
    let owners = if owner > 0 {
        ensure!(
            db.query_opt(
                "SELECT 1 FROM ap_users WHERE id=$1::bigint AND disabled_at IS NULL",
                &[&owner]
            )
            .await?
            .is_some(),
            "inactive owner"
        );
        vec![owner]
    } else {
        let ids = crate::notif::list_local_owner_ids(&db).await?;
        crate::ranked_warm::filter_ranked_warm_owners(&db, &ids, DAY).await?
    };
    if owners.is_empty() {
        return Ok(());
    }
    let mut redis = redis_util::connect(&cfg.redis_url).await?;
    let server = redis_util::generation(&mut redis, "vaak:recommend:epoch:v1:server").await?;
    let public = global(&db, Utc::now().timestamp()).await?;
    let mut failed = 0;
    for id in owners {
        let epoch =
            redis_util::generation(&mut redis, &format!("vaak:recommend:epoch:v1:{id}")).await?;
        let gen = format!("{server}:{epoch}");
        let now = Utc::now().timestamp();
        match rank(&db, id, now, &public).await {
            Ok(rows) => {
                let key = format!("vaak:recommend:v1:candidates:{id}:{gen}");
                let value = json!({"owner":id,"gen":gen,"created_at":now,"candidates":rows});
                redis_util::json_set(&mut redis, &key, &value, TTL).await?;
                tracing::info!(
                    owner = id,
                    candidates = rows.len(),
                    "account suggestions warmed"
                );
            }
            Err(e) => {
                failed += 1;
                tracing::warn!(owner=id, error=%e, "account suggestions skipped");
            }
        }
    }
    ensure!(failed == 0, "{failed} account suggestion builds failed");
    Ok(())
}

pub async fn run(cfg: &Config, owner: i64, repeat: bool) -> Result<()> {
    ensure!(owner >= 0, "owner must be nonnegative");
    loop {
        let result = sweep(cfg, owner).await;
        if !repeat {
            return result;
        }
        if let Err(e) = result {
            tracing::warn!(error=%e,"account suggestion sweep failed");
        }
        tokio::time::sleep(Duration::from_secs(300)).await;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn public_volume_matches_php() {
        let cases: Vec<(i64, f64)> = serde_json::from_str(include_str!(
            "../../../api/fixtures/recommendations/global-weight.json"
        ))
        .unwrap();
        for (n, expected) in cases {
            assert!((global_weight(n) - expected).abs() < 1e-10);
        }
        for n in 1..=10000 {
            assert!(global_weight(n) > global_weight(n - 1) && global_weight(n) < 3.);
        }
    }

    #[test]
    fn fatigue_and_sources_match_php() {
        let mut scores = Scores::new();
        add(&mut scores, "https://a/", 1., "global");
        add(&mut scores, "https://a", -0.03, "recent_interactions");
        add(
            &mut scores,
            "https://impression",
            -0.03,
            "recent_interactions",
        );
        add(&mut scores, "https://b", 3., "past_interactions");
        add(&mut scores, "https://b", 2., "past_interactions");
        add(&mut scores, "https://b", 0.30, "recent_interactions");
        let list = sorted(scores);
        assert_eq!(list.len(), 2);
        assert_eq!(list[0].actor, "https://b");
        assert_eq!(
            list[0].sources,
            ["recent_interactions", "past_interactions"]
        );
        assert_eq!(list[1].sources, ["global"]);
        assert_eq!(list[1].score, 0.97);
    }

    #[test]
    fn only_php_card_identities_are_candidates() {
        assert_eq!(
            actor_for_signal(&json!({"author_handle":"@user.test"})).as_deref(),
            Some("https://bsky.app/profile/user.test")
        );
        assert_eq!(
            actor_for_signal(&json!({"author_did":"did:plc:x","author_handle":"@user.test"})),
            None
        );
        assert_eq!(
            actor_for_signal(
                &json!({"target_actor":"https://example.org/u/", "author_handle":"@user.test"})
            )
            .as_deref(),
            Some("https://example.org/u")
        );
    }

    #[tokio::test]
    async fn postgres_ranking_scopes_private_history() -> Result<()> {
        let Ok(url) = std::env::var("LIBRARY_FIXTURE_DB") else {
            return Ok(());
        };
        let db = crate::db::connect(&url).await?;
        db.batch_execute("CREATE TEMP TABLE masto_favourites(id BIGSERIAL, owner_user_id BIGINT,target_actor TEXT,created_at TEXT);
            CREATE TEMP TABLE masto_reblogs(LIKE masto_favourites INCLUDING DEFAULTS);
            CREATE TEMP TABLE mentions(id BIGSERIAL,owner_user_id BIGINT,actor_id TEXT,created_at TEXT,deleted_at TEXT);
            CREATE TEMP TABLE events(type TEXT,actor_id TEXT,action_taken TEXT,visibility TEXT,created_at TEXT);
            CREATE TEMP TABLE ap_user_signals(id BIGSERIAL,owner_user_id BIGINT,signal_type TEXT,weight REAL,metadata_json TEXT,created_at TEXT);
            INSERT INTO events VALUES ('Create','https://global','log','public','2026-01-15T00:00:00+00:00'),
                ('Create','https://private','log','direct','2026-01-15T00:00:00+00:00');
            INSERT INTO masto_favourites VALUES (DEFAULT,7,'https://a','2026-01-01T00:00:00+00:00');
            INSERT INTO masto_reblogs VALUES (DEFAULT,8,'https://other','2026-01-15T00:00:00+00:00');
            INSERT INTO mentions VALUES(DEFAULT,7,'https://deleted','2026-01-15T00:00:00+00:00','gone');").await?;
        let now = DateTime::parse_from_rfc3339("2026-01-15T00:00:00Z")?.timestamp();
        db.execute(
            "INSERT INTO ap_user_signals VALUES (DEFAULT,7,'like',1,$1,$2)",
            &[
                &json!({"target_actor":"https://a"}).to_string(),
                &cutoff(now, 0),
            ],
        )
        .await?;
        let public = global(&db, now).await?;
        let rows = rank(&db, 7, now, &public).await?;
        assert_eq!(rows.len(), 2);
        assert_eq!(rows[0].actor, "https://a");
        assert!((rows[0].score - 2.9).abs() < 1e-9);
        assert_eq!(rows[1].actor, "https://global");
        db.batch_execute("INSERT INTO events
            SELECT 'Create', CASE WHEN n%2=0 THEN 'https://busy' ELSE 'https://busy/' END,
            'log','public','2026-01-15T00:00:00+00:00' FROM generate_series(1,100) n;
            INSERT INTO masto_favourites VALUES (DEFAULT,7,'https://fresh','2026-01-15T00:00:00+00:00');").await?;
        let rows = rank(&db, 7, now, &global(&db, now).await?).await?;
        assert_eq!(rows[0].actor, "https://fresh");
        let busy = rows.iter().find(|r| r.actor == "https://busy").unwrap();
        assert_eq!(busy.sources, ["global"]);
        assert_eq!(busy.score, global_weight(100));
        Ok(())
    }
}
