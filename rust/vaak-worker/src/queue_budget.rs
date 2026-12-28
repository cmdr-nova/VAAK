//! Mirror ap_worker_backpressure_limit before stale recovery and scheduling.
//! Count delayed pending jobs too. No tier above 5,000 needs an exact depth.
use anyhow::Result;
use tokio_postgres::Client;

pub enum Queue {
    Actions,
    Publications,
    Actors,
    Crossposts,
}

fn scale(requested: usize, pending: i64) -> (usize, bool) {
    let quarters = match pending {
        5000.. => 1,
        1000.. => 2,
        250.. => 3,
        _ => 4,
    };
    ((requested * quarters / 4).max(1), quarters < 4)
}

impl Queue {
    pub async fn budget(
        &self,
        db: &Client,
        requested: usize,
        enabled: bool,
    ) -> Result<(usize, bool)> {
        let (table, ceiling) = match self {
            Self::Actions => ("ap_action_queue", 50),
            Self::Publications => ("ap_publish_delivery_queue", 50),
            Self::Crossposts => ("bsky_crosspost_retries", 20),
            Self::Actors => ("bsky_actor_refresh_queue", 15),
        };
        let requested = requested.clamp(1, ceiling);
        // An older launcher has already scaled its limit.
        if !enabled {
            return Ok((requested, false));
        }
        let sql = format!("SELECT count(*) FROM (SELECT 1 FROM {table} WHERE status='pending' LIMIT 5000) backlog");
        let pending = db.query_one(&sql, &[]).await?.try_get(0)?;
        Ok(scale(requested, pending))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn thresholds_round_down_without_starving_small_drains() {
        for (pending, expected, actors) in [
            (0, 50, 15),
            (249, 50, 15),
            (250, 37, 11),
            (999, 37, 11),
            (1000, 25, 7),
            (4999, 25, 7),
            (5000, 12, 3),
            (6000, 12, 3),
        ] {
            assert_eq!(scale(50, pending), (expected, pending >= 250));
            assert_eq!(scale(15, pending).0, actors);
            assert_eq!(scale(1, pending), (1, pending >= 250));
        }
    }
}
