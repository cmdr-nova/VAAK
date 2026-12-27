//! Daily maintenance only. No directory walks on inbox or timeline requests.
use crate::worker_bridge::{read, send};
use anyhow::{ensure, Result};
use regex::Regex;
use serde_json::json;
use std::ffi::CString;
use std::fs::TryLockError;
use std::fs::{self, File, OpenOptions};
use std::io::{self, ErrorKind};
use std::os::fd::{AsRawFd, FromRawFd};
use std::os::unix::fs::{MetadataExt, OpenOptionsExt};
use std::path::{Path, PathBuf};

const TTL: i64 = 48 * 3600;
const LIMIT: usize = 5000;

#[derive(Default)]
struct Counts {
    deleted: usize,
    errors: usize,
}

// Claude: only these cache writers participate. The PHP temp root can
// differ from Rust's TMPDIR. Never accept a generic directory or glob.
fn policy(dir: &Path) -> Result<Regex> {
    let pattern = match dir.to_str() {
        Some("/tmp/ap-inbox-keys") => {
            r"^([a-f0-9]{64}\.(pem|neg|owner)|\.vaak-key-refresh-[A-Za-z0-9]{6})$"
        }
        Some("/tmp/ap-inbox-rate") => {
            r"^((relay_)?((?P<ip>[0-9a-fA-F.:]+)|unknown)|fetch_[a-f0-9]{64}|profile_refresh_[0-9]+)\.json$"
        }
        Some("/var/lib/mkultra/ap/bsky-tl-cache") => TIMELINE,
        Some(s)
            if dir.is_absolute()
                && s.ends_with("/vaak-bsky-tl-cache")
                && !dir
                    .components()
                    .any(|c| c == std::path::Component::ParentDir) =>
        {
            TIMELINE
        }
        _ => anyhow::bail!("invalid temporary cache root"),
    };
    Ok(Regex::new(pattern)?)
}
const TIMELINE: &str = r"^bsky_[0-9]+_[0-9a-f]{20}_(head|c_[0-9a-f]{16})_m[01]\.json$";

fn matches_name(names: &Regex, name: &str) -> bool {
    let Some(parts) = names.captures(name) else {
        return false;
    };
    parts
        .name("ip")
        .is_none_or(|ip| ip.as_str().parse::<std::net::IpAddr>().is_ok())
}

fn candidate(
    root: &File,
    uid: u32,
    entry: fs::DirEntry,
    names: &Regex,
    cutoff: i64,
    dry: bool,
) -> io::Result<bool> {
    let name = entry.file_name();
    if !name.to_str().is_some_and(|s| matches_name(names, s)) {
        return Ok(false);
    }
    Ok(matches!(
        locked_remove(root, uid, entry, cutoff, dry, |_, _| Ok(true))?,
        Removal::Deleted
    ))
}

pub(super) enum Removal {
    Deleted,
    Kept,
    Busy,
}

// Claude: sessions and temporary caches share only filesystem safeguards.
// The caller decides eligibility while the actual file is locked.
pub(super) fn locked_remove(
    root: &File,
    uid: u32,
    entry: fs::DirEntry,
    cutoff: i64,
    dry: bool,
    eligible: impl FnOnce(&File, &fs::Metadata) -> io::Result<bool>,
) -> io::Result<Removal> {
    let name = entry.file_name();
    let initial = entry.metadata()?;
    if !initial.is_file() || initial.nlink() != 1 || initial.mtime() > cutoff {
        return Ok(Removal::Kept);
    }
    let leaf = CString::new(name.as_encoded_bytes())?;
    // SAFETY: root and the NUL-terminated leaf live through openat. Never
    // follow a replacement symlink or block if a FIFO replaced the file.
    let fd = unsafe {
        libc::openat(
            root.as_raw_fd(),
            leaf.as_ptr(),
            libc::O_RDONLY | libc::O_NONBLOCK | libc::O_NOFOLLOW | libc::O_CLOEXEC,
        )
    };
    if fd < 0 {
        return Err(io::Error::last_os_error());
    }
    // SAFETY: openat handed us a new owned descriptor.
    let file = unsafe { File::from_raw_fd(fd) };
    match file.try_lock() {
        Ok(()) => (),
        Err(TryLockError::WouldBlock) => return Ok(Removal::Busy),
        Err(TryLockError::Error(e)) => return Err(e),
    }
    let locked = file.metadata()?;

    if !locked.is_file()
        || locked.nlink() != 1
        || locked.uid() != uid
        || initial.dev() != locked.dev()
        || initial.ino() != locked.ino()
        || locked.mtime() > cutoff
        || !eligible(&file, &locked)?
    {
        return Ok(Removal::Kept);
    }
    let current = entry.metadata()?;
    if current.dev() != locked.dev()
        || current.ino() != locked.ino()
        || current.nlink() != 1
        || current.mtime() > cutoff
    {
        return Ok(Removal::Kept);
    }
    if !dry {
        // SAFETY: root stays open, leaf is a single NUL-terminated directory
        // entry. Pin deletion to the validated directory even across renames.
        if unsafe { libc::unlinkat(root.as_raw_fd(), leaf.as_ptr(), 0) } != 0 {
            return Err(io::Error::last_os_error());
        }
    }
    Ok(Removal::Deleted)
}

pub(super) fn open_root(dir: &Path) -> io::Result<(File, u32)> {
    let root = OpenOptions::new()
        .read(true)
        .custom_flags(libc::O_DIRECTORY | libc::O_NOFOLLOW)
        .open(dir)?;
    let meta = root.metadata()?;
    // SAFETY: geteuid takes no arguments and has no preconditions.
    if meta.uid() != unsafe { libc::geteuid() } || meta.mode() & 0o022 != 0 {
        return Err(ErrorKind::PermissionDenied.into());
    }
    Ok((root, meta.uid()))
}

fn sweep(dir: &Path, names: &Regex, cutoff: i64, dry: bool, counts: &mut Counts) -> io::Result<()> {
    let (root, uid) = open_root(dir)?;
    let mut deleted = 0;
    for entry in fs::read_dir(dir)? {
        match entry.and_then(|e| candidate(&root, uid, e, names, cutoff, dry)) {
            Ok(true) => {
                counts.deleted += 1;
                deleted += 1;
                if deleted == LIMIT {
                    break;
                }
            }
            Ok(false) => (),
            Err(e) if e.kind() == ErrorKind::NotFound => (),
            Err(_) => counts.errors += 1,
        }
    }
    Ok(())
}

pub fn run(dirs: &[PathBuf], now: i64, dry: bool) -> Result<()> {
    ensure!(
        now > TTL && now <= chrono::Utc::now().timestamp(),
        "invalid cache time"
    );
    ensure!((1..=4).contains(&dirs.len()), "invalid cache root count");
    let policies = dirs
        .iter()
        .map(|dir| policy(dir))
        .collect::<Result<Vec<_>>>()?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "cache cleanup declined");
    let mut counts = Counts::default();
    for (dir, names) in dirs.iter().zip(policies) {
        if let Err(e) = sweep(dir, &names, now - TTL, dry, &mut counts) {
            if e.kind() != ErrorKind::NotFound {
                counts.errors += 1;
            }
        }
    }
    send(json!({"done":{"deleted":counts.deleted,"errors":counts.errors}}))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_writer_names_in_their_own_roots() {
        let keys = policy(Path::new("/tmp/ap-inbox-keys")).unwrap();
        let rates = policy(Path::new("/tmp/ap-inbox-rate")).unwrap();
        let feed = policy(Path::new("/var/lib/mkultra/ap/bsky-tl-cache")).unwrap();
        let hash = "a".repeat(64);
        for suffix in ["pem", "neg", "owner"] {
            assert!(matches_name(&keys, &format!("{hash}.{suffix}")));
        }
        assert!(matches_name(&rates, &format!("fetch_{hash}.json")));
        for name in [
            "192.0.2.1.json",
            "relay_2001:db8::1.json",
            "::1.json",
            "profile_refresh_9.json",
            "unknown.json",
        ] {
            assert!(matches_name(&rates, name));
        }
        for name in [
            "dead.beef.json",
            "999.1.1.1.json",
            "private.pem",
            "key.owner",
            "sess_test",
            "bsky_8_head.json",
        ] {
            for pattern in [&keys, &rates, &feed] {
                assert!(!matches_name(pattern, name));
            }
        }
        for page in ["head", "c_0123456789abcdef"] {
            assert!(matches_name(
                &feed,
                &format!("bsky_25_0123456789abcdef0123_{page}_m1.json")
            ));
        }
        for path in [
            "/tmp",
            "/tmp/sessions",
            "/tmp/ap-inbox-rate/sub",
            "../vaak-bsky-tl-cache",
            "/tmp/../vaak-bsky-tl-cache",
        ] {
            assert!(policy(Path::new(path)).is_err());
        }
    }

    #[test]
    fn php_refresh_and_rust_sweep_share_the_inode_lock() {
        use std::io::{BufRead, BufReader, Write};
        use std::os::unix::fs::DirBuilderExt;
        use std::process::{Command, Stdio};
        let root = std::env::temp_dir().join(format!(
            "vaak-lock-{}-{}",
            std::process::id(),
            rand::random::<u64>()
        ));
        fs::DirBuilder::new().mode(0o700).create(&root).unwrap();
        let keys = policy(Path::new("/tmp/ap-inbox-keys")).unwrap();
        let cutoff = chrono::Utc::now().timestamp() - TTL;
        let old = std::time::UNIX_EPOCH + std::time::Duration::from_secs(cutoff as u64);
        for suffix in ["pem", "neg", "owner"] {
            let path = root.join(format!("{}.{}", "a".repeat(64), suffix));
            File::create(&path).unwrap().set_modified(old).unwrap();
            let mut php = Command::new("php")
                .current_dir(env!("CARGO_MANIFEST_DIR"))
                .args([
                    "-r",
                    r#"
                    define('AP_INBOX_LIB_ONLY',true);
                    require '../../api/ap-inbox.php';
                    $file=ap_inbox_key_cache_lock($argv[1]);
                    if (!$file) exit(1);
                    echo "locked\n";
                    if (!fgets(STDIN)) exit(2);
                    fclose($file);
                    if (!ap_inbox_key_cache_publish($argv[1],'fresh')) exit(3);
                "#,
                ])
                .arg(&path)
                .stdin(Stdio::piped())
                .stdout(Stdio::piped())
                .spawn()
                .unwrap();
            let mut line = String::new();
            BufReader::new(php.stdout.take().unwrap())
                .read_line(&mut line)
                .unwrap();
            assert_eq!(line, "locked\n");
            let mut counts = Counts::default();
            sweep(&root, &keys, cutoff, false, &mut counts).unwrap();
            assert_eq!((counts.deleted, counts.errors), (0, 0));
            php.stdin.take().unwrap().write_all(b"go\n").unwrap();
            assert!(php.wait().unwrap().success());
            sweep(&root, &keys, cutoff, false, &mut counts).unwrap();
            assert_eq!((counts.deleted, counts.errors), (0, 0));
            assert_eq!(fs::read(&path).unwrap(), b"fresh");
            fs::remove_file(path).unwrap();
        }
        let orphan = root.join(".vaak-key-refresh-Abc123");
        File::create(&orphan).unwrap().set_modified(old).unwrap();
        let mut counts = Counts::default();
        sweep(&root, &keys, cutoff, false, &mut counts).unwrap();
        assert_eq!(counts.deleted, 1);
        fs::remove_dir(root).unwrap();
    }
}
