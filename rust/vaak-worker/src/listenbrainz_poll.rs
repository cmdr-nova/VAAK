//! One child per cron batch. PHP retains the account identity,
//! guarded transport, pacing, metadata sanitizer and conditional SQL write.
use crate::worker_bridge::{exchange, read, send};
use anyhow::{ensure, Context, Result};
use serde_json::{json, Value};

fn fields(update: &mut Value, prefix: &str, song: &Value) {
    for key in ["track", "artist", "release", "cover"] {
        update[format!("{prefix}_{key}")] = json!(song[key].as_str().unwrap_or(""));
    }
}

fn poll(row: &Value, mut get: impl FnMut(&str) -> Result<Value>) -> Result<Value> {
    let now = row["now"].as_i64().context("missing poll time")?;
    let failures = row["failures"].as_i64().unwrap_or(0).max(0);
    let fail = |msg: &str, delay: i64| {
        let mut update = json!({"last_error":msg,"failures":failures+1,"next_fetch_at":now+delay});
        fields(&mut update, "playing", &Value::Null);
        json!({"update":update,"rate_limited":0})
    };
    if row["blank"] == true {
        return Ok(fail("no username", 3600));
    }
    let mut update = json!({"fetched_at":now,"failures":0,"last_error":""});
    let mut last = row["last"].as_i64().unwrap_or(0);
    for op in ["playing-now", "listens"] {
        let res = get(op)?;
        let playing = op == "playing-now";
        let status = res["status"].as_i64().unwrap_or(0);
        if status == 429 {
            let reset = res["reset"].as_i64().unwrap_or(0).max(1);
            if playing {
                update = json!({});
            } else {
                update["next_fetch_at"] = json!(now + reset.max(60));
            }
            return Ok(json!({"update":update,"rate_limited":reset}));
        }
        if playing && status == 404 {
            return Ok(fail("ListenBrainz user not found", 3600));
        }
        if status != 200 || res["valid"] != true {
            let error = res["error"].as_str().unwrap_or("");
            let fallback = format!("{op} HTTP {status}");
            return Ok(fail(
                if error.is_empty() { &fallback } else { error },
                (60_i64 << failures.min(6)).min(3600),
            ));
        }
        let song = &res["song"];
        if playing {
            fields(&mut update, "playing", song);
            if song.is_null() {
                continue;
            }
        } else if !song.is_null() {
            fields(&mut update, "last", song);
            last = song["listened_at"].as_i64().unwrap_or(0);
            update["last_listened_at"] = json!(last);
        }
        let delay = if playing {
            60
        } else if last > 0 && last >= now - 3600 {
            120
        } else {
            600
        };
        update["next_fetch_at"] = json!(now + delay);
        break;
    }
    Ok(json!({"update":update,"rate_limited":0}))
}

// Release the connection before pacing or HTTP. Only short-lived row
// versions and local owner IDs cross the pipe, never linked usernames.
pub async fn due(
    backend: i32,
    table: i64,
    users: i64,
    now: i64,
    limit: i64,
) -> Result<Vec<(i64, String)>> {
    ensure!((1..=100).contains(&limit), "invalid poll limit");
    let mut db = crate::worker_bridge::connect(backend, table, "ap_listenbrainz_links").await?;
    let tx = db.build_transaction().read_only(true).start().await?;
    tx.batch_execute("LOCK TABLE ap_listenbrainz_links, ap_users IN ACCESS SHARE MODE")
        .await?;
    let same: bool = tx
        .query_one(
            "SELECT 'ap_listenbrainz_links'::regclass::oid::bigint=$1
       AND 'ap_users'::regclass::oid::bigint=$2",
            &[&table, &users],
        )
        .await?
        .try_get(0)?;
    ensure!(same, "poll sources changed");
    let rows = tx
        .query(
            "SELECT l.owner_user_id::bigint,l.xmin::text
        FROM ap_listenbrainz_links l JOIN ap_users u ON u.id=l.owner_user_id
        WHERE l.next_fetch_at <= $1 AND u.disabled_at IS NULL AND l.owner_user_id > 0
        ORDER BY l.next_fetch_at,l.owner_user_id LIMIT $2",
            &[&now, &limit],
        )
        .await?;
    tx.commit().await?;
    rows.iter()
        .map(|r| Ok((r.try_get(0)?, r.try_get(1)?)))
        .collect()
}

pub fn run(due: Option<Vec<(i64, String)>>) -> Result<()> {
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let mut polled = 0;
    for i in 0..100 {
        let request = if let Some(batch) = &due {
            let Some((owner, version)) = batch.get(i) else {
                break;
            };
            json!({"op":"next","owner":owner,"version":version})
        } else {
            json!({"op":"next"})
        };
        let row = exchange(request)?;
        if row.is_null() && due.is_some() {
            continue;
        }
        if row.is_null() {
            break;
        }
        let result = poll(&row, |op| exchange(json!({"op":op})))?;
        let ack = exchange(json!({"op":"store","result":result}))?;
        ensure!(ack == true, "store acknowledgement missing");
        polled += 1;
        if result["rate_limited"] != 0 {
            break;
        }
    }
    send(json!({"done":{"polled":polled}}))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn rate_limit_preserves_snapshot_until_playing_is_known() {
        let row = json!({"now":10000});
        let limited = json!({"status":429,"reset":7});
        let first = poll(&row, |_| Ok(limited.clone())).unwrap();
        assert_eq!(first, json!({"rate_limited":7,"update":{}}));
        let second = poll(&row, |op| {
            if op == "playing-now" {
                Ok(json!({"status":200,"valid":true,"song":null}))
            } else {
                Ok(limited.clone())
            }
        })
        .unwrap();
        assert_eq!(second["rate_limited"], 7);
        assert_eq!(second["update"]["next_fetch_at"], 10060);
        assert_eq!(second["update"]["playing_track"], "");
        assert!(second["update"].get("last_track").is_none());
    }

    #[test]
    fn playing_skips_history_and_failures_do_not_refresh() {
        let row = json!({"now":10000,"failures":20});
        let active = poll(&row, |op| {
            assert_eq!(op, "playing-now");
            Ok(json!({"status":200,"valid":true,"song":{"track":"Test"}}))
        })
        .unwrap();
        assert_eq!(active["update"]["next_fetch_at"], 10060);
        assert_eq!(active["update"]["failures"], 0);
        let failed = poll(&row, |_| Ok(json!({"status":503}))).unwrap();
        assert_eq!(failed["update"]["next_fetch_at"], 13600);
        assert!(failed["update"].get("fetched_at").is_none());
    }
}
