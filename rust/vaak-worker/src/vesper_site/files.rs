//! The one folder Vesper's MCP tools can touch, and nothing outside it.
//!
//! Every path an agent sends goes through `clean_path` (or `clean_dir`):
//! relative, plain characters only, no `..`, no hidden names except a
//! top-level `.well-known`, an allowed file type, and never through a
//! symlink. Writes land in a temp file beside the tree and are renamed in,
//! so Caddy never serves half a file. The version a write, move or delete
//! replaces is kept in `history/` (outside the web root) so she can undo.

use std::fs;
use std::io::Write;
use std::path::{Path, PathBuf};
use std::time::{SystemTime, UNIX_EPOCH};

use sha2::{Digest, Sha256};

pub const MAX_PATH: usize = 200;
const MAX_PART: usize = 80;
const MAX_DEPTH: usize = 8;

/// File types the site may hold: static pages, styles, scripts, data,
/// pictures, fonts, sound, video and 3D models. No server-side code.
pub const ALLOWED_EXT: &[&str] = &[
    "html",
    "htm",
    "css",
    "js",
    "mjs",
    "json",
    "txt",
    "md",
    "xml",
    "rss",
    "atom",
    "svg",
    "csv",
    "webmanifest",
    "map",
    "png",
    "jpg",
    "jpeg",
    "gif",
    "webp",
    "avif",
    "ico",
    "bmp",
    "woff",
    "woff2",
    "ttf",
    "otf",
    "mp3",
    "ogg",
    "oga",
    "wav",
    "flac",
    "m4a",
    "opus",
    "mp4",
    "webm",
    "ogv",
    "vtt",
    "glb",
    "gltf",
    "bin",
    "pdf",
];

const TEXT_EXT: &[&str] = &[
    "html",
    "htm",
    "css",
    "js",
    "mjs",
    "json",
    "txt",
    "md",
    "xml",
    "rss",
    "atom",
    "svg",
    "csv",
    "webmanifest",
    "map",
    "vtt",
    "gltf",
];

#[derive(Clone, Debug)]
pub struct Limits {
    pub max_file: u64,
    pub max_total: u64,
    pub max_files: usize,
    pub history_keep: usize,
    pub history_total: u64,
}

impl Default for Limits {
    fn default() -> Self {
        Limits {
            max_file: 8 * 1024 * 1024,
            max_total: 250 * 1024 * 1024,
            max_files: 3000,
            history_keep: 10,
            history_total: 250 * 1024 * 1024,
        }
    }
}

pub struct Site {
    pub site: PathBuf,
    history: PathBuf,
    tmp: PathBuf,
    pub limits: Limits,
}

#[derive(Debug, serde::Serialize)]
pub struct Entry {
    pub path: String,
    pub bytes: u64,
    pub modified: String,
}

#[derive(Debug, serde::Serialize)]
pub struct Version {
    pub version: String,
    pub bytes: u64,
    pub saved: String,
}

pub struct Usage {
    pub files: usize,
    pub bytes: u64,
}

type R<T> = Result<T, String>;

fn ext_of(name: &str) -> Option<String> {
    let (stem, ext) = name.rsplit_once('.')?;
    if stem.is_empty() {
        return None;
    }
    Some(ext.to_ascii_lowercase())
}

pub fn is_text(path: &str) -> bool {
    let name = path.rsplit('/').next().unwrap_or(path);
    match ext_of(name) {
        Some(e) => TEXT_EXT.contains(&e.as_str()),
        // Extensionless files only live under .well-known (DID, webfinger-ish).
        None => true,
    }
}

fn check_parts(input: &str) -> R<Vec<String>> {
    let s = input.trim().trim_start_matches('/');
    if s.len() > MAX_PATH {
        return Err(format!("path is longer than {MAX_PATH} characters"));
    }
    if s.chars().any(|c| c == '\\' || c.is_control()) {
        return Err("path may not hold backslashes or control characters".into());
    }
    let s = s.trim_end_matches('/');
    if s.is_empty() {
        return Ok(Vec::new());
    }
    let parts: Vec<String> = s.split('/').map(str::to_string).collect();
    if parts.len() > MAX_DEPTH {
        return Err(format!("path is deeper than {MAX_DEPTH} folders"));
    }
    for (i, p) in parts.iter().enumerate() {
        if p.is_empty() || p == "." || p == ".." {
            return Err("path may not hold empty parts, '.' or '..'".into());
        }
        if p.len() > MAX_PART {
            return Err(format!(
                "each part of a path is at most {MAX_PART} characters"
            ));
        }
        if !p
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | '-'))
        {
            return Err(format!("'{p}': use only letters, digits, '.', '_' and '-'"));
        }
        if p.starts_with('.') && !(i == 0 && p == ".well-known") {
            return Err("hidden names (starting with '.') are not served; only a top-level .well-known folder is allowed".into());
        }
    }
    Ok(parts)
}

/// A file path inside the site, as "a/b/c.html".
pub fn clean_path(input: &str) -> R<String> {
    let parts = check_parts(input)?;
    let Some(name) = parts.last() else {
        return Err("give a file path such as index.html".into());
    };
    let well_known = parts[0] == ".well-known";
    match ext_of(name) {
        Some(e) if ALLOWED_EXT.contains(&e.as_str()) => {}
        None if well_known && parts.len() > 1 => {}
        Some(e) => {
            return Err(format!(
                "'.{e}' files are not allowed; the site is static (allowed: {})",
                ALLOWED_EXT.join(", ")
            ))
        }
        None => return Err(
            "give the file a type, such as page.html (only .well-known files may go without one)"
                .into(),
        ),
    }
    Ok(parts.join("/"))
}

/// A folder inside the site ("" is the top).
pub fn clean_dir(input: &str) -> R<String> {
    Ok(check_parts(input)?.join("/"))
}

static SEQ: std::sync::atomic::AtomicU64 = std::sync::atomic::AtomicU64::new(0);

fn seq() -> u64 {
    SEQ.fetch_add(1, std::sync::atomic::Ordering::Relaxed)
}

fn now_ms() -> u128 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_millis())
        .unwrap_or(0)
}

fn fmt_time(t: SystemTime) -> String {
    let dt: chrono::DateTime<chrono::Utc> = t.into();
    dt.to_rfc3339_opts(chrono::SecondsFormat::Secs, true)
}

fn io(e: std::io::Error) -> String {
    format!("file error: {}", e.kind())
}

impl Site {
    pub fn new(root: PathBuf, limits: Limits) -> Self {
        Site {
            site: root.join("site"),
            history: root.join("history"),
            tmp: root.join("tmp"),
            limits,
        }
    }

    /// The site is world-readable (Caddy serves it); kept versions and temp
    /// files are for this user only.
    pub fn ensure_dirs(&self) -> std::io::Result<()> {
        for (d, mode) in [
            (&self.site, 0o755),
            (&self.history, 0o700),
            (&self.tmp, 0o700),
        ] {
            fs::create_dir_all(d)?;
            #[cfg(unix)]
            {
                use std::os::unix::fs::PermissionsExt;
                fs::set_permissions(d, fs::Permissions::from_mode(mode))?;
            }
            #[cfg(not(unix))]
            let _ = mode;
        }
        Ok(())
    }

    /// Refuses a path if any part of it, inside the site, is a symlink.
    fn no_links(&self, rel: &str) -> R<()> {
        let mut p = self.site.clone();
        if let Ok(m) = fs::symlink_metadata(&p) {
            if m.file_type().is_symlink() {
                return Err("site folder is a link; refusing".into());
            }
        }
        for part in rel.split('/').filter(|s| !s.is_empty()) {
            p.push(part);
            match fs::symlink_metadata(&p) {
                Ok(m) if m.file_type().is_symlink() => {
                    return Err("path goes through a link; refusing".into())
                }
                Ok(_) => {}
                Err(_) => break,
            }
        }
        Ok(())
    }

    fn abs(&self, rel: &str) -> R<PathBuf> {
        self.no_links(rel)?;
        Ok(self.site.join(rel))
    }

    fn walk(&self, dir: &Path, prefix: &str, out: &mut Vec<Entry>) {
        let Ok(rd) = fs::read_dir(dir) else { return };
        for e in rd.flatten() {
            let Ok(ft) = e.file_type() else { continue };
            let name = e.file_name().to_string_lossy().to_string();
            let rel = if prefix.is_empty() {
                name.clone()
            } else {
                format!("{prefix}/{name}")
            };
            if ft.is_dir() {
                self.walk(&e.path(), &rel, out);
            } else if ft.is_file() {
                let meta = e.metadata().ok();
                out.push(Entry {
                    path: rel,
                    bytes: meta.as_ref().map(|m| m.len()).unwrap_or(0),
                    modified: meta
                        .and_then(|m| m.modified().ok())
                        .map(fmt_time)
                        .unwrap_or_default(),
                });
            }
        }
    }

    pub fn list(&self, dir: &str) -> R<Vec<Entry>> {
        let dir = clean_dir(dir)?;
        let abs = self.abs(&dir)?;
        let mut out = Vec::new();
        if abs.is_dir() {
            self.walk(&abs, &dir, &mut out);
        } else if !dir.is_empty() {
            return Err(format!("no folder '{dir}'"));
        }
        out.sort_by(|a, b| a.path.cmp(&b.path));
        Ok(out)
    }

    pub fn usage(&self) -> Usage {
        let mut all = Vec::new();
        self.walk(&self.site, "", &mut all);
        Usage {
            files: all.len(),
            bytes: all.iter().map(|e| e.bytes).sum(),
        }
    }

    pub fn history_bytes(&self) -> u64 {
        self.versions_all().iter().map(|(_, _, b)| *b).sum()
    }

    pub fn read(&self, path: &str) -> R<(String, Vec<u8>)> {
        let rel = clean_path(path)?;
        let abs = self.abs(&rel)?;
        let meta = fs::metadata(&abs).map_err(|_| format!("no file '{rel}'"))?;
        if !meta.is_file() {
            return Err(format!("'{rel}' is a folder"));
        }
        Ok((rel, fs::read(&abs).map_err(io)?))
    }

    fn history_dir(&self, rel: &str) -> PathBuf {
        let h = hex::encode(Sha256::digest(rel.as_bytes()));
        self.history.join(&h[..32])
    }

    /// Keeps a copy of the file now at `rel`, if there is one.
    fn save_version(&self, rel: &str) -> R<()> {
        let abs = self.site.join(rel);
        if !abs.is_file() {
            return Ok(());
        }
        let dir = self.history_dir(rel);
        fs::create_dir_all(&dir).map_err(io)?;
        fs::write(dir.join("path.txt"), rel).map_err(io)?;
        let mut name = now_ms().to_string();
        while dir.join(&name).exists() {
            name.push('x');
        }
        fs::copy(&abs, dir.join(&name)).map_err(io)?;
        let just_saved = dir.join(&name);
        // Newest N per file.
        let mut vs = self.versions_in(&dir);
        vs.sort_by(|a, b| b.0.cmp(&a.0));
        for (v, _, _) in vs.into_iter().skip(self.limits.history_keep) {
            let _ = fs::remove_file(dir.join(v));
        }
        self.prune_history(&just_saved);
        Ok(())
    }

    fn versions_in(&self, dir: &Path) -> Vec<(String, SystemTime, u64)> {
        let Ok(rd) = fs::read_dir(dir) else {
            return Vec::new();
        };
        rd.flatten()
            .filter_map(|e| {
                let n = e.file_name().to_string_lossy().to_string();
                if n == "path.txt" {
                    return None;
                }
                let m = e.metadata().ok()?;
                Some((n, m.modified().unwrap_or(UNIX_EPOCH), m.len()))
            })
            .collect()
    }

    fn versions_all(&self) -> Vec<(PathBuf, String, u64)> {
        let mut all = Vec::new();
        let Ok(rd) = fs::read_dir(&self.history) else {
            return all;
        };
        for d in rd.flatten() {
            let dir = d.path();
            for (v, _, b) in self.versions_in(&dir) {
                all.push((dir.clone(), v, b));
            }
        }
        all
    }

    /// Drops the oldest kept versions, site-wide, past the history cap,
    /// never the one just saved (so the latest change is always undoable).
    fn prune_history(&self, keep: &Path) {
        let mut all = self.versions_all();
        let mut total: u64 = all.iter().map(|(_, _, b)| *b).sum();
        if total <= self.limits.history_total {
            return;
        }
        // Version names are millisecond stamps, so this is oldest first.
        all.sort_by(|a, b| a.1.len().cmp(&b.1.len()).then(a.1.cmp(&b.1)));
        for (dir, v, b) in all {
            if total <= self.limits.history_total {
                break;
            }
            if dir.join(&v) == keep {
                continue;
            }
            if fs::remove_file(dir.join(&v)).is_ok() {
                total = total.saturating_sub(b);
            }
        }
    }

    fn make_parents(&self, rel: &str) -> R<()> {
        let mut p = self.site.clone();
        let parts: Vec<&str> = rel.split('/').collect();
        for part in &parts[..parts.len() - 1] {
            p.push(part);
            match fs::symlink_metadata(&p) {
                Ok(m) if m.is_dir() => {}
                Ok(_) => return Err(format!("'{part}' is a file, so it can't be a folder too")),
                Err(_) => fs::create_dir(&p).map_err(io)?,
            }
        }
        Ok(())
    }

    fn remove_empty_parents(&self, rel: &str) {
        let mut p = self.site.join(rel);
        while p.pop() && p != self.site && p.starts_with(&self.site) {
            if fs::remove_dir(&p).is_err() {
                break;
            }
        }
    }

    /// Writes a file. Returns true when it replaced one.
    pub fn write(&self, path: &str, data: &[u8]) -> R<(String, bool)> {
        let rel = clean_path(path)?;
        let abs = self.abs(&rel)?;
        if data.len() as u64 > self.limits.max_file {
            return Err(format!(
                "file is {} bytes; the most one file may be is {} bytes",
                data.len(),
                self.limits.max_file
            ));
        }
        let old = fs::symlink_metadata(&abs).ok();
        if old.as_ref().is_some_and(|m| m.is_dir()) {
            return Err(format!("'{rel}' is a folder"));
        }
        let old_len = old.as_ref().map(|m| m.len()).unwrap_or(0);
        let u = self.usage();
        if old.is_none() && u.files >= self.limits.max_files {
            return Err(format!(
                "the site already holds {} files, the most it may",
                u.files
            ));
        }
        let after = u.bytes - old_len.min(u.bytes) + data.len() as u64;
        if after > self.limits.max_total {
            return Err(format!(
                "that would make the site {after} bytes; the most is {} bytes (delete something first)",
                self.limits.max_total
            ));
        }
        self.make_parents(&rel)?;
        self.save_version(&rel)?;
        self.put(&abs, data)?;
        Ok((rel, old.is_some()))
    }

    fn put(&self, abs: &Path, data: &[u8]) -> R<()> {
        let tmp = self
            .tmp
            .join(format!("w-{}-{}-{}", std::process::id(), now_ms(), seq()));
        let mut f = fs::File::create(&tmp).map_err(io)?;
        f.write_all(data).map_err(io)?;
        f.sync_all().map_err(io)?;
        drop(f);
        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            let _ = fs::set_permissions(&tmp, fs::Permissions::from_mode(0o644));
        }
        fs::rename(&tmp, abs).map_err(|e| {
            let _ = fs::remove_file(&tmp);
            io(e)
        })
    }

    pub fn delete(&self, path: &str) -> R<String> {
        let rel = clean_path(path)?;
        let abs = self.abs(&rel)?;
        match fs::symlink_metadata(&abs) {
            Ok(m) if m.is_file() => {}
            Ok(_) => return Err(format!("'{rel}' is not a file")),
            Err(_) => return Err(format!("no file '{rel}'")),
        }
        self.save_version(&rel)?;
        fs::remove_file(&abs).map_err(io)?;
        self.remove_empty_parents(&rel);
        Ok(rel)
    }

    pub fn rename(&self, from: &str, to: &str) -> R<(String, String)> {
        let a = clean_path(from)?;
        let b = clean_path(to)?;
        let abs_a = self.abs(&a)?;
        let abs_b = self.abs(&b)?;
        if !fs::symlink_metadata(&abs_a).is_ok_and(|m| m.is_file()) {
            return Err(format!("no file '{a}'"));
        }
        if fs::symlink_metadata(&abs_b).is_ok() {
            return Err(format!(
                "'{b}' already exists; delete it first or pick another name"
            ));
        }
        self.make_parents(&b)?;
        self.save_version(&a)?;
        fs::rename(&abs_a, &abs_b).map_err(io)?;
        self.remove_empty_parents(&a);
        Ok((a, b))
    }

    pub fn versions(&self, path: &str) -> R<(String, Vec<Version>)> {
        let rel = clean_path(path)?;
        let mut vs = self.versions_in(&self.history_dir(&rel));
        vs.sort_by(|a, b| b.0.len().cmp(&a.0.len()).then(b.0.cmp(&a.0)));
        Ok((
            rel,
            vs.into_iter()
                .map(|(v, t, b)| Version {
                    version: v,
                    bytes: b,
                    saved: fmt_time(t),
                })
                .collect(),
        ))
    }

    pub fn restore(&self, path: &str, version: &str) -> R<(String, bool)> {
        let rel = clean_path(path)?;
        if version.is_empty() || !version.chars().all(|c| c.is_ascii_digit() || c == 'x') {
            return Err("unknown version; list_versions shows them".into());
        }
        let src = self.history_dir(&rel).join(version);
        let data =
            fs::read(&src).map_err(|_| "unknown version; list_versions shows them".to_string())?;
        self.write(&rel, &data)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn site() -> (Site, PathBuf) {
        let dir = std::env::temp_dir().join(format!(
            "vesper-test-{}-{}-{}",
            std::process::id(),
            now_ms(),
            seq()
        ));
        let s = Site::new(
            dir.clone(),
            Limits {
                max_total: 1000,
                max_files: 5,
                history_keep: 2,
                history_total: 60,
                max_file: 400,
            },
        );
        s.ensure_dirs().unwrap();
        (s, dir)
    }

    #[test]
    fn paths() {
        assert_eq!(clean_path("/index.html").unwrap(), "index.html");
        assert_eq!(clean_path("css/site.CSS").unwrap(), "css/site.CSS");
        assert_eq!(
            clean_path(".well-known/atproto-did").unwrap(),
            ".well-known/atproto-did"
        );
        for bad in [
            "../x.html",
            "a/../b.html",
            "a//b.html",
            ".env",
            ".git/config",
            "a/.hidden.html",
            "x.php",
            "x.phtml",
            "shell.sh",
            "noext",
            "a\\b.html",
            "a b.html",
            "a/./b.html",
            ".well-known",
            "",
            "/",
            ".html",
            "a/\u{0}.html",
            "ünï.html",
        ] {
            assert!(clean_path(bad).is_err(), "{bad} should be refused");
        }
        assert!(clean_path("a/b/c/d/e/f/g/x.html").is_ok());
        assert!(clean_path("a/b/c/d/e/f/g/h/x.html").is_err());
        assert_eq!(clean_dir("").unwrap(), "");
        assert_eq!(clean_dir("img/").unwrap(), "img");
        assert!(clean_dir("..").is_err());
    }

    #[test]
    fn write_read_history_restore() {
        let (s, dir) = site();
        assert!(!s.write("index.html", b"one").unwrap().1);
        assert!(s.write("index.html", b"two").unwrap().1);
        s.write("index.html", b"three").unwrap();
        s.write("index.html", b"four").unwrap();
        assert_eq!(s.read("index.html").unwrap().1, b"four");
        let (_, vs) = s.versions("index.html").unwrap();
        assert_eq!(vs.len(), 2, "keeps newest 2");
        // Newest first: "three".
        s.restore("index.html", &vs[0].version).unwrap();
        assert_eq!(s.read("index.html").unwrap().1, b"three");
        assert!(s.restore("index.html", "../../etc").is_err());
        // History stays outside the web root.
        assert!(s.list("").unwrap().iter().all(|e| e.path == "index.html"));
        fs::remove_dir_all(dir).unwrap();
    }

    #[test]
    fn limits_and_moves() {
        let (s, dir) = site();
        assert!(s.write("big.txt", &[b'a'; 401]).is_err());
        s.write("a/b/c.txt", &[b'a'; 390]).unwrap();
        s.write("d.txt", &[b'a'; 390]).unwrap();
        assert!(s.write("e.txt", &[b'a'; 300]).is_err(), "total cap");
        // Replacing counts the new size, not both.
        s.write("d.txt", &[b'b'; 395]).unwrap();
        assert!(s.write("a/b/c.txt/x.txt", b"x").is_err(), "file as folder");
        s.rename("a/b/c.txt", "c.txt").unwrap();
        assert!(!s.site.join("a").exists(), "empty folders removed");
        assert!(s.rename("c.txt", "d.txt").is_err(), "no overwrite on move");
        s.delete("c.txt").unwrap();
        assert!(s.read("c.txt").is_err());
        assert_eq!(
            s.versions("c.txt").unwrap().1.len(),
            1,
            "delete is undoable"
        );
        assert!(s.history_bytes() <= 60 + 395, "history cap prunes");
        for i in 0..4 {
            s.write(&format!("f{i}.txt"), b"x").unwrap();
        }
        assert!(s.write("f9.txt", b"x").is_err(), "file count cap");
        fs::remove_dir_all(dir).unwrap();
    }

    #[cfg(unix)]
    #[test]
    fn refuses_symlinks() {
        let (s, dir) = site();
        std::os::unix::fs::symlink("/etc", s.site.join("etc")).unwrap();
        assert!(s.read("etc/passwd.txt").is_err());
        assert!(s.write("etc/x.txt", b"x").is_err());
        assert!(s.list("etc").is_err());
        fs::remove_dir_all(dir).unwrap();
    }
}
