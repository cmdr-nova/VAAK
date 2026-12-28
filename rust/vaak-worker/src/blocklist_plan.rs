//! Scheduled comparison only. PHP owns normalization, safety holds, reasons,
//! the per-run write cap and all moderation effects.
use crate::worker_bridge::{connect, exchange, read, send};
use anyhow::{ensure, Result};
use serde_json::json;

pub async fn run(backend: i32, table: i64, blocks: i64, subscription: i64) -> Result<()> {
    ensure!(subscription > 0, "invalid subscription");
    let mut db = connect(backend, table, "blocklist_subscription_entries").await?;
    let tx = db.build_transaction().read_only(true).start().await?;
    tx.batch_execute("LOCK TABLE blocklist_subscription_entries, ap_blocks IN ACCESS SHARE MODE")
        .await?;
    let same: bool = tx
        .query_one(
            "SELECT 'blocklist_subscription_entries'::regclass::oid::bigint=$1
        AND 'ap_blocks'::regclass::oid::bigint=$2",
            &[&table, &blocks],
        )
        .await?
        .try_get(0)?;
    ensure!(same, "moderation sources changed");
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let wanted: Vec<(String, String)> = serde_json::from_value(exchange(json!({"op":"desired"}))?)?;
    ensure!(wanted.len() <= 20_000, "oversized list");
    let mut domains = Vec::with_capacity(wanted.len());
    for (domain, kind) in &wanted {
        ensure!(
            domain.len() <= 253 && matches!(kind.as_str(), "block" | "mute"),
            "invalid list entry"
        );
        domains.push(domain.as_str());
    }
    // A single snapshot. Keep source order for the first 300 successful
    // additions. A missing ap_blocks row for an owned domain is a manual lift.
    let rows = tx
        .query(
            "WITH ours AS (
            SELECT domain,kind FROM blocklist_subscription_entries WHERE subscription_id=$1
        )
        SELECT w.ord, o.domain, o.kind, b.kind,
            EXISTS (SELECT 1 FROM blocklist_subscription_entries e WHERE e.domain=b.value)
        FROM unnest($2::text[]) WITH ORDINALITY w(domain,ord)
        FULL JOIN ours o ON o.domain=w.domain
        LEFT JOIN ap_blocks b ON b.scope='domain' AND b.value=w.domain
        ORDER BY w.ord NULLS LAST, o.domain",
            &[&subscription, &domains],
        )
        .await?;
    tx.commit().await?;
    let mut actions = Vec::with_capacity(wanted.len());
    let mut drops: Vec<String> = Vec::new();
    for row in rows {
        let Some(ord) = row.try_get::<_, Option<i64>>(0)? else {
            drops.push(row.try_get(1)?);
            continue;
        };
        ensure!(
            ord as usize == actions.len() + 1 && ord as usize <= wanted.len(),
            "invalid list order"
        );
        let ours: Option<&str> = row.try_get(2)?;
        let current: Option<&str> = row.try_get(3)?;
        let listed: bool = row.try_get(4)?;
        let kind = wanted[actions.len()].1.as_str();
        actions.push(match (ours, current) {
            (Some(old), Some(_)) if old != kind => "change",
            (None, None) => "add",
            (None, Some(existing)) if listed => match existing {
                "block" => "block",
                "mute" => "mute",
                "suspend" => "suspend",
                _ => anyhow::bail!("unexpected shared block kind"),
            },
            _ => "keep",
        });
    }
    ensure!(actions.len() == wanted.len(), "incomplete comparison");
    send(json!({"done":{"actions":actions,"drop":drops}}))
}
