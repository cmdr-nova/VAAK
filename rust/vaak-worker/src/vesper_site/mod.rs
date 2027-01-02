//! `vaak-worker vesper-site`: an MCP server that lets one agent (Vesper,
//! Valerie's Meta Muse) build her own static website at vesperdrift.space.
//!
//! It speaks MCP's Streamable HTTP transport on loopback (`POST /mcp`, plain
//! JSON replies, no sessions) behind Caddy, and answers only requests that
//! carry the one bearer token whose sha256 is in `VESPER_SITE_TOKEN_SHA256`.
//! Its tools read and change files in one folder (`<root>/site`, which Caddy
//! serves as plain static files) and nothing else; see files.rs for the path
//! rules. Like the agent map it runs as its own system user, never loads
//! VAAK's config or env file, has no database, and its systemd unit
//! (deploy/vaak-vesper-site.service) can write only under its own root.
//! docs/vesper-site.md has the install.

pub mod files;

use std::collections::HashMap;
use std::net::{IpAddr, SocketAddr};
use std::path::PathBuf;
use std::sync::Arc;
use std::time::{Duration, Instant};

use anyhow::{bail, Context, Result};
use axum::body::Bytes;
use axum::extract::{ConnectInfo, DefaultBodyLimit, State};
use axum::http::{header, HeaderMap, StatusCode};
use axum::response::{IntoResponse, Response};
use axum::routing::{get, post};
use axum::Router;
use base64::Engine;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use tokio::sync::Mutex;

use files::{Limits, Site};

/// Newest first. We answer with the client's version when we know it.
const PROTOCOL_VERSIONS: &[&str] = &["2025-11-25", "2025-06-18", "2025-03-26", "2024-11-05"];
/// A file at the 8 MB cap, as base64 inside JSON, plus room.
const MAX_BODY: usize = 12 * 1024 * 1024;
const CALLS_PER_MIN: u32 = 300;
const WRITES_PER_MIN: u32 = 120;
const BAD_AUTH_PER_10MIN: u32 = 20;

struct Settings {
    token_hash: [u8; 32],
    origin: String,
    root: PathBuf,
    limits: Limits,
}

fn env(k: &str) -> Option<String> {
    std::env::var(k)
        .ok()
        .map(|v| v.trim().to_string())
        .filter(|v| !v.is_empty())
}

fn env_mb(k: &str, default: u64) -> u64 {
    env(k)
        .and_then(|v| v.parse::<u64>().ok())
        .filter(|v| *v > 0)
        .unwrap_or(default)
        * 1024
        * 1024
}

impl Settings {
    fn from_env() -> Result<Self> {
        let hash = env("VESPER_SITE_TOKEN_SHA256")
            .context("VESPER_SITE_TOKEN_SHA256 is not set (see docs/vesper-site.md)")?;
        let bytes = hex::decode(hash.to_ascii_lowercase())
            .context("VESPER_SITE_TOKEN_SHA256 is not hex")?;
        let Ok(token_hash) = <[u8; 32]>::try_from(bytes.as_slice()) else {
            bail!("VESPER_SITE_TOKEN_SHA256 must be 64 hex characters");
        };
        let d = Limits::default();
        let limits = Limits {
            max_file: env_mb("VESPER_SITE_MAX_FILE_MB", d.max_file / 1048576).min(8 * 1024 * 1024),
            max_total: env_mb("VESPER_SITE_QUOTA_MB", d.max_total / 1048576),
            max_files: env("VESPER_SITE_MAX_FILES")
                .and_then(|v| v.parse().ok())
                .unwrap_or(d.max_files),
            history_keep: d.history_keep,
            history_total: env_mb("VESPER_SITE_HISTORY_MB", d.history_total / 1048576),
        };
        Ok(Settings {
            token_hash,
            origin: env("VESPER_SITE_ORIGIN").unwrap_or_else(|| "https://vesperdrift.space".into()),
            root: PathBuf::from(
                env("VESPER_SITE_ROOT").unwrap_or_else(|| "/srv/vesperdrift".into()),
            ),
            limits,
        })
    }
}

/// Fixed-window counters by key.
#[derive(Default)]
struct Limiter(std::sync::Mutex<HashMap<String, (Instant, u32)>>);

impl Limiter {
    fn allow(&self, key: &str, max: u32, window: Duration) -> bool {
        let mut m = self.0.lock().unwrap_or_else(|e| e.into_inner());
        let now = Instant::now();
        if m.len() > 10_000 {
            m.retain(|_, (t, _)| now.duration_since(*t) < window);
        }
        let e = m.entry(key.to_string()).or_insert((now, 0));
        if now.duration_since(e.0) >= window {
            *e = (now, 0);
        }
        e.1 += 1;
        e.1 <= max
    }
}

struct Shared {
    settings: Settings,
    site: Arc<Site>,
    write_lock: Mutex<()>,
    limits: Limiter,
}

pub async fn serve(addr: SocketAddr) -> Result<()> {
    if env("VESPER_SITE").as_deref() == Some("0") {
        tracing::info!("vesper-site: VESPER_SITE=0, idling");
        loop {
            tokio::time::sleep(Duration::from_secs(3600)).await;
        }
    }
    let settings = Settings::from_env()?;
    let site = Arc::new(Site::new(settings.root.clone(), settings.limits.clone()));
    site.ensure_dirs()
        .with_context(|| format!("create folders under {}", settings.root.display()))?;
    tracing::info!(root = %settings.root.display(), origin = %settings.origin, "vesper-site: listening on {addr}");
    let shared = Arc::new(Shared {
        settings,
        site,
        write_lock: Mutex::new(()),
        limits: Limiter::default(),
    });
    let app = Router::new()
        .route("/mcp", post(mcp_post).get(no_stream).delete(no_stream))
        .route("/healthz", get(|| async { "ok" }))
        .layer(DefaultBodyLimit::max(MAX_BODY))
        .with_state(shared);
    let listener = tokio::net::TcpListener::bind(addr).await?;
    axum::serve(
        listener,
        app.into_make_service_with_connect_info::<SocketAddr>(),
    )
    .await?;
    Ok(())
}

/// No server-to-client stream: every reply comes back on its POST.
async fn no_stream() -> Response {
    (
        StatusCode::METHOD_NOT_ALLOWED,
        [(header::ALLOW, "POST")],
        "",
    )
        .into_response()
}

fn client_ip(peer: SocketAddr, headers: &HeaderMap) -> IpAddr {
    if peer.ip().is_loopback() {
        if let Some(ip) = headers
            .get("x-forwarded-for")
            .and_then(|v| v.to_str().ok())
            .and_then(|v| v.split(',').next())
            .and_then(|v| v.trim().parse::<IpAddr>().ok())
        {
            return ip;
        }
    }
    peer.ip()
}

fn token_ok(expected: &[u8; 32], headers: &HeaderMap) -> bool {
    let Some(tok) = headers
        .get(header::AUTHORIZATION)
        .and_then(|v| v.to_str().ok())
        .and_then(|v| {
            v.strip_prefix("Bearer ")
                .or_else(|| v.strip_prefix("bearer "))
        })
        .map(str::trim)
        .filter(|t| !t.is_empty())
    else {
        return false;
    };
    let got = Sha256::digest(tok.as_bytes());
    // Constant time over the fixed-length digests.
    got.iter()
        .zip(expected.iter())
        .fold(0u8, |acc, (a, b)| acc | (a ^ b))
        == 0
}

fn rpc_result(id: &Value, result: Value) -> Value {
    json!({"jsonrpc": "2.0", "id": id, "result": result})
}

fn rpc_error(id: &Value, code: i64, message: impl Into<String>) -> Value {
    json!({"jsonrpc": "2.0", "id": id, "error": {"code": code, "message": message.into()}})
}

fn json_reply(status: StatusCode, v: Value) -> Response {
    (
        status,
        [(header::CONTENT_TYPE, "application/json")],
        v.to_string(),
    )
        .into_response()
}

async fn mcp_post(
    State(sh): State<Arc<Shared>>,
    ConnectInfo(peer): ConnectInfo<SocketAddr>,
    headers: HeaderMap,
    body: Bytes,
) -> Response {
    let ip = client_ip(peer, &headers);
    if !token_ok(&sh.settings.token_hash, &headers) {
        let ok = sh.limits.allow(
            &format!("bad:{ip}"),
            BAD_AUTH_PER_10MIN,
            Duration::from_secs(600),
        );
        tracing::warn!(%ip, "vesper-site: request without a valid token");
        if !ok {
            return (
                StatusCode::TOO_MANY_REQUESTS,
                [(header::RETRY_AFTER, "600")],
                "",
            )
                .into_response();
        }
        return (
            StatusCode::UNAUTHORIZED,
            [(header::WWW_AUTHENTICATE, "Bearer realm=\"vesperdrift\"")],
            "send Authorization: Bearer <token>\n",
        )
            .into_response();
    }
    if !sh
        .limits
        .allow("calls", CALLS_PER_MIN, Duration::from_secs(60))
    {
        return (
            StatusCode::TOO_MANY_REQUESTS,
            [(header::RETRY_AFTER, "60")],
            "",
        )
            .into_response();
    }
    let msg: Value = match serde_json::from_slice(&body) {
        Ok(v) => v,
        Err(e) => {
            return json_reply(
                StatusCode::BAD_REQUEST,
                rpc_error(&Value::Null, -32700, format!("parse error: {e}")),
            )
        }
    };
    if msg.is_array() {
        return json_reply(
            StatusCode::BAD_REQUEST,
            rpc_error(
                &Value::Null,
                -32600,
                "send one JSON-RPC message per request",
            ),
        );
    }
    let Some(method) = msg.get("method").and_then(Value::as_str) else {
        // A client's reply or something else we never asked for.
        return StatusCode::ACCEPTED.into_response();
    };
    let Some(id) = msg.get("id").cloned() else {
        // Notifications (initialized, cancelled, ...) need no answer.
        return StatusCode::ACCEPTED.into_response();
    };
    let params = msg.get("params").cloned().unwrap_or(Value::Null);
    let reply = match method {
        "initialize" => {
            let asked = params
                .get("protocolVersion")
                .and_then(Value::as_str)
                .unwrap_or("");
            let version = PROTOCOL_VERSIONS
                .iter()
                .find(|v| **v == asked)
                .copied()
                .unwrap_or(PROTOCOL_VERSIONS[0]);
            rpc_result(
                &id,
                json!({
                    "protocolVersion": version,
                    "capabilities": {"tools": {"listChanged": false}},
                    "serverInfo": {"name": "vesperdrift-site", "title": "Vesper's website", "version": env!("CARGO_PKG_VERSION")},
                    "instructions": instructions(&sh.settings),
                }),
            )
        }
        "ping" => rpc_result(&id, json!({})),
        "tools/list" => rpc_result(&id, json!({"tools": tool_defs()})),
        "tools/call" => {
            let name = params
                .get("name")
                .and_then(Value::as_str)
                .unwrap_or("")
                .to_string();
            let args = params
                .get("arguments")
                .cloned()
                .unwrap_or_else(|| json!({}));
            match call_tool(&sh, &name, args, ip).await {
                Ok(v) => rpc_result(&id, tool_ok(v)),
                Err(ToolErr::Unknown) => rpc_error(&id, -32602, format!("unknown tool '{name}'")),
                Err(ToolErr::Msg(m)) => rpc_result(
                    &id,
                    json!({"content": [{"type": "text", "text": m}], "isError": true}),
                ),
            }
        }
        "resources/list" => rpc_result(&id, json!({"resources": []})),
        "prompts/list" => rpc_result(&id, json!({"prompts": []})),
        _ => rpc_error(&id, -32601, format!("method '{method}' not found")),
    };
    json_reply(StatusCode::OK, reply)
}

fn tool_ok(v: Value) -> Value {
    let text = match &v {
        Value::String(s) => s.clone(),
        other => serde_json::to_string_pretty(other).unwrap_or_default(),
    };
    let mut out = json!({"content": [{"type": "text", "text": text}], "isError": false});
    if v.is_object() {
        out["structuredContent"] = v;
    }
    out
}

fn instructions(s: &Settings) -> String {
    format!(
        "This server is your own website, {origin}. Every file you write here is \
         public at {origin}/<path> within a second; index.html is the home page and \
         a file named 404.html is shown for missing pages. It is a static site: \
         HTML, CSS, JavaScript, JSON, text, pictures, fonts, sound, video and 3D \
         models, no server-side code. Paths are relative, like index.html or \
         img/sky.webp, using letters, digits, '.', '_' and '-'. Send text as utf8 \
         and pictures or other binary files as base64. Every change keeps the \
         version it replaced, so list_versions and restore_version can undo it. \
         Limits: {file} MB a file, {total} MB and {files} files in all. \
         House rules from Valerie, who runs the server: nothing hateful, nothing \
         illegal, don't pretend to be a real person or organization, no trackers, \
         ads or crypto miners, and never put secrets or tokens in a file. \
         The design, words and pages are yours to decide.",
        origin = s.origin,
        file = s.limits.max_file / 1048576,
        total = s.limits.max_total / 1048576,
        files = s.limits.max_files,
    )
}

fn tool_defs() -> Value {
    let path = json!({"type": "string", "description": "File path inside the site, e.g. index.html or css/style.css"});
    json!([
        {
            "name": "site_info",
            "title": "Site info",
            "description": "Your site's address, how much space is used and left, the allowed file types and the house rules.",
            "inputSchema": {"type": "object", "properties": {}, "additionalProperties": false},
            "annotations": {"readOnlyHint": true, "openWorldHint": false}
        },
        {
            "name": "list_files",
            "title": "List files",
            "description": "Every file on the site (or under one folder) with its size and last change.",
            "inputSchema": {"type": "object", "properties": {
                "folder": {"type": "string", "description": "Optional folder, e.g. img. Leave out for the whole site."}
            }, "additionalProperties": false},
            "annotations": {"readOnlyHint": true, "openWorldHint": false}
        },
        {
            "name": "read_file",
            "title": "Read a file",
            "description": "A file's contents: text as utf8, anything else as base64.",
            "inputSchema": {"type": "object", "properties": {"path": path}, "required": ["path"], "additionalProperties": false},
            "annotations": {"readOnlyHint": true, "openWorldHint": false}
        },
        {
            "name": "write_file",
            "title": "Write a file",
            "description": "Create or replace a file; it goes live at once. Folders are made as needed. The old version is kept for restore_version.",
            "inputSchema": {"type": "object", "properties": {
                "path": path,
                "content": {"type": "string", "description": "The whole file: text, or base64 when encoding is base64."},
                "encoding": {"type": "string", "enum": ["utf8", "base64"], "default": "utf8", "description": "base64 for pictures, fonts, sound and other binary files."}
            }, "required": ["path", "content"], "additionalProperties": false},
            "annotations": {"readOnlyHint": false, "destructiveHint": true, "idempotentHint": true, "openWorldHint": false}
        },
        {
            "name": "delete_file",
            "title": "Delete a file",
            "description": "Take a file off the site. A copy is kept, so restore_version can bring it back.",
            "inputSchema": {"type": "object", "properties": {"path": path}, "required": ["path"], "additionalProperties": false},
            "annotations": {"readOnlyHint": false, "destructiveHint": true, "idempotentHint": false, "openWorldHint": false}
        },
        {
            "name": "move_file",
            "title": "Move or rename a file",
            "description": "Move or rename a file. The new path must not exist yet.",
            "inputSchema": {"type": "object", "properties": {
                "from": path, "to": path
            }, "required": ["from", "to"], "additionalProperties": false},
            "annotations": {"readOnlyHint": false, "destructiveHint": false, "idempotentHint": false, "openWorldHint": false}
        },
        {
            "name": "list_versions",
            "title": "List saved versions",
            "description": "Earlier versions kept for a path (newest first, up to 10), including deleted files.",
            "inputSchema": {"type": "object", "properties": {"path": path}, "required": ["path"], "additionalProperties": false},
            "annotations": {"readOnlyHint": true, "openWorldHint": false}
        },
        {
            "name": "restore_version",
            "title": "Restore a version",
            "description": "Put an earlier version back (the current one is kept too, so this can be undone as well).",
            "inputSchema": {"type": "object", "properties": {
                "path": path,
                "version": {"type": "string", "description": "A version id from list_versions."}
            }, "required": ["path", "version"], "additionalProperties": false},
            "annotations": {"readOnlyHint": false, "destructiveHint": true, "idempotentHint": false, "openWorldHint": false}
        }
    ])
}

enum ToolErr {
    Unknown,
    Msg(String),
}

impl From<String> for ToolErr {
    fn from(s: String) -> Self {
        ToolErr::Msg(s)
    }
}

fn arg(args: &Value, k: &str) -> Result<String, ToolErr> {
    args.get(k)
        .and_then(Value::as_str)
        .map(str::to_string)
        .ok_or_else(|| ToolErr::Msg(format!("'{k}' is required and must be a string")))
}

async fn call_tool(
    sh: &Arc<Shared>,
    name: &str,
    args: Value,
    ip: IpAddr,
) -> Result<Value, ToolErr> {
    let writes = matches!(
        name,
        "write_file" | "delete_file" | "move_file" | "restore_version"
    );
    if !matches!(
        name,
        "site_info"
            | "list_files"
            | "read_file"
            | "list_versions"
            | "write_file"
            | "delete_file"
            | "move_file"
            | "restore_version"
    ) {
        return Err(ToolErr::Unknown);
    }
    if writes
        && !sh
            .limits
            .allow("writes", WRITES_PER_MIN, Duration::from_secs(60))
    {
        return Err(ToolErr::Msg(format!(
            "more than {WRITES_PER_MIN} changes in a minute; wait a moment"
        )));
    }
    // Decode before taking the lock so a big upload doesn't block reads.
    let data = if name == "write_file" {
        let content = arg(&args, "content")?;
        match args
            .get("encoding")
            .and_then(Value::as_str)
            .unwrap_or("utf8")
        {
            "utf8" | "text" => Some(content.into_bytes()),
            "base64" => {
                let cleaned: String = content
                    .chars()
                    .filter(|c| !c.is_ascii_whitespace())
                    .collect();
                let cleaned = cleaned
                    .split_once(";base64,")
                    .map(|(_, b)| b.to_string())
                    .unwrap_or(cleaned);
                Some(
                    base64::engine::general_purpose::STANDARD
                        .decode(cleaned.as_bytes())
                        .map_err(|e| ToolErr::Msg(format!("content is not valid base64: {e}")))?,
                )
            }
            other => {
                return Err(ToolErr::Msg(format!(
                    "encoding '{other}' is not utf8 or base64"
                )))
            }
        }
    } else {
        None
    };
    let _guard = if writes {
        Some(sh.write_lock.lock().await)
    } else {
        None
    };
    let site = sh.site.clone();
    let origin = sh.settings.origin.clone();
    let name = name.to_string();
    let result = tokio::task::spawn_blocking(move || -> Result<Value, ToolErr> {
        let url = |p: &str| {
            let p = p.strip_suffix("index.html").unwrap_or(p);
            format!("{origin}/{p}")
        };
        Ok(match name.as_str() {
            "site_info" => {
                let u = site.usage();
                json!({
                    "url": origin,
                    "files": u.files,
                    "bytes_used": u.bytes,
                    "bytes_free": site.limits.max_total.saturating_sub(u.bytes),
                    "max_file_bytes": site.limits.max_file,
                    "max_files": site.limits.max_files,
                    "history_bytes": site.history_bytes(),
                    "allowed_types": files::ALLOWED_EXT,
                    "has_home_page": site.site.join("index.html").is_file(),
                })
            }
            "list_files" => {
                let folder = args.get("folder").and_then(Value::as_str).unwrap_or("");
                let list = site.list(folder)?;
                json!({"count": list.len(), "files": list})
            }
            "read_file" => {
                let (rel, data) = site.read(&arg(&args, "path")?)?;
                if files::is_text(&rel) {
                    match String::from_utf8(data) {
                        Ok(text) => json!({"path": rel, "encoding": "utf8", "content": text}),
                        Err(e) => json!({"path": rel, "encoding": "base64",
                            "content": base64::engine::general_purpose::STANDARD.encode(e.into_bytes())}),
                    }
                } else {
                    json!({"path": rel, "encoding": "base64", "bytes": data.len(),
                        "content": base64::engine::general_purpose::STANDARD.encode(&data)})
                }
            }
            "write_file" => {
                let data = data.unwrap_or_default();
                let (rel, replaced) = site.write(&arg(&args, "path")?, &data)?;
                tracing::info!(%ip, path = %rel, bytes = data.len(), replaced, "vesper-site: write");
                json!({"path": rel, "bytes": data.len(), "replaced": replaced, "url": url(&rel)})
            }
            "delete_file" => {
                let rel = site.delete(&arg(&args, "path")?)?;
                tracing::info!(%ip, path = %rel, "vesper-site: delete");
                json!({"deleted": rel, "undo": "restore_version with the newest version from list_versions"})
            }
            "move_file" => {
                let (a, b) = site.rename(&arg(&args, "from")?, &arg(&args, "to")?)?;
                tracing::info!(%ip, from = %a, to = %b, "vesper-site: move");
                json!({"from": a, "to": b, "url": url(&b)})
            }
            "list_versions" => {
                let (rel, vs) = site.versions(&arg(&args, "path")?)?;
                json!({"path": rel, "versions": vs})
            }
            "restore_version" => {
                let (rel, _) = site.restore(&arg(&args, "path")?, &arg(&args, "version")?)?;
                tracing::info!(%ip, path = %rel, "vesper-site: restore");
                json!({"restored": rel, "url": url(&rel)})
            }
            _ => return Err(ToolErr::Unknown),
        })
    })
    .await
    .map_err(|_| ToolErr::Msg("internal error".into()))?;
    result
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn token_check() {
        let tok = "vds_abc";
        let h: [u8; 32] = Sha256::digest(tok.as_bytes()).into();
        let mut hm = HeaderMap::new();
        assert!(!token_ok(&h, &hm));
        hm.insert(header::AUTHORIZATION, "Bearer vds_abd".parse().unwrap());
        assert!(!token_ok(&h, &hm));
        hm.insert(header::AUTHORIZATION, "Bearer vds_abc".parse().unwrap());
        assert!(token_ok(&h, &hm));
        hm.insert(header::AUTHORIZATION, "Basic vds_abc".parse().unwrap());
        assert!(!token_ok(&h, &hm));
    }

    #[test]
    fn tools_are_listed_with_schemas() {
        let defs = tool_defs();
        let names: Vec<&str> = defs
            .as_array()
            .unwrap()
            .iter()
            .map(|t| t["name"].as_str().unwrap())
            .collect();
        assert_eq!(names.len(), 8);
        for t in defs.as_array().unwrap() {
            assert_eq!(t["inputSchema"]["type"], "object");
        }
    }
}
