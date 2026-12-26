//! Operator-only maintenance. Never run in a timeline, sign-up or schema bootstrap.
//! Claude: stage all claims before writing so collisions across pages fail closed.
use anyhow::{Context, Result};
use serde_json::{json, Value};
use tokio_postgres::Client;

fn public_profile(did: &str, raw: &str) -> Option<(String, String)> {
    let mut profile: Value = serde_json::from_str(raw).ok()?;
    let obj = profile.as_object_mut()?;
    let id = did.strip_prefix("did:")?;
    let (method, subject) = id.split_once(':')?;
    if method.is_empty()
        || subject.is_empty()
        || did.contains(char::is_whitespace)
        || obj.get("did")?.as_str()? != did
    {
        return None;
    }
    let name = obj.get("handle")?.as_str()?.trim().to_ascii_lowercase();
    if name.len() > 253
        || !name.contains('.')
        || name.ends_with(".invalid")
        || !name
            .rsplit('.')
            .next()?
            .starts_with(|c: char| c.is_ascii_alphabetic())
        || name.split('.').any(|label| {
            label.is_empty()
                || label.len() > 63
                || label.starts_with('-')
                || label.ends_with('-')
                || !label
                    .bytes()
                    .all(|b| b.is_ascii_alphanumeric() || b == b'-')
        })
    {
        return None;
    }
    obj.remove("viewer");
    Some((name, profile.to_string()))
}

pub async fn run(cfg: &crate::config::Config, apply: bool, batch: i64) -> Result<()> {
    let db = crate::db::connect(&cfg.database_url)
        .await
        .map_err(|_| anyhow::anyhow!("alias maintenance database unavailable"))?;
    db.batch_execute("SET lock_timeout='750ms'; SET statement_timeout='30s'")
        .await?;
    println!("{}", backfill(&db, apply, batch).await?);
    Ok(())
}

async fn backfill(db: &Client, apply: bool, batch: i64) -> Result<Value> {
    // Session-local staging, discarded even if the process dies. No durable cursor
    // to reset: a retry skips committed aliases via the actor_ref primary key.
    db.batch_execute("CREATE TEMP TABLE alias_claims(handle text PRIMARY KEY, did text)")
        .await?;
    let mut after = String::new();
    let (mut scanned, mut invalid) = (0, 0);
    loop {
        let rows = db
            .query(
                "SELECT actor_ref, profile_json FROM bsky_actor_profiles
            WHERE actor_ref > $1 AND actor_ref = did AND actor_ref LIKE 'did:%'
            ORDER BY actor_ref LIMIT $2",
                &[&after, &batch],
            )
            .await?;
        if rows.is_empty() {
            break;
        }
        let mut handles = Vec::new();
        let mut ids = Vec::new();
        for row in rows {
            after = row.get(0);
            scanned += 1;
            if let Some((name, _)) = row
                .get::<_, Option<&str>>(1)
                .and_then(|v| public_profile(&after, v))
            {
                handles.push(name);
                ids.push(after.clone());
            } else {
                invalid += 1;
            }
        }
        db.execute(
            "INSERT INTO pg_temp.alias_claims AS claims(handle,did)
            SELECT name, CASE WHEN count(*)=1 THEN min(id) END
            FROM unnest($1::text[], $2::text[]) AS u(name,id) GROUP BY name
            ON CONFLICT(handle) DO UPDATE SET did=NULL",
            &[&handles, &ids],
        )
        .await?;
    }
    // Never attach an orphaned owner-specific viewer row to a new identity.
    db.batch_execute(
        "ANALYZE pg_temp.alias_claims;
        DELETE FROM pg_temp.alias_claims c WHERE EXISTS
        (SELECT 1 FROM bsky_actor_viewers v WHERE v.actor_ref=c.handle)",
    )
    .await?;
    after.clear();
    let (mut eligible, mut inserted) = (0, 0u64);
    loop {
        let rows = db.query("WITH page AS MATERIALIZED (
            SELECT handle,did FROM pg_temp.alias_claims WHERE handle > $1 AND did IS NOT NULL
            ORDER BY handle LIMIT $2)
            SELECT c.handle,c.did,p.profile_json,p.updated_at FROM page c
            LEFT JOIN bsky_actor_profiles p ON p.actor_ref=c.did AND p.did=c.did
              AND NOT EXISTS (SELECT 1 FROM bsky_actor_profiles a WHERE a.actor_ref=c.handle
                  OR (a.actor_ref='https://bsky.app/profile/'||c.handle AND a.did IS DISTINCT FROM c.did))
            ORDER BY c.handle", &[&after,&batch]).await?;
        if rows.is_empty() {
            break;
        }
        let (mut names, mut ids, mut sources, mut profiles, mut timestamps) =
            (Vec::new(), Vec::new(), Vec::new(), Vec::new(), Vec::new());
        for row in &rows {
            after = row.get(0);
            let did: &str = row.get(1);
            let (Some(raw), Some(stamp)) =
                (row.get::<_, Option<&str>>(2), row.get::<_, Option<&str>>(3))
            else {
                continue;
            };
            let Some((name, public)) = public_profile(did, raw) else {
                continue;
            };
            if name != after {
                continue;
            }
            eligible += 1;
            names.push(name);
            ids.push(did);
            sources.push(raw);
            profiles.push(public);
            timestamps.push(stamp);
        }
        if apply && !names.is_empty() {
            // Recheck the source and URL alias in the insert snapshot. Preserve
            // original freshness and let any concurrent writer win.
            inserted += db.execute("INSERT INTO bsky_actor_profiles(actor_ref,did,profile_json,updated_at)
                SELECT u.name,u.id,u.public_json,u.stamp
                FROM unnest($1::text[],$2::text[],$3::text[],$4::text[],$5::text[])
                  AS u(name,id,raw,public_json,stamp)
                JOIN bsky_actor_profiles p ON p.actor_ref=u.id AND p.did=u.id
                  AND p.profile_json=u.raw AND p.updated_at=u.stamp
                WHERE NOT EXISTS (SELECT 1 FROM bsky_actor_profiles a
                  WHERE a.actor_ref='https://bsky.app/profile/'||u.name AND a.did IS DISTINCT FROM u.id)
                ORDER BY u.name ON CONFLICT(actor_ref) DO NOTHING",
                &[&names,&ids,&sources,&profiles,&timestamps]).await.context("insert missing public aliases")?;
            tokio::time::sleep(std::time::Duration::from_millis(25)).await;
        }
    }
    db.batch_execute("DROP TABLE pg_temp.alias_claims").await?;
    Ok(
        json!({"apply":apply,"canonical":scanned,"invalid":invalid,"eligible":eligible,"inserted":inserted}),
    )
}

#[test]
fn canonical_only() {
    let did = "did:plc:one";
    for name in [
        "bad..test",
        "@fake.test",
        "handle.invalid",
        "x.test/path",
        "x.42",
    ] {
        assert!(public_profile(did, &json!({"did":did,"handle":name}).to_string()).is_none());
    }
    assert!(public_profile(did, r#"{"did":"did:plc:other","handle":"a.test"}"#).is_none());
    let (name, public) = public_profile(
        did,
        r#"{"did":"did:plc:one","handle":" A.Test ","viewer":{"following":"secret"}}"#,
    )
    .unwrap();
    assert_eq!(name, "a.test");
    assert!(!public.contains("viewer"));
}

#[tokio::test]
#[ignore = "requires disposable ALIAS_TEST_DB"]
async fn alias_postgres() -> Result<()> {
    let db = crate::db::connect(&std::env::var("ALIAS_TEST_DB")?).await?;
    db.batch_execute(r#"SET search_path TO pg_temp, pg_catalog;
        CREATE TEMP TABLE bsky_actor_profiles(actor_ref text PRIMARY KEY, did text, profile_json text, updated_at text);
        CREATE TEMP TABLE bsky_actor_viewers(actor_ref text);
        INSERT INTO bsky_actor_profiles SELECT 'did:plc:'||id, 'did:plc:'||id,
        json_build_object('did','did:plc:'||id,'handle',name,'viewer','private')::text,'old'
        FROM (VALUES ('1','duplicate.test'),('2',' New.Test '),('3','url.test'),('4','old.test'),
             ('5','orphan.test'),('6','DUPLICATE.test'),('7','safe.test')) x(id,name);
        INSERT INTO bsky_actor_profiles VALUES
          ('https://bsky.app/profile/url.test','did:plc:other','{}','now'),
          ('old.test','did:plc:other','{}','now'),
          ('did:plc:bad','did:plc:bad','invalid','old'),
          ('https://bsky.app/profile/safe.test','did:plc:7','{}','old');
        INSERT INTO bsky_actor_viewers VALUES ('orphan.test');"#).await?;
    let audit = backfill(&db, false, 2).await?;
    assert_eq!(audit["eligible"], 2);
    assert_eq!(audit["invalid"], 1);
    assert_eq!(audit["inserted"], 0);
    assert_eq!(backfill(&db, true, 1).await?["inserted"], 2);
    assert_eq!(backfill(&db, true, 100).await?["eligible"], 0);
    let rows=db.query("SELECT actor_ref,did,profile_json,updated_at FROM bsky_actor_profiles WHERE actor_ref LIKE '%.test' AND actor_ref NOT LIKE 'https://%' ORDER BY actor_ref",&[]).await?;
    assert_eq!(rows.len(), 3);
    assert_eq!(rows[0].get::<_, &str>(0), "new.test");
    assert_eq!(rows[0].get::<_, &str>(1), "did:plc:2");
    assert!(!rows[0].get::<_, &str>(2).contains("private"));
    assert_eq!(rows[0].get::<_, &str>(3), "old");
    assert_eq!(rows[1].get::<_, &str>(1), "did:plc:other");
    assert_eq!(rows[2].get::<_, &str>(0), "safe.test");
    Ok(())
}
