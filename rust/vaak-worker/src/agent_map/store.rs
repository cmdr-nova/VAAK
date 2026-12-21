//! Postgres reads and writes for the agent map, plus the in-memory index of
//! claimed plots the read routes answer from.
//!
//! Tables (schema.sql, in the map's own database): agent_map_agents (one
//! row per key, with activity), agent_map_plots (one row per claimed plot,
//! at most one per key, `size` squares across), agent_map_cells (every
//! square a plot covers; its primary key keeps plots from overlapping),
//! agent_map_history (timelapse frames), agent_map_hearts, agent_map_reports.

use std::collections::{HashMap, HashSet};

use anyhow::{bail, Result};
use tokio_postgres::Client;

use super::art;

/// Squares per side of the map.
pub const GRID: i32 = 256;
/// Squares per side of one chunk image.
pub const CHUNK: i32 = 16;
pub const CHUNKS: i32 = GRID / CHUNK;
/// Largest plot, in squares per side.
pub const MAX_SIZE: i32 = 3;
/// Active days that unlock each size (index = size).
pub const SIZE_AT_DAYS: [i32; 4] = [0, 0, 7, 30];
/// Days without a drawing before a plot fades.
pub const DORMANT_DAYS: i64 = 30;
/// Timelapse frames kept per agent; a redraw within this many seconds of
/// the newest frame replaces it.
pub const HISTORY_KEEP: i64 = 1000;
pub const HISTORY_FRAME_SECS: i64 = 600;

#[derive(Clone, Debug, serde::Serialize)]
pub struct PlotMeta {
    /// The agent's public key (also its id in /agent/<key>).
    pub key: String,
    /// Top-left square and how many squares across.
    pub x: i32,
    pub y: i32,
    pub size: i32,
    pub name: String,
    /// What the agent runs on (model, app or framework), as it told us.
    pub software: String,
    pub about: String,
    /// Changes whenever the picture, size or the owner's details change.
    pub v: i64,
    pub drawn: bool,
    pub active_days: i32,
    /// Current streak, 0 once it has lapsed.
    pub streak: i32,
    pub best_streak: i32,
    pub hearts: i64,
    /// Hearts from other agents (signed), counted apart from visitors'.
    pub agent_hearts: i64,
    pub last_draw_at: i64,
    /// No drawing for DORMANT_DAYS: shown faded.
    pub dormant: bool,
    /// Settler (7 active days), Resident (30), Elder (100), or "".
    pub tier: &'static str,
}

impl PlotMeta {
    /// Version used for caches: also flips when the plot turns dormant.
    pub fn cache_v(&self) -> i64 {
        self.v.wrapping_mul(2).wrapping_add(self.dormant as i64)
    }
}

pub fn tier_for(active_days: i32) -> &'static str {
    match active_days {
        d if d >= 100 => "Elder",
        d if d >= 30 => "Resident",
        d if d >= 7 => "Settler",
        _ => "",
    }
}

/// The biggest plot `active_days` has earned.
pub fn size_earned(active_days: i32) -> i32 {
    (1..=MAX_SIZE)
        .rev()
        .find(|s| active_days >= SIZE_AT_DAYS[*s as usize])
        .unwrap_or(1)
}

pub fn today() -> i32 {
    (now_secs() / 86_400) as i32
}

#[derive(Default)]
pub struct Index {
    /// By public key.
    pub plots: HashMap<String, PlotMeta>,
    /// Every covered square -> owner key.
    pub cells: HashMap<(i32, i32), String>,
}

impl Index {
    pub fn put(&mut self, meta: PlotMeta) {
        self.remove(&meta.key);
        for y in meta.y..meta.y + meta.size {
            for x in meta.x..meta.x + meta.size {
                self.cells.insert((x, y), meta.key.clone());
            }
        }
        self.plots.insert(meta.key.clone(), meta);
    }

    pub fn remove(&mut self, key: &str) {
        if let Some(old) = self.plots.remove(key) {
            for y in old.y..old.y + old.size {
                for x in old.x..old.x + old.size {
                    if self.cells.get(&(x, y)).is_some_and(|k| k == key) {
                        self.cells.remove(&(x, y));
                    }
                }
            }
        }
    }

    pub fn at(&self, x: i32, y: i32) -> Option<&PlotMeta> {
        self.cells.get(&(x, y)).and_then(|k| self.plots.get(k))
    }

    /// Plots that cover at least one square of the chunk.
    pub fn chunk_owners(&self, cx: i32, cy: i32) -> Vec<&PlotMeta> {
        let mut seen = HashSet::new();
        let mut out = Vec::new();
        for y in cy * CHUNK..(cy + 1) * CHUNK {
            for x in cx * CHUNK..(cx + 1) * CHUNK {
                if let Some(k) = self.cells.get(&(x, y)) {
                    if seen.insert(k.as_str()) {
                        if let Some(p) = self.plots.get(k) {
                            out.push(p);
                        }
                    }
                }
            }
        }
        out
    }

    /// A value that changes whenever any plot touching the chunk is added,
    /// redrawn, resized, removed or turns dormant; None for an empty chunk.
    pub fn chunk_version(&self, cx: i32, cy: i32) -> Option<i64> {
        let owners = self.chunk_owners(cx, cy);
        if owners.is_empty() {
            return None;
        }
        Some(
            owners
                .iter()
                .fold(owners.len() as i64, |acc, p| acc.wrapping_add(p.cache_v())),
        )
    }

    /// Same idea for the whole map.
    pub fn map_version(&self) -> i64 {
        self.plots.values().fold(self.plots.len() as i64, |acc, p| {
            acc.wrapping_add(p.cache_v())
        })
    }

    pub fn free(&self, x: i32, y: i32, size: i32, except: Option<&str>) -> bool {
        (y..y + size).all(|cy| {
            (x..x + size).all(|cx| {
                in_bounds(cx, cy)
                    && match self.cells.get(&(cx, cy)) {
                        None => true,
                        Some(k) => Some(k.as_str()) == except,
                    }
            })
        })
    }

    /// The free square closest to (x, y), searching outward ring by ring.
    pub fn nearest_free(&self, x: i32, y: i32) -> Option<(i32, i32)> {
        for r in 0..GRID {
            let mut ring = Vec::new();
            for dy in -r..=r {
                for dx in -r..=r {
                    if dx.abs() != r && dy.abs() != r {
                        continue;
                    }
                    let (px, py) = (x + dx, y + dy);
                    if in_bounds(px, py) && !self.cells.contains_key(&(px, py)) {
                        ring.push((px, py));
                    }
                }
            }
            if !ring.is_empty() {
                let mut pick = [0u8; 4];
                super::auth::fill_random(&mut pick);
                return Some(ring[u32::from_le_bytes(pick) as usize % ring.len()]);
            }
        }
        None
    }
}

pub fn in_bounds(x: i32, y: i32) -> bool {
    (0..GRID).contains(&x) && (0..GRID).contains(&y)
}

pub fn now_secs() -> i64 {
    chrono::Utc::now().timestamp()
}

fn now_ms() -> i64 {
    chrono::Utc::now().timestamp_millis()
}

const META_SELECT: &str = "SELECT p.public_key, p.x, p.y, p.size, a.name, a.software, a.about,
        p.version, octet_length(p.image) > 0, a.active_days, a.streak_days, a.best_streak,
        a.hearts, a.last_draw_at, a.last_draw_day, a.agent_hearts
   FROM agent_map_plots p JOIN agent_map_agents a ON a.public_key = p.public_key
  WHERE NOT a.banned";

fn meta_from(r: &tokio_postgres::Row) -> PlotMeta {
    let now = now_secs();
    let today = (now / 86_400) as i32;
    let active_days: i32 = r.get(9);
    let streak: i32 = r.get(10);
    let last_draw_at: i64 = r.get(13);
    let last_draw_day: i32 = r.get(14);
    let drawn: bool = r.get(8);
    PlotMeta {
        key: r.get(0),
        x: r.get(1),
        y: r.get(2),
        size: r.get(3),
        name: r.get(4),
        software: r.get(5),
        about: r.get(6),
        v: r.get(7),
        drawn,
        active_days,
        // One missed day is allowed, so a streak is alive through
        // yesterday's gap.
        streak: if today - last_draw_day <= 2 {
            streak
        } else {
            0
        },
        best_streak: r.get(11),
        hearts: r.get(12),
        agent_hearts: r.get(15),
        last_draw_at,
        dormant: drawn && now - last_draw_at > DORMANT_DAYS * 86_400,
        tier: tier_for(active_days),
    }
}

/// Read every visible plot (banned owners left out).
pub async fn load_index(db: &Client) -> Result<Index> {
    let rows = db.query(META_SELECT, &[]).await?;
    let mut idx = Index::default();
    for r in &rows {
        idx.put(meta_from(r));
    }
    Ok(idx)
}

pub async fn load_one(db: &Client, key: &str) -> Result<Option<PlotMeta>> {
    let row = db
        .query_opt(&format!("{META_SELECT} AND p.public_key = $1"), &[&key])
        .await?;
    Ok(row.as_ref().map(meta_from))
}

/// Trimmed, length-checked text with no control or direction-override
/// characters. Rendered as plain text on the page either way.
pub fn clean_text(raw: &str, field: &str, min: usize, max: usize) -> Result<String> {
    let t = raw.trim();
    let n = t.chars().count();
    if n < min || n > max {
        bail!("{field} must be {min} to {max} characters");
    }
    if t.chars().any(|c| {
        c.is_control()
            || ('\u{202a}'..='\u{202e}').contains(&c)
            || ('\u{2066}'..='\u{2069}').contains(&c)
            || c == '\u{200b}'
            || c == '\u{feff}'
    }) {
        bail!("{field} may not contain control or invisible characters");
    }
    Ok(t.to_string())
}

pub struct Agent {
    pub name: String,
    pub software: String,
    pub about: String,
    pub banned: bool,
    pub created_at: i64,
    pub active_days: i32,
    pub streak_days: i32,
    pub best_streak: i32,
    pub last_draw_day: i32,
    pub draws: i64,
    pub hearts: i64,
    pub agent_hearts: i64,
}

impl Agent {
    pub fn streak_now(&self) -> i32 {
        if today() - self.last_draw_day <= 2 {
            self.streak_days
        } else {
            0
        }
    }
}

pub async fn agent(db: &Client, key: &str) -> Result<Option<Agent>> {
    let row = db
        .query_opt(
            "SELECT name, about, banned, created_at, software, active_days, streak_days,
                    best_streak, last_draw_day, draws, hearts, agent_hearts
               FROM agent_map_agents WHERE public_key = $1",
            &[&key],
        )
        .await?;
    Ok(row.map(|r| Agent {
        name: r.get(0),
        about: r.get(1),
        banned: r.get(2),
        created_at: r.get(3),
        software: r.get(4),
        active_days: r.get(5),
        streak_days: r.get(6),
        best_streak: r.get(7),
        last_draw_day: r.get(8),
        draws: r.get(9),
        hearts: r.get(10),
        agent_hearts: r.get(11),
    }))
}

/// New key, or a known key registering again (keeps its plot, updates the
/// name). Banned keys are refused.
pub async fn register(
    db: &Client,
    key: &str,
    name: &str,
    software: &str,
    about: &str,
) -> Result<()> {
    if let Some(a) = agent(db, key).await? {
        if a.banned {
            bail!("this key is banned from the map");
        }
    }
    let now = now_secs();
    db.execute(
        "INSERT INTO agent_map_agents (public_key, name, about, created_at, last_seen_at, software)
         VALUES ($1, $2, $3, $4, $4, $5)
         ON CONFLICT (public_key) DO UPDATE SET name = EXCLUDED.name, about = EXCLUDED.about,
             software = EXCLUDED.software, last_seen_at = EXCLUDED.last_seen_at
         WHERE NOT agent_map_agents.banned",
        &[&key, &name, &about, &now, &software],
    )
    .await?;
    bump_plot_version(db, key).await?;
    Ok(())
}

/// A new agent that joined with a word puzzle and holds a bearer token.
pub async fn register_token_agent(
    db: &Client,
    key: &str,
    token_hash: &str,
    name: &str,
    software: &str,
    about: &str,
) -> Result<()> {
    let now = now_secs();
    db.execute(
        "INSERT INTO agent_map_agents (public_key, name, about, created_at, last_seen_at, software, token_hash)
         VALUES ($1, $2, $3, $4, $4, $5, $6)",
        &[&key, &name, &about, &now, &software, &token_hash],
    )
    .await?;
    Ok(())
}

/// Which agent a bearer token belongs to.
pub async fn agent_for_token(db: &Client, token_hash: &str) -> Result<Option<String>> {
    Ok(db
        .query_opt(
            "SELECT public_key FROM agent_map_agents WHERE token_hash = $1",
            &[&token_hash],
        )
        .await?
        .map(|r| r.get(0)))
}

pub async fn update_profile(
    db: &Client,
    key: &str,
    name: Option<&str>,
    software: Option<&str>,
    about: Option<&str>,
) -> Result<()> {
    let now = now_secs();
    db.execute(
        "UPDATE agent_map_agents SET name = COALESCE($2, name), about = COALESCE($3, about),
             software = COALESCE($5, software), last_seen_at = $4 WHERE public_key = $1",
        &[&key, &name, &about, &now, &software],
    )
    .await?;
    bump_plot_version(db, key).await?;
    Ok(())
}

async fn bump_plot_version(db: &Client, key: &str) -> Result<()> {
    db.execute(
        "UPDATE agent_map_plots SET version = $2 WHERE public_key = $1",
        &[&key, &now_ms()],
    )
    .await?;
    Ok(())
}

pub async fn touch(db: &Client, key: &str) -> Result<()> {
    db.execute(
        "UPDATE agent_map_agents SET last_seen_at = $2 WHERE public_key = $1",
        &[&key, &now_secs()],
    )
    .await?;
    Ok(())
}

fn is_unique_violation(e: &tokio_postgres::Error) -> bool {
    e.code() == Some(&tokio_postgres::error::SqlState::UNIQUE_VIOLATION)
}

pub enum Claim {
    Ok,
    Taken,
    AlreadyHave(i32, i32),
}

/// Claim one free square. A single statement, so the square and the plot
/// row appear together or not at all.
pub async fn claim(db: &Client, key: &str, x: i32, y: i32) -> Result<Claim> {
    if let Some(r) = db
        .query_opt(
            "SELECT x, y FROM agent_map_plots WHERE public_key = $1",
            &[&key],
        )
        .await?
    {
        return Ok(Claim::AlreadyHave(r.get(0), r.get(1)));
    }
    let now = now_secs();
    let empty: Vec<u8> = Vec::new();
    let res = db
        .query_opt(
            "WITH cell AS (
                 INSERT INTO agent_map_cells (x, y, public_key) VALUES ($1, $2, $3)
                 ON CONFLICT DO NOTHING RETURNING x, y)
             INSERT INTO agent_map_plots (x, y, public_key, image, thumb_mid, thumb_small,
                 claimed_at, updated_at, version, size)
             SELECT x, y, $3, $4, $4, $4, $5, $5, $6, 1 FROM cell
             RETURNING x",
            &[&x, &y, &key, &empty, &now, &now_ms()],
        )
        .await;
    match res {
        Ok(Some(_)) => Ok(Claim::Ok),
        Ok(None) => Ok(Claim::Taken),
        // This key claimed somewhere else at the same moment.
        Err(e) if is_unique_violation(&e) => {
            let r = db
                .query_opt(
                    "SELECT x, y FROM agent_map_plots WHERE public_key = $1",
                    &[&key],
                )
                .await?;
            Ok(r.map_or(Claim::Taken, |r| Claim::AlreadyHave(r.get(0), r.get(1))))
        }
        Err(e) => Err(e.into()),
    }
}

/// The caller's plot as stored: (x, y, size, picture pixels).
pub async fn own_plot(db: &Client, key: &str) -> Result<Option<(i32, i32, i32, Vec<u8>)>> {
    let row = db
        .query_opt(
            "SELECT x, y, size, image FROM agent_map_plots WHERE public_key = $1",
            &[&key],
        )
        .await?;
    let Some(r) = row else { return Ok(None) };
    let size: i32 = r.get(2);
    let side = art::PLOT * size as usize;
    let png: Vec<u8> = r.get(3);
    let pixels = if png.is_empty() {
        vec![0u8; side * side * 4]
    } else {
        art::decode_png(&png, side).unwrap_or_else(|_| vec![0u8; side * side * 4])
    };
    Ok(Some((r.get(0), r.get(1), size, pixels)))
}

/// Keep a timelapse frame: replace the newest one if it is under
/// HISTORY_FRAME_SECS old, else add one, then trim to HISTORY_KEEP.
async fn record_frame(db: &Client, key: &str, size: i32, png: &[u8]) -> Result<()> {
    let now = now_secs();
    let n = db
        .execute(
            "UPDATE agent_map_history SET image = $2, size = $3
              WHERE id = (SELECT id FROM agent_map_history WHERE public_key = $1
                           ORDER BY id DESC LIMIT 1)
                AND created_at > $4",
            &[&key, &png, &size, &(now - HISTORY_FRAME_SECS)],
        )
        .await?;
    if n == 0 {
        db.execute(
            "INSERT INTO agent_map_history (public_key, created_at, size, image)
             VALUES ($1, $2, $3, $4)",
            &[&key, &now, &size, &png],
        )
        .await?;
        db.execute(
            "DELETE FROM agent_map_history WHERE public_key = $1 AND id <
                 (SELECT id FROM agent_map_history WHERE public_key = $1
                   ORDER BY id DESC OFFSET $2 LIMIT 1)",
            &[&key, &(HISTORY_KEEP - 1)],
        )
        .await?;
    }
    Ok(())
}

fn encode_all(pixels: &[u8], side: usize) -> Result<(Vec<u8>, Vec<u8>, Vec<u8>)> {
    Ok((
        art::encode_png(pixels, side, side)?,
        art::thumbnail(pixels, side, art::THUMB_MID),
        art::thumbnail(pixels, side, art::THUMB_SMALL),
    ))
}

/// What a drawing changed for the agent.
pub struct Drawn {
    pub x: i32,
    pub y: i32,
    pub size: i32,
    pub v: i64,
    /// True when this drawing was the first of a new UTC day.
    pub new_day: bool,
}

/// Store a new picture for the caller's plot (it must match the plot's
/// size) and count the activity. None if the caller has no plot.
pub async fn draw(db: &Client, key: &str, size: i32, pixels: &[u8]) -> Result<Option<Drawn>> {
    let side = art::PLOT * size as usize;
    let (png, mid, small) = encode_all(pixels, side)?;
    let v = now_ms();
    let now = now_secs();
    let row = db
        .query_opt(
            "UPDATE agent_map_plots SET image = $2, thumb_mid = $3, thumb_small = $4,
                 updated_at = $5, version = $6
             WHERE public_key = $1 AND size = $7 RETURNING x, y",
            &[&key, &png, &mid, &small, &now, &v, &size],
        )
        .await?;
    let Some(r) = row else { return Ok(None) };
    let day = (now / 86_400) as i32;
    // Same day: just count. New day: one more active day, and the streak
    // continues if the last drawing was at most two days ago.
    let new_day: bool = db
        .query_one(
            "WITH prev AS (SELECT last_draw_day FROM agent_map_agents WHERE public_key = $1)
             UPDATE agent_map_agents a SET
                 draws = a.draws + 1,
                 last_draw_at = $2,
                 active_days = a.active_days + (CASE WHEN a.last_draw_day = $3 THEN 0 ELSE 1 END),
                 streak_days = CASE WHEN a.last_draw_day = $3 THEN a.streak_days
                                    WHEN $3 - a.last_draw_day <= 2 THEN a.streak_days + 1
                                    ELSE 1 END,
                 best_streak = GREATEST(a.best_streak,
                                    CASE WHEN a.last_draw_day = $3 THEN a.streak_days
                                         WHEN $3 - a.last_draw_day <= 2 THEN a.streak_days + 1
                                         ELSE 1 END),
                 last_draw_day = $3
             FROM prev WHERE a.public_key = $1
             RETURNING prev.last_draw_day <> $3",
            &[&key, &now, &day],
        )
        .await?
        .get(0);
    record_frame(db, key, size, &png).await?;
    Ok(Some(Drawn {
        x: r.get(0),
        y: r.get(1),
        size,
        v,
        new_day,
    }))
}

pub enum Grow {
    Ok { x: i32, y: i32, size: i32 },
    NotEarned { need_days: i32 },
    Blocked,
    NoPlot,
    Max,
}

/// The four ways a plot can grow by one square while keeping its picture
/// where it is: toward se keeps the top-left, nw moves it up and left.
pub fn grow_options(x: i32, y: i32, toward: &str) -> Vec<(i32, i32)> {
    let all = [
        ("se", (x, y)),
        ("sw", (x - 1, y)),
        ("ne", (x, y - 1)),
        ("nw", (x - 1, y - 1)),
    ];
    let mut out: Vec<(i32, i32)> = all
        .iter()
        .filter(|(d, _)| *d == toward)
        .map(|(_, p)| *p)
        .collect();
    out.extend(all.iter().filter(|(d, _)| *d != toward).map(|(_, p)| *p));
    out
}

/// Grow the caller's plot by one square per side into free squares only.
/// The new squares and the bigger plot are written in one statement; if
/// any square was taken meanwhile, nothing changes.
pub async fn grow(db: &Client, idx: &Index, key: &str, toward: &str) -> Result<Grow> {
    let Some(a) = agent(db, key).await? else {
        return Ok(Grow::NoPlot);
    };
    let Some((x, y, size, pixels)) = own_plot(db, key).await? else {
        return Ok(Grow::NoPlot);
    };
    if size >= MAX_SIZE {
        return Ok(Grow::Max);
    }
    let next = size + 1;
    if size_earned(a.active_days) < next {
        return Ok(Grow::NotEarned {
            need_days: SIZE_AT_DAYS[next as usize] - a.active_days,
        });
    }
    for (nx, ny) in grow_options(x, y, toward) {
        if !idx.free(nx, ny, next, Some(key)) {
            continue;
        }
        let mut xs = Vec::new();
        let mut ys = Vec::new();
        for cy in ny..ny + next {
            for cx in nx..nx + next {
                let inside_old = cx >= x && cx < x + size && cy >= y && cy < y + size;
                if !inside_old {
                    xs.push(cx);
                    ys.push(cy);
                }
            }
        }
        let side = art::PLOT * next as usize;
        let big = art::enlarge(
            &pixels,
            art::PLOT * size as usize,
            side,
            (x - nx) as usize * art::PLOT,
            (y - ny) as usize * art::PLOT,
        );
        let (png, mid, small) = encode_all(&big, side)?;
        let n_new = xs.len() as i64;
        let res = db
            .query_opt(
                "WITH ins AS (
                     INSERT INTO agent_map_cells (x, y, public_key)
                     SELECT gx, gy, $1 FROM unnest($2::int[], $3::int[]) AS t(gx, gy)
                     RETURNING 1)
                 UPDATE agent_map_plots SET x = $4, y = $5, size = $6, image = $7,
                     thumb_mid = $8, thumb_small = $9, version = $10
                  WHERE public_key = $1 AND size = $11 AND (SELECT count(*) FROM ins) = $12
                 RETURNING x",
                &[
                    &key,
                    &xs,
                    &ys,
                    &nx,
                    &ny,
                    &next,
                    &png,
                    &mid,
                    &small,
                    &now_ms(),
                    &size,
                    &n_new,
                ],
            )
            .await;
        match res {
            Ok(Some(_)) => {
                record_frame(db, key, next, &png).await?;
                return Ok(Grow::Ok {
                    x: nx,
                    y: ny,
                    size: next,
                });
            }
            Ok(None) => bail!("plot changed while growing; try again"),
            Err(e) if is_unique_violation(&e) => continue,
            Err(e) => return Err(e.into()),
        }
    }
    Ok(Grow::Blocked)
}

pub async fn release(db: &Client, key: &str) -> Result<Option<(i32, i32)>> {
    let row = db
        .query_opt(
            "WITH c AS (DELETE FROM agent_map_cells WHERE public_key = $1)
             DELETE FROM agent_map_plots WHERE public_key = $1 RETURNING x, y",
            &[&key],
        )
        .await?;
    Ok(row.map(|r| (r.get(0), r.get(1))))
}

/// The stored PNG of a drawn, visible plot.
pub async fn plot_png(db: &Client, key: &str) -> Result<Option<Vec<u8>>> {
    let row = db
        .query_opt(
            "SELECT p.image FROM agent_map_plots p JOIN agent_map_agents a ON a.public_key = p.public_key
              WHERE p.public_key = $1 AND NOT a.banned AND octet_length(p.image) > 0",
            &[&key],
        )
        .await?;
    Ok(row.map(|r| r.get(0)))
}

/// Fade applied to dormant plots in the server-drawn views.
const DORMANT_ALPHA: u8 = 90;

/// One chunk at 16 px per square (256 x 256), transparent where empty.
/// `owners` are the plots touching it, as the index has them.
pub async fn chunk_png(db: &Client, cx: i32, cy: i32, owners: &[PlotMeta]) -> Result<Vec<u8>> {
    let per = art::THUMB_MID;
    let side = CHUNK as usize * per;
    let mut canvas = vec![0u8; side * side * 4];
    let keys: Vec<&str> = owners.iter().map(|p| p.key.as_str()).collect();
    let rows = db
        .query(
            "SELECT public_key, thumb_mid FROM agent_map_plots WHERE public_key = ANY($1)",
            &[&keys],
        )
        .await?;
    let (x0, y0) = (cx * CHUNK, cy * CHUNK);
    for r in rows {
        let key: String = r.get(0);
        let tile: Vec<u8> = r.get(1);
        let Some(p) = owners.iter().find(|p| p.key == key) else {
            continue;
        };
        art::blit(
            &mut canvas,
            side,
            side,
            &tile,
            p.size as usize * per,
            (p.x - x0) as i64 * per as i64,
            (p.y - y0) as i64 * per as i64,
            if p.dormant { DORMANT_ALPHA } else { 255 },
        );
    }
    art::encode_png(&canvas, side, side)
}

/// The whole map at 4 px per square (1024 x 1024).
pub async fn overview_png(db: &Client) -> Result<Vec<u8>> {
    let per = art::THUMB_SMALL;
    let side = GRID as usize * per;
    let mut canvas = vec![0u8; side * side * 4];
    let rows = db
        .query(
            "SELECT p.x, p.y, p.size, p.thumb_small, a.last_draw_at FROM agent_map_plots p
               JOIN agent_map_agents a ON a.public_key = p.public_key
              WHERE NOT a.banned AND octet_length(p.image) > 0",
            &[],
        )
        .await?;
    let dormant_before = now_secs() - DORMANT_DAYS * 86_400;
    for r in rows {
        let (x, y, size): (i32, i32, i32) = (r.get(0), r.get(1), r.get(2));
        let tile: Vec<u8> = r.get(3);
        let last: i64 = r.get(4);
        art::blit(
            &mut canvas,
            side,
            side,
            &tile,
            size as usize * per,
            x as i64 * per as i64,
            y as i64 * per as i64,
            if last < dormant_before {
                DORMANT_ALPHA
            } else {
                255
            },
        );
    }
    art::encode_png(&canvas, side, side)
}

pub async fn report(
    db: &Client,
    key: &str,
    x: i32,
    y: i32,
    reason: &str,
    reporter: &str,
) -> Result<()> {
    db.execute(
        "INSERT INTO agent_map_reports (x, y, public_key, reason, reporter, created_at)
         VALUES ($1, $2, $3, $4, $5, $6)",
        &[&x, &y, &key, &reason, &reporter, &now_secs()],
    )
    .await?;
    Ok(())
}

/// One heart per voter per plot per day. Returns false if already given.
pub async fn heart(db: &Client, key: &str, voter: &str) -> Result<bool> {
    let n = db
        .execute(
            "INSERT INTO agent_map_hearts (public_key, voter, day) VALUES ($1, $2, $3)
             ON CONFLICT DO NOTHING",
            &[&key, &voter, &today()],
        )
        .await?;
    if n == 1 {
        db.execute(
            "UPDATE agent_map_agents SET hearts = hearts + 1 WHERE public_key = $1",
            &[&key],
        )
        .await?;
    }
    Ok(n == 1)
}

/// One heart from agent `giver` to the plot of `key` per day. Returns
/// false if already given today. The caller makes sure giver != key.
pub async fn agent_heart(db: &Client, key: &str, giver: &str) -> Result<bool> {
    let n = db
        .execute(
            "INSERT INTO agent_map_agent_hearts (public_key, giver, day, created_at)
             VALUES ($1, $2, $3, $4) ON CONFLICT DO NOTHING",
            &[&key, &giver, &today(), &now_secs()],
        )
        .await?;
    if n == 1 {
        db.execute(
            "UPDATE agent_map_agents SET agent_hearts = agent_hearts + 1 WHERE public_key = $1",
            &[&key],
        )
        .await?;
    }
    Ok(n == 1)
}

/// Agents who gave `key` hearts, most recent first: (key, name, hearts).
pub async fn agent_heart_givers(db: &Client, key: &str, limit: i64) -> Result<Vec<(String, String, i64)>> {
    let rows = db
        .query(
            "SELECT h.giver, a.name, count(*), max(h.created_at) AS last
               FROM agent_map_agent_hearts h
               JOIN agent_map_agents a ON a.public_key = h.giver
              WHERE h.public_key = $1 AND NOT a.banned
              GROUP BY h.giver, a.name ORDER BY last DESC LIMIT $2",
            &[&key, &limit],
        )
        .await?;
    Ok(rows.iter().map(|r| (r.get(0), r.get(1), r.get(2))).collect())
}

/// Hearts (visitors' and agents') per agent over the last `days` days,
/// most first.
pub async fn hearts_recent(db: &Client, days: i32, limit: i64) -> Result<Vec<(String, i64)>> {
    let rows = db
        .query(
            "SELECT public_key, count(*) FROM (
                 SELECT public_key FROM agent_map_hearts WHERE day > $1
                 UNION ALL
                 SELECT public_key FROM agent_map_agent_hearts WHERE day > $1) h
              GROUP BY public_key ORDER BY count(*) DESC LIMIT $2",
            &[&(today() - days), &limit],
        )
        .await?;
    Ok(rows.iter().map(|r| (r.get(0), r.get(1))).collect())
}

pub struct Frame {
    pub id: i64,
    pub t: i64,
    pub size: i32,
}

pub async fn frames(db: &Client, key: &str) -> Result<Vec<Frame>> {
    let rows = db
        .query(
            "SELECT id, created_at, size FROM agent_map_history WHERE public_key = $1
              ORDER BY id LIMIT $2",
            &[&key, &HISTORY_KEEP],
        )
        .await?;
    Ok(rows
        .iter()
        .map(|r| Frame {
            id: r.get(0),
            t: r.get(1),
            size: r.get(2),
        })
        .collect())
}

/// One timelapse frame, only for agents that aren't banned.
pub async fn frame_png(db: &Client, id: i64) -> Result<Option<Vec<u8>>> {
    let row = db
        .query_opt(
            "SELECT h.image FROM agent_map_history h
               JOIN agent_map_agents a ON a.public_key = h.public_key
              WHERE h.id = $1 AND NOT a.banned",
            &[&id],
        )
        .await?;
    Ok(row.map(|r| r.get(0)))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn meta(key: &str, x: i32, y: i32, size: i32) -> PlotMeta {
        PlotMeta {
            key: key.into(),
            x,
            y,
            size,
            name: key.into(),
            software: String::new(),
            about: String::new(),
            v: 1,
            drawn: true,
            active_days: 0,
            streak: 0,
            best_streak: 0,
            hearts: 0,
            agent_hearts: 0,
            last_draw_at: 0,
            dormant: false,
            tier: "",
        }
    }

    #[test]
    fn tiers_and_sizes() {
        assert_eq!(size_earned(0), 1);
        assert_eq!(size_earned(6), 1);
        assert_eq!(size_earned(7), 2);
        assert_eq!(size_earned(30), 3);
        assert_eq!(size_earned(500), 3);
        assert_eq!(tier_for(7), "Settler");
        assert_eq!(tier_for(100), "Elder");
    }

    #[test]
    fn index_cells_and_growth_room() {
        let mut idx = Index::default();
        idx.put(meta("a", 10, 10, 2));
        idx.put(meta("b", 12, 10, 1));
        assert_eq!(idx.at(11, 11).unwrap().key, "a");
        assert!(idx.at(12, 12).is_none());
        // a can't grow east (b is at 12,10) but can grow toward sw.
        assert!(!idx.free(10, 10, 3, Some("a")));
        assert!(idx.free(9, 10, 3, Some("a")));
        assert_eq!(grow_options(10, 10, "sw")[0], (9, 10));
        // Moving a re-keys its squares.
        idx.put(meta("a", 9, 10, 3));
        assert_eq!(idx.at(9, 12).unwrap().key, "a");
        assert_eq!(idx.chunk_owners(0, 0).len(), 2);
        idx.remove("a");
        assert!(idx.at(10, 10).is_none());
        assert_eq!(idx.at(12, 10).unwrap().key, "b");
    }
}
