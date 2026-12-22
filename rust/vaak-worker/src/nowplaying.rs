//! "Now playing" for the composer: one tap inserts what the account is
//! listening to on ListenBrainz (the same link the profile block uses,
//! api/ap-listenbrainz.php). PHP calls loopback /internal/nowplaying/compose
//! (api/ap-nowplaying.php); the page never talks to ListenBrainz itself.
//!
//! Live first (playing-now, then the newest listen), so the button is right
//! even between the poller's runs; the stored snapshot is the fallback when
//! ListenBrainz is slow or down.
use axum::{
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
};
use axum::body::Bytes;
use serde::Deserialize;
use serde_json::{json, Value};
use std::collections::HashMap;
use std::sync::Mutex;
use std::time::Instant;

#[derive(Deserialize)]
struct Request {
    protocol_version: u32,
    owner_id: i64,
}

#[derive(Clone, Debug, PartialEq)]
pub(crate) struct Track {
    pub playing: bool,
    pub track: String,
    pub artist: String,
    pub recording_mbid: String,
}

/// Seconds a stored "playing" snapshot counts as now (AP_LISTENBRAINZ_PLAYING_FRESH).
const PLAYING_FRESH: i64 = 600;
/// One live lookup per account per this many seconds.
const CACHE_SECS: u64 = 20;

type Cache = Mutex<HashMap<i64, (Instant, Option<Track>)>>;
static CACHE: std::sync::OnceLock<Cache> = std::sync::OnceLock::new();

pub(crate) async fn compose_route(cfg: &crate::config::Config, headers: HeaderMap, bytes: Bytes) -> Response {
    if !crate::admin_read::token_ok(&headers) {
        return StatusCode::NOT_FOUND.into_response();
    }
    let Ok(req) = serde_json::from_slice::<Request>(&bytes) else {
        return StatusCode::BAD_REQUEST.into_response();
    };
    if req.protocol_version != 1 || req.owner_id < 1 {
        return StatusCode::BAD_REQUEST.into_response();
    }
    let db = match crate::db::notif_reused(&cfg.database_url).await {
        Ok(db) => db,
        Err(e) => {
            tracing::info!(error = %e, "now playing: database");
            return (StatusCode::UNPROCESSABLE_ENTITY, axum::Json(json!({"fallback": true}))).into_response();
        }
    };
    let row = db
        .query_opt("SELECT to_jsonb(l) FROM ap_listenbrainz_links l WHERE l.owner_user_id = $1::bigint", &[&req.owner_id])
        .await
        .ok()
        .flatten()
        .map(|r| r.get::<_, Value>(0));
    let Some(row) = row else {
        return axum::Json(json!({"protocol_version": 1, "ok": false, "reason": "not_linked"})).into_response();
    };
    let user = row.get("lb_username").and_then(Value::as_str).unwrap_or("").trim().to_string();
    if !valid_user(&user) {
        return axum::Json(json!({"protocol_version": 1, "ok": false, "reason": "not_linked"})).into_response();
    }
    let cached = CACHE
        .get_or_init(Default::default)
        .lock()
        .ok()
        .and_then(|c| c.get(&req.owner_id).filter(|(at, _)| at.elapsed().as_secs() < CACHE_SECS).map(|(_, t)| t.clone()));
    let track = match cached {
        Some(t) => t,
        None => {
            let live = live_track(&user).await;
            let t = live.or_else(|| stored_track(&row, chrono::Utc::now().timestamp()));
            if let Ok(mut c) = CACHE.get_or_init(Default::default).lock() {
                if c.len() > 2000 {
                    c.clear();
                }
                c.insert(req.owner_id, (Instant::now(), t.clone()));
            }
            t
        }
    };
    match track {
        Some(t) => axum::Json(json!({
            "protocol_version": 1,
            "ok": true,
            "playing": t.playing,
            "track": t.track,
            "artist": t.artist,
            "text": compose_text(&t),
        }))
        .into_response(),
        None => axum::Json(json!({"protocol_version": 1, "ok": false, "reason": "nothing"})).into_response(),
    }
}

/// ListenBrainz user names: letters, digits, '-', '_', '.' (as PHP
/// ap_listenbrainz_normalize_username stores them).
fn valid_user(user: &str) -> bool {
    !user.is_empty() && user.len() <= 64 && user.chars().all(|c| c.is_ascii_alphanumeric() || matches!(c, '-' | '_' | '.'))
}

fn clip(s: &str, max: usize) -> String {
    let s = s.split_whitespace().collect::<Vec<_>>().join(" ");
    if s.chars().count() <= max {
        s
    } else {
        let mut out: String = s.chars().take(max.saturating_sub(1)).collect();
        out.push('…');
        out
    }
}

fn uuid(s: &str) -> String {
    let s = s.trim().to_ascii_lowercase();
    let ok = s.len() == 36
        && s.chars().enumerate().all(|(i, c)| if matches!(i, 8 | 13 | 18 | 23) { c == '-' } else { c.is_ascii_hexdigit() });
    if ok { s } else { String::new() }
}

/// One listen from the ListenBrainz API (`payload.listens[0]`).
pub(crate) fn parse_listen(listen: &Value, playing: bool) -> Option<Track> {
    let meta = listen.get("track_metadata")?;
    let track = clip(meta.get("track_name").and_then(Value::as_str).unwrap_or(""), 200);
    if track.is_empty() {
        return None;
    }
    let artist = clip(meta.get("artist_name").and_then(Value::as_str).unwrap_or(""), 200);
    let mbid = meta
        .pointer("/mbid_mapping/recording_mbid")
        .or_else(|| meta.pointer("/additional_info/recording_mbid"))
        .and_then(Value::as_str)
        .map(uuid)
        .unwrap_or_default();
    Some(Track { playing, track, artist, recording_mbid: mbid })
}

async fn live_track(user: &str) -> Option<Track> {
    let client = reqwest::Client::builder().timeout(std::time::Duration::from_millis(2500)).build().ok()?;
    for (path, playing) in [("playing-now", true), ("listens?count=1", false)] {
        let url = format!("https://api.listenbrainz.org/1/user/{user}/{path}");
        let resp = client.get(&url).header("User-Agent", "VAAK (+https://github.com/cmdr-nova/VAAK)").send().await.ok()?;
        if !resp.status().is_success() {
            return None;
        }
        let body: Value = resp.json().await.ok()?;
        if let Some(t) = body.pointer("/payload/listens/0").and_then(|l| parse_listen(l, playing)) {
            return Some(t);
        }
    }
    None
}

/// The poller's stored snapshot (ap_listenbrainz_links), as the profile shows it.
pub(crate) fn stored_track(row: &Value, now: i64) -> Option<Track> {
    let text = |k: &str| clip(row.get(k).and_then(Value::as_str).unwrap_or(""), 200);
    let fetched = row.get("fetched_at").and_then(Value::as_i64).unwrap_or(0);
    let (prefix, playing) = if !text("playing_track").is_empty() && fetched >= now - PLAYING_FRESH {
        ("playing_", true)
    } else if !text("last_track").is_empty() {
        ("last_", false)
    } else {
        return None;
    };
    Some(Track {
        playing,
        track: text(&format!("{prefix}track")),
        artist: text(&format!("{prefix}artist")),
        recording_mbid: String::new(),
    })
}

/// "🎵 Now playing: Track by Artist" plus a MusicBrainz link when known.
pub(crate) fn compose_text(t: &Track) -> String {
    let lead = if t.playing { "🎵 Now playing:" } else { "🎵 Just listened to:" };
    let mut out = if t.artist.is_empty() { format!("{lead} {}", t.track) } else { format!("{lead} {} by {}", t.track, t.artist) };
    if !t.recording_mbid.is_empty() {
        out.push_str(&format!("\nhttps://musicbrainz.org/recording/{}", t.recording_mbid));
    }
    out.push_str("\n#NowPlaying");
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_a_playing_now_listen() {
        let listen = json!({"playing_now": true, "track_metadata": {
            "track_name": "  Teardrop ", "artist_name": "Massive Attack",
            "additional_info": {"recording_mbid": "8F3471B5-7E6A-48DA-86A9-C1C07A0F47AE"}}});
        let t = parse_listen(&listen, true).unwrap();
        assert_eq!(t.track, "Teardrop");
        assert_eq!(t.recording_mbid, "8f3471b5-7e6a-48da-86a9-c1c07a0f47ae");
        assert_eq!(
            compose_text(&t),
            "🎵 Now playing: Teardrop by Massive Attack\nhttps://musicbrainz.org/recording/8f3471b5-7e6a-48da-86a9-c1c07a0f47ae\n#NowPlaying"
        );
        assert!(parse_listen(&json!({"track_metadata": {"track_name": ""}}), true).is_none());
    }

    #[test]
    fn bad_ids_are_dropped_and_long_names_clipped() {
        let listen = json!({"track_metadata": {"track_name": "x".repeat(300), "artist_name": "",
            "mbid_mapping": {"recording_mbid": "../../evil"}}});
        let t = parse_listen(&listen, false).unwrap();
        assert_eq!(t.recording_mbid, "");
        assert_eq!(t.track.chars().count(), 200);
        assert!(compose_text(&t).starts_with("🎵 Just listened to: xxx"));
    }

    #[test]
    fn stored_snapshot_falls_back_to_last_played() {
        let row = json!({"lb_username": "val", "fetched_at": 1000, "playing_track": "Old", "playing_artist": "A",
            "last_track": "Last", "last_artist": "B"});
        assert_eq!(stored_track(&row, 1200).unwrap().track, "Old");
        let t = stored_track(&row, 1000 + PLAYING_FRESH + 1).unwrap();
        assert_eq!((t.track.as_str(), t.playing), ("Last", false));
        assert!(stored_track(&json!({"lb_username": "val"}), 0).is_none());
    }

    #[test]
    fn user_names_are_checked_before_they_go_in_a_url() {
        assert!(valid_user("cmdr_nova-1.x"));
        assert!(!valid_user("a/b") && !valid_user("") && !valid_user("a?b"));
    }
}
