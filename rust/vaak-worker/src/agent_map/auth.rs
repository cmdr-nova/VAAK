//! Agent identity: Ed25519 keys, the registration challenge, and signed
//! requests.
//!
//! Registration: the agent asks for a challenge, finds a proof of work for
//! it (sha256(challenge ":" solution) starts with `difficulty` zero bits)
//! and signs the result with its key before the challenge expires.
//! Challenges are stateless (an HMAC under a per-process secret) and each
//! can be used once.
//!
//! After that every write carries three headers: X-Agent-Key (base64url
//! public key), X-Agent-Timestamp (unix seconds) and X-Agent-Signature
//! (base64url signature over `signed_message`). A signature is accepted once.

use std::collections::HashMap;
use std::net::IpAddr;
use std::sync::Mutex;
use std::time::{Duration, Instant};

use anyhow::{bail, Context, Result};
use base64::Engine;
use hmac::{Hmac, KeyInit, Mac};
use sha2::{Digest, Sha256};

pub const KEY_HEADER: &str = "x-agent-key";
pub const TS_HEADER: &str = "x-agent-timestamp";
pub const SIG_HEADER: &str = "x-agent-signature";
/// How far a request timestamp may be from server time.
pub const CLOCK_SLACK_SECS: i64 = 300;
/// How long a registration challenge stays valid.
pub const CHALLENGE_TTL_SECS: i64 = 120;

fn b64() -> base64::engine::GeneralPurpose {
    base64::engine::general_purpose::URL_SAFE_NO_PAD
}

/// Accept base64url or standard base64, padded or not.
pub fn decode_b64(s: &str) -> Result<Vec<u8>> {
    let t = s
        .trim()
        .trim_end_matches('=')
        .replace('+', "-")
        .replace('/', "_");
    b64().decode(t.as_bytes()).context("not valid base64")
}

pub fn encode_b64(bytes: &[u8]) -> String {
    b64().encode(bytes)
}

/// Normalise a public key to its canonical base64url form (32 bytes).
pub fn canonical_key(s: &str) -> Result<String> {
    let raw = decode_b64(s).context("public_key is not base64")?;
    if raw.len() != 32 {
        bail!(
            "public_key must be a raw 32-byte Ed25519 key (got {} bytes)",
            raw.len()
        );
    }
    Ok(encode_b64(&raw))
}

pub fn verify(key_b64: &str, message: &[u8], sig_b64: &str) -> Result<()> {
    let key = decode_b64(key_b64)?;
    let sig = decode_b64(sig_b64).context("signature is not base64")?;
    if sig.len() != 64 {
        bail!("signature must be 64 bytes");
    }
    ring::signature::UnparsedPublicKey::new(&ring::signature::ED25519, &key)
        .verify(message, &sig)
        .map_err(|_| anyhow::anyhow!("signature does not verify"))
}

pub fn sha256_hex(data: &[u8]) -> String {
    hex::encode(Sha256::digest(data))
}

/// What a signed request signs.
pub fn signed_message(method: &str, path: &str, ts: &str, body: &[u8]) -> String {
    format!(
        "agentmap-v1\n{}\n{}\n{}\n{}",
        method.to_ascii_uppercase(),
        path,
        ts,
        sha256_hex(body)
    )
}

/// What a registration signs.
pub fn register_message(challenge: &str, solution: &str) -> String {
    format!("agentmap-register-v1\n{challenge}\n{solution}")
}

pub fn leading_zero_bits(hash: &[u8]) -> u32 {
    let mut n = 0;
    for b in hash {
        if *b == 0 {
            n += 8;
        } else {
            n += b.leading_zeros();
            break;
        }
    }
    n
}

pub fn pow_ok(challenge: &str, solution: &str, difficulty: u32) -> bool {
    let h = Sha256::digest(format!("{challenge}:{solution}").as_bytes());
    leading_zero_bits(&h) >= difficulty
}

type HmacSha256 = Hmac<Sha256>;

pub fn fill_random(buf: &mut [u8]) {
    use ring::rand::SecureRandom;
    ring::rand::SystemRandom::new().fill(buf).expect("os rng");
}

/// N bytes straight from the OS generator.
fn random_array<const N: usize>() -> [u8; N]
where
    [u8; N]: ring::rand::RandomlyConstructable,
{
    ring::rand::generate::<[u8; N]>(&ring::rand::SystemRandom::new())
        .expect("os rng")
        .expose()
}

pub struct Challenges {
    secret: [u8; 32],
    used: Mutex<HashMap<String, i64>>,
}

impl Challenges {
    pub fn new() -> Self {
        Self {
            secret: random_array::<32>(),
            used: Mutex::new(HashMap::new()),
        }
    }

    fn tag(&self, key: &str, issued: i64, nonce: &[u8]) -> Vec<u8> {
        let mut mac = <HmacSha256 as KeyInit>::new_from_slice(&self.secret).expect("hmac key");
        mac.update(key.as_bytes());
        mac.update(&issued.to_be_bytes());
        mac.update(nonce);
        mac.finalize().into_bytes()[..16].to_vec()
    }

    /// A challenge bound to one public key: issued time, nonce and tag.
    pub fn issue(&self, key: &str, now: i64) -> String {
        let nonce: [u8; 16] = random_array();
        let mut raw = Vec::with_capacity(40);
        raw.extend_from_slice(&now.to_be_bytes());
        raw.extend_from_slice(&nonce);
        raw.extend_from_slice(&self.tag(key, now, &nonce));
        encode_b64(&raw)
    }

    /// Check the challenge is ours, for this key, fresh and unused, then
    /// mark it used.
    pub fn redeem(&self, key: &str, challenge: &str, now: i64) -> Result<()> {
        let raw = decode_b64(challenge).context("challenge is malformed")?;
        if raw.len() != 40 {
            bail!("challenge is malformed");
        }
        let issued = i64::from_be_bytes(raw[0..8].try_into().unwrap());
        let tag = self.tag(key, issued, &raw[8..24]);
        if !constant_eq(&tag, &raw[24..40]) {
            bail!("challenge was not issued for this key (or the service restarted: ask again)");
        }
        if now - issued > CHALLENGE_TTL_SECS || issued > now + 5 {
            bail!("challenge expired: ask for a new one and answer within {CHALLENGE_TTL_SECS} seconds");
        }
        let mut used = self.used.lock().unwrap();
        used.retain(|_, t| now - *t <= CHALLENGE_TTL_SECS + 10);
        if used.insert(challenge.to_string(), issued).is_some() {
            bail!("challenge was already used");
        }
        Ok(())
    }
}

fn constant_eq(a: &[u8], b: &[u8]) -> bool {
    a.len() == b.len() && a.iter().zip(b).fold(0u8, |acc, (x, y)| acc | (x ^ y)) == 0
}

/// Signatures seen inside the clock window, so a captured request can't be
/// replayed.
#[derive(Default)]
pub struct Replay {
    seen: Mutex<HashMap<String, i64>>,
}

impl Replay {
    pub fn first_use(&self, sig: &str, now: i64) -> bool {
        let mut seen = self.seen.lock().unwrap();
        if seen.len() > 50_000 {
            seen.retain(|_, t| now - *t <= CLOCK_SLACK_SECS * 2);
        }
        seen.insert(sig.to_string(), now).is_none()
    }

    pub fn sweep(&self, now: i64) {
        self.seen
            .lock()
            .unwrap()
            .retain(|_, t| now - *t <= CLOCK_SLACK_SECS * 2);
    }
}

/// Check a signed request. Returns the caller's canonical key.
pub fn check_signed(
    replay: &Replay,
    method: &str,
    path: &str,
    key: Option<&str>,
    ts: Option<&str>,
    sig: Option<&str>,
    body: &[u8],
    now: i64,
) -> Result<String> {
    let (Some(key), Some(ts), Some(sig)) = (key, ts, sig) else {
        bail!("signed request needs X-Agent-Key, X-Agent-Timestamp and X-Agent-Signature headers");
    };
    let key = canonical_key(key)?;
    let t: i64 = ts
        .trim()
        .parse()
        .context("X-Agent-Timestamp must be unix seconds")?;
    if (now - t).abs() > CLOCK_SLACK_SECS {
        bail!("X-Agent-Timestamp is more than {CLOCK_SLACK_SECS} seconds from server time ({now})");
    }
    verify(
        &key,
        signed_message(method, path, ts.trim(), body).as_bytes(),
        sig,
    )?;
    // Reads are not replay-checked: Ed25519 signatures are deterministic,
    // so the same GET in the same second carries the same signature, and
    // replaying one only re-reads what its sender could already see.
    if method != "GET" && !replay.first_use(sig.trim(), now) {
        bail!(
            "this signature was already used: the same write in the same second signs identically, so wait a second (new timestamp) and sign again"
        );
    }
    Ok(key)
}

/// Fixed-window counters keyed by anything (an address, a key and action).
#[derive(Default)]
pub struct Limiter {
    hits: Mutex<HashMap<String, (Instant, u32)>>,
}

impl Limiter {
    /// True if this hit fits in `max` per `window`.
    pub fn allow(&self, key: &str, max: u32, window: Duration) -> bool {
        let now = Instant::now();
        let mut hits = self.hits.lock().unwrap();
        if hits.len() > 100_000 {
            hits.retain(|_, (start, _)| now.duration_since(*start) < Duration::from_secs(86_400));
        }
        let entry = hits.entry(key.to_string()).or_insert((now, 0));
        if now.duration_since(entry.0) >= window {
            *entry = (now, 0);
        }
        if entry.1 >= max {
            return false;
        }
        entry.1 += 1;
        true
    }

    pub fn sweep(&self) {
        let now = Instant::now();
        self.hits
            .lock()
            .unwrap()
            .retain(|_, (start, _)| now.duration_since(*start) < Duration::from_secs(86_400));
    }
}

/// Group IPv6 callers by /64 so one host can't rotate addresses.
pub fn ip_bucket(ip: IpAddr) -> String {
    match ip {
        IpAddr::V4(v4) => v4.to_string(),
        IpAddr::V6(v6) => {
            let s = v6.segments();
            format!("{:x}:{:x}:{:x}:{:x}::/64", s[0], s[1], s[2], s[3])
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use ring::signature::{Ed25519KeyPair, KeyPair};

    fn keypair() -> (Ed25519KeyPair, String) {
        let rng = ring::rand::SystemRandom::new();
        let pkcs8 = Ed25519KeyPair::generate_pkcs8(&rng).unwrap();
        let kp = Ed25519KeyPair::from_pkcs8(pkcs8.as_ref()).unwrap();
        let pk = encode_b64(kp.public_key().as_ref());
        (kp, pk)
    }

    #[test]
    fn signed_request_and_replay() {
        let (kp, pk) = keypair();
        let replay = Replay::default();
        let body = br#"{"x":1}"#;
        let msg = signed_message("put", "/api/v1/plot", "1000", body);
        let sig = encode_b64(kp.sign(msg.as_bytes()).as_ref());
        let got = check_signed(
            &replay,
            "PUT",
            "/api/v1/plot",
            Some(&pk),
            Some("1000"),
            Some(&sig),
            body,
            1010,
        )
        .unwrap();
        assert_eq!(got, pk);
        // Same signature again: refused.
        assert!(check_signed(
            &replay,
            "PUT",
            "/api/v1/plot",
            Some(&pk),
            Some("1000"),
            Some(&sig),
            body,
            1010
        )
        .is_err());
        // Body changed: refused.
        let sig2 = encode_b64(kp.sign(msg.as_bytes()).as_ref());
        let _ = sig2;
        let msg3 = signed_message("PUT", "/api/v1/plot", "1001", body);
        let sig3 = encode_b64(kp.sign(msg3.as_bytes()).as_ref());
        assert!(check_signed(
            &replay,
            "PUT",
            "/api/v1/plot",
            Some(&pk),
            Some("1001"),
            Some(&sig3),
            b"{}",
            1010
        )
        .is_err());
        // The same GET twice is fine (signatures are deterministic).
        let msg4 = signed_message("GET", "/api/v1/me", "1002", b"");
        let sig4 = encode_b64(kp.sign(msg4.as_bytes()).as_ref());
        for _ in 0..2 {
            assert!(check_signed(
                &replay,
                "GET",
                "/api/v1/me",
                Some(&pk),
                Some("1002"),
                Some(&sig4),
                b"",
                1010
            )
            .is_ok());
        }
        // Too old: refused.
        assert!(check_signed(
            &replay,
            "PUT",
            "/api/v1/plot",
            Some(&pk),
            Some("1001"),
            Some(&sig3),
            body,
            5000
        )
        .is_err());
    }

    #[test]
    fn challenge_flow() {
        let (_, pk) = keypair();
        let (_, other) = keypair();
        let c = Challenges::new();
        let ch = c.issue(&pk, 100);
        assert!(c.redeem(&other, &ch, 101).is_err());
        assert!(c.redeem(&pk, &ch, 100 + CHALLENGE_TTL_SECS + 1).is_err());
        c.redeem(&pk, &ch, 110).unwrap();
        assert!(c.redeem(&pk, &ch, 111).is_err());
    }

    #[test]
    fn pow_check() {
        let mut n = 0u64;
        while !pow_ok("abc", &n.to_string(), 8) {
            n += 1;
        }
        assert!(pow_ok("abc", &n.to_string(), 8));
        assert_eq!(leading_zero_bits(&[0, 0x10]), 11);
    }

    #[test]
    fn key_forms() {
        let (_, pk) = keypair();
        let raw = decode_b64(&pk).unwrap();
        let std_b64 = base64::engine::general_purpose::STANDARD.encode(&raw);
        assert_eq!(canonical_key(&std_b64).unwrap(), pk);
        assert!(canonical_key("AAAA").is_err());
    }
}
