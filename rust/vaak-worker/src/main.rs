//! VAAK Rust workers — shadow + live cutover (notif badge/list, ranked warm, thin-media, actor warm).


// One compiled copy per call site for constant patterns. Compiling a regex
// costs far more than matching it, and many of these sit in per-card loops.
// Only for literals: patterns built from request data stay per call.
macro_rules! cached_regex { ($pattern:literal) => {{
    static RE: std::sync::OnceLock<regex::Regex> = std::sync::OnceLock::new();
    RE.get_or_init(|| regex::Regex::new($pattern).expect("constant regex"))
}}; }

mod account_suggestions;
mod action_queue;
mod agent_map;
mod ap_actor_warm;
mod config;
mod db;
mod hidden;
mod hashtags;
mod html_entities;
mod audience;
mod http;
mod jetstream;
mod account_switch;
mod admin_health;
mod admin_read;
mod blog;
mod settings_profile_save;
mod admin_actions;
mod settings_actions;
mod home_html;
mod bluemoji;
mod home_quote_warm;
mod home_bsky_mirrors;
mod home_discovery;
mod home_diversity;
mod wafrn_crosspost;
mod ap_public_doc;
mod home_hydrate_ranked;
mod interaction_flags;
mod engagement_counts;
mod local_edits;
mod link_preview;
mod mentions_html;
mod masto_route_report;
mod notif;
mod notif_invalidate;
mod notif_embed;
mod status_emoji;
mod quote_media;
mod notif_list;
mod php_child;
mod notif_stream;
mod notif_page;
mod notif_entity;
mod profile_html;
mod profile_context;
mod profile_remote_context;
mod profile_bsky;
mod profile_bridge;
mod profile_enrichment;
mod profile_identity;
mod profile_source;
mod profile_materialize;
#[cfg(test)]
mod profile_admission_fixture;
mod profile_header;
mod profile_local;
mod profile_remote;
mod profile_bsky_chrome;
mod profile_quote_state;
mod profile_warm;
mod post_media_cache;
mod profile_quote_warm;
mod profile_preview_fetch;
mod profile_preview_transport;
mod profile_raw;
mod profile_raw_facts;
mod profile_guest_facts;
mod phyrian;
mod phyrian_card;
mod ranked;
mod ranked_warm;
mod ranked_warm_marker;
mod recommendations;
mod redis_util;
mod self_thread;
mod actor_warm;
mod alias_backfill;
mod followed_cache;
mod bsky_cache_prune;
mod bsky_warm_plan;
mod bsky_workers;
mod wafrn_catalog;
mod worker_bridge;
mod queue_budget;
mod media_warm_queue;
mod publish_queue;
mod scheduled_blog;
mod scheduled_posts;
mod local_post_plan;
mod poll_tally;
mod search_prune;
mod search_index;
mod search_gaps;
mod bsky_gone;
mod bsky_retry_plan;
mod rss_due;
mod media_batch;
mod bsky_observations;
mod archive_move;
mod cache_prune;
mod actor_prune;
mod inbox_prune;
mod tmp_prune;
mod session_prune;
mod emoji_prune;
mod bsky_post_identity;
mod thin_media;
mod thin_media_warm;
mod timeline;
mod trends_service;
mod timeline_cursor;
mod timeline_fanout;
mod timeline_older;
mod you;
mod relationships;
mod settings;
mod shadow_auth;
mod library;
mod listenbrainz;
mod listenbrainz_poll;
mod wrapped;
mod onthisday;
mod nowplaying;
mod translate;
mod tag_fold;
mod blocklist;
mod blocklist_plan;
mod nostr;
mod ml_ranker;
mod integrations;
mod private_surfaces;
mod search_contract;
mod search;
mod search_render;
mod search_context;
mod direct_preview;
#[cfg(test)]
mod preview_fixture_server;
mod direct_context;
mod direct_render;
mod search_bridge;
mod search_collect;
mod search_components;
mod cleanup;
mod fanout_host;
mod follow_fallback;
mod follow_rows;
mod ap_sign;
mod inbox_accept;
mod fanout_delivery;
mod inbox_key_fetch;
mod inbox_origin;
mod inbox_route_create;
mod inbox_route_delete;
mod inbox_route_follow;
mod inbox_route_response;
mod inbox_route_like;
mod inbox_route_relay;
mod inbox_route_shadow;
mod inbox_route_undo;
mod inbox_sig_shadow;
mod parity_replay;
mod vesper_site;

use std::net::SocketAddr;
use std::path::PathBuf;

use anyhow::Result;
use clap::{Parser, Subcommand};
use tracing_subscriber::EnvFilter;

#[derive(Debug, Parser)]
#[command(name = "vaak-worker", about = "VAAK Rust workers (shadow + live cutover)")]
struct Cli {
    #[command(subcommand)]
    cmd: Command,
}

#[derive(Debug, Subcommand)]
enum Command {
    /// PHP CLI adapter only. Requires a ready handshake before queue writes.
    ActorRefresh {
        #[arg(long)] backpressure: bool,
        #[arg(long)] sync_sources: Option<String>,
        #[arg(long)] limit: usize,
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
    },
    /// PHP CLI adapter only. The caller holds the spool lock.
    JetstreamIngest,
    /// Build the shared subscription filter from a single PostgreSQL snapshot.
    JetstreamWanted {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] sources: String,
        #[arg(long)] stage: String,
    },
    /// Rank the timer's bounded quiet-host candidates over private pipes.
    FollowFallbackPlan,
    /// Refresh the shared Wafrn catalog. --check-stdin validates a saved directory offline.
    WafrnFriendRefresh {
        #[arg(long)] check_stdin: bool,
    },
    /// Recover scheduled blog claims and return due deadlines to the PHP timer.
    ScheduledBlog {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] limit: i64,
        #[arg(long)] now: i64,
    },
    /// Read-only candidates for opted-in local post expiry.
    LocalPostPlan {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] profiles: i64,
        #[arg(long)] now: i64,
    },
    /// Maintain scheduled post history and return due IDs to the PHP timer.
    ScheduledPosts {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] limit: i64,
        #[arg(long)] enabled: bool,
    },
    /// Maintenance-only expiry of remote emoji and host metadata.
    EmojiPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] meta: i64,
        #[arg(long)] now: i64,
        #[arg(long, value_parser=clap::value_parser!(u32).range(7..=180))] days: u32,
    },
    /// Archive expired queue failures and remote events before removing them.
    ArchiveMove {
        #[arg(long)] source: String,
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] archive: i64,
        #[arg(long)] now: i64,
        #[arg(long)] days: u32,
    },
    /// Expire unreferenced remote actor profiles in bounded pages.
    ActorPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] sources: String,
        #[arg(long)] now: i64,
        #[arg(long, value_parser=clap::value_parser!(u32).range(14..=365))] days: u32,
    },
    /// Daily retention of VAAK login and guest sessions.
    SessionPrune {
        #[arg(long)] now: i64,
        #[arg(long)] dry_run: bool,
    },
    /// Daily retention for temporary inbox and Bluesky feed files.
    TmpPrune {
        #[arg(long, required=true)] dir: Vec<std::path::PathBuf>,
        #[arg(long)] now: i64,
        #[arg(long)] dry_run: bool,
    },
    /// Recover abandoned inbox claims without reading activities.
    InboxRecover {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
    },
    /// One bounded page of expired spool rows, route comparisons or push jobs.
    InboxPrune {
        #[arg(long, conflicts_with = "shadow")] push: bool,
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] shadow: bool,
    },
    /// Scheduled retention of revoked OAuth tokens after the grace period.
    OauthRevokedPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
        #[arg(long, value_parser=clap::value_parser!(u32).range(7..=180))] days: u32,
    },
    /// Scheduled retention of soft-deleted mentions.
    DeletedMentionsPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
        #[arg(long, value_parser=clap::value_parser!(u32).range(7..=180))] days: u32,
    },
    /// Scheduled retention of soft-deleted direct messages.
    DeletedDmsPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
        #[arg(long, value_parser=clap::value_parser!(u32).range(7..=180))] days: u32,
    },
    /// Scheduled expiration of cold copies by archive time.
    ColdArchivePrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
        #[arg(long, value_parser=clap::value_parser!(u32).range(30..=1825))] days: u32,
    },
    /// Daily expiry of viewer-specific Home downranking signals.
    HomeSuppressionPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
    },
    /// Daily cleanup of exempt local and admin Home signals.
    HomeExemptPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
    },
    /// Scheduled retention of fully expired unrevoked OAuth tokens.
    OauthExpiredPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
    },
    /// Scheduled retention of unanswered Asks older than 48 hours.
    AskPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
    },
    /// Scheduled retention of recommendation signals older than 90 days.
    SignalPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
    },
    /// Scheduled cleanup of expired Mastodon publishing reservations.
    MastoStatusKeyPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
    },
    /// Scheduled expiry of rebuildable notification projections.
    NotificationProjectionPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
    },
    /// Maintenance-only expiry of cached link cards.
    PreviewPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
    },
    /// Maintenance-only refresh of recent owner/post observations.
    BskyObservationRefresh {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] posts: i64,
        #[arg(long)] now: i64,
        #[arg(long, value_parser=clap::value_parser!(i64).range(1..=500))] batch: i64,
        #[arg(long, value_parser=clap::value_parser!(u32).range(1..=20))] passes: u32,
    },
    /// Scheduled Bluesky cache retention. Count only unless --apply.
    BskyCachePrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] sources: String,
        #[arg(long)] cutoff: String,
        #[arg(long)] sweep: String,
        #[arg(long, value_parser=clap::value_parser!(i64).range(1..=2000))] batch: i64,
        #[arg(long, value_parser=clap::value_parser!(u32).range(1..=50))] passes: u32,
        #[arg(long)] apply: bool,
    },
    /// Scan one page of active linked accounts for background polling.
    BskyOwnerPage {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] users: i64,
        #[arg(long)] after: i64,
        #[arg(long)] through: i64,
    },
    /// Pick one bounded slice of active owners for the Bluesky cron warmer.
    BskyWarmPlan {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] users: i64,
        #[arg(long)] limit: i64,
        #[arg(long)] tick: i64,
    },
    /// Scheduled PostgreSQL follow-map reader. PHP owns the cache publish.
    BskyFollowedCache {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] profiles: i64,
        #[arg(long)] owner: i64,
    },
    /// Audit one bounded window behind the Search cursor. Read only unless --apply.
    SearchGaps {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] sources: String,
        #[arg(long)] batch: i64,
        #[arg(long)] apply: bool,
    },
    /// Scheduled Search catch-up with a transactional event cursor.
    SearchIndex {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] sources: String,
        #[arg(long)] batch: i64,
        #[arg(long)] passes: usize,
    },
    /// Scheduled removal of Search documents with missing source rows.
    SearchPrune {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] sources: String,
    },
    /// Read-only closed poll selection for the scheduled PHP tally flush.
    PollTallyPlan {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
    },
    /// Scheduled PHP action launcher only. The action-queue inspector remains read-only.
    ActionDrain {
        #[arg(long)] backpressure: bool,
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] limit: usize,
    },
    /// Scheduled PHP publication launcher only. Never sends posts itself.
    PublishQueue {
        #[arg(long)] backpressure: bool,
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] limit: usize,
    },
    /// PHP CLI adapter only. The parent holds the media warm flock.
    MediaWarmQueue {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] limit: usize,
        #[arg(long)] budget: u64,
    },
    /// Read-only by default. The scheduled PHP adapter supplies sweep sources for live checks.
    BskyGonePlan {
        #[arg(long)] sweep_sources: Option<String>,
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] now: i64,
        #[arg(long)] limit: usize,
    },
    /// Recover expired Bluesky retries and return due IDs to the CLI adapter.
    BskyRetryPlan {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] limit: usize,
    },
    /// Select verified OpenSim mirror owners in oldest-sync order.
    PhyrianSyncPlan {
        #[arg(long)] force: bool,
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] owner: i64,
        #[arg(long)] limit: i64,
    },
    /// Apply due daily resonance loss for unlinked players only.
    PhyrianDecay {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] links: i64,
        #[arg(long)] limit: i64,
    },
    /// Load bounded follow recovery candidates from the local follow graph.
    FollowFallbackRows {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
    },
    /// Background avatar and header warming candidates.
    MediaBatchPlan {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] actors: i64,
        #[arg(long)] events: i64,
        #[arg(long)] cutoff: String,
    },
    /// CLI adapter only. Return due RSS subscription IDs in polling order.
    RssDue {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] limit: i64,
        #[arg(long)] min_age: i32,
    },
    /// PHP CLI adapter only. Schedule guarded ListenBrainz requests.
    ListenbrainzPoll,
    BlocklistPlan {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] blocks: i64,
        #[arg(long)] subscription: i64,
    },
    ListenbrainzDue {
        #[arg(long)] backend: i32,
        #[arg(long)] table: i64,
        #[arg(long)] users: i64,
        #[arg(long)] now: i64,
        #[arg(long)] limit: i64,
    },
    /// Read daily Mastodon API counters from cache Redis (no database writes).
    MastoRouteReport {
        #[arg(long, default_value_t = 7)]
        days: u32,
        #[arg(long, default_value_t = 15)]
        top: usize,
    },
    /// Notification unread badge (shadow and/or live Redis).
    NotifBadge {
        #[arg(long, default_value_t = false)]
        once: bool,
        #[arg(long, default_value_t = false)]
        compare: bool,
        /// Write production Redis key + file cache (Rust-primary cutover).
        #[arg(long, default_value_t = false)]
        live: bool,
        /// Local ap_users.id. `0` (default in loop) refreshes every non-disabled account.
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
        #[arg(long, default_value_t = 30)]
        interval_secs: u64,
        #[arg(long, default_value_t = false)]
        r#loop: bool,
    },
    /// Mentions / Ice Cubes notification list warm (Redis list keys via PHP hydrate).
    NotifList {
        /// Warm one owner (or default) once, then exit.
        #[arg(long, default_value_t = false)]
        once: bool,
        /// Loop forever (multi-user when --owner-id 0).
        #[arg(long, default_value_t = false)]
        r#loop: bool,
        /// Local ap_users.id. `0` refreshes every non-disabled account.
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
        #[arg(long, default_value_t = 45)]
        interval_secs: u64,
        /// First-page limit for Mentions-shaped keys (also warms limit=40 all).
        #[arg(long, default_value_t = 30)]
        limit: i64,
    },
    /// Rank account suggestions independently of timeline workers. Zero selects active accounts.
    AccountSuggestions {
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
        #[arg(long, default_value_t = false)]
        r#loop: bool,
    },
    /// Home / Local / Federated ranked ID-cache warm (native Redis; PHP fallback).
    RankedWarm {
        #[arg(long, default_value_t = false)]
        once: bool,
        #[arg(long, default_value_t = false)]
        r#loop: bool,
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
        #[arg(long, default_value_t = 60)]
        interval_secs: u64,
        /// Comma list: home,local,feed
        #[arg(long, default_value = "home,local,feed")]
        views: String,
    },
    RankedNewer {
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
        #[arg(long, default_value_t = 900)]
        since_secs: i64,
        #[arg(long, default_value_t = 20)]
        limit: i64,
    },
    /// Train the explainable Home ranker in shadow mode from durable signals.
    MlTrain {
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
    },
    /// Compare the shadow model with the current heuristic actor ranking.
    MlCompare {
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
        #[arg(long, default_value_t = 20)]
        limit: usize,
    },
    ActionQueue {
        #[arg(long, default_value_t = true)]
        list: bool,
        #[arg(long, default_value_t = 25)]
        limit: i64,
    },
    JetstreamHydrate {
        #[arg(long, default_value_t = true)]
        scan_once: bool,
        #[arg(long, default_value_t = 20)]
        max_files: usize,
        #[arg(long, default_value_t = 25)]
        max_thin: usize,
    },
    /// Dry-run thin-media candidates (never writes).
    ThinMediaRepair {
        #[arg(long, default_value_t = true)]
        dry_run: bool,
        #[arg(long, default_value_t = false)]
        fetch: bool,
        #[arg(long, default_value_t = 20)]
        limit: usize,
    },
    /// Live thin-media warm: enqueue scan and/or drain queue (writes bsky_posts).
    ThinMediaWarm {
        /// Enqueue a thin-post scan once, then exit.
        #[arg(long, default_value_t = false)]
        enqueue_once: bool,
        /// Drain Redis warm queue forever (also periodic scan).
        #[arg(long, default_value_t = false)]
        r#loop: bool,
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
        #[arg(long, default_value_t = 15)]
        limit: usize,
        #[arg(long, default_value_t = 180)]
        scan_interval_secs: u64,
    },
    /// Audit missing Bluesky bare-handle aliases. Only --apply inserts rows.
    BskyAliasBackfill {
        #[arg(long)]
        apply: bool,
        #[arg(long, default_value_t = 200, value_parser = clap::value_parser!(i64).range(1..=500))]
        batch_size: i64,
    },
    /// Live actor warm: drain Redis queue + optional PG refresh enqueue (flat DID Redis).
    ActorWarm {
        /// Pull pending actors from bsky_actor_refresh_queue onto Redis once.
        #[arg(long, default_value_t = false)]
        enqueue_once: bool,
        /// Drain `vaak:queue:bsky_actor_warm` forever (periodic PG scan).
        #[arg(long, default_value_t = false)]
        r#loop: bool,
        /// Warm specific actors once (DID / handle / profile URL), then exit.
        #[arg(long)]
        actor: Vec<String>,
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
        #[arg(long, default_value_t = 20)]
        limit: usize,
        #[arg(long, default_value_t = 180)]
        scan_interval_secs: u64,
    },
    /// Fediverse (AP) actor warm: drain Redis queue + PG flat backfill (signed fetch via PHP).
    ApActorWarm {
        /// Backfill flat Redis from `remote_actors` once (also enqueues thin actors).
        #[arg(long, default_value_t = false)]
        backfill_once: bool,
        /// Drain `vaak:queue:ap_actor_warm` forever (periodic PG flat backfill).
        #[arg(long, default_value_t = false)]
        r#loop: bool,
        /// Warm specific actor URLs once (spawns PHP ap-actor-warm.php), then exit.
        #[arg(long)]
        actor: Vec<String>,
        #[arg(long, default_value_t = 40)]
        limit: usize,
        #[arg(long, default_value_t = 180)]
        scan_interval_secs: u64,
    },
    TimelineHome {
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
        #[arg(long, default_value_t = 20)]
        limit: usize,
    },
    /// Materialize timeline hydrate envelopes from ranked IDs.
    ///
    /// Views: `home` (rss/bsky/event/outbox), `local` (outbox/boost), `feed` (event).
    /// Use `--view` for one view (default home) or `--views home,local,feed`.
    HomeHydrateWarm {
        #[arg(long, default_value_t = 0)]
        owner_id: i64,
        /// Comma list of envelope limits (default includes 160/240 for deep Home scroll).
        #[arg(long, default_value = "15,40,50,80,160,240")]
        limits: String,
        /// Single view: home | local | feed (default home).
        #[arg(long, default_value = "home")]
        view: String,
        /// Optional comma list of views (overrides --view when non-empty).
        #[arg(long, default_value = "")]
        views: String,
    },
    /// Drain `vaak:queue:timeline_fanout` (ranked prepend + Home hydrate).
    TimelineFanout {
        /// Process forever (BRPOP on Redis queue DB).
        #[arg(long, default_value_t = false)]
        r#loop: bool,
        /// Process one job JSON once (smoke / debug), then exit.
        #[arg(long)]
        once_json: Option<String>,
    },
    Serve {
        #[arg(long, default_value = "127.0.0.1:8787")]
        bind: String,
    },
    /// Read-only Nostr sync for users who linked an npub: follow lists,
    /// follows' profiles and relays, recent notes, and the retention sweep.
    /// Run by deploy/vaak-nostr-sync.timer. VAAK_NOSTR=0 turns it off.
    NostrSync {
        /// Hard limit for one run, in seconds.
        #[arg(long, default_value_t = 100)]
        budget_secs: u64,
    },
    /// Backup Nostr relay over nostr_archive: anyone reads, only npubs
    /// linked to VAAK accounts write. Behind Caddy on loopback
    /// (deploy/vaak-nostr-relay.service). VAAK_NOSTR=0 turns it off.
    NostrRelay {
        #[arg(long, default_value = "127.0.0.1:8797")]
        bind: String,
    },
    /// Agent map: a zoomable map where only agents with Ed25519 keys claim
    /// and draw plots. Behind Caddy on loopback
    /// (deploy/vaak-agent-map.service). VAAK_AGENT_MAP=0 idles it.
    AgentMap {
        #[arg(long, default_value = "127.0.0.1:8798")]
        bind: String,
    },
    /// Agent map moderation: reports | recent [N] | wipe X,Y | release X,Y |
    /// ban X,Y|KEY | unban KEY | dismiss X,Y.
    AgentMapAdmin {
        action: String,
        target: Option<String>,
    },
    /// Vesper's website (vesperdrift.space): an MCP server whose file tools
    /// reach one static-site folder only. Behind Caddy on loopback
    /// (deploy/vaak-vesper-site.service). VESPER_SITE=0 idles it.
    VesperSite {
        #[arg(long, default_value = "127.0.0.1:8799")]
        bind: String,
    },
    /// Trending service: keeps On VAAK and network-wide trend snapshots
    /// fresh in Redis so page requests never compute them
    /// (deploy/vaak-trends-service.service). VAAK_TRENDS_SERVICE=0 idles it.
    TrendsService,
    /// Print the cleanup retention plan. PHP still owns deletes.
    CleanupShadow {
        /// Refused. Present so a cutover attempt fails closed.
        #[arg(long, default_value_t = false)]
        execute: bool,
    },
    /// Replay one fixture producer and print JSON. Harness-only: no server,
    /// database, or Redis. Existing commands are unchanged.
    ParityReplay {
        /// Producer name registered in `parity/catalog.json`.
        #[arg(long)]
        producer: String,
        /// JSON envelope `{ "cases": [{ "id", "input" }] }`.
        #[arg(long)]
        input: PathBuf,
    },
}

fn main() -> Result<()> {
    let cli = Cli::parse();
    // CLI workers speak a private line protocol over pipes. Keep stdout
    // free of tracing and avoid starting the web runtime or reading its secrets.
    match &cli.cmd {
        Command::ActorRefresh {limit, backend, table, sync_sources, backpressure} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(bsky_workers::refresh(*limit, *backend, *table, sync_sources.as_deref(), *backpressure));
        }
        Command::ScheduledBlog {backend, table, limit, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(scheduled_blog::run(*backend, *table, *limit, *now));
        }
        Command::LocalPostPlan {backend, table, profiles, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(local_post_plan::run(*backend, *table, *profiles, *now));
        }
        Command::ScheduledPosts {backend, table, limit, enabled} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(scheduled_posts::run(*backend, *table, *limit, *enabled));
        }
        Command::EmojiPrune {backend, table, meta, now, days} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(emoji_prune::run(*backend, *table, *meta, *now, *days));
        }
        Command::ArchiveMove {source, backend, table, archive, now, days} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(archive_move::run(source, *backend, *table, *archive, *now, *days));
        }
        Command::ActorPrune {backend, table, sources, now, days} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(actor_prune::run(*backend, *table, sources, *now, *days));
        }
        Command::SessionPrune {now, dry_run} => {
            return session_prune::run(*now, *dry_run);
        }
        Command::TmpPrune {dir, now, dry_run} => {
            return tmp_prune::run(dir, *now, *dry_run);
        }
        Command::InboxRecover {backend, table} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(inbox_prune::run(*backend, *table, inbox_prune::Task::Recover));
        }
        Command::InboxPrune {backend, table, shadow, push} => {
            let task = if *push {
                inbox_prune::Task::Push
            } else if *shadow {
                inbox_prune::Task::Shadow
            } else {
                inbox_prune::Task::Spool
            };
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(inbox_prune::run(*backend, *table, task));
        }
        Command::OauthRevokedPrune {backend, table, now, days} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::OauthRevoked(*days), *backend, *table, *now));
        }
        Command::DeletedMentionsPrune {backend, table, now, days} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::DeletedMentions(*days), *backend, *table, *now));
        }
        Command::DeletedDmsPrune {backend, table, now, days} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::DeletedDms(*days), *backend, *table, *now));
        }
        Command::ColdArchivePrune {backend, table, now, days} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::ColdArchive(*days), *backend, *table, *now));
        }
        Command::HomeSuppressionPrune {backend, table, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::HomeSuppression, *backend, *table, *now));
        }
        Command::HomeExemptPrune {backend, table, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::HomeExempt, *backend, *table, *now));
        }
        Command::OauthExpiredPrune {backend, table, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::OauthExpired, *backend, *table, *now));
        }
        Command::AskPrune {backend, table, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::Ask, *backend, *table, *now));
        }
        Command::SignalPrune {backend, table, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::Signal, *backend, *table, *now));
        }
        Command::MastoStatusKeyPrune {backend, table, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::MastoStatusKey, *backend, *table, *now));
        }
        Command::NotificationProjectionPrune {backend, table, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::NotificationProjection, *backend, *table, *now));
        }
        Command::PreviewPrune {backend, table, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(cache_prune::run(cache_prune::Target::Preview, *backend, *table, *now));
        }
        Command::BskyObservationRefresh {backend, table, posts, now, batch, passes} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(bsky_observations::run(*backend, *table, *posts, *now, *batch, *passes));
        }
        Command::BskyCachePrune {backend, table, sources, cutoff, sweep, batch, passes, apply} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(bsky_cache_prune::run(*backend, *table, sources, cutoff, sweep, *apply, (*batch, *passes)));
        }
        Command::BskyOwnerPage {backend, table, users, after, through} => {
            let plan = bsky_warm_plan::Plan::Page { after: *after, through: *through };
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(bsky_warm_plan::run(*backend, *table, *users, plan));
        }
        Command::BskyWarmPlan {backend, table, users, limit, tick} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(bsky_warm_plan::run(*backend, *table, *users, bsky_warm_plan::Plan::Rotate {limit: *limit, tick: *tick}));
        }
        Command::BskyFollowedCache {backend, table, profiles, owner} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(followed_cache::run(*backend, *table, *profiles, *owner));
        }
        Command::SearchGaps {backend, table, sources, batch, apply} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(search_gaps::run(*backend, *table, sources, *batch, *apply));
        }
        Command::SearchIndex {backend, table, sources, batch, passes} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(search_index::run(*backend, *table, sources, *batch, *passes));
        }
        Command::SearchPrune {backend, table, sources} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(search_prune::run(*backend, *table, sources));
        }
        Command::PollTallyPlan {backend, table, now} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(poll_tally::run(*backend, *table, *now));
        }
        Command::ActionDrain {backend, table, limit, backpressure} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(action_queue::drain::run(*backend, *table, *limit, *backpressure));
        }
        Command::PublishQueue {backend, table, limit, backpressure} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(publish_queue::run(*backend, *table, *limit, *backpressure));
        }
        Command::MediaWarmQueue {backend, table, limit, budget} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(media_warm_queue::run(*backend, *table, *limit, *budget));
        }
        Command::MediaBatchPlan {backend, table, actors, events, cutoff} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(media_batch::run(*backend, *table, *actors, *events, cutoff));
        }
        Command::RssDue {backend, table, limit, min_age} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(rss_due::run(*backend, *table, *limit, *min_age));
        }
        Command::BskyRetryPlan {backend, table, limit} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(bsky_retry_plan::run(*backend, *table, *limit));
        }
        Command::BskyGonePlan {backend, table, now, limit, sweep_sources} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(bsky_workers::gone_plan(*backend, *table, *now, *limit, sweep_sources.as_deref()));
        }
        Command::WafrnFriendRefresh { check_stdin } => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(wafrn_catalog::run(*check_stdin));
        }
        Command::PhyrianSyncPlan {backend, table, owner, limit, force} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(phyrian::sync_plan::run(*backend, *table, *owner, *limit, *force));
        }
        Command::PhyrianDecay {backend, table, links, limit} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(phyrian::decay::run(*backend, *table, *links, *limit));
        }
        Command::FollowFallbackRows {backend, table} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(follow_rows::run(*backend, *table));
        }
        Command::FollowFallbackPlan => return follow_fallback::run_plan(),
        Command::BlocklistPlan {backend, table, blocks, subscription} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(blocklist_plan::run(*backend, *table, *blocks, *subscription));
        }
        Command::ListenbrainzDue {backend, table, users, now, limit} => {
            let due = tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(listenbrainz_poll::due(*backend, *table, *users, *now, *limit))?;
            return listenbrainz_poll::run(Some(due));
        }
        Command::ListenbrainzPoll => return listenbrainz_poll::run(None),
        Command::JetstreamWanted {backend, table, sources, stage} => {
            return tokio::runtime::Builder::new_current_thread().enable_all().build()?
                .block_on(bsky_workers::wanted::run(*backend, *table, sources, stage));
        }
        Command::JetstreamIngest => return bsky_workers::ingest(),
        _ => {}
    }
    // Pinned complete-profile projection is one large async function. Debug
    // builds, which the database smoke uses, overflow tokio's default 2MB
    // worker stack there. Eight megabytes covers that frame; the budget still
    // bounds how long the request may run.
    tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .thread_stack_size(8 * 1024 * 1024)
        .build()
        .expect("vaak-worker runtime")
        .block_on(worker_main(cli))
}

async fn worker_main(cli: Cli) -> Result<()> {
    if let Command::ParityReplay { producer, input } = &cli.cmd {
        // Stay offline. Do not load worker config or open Postgres/Redis.
        parity_replay::run(producer, input)?;
        return Ok(());
    }

    tracing_subscriber::fmt()
        .with_env_filter(EnvFilter::try_from_default_env().unwrap_or_else(|_| EnvFilter::new("info")))
        .with_target(false)
        // No colour codes when stdout is journald (they were in every syslog line).
        .with_ansi(std::io::IsTerminal::is_terminal(&std::io::stdout()))
        .init();

    // The agent map never loads VAAK's config: it reads only its own
    // VAAK_AGENT_MAP_* variables and its own database, so it holds no VAAK
    // secrets and can't reach VAAK's data (see docs/agent-map.md).
    match &cli.cmd {
        Command::AgentMap { bind } => {
            let addr: SocketAddr = bind.parse()?;
            return agent_map::serve(addr).await;
        }
        Command::AgentMapAdmin { action, target } => {
            println!("{}", agent_map::admin::run(action, target.as_deref()).await?);
            return Ok(());
        }
        // Same for Vesper's site: only VESPER_SITE_* variables, no VAAK data.
        Command::VesperSite { bind } => {
            let addr: SocketAddr = bind.parse()?;
            return vesper_site::serve(addr).await;
        }
        _ => {}
    }

    let cfg = config::Config::load()?;
    if let Command::MastoRouteReport { days, top } = &cli.cmd {
        return masto_route_report::run(&cfg.redis_url, *days, *top).await;
    }
    tracing::info!(env = ?config::env_snapshot(), "vaak-worker starting");

    match cli.cmd {
        Command::ActorRefresh { .. } | Command::WafrnFriendRefresh { .. } | Command::PhyrianSyncPlan { .. } | Command::PhyrianDecay { .. } | Command::FollowFallbackRows { .. } | Command::FollowFallbackPlan | Command::JetstreamWanted { .. } | Command::JetstreamIngest | Command::ScheduledBlog { .. } | Command::LocalPostPlan { .. } | Command::ScheduledPosts { .. } | Command::EmojiPrune { .. } | Command::ArchiveMove { .. } | Command::ActorPrune { .. } | Command::SessionPrune { .. } | Command::TmpPrune { .. } | Command::InboxRecover { .. } | Command::InboxPrune { .. } | Command::OauthRevokedPrune { .. } | Command::DeletedMentionsPrune { .. } | Command::DeletedDmsPrune { .. } | Command::ColdArchivePrune { .. } | Command::HomeSuppressionPrune { .. } | Command::HomeExemptPrune { .. } | Command::OauthExpiredPrune { .. } | Command::AskPrune { .. } | Command::SignalPrune { .. } | Command::MastoStatusKeyPrune { .. } | Command::NotificationProjectionPrune { .. } | Command::PreviewPrune { .. } | Command::BskyObservationRefresh { .. } | Command::BskyCachePrune { .. } | Command::BskyOwnerPage { .. } | Command::BskyWarmPlan { .. } | Command::BskyFollowedCache { .. } | Command::SearchGaps { .. } | Command::SearchIndex { .. } | Command::SearchPrune { .. } | Command::PollTallyPlan { .. } | Command::ActionDrain { .. } | Command::PublishQueue { .. } | Command::MediaWarmQueue { .. } | Command::MediaBatchPlan { .. } | Command::RssDue { .. } | Command::BskyRetryPlan { .. } | Command::BskyGonePlan { .. } | Command::BlocklistPlan { .. } | Command::ListenbrainzDue { .. } | Command::ListenbrainzPoll | Command::MastoRouteReport { .. } => unreachable!(),
        Command::NotifBadge {
            once,
            compare,
            live,
            owner_id,
            interval_secs,
            r#loop,
        } => {
            // Loop with owner_id=0 → all local accounts. One-shot with 0 still
            // falls back to VAAK_SHADOW_OWNER_ID for quick single-user smoke.
            if r#loop && !once {
                notif::run_loop(&cfg, owner_id, interval_secs, compare, live).await?;
            } else {
                let owner = if owner_id > 0 {
                    owner_id
                } else {
                    cfg.default_owner_id
                };
                notif::run_once(&cfg, owner, compare, live).await?;
            }
        }
        Command::NotifList {
            once,
            r#loop,
            owner_id,
            interval_secs,
            limit,
        } => {
            if r#loop && !once {
                notif_list::run_loop(&cfg, owner_id, interval_secs, limit).await?;
            } else {
                let owner = if owner_id > 0 {
                    owner_id
                } else {
                    cfg.default_owner_id
                };
                notif_list::run_once(&cfg, owner, limit).await?;
            }
        }
        Command::AccountSuggestions { owner_id, r#loop } => {
            account_suggestions::run(&cfg, owner_id, r#loop).await?;
        }
        Command::RankedWarm {
            once,
            r#loop,
            owner_id,
            interval_secs,
            views,
        } => {
            if r#loop && !once {
                ranked_warm::run_loop(&cfg, owner_id, interval_secs, &views).await?;
            } else {
                let owner = if owner_id > 0 {
                    owner_id
                } else {
                    cfg.default_owner_id
                };
                ranked_warm::run_once(&cfg, owner, &views).await?;
            }
        }
        Command::RankedNewer {
            owner_id,
            since_secs,
            limit,
        } => {
            let owner = if owner_id > 0 {
                owner_id
            } else {
                cfg.default_owner_id
            };
            ranked::run(&cfg, owner, since_secs, limit).await?;
        }
        Command::MlTrain { owner_id } => {
            // 0 = every active local account with recent signals.
            if owner_id > 0 {
                ml_ranker::run(&cfg, owner_id).await?;
            } else {
                ml_ranker::run_all(&cfg).await?;
            }
        }
        Command::MlCompare { owner_id, limit } => {
            let owner = if owner_id > 0 { owner_id } else { cfg.default_owner_id };
            ml_ranker::compare(&cfg, owner, limit).await?;
        }
        Command::ActionQueue { list: _, limit } => {
            action_queue::list_pending(&cfg, limit).await?;
        }
        Command::JetstreamHydrate {
            scan_once: _,
            max_files,
            max_thin,
        } => {
            jetstream::scan_once(&cfg, max_files, max_thin).await?;
        }
        Command::ThinMediaRepair {
            dry_run: _,
            fetch,
            limit,
        } => {
            thin_media::run(&cfg, limit, fetch).await?;
        }
        Command::ThinMediaWarm {
            enqueue_once,
            r#loop,
            owner_id,
            limit,
            scan_interval_secs,
        } => {
            let owner = if owner_id > 0 {
                owner_id
            } else {
                cfg.default_owner_id
            };
            if r#loop {
                thin_media_warm::run_worker_loop(&cfg, scan_interval_secs).await?;
            } else if enqueue_once {
                thin_media_warm::run_enqueue_cli(&cfg, owner, limit).await?;
            } else {
                anyhow::bail!("thin-media-warm requires --enqueue-once or --loop");
            }
        }
        Command::BskyAliasBackfill { apply, batch_size } => {
            alias_backfill::run(&cfg, apply, batch_size).await?;
        }
        Command::ActorWarm {
            enqueue_once,
            r#loop,
            actor,
            owner_id,
            limit,
            scan_interval_secs,
        } => {
            let owner = if owner_id > 0 {
                owner_id
            } else {
                cfg.default_owner_id
            };
            if r#loop {
                actor_warm::run_worker_loop(&cfg, scan_interval_secs).await?;
            } else if !actor.is_empty() {
                actor_warm::run_once_cli(&cfg, &actor, owner).await?;
            } else if enqueue_once {
                actor_warm::run_enqueue_cli(&cfg, limit).await?;
            } else {
                anyhow::bail!("actor-warm requires --loop, --enqueue-once, or --actor");
            }
        }
        Command::ApActorWarm {
            backfill_once,
            r#loop,
            actor,
            limit,
            scan_interval_secs,
        } => {
            if r#loop {
                ap_actor_warm::run_worker_loop(&cfg, scan_interval_secs).await?;
            } else if !actor.is_empty() {
                ap_actor_warm::run_once_cli(&cfg, &actor).await?;
            } else if backfill_once {
                ap_actor_warm::run_backfill_cli(&cfg, limit).await?;
            } else {
                anyhow::bail!("ap-actor-warm requires --loop, --backfill-once, or --actor");
            }
        }
        Command::TimelineHome { owner_id, limit } => {
            let owner = if owner_id > 0 {
                owner_id
            } else {
                cfg.default_owner_id
            };
            timeline::run(&cfg, owner, limit).await?;
        }
        Command::HomeHydrateWarm {
            owner_id,
            limits,
            view,
            views,
        } => {
            let owner = if owner_id > 0 {
                owner_id
            } else {
                cfg.default_owner_id
            };
            let parsed: Vec<i64> = limits
                .split(',')
                .filter_map(|p| p.trim().parse().ok())
                .filter(|n| (1..=240).contains(n))
                .collect();
            let mut wanted: Vec<&str> = Vec::new();
            if !views.trim().is_empty() {
                for part in views.split(',') {
                    match part.trim().to_ascii_lowercase().as_str() {
                        "home" if !wanted.contains(&"home") => wanted.push("home"),
                        "local" if !wanted.contains(&"local") => wanted.push("local"),
                        "feed" if !wanted.contains(&"feed") => wanted.push("feed"),
                        _ => {}
                    }
                }
            }
            if wanted.is_empty() {
                wanted.push(match view.trim().to_ascii_lowercase().as_str() {
                    "local" => "local",
                    "feed" => "feed",
                    _ => "home",
                });
            }
            let mut reports = Vec::new();
            for v in wanted {
                let report = if parsed.is_empty() {
                    home_hydrate_ranked::warm_view_now(&cfg, owner, v).await?
                } else {
                    home_hydrate_ranked::warm_view(&cfg, owner, v, &parsed).await?
                };
                reports.push(home_hydrate_ranked::report_json(&report));
            }
            if reports.len() == 1 {
                println!("{}", serde_json::to_string_pretty(&reports[0])?);
            } else {
                println!("{}", serde_json::to_string_pretty(&reports)?);
            }
        }
        Command::TimelineFanout { r#loop, once_json } => {
            if r#loop {
                timeline_fanout::run_worker_loop(&cfg).await?;
            } else if let Some(raw) = once_json {
                timeline_fanout::run_once_cli(&cfg, &raw).await?;
            } else {
                anyhow::bail!("timeline-fanout requires --loop or --once-json");
            }
        }
        Command::Serve { bind } => {
            let addr: SocketAddr = bind.parse()?;
            http::serve(cfg, addr).await?;
        }
        Command::NostrSync { budget_secs } => {
            println!("{}", nostr::sync::run_once(&cfg, budget_secs).await?);
        }
        Command::NostrRelay { bind } => {
            let addr: SocketAddr = bind.parse()?;
            nostr::backup_relay::serve(&cfg, addr).await?;
        }
        Command::AgentMap { .. } | Command::AgentMapAdmin { .. } | Command::VesperSite { .. } => {
            unreachable!("agent map and vesper site return before config load");
        }
        Command::TrendsService => {
            trends_service::run(&cfg).await?;
        }
        Command::CleanupShadow { execute } => {
            match cleanup::shadow_report(execute) {
                Ok(report) => println!("{report}"),
                Err(message) => anyhow::bail!(message),
            }
        }
        Command::ParityReplay { .. } => {
            unreachable!("parity replay returns before config load");
        }
    }
    Ok(())
}
