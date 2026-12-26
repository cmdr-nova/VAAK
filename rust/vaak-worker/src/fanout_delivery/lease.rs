//! Rust and PHP can overlap during heartbeat failover. Read delivery data
//! only from an atomic claim and gate all outcome writes on that same lease.
use super::{iso, now_unix};
use anyhow::Result;
use tokio_postgres::Client;

pub(super) struct Claim {
    id: i64,
    lease: String,
    pub inbox_url: String,
    pub activity_json: String,
    pub key_id: String,
    pub priv_path: String,
    pub attempts: i64,
    pub last_error: Option<String>,
}

pub(super) async fn claim(db: &Client, id: i64, inbox: &str) -> Result<Option<Claim>> {
    let lease = chrono::Utc::now().to_rfc3339_opts(chrono::SecondsFormat::Micros, false);
    let Some(row) = db
        .query_opt(
            "UPDATE ap_fanout_delivery_queue SET status='processing',claimed_at=$1,updated_at=$2
         WHERE id=$3::bigint AND status='pending' AND next_attempt_at <= $2 AND inbox_url=$4
         RETURNING activity_json,key_id,priv_path,attempts::bigint,last_error",
            &[&lease, &iso(now_unix()), &id, &inbox],
        )
        .await?
    else {
        return Ok(None);
    };
    Ok(Some(Claim {
        id,
        lease,
        inbox_url: inbox.to_owned(),
        activity_json: row.try_get(0)?,
        key_id: row.try_get(1)?,
        priv_path: row.try_get(2)?,
        attempts: row.try_get(3)?,
        last_error: row.try_get(4)?,
    }))
}

impl Claim {
    pub(super) async fn finish(
        &self,
        db: &Client,
        status: &str,
        next: Option<String>,
        error: Option<&str>,
    ) -> Result<bool> {
        let changed=db.execute(
            "UPDATE ap_fanout_delivery_queue SET status=$1,
             attempts=attempts+CASE WHEN $1='succeeded' THEN 0 ELSE 1 END,
             next_attempt_at=COALESCE($2,next_attempt_at),claimed_at=NULL,last_error=$3,updated_at=$4
             WHERE id=$5::bigint AND status='processing' AND claimed_at=$6",
            &[&status,&next,&error,&iso(now_unix()),&self.id,&self.lease]).await?;
        Ok(changed == 1)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[tokio::test]
    #[ignore = "requires disposable FANOUT_LEASE_TEST_DATABASE_URL"]
    async fn postgres_claim_and_late_results() -> Result<()> {
        let (db, conn) = tokio_postgres::connect(
            &std::env::var("FANOUT_LEASE_TEST_DATABASE_URL")?,
            tokio_postgres::NoTls,
        )
        .await?;
        tokio::spawn(conn);
        db.batch_execute("CREATE TEMP TABLE ap_fanout_delivery_queue(
            id bigint primary key,inbox_url text,activity_json text,key_id text,priv_path text,
            status text,attempts integer,next_attempt_at text,claimed_at text,last_error text,updated_at text);
            INSERT INTO ap_fanout_delivery_queue VALUES (1,'test','{}','key','path','pending',2,'2999',NULL,NULL,'');").await?;
        assert!(claim(&db, 1, "test").await?.is_none());
        db.batch_execute(
            "UPDATE ap_fanout_delivery_queue SET next_attempt_at='2000',last_error='host-probe'",
        )
        .await?;
        assert!(claim(&db, 1, "other").await?.is_none());
        let old = claim(&db, 1, "test").await?.unwrap();
        assert_eq!(old.last_error.as_deref(), Some("host-probe"));
        assert!(claim(&db, 1, "test").await?.is_none());
        db.batch_execute(
            "UPDATE ap_fanout_delivery_queue SET status='pending',claimed_at=NULL,attempts=3",
        )
        .await?;
        let current = claim(&db, 1, "test").await?.unwrap();
        for status in ["succeeded", "failed", "pending"] {
            assert!(!old.finish(&db, status, None, None).await?);
        }
        assert!(
            current
                .finish(&db, "pending", Some("2001".into()), Some("test error"))
                .await?
        );
        let retry = claim(&db, 1, "test").await?.unwrap();
        assert_eq!(retry.attempts, 4);
        assert_eq!(retry.last_error.as_deref(), Some("test error"));
        assert!(retry.finish(&db, "succeeded", None, None).await?);
        assert!(!retry.finish(&db, "failed", None, None).await?);
        let row=db.query_one("SELECT status,attempts,claimed_at IS NULL AND last_error IS NULL FROM ap_fanout_delivery_queue",&[]).await?;
        assert_eq!(row.get::<_, String>(0), "succeeded");
        assert_eq!(row.get::<_, i32>(1), 4);
        assert!(row.get::<_, bool>(2));
        // Exercise a real worker pass. Only Bluesky-origin rows addressed
        // to non-Bluesky inboxes are due, so no transport should run.
        db.batch_execute(r#"ALTER TABLE ap_fanout_delivery_queue ADD COLUMN priority integer DEFAULT 50;
            UPDATE ap_fanout_delivery_queue SET inbox_url='https://remote.invalid/inbox',
                status='processing',claimed_at=NULL,next_attempt_at='2000',
                activity_json='{"actor":"did:plc:fixture"}';
            INSERT INTO ap_fanout_delivery_queue (id,inbox_url,status,claimed_at,next_attempt_at,attempts)
                VALUES(2,'https://remote.invalid/live','processing','2999','2000',0);"#).await?;
        let state = std::sync::Arc::new(super::super::State {
            db,
            signers: Default::default(),
            circuits: Default::default(),
            hosts: Default::default(),
            log_path: None,
        });
        assert_eq!(super::super::pass(&state).await?, 1);
        let row = state
            .db
            .query_one(
                "SELECT status,attempts,last_error FROM ap_fanout_delivery_queue WHERE id=1",
                &[],
            )
            .await?;
        assert_eq!(row.get::<_, String>(0), "failed");
        assert_eq!(row.get::<_, i32>(1), 6);
        assert_eq!(row.get::<_, String>(2), "Bluesky activity is not delivered");
        assert_eq!(
            state
                .db
                .query_one(
                    "SELECT claimed_at FROM ap_fanout_delivery_queue WHERE id=2",
                    &[]
                )
                .await?
                .get::<_, String>(0),
            "2999"
        );
        Ok(())
    }
}
