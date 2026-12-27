//! Daily CLI only. No session identifiers or contents cross the worker pipe.
use crate::tmp_prune::{locked_remove, open_root, Removal};
use crate::worker_bridge::{read, send};
use anyhow::{ensure, Result};
use regex::bytes::Regex;
use serde_json::{json, Value};
use std::fs;
use std::io::{self, ErrorKind, Read};
use std::path::Path;

const ROOT: &str = "/var/lib/mkultra/ap/sessions";
const GUEST: i64 = 2 * 86400;
const TTL: i64 = 90 * 86400;
const MAX_READ: u64 = 65536;

// Claude: prove a file is guest-only. A missing login marker in a prefix
// cannot establish that. Do not deserialize objects or log session bytes.
fn guest(mut raw: &[u8], field: &Regex) -> bool {
    while !raw.is_empty() {
        let Some(m) = field.captures(raw) else {
            return false;
        };
        if let Some(size) = m.get(1) {
            if size.as_bytes() != m[2].len().to_string().as_bytes() {
                return false;
            }
        }
        raw = &raw[m[0].len()..];
    }
    true
}

fn sweep(dir: &Path, now: i64, dry: bool) -> Result<Value> {
    let (root, uid) = match open_root(dir) {
        Ok(root) => root,
        Err(e) if e.kind() == ErrorKind::NotFound => {
            return Ok(json!({"deleted":0,"kept":0,"busy":0,"errors":0}))
        }
        Err(e) => return Err(e.into()),
    };
    let field = Regex::new(
        r#"(?-u)^(?:_vaak_(?:cookie_touched|last_seen)\|i:[0-9]+;|(?:_vaak_csrf|draft|vaak_flash_ok|vaak_flash_err)\|s:([0-9]{1,5}):"([^"]*)";)"#,
    )?;
    let names = Regex::new(r"^sess_[A-Za-z0-9,_-]+$")?;
    let (mut deleted, mut kept, mut busy, mut errors) = (0u64, 0u64, 0u64, 0u64);
    let mut raw = Vec::new();
    for entry in fs::read_dir(dir)? {
        let entry = entry?;
        if !names.is_match(entry.file_name().as_encoded_bytes()) {
            continue;
        }
        // Whole-second mtime comparison is strict at both boundaries.
        let result = locked_remove(&root, uid, entry, now - GUEST - 1, dry, |file, meta| {
            use std::os::unix::fs::MetadataExt;
            if meta.mtime() < now - TTL {
                return Ok(true);
            }
            if meta.len() > MAX_READ {
                return Ok(false);
            }
            raw.clear();
            file.take(MAX_READ + 1).read_to_end(&mut raw)?;
            Ok(raw.len() as u64 == meta.len() && guest(&raw, &field))
        });
        match result {
            Ok(Removal::Deleted) => deleted += 1,
            Ok(Removal::Kept) => kept += 1,
            Ok(Removal::Busy) => busy += 1,
            Err(e) if e.kind() == io::ErrorKind::NotFound => (),
            Err(_) => errors += 1,
        }
    }
    Ok(json!({"deleted":deleted,"kept":kept,"busy":busy,"errors":errors}))
}

pub fn run(now: i64, dry: bool) -> Result<()> {
    ensure!(
        now > TTL && now <= chrono::Utc::now().timestamp(),
        "invalid session time"
    );
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "session cleanup declined");
    send(json!({"done":sweep(Path::new(ROOT),now,dry)?}))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::fs::File;
    use std::os::unix::fs::{symlink, DirBuilderExt, PermissionsExt};
    use std::process::Command;
    use std::time::{Duration, UNIX_EPOCH};

    #[test]
    fn matches_php_session_fixture_and_skips_busy_files() -> Result<()> {
        let cases = Command::new("php")
            .current_dir(env!("CARGO_MANIFEST_DIR"))
            .args(["../../api/bin/session-prune-smoke.php", "--cases"])
            .output()?;
        assert!(cases.status.success());
        let cases: std::collections::BTreeMap<String, (String, i64, bool)> =
            serde_json::from_slice(&cases.stdout)?;
        let root = std::env::temp_dir().join(format!("vaak-session-{}", rand::random::<u64>()));
        fs::DirBuilder::new().mode(0o700).create(&root)?;
        let now = 1_800_000_000;
        let path = |name: &str| root.join(format!("sess_{name}"));
        for (name, (body, age, _)) in &cases {
            fs::write(path(name), body)?;
            File::open(path(name))?
                .set_modified(UNIX_EPOCH + Duration::from_secs((now - age) as u64))?;
        }
        let unrelated = root.join("other");
        File::create(&unrelated)?.set_modified(UNIX_EPOCH + Duration::from_secs(1))?;
        symlink(&unrelated, path("link"))?;
        fs::hard_link(&unrelated, path("alias"))?;
        let dry = sweep(&root, now, true)?;
        assert_eq!(
            dry,
            json!({"deleted":6,"busy":0,"kept":cases.len()+2-6,"errors":0})
        );
        let held = File::open(path("guest_old"))?;
        held.try_lock()?;
        let first = sweep(&root, now, false)?;
        assert_eq!(first["busy"], 1);
        assert_eq!(first["deleted"], 5);
        drop(held);
        assert_eq!(sweep(&root, now, false)?["deleted"], 1);
        for (name, (_, _, keep)) in cases {
            assert_eq!(path(&name).exists(), keep, "{name}");
            if keep {
                fs::remove_file(path(&name))?;
            }
        }
        fs::set_permissions(&root, fs::Permissions::from_mode(0o777))?;
        assert!(sweep(&root, now, false).is_err());
        fs::set_permissions(&root, fs::Permissions::from_mode(0o700))?;
        for file in [path("link"), path("alias"), unrelated] {
            fs::remove_file(file)?;
        }
        fs::remove_dir(root)?;
        Ok(())
    }
}
