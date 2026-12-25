//! Pure record builder for the Rust publishing migration. PHP still owns XRPC.
//! The caller creates the post and these records in one applyWrites transaction,
//! using the same repository and record key for every write in that segment.
use serde::Deserialize;
use serde_json::{json, Value};

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq)]
#[serde(rename_all = "lowercase")]
pub enum Audience {
    Anyone,
    Followers,
    Nobody,
}

#[derive(Clone, Copy, Debug, Deserialize)]
pub struct SegmentPolicy {
    pub reply: Audience,
    pub quote: Audience,
}

impl SegmentPolicy {
    /// A segment with a reply reference cannot control the enclosing thread.
    pub fn gates(&self, post_uri: &str, created_at: &str, is_reply: bool) -> Vec<Value> {
        let mut gates = Vec::new();
        if !is_reply && self.reply != Audience::Anyone {
            let allow = match self.reply {
                Audience::Followers => {
                    vec![json!({"$type":"app.bsky.feed.threadgate#followerRule"})]
                }
                _ => Vec::new(),
            };
            gates.push(json!({
                "$type": "app.bsky.feed.threadgate", "post": post_uri,
                "createdAt": created_at, "allow": allow
            }));
        }
        // Bluesky cannot restrict quoting to followers alone.
        if self.quote != Audience::Anyone {
            gates.push(json!({
                "$type": "app.bsky.feed.postgate", "post": post_uri, "createdAt": created_at,
                "embeddingRules": [{"$type":"app.bsky.feed.postgate#disableRule"}]
            }));
        }
        gates
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[derive(Deserialize)]
    struct Case {
        #[serde(flatten)]
        policy: SegmentPolicy,
        nested: bool,
        segments: Vec<String>,
    }

    #[test]
    fn shared_segment_policy() {
        let cases: Vec<Case> = serde_json::from_str(include_str!(
            "../../../api/fixtures/bsky-segment-policy.json"
        ))
        .unwrap();
        for case in cases {
            for (i, expected) in case.segments.iter().enumerate() {
                let uri = format!("at://did:plc:owner/app.bsky.feed.post/{i}");
                let mut rules = vec![];
                for gate in case
                    .policy
                    .gates(&uri, "2026-12-25T00:00:00Z", case.nested || i > 0)
                {
                    assert_eq!(gate["post"], uri);
                    match gate["$type"].as_str().unwrap() {
                        "app.bsky.feed.threadgate" if gate["allow"] == json!([]) => {
                            rules.push("nobody")
                        }
                        "app.bsky.feed.threadgate" => {
                            assert_eq!(
                                gate["allow"],
                                json!([{"$type":"app.bsky.feed.threadgate#followerRule"}])
                            );
                            rules.push("followers");
                        }
                        "app.bsky.feed.postgate" => {
                            assert_eq!(
                                gate["embeddingRules"],
                                json!([{"$type":"app.bsky.feed.postgate#disableRule"}])
                            );
                            rules.push("noquote");
                        }
                        _ => panic!("unexpected gate"),
                    }
                }
                if rules.is_empty() {
                    rules.push("open");
                }
                assert_eq!(&rules.join("+"), expected);
            }
        }
    }
}
