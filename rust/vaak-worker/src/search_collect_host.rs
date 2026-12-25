//! Web People, non-resolving remote instance browse only.
//! Claude: keep the ordering and source proofs in sync with the web branch
//! of ap_masto_search_accounts. Discovery never authorizes a rendered row.
use super::{s, trim, AccountCollector, Accounts};
use anyhow::Result;
use serde_json::{json, Value};
use std::collections::HashSet;

// One snapshot. LIMIT each source independently before combining. The event
// ID comes from the same public row used for ordering (no per-hit lookup).
const CANDIDATES: &str = r#"
WITH candidates AS (
 (SELECT 0 AS priority, actor_id, updated_at AS stamp, NULL::bigint AS event_id
    FROM remote_actors WHERE lower(coalesce(host,''))=$1
    ORDER BY updated_at DESC, actor_id LIMIT $3)
 UNION ALL
 (SELECT 1, actor_id, NULL, NULL FROM following
    WHERE owner_actor_id=$2 AND lower(coalesce(host,''))=$1
    ORDER BY actor_id LIMIT $3)
 UNION ALL
 (SELECT 2, actor_id, NULL, NULL FROM followers
    WHERE owner_actor_id=$2 AND lower(coalesce(host,''))=$1
    ORDER BY actor_id LIMIT $3)
 UNION ALL
 (SELECT 3, actor_id, NULL, max(id)::bigint FROM events
    WHERE actor_id IS NOT NULL AND lower(coalesce(host,''))=$1
      AND visibility='public' AND type IN ('Create','Update') AND action_taken='log'
    GROUP BY actor_id ORDER BY max(id) DESC LIMIT $4)
)
SELECT priority, actor_id, event_id FROM candidates
ORDER BY priority, stamp DESC, event_id DESC, actor_id
"#;

impl AccountCollector<'_> {
    pub(super) async fn browse_host(
        &mut self,
        host: &str,
        owner_actor: &str,
        scan: i64,
        offset: usize,
        limit: usize,
    ) -> Result<Accounts> {
        let mut page = Accounts::default();
        let mut visible = 0;
        let mut providers = HashSet::new();
        let mut ids = HashSet::new();
        let rows = self
            .db
            .query(CANDIDATES, &[&host, &owner_actor, &(scan * 2), &(scan * 3)])
            .await?;
        for row in rows {
            if visible >= self.stop || ids.len() >= scan as usize {
                break;
            }
            let raw: Option<String> = row.try_get(1)?;
            let actor = trim(raw.as_deref().unwrap_or_default()).trim_end_matches('/');
            if !actor.starts_with("https://") || !providers.insert(actor.to_owned()) {
                continue;
            }
            let Ok(url) = reqwest::Url::parse(actor) else {
                continue;
            };
            if url.host_str() != Some(host)
                || !url.username().is_empty()
                || url.password().is_some()
            {
                continue;
            }
            // Match PHP's numeric ID dedup before moderation, then count
            // only visible canonical actors for pagination and the sentinel.
            let mut selected = false;
            let account = self
                .projector
                .remote_account_if(actor, self.warm, self.dns, |account| {
                    if !ids.insert(s(account, "id").to_owned())
                        || !self
                            .seen
                            .insert(s(account, "uri").trim_end_matches('/').to_owned())
                        || self.policy.hidden_provider(account, actor)
                    {
                        return false;
                    }
                    visible += 1;
                    selected = visible > offset && visible <= offset + limit;
                    selected
                })
                .await?;
            if !selected {
                continue;
            }
            let proof = match row.try_get::<_, i32>(0)? {
                1 => json!({"table":"following"}),
                2 => json!({"table":"followers"}),
                3 => {
                    json!({"table":"events","id":row.try_get::<_,i64>(2)?.to_string(),"host":host})
                }
                _ => Value::Null,
            };
            page.origins.push(proof);
            page.sources.push(actor.to_owned());
            page.rows.push(account);
        }
        page.more = visible > offset + limit;
        Ok(page)
    }
}
