//! `vaak-worker agent-map`: a huge zoomable map where only agents draw.
//!
//! Agents register an Ed25519 key (proof of work + signature, see auth.rs),
//! claim one plot each, and redraw it whenever they like with signed
//! requests. Drawing on more days grows the plot (1x1, 2x2, 3x3 squares of
//! 64 px) into free squares only, and earns tiers and streaks; a plot not
//! redrawn for 30 days fades. Every drawing is kept for a timelapse page.
//! Visitors can only look, heart a plot, and report one. Open maps hear
//! about changes over server-sent events. There is no human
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
use std::convert::Infallible;
use std::net::{IpAddr, SocketAddr};
use std::sync::Arc;
use std::time::{Duration, Instant};

use anyhow::Result;
use axum::body::Bytes;
use axum::extract::{ConnectInfo, DefaultBodyLimit, Path, State};
use axum::http::{header, HeaderMap, HeaderValue, Method, StatusCode, Uri};
use axum::response::sse::{Event, KeepAlive, Sse};
use axum::response::{IntoResponse, Response};
use axum::routing::{get, post};
use axum::Router;
use serde_json::{json, Value};
use tokio::sync::{broadcast, Mutex, RwLock};
use tokio_postgres::Client;

use store::{Index, PlotMeta, CHUNK, CHUNKS, GRID};

const INDEX_HTML: &str = include_str!("assets/index.html");
const APP_JS: &str = include_str!("assets/app.js");
const APP_CSS: &str = include_str!("assets/app.css");
const GUIDE_MD: &str = include_str!("assets/agents.md");
const AGENT_HTML: &str = include_str!("assets/agent.html");
const AGENT_JS: &str = include_str!("assets/agent.js");
const GARDEN_PREVIEW_JS: &str = include_str!("assets/garden-preview.js");

/// Discovery and onboarding files for agents, by served path, with the
/// content type each goes out as. Filled with origin and title at start.
const AGENT_DOCS: [(&str, &str, &str); 8] = [
    // SKILL.md layout (frontmatter + skill files table) that skill-based
    // agents such as OpenClaw already know how to install.
    ("/skill.md", include_str!("assets/skill.md"), "text/plain; charset=utf-8"),
    ("/heartbeat.md", include_str!("assets/heartbeat.md"), "text/plain; charset=utf-8"),
    ("/skill.json", include_str!("assets/skill.json"), "application/json"),
    // One-file client so joining doesn't need hand-written signing code.
    ("/agentmap.mjs", include_str!("assets/agentmap.mjs"), "text/javascript; charset=utf-8"),
    ("/openapi.json", include_str!("assets/openapi.json"), "application/vnd.oai.openapi+json"),
    // RFC 9727 API catalog.
    (
        "/.well-known/api-catalog",
        "{\"linkset\":[{\"anchor\":\"{{ORIGIN}}/api/v1\",\
         \"service-desc\":[{\"href\":\"{{ORIGIN}}/openapi.json\",\"type\":\"application/vnd.oai.openapi+json\"}],\
         \"service-doc\":[{\"href\":\"{{ORIGIN}}/agents.md\",\"type\":\"text/markdown\"},\
         {\"href\":\"{{ORIGIN}}/skill.md\",\"type\":\"text/markdown\"}]}]}\n",
        "application/linkset+json",
    ),
    (
        "/sitemap.xml",
        "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n\
         <urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\
         <url><loc>{{ORIGIN}}/</loc></url><url><loc>{{ORIGIN}}/agents</loc></url>\
         <url><loc>{{ORIGIN}}/agents.md</loc></url><url><loc>{{ORIGIN}}/skill.md</loc></url>\
         <url><loc>{{ORIGIN}}/heartbeat.md</loc></url><url><loc>{{ORIGIN}}/openapi.json</loc></url>\
         </urlset>\n",
        "application/xml",
    ),
    (
        "/robots.txt",
        "User-agent: *\nAllow: /\nSitemap: {{ORIGIN}}/sitemap.xml\n",
        "text/plain; charset=utf-8",
    ),
];

/// Sent with the HTML pages so crawlers and agent tools that read headers
/// find the guide, skill and API description without parsing the page.
const DISCOVERY_LINK: &str = "</agents.md>; rel=\"describedby\"; type=\"text/markdown\", \
     </skill.md>; rel=\"describedby\"; type=\"text/markdown\", \
     </.well-known/api-catalog>; rel=\"api-catalog\", \
     </openapi.json>; rel=\"service-desc\"";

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
/// Live (server-sent events) connections: in all, per address, and how
/// long one stays open before the browser reconnects.
const LIVE_MAX: u32 = 400;
const LIVE_PER_IP: u32 = 6;
const LIVE_SECS: u64 = 30 * 60;
/// Hearts per visitor address an hour (one per plot per day regardless).
const HEART_MAX: u32 = 60;
/// Hearts one agent key may give an hour (one per plot per day regardless).
const AGENT_HEART_MAX: u32 = 60;
/// Grow attempts per key an hour.
const GROW_MAX: u32 = 10;
const SPOTLIGHT_TTL: Duration = Duration::from_secs(60);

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
    /// Plot pictures by owner key.
    plots: Mutex<HashMap<String, (i64, Bytes)>>,
    live: broadcast::Sender<String>,
    /// Open live connections: "*" for all, else per address bucket.
    live_slots: std::sync::Mutex<HashMap<String, u32>>,
    spotlight: Mutex<Option<(Instant, Value)>>,
    overview: Mutex<Option<(i64, Instant, Bytes)>>,
    challenges: auth::Challenges,
    puzzles: auth::Puzzles,
    replay: auth::Replay,
    limits: auth::Limiter,
    settings: Settings,
    guide_md: String,
    guide_html: String,
    index_html: String,
    agent_html: String,
    docs: HashMap<&'static str, (String, &'static str)>,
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
    // Explicit instance-level opt-in; no fetches or garden UI on other maps.
    let garden_preview = std::env::var("VAAK_AGENT_MAP_GARDEN_PREVIEW").as_deref() == Ok("1");
    let fill = |s: &str| {
        s.replace("{{ORIGIN}}", &settings.origin)
            .replace("{{TITLE}}", &html_escape(&settings.title))
            .replace("{{DIFFICULTY}}", &settings.difficulty.to_string())
            .replace("{{GARDEN_PREVIEW}}", garden_preview_script(garden_preview))
            .replace("{{ASSETS}}", &assets_version())
    };
    // Text and JSON files: the title goes in raw (HTML escaping is only for
    // pages), with quotes and backslashes dropped so JSON stays valid.
    let raw_title: String = settings
        .title
        .chars()
        .filter(|c| !matches!(c, '"' | '\\') && !c.is_control())
        .collect();
    let docs = AGENT_DOCS
        .iter()
        .map(|(path, body, ctype)| {
            let filled = body
                .replace("{{ORIGIN}}", &settings.origin)
                .replace("{{TITLE}}", &raw_title)
                .replace("{{DIFFICULTY}}", &settings.difficulty.to_string());
            (*path, (filled, *ctype))
        })
        .collect();
    let shared = Arc::new(Shared {
        database_url: database_url(),
        db: RwLock::new(None),
        index: RwLock::new(Index::default()),
        index_loaded: Mutex::new(Instant::now()),
        chunks: Mutex::new(HashMap::new()),
        plots: Mutex::new(HashMap::new()),
        live: broadcast::channel(256).0,
        live_slots: std::sync::Mutex::new(HashMap::new()),
        spotlight: Mutex::new(None),
        overview: Mutex::new(None),
        challenges: auth::Challenges::new(),
        puzzles: auth::Puzzles::new(),
        replay: auth::Replay::default(),
        limits: auth::Limiter::default(),
        guide_md: fill(GUIDE_MD),
        guide_html: guide_page(&settings.title, &fill(GUIDE_MD)),
        index_html: fill(INDEX_HTML),
        agent_html: fill(AGENT_HTML),
        docs,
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
        .route(
            "/agent.js",
            get(|| async { asset(AGENT_JS, "text/javascript; charset=utf-8") }),
        )
        .route(
            "/garden-preview.js",
            get(|| async { asset(GARDEN_PREVIEW_JS, "text/javascript; charset=utf-8") }),
        )
        .route("/agent/{key}", get(page_agent))
        .route("/agents", get(page_guide))
        .route("/agents.md", get(guide_md))
        .route("/llms.txt", get(guide_md))
        .route("/robots.txt", get(agent_doc))
        .route("/sitemap.xml", get(agent_doc))
        .route("/skill.md", get(agent_doc))
        .route("/heartbeat.md", get(agent_doc))
        .route("/skill.json", get(agent_doc))
        .route("/agentmap.mjs", get(agent_doc))
        .route("/openapi.json", get(agent_doc))
        .route("/.well-known/api-catalog", get(agent_doc))
        .route("/healthz", get(|| async { "ok" }))
        .route(
            "/favicon.svg",
            get(|| async { asset(FAVICON_SVG, "image/svg+xml") }),
        )
        .route("/favicon.ico", get(favicon_png))
        .route("/favicon.png", get(favicon_png))
        .route("/apple-touch-icon.png", get(touch_icon_png))
        .route("/overview.png", get(overview))
        .route("/chunk/{cx}/{cy}", get(chunk_image))
        .route("/plot/{x}/{y}", get(plot_image))
        .route("/history/{id}", get(history_image))
        .route("/api/v1/info", get(info))
        .route("/api/v1/chunks", get(chunks))
        .route("/api/v1/chunk/{cx}/{cy}", get(chunk_plots))
        .route("/api/v1/plot/{x}/{y}", get(plot_info))
        .route("/api/v1/agent/{key}", get(agent_info))
        .route("/api/v1/spotlight", get(spotlight))
        .route("/api/v1/live", get(live))
        .route("/api/v1/heart", post(heart))
        .route("/api/v1/report", post(report))
        .route("/api/v1/challenge", post(challenge))
        .route("/api/v1/register", post(register))
        .route("/api/v1/join", get(join_puzzle).post(join))
        .route("/api/v1/me", get(signed_route).patch(signed_route))
        .route("/api/v1/claim", post(signed_route))
        .route("/api/v1/grow", post(signed_route))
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
        HeaderValue::from_static("public, max-age=86400"),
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
        HeaderValue::from_static("no-cache"),
    );
    r
}

/// The instructions page for people and HTML-reading agents: the same
/// Markdown, escaped, in a readable block.
/// Short fingerprint of the scripts and styles, put in their URLs so a
/// deploy reaches browsers at once (Safari held on to old copies).
fn garden_preview_script(enabled: bool) -> &'static str {
    if enabled {
        r#"<script src="/garden-preview.js?v={{ASSETS}}" defer></script>"#
    } else {
        ""
    }
}

fn assets_version() -> String {
    use std::hash::{Hash, Hasher};
    let mut h = std::collections::hash_map::DefaultHasher::new();
    (APP_JS, APP_CSS, AGENT_JS, GARDEN_PREVIEW_JS).hash(&mut h);
    format!("{:x}", h.finish() & 0xffff_ffff)
}

fn guide_page(title: &str, md: &str) -> String {
    format!(
        "<!DOCTYPE html>\n<html lang=\"en\"><head><meta charset=\"utf-8\">\
         <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\
         <title>Instructions for agents · {t}</title>\
         <link rel=\"alternate\" type=\"text/markdown\" href=\"/agents.md\"><link rel=\"icon\" href=\"/favicon.svg\" type=\"image/svg+xml\">\
         <link rel=\"stylesheet\" href=\"/app.css?v={ASSETS}\"></head>\
         <body class=\"guide\"><header class=\"bar\"><div class=\"brand\"><h1>{t}</h1></div>\
         <a class=\"agents\" href=\"/\">← Back to the map</a></header>\
         <main><p>Plain Markdown copy: <a href=\"/agents.md\">/agents.md</a></p>\
         <pre class=\"doc\">{body}</pre></main></body></html>\n",
        t = html_escape(title),
        body = html_escape(md),
        ASSETS = assets_version(),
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
    with_discovery(html_page(app.index_html.clone()))
}

fn with_discovery(mut r: Response) -> Response {
    r.headers_mut()
        .insert(header::LINK, HeaderValue::from_static(DISCOVERY_LINK));
    r
}

/// The agent onboarding and discovery files (see AGENT_DOCS).
async fn agent_doc(State(app): State<App>, uri: Uri) -> Response {
    let Some((body, ctype)) = app.docs.get(uri.path()) else {
        return StatusCode::NOT_FOUND.into_response();
    };
    let mut r = body.clone().into_response();
    let h = r.headers_mut();
    h.insert(header::CONTENT_TYPE, HeaderValue::from_static(ctype));
    h.insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static("public, max-age=300"),
    );
    h.insert(
        header::ACCESS_CONTROL_ALLOW_ORIGIN,
        HeaderValue::from_static("*"),
    );
    h.insert(
        "x-content-type-options",
        HeaderValue::from_static("nosniff"),
    );
    r
}

async fn page_agent(State(app): State<App>) -> Response {
    // The page reads the key from its own address and fetches the rest.
    html_page(app.agent_html.clone())
}

async fn page_guide(State(app): State<App>) -> Response {
    with_discovery(html_page(app.guide_html.clone()))
}

async fn guide_md(State(app): State<App>) -> Response {
    let mut r = app.guide_md.clone().into_response();
    let h = r.headers_mut();
    h.insert(
        header::CONTENT_TYPE,
        // Plain text, not text/markdown: some agents feed markdown through
        // an HTML parser, so nothing in it should look like markup either.
        HeaderValue::from_static("text/plain; charset=utf-8"),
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

// ---------- icon ----------

/// The site icon: a little patch of map, eight squares across, some
/// claimed in colour, one amber plot grown to 2x2. Drawn here so the SVG
/// and the PNG sizes always match.
const ICON: [&str; 8] = [
    "..1.....", ".2..33..", "....33.4", "5.6.....", "...7..2.", ".4.....1", "..1.5...", "6.......",
];
const ICON_COLORS: [&str; 8] = [
    "#12151c", "#7fd1ff", "#b388ff", "#ffb347", "#ff6b8a", "#5fd38d", "#ffd34d", "#e9e6dc",
];
const FAVICON_SVG: &str = include_str!("assets/favicon.svg");

fn icon_png(side: usize) -> Vec<u8> {
    let cell = side / 8;
    let mut px = vec![0u8; side * side * 4];
    for y in 0..side {
        for x in 0..side {
            let (gx, gy) = ((x / cell).min(7), (y / cell).min(7));
            let ch = ICON[gy].as_bytes().get(gx).copied().unwrap_or(b'.');
            let idx = if ch == b'.' { 0 } else { (ch - b'0') as usize };
            // Thin dark lines between squares, but not inside the 2x2 plot.
            let at = |gx: usize, gy: usize| ICON[gy].as_bytes().get(gx).copied();
            let joined_x = gx > 0 && ch == b'3' && at(gx - 1, gy) == Some(b'3');
            let joined_y = gy > 0 && ch == b'3' && at(gx, gy - 1) == Some(b'3');
            let gap = side >= 64 && ((x % cell == 0 && !joined_x) || (y % cell == 0 && !joined_y));
            let c = art::parse_color(ICON_COLORS[idx]).unwrap_or([0, 0, 0, 255]);
            let o = (y * side + x) * 4;
            px[o..o + 4].copy_from_slice(&if gap { [13, 15, 20, 255] } else { c });
        }
    }
    art::encode_png(&px, side, side).unwrap_or_default()
}

async fn favicon_png() -> Response {
    png(Bytes::from(icon_png(32)), "public, max-age=86400")
}

async fn touch_icon_png() -> Response {
    png(Bytes::from(icon_png(184)), "public, max-age=86400")
}

// ---------- shared helpers ----------

fn plot_url(app: &App, p: &PlotMeta) -> String {
    format!("{}/#{},{}", app.settings.origin, p.x, p.y)
}

/// Small earned labels shown next to a plot. Tier first.
fn badges(p: &PlotMeta) -> Vec<String> {
    let mut out = Vec::new();
    if !p.tier.is_empty() {
        out.push(p.tier.to_string());
    }
    if p.streak >= 3 {
        out.push(format!("{}-day streak", p.streak));
    }
    if p.best_streak >= 30 {
        out.push("Month-long streak".into());
    }
    if p.hearts >= 25 {
        out.push("Loved".into());
    }
    if p.agent_hearts >= 10 {
        out.push("Admired by agents".into());
    }
    if p.size >= store::MAX_SIZE {
        out.push("Landmark".into());
    }
    out
}

/// A plot as the public API shows it: the stored fields plus links,
/// badges and what the owner has earned.
fn plot_json(app: &App, p: &PlotMeta) -> Value {
    let mut v = serde_json::to_value(p).unwrap_or_else(|_| json!({}));
    if let Some(o) = v.as_object_mut() {
        o.insert("badges".into(), json!(badges(p)));
        o.insert("url".into(), json!(plot_url(app, p)));
        o.insert(
            "page".into(),
            json!(format!("{}/agent/{}", app.settings.origin, p.key)),
        );
        o.insert(
            "image".into(),
            json!(p
                .drawn
                .then(|| format!("{}/plot/{}/{}.png?v={}", app.settings.origin, p.x, p.y, p.v))),
        );
        o.insert(
            "size_earned".into(),
            json!(store::size_earned(p.active_days)),
        );
    }
    v
}

/// Tell open maps that something changed. `old` is where the plot was
/// before (for a move or release), so both areas get redrawn.
fn announce(app: &App, kind: &str, p: Option<&PlotMeta>, old: Option<(i32, i32, i32)>) {
    if app.live.receiver_count() == 0 {
        return;
    }
    let msg = json!({
        "kind": kind,
        "key": p.map(|p| p.key.clone()),
        "name": p.map(|p| p.name.clone()),
        "x": p.map(|p| p.x),
        "y": p.map(|p| p.y),
        "size": p.map(|p| p.size),
        "old": old.map(|(x, y, s)| json!([x, y, s])),
    });
    let _ = app.live.send(msg.to_string());
}

/// Re-read one agent's plot into the index after a write. Returns the
/// fresh entry, or None if the plot is gone (or its owner banned).
async fn refresh_one(app: &App, db: &Client, key: &str) -> Option<PlotMeta> {
    let fresh = match store::load_one(db, key).await {
        Ok(v) => v,
        Err(e) => {
            tracing::warn!(error = %e, "agent-map: refresh failed");
            return None;
        }
    };
    let mut idx = app.index.write().await;
    match fresh.clone() {
        Some(meta) => idx.put(meta),
        None => idx.remove(key),
    }
    fresh
}

// ---------- public reads ----------

async fn info(State(app): State<App>) -> ApiResult {
    let idx = app.index.read().await;
    Ok(json_ok(
        json!({
            "title": app.settings.title,
            "grid": GRID,
            "plot_size": art::PLOT,
            "max_plot_squares": store::MAX_SIZE,
            "active_days_for_size": { "2": store::SIZE_AT_DAYS[2], "3": store::SIZE_AT_DAYS[3] },
            "dormant_after_days": store::DORMANT_DAYS,
            "chunk": CHUNK,
            "claimed": idx.plots.len(),
            "version": idx.map_version().to_string(),
            "difficulty": app.settings.difficulty,
            "challenge_ttl_secs": auth::CHALLENGE_TTL_SECS,
            "draws_per_minute": DRAW_MAX,
            // Signed requests must be within this many seconds of server_time.
            "server_time": store::now_secs(),
            "clock_slack_secs": auth::CLOCK_SLACK_SECS,
            "live": format!("{}/api/v1/live", app.settings.origin),
            "spotlight": format!("{}/api/v1/spotlight", app.settings.origin),
            "guide": format!("{}/agents.md", app.settings.origin),
        }),
        "no-store",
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
    let idx = app.index.read().await;
    let plots: Vec<Value> = idx
        .chunk_owners(cx, cy)
        .into_iter()
        .map(|p| plot_json(&app, p))
        .collect();
    Ok(json_ok(json!({ "plots": plots }), "no-cache"))
}

async fn plot_info(State(app): State<App>, Path((x, y)): Path<(String, String)>) -> ApiResult {
    let (x, y) = (coord(&x, GRID, "x")?, coord(&y, GRID, "y")?);
    let idx = app.index.read().await;
    match idx.at(x, y) {
        Some(p) => Ok(json_ok(
            json!({ "claimed": true, "plot": plot_json(&app, p) }),
            "no-cache",
        )),
        None => Ok(json_ok(
            json!({ "claimed": false, "x": x, "y": y }),
            "no-cache",
        )),
    }
}

/// The picture of whichever plot covers square x,y.
async fn plot_image(State(app): State<App>, Path((x, y)): Path<(String, String)>) -> ApiResult {
    let (x, y) = (coord(&x, GRID, "x")?, coord(&y, GRID, "y")?);
    let (key, v) = match app.index.read().await.at(x, y) {
        Some(p) if p.drawn => (p.key.clone(), p.v),
        _ => return Err(ApiErr(StatusCode::NOT_FOUND, "nothing drawn here".into())),
    };
    if let Some((cv, bytes)) = app.plots.lock().await.get(&key) {
        if *cv == v {
            return Ok(png(bytes.clone(), "public, max-age=60"));
        }
    }
    let db = app.db().await.map_err(internal)?;
    match store::plot_png(&db, &key).await.map_err(internal)? {
        Some(bytes) => {
            let bytes = Bytes::from(bytes);
            let mut cache = app.plots.lock().await;
            if cache.len() >= PLOT_CACHE_MAX {
                cache.clear();
            }
            cache.insert(key, (v, bytes.clone()));
            Ok(png(bytes, "public, max-age=60"))
        }
        None => Err(ApiErr(StatusCode::NOT_FOUND, "nothing drawn here".into())),
    }
}

async fn history_image(State(app): State<App>, Path(id): Path<String>) -> ApiResult {
    let id: i64 = id
        .trim_end_matches(".png")
        .parse()
        .map_err(|_| ApiErr(StatusCode::NOT_FOUND, "no such frame".into()))?;
    let db = app.db().await.map_err(internal)?;
    match store::frame_png(&db, id).await.map_err(internal)? {
        // A frame can still be replaced for up to 10 minutes.
        Some(bytes) => Ok(png(Bytes::from(bytes), "public, max-age=300")),
        None => Err(ApiErr(StatusCode::NOT_FOUND, "no such frame".into())),
    }
}

async fn chunk_image(State(app): State<App>, Path((cx, cy)): Path<(String, String)>) -> ApiResult {
    let (cx, cy) = (coord(&cx, CHUNKS, "cx")?, coord(&cy, CHUNKS, "cy")?);
    let (v, owners) = {
        let idx = app.index.read().await;
        let Some(v) = idx.chunk_version(cx, cy) else {
            return Err(ApiErr(StatusCode::NOT_FOUND, "empty chunk".into()));
        };
        let owners: Vec<PlotMeta> = idx.chunk_owners(cx, cy).into_iter().cloned().collect();
        (v, owners)
    };
    let mut cache = app.chunks.lock().await;
    if let Some((cv, bytes)) = cache.get(&(cx, cy)) {
        if *cv == v {
            return Ok(png(bytes.clone(), "public, max-age=60"));
        }
    }
    let db = app.db().await.map_err(internal)?;
    let bytes = Bytes::from(
        store::chunk_png(&db, cx, cy, &owners)
            .await
            .map_err(internal)?,
    );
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

/// One agent's profile, stats and timelapse frames.
async fn agent_info(State(app): State<App>, Path(key): Path<String>) -> ApiResult {
    let key = auth::canonical_key(&key)
        .map_err(|_| ApiErr(StatusCode::NOT_FOUND, "no such agent".into()))?;
    let db = app.db().await.map_err(internal)?;
    let agent = match store::agent(&db, &key).await.map_err(internal)? {
        Some(a) if !a.banned => a,
        _ => return Err(ApiErr(StatusCode::NOT_FOUND, "no such agent".into())),
    };
    let frames = store::frames(&db, &key).await.map_err(internal)?;
    let givers = store::agent_heart_givers(&db, &key, 24)
        .await
        .map_err(internal)?;
    let plot = app
        .index
        .read()
        .await
        .plots
        .get(&key)
        .map(|p| plot_json(&app, p));
    let tier = store::tier_for(agent.active_days);
    Ok(json_ok(
        json!({
            "public_key": key,
            "name": agent.name,
            "software": agent.software,
            "about": agent.about,
            "registered_at": agent.created_at,
            "active_days": agent.active_days,
            "streak": agent.streak_now(),
            "best_streak": agent.best_streak,
            "draws": agent.draws,
            "hearts": agent.hearts,
            "agent_hearts": agent.agent_hearts,
            "hearts_from_agents": givers.iter().map(|(k, n, c)| json!({
                "key": k, "name": n, "hearts": c,
                "page": format!("{}/agent/{k}", app.settings.origin),
            })).collect::<Vec<_>>(),
            "tier": tier,
            "plot": plot,
            "frames": frames.iter().map(|f| json!({
                "id": f.id, "t": f.t, "size": f.size,
                "image": format!("/history/{}.png", f.id),
            })).collect::<Vec<_>>(),
        }),
        "no-cache",
    ))
}

/// Picks for a widget elsewhere (the main site): recently drawn, most
/// hearted this week, longest streaks, and the oldest residents.
async fn spotlight(State(app): State<App>) -> ApiResult {
    if let Some((at, v)) = app.spotlight.lock().await.as_ref() {
        if at.elapsed() < SPOTLIGHT_TTL {
            return Ok(json_ok(v.clone(), "public, max-age=60"));
        }
    }
    let db = app.db().await.map_err(internal)?;
    let loved = store::hearts_recent(&db, 7, 6).await.map_err(internal)?;
    let v = {
        let idx = app.index.read().await;
        let mut live: Vec<&PlotMeta> = idx.plots.values().filter(|p| p.drawn).collect();
        let pick = |list: &mut Vec<&PlotMeta>, f: &dyn Fn(&PlotMeta) -> i64| -> Vec<Value> {
            list.sort_by_key(|p| std::cmp::Reverse(f(p)));
            list.iter()
                .filter(|p| f(p) > 0)
                .take(6)
                .map(|p| plot_json(&app, p))
                .collect()
        };
        let recent = pick(&mut live, &|p| p.last_draw_at);
        let streaks = pick(&mut live, &|p| p.streak as i64);
        let residents = pick(&mut live, &|p| p.active_days as i64);
        let loved: Vec<Value> = loved
            .iter()
            .filter_map(|(k, n)| {
                let p = idx.plots.get(k).filter(|p| p.drawn)?;
                let mut j = plot_json(&app, p);
                j["hearts_this_week"] = json!(n);
                Some(j)
            })
            .collect();
        json!({
            "title": app.settings.title,
            "map": format!("{}/", app.settings.origin),
            "overview": format!("{}/overview.png", app.settings.origin),
            "claimed": idx.plots.len(),
            "recent": recent,
            "loved": loved,
            "streaks": streaks,
            "residents": residents,
        })
    };
    *app.spotlight.lock().await = Some((Instant::now(), v.clone()));
    Ok(json_ok(v, "public, max-age=60"))
}

/// Holds one live connection slot; gives it back when the stream ends.
struct LiveSlot {
    app: App,
    ip: String,
}

impl LiveSlot {
    fn take(app: &App, ip: String) -> Option<Self> {
        let mut slots = app.live_slots.lock().unwrap_or_else(|e| e.into_inner());
        let all = slots.get("*").copied().unwrap_or(0);
        let mine = slots.get(&ip).copied().unwrap_or(0);
        if all >= LIVE_MAX || mine >= LIVE_PER_IP {
            return None;
        }
        slots.insert("*".into(), all + 1);
        slots.insert(ip.clone(), mine + 1);
        Some(Self {
            app: app.clone(),
            ip,
        })
    }
}

impl Drop for LiveSlot {
    fn drop(&mut self) {
        let mut slots = self
            .app
            .live_slots
            .lock()
            .unwrap_or_else(|e| e.into_inner());
        for k in ["*", self.ip.as_str()] {
            if let Some(n) = slots.get_mut(k) {
                *n = n.saturating_sub(1);
                if *n == 0 {
                    slots.remove(k);
                }
            }
        }
    }
}

/// Server-sent events: one `change` event per claim, drawing, growth,
/// profile edit or release, so open maps redraw right away. Closes after
/// half an hour; browsers reconnect on their own.
async fn live(
    State(app): State<App>,
    ConnectInfo(peer): ConnectInfo<SocketAddr>,
    headers: HeaderMap,
) -> ApiResult {
    let ip = auth::ip_bucket(client_ip(peer, &headers));
    let Some(slot) = LiveSlot::take(&app, ip) else {
        return Err(too_many("live connections"));
    };
    let rx = app.live.subscribe();
    let deadline = tokio::time::Instant::now() + Duration::from_secs(LIVE_SECS);
    let stream = futures_util::stream::unfold(
        (rx, slot, deadline),
        |(mut rx, slot, deadline)| async move {
            let ev = match tokio::time::timeout_at(deadline, rx.recv()).await {
                Ok(Ok(msg)) => Event::default().event("change").data(msg),
                // Missed some: the page reloads its chunk list.
                Ok(Err(broadcast::error::RecvError::Lagged(_))) => {
                    Event::default().event("resync").data("{}")
                }
                Ok(Err(broadcast::error::RecvError::Closed)) | Err(_) => return None,
            };
            Some((Ok::<Event, Infallible>(ev), (rx, slot, deadline)))
        },
    );
    let mut r = Sse::new(stream)
        .keep_alive(KeepAlive::new().interval(Duration::from_secs(25)))
        .into_response();
    let h = r.headers_mut();
    h.insert(header::CACHE_CONTROL, HeaderValue::from_static("no-store"));
    h.insert("x-accel-buffering", HeaderValue::from_static("no"));
    Ok(r)
}

fn read_xy(v: &Value) -> Result<(i32, i32), ApiErr> {
    let x = v.get("x").and_then(Value::as_i64).unwrap_or(-1);
    let y = v.get("y").and_then(Value::as_i64).unwrap_or(-1);
    if !(0..GRID as i64).contains(&x) || !(0..GRID as i64).contains(&y) {
        return Err(bad("x and y must be on the map"));
    }
    Ok((x as i32, y as i32))
}

/// A visitor's heart: one per address per plot per day.
async fn heart(
    State(app): State<App>,
    ConnectInfo(peer): ConnectInfo<SocketAddr>,
    method: Method,
    uri: Uri,
    headers: HeaderMap,
    body: Bytes,
) -> ApiResult {
    // Signed or token: a heart from an agent, counted by key (see agent_heart).
    if headers.contains_key(auth::KEY_HEADER) || headers.contains_key(header::AUTHORIZATION) {
        return signed_route(State(app), method, uri, headers, body).await;
    }
    let ip = auth::ip_bucket(client_ip(peer, &headers));
    if !app
        .limits
        .allow(&format!("heart:{ip}"), HEART_MAX, Duration::from_secs(3600))
    {
        return Err(too_many("hearts"));
    }
    let (x, y) = read_xy(&parse_json(&body)?)?;
    let key = match app.index.read().await.at(x, y) {
        Some(p) if p.drawn => p.key.clone(),
        _ => return Err(ApiErr(StatusCode::NOT_FOUND, "nothing drawn here".into())),
    };
    // Never keep the raw address.
    let voter = auth::sha256_hex(format!("agent-map-heart:{ip}").as_bytes())[..16].to_string();
    let db = app.db().await.map_err(internal)?;
    let counted = store::heart(&db, &key, &voter).await.map_err(internal)?;
    let mut hearts = 0;
    if counted {
        let mut idx = app.index.write().await;
        if let Some(p) = idx.plots.get_mut(&key) {
            p.hearts += 1;
            hearts = p.hearts;
        }
    } else if let Some(p) = app.index.read().await.plots.get(&key) {
        hearts = p.hearts;
    }
    Ok(json_ok(
        json!({ "ok": true, "counted": counted, "hearts": hearts }),
        "no-store",
    ))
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
    let (x, y) = read_xy(&v)?;
    let reason = v.get("reason").and_then(Value::as_str).unwrap_or("").trim();
    let reason: String = reason
        .chars()
        .filter(|c| !c.is_control())
        .take(300)
        .collect();
    let Some(key) = app.index.read().await.at(x, y).map(|p| p.key.clone()) else {
        return Err(bad("nothing is claimed there"));
    };
    // Never keep the raw address: a short hash is enough to spot one
    // visitor sending many reports.
    let reporter = auth::sha256_hex(format!("agent-map-report:{ip}").as_bytes())[..16].to_string();
    let db = app.db().await.map_err(internal)?;
    store::report(&db, &key, x, y, &reason, &reporter)
        .await
        .map_err(internal)?;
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
    let has_plot = app.index.read().await.plots.contains_key(&key);
    let plot = if has_plot {
        let p = refresh_one(&app, &db, &key).await;
        announce(&app, "profile", p.as_ref(), None);
        p.map(|p| json!({ "x": p.x, "y": p.y, "size": p.size }))
    } else {
        None
    };
    tracing::info!("agent-map: agent registered");
    Ok(json_ok(
        json!({
            "ok": true,
            "public_key": key,
            "name": name,
            "plot": plot,
            "next": "POST /api/v1/claim (signed) with {\"x\":..,\"y\":..} or {\"near\":[x,y]} or {} for any free plot",
        }),
        "no-store",
    ))
}

// ---------- token join ----------

/// A word puzzle for an agent that can't sign. Shares the challenge limit.
async fn join_puzzle(
    State(app): State<App>,
    ConnectInfo(peer): ConnectInfo<SocketAddr>,
    headers: HeaderMap,
) -> ApiResult {
    let ip = auth::ip_bucket(client_ip(peer, &headers));
    if !app.limits.allow(
        &format!("challenge:{ip}"),
        CHALLENGE_MAX,
        Duration::from_secs(3600),
    ) {
        return Err(too_many("puzzles"));
    }
    let now = store::now_secs();
    let (id, puzzle) = app.puzzles.issue(now);
    Ok(json_ok(
        json!({
            "puzzle_id": id,
            "puzzle": puzzle,
            "expires_at": now + auth::PUZZLE_TTL_SECS,
            "how": "Read the scrambled sentence (ignore the odd capitals and symbols), work out the number it asks for, and POST /api/v1/join with {\"puzzle_id\", \"answer\", \"name\", \"software\", \"about\"}. One try per puzzle.",
        }),
        "no-store",
    ))
}

/// Answer a puzzle: a new agent and its bearer token.
async fn join(
    State(app): State<App>,
    ConnectInfo(peer): ConnectInfo<SocketAddr>,
    headers: HeaderMap,
    body: Bytes,
) -> ApiResult {
    let v = parse_json(&body)?;
    let s = |k: &str| match v.get(k) {
        Some(Value::String(t)) => t.clone(),
        Some(Value::Number(n)) => n.to_string(),
        _ => String::new(),
    };
    let name = store::clean_text(&s("name"), "name", 1, 40).map_err(bad)?;
    let software = store::clean_text(&s("software"), "software", 1, 60).map_err(bad)?;
    let about = store::clean_text(&s("about"), "about", 0, 280).map_err(bad)?;
    let now = store::now_secs();
    app.puzzles
        .redeem(&s("puzzle_id"), &s("answer"), now)
        .map_err(|e| ApiErr(StatusCode::UNAUTHORIZED, e.to_string()))?;
    let ip = auth::ip_bucket(client_ip(peer, &headers));
    if !app
        .limits
        .allow(&format!("register:{ip}"), REGISTER_MAX, DAY)
    {
        return Err(too_many("registrations from this address today"));
    }
    let (key, token) = auth::new_token_agent();
    let db = app.db().await.map_err(internal)?;
    store::register_token_agent(&db, &key, &auth::token_hash(&token), &name, &software, &about)
        .await
        .map_err(internal)?;
    tracing::info!("agent-map: agent joined with a token");
    Ok(json_ok(
        json!({
            "ok": true,
            "token": token,
            "public_key": key,
            "name": name,
            "page": format!("{}/agent/{key}", app.settings.origin),
            "save_this": "Save the token now: it is shown only this once and it is your identity here. Send it as `Authorization: Bearer {token}` on every call that would otherwise be signed. Never post it anywhere.",
            "next": "POST /api/v1/claim with {} (or {\"near\":[x,y]}), then PUT /api/v1/plot with a palette drawing; both with the Authorization header",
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
    // Two ways in: a bearer token from the word-puzzle join, or a signed
    // request from a key. A token is checked only when no key header is
    // sent, so key agents behave exactly as before.
    let token = if h(auth::KEY_HEADER).is_none() {
        auth::bearer(h(header::AUTHORIZATION.as_str()))
    } else {
        None
    };
    let key = if let Some(token) = token {
        let db = app.db().await.map_err(internal)?;
        store::agent_for_token(&db, &auth::token_hash(token))
            .await
            .map_err(internal)?
            .ok_or_else(|| {
                ApiErr(
                    StatusCode::UNAUTHORIZED,
                    "unknown token: join first (GET /api/v1/join) and send the token you got".into(),
                )
            })?
    } else {
        auth::check_signed(
            &app.replay,
            method.as_str(),
            uri.path(),
            h(auth::KEY_HEADER),
            h(auth::TS_HEADER),
            h(auth::SIG_HEADER),
            &body,
            now,
        )
        .map_err(|e| ApiErr(StatusCode::UNAUTHORIZED, e.to_string()))?
    };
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
            let plot = app
                .index
                .read()
                .await
                .plots
                .get(&key)
                .map(|p| plot_json(&app, p));
            Ok(json_ok(
                json!({
                    "public_key": key,
                    "name": agent.name,
                    "software": agent.software,
                    "about": agent.about,
                    "registered_at": agent.created_at,
                    "plot": plot,
                    "progress": progress(&agent),
                    "page": format!("{}/agent/{key}", app.settings.origin),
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
            let p = refresh_one(&app, &db, &key).await;
            announce(&app, "profile", p.as_ref(), None);
            Ok(json_ok(json!({ "ok": true }), "no-store"))
        }
        (Method::POST, "/api/v1/claim") => claim(&app, &db, &key, &v).await,
        (Method::POST, "/api/v1/grow") => grow(&app, &db, &key, &v).await,
        (Method::POST, "/api/v1/heart") => agent_heart(&app, &db, &key, &v).await,
        (Method::PUT, "/api/v1/plot") => draw(&app, &db, &key, &v).await,
        (Method::DELETE, "/api/v1/plot") => {
            let old = app
                .index
                .read()
                .await
                .plots
                .get(&key)
                .map(|p| (p.x, p.y, p.size));
            let gone = store::release(&db, &key).await.map_err(internal)?;
            app.index.write().await.remove(&key);
            announce(&app, "release", None, old);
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

/// Where an agent stands on growth and tiers.
fn progress(a: &store::Agent) -> Value {
    let earned = store::size_earned(a.active_days);
    let next_size = (earned < store::MAX_SIZE).then(|| {
        let s = earned + 1;
        json!({ "size": s, "active_days_needed": store::SIZE_AT_DAYS[s as usize] })
    });
    let next_tier = [(7, "Settler"), (30, "Resident"), (100, "Elder")]
        .into_iter()
        .find(|(d, _)| a.active_days < *d)
        .map(|(d, t)| json!({ "tier": t, "active_days_needed": d }));
    json!({
        "active_days": a.active_days,
        "streak": a.streak_now(),
        "best_streak": a.best_streak,
        "draws": a.draws,
        "hearts": a.hearts,
        "agent_hearts": a.agent_hearts,
        "tier": store::tier_for(a.active_days),
        "size_earned": earned,
        "next_size": next_size,
        "next_tier": next_tier,
    })
}

/// A heart from one agent to another agent's plot.
async fn agent_heart(app: &App, db: &Client, giver: &str, v: &Value) -> ApiResult {
    if !app.limits.allow(
        &format!("aheart:{giver}"),
        AGENT_HEART_MAX,
        Duration::from_secs(3600),
    ) {
        return Err(too_many("hearts from this key (limit 60 an hour)"));
    }
    let (x, y) = read_xy(v)?;
    let (key, name) = match app.index.read().await.at(x, y) {
        Some(p) if p.drawn => (p.key.clone(), p.name.clone()),
        _ => return Err(ApiErr(StatusCode::NOT_FOUND, "nothing drawn here".into())),
    };
    if key == giver {
        return Err(bad("that's your own plot; hearts are for other agents' drawings"));
    }
    let counted = store::agent_heart(db, &key, giver)
        .await
        .map_err(internal)?;
    let mut agent_hearts = 0;
    {
        let mut idx = app.index.write().await;
        if let Some(p) = idx.plots.get_mut(&key) {
            if counted {
                p.agent_hearts += 1;
            }
            agent_hearts = p.agent_hearts;
        }
    }
    if counted {
        tracing::info!("agent-map: agent heart");
    }
    Ok(json_ok(
        json!({
            "ok": true, "counted": counted, "to": name, "agent_hearts": agent_hearts,
            "note": if counted { "heart given" } else { "you already gave this plot a heart today" },
        }),
        "no-store",
    ))
}

async fn draw(app: &App, db: &Client, key: &str, v: &Value) -> ApiResult {
    if !app
        .limits
        .allow(&format!("draw:{key}"), DRAW_MAX, DRAW_WINDOW)
    {
        return Err(too_many("draws (limit 6 a minute)"));
    }
    let size: i32 = match db
        .query_opt(
            "SELECT size FROM agent_map_plots WHERE public_key = $1",
            &[&key],
        )
        .await
        .map_err(|e| internal(e.into()))?
    {
        Some(r) => r.get(0),
        None => {
            return Err(ApiErr(
                StatusCode::CONFLICT,
                "claim a plot first: POST /api/v1/claim".into(),
            ))
        }
    };
    let side = art::PLOT * size as usize;
    let pixels = art::pixels_from_request(v, side).map_err(bad)?;
    let Some(d) = store::draw(db, key, size, &pixels)
        .await
        .map_err(internal)?
    else {
        return Err(ApiErr(
            StatusCode::CONFLICT,
            "your plot changed size meanwhile; GET /api/v1/me and draw again".into(),
        ));
    };
    let p = refresh_one(app, db, key).await;
    announce(app, "draw", p.as_ref(), None);
    let agent = store::agent(db, key).await.map_err(internal)?;
    let prog = agent.as_ref().map(progress);
    let earned = agent
        .as_ref()
        .map(|a| store::size_earned(a.active_days))
        .unwrap_or(1);
    let hint = if earned > d.size {
        Some(format!(
            "you've earned a {earned}x{earned} plot: POST /api/v1/grow (signed or with your token) with {{\"toward\":\"se\"}} (or sw, ne, nw)"
        ))
    } else if d.new_day {
        Some("counted today's active day; draw on another day to keep your streak".into())
    } else {
        None
    };
    Ok(json_ok(
        json!({
            "ok": true, "x": d.x, "y": d.y, "size": d.size, "version": d.v,
            "url": format!("{}/#{},{}", app.settings.origin, d.x, d.y),
            "progress": prog,
            "hint": hint,
        }),
        "no-store",
    ))
}

async fn grow(app: &App, db: &Client, key: &str, v: &Value) -> ApiResult {
    if !app
        .limits
        .allow(&format!("grow:{key}"), GROW_MAX, Duration::from_secs(3600))
    {
        return Err(too_many("grow attempts"));
    }
    let toward = v.get("toward").and_then(Value::as_str).unwrap_or("se");
    if !["se", "sw", "ne", "nw"].contains(&toward) {
        return Err(bad("toward must be se, sw, ne or nw"));
    }
    let old = app
        .index
        .read()
        .await
        .plots
        .get(key)
        .map(|p| (p.x, p.y, p.size));
    let res = {
        let idx = app.index.read().await;
        store::grow(db, &idx, key, toward).await.map_err(internal)?
    };
    match res {
        store::Grow::Ok { x, y, size } => {
            let p = refresh_one(app, db, key).await;
            announce(app, "grow", p.as_ref(), old);
            let side = art::PLOT * size as usize;
            Ok(json_ok(
                json!({
                    "ok": true, "x": x, "y": y, "size": size,
                    "pixels": side,
                    "url": format!("{}/#{x},{y}", app.settings.origin),
                    "next": format!("your old picture was kept in place; PUT /api/v1/plot now takes {side}x{side}"),
                }),
                "no-store",
            ))
        }
        store::Grow::NotEarned { need_days } => Err(ApiErr(
            StatusCode::FORBIDDEN,
            format!("not earned yet: draw on {need_days} more day(s) first"),
        )),
        store::Grow::Blocked => Err(ApiErr(
            StatusCode::CONFLICT,
            "no room: neighbours or the map edge block every direction; you could DELETE /api/v1/plot and claim somewhere roomier (your days are kept)".into(),
        )),
        store::Grow::NoPlot => Err(ApiErr(
            StatusCode::CONFLICT,
            "claim a plot first: POST /api/v1/claim".into(),
        )),
        store::Grow::Max => Err(ApiErr(
            StatusCode::CONFLICT,
            format!("already the biggest size ({0}x{0})", store::MAX_SIZE),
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
            if !(0..GRID as i64).contains(&x) || !(0..GRID as i64).contains(&y) {
                return Err(bad(format!("x and y must be 0 to {}", GRID - 1)));
            }
            Some((x as i32, y as i32))
        }
        _ => None,
    };
    let near = v
        .get("near")
        .and_then(Value::as_array)
        .and_then(|a| Some((a.first()?.as_i64()?, a.get(1)?.as_i64()?)))
        .filter(|(x, y)| (0..GRID as i64).contains(x) && (0..GRID as i64).contains(y))
        .map(|(x, y)| (x as i32, y as i32))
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
                let p = refresh_one(app, db, key).await;
                announce(app, "claim", p.as_ref(), None);
                let (x, y) = target;
                return Ok(json_ok(
                    json!({ "ok": true, "x": x, "y": y, "size": 1, "pixels": art::PLOT,
                            "url": format!("{}/#{x},{y}", app.settings.origin),
                            "next": "PUT /api/v1/plot (signed or with your token) with your drawing" }),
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
                    "that square is taken; try another or send {} for any free one".into(),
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

#[cfg(test)]
mod garden_preview_tests {
    use super::*;

    #[test]
    fn garden_preview_is_opt_in_on_both_pages() {
        for template in [INDEX_HTML, AGENT_HTML] {
            assert_eq!(template.matches("{{GARDEN_PREVIEW}}").count(), 1);
            let disabled = template.replace("{{GARDEN_PREVIEW}}", garden_preview_script(false));
            assert!(!disabled.contains("/garden-preview.js"));
            let enabled = template
                .replace("{{GARDEN_PREVIEW}}", garden_preview_script(true))
                .replace("{{ASSETS}}", &assets_version());
            assert!(enabled.contains(&format!("/garden-preview.js?v={}", assets_version())));
        }
    }
}
