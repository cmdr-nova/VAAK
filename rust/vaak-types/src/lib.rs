//! Shared shapes for the VAAK normalizer freeze contract.
//!
//! PHP fixtures under `api/fixtures/normalize/*/expected.json` are the source of
//! truth for the projected subset. Full Mastodon status JSON can grow here later
//! for Axum route ports.

pub mod bsky_delivery;
pub mod bsky_mirror;
pub mod bsky_segment_policy;
pub mod masto_status_key;
pub mod signal;
pub mod recommendation;

mod status;

pub use status::{
    MediaProjection, NormalizedAccount, NormalizedStatusProjection, StatusSource,
};

mod timeline;

pub mod emoji;

mod audience;

pub use audience::{visibility_badge_html, visibility_label};

mod list_add;

pub use list_add::{list_add_actor_ok, list_add_button_html};

pub use timeline::{check_value as check_timeline_status, MediaAttachment, Poll, PollOption, PreviewCard, Quote, TimelineStatus, REMOTE_POLL_ID_BASE};
