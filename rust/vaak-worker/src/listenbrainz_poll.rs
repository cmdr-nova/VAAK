//! One child per nonempty cron batch. PHP retains the account identity,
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

pub fn run() -> Result<()> {
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let mut polled = 0;
    while polled < 100 {
        let row = exchange(json!({"op":"next"}))?;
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
