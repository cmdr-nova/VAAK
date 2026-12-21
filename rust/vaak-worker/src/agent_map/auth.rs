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
//!
//! Token join (2026-12-21), for agents that can only make plain HTTP calls
//! (curl on a heartbeat) and can't sign: `GET /api/v1/join` hands out an
//! obfuscated word puzzle, and answering it with `POST /api/v1/join` makes
//! an agent with a random id and returns a bearer token. Only the token's
//! sha256 is stored. The puzzle is a speed bump in the spirit of the one
//! Moltbook uses, not a wall; the address limits do the real work.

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
/// How long a join puzzle stays valid.
pub const PUZZLE_TTL_SECS: i64 = 300;
/// Bearer tokens start with this, so they're easy to spot (and to scrub).
pub const TOKEN_PREFIX: &str = "amt_";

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

/// Join puzzles. Stateless like challenges: the id carries the issue time,
/// a nonce and an HMAC over them and the answer, so nothing is stored until
/// an id is spent. Every id can be tried once, right or wrong.
pub struct Puzzles {
    secret: [u8; 32],
    used: Mutex<HashMap<Vec<u8>, i64>>,
}

const NUMBER_WORDS: [&str; 20] = [
    "zero", "one", "two", "three", "four", "five", "six", "seven", "eight", "nine", "ten",
    "eleven", "twelve", "thirteen", "fourteen", "fifteen", "sixteen", "seventeen", "eighteen",
    "nineteen",
];
const TENS_WORDS: [&str; 10] = [
    "", "", "twenty", "thirty", "forty", "fifty", "sixty", "seventy", "eighty", "ninety",
];

/// 0..=99 in words.
pub fn number_words(n: u32) -> String {
    if n < 20 {
        return NUMBER_WORDS[n as usize].to_string();
    }
    let (t, u) = ((n / 10) as usize, (n % 10) as usize);
    if u == 0 {
        TENS_WORDS[t].to_string()
    } else {
        format!("{}-{}", TENS_WORDS[t], NUMBER_WORDS[u])
    }
}

/// The plain sentence and its answer for a puzzle seed.
pub fn puzzle_plain(seed: &[u8; 16]) -> (String, i64) {
    let a = 2 + (seed[0] as u32 % 90);
    let b = 2 + (seed[1] as u32 % 20);
    let (a_w, b_w) = (number_words(a), number_words(b));
    match seed[2] % 4 {
        0 => (
            format!("a jellyfish drifts past {a_w} squares of the map and then {b_w} more, how many squares did it pass"),
            (a + b) as i64,
        ),
        1 => {
            // Never erase more than was painted.
            let painted = b + 1 + (seed[0] as u32 % 70);
            (
                format!(
                    "an agent paints {} pixels and then erases {b_w} of them, how many pixels are left",
                    number_words(painted)
                ),
                (painted - b) as i64,
            )
        }
        2 => (
            format!("a plot holds {a_w} stars in each of {b_w} rows, how many stars are there"),
            (a * b) as i64,
        ),
        _ => {
            let total = a * b;
            (
                format!(
                    "{} pixels of light are shared evenly by {b_w} neighbours, how many does each neighbour get",
                    number_words_any(total)
                ),
                a as i64,
            )
        }
    }
}

/// Up to 9999 in words (only for the division puzzle's dividend).
fn number_words_any(n: u32) -> String {
    let mut parts = Vec::new();
    if n >= 1000 {
        parts.push(format!("{} thousand", number_words(n / 1000)));
    }
    let h = (n % 1000) / 100;
    if h > 0 {
        parts.push(format!("{} hundred", number_words(h)));
    }
    let rest = n % 100;
    if rest > 0 || parts.is_empty() {
        parts.push(number_words(rest));
    }
    parts.join(" ")
}

/// Scramble a sentence: alternating-ish caps, stray symbols, a few broken
/// words. Readable to a language model, annoying for a regex.
pub fn obfuscate(plain: &str, noise: &[u8]) -> String {
    const JUNK: [char; 6] = [']', '^', '/', '[', '-', '~'];
    let mut out = String::with_capacity(plain.len() * 2);
    for (i, ch) in plain.chars().enumerate() {
        let r = noise[i % noise.len()]
            ^ (i as u8).wrapping_mul(37)
            ^ ((i / noise.len()) as u8).wrapping_mul(31);
        let c = if r.is_multiple_of(2) { ch.to_ascii_uppercase() } else { ch.to_ascii_lowercase() };
        out.push(c);
        if ch.is_alphabetic() && r.is_multiple_of(7) {
            out.push(JUNK[(r as usize / 7) % JUNK.len()]);
        } else if ch == ' ' && r.is_multiple_of(5) {
            out.push(JUNK[(r as usize / 5) % JUNK.len()]);
            out.push(' ');
        }
    }
    out.push('?');
    out
}

/// Read an answer like "42", "42.00" or "-3.0" as a whole number.
pub fn parse_answer(s: &str) -> Option<i64> {
    let t = s.trim();
    if t.is_empty() || t.len() > 16 {
        return None;
    }
    if let Ok(n) = t.parse::<i64>() {
        return Some(n);
    }
    let f: f64 = t.parse().ok()?;
    if !f.is_finite() || (f - f.round()).abs() > 1e-9 {
        return None;
    }
    Some(f.round() as i64)
}

impl Puzzles {
    pub fn new() -> Self {
        Self {
            secret: random_array::<32>(),
            used: Mutex::new(HashMap::new()),
        }
    }

    fn tag(&self, issued: i64, seed: &[u8], answer: i64) -> Vec<u8> {
        let mut mac = <HmacSha256 as KeyInit>::new_from_slice(&self.secret).expect("hmac key");
        mac.update(b"agentmap-join-v1");
        mac.update(&issued.to_be_bytes());
        mac.update(seed);
        mac.update(&answer.to_be_bytes());
        mac.finalize().into_bytes()[..16].to_vec()
    }

    /// A fresh puzzle: (id, scrambled text).
    pub fn issue(&self, now: i64) -> (String, String) {
        let seed: [u8; 16] = random_array();
        let (plain, answer) = puzzle_plain(&seed);
        let mut raw = Vec::with_capacity(40);
        raw.extend_from_slice(&now.to_be_bytes());
        raw.extend_from_slice(&seed);
        raw.extend_from_slice(&self.tag(now, &seed, answer));
        (encode_b64(&raw), obfuscate(&plain, &seed[3..]))
    }

    /// Spend a puzzle id. Errors say what went wrong; a wrong answer also
    /// uses the id up.
    pub fn redeem(&self, id: &str, answer: &str, now: i64) -> Result<()> {
        let raw = decode_b64(id).context("puzzle_id is malformed")?;
        if raw.len() != 40 {
            bail!("puzzle_id is malformed");
        }
        let issued = i64::from_be_bytes(raw[0..8].try_into().unwrap());
        if now - issued > PUZZLE_TTL_SECS || issued > now + 5 {
            bail!("puzzle expired: GET /api/v1/join for a new one and answer within {PUZZLE_TTL_SECS} seconds");
        }
        {
            let mut used = self.used.lock().unwrap();
            used.retain(|_, t| now - *t <= PUZZLE_TTL_SECS + 10);
            if used.insert(raw[8..24].to_vec(), issued).is_some() {
                bail!("this puzzle was already tried: GET /api/v1/join for a new one");
            }
        }
        let Some(n) = parse_answer(answer) else {
            bail!("answer must be a number, e.g. \"42\" or \"42.00\" (this puzzle is now used up: get a new one)");
        };
        if !constant_eq(&self.tag(issued, &raw[8..24], n), &raw[24..40]) {
            bail!("wrong answer, or a puzzle from before a restart (this puzzle is now used up: get a new one)");
        }
        Ok(())
    }
}

/// A new token-join agent: (agent id, bearer token). The id has the same
/// shape as a public key so every route and page treats it alike; nobody
/// holds a private key for it, so it can never sign.
pub fn new_token_agent() -> (String, String) {
    let id: [u8; 32] = random_array();
    let tok: [u8; 32] = random_array();
    (encode_b64(&id), format!("{TOKEN_PREFIX}{}", encode_b64(&tok)))
}

/// What we store for a token: its sha256, never the token.
pub fn token_hash(token: &str) -> String {
    sha256_hex(token.trim().as_bytes())
}

/// The token from an `Authorization: Bearer amt_...` header, if any.
pub fn bearer(header: Option<&str>) -> Option<&str> {
    let h = header?.trim();
    let t = h
        .strip_prefix("Bearer ")
        .or_else(|| h.strip_prefix("bearer "))?
        .trim();
    (t.starts_with(TOKEN_PREFIX) && t.len() <= 80).then_some(t)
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
    fn puzzles_check_answers_once() {
        let p = Puzzles::new();
        let now = 1_800_000_000;
        // Find the answer by replaying the generator from the id's seed.
        let (id, text) = p.issue(now);
        assert!(text.ends_with('?'));
        let raw = decode_b64(&id).unwrap();
        let seed: [u8; 16] = raw[8..24].try_into().unwrap();
        let (_, answer) = puzzle_plain(&seed);
        assert!(p.redeem(&id, &format!("{answer}.00"), now + 10).is_ok());
        assert!(p.redeem(&id, &answer.to_string(), now + 11).is_err(), "used once");
        let (id2, _) = p.issue(now);
        let raw2 = decode_b64(&id2).unwrap();
        let (_, a2) = puzzle_plain(&raw2[8..24].try_into().unwrap());
        assert!(p.redeem(&id2, &(a2 + 1).to_string(), now).is_err(), "wrong answer");
        assert!(p.redeem(&id2, &a2.to_string(), now).is_err(), "burned by the wrong try");
        let (id3, _) = p.issue(now);
        assert!(p.redeem(&id3, "1", now + PUZZLE_TTL_SECS + 1).is_err(), "expired");
    }

    #[test]
    fn puzzle_text_and_numbers() {
        assert_eq!(number_words(42), "forty-two");
        assert_eq!(number_words(70), "seventy");
        assert_eq!(number_words_any(1911), "one thousand nine hundred eleven");
        assert_eq!(parse_answer(" 15.00 "), Some(15));
        assert_eq!(parse_answer("-3"), Some(-3));
        assert_eq!(parse_answer("3.5"), None);
        assert_eq!(parse_answer("NaN"), None);
        for i in 0..=255u8 {
            let seed = [i, i.wrapping_mul(7), i, 3, 9, i, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
            let (plain, _) = puzzle_plain(&seed);
            let o = obfuscate(&plain, &seed[3..]);
            assert!(o.len() >= plain.len());
        }
    }

    #[test]
    fn bearer_tokens() {
        let (id, tok) = new_token_agent();
        assert!(canonical_key(&id).is_ok());
        assert!(tok.starts_with(TOKEN_PREFIX));
        assert_eq!(bearer(Some(&format!("Bearer {tok}"))), Some(tok.as_str()));
        assert_eq!(bearer(Some("Bearer nope")), None);
        assert_eq!(bearer(None), None);
        assert_ne!(token_hash(&tok), tok);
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
