//! Daily CLI writer. Readers continue to use the last complete runtime catalog
//! or the bundled defaults. Never fetch the directory from a page request.
use anyhow::{ensure, Result};
use regex::bytes::Regex;
use std::{
    collections::HashSet,
    fs::{self, OpenOptions},
    io::{Read, Write},
    os::unix::fs::{DirBuilderExt, OpenOptionsExt},
    path::Path,
    time::Duration,
};

const DIRECTORY: &str = "https://join.wafrn.net/";
const TARGET: &str = "/var/lib/mkultra/ap/wafrn-friend-hosts.txt";
const MAX_BODY: usize = 4 * 1024 * 1024;
const MAX_HOSTS: usize = 2000;

// Same lowercase ASCII label rules as the native admin reader.
pub(crate) fn valid_host(host: &str) -> bool {
    host.len() <= 253
        && host.split('.').all(|label| {
            !label.is_empty()
                && label.len() <= 63
                && !label.starts_with('-')
                && !label.ends_with('-')
                && label
                    .bytes()
                    .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'-')
        })
}

fn catalog(html: &[u8]) -> Result<String> {
    ensure!(html.len() <= MAX_BODY, "Wafrn directory too large");
    let links = Regex::new(r#"(?i-u)https://([a-z0-9.-]{1,253})/about(?:["'<>\s]|$)"#)?;
    let mut hosts = HashSet::new();
    let mut text = String::new();
    for link in links.captures_iter(html) {
        let host = std::str::from_utf8(&link[1])?.to_ascii_lowercase();
        if matches!(
            host.as_str(),
            "app.wafrn.net" | "join.wafrn.net" | "mkultra.monster"
        ) || !valid_host(&host)
            || !hosts.insert(host.clone())
        {
            continue;
        }
        ensure!(
            hosts.len() <= MAX_HOSTS,
            "Wafrn catalog exceeds reader limit"
        );
        text.push_str(&host);
        text.push('\n');
    }
    ensure!(
        !hosts.is_empty(),
        "Wafrn directory returned no valid instances"
    );
    Ok(text)
}

fn client() -> Result<reqwest::Client> {
    Ok(reqwest::Client::builder()
        .user_agent("VAAK-Wafrn-Friend-Refresh/1.0")
        .https_only(true)
        .redirect(reqwest::redirect::Policy::custom(|attempt| {
            let url = attempt.url();
            if attempt.previous().len() < 5
                && url.host_str() == Some("join.wafrn.net")
                && url.scheme() == "https"
                && url.port_or_known_default() == Some(443)
            {
                attempt.follow()
            } else {
                attempt.stop()
            }
        }))
        .connect_timeout(Duration::from_secs(5))
        .timeout(Duration::from_secs(15))
        .build()?)
}

async fn fetch(client: &reqwest::Client, url: &str) -> Result<String> {
    let mut response = client.get(url).send().await?;
    ensure!(
        response.status() == reqwest::StatusCode::OK,
        "Wafrn directory HTTP {}",
        response.status()
    );
    let mut html = Vec::new();
    while let Some(bytes) = response.chunk().await? {
        ensure!(
            bytes.len() <= MAX_BODY - html.len(),
            "Wafrn directory too large"
        );
        html.extend_from_slice(&bytes);
    }
    catalog(&html)
}

fn publish(target: &Path, text: &str) -> Result<()> {
    let dir = target.parent().expect("fixed catalog parent");
    fs::DirBuilder::new()
        .recursive(true)
        .mode(0o750)
        .create(dir)?;
    // Claude: separate timer and scheduler runs must never share a temp file.
    // Only rename fully written, synced catalogs within the same directory.
    let tmp = dir.join(format!(".wafrn-{}.tmp", uuid::Uuid::new_v4()));
    let mut file = OpenOptions::new()
        .write(true)
        .create_new(true)
        .mode(0o644)
        .open(&tmp)?;
    let result = (|| -> std::io::Result<()> {
        file.write_all(text.as_bytes())?;
        file.sync_all()?;
        drop(file);
        fs::rename(&tmp, target)
    })();
    if result.is_err() {
        let _ = fs::remove_file(&tmp);
    }
    Ok(result?)
}

pub async fn run(check_stdin: bool) -> Result<()> {
    if check_stdin {
        let mut body = Vec::new();
        std::io::stdin()
            .take(MAX_BODY as u64 + 1)
            .read_to_end(&mut body)?;
        print!("{}", catalog(&body)?);
        return Ok(());
    }
    let text = fetch(&client()?, DIRECTORY).await?;
    publish(Path::new(TARGET), &text)?;
    println!("wafrn-friends={}", text.lines().count());
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn directory_rules() {
        let html =
            br#"HTTPS://One.Example/ABOUT" https://two.test/about< https://one.example/about'
        https://join.wafrn.net/about https://app.wafrn.net/about https://mkultra.monster/about
        https://bad_.test/about https://a..b/about https://-bad.test/about https://bad-.test/about
        https://bad.test:443/about https://a@bad.test/about http://plain.test/about
        https://wrong.test/about/ https://query.test/about?x https://last.test/about"#;
        assert_eq!(catalog(html).unwrap(), "one.example\ntwo.test\nlast.test\n");
        assert!(catalog(b"empty").is_err());
        assert!(catalog(&vec![0; MAX_BODY + 1]).is_err());
        let many = (0..=MAX_HOSTS)
            .map(|i| format!("https://{i}.test/about "))
            .collect::<String>();
        assert!(catalog(many.as_bytes()).is_err());
    }

    #[test]
    fn bundled_catalog_round_trip() {
        let bundled = include_str!("../../../deploy/wafrn-friend-hosts.txt");
        let html = bundled
            .lines()
            .map(|h| format!("https://{h}/about\n"))
            .collect::<String>();
        assert_eq!(catalog(html.as_bytes()).unwrap(), bundled);
    }

    #[tokio::test]
    async fn local_directory_and_atomic_replace() -> Result<()> {
        use tokio::{
            io::{AsyncReadExt, AsyncWriteExt},
            net::TcpListener,
        };
        let dir = std::env::temp_dir().join(uuid::Uuid::new_v4().to_string());
        let target = dir.join("catalog");
        publish(&target, "cached.test\n")?;
        assert!(client()?.get("http://127.0.0.1/").send().await.is_err());
        let http = reqwest::Client::builder()
            .no_proxy()
            .timeout(Duration::from_secs(3))
            .build()?;
        for (status, body, valid) in [
            ("500 Error", "https://bad.test/about", false),
            ("206 Partial Content", "https://partial.test/about", false),
            ("200 OK", "empty", false),
            ("200 OK", "https://fresh.test/about", true),
        ] {
            let listener = TcpListener::bind("127.0.0.1:0").await?;
            let url = format!("http://{}/", listener.local_addr()?);
            let server = tokio::spawn(async move {
                let (mut socket, _) = listener.accept().await.unwrap();
                let mut request = [0; 1024];
                assert!(socket.read(&mut request).await.unwrap() > 0);
                socket.write_all(format!("HTTP/1.1 {status}\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",body.len()).as_bytes()).await.unwrap();
            });
            let result = fetch(&http, &url)
                .await
                .and_then(|text| publish(&target, &text));
            server.await?;
            assert_eq!(result.is_ok(), valid);
            assert_eq!(
                fs::read_to_string(&target)?,
                if valid {
                    "fresh.test\n"
                } else {
                    "cached.test\n"
                }
            );
        }
        fs::create_dir(dir.join("blocked"))?;
        assert!(publish(&dir.join("blocked"), "unused\n").is_err());
        assert_eq!(fs::read_dir(&dir)?.count(), 2);
        fs::remove_dir_all(dir)?;
        Ok(())
    }
}
