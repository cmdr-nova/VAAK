use anyhow::{ensure, Result};
use base64::{engine::general_purpose::STANDARD, Engine};
use serde_json::{json, Value};
use std::{
    fs::{self, File, OpenOptions},
    io::{BufRead, BufReader, Write},
    path::Path,
    time::{Duration, Instant},
};

// Match PHP trim() exactly so Unicode whitespace cannot turn an unknown
// operation into a deletion when the PHP effect adapter receives it.
fn php_trim(value: &str) -> &str {
    value.trim_matches([' ', '\t', '\n', '\r', '\0', '\x0b'])
}

fn route(event: &Value) -> Option<&'static str> {
    let commit = &event["commit"];
    let collection = php_trim(commit["collection"].as_str()?);
    let action = match &commit["operation"] {
        Value::Null => &commit["action"],
        operation => operation,
    };
    let action = php_trim(action.as_str().unwrap_or(""));
    if !php_trim(event["did"].as_str()?).starts_with("did:")
        || collection.is_empty()
        || php_trim(commit["rkey"].as_str()?).is_empty()
    {
        return None;
    }
    Some(match (collection, action) {
        ("net.wafrn.feed.ask", _) => "ask",
        ("app.bsky.feed.post", "create") => "post",
        ("app.bsky.feed.post" | "app.bsky.feed.repost", "delete") => "delete",
        ("app.bsky.feed.like", "delete") => "undo_like",
        ("app.bsky.graph.follow", "delete") => "undo_follow",
        ("app.bsky.feed.repost", "create") => "repost",
        _ => "observe",
    })
}

// The timer's PHP launcher holds worker.lock through ingest and gone-sweep.
// Process interrupted segments first, never overwriting a namesake.
pub(super) fn run(dir: &Path, mut effect: impl FnMut(Value) -> Result<String>) -> Result<Value> {
    let processing = dir.join("processing");
    let started = Instant::now();
    let (mut done, mut ignored, mut failed, mut segments) = (0, 0, 0, 0);
    for source in [&processing, &dir.join("incoming")] {
        let mut paths = Vec::new();
        for entry in fs::read_dir(source)? {
            let entry = entry?;
            if entry.file_type()?.is_file()
                && entry.path().extension().is_some_and(|ext| ext == "jsonl")
            {
                paths.push(entry.path());
            }
        }
        paths.sort();
        for path in paths {
            if segments >= 64 || started.elapsed() >= Duration::from_secs(45) {
                break;
            }
            segments += 1;
            let name = path.file_name().unwrap();
            let active = processing.join(name);
            if active != path {
                ensure!(!active.try_exists()?, "processing segment already present");
                fs::rename(&path, &active)?;
            }
            let mut reader = BufReader::new(File::open(&active)?);
            let mut line = Vec::new();
            let mut quarantine: Option<File> = None;
            loop {
                line.clear();
                if reader.read_until(b'\n', &mut line)? == 0 {
                    break;
                }
                if line.iter().all(u8::is_ascii_whitespace) {
                    continue;
                }
                let response = match serde_json::from_slice::<Value>(&line) {
                    Ok(event) => match route(&event) {
                        // Preserve the exact original JSON for PHP, including large numbers and object order.
                        Some(op) => effect(json!({"op":op,"event":STANDARD.encode(&line)}))?,
                        None => {
                            ignored += 1;
                            continue;
                        }
                    },
                    Err(_) => "failed".to_owned(),
                };
                match response.as_str() {
                    "ok" => done += 1,
                    "ignored" => ignored += 1,
                    _ => {
                        if quarantine.is_none() {
                            let failed_dir = dir.join("failed");
                            fs::create_dir_all(&failed_dir)?;
                            quarantine = Some(
                                OpenOptions::new()
                                    .append(true)
                                    .create(true)
                                    .open(failed_dir.join(name))?,
                            );
                        }
                        let out = quarantine.as_mut().unwrap();
                        out.write_all(&line)?;
                        if !line.ends_with(b"\n") {
                            out.write_all(b"\n")?;
                        }
                        failed += 1;
                    }
                }
            }
            if let Some(out) = quarantine {
                out.sync_all()?;
            }
            fs::remove_file(active)?;
        }
    }
    Ok(json!({"processed":done,"ignored":ignored,"failed":failed}))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn jetstream_delete_requires_exact_php_operation() {
        let mut event = json!({"did":"did:plc:test","commit":{
            "collection":"app.bsky.feed.post","rkey":"key","action":"delete"
        }});
        assert_eq!(route(&event), Some("delete"));
        for operation in [json!(false), json!("delete\u{a0}"), json!("")] {
            event["commit"]["operation"] = operation;
            assert_eq!(route(&event), Some("observe"));
        }
        event["commit"]["operation"] = json!(" delete\t");
        assert_eq!(route(&event), Some("delete"));
    }
}
