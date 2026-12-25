//! Pre-delivery routing contract. Once record keys exist, resume the saved
//! delivery instead of reconstructing a post from the current draft or queue.
#[derive(Debug, PartialEq, Eq, serde::Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum MirrorRoute {
    Root,
    Reply,
    Ask,
    Wait,
}

/// The caller passes the parsed host of the quote URL. Never infer an AT
/// target from a substring of a different host's path.
pub fn mirror_route(
    actor: &str,
    parent: &str,
    quote: &str,
    quote_host: &str,
    authorized: bool,
    ask: bool,
) -> MirrorRoute {
    let host = quote_host.to_ascii_lowercase();
    let native = quote.starts_with("at://")
        || matches!(host.as_str(), "bsky.app" | "bsky.brid.gy")
        || host.ends_with(".bsky.brid.gy");
    if !quote.is_empty() && !authorized && !native && !quote.starts_with(&format!("{actor}/notes/"))
    {
        MirrorRoute::Wait
    } else if ask {
        MirrorRoute::Ask
    } else if parent.is_empty() {
        MirrorRoute::Root
    } else {
        MirrorRoute::Reply
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[derive(serde::Deserialize)]
    struct Case {
        parent: String,
        quote: String,
        authorized: bool,
        ask: bool,
        route: MirrorRoute,
    }

    #[test]
    fn shared_mirror_routes() {
        let cases: Vec<Case> =
            serde_json::from_str(include_str!("../../../api/fixtures/bsky-mirror-route.json"))
                .unwrap();
        for case in cases {
            let host = case
                .quote
                .strip_prefix("https://")
                .unwrap_or("")
                .split('/')
                .next()
                .unwrap();
            assert_eq!(
                mirror_route(
                    "https://example.org/users/a",
                    &case.parent,
                    &case.quote,
                    host,
                    case.authorized,
                    case.ask
                ),
                case.route
            );
        }
    }
}
