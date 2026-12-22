use super::*;
use serde_json::json;
use crate::notif_list::{full_page_after_cursor, items_after_cursor, notif_id_digits, warm_head_limits};

fn fav(id: &str, acct: &str, uri: &str, status: &str) -> Value {
    json!({
        "id": id,
        "type": "favourite",
        "created_at": "2026-10-05T00:00:00Z",
        "account": {
            "id": acct,
            "acct": acct,
            "display_name": acct,
            "uri": uri,
            "url": uri,
            "avatar": "https://mkultra.monster/img/avatar/default.webp"
        },
        "status": {
            "id": "1",
            "uri": status,
            "url": status,
            "content": "<p>hi</p>",
            "account": {"acct": "you", "uri": "https://mkultra.monster/users/you"}
        }
    })
}

#[test]
fn groups_likes_on_same_status() {
    let rows = vec![
        fav("10", "a", "https://example.com/users/a", "https://mkultra.monster/users/you/notes/1"),
        fav("11", "b", "https://example.com/users/b", "https://mkultra.monster/users/you/notes/1"),
        fav("12", "c", "https://example.com/users/c", "https://mkultra.monster/users/you/notes/2"),
    ];
    let grouped = group_notification_rows(&rows);
    assert_eq!(grouped.len(), 2);
    assert_eq!(grouped[0].count, 2);
    assert_eq!(grouped[0].accounts.len(), 2);
    assert_eq!(grouped[1].count, 1);
    let html = paint_grouped_card(&grouped[0], "");
    assert!(html.contains("tweet-notif-grouped"));
    assert!(html.contains("2 people liked your post"));
    assert!(html.contains("notification-avatar-stack"));
    assert!(html.contains("data-profile-hover-actor=\"https://example.com/users/a\""));
    assert!(html.contains("data-profile-hover-actor=\"https://example.com/users/b\""));
    let single = paint_notif_card(&rows[0], "");
    assert!(single.contains("data-profile-hover-actor=\"https://example.com/users/a\""));
    assert!(single.matches("data-profile-hover-actor=\"https://example.com/users/a\"").count() >= 3);
}

#[test]
fn groups_nostr_likes_on_same_note() {
    let note = "https://njump.me/note1abc";
    let rows = vec![
        fav("20", "a", "nostr:npub1aaa", note),
        fav("21", "b", "nostr:npub1bbb", note),
        fav("22", "c", "nostr:npub1ccc", "https://njump.me/note1other"),
    ];
    let grouped = group_notification_rows(&rows);
    assert_eq!(grouped.len(), 2);
    assert_eq!((grouped[0].count, grouped[0].accounts.len()), (2, 2));
    assert!(paint_grouped_card(&grouped[0], "").contains("2 people liked your post"));
}

#[test]
fn zaps_stack_apart_from_likes_and_sum_their_sats() {
    let note = "https://njump.me/note1abc";
    let zap = |id: &str, who: &str, sats: i64| {
        let mut row = fav(id, who, &format!("nostr:npub1{who}"), note);
        row["vaak_zap_sats"] = json!(sats);
        row
    };
    let rows = vec![
        zap("30", "a", 21),
        fav("31", "b", "nostr:npub1b", note),
        zap("32", "c", 1000),
        zap("33", "a", 79),
    ];
    let grouped = group_notification_rows(&rows);
    assert_eq!(grouped.len(), 2, "zaps and likes of one note are two stacks");
    assert_eq!((grouped[0].count, grouped[0].zap_sats), (2, 1100), "two people, every zap's sats");
    assert!(paint_grouped_card(&grouped[0], "").contains("2 people zapped your post · 1,100 sats"));
    assert_eq!(grouped[1].zap_sats, 0);
    assert!(paint_grouped_card(&grouped[1], "").contains("liked your post"));
    assert!(paint_notif_card(&rows[0], "").contains("⚡ zapped your post · 21 sats"));
    assert_eq!(sats_label(1), "1 sat");
    assert_eq!(sats_label(1_234_567), "1,234,567 sats");
}

#[test]
fn reactions_stack_by_emoji_and_show_it() {
    let note = "https://mkultra.monster/users/you/notes/abc";
    let react = |id: &str, who: &str, name: &str, url: &str| {
        let mut row = fav(id, who, &format!("https://m.test/users/{who}"), note);
        row["vaak_emoji_reaction"] = json!({"name": name, "url": url});
        row
    };
    let rows = vec![
        react("40", "a", "🔥", ""),
        fav("41", "b", "https://m.test/users/b", note),
        react("42", "c", "🔥", ""),
        react("43", "d", ":blobcat:", "https://m.test/emoji/blobcat.png"),
        react("44", "e", "<b>", "javascript:alert(1)"),
    ];
    let grouped = group_notification_rows(&rows);
    assert_eq!(grouped.len(), 4, "🔥, plain likes, :blobcat: and the odd one stack apart");
    assert!(paint_grouped_card(&grouped[0], "").contains("2 people reacted 🔥 to your post"));
    assert!(paint_grouped_card(&grouped[1], "").contains("liked your post"));
    let custom = paint_notif_card(&rows[3], "");
    assert!(custom.contains("reacted <img class=\"custom-emoji notif-reaction-emoji\" src=\"https://m.test/emoji/blobcat.png\" alt=\":blobcat:\""));
    let odd = paint_notif_card(&rows[4], "");
    assert!(odd.contains("reacted &lt;b&gt; to your"), "names are escaped");
    assert!(!odd.contains("javascript:"), "only https pictures");
}

#[test]
fn does_not_group_mentions() {
    let rows = vec![json!({
        "id": "1",
        "type": "mention",
        "account": {"acct": "a", "uri": "https://example.com/users/a"},
        "status": {"uri": "https://example.com/notes/1", "content": "hi"}
    })];
    let grouped = group_notification_rows(&rows);
    assert_eq!(grouped.len(), 1);
    assert_eq!(grouped[0].count, 1);
}

#[test]
fn status_notifications_keep_full_interaction_bar() {
    let row = json!({
        "id": "99",
        "type": "mention",
        "created_at": "2026-10-06T00:00:00Z",
        "account": {
            "acct": "alice@example.test",
            "display_name": "Alice",
            "uri": "https://example.test/users/alice",
            "url": "https://example.test/@alice",
            "avatar": "https://example.test/avatar.webp"
        },
        "status": {
            "id": "123",
            "uri": "https://mkultra.monster/users/you/notes/123",
            "url": "https://mkultra.monster/users/you/notes/123",
            "content": "<p>Hello</p>",
            "account": {
                "acct": "you@mkultra.monster",
                "uri": "https://mkultra.monster/users/you"
            },
            "favourited": false,
            "reblogged": false,
            "bookmarked": false
        }
    });
    let html = paint_notif_card(&row, "https://mkultra.monster/users/cmdr_nova");
    assert!(html.contains("name=\"action\" value=\"favourite_status\""), "missing favourite action");
    assert!(html.contains("name=\"action\" value=\"reblog_status\""), "missing boost action");
    assert!(html.contains("quote_object="), "missing quote action");
    assert!(html.contains("name=\"action\" value=\"bookmark_status\""), "missing bookmark action");
    assert!(html.contains("post-action-menu"), "missing overflow");
    assert!(html.contains(">Block</button>"), "missing block");
    assert!(html.contains(">Mute</button>"), "missing mute");
    assert!(html.contains(">Report user</a>"), "missing report");
    assert_eq!(html.matches("title=\"Reply\"").count(), 1, "reply action duplicated");
}

#[test]
fn bluesky_reply_keeps_boost_and_overflow_without_at_uri() {
    let row = json!({
        "id": "1225",
        "type": "mention",
        "created_at": "2026-10-06T00:00:00Z",
        "account": {
            "acct": "foxgrrl.northsky.social",
            "display_name": "Fox",
            "uri": "https://bsky.app/profile/foxgrrl.northsky.social",
            "url": "https://bsky.app/profile/foxgrrl.northsky.social",
            "avatar": "https://example.test/a.webp"
        },
        "status": {
            "id": "1791355324200001225",
            "uri": "https://bsky.app/profile/foxgrrl.northsky.social/post/3mxbdtfyqac2z",
            "url": "https://bsky.app/profile/foxgrrl.northsky.social/post/3mxbdtfyqac2z",
            "content": "<p>reply</p>",
            "account": {
                "acct": "foxgrrl.northsky.social",
                "uri": "https://bsky.app/profile/foxgrrl.northsky.social"
            }
        }
    });
    let html = paint_notif_card(&row, "https://mkultra.monster/users/cmdr_nova");
    assert!(html.contains("data-bsky-action=\"repost\""), "missing bluesky boost");
    assert!(html.contains("data-object-ref=\"https://bsky.app/profile/foxgrrl.northsky.social/post/3mxbdtfyqac2z\""));
    assert!(html.contains("data-bsky-action=\"like\""));
    assert!(html.contains("data-bsky-action=\"bookmark\""));
    assert!(html.contains("post-action-menu"), "missing overflow");
    assert!(html.contains(">Block</button>"));
    assert!(html.contains("Open on Bluesky"));
    assert!(!html.contains(">DM</a>"), "bluesky actors must not get a fediverse DM");
}

#[test]
fn bluesky_reply_uses_stored_at_uri_for_the_boost_target() {
    let row = json!({
        "id": "1225",
        "type": "mention",
        "account": {
            "acct": "foxgrrl.northsky.social",
            "uri": "https://bsky.app/profile/foxgrrl.northsky.social"
        },
        "status": {
            "id": "1791355324200001225",
            "uri": "https://bsky.app/profile/foxgrrl.northsky.social/post/3mxbdtfyqac2z",
            "url": "https://bsky.app/profile/foxgrrl.northsky.social/post/3mxbdtfyqac2z",
            "vaak_bsky_uri": "at://did:plc:g6upn5vo6kbqffgtdo32hnoi/app.bsky.feed.post/3mxbdtfyqac2z",
            "content": "<p>reply</p>",
            "account": {
                "acct": "foxgrrl.northsky.social",
                "uri": "https://bsky.app/profile/foxgrrl.northsky.social"
            }
        }
    });
    let html = paint_notif_card(&row, "https://mkultra.monster/users/cmdr_nova");
    assert!(html.contains("data-uri=\"at://did:plc:g6upn5vo6kbqffgtdo32hnoi/app.bsky.feed.post/3mxbdtfyqac2z\""));
    assert!(html.contains("data-bsky-uri=\"at://did:plc:g6upn5vo6kbqffgtdo32hnoi/app.bsky.feed.post/3mxbdtfyqac2z\""));
}

#[test]
fn fediverse_quote_boost_actions_stay_on_the_quoting_post() {
    let row = json!({
        "id": "80",
        "type": "quote",
        "account": {
            "acct": "alice@example.test",
            "uri": "https://example.test/users/alice"
        },
        "status": {
            "id": "80",
            "uri": "https://example.test/users/alice/statuses/80",
            "url": "https://example.test/users/alice/statuses/80",
            "content": "<p>quoting you</p>",
            "account": {
                "acct": "alice@example.test",
                "uri": "https://example.test/users/alice"
            },
            "quote": {
                "id": "1",
                "uri": "https://labyrinth.zone/users/scooter/statuses/9",
                "url": "https://labyrinth.zone/users/scooter/statuses/9",
                "content": "<p>original</p>",
                "account": {
                    "acct": "scooter@labyrinth.zone",
                    "uri": "https://labyrinth.zone/users/scooter"
                }
            }
        }
    });
    let html = paint_notif_card(&row, "https://mkultra.monster/users/cmdr_nova");
    assert_eq!(
        html.matches("name=\"action\" value=\"reblog_status\"").count(),
        1,
        "only the quote-boost gets a boost action"
    );
    assert_eq!(
        html.matches("class=\"post-action-menu\"").count(),
        1,
        "only the quote-boost gets an overflow menu"
    );
    let nested_at = html
        .find("data-timeline-key=\"1\"")
        .expect("quoted post");
    let nested_end = html[nested_at..]
        .find("</article>")
        .map(|n| nested_at + n)
        .unwrap_or(html.len());
    let nested = &html[nested_at..nested_end];
    assert!(
        !nested.contains("tweet-actions") && !nested.contains("reblog_status"),
        "quoted post has no action bar"
    );
    assert!(html.contains("quoting you"));
    assert!(html.contains("original"), "quoted post stays visible");
    assert!(html.contains("https://labyrinth.zone/users/scooter"));
    assert!(!html.contains("Follow back"), "quote cards do not follow back");
}

fn follow_row(uri: &str, url: &str) -> Value {
    json!({
        "id": "1002001",
        "type": "follow",
        "created_at": "2026-10-06T12:00:00Z",
        "account": {
            "acct": "alice@example.test",
            "display_name": "Alice",
            "uri": uri,
            "url": url,
            "avatar": "https://example.test/a.webp"
        }
    })
}

#[test]
fn already_following_matches_aliases_and_bsky_dids() {
    let mut set = HashSet::new();
    remember_follow(&mut set, "https://example.test/users/alice");
    assert!(already_following(&set, "https://example.test/@alice"));
    assert!(already_following(&set, "https://example.test/users/alice/"));
    assert!(!already_following(&set, "https://example.test/users/bob"));

    let mut bsky = HashSet::new();
    remember_follow(&mut bsky, "did:plc:abc123");
    assert!(already_following(
        &bsky,
        "https://bsky.app/profile/did:plc:abc123"
    ));
    assert!(!already_following(
        &bsky,
        "https://bsky.app/profile/someone.bsky.social"
    ));

    let mut snow = HashSet::new();
    remember_follow(&mut snow, "https://mastodon.social/users/1168123");
    assert!(already_following(
        &snow,
        "https://mastodon.social/users/1168123"
    ));
    assert!(!already_following(&snow, "https://mastodon.social/@1168123"));
}

#[test]
fn new_follower_offers_follow_back() {
    let html = paint_notif_card_follows(
        &follow_row(
            "https://example.test/users/alice",
            "https://example.test/@alice",
        ),
        "https://mkultra.monster/users/cmdr_nova",
        &HashSet::new(),
    );
    assert!(html.contains("name=\"action\" value=\"follow_remote\""));
    assert!(html.contains("name=\"return_view\" value=\"mentions\""));
    assert!(
        html.contains("name=\"actor_id\" value=\"https://example.test/users/alice\"")
    );
    assert!(html.contains(">Follow back</button>"));
    assert!(html.contains(">Profile</a>"));
}

#[test]
fn web_profile_follow_posts_the_users_actor() {
    let html = paint_notif_card_follows(
        &follow_row("https://example.test/@alice", "https://example.test/@alice"),
        "https://mkultra.monster/users/cmdr_nova",
        &HashSet::new(),
    );
    assert!(
        html.contains("name=\"actor_id\" value=\"https://example.test/users/alice\"")
    );
}

#[test]
fn follow_back_hidden_when_already_following() {
    let mut set = HashSet::new();
    remember_follow(&mut set, "https://example.test/@alice");
    let html = paint_notif_card_follows(
        &follow_row(
            "https://example.test/users/alice",
            "https://example.test/@alice",
        ),
        "https://mkultra.monster/users/cmdr_nova",
        &set,
    );
    assert!(!html.contains("value=\"follow_remote\""));
    assert!(!html.contains("Follow back"));
    assert!(html.contains(">Profile</a>"));
    // The control stays: Following, click to unfollow (same form as the profile header).
    assert!(html.contains("name=\"action\" value=\"unfollow_remote\""));
    assert!(html.contains("name=\"actor_id\" value=\"https://example.test/users/alice\""));
    assert!(html.contains(">Following</button>"));
    assert!(html.contains("confirm('Unfollow this account?')"));
}

#[test]
fn bluesky_follow_back_hidden_when_did_is_followed() {
    let mut set = HashSet::new();
    remember_follow(&mut set, "did:plc:g6upn5vo6kbqffgtdo32hnoi");
    let html = paint_notif_card_follows(
        &follow_row(
            "https://bsky.app/profile/did:plc:g6upn5vo6kbqffgtdo32hnoi",
            "https://bsky.app/profile/foxgrrl.northsky.social",
        ),
        "https://mkultra.monster/users/cmdr_nova",
        &set,
    );
    assert!(!html.contains("Follow back"));
    assert!(html.contains(">Profile</a>"));
}

#[test]
fn mention_cards_do_not_offer_follow_back() {
    let row = json!({
        "id": "99",
        "type": "mention",
        "account": {
            "acct": "alice@example.test",
            "uri": "https://example.test/users/alice",
            "url": "https://example.test/@alice"
        },
        "status": {
            "id": "123",
            "uri": "https://mkultra.monster/users/you/notes/123",
            "url": "https://mkultra.monster/users/you/notes/123",
            "content": "<p>Hello</p>",
            "account": {"acct": "you", "uri": "https://mkultra.monster/users/you"}
        }
    });
    let html = paint_notif_card_follows(
        &row,
        "https://mkultra.monster/users/cmdr_nova",
        &HashSet::new(),
    );
    assert!(!html.contains("Follow back"));
    assert!(!html.contains("follow_remote"));
    // The header already links the author; no stray Profile button under the post.
    assert!(!html.contains(">Profile</a>"));
    assert!(html.contains("view=remote_profile"));
}

#[test]
fn does_not_offer_follow_back_to_self() {
    let html = paint_notif_card_follows(
        &follow_row(
            "https://mkultra.monster/users/cmdr_nova",
            "https://mkultra.monster/@cmdr_nova",
        ),
        "https://mkultra.monster/users/cmdr_nova/",
        &HashSet::new(),
    );
    assert!(!html.contains("Follow back"));
}

fn row(id: &str) -> Value {
    json!({"id": id, "type": "follow"})
}

#[test]
fn scroll_slice_keeps_rows_after_the_cursor() {
    let items = vec![row("30"), row("20"), row("10"), row("9"), row("8")];
    let page = full_page_after_cursor(&items, "20", 2).expect("full page");
    assert_eq!(
        page.iter().map(notif_id_digits).collect::<Vec<_>>(),
        vec!["10", "9", "8"]
    );
}

#[test]
fn scroll_slice_matches_digit_cursor_against_decorated_ids() {
    let items = vec![row("id:30"), row("id:20"), row("id:10")];
    let page = full_page_after_cursor(&items, "20", 1).expect("full page");
    assert_eq!(notif_id_digits(&page[0]), "10");
}

#[test]
fn scroll_slice_misses_when_the_cursor_is_absent() {
    let items = vec![row("30"), row("20"), row("10")];
    assert!(full_page_after_cursor(&items, "15", 1).is_none());
    assert!(items_after_cursor(&items, "15").is_none());
}

#[test]
fn scroll_slice_misses_a_short_tail() {
    let items = vec![row("30"), row("20"), row("10")];
    assert!(items_after_cursor(&items, "20").unwrap().len() == 1);
    assert!(full_page_after_cursor(&items, "20", 2).is_none());
}

#[test]
fn scroll_slice_excludes_the_cursor_row() {
    let items = vec![row("5"), row("4"), row("4"), row("3")];
    let tail = items_after_cursor(&items, "4").unwrap();
    assert_eq!(
        tail.iter().map(notif_id_digits).collect::<Vec<_>>(),
        vec!["4", "3"]
    );
}

#[test]
fn grouped_favourites_need_php_cards_before_any_lookup() {
    let rows = vec![
        fav("3", "a@ex", "https://ex/users/a", "https://mkultra.monster/users/you/notes/1"),
        fav("2", "b@ex", "https://ex/users/b", "https://mkultra.monster/users/you/notes/1"),
    ];
    assert!(page_needs_php_grouped_cards(&rows));
}

#[test]
fn distinct_statuses_stay_on_the_html_path() {
    let rows = vec![
        fav("3", "a@ex", "https://ex/users/a", "https://mkultra.monster/users/you/notes/1"),
        fav("2", "b@ex", "https://ex/users/b", "https://mkultra.monster/users/you/notes/2"),
    ];
    assert!(!page_needs_php_grouped_cards(&rows));
}

#[test]
fn warm_heads_are_tried_deepest_first() {
    assert_eq!(warm_head_limits(12), vec![40, 30, 20, 12]);
    assert_eq!(warm_head_limits(40), vec![40, 30, 20]);
}

#[test]
fn html_raw_selection_keeps_consumption_after_admission_removes_tail() {
    let mut page = raw_page(json!({"items": [row("30"), row("20"), row("10")]}), "fixture".into(), "exact-raw", 3, None, false).unwrap().unwrap();
    page.items.clear();
    assert_eq!(page.primary_count, 3);
    assert_eq!(page.next_max_id, "10");
}

#[test]
fn html_head_selection_requires_a_complete_raw_window() {
    let payload = json!({"items": [row("30"), row("20"), row("10")]});
    assert!(raw_page(payload.clone(), "fixture".into(), "max-raw", 2, Some("20"), true).unwrap().is_none());
    assert!(raw_page(payload.clone(), "fixture".into(), "max-raw", 1, Some("15"), true).unwrap().is_none());
    let page = raw_page(payload, "fixture".into(), "max-raw", 1, Some("20"), true).unwrap().unwrap();
    assert_eq!(page.next_max_id, "10");
    assert_eq!(page.primary_count, 1);
}

#[test]
fn html_exact_short_page_remains_authoritative() {
    let page = raw_page(json!({"items": [row("10")]}), "fixture".into(), "exact-raw", 12, None, false).unwrap().unwrap();
    assert_eq!(page.primary_count, 1);
    assert_eq!(page.next_max_id, "10");
    assert!(raw_page(json!({"items": [{"type": "follow"}]}), "fixture".into(), "exact-raw", 12, None, false).unwrap().is_none());
}

#[test]
fn followed_bluesky_handle_hides_follow_back() {
    let actor = "https://bsky.app/profile/meltheparadox.bsky.social";
    let mut set = HashSet::new();
    remember_follow(&mut set, "did:plc:lxe2vhjemjyuefyromy27sbq");
    let before = paint_notif_card_follows(&follow_row(actor, actor), "https://mkultra.monster/users/cmdr_nova", &set);
    assert!(before.contains(">Follow back</button>"), "DID alone cannot match a handle URL");
    remember_bsky_handle(&mut set, "MelTheParadox.bsky.social");
    assert!(already_following(&set, actor));
    let after = paint_notif_card_follows(&follow_row(actor, actor), "https://mkultra.monster/users/cmdr_nova", &set);
    assert!(!after.contains(">Follow back</button>"));
    assert!(after.contains(">Following</button>") && after.contains("value=\"unfollow_remote\""));
    let mut junk = HashSet::new();
    for bad in ["", "did:plc:abc", "nodot", "evil.test/../x", "a b.test"] {
        remember_bsky_handle(&mut junk, bad);
    }
    assert!(junk.is_empty());
}

#[test]
fn nostr_follower_follows_back_with_the_signer() {
    let pk = "a".repeat(64);
    let mut row = follow_row("nostr:npub1example", "https://njump.me/npub1example");
    row["account"]["vaak_nostr_pubkey"] = serde_json::json!(pk);
    row["account"]["vaak_nostr_can_follow"] = serde_json::json!(true);
    row["account"]["vaak_nostr_following"] = serde_json::json!(false);
    let html = paint_notif_card_follows(&row, "https://mkultra.monster/users/cmdr_nova", &HashSet::new());
    assert!(html.contains(&format!("data-nostr-act=\"follow\" data-nostr-target=\"{pk}\"")));
    assert!(html.contains(">Follow back</button>"));
    assert!(!html.contains("follow_remote"), "never a fediverse follow of an njump URL");

    row["account"]["vaak_nostr_following"] = serde_json::json!(true);
    let html = paint_notif_card_follows(&row, "https://mkultra.monster/users/cmdr_nova", &HashSet::new());
    assert!(html.contains("data-nostr-act=\"unfollow\""));
    assert!(html.contains(">Following</button>"));

    // No linked npub: nothing to sign with, and no fediverse form either.
    row["account"]["vaak_nostr_can_follow"] = serde_json::json!(false);
    let html = paint_notif_card_follows(&row, "https://mkultra.monster/users/cmdr_nova", &HashSet::new());
    assert!(!html.contains("data-nostr-act") && !html.contains("follow_remote"));
}

#[test]
fn bluesky_feed_like_says_feed_not_post() {
    assert_eq!(type_label("favourite", "https://bsky.app/profile/did:plc:abc/feed/anime"), "★ liked your feed");
    assert_eq!(type_label("reblog", "https://bsky.app/profile/a.bsky.social/lists/3k"), "🔁 boosted your list");
    assert_eq!(type_label("favourite", "https://bsky.app/starter-pack/did:plc:abc/3x"), "★ liked your starter pack");
    assert_eq!(type_label("favourite", "https://bsky.app/profile/a.bsky.social/post/3p"), "★ liked your post");
    assert_eq!(type_label("favourite", "https://mkultra.monster/users/a/statuses/1"), "★ liked your post");
}

#[test]
fn cold_database_page_caches_only_pages_an_exact_read_can_trust() {
    // Full page, or the true end of the list: an exact-key read infers the same has_more.
    assert!(super::db_page_cacheable(12, 12, true));
    assert!(super::db_page_cacheable(3, 12, false));
    // Short page with older rows behind a scan cap: a reread would call it the end.
    assert!(!super::db_page_cacheable(5, 12, true));
    let env = super::db_page_envelope(&[serde_json::json!({"id": "9"})], true, "9", 42);
    assert_eq!(env["source"], "vaak-worker-db");
    assert_eq!(env["ts"], 42);
    assert_eq!(env["has_more"], true);
    assert_eq!(env["next_cursor"], "9");
    assert_eq!(env["items"][0]["id"], "9");
}

#[test]
fn cards_carry_newest_id_and_like_group_for_live_merge() {
    let facts = super::GroupingFacts::default();
    let like = serde_json::json!({"id": "1796724180200000103", "type": "favourite", "status": {"uri": "https://mkultra.monster/users/v/notes/1"}});
    let out = super::tag_notif_card("<article class=\"tweet\">x</article>".into(), &like, &facts);
    assert_eq!(out, "<article data-notif-id=\"1796724180200000103\" data-notif-group=\"favourite:https://mkultra.monster/users/v/notes/1\" class=\"tweet\">x</article>");
    let mention = serde_json::json!({"id": "17967", "type": "mention"});
    assert_eq!(super::tag_notif_card("<article class=\"a\"></article>".into(), &mention, &facts), "<article data-notif-id=\"17967\" class=\"a\"></article>");
    let phyrian = serde_json::json!({"id": "phyrian-4", "type": "phyrian_request"});
    assert_eq!(super::tag_notif_card("<article class=\"a\"></article>".into(), &phyrian, &facts), "<article class=\"a\"></article>");
}
