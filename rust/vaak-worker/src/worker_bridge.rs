//! Private CLI pipes and local PDO database identity checks shared by scheduled workers.
use anyhow::{ensure, Context, Result};
use serde_json::Value;
use std::io::{self, Write};
use tokio_postgres::{Client, NoTls};

pub(crate) fn send(message: Value) -> Result<()> {
    let mut out = io::stdout().lock();
    serde_json::to_writer(&mut out, &message)?;
    out.write_all(b"\n")?;
    out.flush()?;
    Ok(())
}

pub(crate) fn read() -> Result<String> {
    let mut line = String::new();
    ensure!(
        io::stdin().read_line(&mut line)? > 0,
        "adapter disconnected"
    );
    Ok(line)
}

pub(crate) fn exchange(message: Value) -> Result<Value> {
    send(message)?;
    Ok(serde_json::from_str(&read()?)?)
}

// Only local peer auth or explicitly configured loopback test databases.
// Do not substitute the shadow worker's database for the PHP queue.
pub(crate) async fn connect(backend: i32, table: i64, relation: &str) -> Result<Client> {
    let dsn = std::env::var("AP_DB_DSN")?;
    let mut cfg = tokio_postgres::Config::new();
    let mut host = "/var/run/postgresql";
    for part in dsn
        .strip_prefix("pgsql:")
        .context("PostgreSQL required")?
        .split(';')
        .filter(|s| !s.is_empty())
    {
        let (key, value) = part.split_once('=').context("invalid PDO option")?;
        match key {
            "dbname" => {
                cfg.dbname(value);
            }
            "port" => {
                cfg.port(value.parse()?);
            }
            "host" => host = value,
            "user" => {
                cfg.user(value);
            }
            _ => anyhow::bail!("unsupported PDO option"),
        }
    }
    ensure!(
        host.starts_with('/') || host == "127.0.0.1" || host == "::1",
        "local database required"
    );
    cfg.host(host)
        .connect_timeout(std::time::Duration::from_secs(2));
    if let Ok(user) = std::env::var("AP_DB_USER") {
        if !user.is_empty() {
            cfg.user(&user);
        }
    }
    if let Ok(pass) = std::env::var("AP_DB_PASSWORD") {
        cfg.password(pass);
    }
    let (db, connection) = cfg
        .connect(NoTls)
        .await
        .context("worker database unavailable")?;
    tokio::spawn(connection);
    db.batch_execute("SET lock_timeout = '2s'; SET statement_timeout = '10s'")
        .await?;
    let matches:bool = db.query_one("SELECT $3::text::regclass::oid::bigint = $2
        AND EXISTS (SELECT 1 FROM pg_stat_activity WHERE pid=$1 AND datname=current_database() AND usename=current_user)",
        &[&backend,&table,&relation]).await?.get(0);
    ensure!(matches, "worker relation does not match PHP");
    Ok(db)
}
