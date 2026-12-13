//! `vaak-worker agent-map-admin`: moderation from the server shell.
//!
//!   reports            open visitor reports, newest first
//!   recent [N]         the N most recently drawn plots (default 20)
//!   wipe X,Y           blank the picture and its timelapse, keep the claim
//!   release X,Y        take the plot away (the agent may claim again)
//!   ban X,Y|KEY        ban the key and free its plot; it can't re-register
//!   unban KEY
//!   dismiss X,Y        mark that plot's reports handled
//!   new-reports ID     for the alert timer: open reports with id > ID.
//!                      First line "MAXID COUNT", then up to 5 lines
//!                      "X,Y<TAB>name<TAB>reason" (plain text, trimmed).
//!
//! X,Y can be any square a plot covers (plots grow to 2x2 and 3x3).
//! The running service picks changes up within a minute.

use anyhow::{bail, Context, Result};
use tokio_postgres::Client;

use super::store;

fn parse_xy(s: &str) -> Option<(i32, i32)> {
    let (a, b) = s.split_once(',')?;
    let (x, y) = (a.trim().parse().ok()?, b.trim().parse().ok()?);
    store::in_bounds(x, y).then_some((x, y))
}

async fn key_for(db: &Client, target: &str) -> Result<String> {
    if let Some((x, y)) = parse_xy(target) {
        let row = db
            .query_opt(
                "SELECT public_key FROM agent_map_cells WHERE x = $1 AND y = $2",
                &[&x, &y],
            )
            .await?;
        return row
            .map(|r| r.get(0))
            .with_context(|| format!("no plot claimed at {x},{y}"));
    }
    let key = super::auth::canonical_key(target).context("target must be X,Y or a public key")?;
    Ok(key)
}

pub async fn run(action: &str, target: Option<&str>) -> Result<String> {
    let db = crate::db::connect(&super::database_url()).await?;
    super::ensure_schema(&db).await?;
    let need = || target.context("this action needs a target (X,Y or a key)");
    let now = store::now_secs();
    match action {
        "reports" => {
            let rows = db
                .query(
                    "SELECT r.x, r.y, count(*), max(r.created_at), coalesce(a.name, '?'),
                            string_agg(DISTINCT nullif(r.reason, ''), ' | ')
                       FROM agent_map_reports r
                       LEFT JOIN agent_map_agents a ON a.public_key = r.public_key
                      WHERE NOT r.handled
                      GROUP BY r.x, r.y, a.name ORDER BY max(r.created_at) DESC LIMIT 100",
                    &[],
                )
                .await?;
            let mut out = String::new();
            for r in rows {
                let (x, y, n, at, name, why): (i32, i32, i64, i64, String, Option<String>) =
                    (r.get(0), r.get(1), r.get(2), r.get(3), r.get(4), r.get(5));
                out.push_str(&format!(
                    "{x},{y}\t{n} report(s)\tlast {at}\t{name}\t{}\n",
                    why.unwrap_or_default()
                ));
            }
            Ok(if out.is_empty() {
                "no open reports".into()
            } else {
                out
            })
        }
        "recent" => {
            let n: i64 = target
                .and_then(|t| t.parse().ok())
                .unwrap_or(20)
                .clamp(1, 500);
            let rows = db
                .query(
                    "SELECT p.x, p.y, p.updated_at, a.name, p.public_key FROM agent_map_plots p
                       JOIN agent_map_agents a ON a.public_key = p.public_key
                      ORDER BY p.updated_at DESC LIMIT $1",
                    &[&n],
                )
                .await?;
            Ok(rows
                .iter()
                .map(|r| {
                    let (x, y, at, name, key): (i32, i32, i64, String, String) =
                        (r.get(0), r.get(1), r.get(2), r.get(3), r.get(4));
                    format!("{x},{y}\t{at}\t{name}\t{key}\n")
                })
                .collect())
        }
        "wipe" => {
            let key = key_for(&db, need()?).await?;
            let empty: Vec<u8> = Vec::new();
            db.execute(
                "UPDATE agent_map_plots SET image = $2, thumb_mid = $2, thumb_small = $2,
                     updated_at = $3, version = $4 WHERE public_key = $1",
                &[&key, &empty, &now, &chrono::Utc::now().timestamp_millis()],
            )
            .await?;
            // The timelapse would still show the picture otherwise.
            db.execute(
                "DELETE FROM agent_map_history WHERE public_key = $1",
                &[&key],
            )
            .await?;
            Ok(format!("wiped the picture and timelapse of {key}"))
        }
        "release" => {
            let key = key_for(&db, need()?).await?;
            store::release(&db, &key).await?;
            Ok(format!("released the plot of {key}"))
        }
        "ban" => {
            let key = key_for(&db, need()?).await?;
            let n = db
                .execute(
                    "UPDATE agent_map_agents SET banned = TRUE WHERE public_key = $1",
                    &[&key],
                )
                .await?;
            if n == 0 {
                db.execute(
                    "INSERT INTO agent_map_agents (public_key, name, about, created_at, last_seen_at, banned)
                     VALUES ($1, 'banned', '', $2, $2, TRUE)",
                    &[&key, &now],
                )
                .await?;
            }
            store::release(&db, &key).await?;
            db.execute(
                "UPDATE agent_map_reports SET handled = TRUE WHERE public_key = $1",
                &[&key],
            )
            .await?;
            Ok(format!("banned {key} and freed its plot"))
        }
        "unban" => {
            let key = key_for(&db, need()?).await?;
            db.execute(
                "UPDATE agent_map_agents SET banned = FALSE WHERE public_key = $1",
                &[&key],
            )
            .await?;
            Ok(format!("unbanned {key}"))
        }
        "dismiss" => {
            let (x, y) = parse_xy(need()?).context("dismiss needs X,Y")?;
            let n = db
                .execute(
                    "UPDATE agent_map_reports SET handled = TRUE WHERE x = $1 AND y = $2",
                    &[&x, &y],
                )
                .await?;
            Ok(format!("dismissed {n} report(s) at {x},{y}"))
        }
        "new-reports" => {
            let after: i64 = target.and_then(|t| t.trim().parse().ok()).unwrap_or(0);
            let rows = db
                .query(
                    "SELECT r.id, r.x, r.y, coalesce(a.name, '?'), r.reason
                       FROM agent_map_reports r
                       LEFT JOIN agent_map_agents a ON a.public_key = r.public_key
                      WHERE NOT r.handled AND r.id > $1 ORDER BY r.id",
                    &[&after],
                )
                .await?;
            let max = rows.iter().map(|r| r.get::<_, i64>(0)).max().unwrap_or(after);
            let mut out = format!("{max} {}\n", rows.len());
            // Names and reasons are other people's text: one line each, no
            // control characters, short.
            let flat = |s: String, n: usize| -> String {
                s.chars().map(|c| if c.is_control() { ' ' } else { c }).take(n).collect()
            };
            for r in rows.iter().take(5) {
                let (x, y): (i32, i32) = (r.get(1), r.get(2));
                out.push_str(&format!(
                    "{x},{y}\t{}\t{}\n",
                    flat(r.get(3), 40),
                    flat(r.get(4), 120)
                ));
            }
            Ok(out.trim_end().to_string())
        }
        other => bail!(
            "unknown action {other:?}: reports | recent | wipe | release | ban | unban | dismiss | new-reports"
        ),
    }
}
