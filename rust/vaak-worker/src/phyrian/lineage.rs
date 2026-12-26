//! Full grid sync only. Never fetch a tree from a profile or timeline request.
use super::{bridge_request_payload, decode_bridge_response, Config, MAX_GENERATION};
use anyhow::{ensure, Context, Result};
use regex::Regex;
use serde_json::{json, Value};
use std::{collections::HashSet, sync::LazyLock, time::Duration};
use tokio_postgres::Client;

const LIMIT: usize = 5000;
const MAX_BYTES: usize = 8 * 1024 * 1024;
static RUNNING: tokio::sync::Mutex<()> = tokio::sync::Mutex::const_new(());
static UUID: LazyLock<Regex> = LazyLock::new(|| {
    Regex::new(r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$").unwrap()
});
static STAMP: LazyLock<Regex> = LazyLock::new(|| {
    Regex::new(
    r"^[0-9]{4}-[0-9]{2}-[0-9]{2}[T ][0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]+)?(Z|[+-][0-9]{2}(:?[0-9]{2})?)$").unwrap()
});

fn trim(s: &str) -> &str {
    s.trim_matches([' ', '\t', '\n', '\r', '\0', '\x0b'])
}

fn clean(raw: &str, name: bool) -> String {
    let bytes = crate::direct_preview::php_strip_tags(raw.as_bytes());
    let text = String::from_utf8_lossy(&bytes);
    let text = if name {
        text.split_whitespace().collect::<Vec<_>>().join(" ")
    } else {
        text.into_owned()
    };
    let filtered: String = text.chars().filter(|c| !c.is_ascii_control()).collect();
    if name {
        filtered
    } else {
        trim(&filtered).to_owned()
    }
}

fn normalize(data: &Value) -> Result<Vec<Value>> {
    let players = data["players"].as_array().context("missing players list")?;
    let mut seen = HashSet::new();
    let mut rows = Vec::new();
    for p in players {
        let field = |key: &str| p[key].as_str().unwrap_or_default();
        let uuid = trim(field("avatar_uuid")).to_ascii_lowercase();
        if !UUID.is_match(&uuid) || !seen.insert(uuid.clone()) {
            continue;
        }
        let parent = trim(field("parent_uuid")).to_ascii_lowercase();
        let name = clean(field("avatar_name"), true);
        let world = trim(field("world")).to_ascii_lowercase();
        let world = match world.as_str() {
            "sl" | "both" | "hypergrid" => world.as_str(),
            _ if name.contains('@') => "hypergrid",
            _ => "opensim",
        };
        let at = trim(field("imprinted_at"));
        let generation = match &p["generation"] {
            Value::Number(n) => n.as_f64().unwrap_or_default() as i64,
            Value::String(s) => crate::profile_quote_warm::php_int(s),
            _ => 1,
        };
        rows.push(json!({
            "avatar_uuid": uuid,
            "avatar_name": name.chars().take(80).collect::<String>(),
            "parent_uuid": (UUID.is_match(&parent) && parent != uuid).then_some(parent),
            "strain": clean(field("strain"), false).chars().take(60).collect::<String>(),
            "generation": generation.clamp(1, MAX_GENERATION),
            "imprinted_at": STAMP.is_match(at).then_some(at),
            "world": world,
        }));
        if rows.len() == LIMIT {
            break;
        }
    }
    ensure!(players.is_empty() || !rows.is_empty(), "no valid players");
    Ok(rows)
}

async fn fetch(client: reqwest::Client, url: &str, secret: &str) -> Result<Vec<Value>> {
    let payload = bridge_request_payload("vaak_lineage_export", &json!({}), secret);
    let mut response = client
        .post(format!("{}/", url.trim_end_matches('/')))
        .header("X-Strains-Bridge-Secret", secret)
        .header(
            "User-Agent",
            "VAAK-Phyrian-Bridge/1.0 (+https://vaak.monster)",
        )
        .json(&payload)
        .send()
        .await?;
    let mut bytes = Vec::new();
    while let Some(chunk) = response.chunk().await? {
        ensure!(bytes.len() + chunk.len() <= MAX_BYTES, "oversized export");
        bytes.extend_from_slice(&chunk);
    }
    let status = response.status().as_u16();
    // Keep decoding and normalization off the shared worker runtime threads.
    tokio::task::spawn_blocking(move || {
        let decoded = decode_bridge_response(status.into(), std::str::from_utf8(&bytes)?);
        ensure!(decoded["ok"] == true, "grid export unavailable");
        normalize(&decoded["data"])
    })
    .await?
}

// One bulk insert per table. A missing optional worlds migration must not
// roll back the main tree. Never interpolate grid data into SQL.
async fn replace(db: &mut Client, rows: &Value, worlds: bool) -> Result<()> {
    let (delete, insert) = if worlds {
        (
            "DELETE FROM phyrian_grid_lineage_worlds",
            "INSERT INTO phyrian_grid_lineage_worlds (avatar_uuid, world)
          SELECT avatar_uuid, world FROM jsonb_to_recordset($1) AS r(avatar_uuid text, world text)",
        )
    } else {
        ("DELETE FROM phyrian_grid_lineage",
         "INSERT INTO phyrian_grid_lineage (avatar_uuid, avatar_name, parent_uuid, strain, generation, imprinted_at, synced_at)
          SELECT avatar_uuid, avatar_name, parent_uuid, strain, generation, imprinted_at, CURRENT_TIMESTAMP
          FROM jsonb_to_recordset($1) AS r(avatar_uuid text, avatar_name text, parent_uuid text,
              strain text, generation integer, imprinted_at timestamptz)")
    };
    let tx = db.transaction().await?;
    tx.batch_execute("SET LOCAL lock_timeout = '1s'; SET LOCAL statement_timeout = '3s'")
        .await?;
    tx.execute(delete, &[]).await?;
    let inserted = tx.execute(insert, &[rows]).await?;
    ensure!(
        Some(inserted as usize) == rows.as_array().map(Vec::len),
        "incomplete import"
    );
    tx.commit().await?;
    Ok(())
}

async fn store(db: &mut Client, rows: Vec<Value>) -> Result<Value> {
    let count = rows.len();
    let rows = Value::Array(rows);
    replace(db, &rows, false).await?;
    let worlds = replace(db, &rows, true).await.is_ok();
    Ok(json!({"ok":true,"rows":count,"worlds":worlds}))
}

pub async fn sync(cfg: &Config) -> Result<Value> {
    let _guard = RUNNING.try_lock()?;
    let secret = cfg
        .phyrian_bridge_secret
        .as_deref()
        .context("missing bridge secret")?;
    let client = reqwest::Client::builder()
        .https_only(true)
        .redirect(reqwest::redirect::Policy::none())
        .connect_timeout(Duration::from_secs(4))
        .timeout(Duration::from_secs(12))
        .build()?;
    let rows = fetch(client, &cfg.phyrian_bridge_url, secret).await?;
    let mut db = crate::db::connect(&cfg.database_url).await?;
    store(&mut db, rows).await
}

#[cfg(test)]
mod tests {
    use super::*;

    fn fixture() -> Value {
        serde_json::from_str(include_str!(
            "../../../../api/fixtures/phyrian-lineage.json"
        ))
        .unwrap()
    }

    #[test]
    fn matches_php() {
        let case = fixture();
        assert_eq!(
            Value::Array(normalize(&case["export"]).unwrap()),
            case["expected"]
        );
        for bad in [
            json!({}),
            json!({"players":{}}),
            json!({"players":[null,{"avatar_uuid":"bad"}]}),
        ] {
            assert!(normalize(&bad).is_err());
        }
        assert!(normalize(&json!({"players":[]})).unwrap().is_empty());
    }

    #[test]
    fn cap_counts_only_unique_valid_players() {
        let mut players = vec![
            Value::Null,
            json!({"avatar_uuid":"00000000-0000-0000-0000-000000000000"}),
        ];
        players.extend(
            (0..=LIMIT).map(|i| json!({"avatar_uuid":format!("00000000-0000-0000-0000-{i:012}")})),
        );
        let rows = normalize(&json!({"players":players})).unwrap();
        assert_eq!(rows.len(), LIMIT);
        assert_eq!(
            rows.last().unwrap()["avatar_uuid"],
            "00000000-0000-0000-0000-000000004999"
        );
    }

    #[tokio::test]
    #[ignore = "requires disposable PHYRIAN_LINEAGE_TEST_DATABASE_URL"]
    async fn postgres_replacement() -> Result<()> {
        let mut db =
            crate::db::connect(&std::env::var("PHYRIAN_LINEAGE_TEST_DATABASE_URL")?).await?;
        db.batch_execute("SET search_path TO pg_temp, pg_catalog;
            CREATE TEMP TABLE phyrian_grid_lineage (avatar_uuid text PRIMARY KEY, avatar_name text NOT NULL UNIQUE,
                parent_uuid text, strain text NOT NULL, generation integer NOT NULL, imprinted_at timestamptz, synced_at timestamptz NOT NULL);
            CREATE TEMP TABLE phyrian_grid_lineage_worlds (avatar_uuid text PRIMARY KEY, world text NOT NULL);
            INSERT INTO phyrian_grid_lineage VALUES ('old','Old',NULL,'',1,NULL,now());
            INSERT INTO phyrian_grid_lineage_worlds VALUES ('old','sl');").await?;
        // Exercise the real outbound envelope and decoder against a loopback stub.
        use axum::{http::HeaderMap, routing::post, Json, Router};
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await?;
        let url = format!("http://{}", listener.local_addr()?);
        let app = Router::new().route(
            "/",
            post(|headers: HeaderMap, Json(body): Json<Value>| async move {
                assert_eq!(headers["X-Strains-Bridge-Secret"], "fixture");
                assert_eq!(
                    body,
                    json!({"action":"vaak_lineage_export","bridge_secret":"fixture"})
                );
                Json(json!({"ok":1,"players":fixture()["export"]["players"]}))
            }),
        );
        let server = tokio::spawn(async move { axum::serve(listener, app).await });
        let client = reqwest::Client::builder()
            .no_proxy()
            .timeout(Duration::from_secs(3))
            .build()?;
        let rows = fetch(client, &url, "fixture").await?;
        server.abort();
        assert_eq!(Value::Array(rows.clone()), fixture()["expected"]);
        assert_eq!(
            store(&mut db, rows.clone()).await?,
            json!({"ok":true,"worlds":true,"rows":4})
        );
        let row = db
            .query_one(
                "SELECT count(*), bool_and(l.avatar_uuid <> 'old'),
            bool_or(world = 'hypergrid' AND imprinted_at = '2026-10-18T10:00:00.101Z'::timestamptz),
            bool_or(world = 'sl' AND imprinted_at IS NULL AND generation = 1)
            FROM phyrian_grid_lineage l JOIN phyrian_grid_lineage_worlds USING (avatar_uuid)",
                &[],
            )
            .await?;
        assert_eq!(row.get::<_, i64>(0), 4);
        for i in 1..4 {
            assert!(row.get::<_, bool>(i));
        }
        let mut broken = rows.clone();
        broken[0]["avatar_name"] = json!("Changed");
        broken[1]["avatar_name"] = json!("Changed");
        assert!(store(&mut db, broken).await.is_err());
        assert_eq!(db.query_one("SELECT count(*) FROM phyrian_grid_lineage WHERE avatar_name IN ('Ada Gridborn','Bex Root')",&[]).await?.get::<_,i64>(0),2);
        db.batch_execute("DROP TABLE phyrian_grid_lineage_worlds")
            .await?;
        assert_eq!(
            store(&mut db, rows[..1].to_vec()).await?,
            json!({"ok":true,"worlds":false,"rows":1})
        );
        assert_eq!(
            db.query_one("SELECT count(*) FROM phyrian_grid_lineage", &[])
                .await?
                .get::<_, i64>(0),
            1
        );
        store(&mut db, vec![]).await?;
        assert_eq!(
            db.query_one("SELECT count(*) FROM phyrian_grid_lineage", &[])
                .await?
                .get::<_, i64>(0),
            0
        );
        Ok(())
    }
}
