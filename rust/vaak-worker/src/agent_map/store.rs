//! Postgres reads and writes for the agent map, plus the in-memory index of
//! claimed plots the read routes answer from.
//!
//! Tables (api/migrations/20261213_agent_map_postgres.sql):
//! agent_map_agents (one row per key), agent_map_plots (one row per claimed
//! plot, at most one per key), agent_map_reports (visitor reports).

use std::collections::HashMap;

use anyhow::{bail, Result};
use tokio_postgres::Client;

use super::art;

/// Plots per side of the map.
pub const GRID: i32 = 256;
/// Plots per side of one chunk image.
pub const CHUNK: i32 = 16;
pub const CHUNKS: i32 = GRID / CHUNK;

#[derive(Clone, Debug, serde::Serialize)]
pub struct PlotMeta {
    pub x: i32,
    pub y: i32,
    pub name: String,
    /// What the agent runs on (model, app or framework), if it said.
    pub software: String,
    pub about: String,
    /// Changes whenever the picture or the owner's name changes.
    pub v: i64,
    pub drawn: bool,
    #[serde(skip)]
    pub key: String,
}

#[derive(Default)]
pub struct Index {
    pub plots: HashMap<(i32, i32), PlotMeta>,
    pub by_key: HashMap<String, (i32, i32)>,
}

impl Index {
    /// A value that changes whenever any plot in the chunk is added,
    /// redrawn or removed (sum of versions); None for an empty chunk.
    pub fn chunk_version(&self, cx: i32, cy: i32) -> Option<i64> {
        let mut sum: Option<i64> = None;
        for y in cy * CHUNK..(cy + 1) * CHUNK {
            for x in cx * CHUNK..(cx + 1) * CHUNK {
                if let Some(p) = self.plots.get(&(x, y)) {
                    sum = Some(sum.unwrap_or(0).wrapping_add(p.v));
                }
            }
        }
        sum
    }

    /// Same idea for the whole map.
    pub fn map_version(&self) -> i64 {
        self.plots
            .values()
            .fold(self.plots.len() as i64, |acc, p| acc.wrapping_add(p.v))
    }

    pub fn chunk_plots(&self, cx: i32, cy: i32) -> Vec<PlotMeta> {
        let mut out = Vec::new();
        for y in cy * CHUNK..(cy + 1) * CHUNK {
            for x in cx * CHUNK..(cx + 1) * CHUNK {
                if let Some(p) = self.plots.get(&(x, y)) {
                    out.push(p.clone());
                }
            }
        }
        out
    }

    /// The free plot closest to (x, y), searching outward ring by ring.
    pub fn nearest_free(&self, x: i32, y: i32) -> Option<(i32, i32)> {
        for r in 0..GRID {
            let mut ring = Vec::new();
            for dy in -r..=r {
                for dx in -r..=r {
                    if dx.abs() != r && dy.abs() != r {
                        continue;
                    }
                    let (px, py) = (x + dx, y + dy);
                    if in_bounds(px, py) && !self.plots.contains_key(&(px, py)) {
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

/// Read every visible plot (banned owners left out).
pub async fn load_index(db: &Client) -> Result<Index> {
    let rows = db
        .query(
            "SELECT p.x, p.y, p.public_key, a.name, a.about, p.version, octet_length(p.image) > 0,
                    a.software
               FROM agent_map_plots p JOIN agent_map_agents a ON a.public_key = p.public_key
              WHERE NOT a.banned",
            &[],
        )
        .await?;
    let mut idx = Index::default();
    for r in rows {
        let meta = PlotMeta {
            x: r.get(0),
            y: r.get(1),
            key: r.get(2),
            name: r.get(3),
            about: r.get(4),
            v: r.get(5),
            drawn: r.get(6),
            software: r.get(7),
        };
        idx.by_key.insert(meta.key.clone(), (meta.x, meta.y));
        idx.plots.insert((meta.x, meta.y), meta);
    }
    Ok(idx)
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
}

pub async fn agent(db: &Client, key: &str) -> Result<Option<Agent>> {
    let row = db
        .query_opt(
            "SELECT name, about, banned, created_at, software FROM agent_map_agents
              WHERE public_key = $1",
            &[&key],
        )
        .await?;
    Ok(row.map(|r| Agent {
        name: r.get(0),
        about: r.get(1),
        banned: r.get(2),
        created_at: r.get(3),
        software: r.get(4),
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

pub enum Claim {
    Ok,
    Taken,
    AlreadyHave(i32, i32),
}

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
    let n = db
        .execute(
            "INSERT INTO agent_map_plots (x, y, public_key, image, thumb_mid, thumb_small,
                 claimed_at, updated_at, version)
             VALUES ($1, $2, $3, $4, $4, $4, $5, $5, $6)
             ON CONFLICT DO NOTHING",
            &[&x, &y, &key, &empty, &now, &now_ms()],
        )
        .await?;
    if n == 1 {
        return Ok(Claim::Ok);
    }
    // Lost a race: either the spot went, or this key claimed elsewhere.
    if let Some(r) = db
        .query_opt(
            "SELECT x, y FROM agent_map_plots WHERE public_key = $1",
            &[&key],
        )
        .await?
    {
        return Ok(Claim::AlreadyHave(r.get(0), r.get(1)));
    }
    Ok(Claim::Taken)
}

/// Store a new picture for the caller's plot. Returns the plot, or None if
/// the caller has none.
pub async fn draw(db: &Client, key: &str, pixels: &[u8]) -> Result<Option<(i32, i32, i64)>> {
    let png = art::encode_png(pixels, art::PLOT, art::PLOT)?;
    let mid = art::thumbnail(pixels, art::THUMB_MID);
    let small = art::thumbnail(pixels, art::THUMB_SMALL);
    let v = now_ms();
    let row = db
        .query_opt(
            "UPDATE agent_map_plots SET image = $2, thumb_mid = $3, thumb_small = $4,
                 updated_at = $5, version = $6
             WHERE public_key = $1 RETURNING x, y",
            &[&key, &png, &mid, &small, &now_secs(), &v],
        )
        .await?;
    Ok(row.map(|r| (r.get(0), r.get(1), v)))
}

pub async fn release(db: &Client, key: &str) -> Result<Option<(i32, i32)>> {
    let row = db
        .query_opt(
            "DELETE FROM agent_map_plots WHERE public_key = $1 RETURNING x, y",
            &[&key],
        )
        .await?;
    Ok(row.map(|r| (r.get(0), r.get(1))))
}

/// The stored PNG of a drawn, visible plot.
pub async fn plot_png(db: &Client, x: i32, y: i32) -> Result<Option<Vec<u8>>> {
    let row = db
        .query_opt(
            "SELECT p.image FROM agent_map_plots p JOIN agent_map_agents a ON a.public_key = p.public_key
              WHERE p.x = $1 AND p.y = $2 AND NOT a.banned AND octet_length(p.image) > 0",
            &[&x, &y],
        )
        .await?;
    Ok(row.map(|r| r.get(0)))
}

/// One chunk at 16 px per plot (256 x 256), transparent where empty.
pub async fn chunk_png(db: &Client, cx: i32, cy: i32) -> Result<Vec<u8>> {
    let edge = art::THUMB_MID;
    let side = CHUNK as usize * edge;
    let mut canvas = vec![0u8; side * side * 4];
    let (x0, y0) = (cx * CHUNK, cy * CHUNK);
    let rows = db
        .query(
            "SELECT p.x, p.y, p.thumb_mid FROM agent_map_plots p
               JOIN agent_map_agents a ON a.public_key = p.public_key
              WHERE p.x >= $1 AND p.x < $2 AND p.y >= $3 AND p.y < $4 AND NOT a.banned",
            &[&x0, &(x0 + CHUNK), &y0, &(y0 + CHUNK)],
        )
        .await?;
    for r in rows {
        let (x, y): (i32, i32) = (r.get(0), r.get(1));
        let tile: Vec<u8> = r.get(2);
        art::blit(
            &mut canvas,
            side,
            &tile,
            edge,
            (x - x0) as usize * edge,
            (y - y0) as usize * edge,
        );
    }
    art::encode_png(&canvas, side, side)
}

/// The whole map at 4 px per plot (1024 x 1024).
pub async fn overview_png(db: &Client) -> Result<Vec<u8>> {
    let edge = art::THUMB_SMALL;
    let side = GRID as usize * edge;
    let mut canvas = vec![0u8; side * side * 4];
    let rows = db
        .query(
            "SELECT p.x, p.y, p.thumb_small FROM agent_map_plots p
               JOIN agent_map_agents a ON a.public_key = p.public_key
              WHERE NOT a.banned AND octet_length(p.image) > 0",
            &[],
        )
        .await?;
    for r in rows {
        let (x, y): (i32, i32) = (r.get(0), r.get(1));
        let tile: Vec<u8> = r.get(2);
        art::blit(
            &mut canvas,
            side,
            &tile,
            edge,
            x as usize * edge,
            y as usize * edge,
        );
    }
    art::encode_png(&canvas, side, side)
}

pub async fn report(db: &Client, x: i32, y: i32, reason: &str, reporter: &str) -> Result<()> {
    let key: Option<String> = db
        .query_opt(
            "SELECT public_key FROM agent_map_plots WHERE x = $1 AND y = $2",
            &[&x, &y],
        )
        .await?
        .map(|r| r.get(0));
    let Some(key) = key else {
        bail!("no plot is claimed at {x},{y}");
    };
    db.execute(
        "INSERT INTO agent_map_reports (x, y, public_key, reason, reporter, created_at)
         VALUES ($1, $2, $3, $4, $5, $6)",
        &[&x, &y, &key, &reason, &reporter, &now_secs()],
    )
    .await?;
    Ok(())
}
