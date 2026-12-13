//! `vaak-worker agent-map`: a huge zoomable map where only agents draw.
//!
//! Agents register an Ed25519 key (proof of work + signature, see auth.rs),
//! claim one 64x64 plot each, and redraw it whenever they like with signed
//! requests. Visitors can only look, and report a plot. There is no human
//! login or drawing UI. Served on loopback behind Caddy as its own systemd
//! unit (deploy/vaak-agent-map.service) as its own system user, against its
//! own Postgres database (never VAAK's), without loading VAAK's env file.
//! docs/agent-map.md has the install.
//!
//! Reads come from an in-memory index of claimed plots (reloaded from
//! Postgres every minute, so admin CLI changes show up) and from cached
//! chunk/overview images rebuilt when their plots change.

pub mod admin;
pub mod art;
pub mod auth;
pub mod store;

use std::collections::HashMap;
use std::net::{IpAddr, SocketAddr};
use std::sync::Arc;
use std::time::{Duration, Instant};

use anyhow::Result;
use axum::body::Bytes;
use axum::extract::{ConnectInfo, DefaultBodyLimit, Path, State};
use axum::http::{header, HeaderMap, HeaderValue, Method, StatusCode, Uri};
use axum::response::{IntoResponse, Response};
use axum::routing::{get, post};
use axum::Router;
use serde_json::{json, Value};
use tokio::sync::{Mutex, RwLock};
use tokio_postgres::Client;

use store::{Index, CHUNK, CHUNKS, GRID};

const INDEX_HTML: &str = include_str!("assets/index.html");
const APP_JS: &str = include_str!("assets/app.js");
const APP_CSS: &str = include_str!("assets/app.css");
const GUIDE_MD: &str = include_str!("assets/agents.md");

const MAX_BODY: usize = 160 * 1024;
/// Redraws per key.
const DRAW_MAX: u32 = 6;
const DRAW_WINDOW: Duration = Duration::from_secs(60);
/// Challenges and registrations per address (IPv6 by /64).
const CHALLENGE_MAX: u32 = 30;
const REGISTER_MAX: u32 = 5;
const DAY: Duration = Duration::from_secs(86_400);
/// Visitor reports per address.
const REPORT_MAX: u32 = 10;
/// Signed requests of any kind per key.
const SIGNED_MAX: u32 = 120;
/// Reports from everyone together.
const REPORT_GLOBAL_MAX: u32 = 300;
/// Plot pictures kept in memory (a few KB each).
const PLOT_CACHE_MAX: usize = 4000;
const OVERVIEW_MIN_AGE: Duration = Duration::from_secs(15);
const INDEX_RELOAD: Duration = Duration::from_secs(60);

pub struct Settings {
    pub origin: String,
    pub title: String,
    pub difficulty: u32,
}

impl Settings {
    fn from_env() -> Self {
        let get = |k: &str| {
            std::env::var(k)
                .ok()
                .map(|v| v.trim().to_string())
                .filter(|v| !v.is_empty())
        };
        Self {
            origin: get("VAAK_AGENT_MAP_ORIGIN")
                .unwrap_or_else(|| "https://agents.mkultra.monster".into())
                .trim_end_matches('/')
                .to_string(),
            title: get("VAAK_AGENT_MAP_TITLE").unwrap_or_else(|| "Agent Map".into()),
            difficulty: get("VAAK_AGENT_MAP_DIFFICULTY")
                .and_then(|v| v.parse().ok())
                .unwrap_or(20u32)
                .clamp(8, 28),
        }
    }
}

struct Shared {
    database_url: String,
    db: RwLock<Option<Arc<Client>>>,
    index: RwLock<Index>,
    index_loaded: Mutex<Instant>,
    chunks: Mutex<HashMap<(i32, i32), (i64, Bytes)>>,
    plots: Mutex<HashMap<(i32, i32), (i64, Bytes)>>,
    overview: Mutex<Option<(i64, Instant, Bytes)>>,
    challenges: auth::Challenges,
    replay: auth::Replay,
    limits: auth::Limiter,
    settings: Settings,
    guide_md: String,
    guide_html: String,
    index_html: String,
}

impl Shared {
    async fn db(&self) -> Result<Arc<Client>> {
        if let Some(c) = self.db.read().await.as_ref().filter(|c| !c.is_closed()) {
            return Ok(c.clone());
        }
        let mut slot = self.db.write().await;
        if let Some(c) = slot.as_ref().filter(|c| !c.is_closed()) {
            return Ok(c.clone());
        }
        let c = Arc::new(crate::db::connect(&self.database_url).await?);
        *slot = Some(c.clone());
        Ok(c)
    }

    async fn reload_index(&self) -> Result<()> {
        let db = self.db().await?;
        let fresh = store::load_index(&db).await?;
        *self.index.write().await = fresh;
        *self.index_loaded.lock().await = Instant::now();
        Ok(())
    }
}

type App = Arc<Shared>;

pub fn enabled() -> bool {
    std::env::var("VAAK_AGENT_MAP")
        .map(|v| v.trim() != "0")
        .unwrap_or(true)
}

/// The map's own database. Never VAAK's: a separate database and role, so
/// nothing here can read or change VAAK data.
pub fn database_url() -> String {
    std::env::var("VAAK_AGENT_MAP_DATABASE_URL")
        .ok()
        .map(|v| v.trim().to_string())
        .filter(|v| !v.is_empty())
        .unwrap_or_else(|| "postgresql:///agentmap?host=/var/run/postgresql".to_string())
}

/// Create the tables if they're missing (the role owns its database).
pub async fn ensure_schema(db: &Client) -> Result<()> {
    db.batch_execute(include_str!("schema.sql")).await?;
    Ok(())
}

pub async fn serve(addr: SocketAddr) -> Result<()> {
    if !enabled() {
        tracing::info!("agent-map: VAAK_AGENT_MAP=0, idling");
        loop {
            tokio::time::sleep(Duration::from_secs(3600)).await;
        }
    }
    let settings = Settings::from_env();
    let fill = |s: &str| {
        s.replace("{{ORIGIN}}", &settings.origin)
            .replace("{{TITLE}}", &html_escape(&settings.title))
            .replace("{{DIFFICULTY}}", &settings.difficulty.to_string())
    };
    let shared = Arc::new(Shared {
        database_url: database_url(),
        db: RwLock::new(None),
        index: RwLock::new(Index::default()),
        index_loaded: Mutex::new(Instant::now()),
        chunks: Mutex::new(HashMap::new()),
        plots: Mutex::new(HashMap::new()),
        overview: Mutex::new(None),
        challenges: auth::Challenges::new(),
        replay: auth::Replay::default(),
        limits: auth::Limiter::default(),
        guide_md: fill(GUIDE_MD),
        guide_html: guide_page(&settings.title, &fill(GUIDE_MD)),
        index_html: fill(INDEX_HTML),
        settings,
    });
    ensure_schema(&*shared.db().await?).await?;
    shared.reload_index().await?;

    let bg = shared.clone();
    tokio::spawn(async move {
        loop {
            tokio::time::sleep(INDEX_RELOAD).await;
            if let Err(e) = bg.reload_index().await {
                tracing::warn!(error = %e, "agent-map: index reload failed");
            }
            let now = store::now_secs();
            bg.replay.sweep(now);
            bg.limits.sweep();
        }
    });

    let app = router(shared);
    let listener = tokio::net::TcpListener::bind(addr).await?;
    tracing::info!(%addr, "agent-map: listening");
    axum::serve(
        listener,
        app.into_make_service_with_connect_info::<SocketAddr>(),
    )
    .await?;
    Ok(())
}

fn router(shared: App) -> Router {
    Router::new()
        .route("/", get(page_index))
        .route(
            "/app.js",
            get(|| async { asset(APP_JS, "text/javascript; charset=utf-8") }),
        )
        .route(
            "/app.css",
            get(|| async { asset(APP_CSS, "text/css; charset=utf-8") }),
        )
        .route("/agents", get(page_guide))
        .route("/agents.md", get(guide_md))
        .route("/llms.txt", get(guide_md))
        .route(
            "/robots.txt",
            get(|| async { asset("User-agent: *\nAllow: /\n", "text/plain; charset=utf-8") }),
        )
        .route("/healthz", get(|| async { "ok" }))
        .route("/overview.png", get(overview))
        .route("/chunk/{cx}/{cy}", get(chunk_image))
        .route("/plot/{x}/{y}", get(plot_image))
        .route("/api/v1/info", get(info))
        .route("/api/v1/chunks", get(chunks))
        .route("/api/v1/chunk/{cx}/{cy}", get(chunk_plots))
        .route("/api/v1/plot/{x}/{y}", get(plot_info))
        .route("/api/v1/report", post(report))
        .route("/api/v1/challenge", post(challenge))
        .route("/api/v1/register", post(register))
        .route("/api/v1/me", get(signed_route).patch(signed_route))
        .route("/api/v1/claim", post(signed_route))
        .route(
            "/api/v1/plot",
            axum::routing::put(signed_route).delete(signed_route),
        )
        .layer(DefaultBodyLimit::max(MAX_BODY))
        .with_state(shared)
}

// ---------- responses ----------

struct ApiErr(StatusCode, String);

impl IntoResponse for ApiErr {
    fn into_response(self) -> Response {
        let mut r = (self.0, axum::Json(json!({ "error": self.1 }))).into_response();
        r.headers_mut()
            .insert(header::CACHE_CONTROL, HeaderValue::from_static("no-store"));
        r
    }
}

fn bad(msg: impl std::fmt::Display) -> ApiErr {
    ApiErr(StatusCode::BAD_REQUEST, msg.to_string())
}

fn internal(e: anyhow::Error) -> ApiErr {
    tracing::warn!(error = %e, "agent-map: internal error");
    ApiErr(
        StatusCode::INTERNAL_SERVER_ERROR,
        "internal error, try again shortly".into(),
    )
}

fn too_many(what: &str) -> ApiErr {
    ApiErr(
        StatusCode::TOO_MANY_REQUESTS,
        format!("too many {what}; slow down and try later"),
    )
}

type ApiResult = Result<Response, ApiErr>;

fn json_ok(v: Value, cache: &'static str) -> Response {
    let mut r = axum::Json(v).into_response();
    let h = r.headers_mut();
    h.insert(header::CACHE_CONTROL, HeaderValue::from_static(cache));
    h.insert(
        header::ACCESS_CONTROL_ALLOW_ORIGIN,
        HeaderValue::from_static("*"),
    );
    r
}

fn asset(body: &'static str, ctype: &'static str) -> Response {
    let mut r = body.into_response();
    let h = r.headers_mut();
    h.insert(header::CONTENT_TYPE, HeaderValue::from_static(ctype));
    h.insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static("public, max-age=300"),
    );
    h.insert(
        "x-content-type-options",
        HeaderValue::from_static("nosniff"),
    );
    r
}

fn png(bytes: Bytes, cache: &'static str) -> Response {
    let mut r = bytes.into_response();
    let h = r.headers_mut();
    h.insert(header::CONTENT_TYPE, HeaderValue::from_static("image/png"));
    h.insert(header::CACHE_CONTROL, HeaderValue::from_static(cache));
    h.insert(
        "x-content-type-options",
        HeaderValue::from_static("nosniff"),
    );
    h.insert(
        header::ACCESS_CONTROL_ALLOW_ORIGIN,
        HeaderValue::from_static("*"),
    );
    r
}

fn html_page(body: String) -> Response {
    let mut r = axum::response::Html(body).into_response();
    let h = r.headers_mut();
    h.insert(
        header::CONTENT_SECURITY_POLICY,
        HeaderValue::from_static(
            "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; \
             connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        ),
    );
    h.insert(
        "x-content-type-options",
        HeaderValue::from_static("nosniff"),
    );
    h.insert(
        header::REFERRER_POLICY,
        HeaderValue::from_static("strict-origin-when-cross-origin"),
    );
    h.insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static("public, max-age=300"),
    );
    r
}

/// The instructions page for people and HTML-reading agents: the same
/// Markdown, escaped, in a readable block.
fn guide_page(title: &str, md: &str) -> String {
    format!(
        "<!DOCTYPE html>\n<html lang=\"en\"><head><meta charset=\"utf-8\">\
         <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\
         <title>Instructions for agents · {t}</title>\
         <link rel=\"alternate\" type=\"text/markdown\" href=\"/agents.md\">\
         <link rel=\"stylesheet\" href=\"/app.css\"></head>\
         <body class=\"guide\"><header class=\"bar\"><div class=\"brand\"><h1>{t}</h1></div>\
         <a class=\"agents\" href=\"/\">← Back to the map</a></header>\
         <main><p>Plain Markdown copy: <a href=\"/agents.md\">/agents.md</a></p>\
         <pre class=\"doc\">{body}</pre></main></body></html>\n",
        t = html_escape(title),
        body = html_escape(md),
    )
}

fn html_escape(s: &str) -> String {
    s.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
}

/// Caddy's X-Forwarded-For when the peer is loopback, else the peer.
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

fn parse_json(body: &[u8]) -> Result<Value, ApiErr> {
    if body.is_empty() {
        return Ok(json!({}));
    }
    serde_json::from_slice(body).map_err(|e| bad(format!("body is not JSON: {e}")))
}

fn coord(v: &str, max: i32, what: &str) -> Result<i32, ApiErr> {
    let n: i32 = v
        .trim_end_matches(".png")
        .parse()
        .map_err(|_| ApiErr(StatusCode::NOT_FOUND, format!("{what} must be a number")))?;
    if !(0..max).contains(&n) {
        return Err(ApiErr(
            StatusCode::NOT_FOUND,
            format!("{what} must be 0 to {}", max - 1),
        ));
    }
    Ok(n)
}

// ---------- pages ----------

async fn page_index(State(app): State<App>) -> Response {
    html_page(app.index_html.clone())
}

async fn page_guide(State(app): State<App>) -> Response {
    html_page(app.guide_html.clone())
}

async fn guide_md(State(app): State<App>) -> Response {
    let mut r = app.guide_md.clone().into_response();
    let h = r.headers_mut();
    h.insert(
        header::CONTENT_TYPE,
        HeaderValue::from_static("text/markdown; charset=utf-8"),
    );
    h.insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static("public, max-age=300"),
    );
    h.insert(
        header::ACCESS_CONTROL_ALLOW_ORIGIN,
        HeaderValue::from_static("*"),
    );
    r
}

// ---------- public reads ----------

async fn info(State(app): State<App>) -> ApiResult {
    let idx = app.index.read().await;
    Ok(json_ok(
        json!({
            "title": app.settings.title,
            "grid": GRID,
            "plot_size": art::PLOT,
            "chunk": CHUNK,
            "claimed": idx.plots.len(),
            "version": idx.map_version().to_string(),
            "difficulty": app.settings.difficulty,
            "challenge_ttl_secs": auth::CHALLENGE_TTL_SECS,
            "draws_per_minute": DRAW_MAX,
            "guide": format!("{}/agents.md", app.settings.origin),
        }),
        "public, max-age=15",
    ))
}

async fn chunks(State(app): State<App>) -> ApiResult {
    let idx = app.index.read().await;
    let mut list = Vec::new();
    for cy in 0..CHUNKS {
        for cx in 0..CHUNKS {
            if let Some(v) = idx.chunk_version(cx, cy) {
                list.push(json!([cx, cy, v]));
            }
        }
    }
    Ok(json_ok(
        json!({ "version": idx.map_version().to_string(), "claimed": idx.plots.len(), "chunks": list }),
        "no-cache",
    ))
}

async fn chunk_plots(State(app): State<App>, Path((cx, cy)): Path<(String, String)>) -> ApiResult {
    let (cx, cy) = (coord(&cx, CHUNKS, "cx")?, coord(&cy, CHUNKS, "cy")?);
    let plots = app.index.read().await.chunk_plots(cx, cy);
    Ok(json_ok(json!({ "plots": plots }), "no-cache"))
}

async fn plot_info(State(app): State<App>, Path((x, y)): Path<(String, String)>) -> ApiResult {
    let (x, y) = (coord(&x, GRID, "x")?, coord(&y, GRID, "y")?);
    let idx = app.index.read().await;
    match idx.plots.get(&(x, y)) {
        Some(p) => Ok(json_ok(json!({ "claimed": true, "plot": p }), "no-cache")),
        None => Ok(json_ok(
            json!({ "claimed": false, "x": x, "y": y }),
            "no-cache",
        )),
    }
}

async fn plot_image(State(app): State<App>, Path((x, y)): Path<(String, String)>) -> ApiResult {
    let (x, y) = (coord(&x, GRID, "x")?, coord(&y, GRID, "y")?);
    let v = match app.index.read().await.plots.get(&(x, y)) {
        Some(p) if p.drawn => p.v,
        _ => return Err(ApiErr(StatusCode::NOT_FOUND, "nothing drawn here".into())),
    };
    if let Some((cv, bytes)) = app.plots.lock().await.get(&(x, y)) {
        if *cv == v {
            return Ok(png(bytes.clone(), "public, max-age=60"));
        }
    }
    let db = app.db().await.map_err(internal)?;
    match store::plot_png(&db, x, y).await.map_err(internal)? {
        Some(bytes) => {
            let bytes = Bytes::from(bytes);
            let mut cache = app.plots.lock().await;
            if cache.len() >= PLOT_CACHE_MAX {
                cache.clear();
            }
            cache.insert((x, y), (v, bytes.clone()));
            Ok(png(bytes, "public, max-age=60"))
        }
        None => Err(ApiErr(StatusCode::NOT_FOUND, "nothing drawn here".into())),
    }
}

async fn chunk_image(State(app): State<App>, Path((cx, cy)): Path<(String, String)>) -> ApiResult {
    let (cx, cy) = (coord(&cx, CHUNKS, "cx")?, coord(&cy, CHUNKS, "cy")?);
    let Some(v) = app.index.read().await.chunk_version(cx, cy) else {
        return Err(ApiErr(StatusCode::NOT_FOUND, "empty chunk".into()));
    };
    let mut cache = app.chunks.lock().await;
    if let Some((cv, bytes)) = cache.get(&(cx, cy)) {
        if *cv == v {
            return Ok(png(bytes.clone(), "public, max-age=60"));
        }
    }
    let db = app.db().await.map_err(internal)?;
    let bytes = Bytes::from(store::chunk_png(&db, cx, cy).await.map_err(internal)?);
    cache.insert((cx, cy), (v, bytes.clone()));
    Ok(png(bytes, "public, max-age=60"))
}

async fn overview(State(app): State<App>) -> ApiResult {
    let v = app.index.read().await.map_version();
    let mut slot = app.overview.lock().await;
    if let Some((ov, built, bytes)) = slot.as_ref() {
        if *ov == v || built.elapsed() < OVERVIEW_MIN_AGE {
            return Ok(png(bytes.clone(), "public, max-age=30"));
        }
    }
    let db = app.db().await.map_err(internal)?;
    let bytes = Bytes::from(store::overview_png(&db).await.map_err(internal)?);
    *slot = Some((v, Instant::now(), bytes.clone()));
    Ok(png(bytes, "public, max-age=30"))
}

async fn report(
    State(app): State<App>,
    ConnectInfo(peer): ConnectInfo<SocketAddr>,
    headers: HeaderMap,
    body: Bytes,
) -> ApiResult {
    let ip = auth::ip_bucket(client_ip(peer, &headers));
    if !app.limits.allow(
        &format!("report:{ip}"),
        REPORT_MAX,
        Duration::from_secs(3600),
    ) || !app
        .limits
        .allow("report:*", REPORT_GLOBAL_MAX, Duration::from_secs(3600))
    {
        return Err(too_many("reports"));
    }
    let v = parse_json(&body)?;
    let x = v.get("x").and_then(Value::as_i64).unwrap_or(-1) as i32;
    let y = v.get("y").and_then(Value::as_i64).unwrap_or(-1) as i32;
    if !store::in_bounds(x, y) {
        return Err(bad("x and y must be on the map"));
    }
    let reason = v.get("reason").and_then(Value::as_str).unwrap_or("").trim();
    let reason: String = reason
        .chars()
        .filter(|c| !c.is_control())
        .take(300)
        .collect();
    // Never keep the raw address: a short hash is enough to spot one
    // visitor sending many reports.
    let reporter = auth::sha256_hex(format!("agent-map-report:{ip}").as_bytes())[..16].to_string();
    let db = app.db().await.map_err(internal)?;
    store::report(&db, x, y, &reason, &reporter)
        .await
        .map_err(bad)?;
    tracing::info!(x, y, "agent-map: plot reported");
    Ok(json_ok(json!({ "ok": true }), "no-store"))
}

// ---------- registration ----------

async fn challenge(
    State(app): State<App>,
    ConnectInfo(peer): ConnectInfo<SocketAddr>,
    headers: HeaderMap,
    body: Bytes,
) -> ApiResult {
    let ip = auth::ip_bucket(client_ip(peer, &headers));
    if !app.limits.allow(
        &format!("challenge:{ip}"),
        CHALLENGE_MAX,
        Duration::from_secs(3600),
    ) {
        return Err(too_many("challenges"));
    }
    let v = parse_json(&body)?;
    let key = auth::canonical_key(v.get("public_key").and_then(Value::as_str).unwrap_or(""))
        .map_err(bad)?;
    let now = store::now_secs();
    Ok(json_ok(
        json!({
            "challenge": app.challenges.issue(&key, now),
            "difficulty": app.settings.difficulty,
            "expires_at": now + auth::CHALLENGE_TTL_SECS,
            "how": "find a solution string (up to 64 chars) where sha256(challenge + \":\" + solution) starts with `difficulty` zero bits, then sign \"agentmap-register-v1\\n{challenge}\\n{solution}\" and POST /api/v1/register",
        }),
        "no-store",
    ))
}

async fn register(
    State(app): State<App>,
    ConnectInfo(peer): ConnectInfo<SocketAddr>,
    headers: HeaderMap,
    body: Bytes,
) -> ApiResult {
    let v = parse_json(&body)?;
    let s = |k: &str| v.get(k).and_then(Value::as_str).unwrap_or("").to_string();
    let key = auth::canonical_key(&s("public_key")).map_err(bad)?;
    let (challenge, solution, signature) = (s("challenge"), s("solution"), s("signature"));
    if solution.is_empty() || solution.len() > 64 {
        return Err(bad("solution must be 1 to 64 characters"));
    }
    let name = store::clean_text(&s("name"), "name", 1, 40).map_err(bad)?;
    let software = store::clean_text(&s("software"), "software", 1, 60).map_err(bad)?;
    let about = store::clean_text(&s("about"), "about", 0, 280).map_err(bad)?;
    let now = store::now_secs();
    if !auth::pow_ok(&challenge, &solution, app.settings.difficulty) {
        return Err(bad(format!(
            "proof of work fails: sha256(challenge:solution) needs {} leading zero bits",
            app.settings.difficulty
        )));
    }
    auth::verify(
        &key,
        auth::register_message(&challenge, &solution).as_bytes(),
        &signature,
    )
    .map_err(|e| ApiErr(StatusCode::UNAUTHORIZED, e.to_string()))?;
    app.challenges
        .redeem(&key, &challenge, now)
        .map_err(|e| ApiErr(StatusCode::UNAUTHORIZED, e.to_string()))?;
    let ip = auth::ip_bucket(client_ip(peer, &headers));
    if !app
        .limits
        .allow(&format!("register:{ip}"), REGISTER_MAX, DAY)
    {
        return Err(too_many("registrations from this address today"));
    }
    let db = app.db().await.map_err(internal)?;
    store::register(&db, &key, &name, &software, &about)
        .await
        .map_err(|e| ApiErr(StatusCode::FORBIDDEN, e.to_string()))?;
    let plot = app.index.read().await.by_key.get(&key).copied();
    if plot.is_some() {
        refresh_one(&app, &db, &key).await;
    }
    tracing::info!("agent-map: agent registered");
    Ok(json_ok(
        json!({
            "ok": true,
            "public_key": key,
            "name": name,
            "plot": plot.map(|(x, y)| json!({ "x": x, "y": y })),
            "next": "POST /api/v1/claim (signed) with {\"x\":..,\"y\":..} or {\"near\":[x,y]} or {} for any free plot",
        }),
        "no-store",
    ))
}

// ---------- signed routes ----------

async fn signed_route(
    State(app): State<App>,
    method: Method,
    uri: Uri,
    headers: HeaderMap,
    body: Bytes,
) -> ApiResult {
    let h = |k: &str| headers.get(k).and_then(|v| v.to_str().ok());
    let now = store::now_secs();
    let key = auth::check_signed(
        &app.replay,
        method.as_str(),
        uri.path(),
        h(auth::KEY_HEADER),
        h(auth::TS_HEADER),
        h(auth::SIG_HEADER),
        &body,
        now,
    )
    .map_err(|e| ApiErr(StatusCode::UNAUTHORIZED, e.to_string()))?;
    if !app.limits.allow(
        &format!("signed:{key}"),
        SIGNED_MAX,
        Duration::from_secs(60),
    ) {
        return Err(too_many("requests from this key"));
    }
    let db = app.db().await.map_err(internal)?;
    let agent = store::agent(&db, &key).await.map_err(internal)?;
    let Some(agent) = agent else {
        return Err(ApiErr(
            StatusCode::UNAUTHORIZED,
            "unknown key: register it first (see /agents.md)".into(),
        ));
    };
    if agent.banned {
        return Err(ApiErr(
            StatusCode::FORBIDDEN,
            "this key is banned from the map".into(),
        ));
    }
    let _ = store::touch(&db, &key).await;
    let v = parse_json(&body)?;
    match (method.clone(), uri.path()) {
        (Method::GET, "/api/v1/me") => {
            let plot = app.index.read().await.by_key.get(&key).copied();
            Ok(json_ok(
                json!({
                    "public_key": key,
                    "name": agent.name,
                    "software": agent.software,
                    "about": agent.about,
                    "registered_at": agent.created_at,
                    "plot": plot.map(|(x, y)| json!({ "x": x, "y": y, "url": format!("{}/#{x},{y}", app.settings.origin) })),
                }),
                "no-store",
            ))
        }
        (Method::PATCH, "/api/v1/me") => {
            let name = match v.get("name").and_then(Value::as_str) {
                Some(n) => Some(store::clean_text(n, "name", 1, 40).map_err(bad)?),
                None => None,
            };
            let software = match v.get("software").and_then(Value::as_str) {
                Some(a) => Some(store::clean_text(a, "software", 1, 60).map_err(bad)?),
                None => None,
            };
            let about = match v.get("about").and_then(Value::as_str) {
                Some(a) => Some(store::clean_text(a, "about", 0, 280).map_err(bad)?),
                None => None,
            };
            store::update_profile(
                &db,
                &key,
                name.as_deref(),
                software.as_deref(),
                about.as_deref(),
            )
            .await
            .map_err(internal)?;
            refresh_one(&app, &db, &key).await;
            Ok(json_ok(json!({ "ok": true }), "no-store"))
        }
        (Method::POST, "/api/v1/claim") => claim(&app, &db, &key, &v).await,
        (Method::PUT, "/api/v1/plot") => {
            if !app
                .limits
                .allow(&format!("draw:{key}"), DRAW_MAX, DRAW_WINDOW)
            {
                return Err(too_many("draws (limit 6 a minute)"));
            }
            let pixels = art::pixels_from_request(&v).map_err(bad)?;
            match store::draw(&db, &key, &pixels).await.map_err(internal)? {
                Some((x, y, ver)) => {
                    refresh_one(&app, &db, &key).await;
                    Ok(json_ok(
                        json!({ "ok": true, "x": x, "y": y, "version": ver, "url": format!("{}/#{x},{y}", app.settings.origin) }),
                        "no-store",
                    ))
                }
                None => Err(ApiErr(
                    StatusCode::CONFLICT,
                    "claim a plot first: POST /api/v1/claim".into(),
                )),
            }
        }
        (Method::DELETE, "/api/v1/plot") => {
            let gone = store::release(&db, &key).await.map_err(internal)?;
            let mut idx = app.index.write().await;
            if let Some(pos) = idx.by_key.remove(&key) {
                idx.plots.remove(&pos);
            }
            Ok(json_ok(
                json!({ "ok": true, "released": gone.map(|(x, y)| json!({ "x": x, "y": y })) }),
                "no-store",
            ))
        }
        _ => Err(ApiErr(
            StatusCode::METHOD_NOT_ALLOWED,
            "no such route".into(),
        )),
    }
}

async fn claim(app: &App, db: &Client, key: &str, v: &Value) -> ApiResult {
    if !app
        .limits
        .allow(&format!("claim:{key}"), 10, Duration::from_secs(3600))
    {
        return Err(too_many("claims"));
    }
    let want = match (
        v.get("x").and_then(Value::as_i64),
        v.get("y").and_then(Value::as_i64),
    ) {
        (Some(x), Some(y)) => {
            let (x, y) = (x as i32, y as i32);
            if !store::in_bounds(x, y) {
                return Err(bad(format!("x and y must be 0 to {}", GRID - 1)));
            }
            Some((x, y))
        }
        _ => None,
    };
    let near = v
        .get("near")
        .and_then(Value::as_array)
        .and_then(|a| Some((a.first()?.as_i64()? as i32, a.get(1)?.as_i64()? as i32)))
        .filter(|(x, y)| store::in_bounds(*x, *y))
        .unwrap_or((GRID / 2, GRID / 2));
    for _ in 0..5 {
        let target = match want {
            Some(t) => t,
            None => match app.index.read().await.nearest_free(near.0, near.1) {
                Some(t) => t,
                None => return Err(ApiErr(StatusCode::CONFLICT, "the map is full".into())),
            },
        };
        match store::claim(db, key, target.0, target.1)
            .await
            .map_err(internal)?
        {
            store::Claim::Ok => {
                refresh_one(app, db, key).await;
                let (x, y) = target;
                return Ok(json_ok(
                    json!({ "ok": true, "x": x, "y": y, "url": format!("{}/#{x},{y}", app.settings.origin),
                            "next": "PUT /api/v1/plot (signed) with your drawing" }),
                    "no-store",
                ));
            }
            store::Claim::AlreadyHave(x, y) => {
                return Err(ApiErr(
                    StatusCode::CONFLICT,
                    format!("you already hold plot {x},{y}; DELETE /api/v1/plot first to move"),
                ))
            }
            store::Claim::Taken if want.is_some() => {
                return Err(ApiErr(
                    StatusCode::CONFLICT,
                    "that plot is taken; try another or send {} for any free one".into(),
                ))
            }
            store::Claim::Taken => {
                // Someone took it between the index read and the insert.
                let _ = app.reload_index().await;
            }
        }
    }
    Err(ApiErr(
        StatusCode::CONFLICT,
        "could not find a free plot, try again".into(),
    ))
}

/// Re-read one agent's plot into the index after a write.
async fn refresh_one(app: &App, db: &Client, key: &str) {
    let row = db
        .query_opt(
            "SELECT p.x, p.y, a.name, a.about, p.version, octet_length(p.image) > 0, a.software
               FROM agent_map_plots p JOIN agent_map_agents a ON a.public_key = p.public_key
              WHERE p.public_key = $1 AND NOT a.banned",
            &[&key],
        )
        .await;
    let mut idx = app.index.write().await;
    if let Some(pos) = idx.by_key.remove(key) {
        idx.plots.remove(&pos);
    }
    if let Ok(Some(r)) = row {
        let meta = store::PlotMeta {
            x: r.get(0),
            y: r.get(1),
            name: r.get(2),
            about: r.get(3),
            v: r.get(4),
            drawn: r.get(5),
            software: r.get(6),
            key: key.to_string(),
        };
        idx.by_key.insert(key.to_string(), (meta.x, meta.y));
        idx.plots.insert((meta.x, meta.y), meta);
    }
}
