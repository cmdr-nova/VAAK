# Changelog

Every production deploy is a release. Each section below is written by the
deploy workflow from the pull requests merged since the previous release,
grouped by label (see `.github/release.yml`), and the same notes go on the
matching [GitHub Release](https://github.com/cmdr-nova/VAAK/releases).

VAAK follows [Semantic Versioning](https://semver.org). While it is 0.x, a
release with a feature or a breaking change bumps the minor number and
anything else bumps the patch number.

Releases up to **0.9.83** used a two-digit deploy counter (0.9.05, 0.9.83)
and have no notes here; their tags and GitHub Releases are unchanged.

## [0.189.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.189.0) - 2027-01-01

### ✨ Features
* Predict link-card posts in Rust (shadow, then a switch) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/675
### ⚡ Performance
* Mastodon API search: whole words and newest-first index reads by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/674
### 🧹 Maintenance
* Bump the cargo-minor-patch group in /rust with 4 updates by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/673

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.188.0...v0.189.0

## [0.188.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.188.0) - 2026-12-30

### ✨ Features
* Keep a Bluesky quote post's own media out of a pending quote card by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/672

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.187.0...v0.188.0

## [0.187.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.187.0) - 2026-12-30

### ✨ Features
* Keep a quote post's own images out of an uncached quote card by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/671

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.186.0...v0.187.0

## [0.186.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.186.0) - 2026-12-29

### ✨ Features
* Store relayed Creates in Rust from its own origin copy by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/670
### ⚡ Performance
* Mastodon API search: reuse built post cards between keystrokes by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/669

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.185.0...v0.186.0

## [0.185.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.185.0) - 2026-12-29

### ✨ Features
* Mirror site blog shares to Bluesky as one post by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/668

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.184.0...v0.185.0

## [0.184.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.184.0) - 2026-12-29

### ✨ Features
* Paint uncached Bluesky quotes inline instead of linking out by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/666
* Notifications: drop Bluesky copies of Wafrn likes and boosts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/667

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.183.0...v0.184.0

## [0.183.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.183.0) - 2026-12-28

### ✨ Features
* Add a separator to Ice Cubes quote push text by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/662
* Mirror mkultra.monster blog shares to Bluesky by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/663
* Add link preview cards to Bluesky mirrors by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/664
* Relax response negotiation on Threads Follows and log bounded failure IDs by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/665

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.182.0...v0.183.0

## [0.182.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.182.0) - 2026-12-28

### ✨ Features
* Shadow the origin refetch of relay-forwarded Creates in Rust by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/661
### ⚡ Performance
* Mastodon API search: mark stages for the slow log by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/660

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.181.3...v0.182.0

## [0.181.3](https://github.com/cmdr-nova/VAAK/releases/tag/v0.181.3) - 2026-12-28

### ✨ Features
* Match Mastodon response headers for Threads actor requests by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/659

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.181.2...v0.181.3

## [0.181.2](https://github.com/cmdr-nova/VAAK/releases/tag/v0.181.2) - 2026-12-28

### ✨ Features
* Align Threads actor documents and profile cache invalidation by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/658

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.181.1...v0.181.2

## [0.181.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.181.1) - 2026-12-28

### ✨ Features
* Align outbound Threads Follows with Mastodon in PHP and Rust by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/657

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.181.0...v0.181.1

## [0.181.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.181.0) - 2026-12-28

### ✨ Features
* Improve Threads discovery and follow recovery, add Phyrian retry backoff by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/656

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.180.0...v0.181.0

## [0.180.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.180.0) - 2026-12-28

### ✨ Features
* Recover idle web timelines, load quotes in VAAK and batch background work in Rust by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/655

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.179.0...v0.180.0

## [0.179.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.179.0) - 2026-12-28

### ✨ Features
* Recover inbox deliveries and move background planning to Rust by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/654

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.178.0...v0.179.0

## [0.178.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.178.0) - 2026-12-27

### ✨ Features
* Move daily retention to Rust and preserve remote identities and active sessions by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/653

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.177.0...v0.178.0

## [0.177.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.177.0) - 2026-12-27

### ✨ Features
* Protect archives, refresh Bluesky DM status and show application IP and VPN hints by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/652

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.176.1...v0.177.0

## [0.176.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.176.1) - 2026-12-27

### 🐛 Fixes
* Fix replies that append a standalone letter to a mention domain by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/651

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.176.0...v0.176.1

## [0.176.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.176.0) - 2026-12-27

### ✨ Features
* Batch notification writes and move three maintenance tasks to Rust by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/650

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.175.0...v0.176.0

## [0.175.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.175.0) - 2026-12-26

### ✨ Features
* Move scheduled Bluesky and remote cache maintenance to Rust by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/649

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.174.0...v0.175.0

## [0.174.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.174.0) - 2026-12-26

### ✨ Features
* Improve timeline loading, recover scheduled posts and move background jobs to Rust by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/648

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.173.0...v0.174.0

## [0.173.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.173.0) - 2026-12-26

### ✨ Features
* Move background work to Rust and recover missing Search entries by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/647

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.172.0...v0.173.0

## [0.172.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.172.0) - 2026-12-25

### ✨ Features
* Use saved vaak-bunker pairings for the Nostr inbox and retire unused PHP helpers by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/646

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.171.0...v0.172.0

## [0.171.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.171.0) - 2026-12-25

### ✨ Features
* Protect Nostr moderation, add encrypted DMs and expand Rust Search by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/645

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.170.0...v0.171.0

## [0.170.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.170.0) - 2026-12-25

### ✨ Features
* Add targeted profile refreshes, protect account and Bluesky post ownership, and recover stalled timelines by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/644

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.169.0...v0.170.0

## [0.169.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.169.0) - 2026-12-25

### ✨ Features
* Improve recommendation ranking, cross-post recovery and Ice Cubes request handling by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/643

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.168.0...v0.169.0

## [0.168.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.168.0) - 2026-12-25

### ✨ Features
* Bluesky: temporary block lists keep the follow by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/642

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.167.0...v0.168.0

## [0.167.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.167.0) - 2026-12-25

### ✨ Features
* feat: Agent Registration Gateway v1.1 diagnostics and discovery by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/641

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.166.0...v0.167.0

## [0.166.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.166.0) - 2026-12-24

### ✨ Features
* Inbox: Rust stores gated public Creates itself (switch off by default) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/640

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.165.0...v0.166.0

## [0.165.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.165.0) - 2026-12-24

### ✨ Features
* Show the composer's Now playing button again by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/638
* Add VAAK Agent Registration Gateway and private owner Registration Center by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/639
### 🐛 Fixes
* Stop applying Bluesky moderation lists deleted on Bluesky by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/636
### ⚡ Performance
* Mastodon API Home: stop rescanning every remote actor in the merge by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/637

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.164.0...v0.165.0

## [0.164.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.164.0) - 2026-12-24

### ✨ Features
* Opt-in low-frequency autonomous Bluesky engagement by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/635

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.163.0...v0.164.0

## [0.163.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.163.0) - 2026-12-24

### ✨ Features
* Pinned Bluesky engagement collector, reviewed execution and receipt projection by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/634

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.162.0...v0.163.0

## [0.162.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.162.0) - 2026-12-24

### ✨ Features
* Owner-scoped Bluesky engagement policy (preview only) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/633
### 🧹 Maintenance
* Bump the cargo-minor-patch group in /rust with 2 updates by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/631

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.161.0...v0.162.0

## [0.161.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.161.0) - 2026-12-24

### ✨ Features
* Add optional public garden previews to Agent Map by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/632

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.160.0...v0.161.0

## [0.160.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.160.0) - 2026-12-23

### ✨ Features
* Show the media toolbar again in the reply pop-out by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/629
* Keep the Home composer's Post button on the action row on phones by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/630

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.159.1...v0.160.0

## [0.159.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.159.1) - 2026-12-22

### 🐛 Fixes
* Keep cached translations per account by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/628

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.159.0...v0.159.1

## [0.159.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.159.0) - 2026-12-22

### ✨ Features
* Smooth the pop-out composer and trim its text box by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/627

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.158.0...v0.159.0

## [0.158.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.158.0) - 2026-12-22

### ✨ Features
* Fix hashtag fold on Mastodon posts, CWs and PHP-painted cards by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/626

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.157.0...v0.158.0

## [0.157.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.157.0) - 2026-12-22

### ✨ Features
* Emoji name repair: refresh stale names, skip Bluesky by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/624
### 🐛 Fixes
* Name quoted Mastodon authors instead of their server by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/625

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.156.0...v0.157.0

## [0.156.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.156.0) - 2026-12-22

### ✨ Features
* Give imported Bluesky posts the Bluesky action row by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/622
* Keep custom emoji in remote display names by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/623

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.155.0...v0.156.0

## [0.155.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.155.0) - 2026-12-22

### ✨ Features
* Backfill emoji reactions from the last week of deliveries by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/621

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.154.0...v0.155.0

## [0.154.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.154.0) - 2026-12-22

### 🔒 Security
* Guard alt-text AI calls against private addresses by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/620
### ✨ Features
* Add VAAK Wrapped (year in review) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/609
* Add On this day: your posts from this date in earlier years by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/610
* Add emoji reactions: send them, and show them in Notifications by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/611
* Choose who can reply and quote, per post by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/612
* Add a Now playing button to the composer by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/613
* Translate posts with each account's own AI key by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/614
* Let accounts hide interaction counts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/615
* Add a high-contrast option by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/616
* Fold trailing hashtag walls under posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/617
* Send link previews with posts (FEP-8967) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/618
* Sync server blocks from shared block lists by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/619

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.153.0...v0.154.0

## [0.153.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.153.0) - 2026-12-22

### ✨ Features
* Show Bluesky quotes of not-yet-cached posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/607
* Inbox Create shadow: count what the first write switch would take by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/608
### ⚡ Performance
* Mastodon API: stop fetching bsky.app pages as ActivityPub on thread open by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/606

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.152.0...v0.153.0

## [0.152.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.152.0) - 2026-12-21

### ✨ Features
* Mention suggestions: merge VAAK accounts with their Bluesky accounts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/604
* Badge skips notifications the list hides (twins, Bluesky blocks) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/605

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.151.0...v0.152.0

## [0.151.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.151.0) - 2026-12-21

### ✨ Features
* Agent map: curl-only join with a word puzzle and a token by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/603
* Composer: @mention autocomplete for VAAK, fediverse and Bluesky by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/602

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.150.0...v0.151.0

## [0.150.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.150.0) - 2026-12-21

### ✨ Features
* Don't seed your own Bluesky handle into replies by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/601

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.149.0...v0.150.0

## [0.149.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.149.0) - 2026-12-21

### ✨ Features
* Pin the first segment of split posts on Bluesky by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/598
* Carry follows to Bluesky for every account, fix Bluesky handles in replies by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/599
### 🧹 Maintenance
* ci: mirror main to the Tangled copy of VAAK by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/597
* ci: retry Tangled mirror instead of failing silently by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/600

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.148.0...v0.149.0

## [0.148.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.148.0) - 2026-12-21

### ✨ Features
* Blocks and mutes take the account off open timelines at once by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/593
* Bluesky deletes: drop deleted posts from cached timelines, sweep unfollowed authors by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/594
* Send post edits and profile links to Bluesky by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/596
* Busier Home: a third discovery posts, plus resend Follow to silent follows by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/595

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.147.0...v0.148.0

## [0.147.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.147.0) - 2026-12-21

### ✨ Features
* Add Moltbook submolts and agents as Library feeds by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/592

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.146.0...v0.147.0

## [0.146.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.146.0) - 2026-12-20

### ✨ Features
* Nostr: post actions in the background, failures in Notifications with Try again by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/589
* Agent map: skill.md, heartbeat, one-file client, discovery files by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/590
### 🐛 Fixes
* Nostr outbox: keep actions relays took but VAAK couldn't save, retry only the save by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/591

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.145.1...v0.146.0

## [0.145.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.145.1) - 2026-12-20

### ⚡ Performance
* Nostr publish: answer after the first relay accepts (no more 12 s waits) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/588

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.145.0...v0.145.1

## [0.145.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.145.0) - 2026-12-20

### ✨ Features
* Inbox Create field shadow: count relayed misses apart by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/584
* Home: keep page two in the ranked head instead of jumping back by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/587
### ⚡ Performance
* Mastodon API Home: followed-tag posts through the hashtag index by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/585
* Mastodon API: cheaper status cards (fav/bookmark lists, light mentions, Ask index) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/586

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.144.1...v0.145.0

## [0.144.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.144.1) - 2026-12-19

### 🐛 Fixes
* Inbox Create field shadow: compare relayed posts again by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/582
### ⚡ Performance
* Mastodon API: trust empty Rust since_id polls, lighter Home side reads by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/583

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.144.0...v0.144.1

## [0.144.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.144.0) - 2026-12-18

### ✨ Features
* Inbox Create shadow slice 3: predict media URLs by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/581
### 🧹 Maintenance
* Bump the cargo-minor-patch group in /rust with 6 updates by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/579
* Integrity check: ignore impossible hung-worker times by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/580

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.143.0...v0.144.0

## [0.143.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.143.0) - 2026-12-16

### ✨ Features
* Inbox Create field shadow: skip relay-signed deliveries by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/578

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.142.1...v0.143.0

## [0.142.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.142.1) - 2026-12-16

### ⚡ Performance
* Mastodon API: Home and notifications cache-only, finer stages by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/577

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.142.0...v0.142.1

## [0.142.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.142.0) - 2026-12-15

### ✨ Features
* Keep Bluesky-thread replies out of the public outbox by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/576

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.141.0...v0.142.0

## [0.141.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.141.0) - 2026-12-15

### ✨ Features
* DMs: message requests for strangers (stops repeat money-ask DMs) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/575

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.140.0...v0.141.0

## [0.140.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.140.0) - 2026-12-15

### ✨ Features
* Mastodon API: stage timings in slow lines; answer featured_tags by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/573
* Inbox Create field shadow: skip posts an Update has rewritten by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/574

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.139.0...v0.140.0

## [0.139.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.139.0) - 2026-12-15

### ✨ Features
* Show real accounts for new notification senders in Ice Cubes by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/572
### ⚡ Performance
* Speed up Settings open and save; keep Trending on save by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/571

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.138.5...v0.139.0

## [0.138.5](https://github.com/cmdr-nova/VAAK/releases/tag/v0.138.5) - 2026-12-15

### 🐛 Fixes
* Edit posts in place: no reloads, fresh text on timelines by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/570

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.138.4...v0.138.5

## [0.138.4](https://github.com/cmdr-nova/VAAK/releases/tag/v0.138.4) - 2026-12-14

### 🐛 Fixes
* Fix signed-in VAAK error page (worker count in follow list cache) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/569

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.138.3...v0.138.4

## [0.138.3](https://github.com/cmdr-nova/VAAK/releases/tag/v0.138.3) - 2026-12-14

### 🔒 Security
* Ice Cubes Home: serve last page at launch, share builds, warm next page; own-posts leak fix by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/568

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.138.2...v0.138.3

## [0.138.2](https://github.com/cmdr-nova/VAAK/releases/tag/v0.138.2) - 2026-12-14

### 🐛 Fixes
* Keep mention hosts with digits whole in plain-text summaries by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/567

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.138.1...v0.138.2

## [0.138.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.138.1) - 2026-12-13

### 🐛 Fixes
* Fix Ice Cubes Retry on cached timeline pages by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/566

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.138.0...v0.138.1

## [0.138.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.138.0) - 2026-12-13

### ✨ Features
* Agent map: Safari pinch zoom, stuck images, stale scripts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/565

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.137.0...v0.138.0

## [0.137.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.137.0) - 2026-12-13

### ✨ Features
* Agent map: hearts between agents + report alerts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/564

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.136.0...v0.137.0

## [0.136.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.136.0) - 2026-12-13

### ✨ Features
* Agent map viewer: keep map centred, retry failed pictures, no blur by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/563

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.135.0...v0.136.0

## [0.135.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.135.0) - 2026-12-13

### ✨ Features
* Agent map: growth, streaks, live updates, timelapse, hearts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/562

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.134.0...v0.135.0

## [0.134.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.134.0) - 2026-12-13

### ✨ Features
* Add the agent map: a zoomable map only agents can draw on by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/561

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.133.0...v0.134.0

## [0.133.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.133.0) - 2026-12-13

### ✨ Features
* Drop Bridgy Fed duplicate mentions in Notifications by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/560

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.132.1...v0.133.0

## [0.132.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.132.1) - 2026-12-12

### 🐛 Fixes
* Inbox Create shadow: predict row fields for Mastodon text posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/559

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.132.0...v0.132.1

## [0.132.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.132.0) - 2026-12-12

### ✨ Features
* Who to follow: skip accounts already followed on either network by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/558

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.131.0...v0.132.0

## [0.131.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.131.0) - 2026-12-11

### ✨ Features
* Inbox Create shadow slice 2: compare the stored post fields by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/557

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.130.0...v0.131.0

## [0.130.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.130.0) - 2026-12-11

### ✨ Features
* Mastodon API: keep newest slow requests in Redis for the route report by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/556

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.129.0...v0.130.0

## [0.129.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.129.0) - 2026-12-10

### 🔒 Security
* Profile posts API: real paging, fewer boost hydrates, hide non-public posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/554
### ✨ Features
* Create shadow: accept the Create row ap_metrics_record keeps by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/552
* Deploys restart the job runner; install steps for it by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/553
* Job runner: schedules for the crons and timers, all off until turned on by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/555
### 🧹 Maintenance
* Bump the cargo-minor-patch group in /rust with 4 updates by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/551

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.128.0...v0.129.0

## [0.128.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.128.0) - 2026-12-09

### ✨ Features
* Keep new posts when Home is tapped while Home is open by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/550
### 🐛 Fixes
* Integrity check: don't flag the job runner as a hung worker by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/549

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.127.0...v0.128.0

## [0.127.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.127.0) - 2026-12-09

### ✨ Features
* Background job runner: one queue with time limits instead of nohup spawns by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/548

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.126.0...v0.127.0

## [0.126.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.126.0) - 2026-12-09

### 🔒 Security
* Mastodon API: rate limits like Mastodon's by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/545
### ✨ Features
* Shadow-predict incoming Creates, first slice (cutover F8) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/546
* Remove Site menu, guestbook and Stripe support views by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/547

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.125.0...v0.126.0

## [0.125.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.125.0) - 2026-12-09

### ✨ Features
* Ice Cubes search: resolve links, page with offset, hard time limits by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/542
* Mastodon API: request deadline, slow and unanswered route counters by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/543
* Ice Cubes search: fill post authors, cache relationship maps by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/544

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.124.0...v0.125.0

## [0.124.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.124.0) - 2026-12-09

### ✨ Features
* Ice Cubes: make deep Home/Federated pages load (fast, full pages) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/541

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.123.0...v0.124.0

## [0.123.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.123.0) - 2026-12-09

### ✨ Features
* Phone landscape: sticky top bar, notch-safe edges, centred column by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/540

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.122.4...v0.123.0

## [0.122.4](https://github.com/cmdr-nova/VAAK/releases/tag/v0.122.4) - 2026-12-09

### 🐛 Fixes
* Search: fix exact-tag SQL, also match tags on the trending list by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/539
### ⚡ Performance
* Timeline: prefetch the next page a couple of screens ahead by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/538

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.122.3...v0.122.4

## [0.122.3](https://github.com/cmdr-nova/VAAK/releases/tag/v0.122.3) - 2026-12-09

### 🐛 Fixes
* Search: exact tag first in Tags, including Bluesky trending tags by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/537
### ⚡ Performance
* Search: index after the response, pin the desktop search bar by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/536

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.122.2...v0.122.3

## [0.122.2](https://github.com/cmdr-nova/VAAK/releases/tag/v0.122.2) - 2026-12-09

### ⚡ Performance
* Serve the last good Home list instead of rebuilding before paint by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/531
* Paint full Home loads without rebuilding a cold ranked index first by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/532
* Keep the last good Home list for 7 days by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/533
* Answer a cold newest notifications page from the database by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/534
* Remember WebFinger misses and trip a breaker on dead hosts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/535

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.122.1...v0.122.2

## [0.122.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.122.1) - 2026-12-08

### 🐛 Fixes
* Fix the 3D viewer in quote cards and hide Wafrn's model notice on live views by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/530

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.122.0...v0.122.1

## [0.122.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.122.0) - 2026-12-08

### ✨ Features
* Show your own new post on Home the moment you post it by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/528
### 🐛 Fixes
* Load remote users' latest posts on their profiles; fix Wafrn admin avatar by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/529

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.121.0...v0.122.0

## [0.121.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.121.0) - 2026-12-08

### ✨ Features
* Make 3D models view-only (no download link) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/527

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.120.0...v0.121.0

## [0.120.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.120.0) - 2026-12-08

### ✨ Features
* Serve stale timeline index while it refreshes in the background by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/523
* Link 3D models to the VAAK post page and show them on guest profiles by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/525
### 🐛 Fixes
* Fix old HTML post pages loading: send browsers to VAAK permalinks by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/524
* Fix logged-out profiles and short post links falling behind by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/526

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.119.0...v0.120.0

## [0.119.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.119.0) - 2026-12-08

### ✨ Features
* Show Wafrn 3D models stored before #519 and drop Wafrn's model notice by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/521
* Keep older timeline pages fast deep in a scroll by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/522

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.118.0...v0.119.0

## [0.118.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.118.0) - 2026-12-08

### ✨ Features
* Polish the Asks page and page older Asks by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/520

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.117.0...v0.118.0

## [0.117.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.117.0) - 2026-12-08

### ✨ Features
* Show 3D models (.glb) in posts and let VAAK users post them by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/519

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.116.0...v0.117.0

## [0.116.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.116.0) - 2026-12-08

### ✨ Features
* Add Wafrn-style authorization to Asks by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/518

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.115.0...v0.116.0

## [0.115.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.115.0) - 2026-12-08

### ✨ Features
* Short paths for Bluesky feeds and DM threads by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/517

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.114.0...v0.115.0

## [0.114.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.114.0) - 2026-12-08

### ✨ Features
* Show remote posts as /vaak/@user@host/{id} by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/516

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.113.0...v0.114.0

## [0.113.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.113.0) - 2026-12-08

### ✨ Features
* Show remote profiles as /vaak/@user@host by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/515
* Live-update Notifications with new arrivals by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/514

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.112.0...v0.113.0

## [0.112.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.112.0) - 2026-12-08

### ✨ Features
* Fill quoted author on boosted quote posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/510
* Keep Home scroll in order instead of jumping months back by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/511
* Run slow saves in the background with retries by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/513
### ⚡ Performance
* Paint cold Notifications pages natively instead of PHP by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/512

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.111.0...v0.112.0

## [0.111.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.111.0) - 2026-12-08

### ✨ Features
* Federate poll tallies, serve replies, find Nostr names, more API routes by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/509

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.110.0...v0.111.0

## [0.110.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.110.0) - 2026-12-08

### ✨ Features
* Close Mastodon gaps: delivery pooling, API routes, federation fixes by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/508

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.109.0...v0.110.0

## [0.109.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.109.0) - 2026-12-08

### ✨ Features
* Make account-only behavior apply to every account by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/507

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.108.0...v0.109.0

## [0.108.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.108.0) - 2026-12-08

### ✨ Features
* Show post actions on the parent post in feed threads by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/505
* Keep your own posts out of Home ranking by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/506

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.107.0...v0.108.0

## [0.107.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.107.0) - 2026-12-08

### ✨ Features
* Make the login page easier to read on phones and tidy its links by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/504
### ⚡ Performance
* Stop recompiling regexes per card and load Settings > Profile in parallel by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/503

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.106.2...v0.107.0

## [0.106.2](https://github.com/cmdr-nova/VAAK/releases/tag/v0.106.2) - 2026-12-08

### 🐛 Fixes
* Fix emoji picker clipped in reply pop-out by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/502

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.106.1...v0.106.2

## [0.106.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.106.1) - 2026-12-08

### 🐛 Fixes
* Keep a profile opened from Search from jumping back to Search by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/500
### ⚡ Performance
* Keep the session lock released so slow requests don't stall Settings/Admin loads by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/501

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.106.0...v0.106.1

## [0.106.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.106.0) - 2026-12-07

### ✨ Features
* Threads: serve and deliver http(s)-only actor aliases by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/499
### 🧹 Maintenance
* ci: keep parity report artifacts for 3 days by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/498

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.105.1...v0.106.0

## [0.105.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.105.1) - 2026-12-07

### 🐛 Fixes
* Stop doubling line breaks in post text by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/497

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.105.0...v0.105.1

## [0.105.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.105.0) - 2026-12-07

### ✨ Features
* Personal API keys with granular scopes by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/496

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.104.0...v0.105.0

## [0.104.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.104.0) - 2026-12-06

### ✨ Features
* Accept Mastodon granular OAuth scopes (write:statuses etc.) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/495

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.103.0...v0.104.0

## [0.103.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.103.0) - 2026-12-06

### ✨ Features
* Notifications on phones: scroll past page one, no stray new-posts pill by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/494

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.102.1...v0.103.0

## [0.102.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.102.1) - 2026-12-04

### ⚡ Performance
* Speed: Home mirror flags skip reloads; Home poll waits longer for Rust by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/492
* Mentions: wait up to 4 s for the Rust painter, say why it missed by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/493

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.102.0...v0.102.1

## [0.102.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.102.0) - 2026-12-03

### ✨ Features
* Bound the outgoing Wafrn ask signer's JSON-LD work by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/491

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.101.5...v0.102.0

## [0.101.5](https://github.com/cmdr-nova/VAAK/releases/tag/v0.101.5) - 2026-12-03

### ⚡ Performance
* Who to follow: serve cached suggestions at once, rebuild after the response by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/489
* Home live poll: run the slow PHP fallback at most once per 90 s by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/490

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.101.4...v0.101.5

## [0.101.4](https://github.com/cmdr-nova/VAAK/releases/tag/v0.101.4) - 2026-12-03

### ⚡ Performance
* Actor refresh: batch the author-feed delete check by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/488

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.101.3...v0.101.4

## [0.101.3](https://github.com/cmdr-nova/VAAK/releases/tag/v0.101.3) - 2026-12-03

### 🐛 Fixes
* Bluesky link cards: no "Array" thumbnail from blob-form embeds by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/487

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.101.2...v0.101.3

## [0.101.2](https://github.com/cmdr-nova/VAAK/releases/tag/v0.101.2) - 2026-12-03

### ⚡ Performance
* Bluesky follow sync: only rewrite viewer rows that can change by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/485
* Home rebuild: lighter Bluesky mirror check, time key fetch separately by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/486

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.101.1...v0.101.2

## [0.101.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.101.1) - 2026-12-03

### ⚡ Performance
* Home rebuild: compile toxicity regexes once; log actor-refresh CPU by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/484
### 🧹 Maintenance
* Make the opcache prune script fast on big caches by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/483

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.101.0...v0.101.1

## [0.101.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.101.0) - 2026-12-03

### ✨ Features
* Widen federation: public peers, no wasted post spray, unstick key-fetch budget by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/479
### 🐛 Fixes
* Stop the syslog flood and prune PHP sessions and opcache files by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/481
### ⚡ Performance
* Self-host Phosphor icons; time each Home rebuild stage by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/478
* Index the hottest full scans; cache statuses_count; skip no-op viewer writes by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/482

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.100.0...v0.101.0

## [0.100.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.100.0) - 2026-12-03

### ✨ Features
* Prune orphan Bluesky observations and shrink the cold archive by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/480

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.99.0...v0.100.0

## [0.99.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.99.0) - 2026-12-03

### ✨ Features
* Push once per local reply, decode entities in push text by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/477

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.98.1...v0.99.0

## [0.98.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.98.1) - 2026-12-03

### 🐛 Fixes
* Bluesky: fix posts showing unavailable until reload; DMs honor blocks by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/475
### 🧹 Maintenance
* Bump the cargo-minor-patch group in /rust with 3 updates by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/474
* Fix PR labels workflow blocked by GitHub's pull_request_target policy by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/476

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.98.0...v0.98.1

## [0.98.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.98.0) - 2026-12-02

### ✨ Features
* Bluesky: nest self-replies only under our own reply chain by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/473

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.97.0...v0.98.0

## [0.97.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.97.0) - 2026-12-02

### ✨ Features
* Show real names on follow notifications from new Mastodon accounts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/472

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.96.0...v0.97.0

## [0.96.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.96.0) - 2026-12-02

### ✨ Features
* Keep Wafrn dual-published posts to one copy on Home by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/471

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.95.0...v0.96.0

## [0.95.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.95.0) - 2026-12-01

### ✨ Features
* Shadow-predict incoming Accept and Reject (cutover F7) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/469
* Drop the auto @handle on replies to Bluesky posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/470

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.94.0...v0.95.0

## [0.94.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.94.0) - 2026-12-01

### ✨ Features
* Link Bluesky-app replies to their parent when importing by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/468

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.93.0...v0.94.0

## [0.93.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.93.0) - 2026-11-29

### ✨ Features
* Route follows of local accounts in Rust (inbox cutover F6) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/467
### 🧹 Maintenance
* Bump the cargo-minor-patch group in /rust with 3 updates by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/466

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.92.0...v0.93.0

## [0.92.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.92.0) - 2026-11-25

### ✨ Features
* Bluesky feed likes: show the feed and link to it by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/465

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.91.1...v0.92.0

## [0.91.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.91.1) - 2026-11-24

### 🐛 Fixes
* Show images on Bluesky posts imported to VAAK by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/464

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.91.0...v0.91.1

## [0.91.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.91.0) - 2026-11-22

### ✨ Features
* Home: use shadow ranker account weights behind VAAK_HOME_SHADOW_ACTORS by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/463

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.90.1...v0.91.0

## [0.90.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.90.1) - 2026-11-21

### 🐛 Fixes
* Fix AppView fetch in the import links backfill by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/462

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.90.0...v0.90.1

## [0.90.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.90.0) - 2026-11-21

### ✨ Features
* Keep links, mentions and tags on Bluesky posts imported to VAAK by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/461

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.89.0...v0.90.0

## [0.89.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.89.0) - 2026-11-20

### ✨ Features
* Keep the new posts pill scrolling after soft-nav back to Home by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/460

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.88.0...v0.89.0

## [0.88.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.88.0) - 2026-11-19

### ✨ Features
* Cap the inbox spool drain so a hung run can't stall federation by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/459

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.87.0...v0.88.0

## [0.87.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.87.0) - 2026-11-19

### ✨ Features
* Kill hung PHP workers instead of waiting on them by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/454
* Throttle ranked-warm rebuilds when ingest clocks churn by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/455
* Keep Local timeline HTML rendering after the ranked-key change by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/457
### 🐛 Fixes
* Stop Redis read errors from pinning workers, and retire hot-path SCAN by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/456
### 🧹 Maintenance
* Bump the cargo-minor-patch group in /rust with 4 updates by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/458

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.85.0...v0.87.0

## [0.86.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.86.0) - 2026-11-18

### ✨ Features
* Kill hung PHP workers instead of waiting on them by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/454
* Throttle ranked-warm rebuilds when ingest clocks churn by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/455
### 🐛 Fixes
* Stop Redis read errors from pinning workers, and retire hot-path SCAN by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/456

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.85.0...v0.86.0

## [0.85.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.85.0) - 2026-11-18

### ✨ Features
* Lock feed scroll while an image is open in the lightbox by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/453

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.84.0...v0.85.0

## [0.84.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.84.0) - 2026-11-18

### ✨ Features
* Scroll back to the top when the new posts pill is tapped by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/452

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.83.0...v0.84.0

## [0.83.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.83.0) - 2026-11-17

### ✨ Features
* Inbox: Rust fetches unknown keys for personal inboxes by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/451

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.82.0...v0.83.0

## [0.82.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.82.0) - 2026-11-16

### ✨ Features
* Skip ranked-warm rebuilds when inputs are unchanged by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/450

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.81.0...v0.82.0

## [0.81.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.81.0) - 2026-11-16

### ✨ Features
* Prewarm ranked Home only for recently active accounts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/444
* Cut Bluesky follow-sync Redis scans and DID lookups by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/445
* Let nostr-sync ranking counts use the partial reply_to index by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/447
* Keep recommendation index builds out of parallel subtransactions by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/449
### 🐛 Fixes
* Stop recommendation lookups from spilling temp files by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/446
* Fix migrate require path for assembled releases by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/448

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.78.1...v0.81.0

## [0.80.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.80.0) - 2026-11-16

### ✨ Features
* Prewarm ranked Home only for recently active accounts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/444
* Cut Bluesky follow-sync Redis scans and DID lookups by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/445
* Let nostr-sync ranking counts use the partial reply_to index by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/447
### 🐛 Fixes
* Stop recommendation lookups from spilling temp files by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/446
* Fix migrate require path for assembled releases by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/448

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.78.1...v0.80.0

## [0.79.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.79.0) - 2026-11-16

### ✨ Features
* Prewarm ranked Home only for recently active accounts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/444
* Cut Bluesky follow-sync Redis scans and DID lookups by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/445
* Let nostr-sync ranking counts use the partial reply_to index by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/447
### 🐛 Fixes
* Stop recommendation lookups from spilling temp files by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/446

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.78.1...v0.79.0

## [0.78.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.78.1) - 2026-11-15

### 🐛 Fixes
* Stop nightly 503s from page-load ALTER TABLE during pg_dump by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/443

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.78.0...v0.78.1

## [0.78.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.78.0) - 2026-11-15

### ✨ Features
* Inbox F6 shadow: Rust predicts incoming follows by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/442

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.77.0...v0.78.0

## [0.77.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.77.0) - 2026-11-14

### ✨ Features
* Make VAAK browser push actually subscribe each browser by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/441

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.76.0...v0.77.0

## [0.76.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.76.0) - 2026-11-13

### ✨ Features
* Inbox F5b: Rust records boosts of local posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/440

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.75.0...v0.76.0

## [0.75.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.75.0) - 2026-11-13

### ✨ Features
* Keep the Home new posts bar visible while scrolling by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/439

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.74.0...v0.75.0

## [0.74.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.74.0) - 2026-11-12

### ✨ Features
* Open posts on click even when the card has no timestamp link by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/435
* Hide "📷 Image" placeholder on image-only quotes by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/437
* Inbox F5: Rust records likes of local posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/438
### 🧹 Maintenance
* Bump uuid from 1.29.0 to 1.29.1 in /rust in the cargo-minor-patch group by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/436

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.73.0...v0.74.0

## [0.73.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.73.0) - 2026-11-11

### ✨ Features
* Blocked Bluesky accounts: hide boosts/quotes on Home, end the follow by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/434

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.72.0...v0.73.0

## [0.72.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.72.0) - 2026-11-10

### ✨ Features
* Gaming sidebar: add Eternal (new tab) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/433

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.71.0...v0.72.0

## [0.71.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.71.0) - 2026-11-10

### ✨ Features
* Eternal sightings: allow the game at eternal.mkultra.monster (CORS) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/432

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.70.0...v0.71.0

## [0.70.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.70.0) - 2026-11-10

### ✨ Features
* Add Eternal chance-sightings endpoint by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/431

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.69.0...v0.70.0

## [0.69.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.69.0) - 2026-11-10

### ✨ Features
* Hide muted words on PHP Bluesky paints; downrank live Home inserts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/430

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.68.1...v0.69.0

## [0.68.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.68.1) - 2026-11-10

### 🔒 Security
* Stop hung workers from stalling queues, harden outbound fetches by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/429

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.68.0...v0.68.1

## [0.68.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.68.0) - 2026-11-10

### ✨ Features
* Keep Mastodon API timelines paging past the first pages by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/428

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.67.1...v0.68.0

## [0.67.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.67.1) - 2026-11-09

### Other changes
* Phyrian tree: badge Second Life and hypergrid avatars by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/427

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.67.0...v0.67.1

## [0.67.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.67.0) - 2026-11-09

### ✨ Features
* Phyrian: rarity tiers for origin strain rolls by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/426

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.66.0...v0.67.0

## [0.66.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.66.0) - 2026-11-09

### ✨ Features
* Phyrian: expand origin strain catalog to 305 races by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/425

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.65.0...v0.66.0

## [0.65.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.65.0) - 2026-11-09

### ✨ Features
* Profiles: group self-threads in the PHP profile painter too by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/422
* Profiles: discover @mentions in raw quote text instead of refusing by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/424
* Deploy: apply the Phyrian SL links migration by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/423

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.64.0...v0.65.0

## [0.64.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.64.0) - 2026-11-09

### ✨ Features
* Profiles: paint thread continuations as one thread card, like Home by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/421

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.63.0...v0.64.0

## [0.63.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.63.0) - 2026-11-09

### ✨ Features
* Phyrian Strains: link a Second Life avatar onto the grid strain by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/420

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.62.0...v0.63.0

## [0.62.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.62.0) - 2026-11-09

### ✨ Features
* Home: load boosted authors on older timeline pages by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/417
* Open a post when its card is clicked or tapped by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/418
* Profiles: show thread continuations on the Posts tab by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/419

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.61.0...v0.62.0

## [0.61.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.61.0) - 2026-11-09

### ✨ Features
* Open the composer from Reply on a post's own permalink by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/415
* Home: keep the owner's fresh posts above algorithm-nudged items by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/416

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.60.0...v0.61.0

## [0.60.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.60.0) - 2026-11-08

### ✨ Features
* Shadow ranker v3: fade old signals, score a half-life sweep by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/414

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.59.0...v0.60.0

## [0.59.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.59.0) - 2026-11-08

### ✨ Features
* Post view: drop focus outline and earlier-posts labels by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/413

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.58.0...v0.59.0

## [0.58.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.58.0) - 2026-11-08

### ✨ Features
* Show the same like/boost/reply/quote counts on every card by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/412

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.57.0...v0.58.0

## [0.57.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.57.0) - 2026-11-08

### ✨ Features
* Blog composer v2: native editor, richer Markdown, edit/delete, scheduling by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/410
* Open the quoted post's thread when a quote card is clicked or tapped by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/411

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.56.0...v0.57.0

## [0.56.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.56.0) - 2026-11-08

### ✨ Features
* Share likes, boosts and bookmarks between a post's fediverse and Bluesky copies; drop stray Profile button on notification posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/408
* Show Home likes on Bluesky mentions in Notifications by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/409

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.55.0...v0.56.0

## [0.55.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.55.0) - 2026-11-08

### ✨ Features
* Publish delivery: reap a hung worker and alert when the queue stalls by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/407

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.54.0...v0.55.0

## [0.54.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.54.0) - 2026-11-08

### ✨ Features
* F5 shadow: check "no notification" against this delivery's recipient by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/406
### 🐛 Fixes
* Quote cards: fill quoted posts on older timeline pages, fix placeholder fields by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/405

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.53.0...v0.54.0

## [0.53.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.53.0) - 2026-11-07

### ✨ Features
* Inbox shadow: predict likes and boosts of local posts (cutover F5) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/404

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.52.0...v0.53.0

## [0.52.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.52.0) - 2026-11-07

### ✨ Features
* Show crossposted parents for Nostr replies by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/403

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.51.0...v0.52.0

## [0.51.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.51.0) - 2026-11-07

### ✨ Features
* Inbox routing: match actor blocks by actor, not by host by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/401
* Bluesky: blocked or deleted quotes no longer paint as a DID author by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/402

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.50.0...v0.51.0

## [0.50.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.50.0) - 2026-11-06

### ✨ Features
* Inbox: Rust routes Undo Like/Announce and mention Deletes (F4) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/400

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.49.0...v0.50.0

## [0.49.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.49.0) - 2026-11-06

### ✨ Features
* Unboost: give the embedded Announce its audience (GoToSocial 400) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/399

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.48.0...v0.49.0

## [0.48.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.48.0) - 2026-11-06

### ✨ Features
* Title local profiles "Local profile" everywhere, not "Remote profile" by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/397
* Mobile pull to refresh: start anywhere, no gap under top bar by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/398

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.47.0...v0.48.0

## [0.47.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.47.0) - 2026-11-06

### ✨ Features
* Link preview cards for shared VAAK post links by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/396

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.46.0...v0.47.0

## [0.46.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.46.0) - 2026-11-06

### ✨ Features
* Fan-out: answered 4xx no longer opens a host's circuit; gone inboxes give up at once by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/395

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.45.0...v0.46.0

## [0.45.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.45.0) - 2026-11-06

### ✨ Features
* Quote cards use the best-known author profile everywhere by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/394

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.44.0...v0.45.0

## [0.44.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.44.0) - 2026-11-05

### ✨ Features
* Keep one "followed you" notification per follower by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/393

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.43.0...v0.44.0

## [0.43.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.43.0) - 2026-11-05

### ✨ Features
* Delivery: Rust sends outgoing likes, unlikes and unboosts (A1) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/392

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.42.0...v0.43.0

## [0.42.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.42.0) - 2026-11-05

### ✨ Features
* Show Bluesky-native posts of local accounts in Local by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/391

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.41.0...v0.42.0

## [0.41.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.41.0) - 2026-11-05

### ✨ Features
* Inbox: Rust routes author-signed Deletes itself (F3 switch) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/390

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.40.0...v0.41.0

## [0.40.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.40.0) - 2026-11-05

### ✨ Features
* Paint Nostr boosts and quotes in the PHP boost card by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/388
* Show nothing for boosts VAAK can't display by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/389
### 🧹 Maintenance
* Bump redis from 1.8.0 to 1.8.1 in /rust in the cargo-minor-patch group by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/385
* Bump actions/labeler from 5 to 7 by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/386
* Bump actions/github-script from 7 to 9 by @dependabot[bot] in https://github.com/cmdr-nova/VAAK/pull/387

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.39.0...v0.40.0

## [0.39.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.39.0) - 2026-11-04

### ✨ Features
* Remote avatars: Refresh profile re-downloads them; use known icon URLs by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/384

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.38.0...v0.39.0

## [0.38.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.38.0) - 2026-11-04

### ✨ Features
* Notifications: drop Wafrn Bluesky twins; sync likes/boosts/bookmarks across views by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/383

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.37.1...v0.38.0

## [0.37.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.37.1) - 2026-11-04

### 🐛 Fixes
* Profiles: fix the 503 on every /vaak/users/{key} page by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/382

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.37.0...v0.37.1

## [0.37.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.37.0) - 2026-11-04

### ✨ Features
* Home: Klipy GIFs without a Bluesky thumbnail show the MP4's first frame by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/380
* Inbox: Rust shadow-predicts how the router handles Deletes (F3) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/381

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.36.0...v0.37.0

## [0.36.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.36.0) - 2026-11-04

### ✨ Features
* Delivery: Rust sends PHP's inline fan-out too (cutover D3) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/378
* Home: play Bluesky Klipy GIFs instead of a dead video box by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/379

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.35.1...v0.36.0

## [0.35.1](https://github.com/cmdr-nova/VAAK/releases/tag/v0.35.1) - 2026-11-04

### ⚡ Performance
* Speed up page loads: serve the shell's CSS and scripts as cached files by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/377

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.35.0...v0.35.1

## [0.35.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.35.0) - 2026-11-04

### ✨ Features
* Delivery: Rust works the fan-out delivery queue (D2) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/376

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.34.0...v0.35.0

## [0.34.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.34.0) - 2026-11-04

### ✨ Features
* Temporary feed chip: drop the Temporary tag, put ✕ inside the pill by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/375
### 🐛 Fixes
* Nostr: say which step failed instead of a bare "VAAK did not answer" by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/374
### ⚡ Performance
* Speed up first Home load: share the worker's ranked cache key by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/373

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.33.0...v0.34.0

## [0.33.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.33.0) - 2026-11-04

### ✨ Features
* Mark trending-topic feeds as temporary, with a close and back link by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/370
* Show Wafrn self-quotes with the real author and drop the mid-body RE: line by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/371

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.32.0...v0.33.0

## [0.32.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.32.0) - 2026-11-04

### ✨ Features
* Always pick a Home feed chip, even for feeds outside the pinned row by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/369
### 🐛 Fixes
* Fix follow suggestions offering accounts you already follow by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/367
### ⚡ Performance
* Speed up first page load: send the shell before fetching Home by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/368

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.31.0...v0.32.0

## [0.31.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.31.0) - 2026-11-04

### ✨ Features
* Trends: drop Trending posts from Across networks by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/365
* Nostr: sign through the bunker when the browser's extension can't by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/366

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.30.0...v0.31.0

## [0.30.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.30.0) - 2026-11-04

### ✨ Features
* Trends sidebar: posts inside Trending tags, Who to follow, Bluesky topic feeds by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/364

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.29.0...v0.30.0

## [0.29.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.29.0) - 2026-11-04

### ✨ Features
* Background trending service + Across networks trends by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/363

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.28.0...v0.29.0

## [0.28.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.28.0) - 2026-11-03

### ✨ Features
* Nostr in Search, Trending tags and Trending posts (linked npubs only) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/362

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.27.0...v0.28.0

## [0.27.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.27.0) - 2026-11-03

### ✨ Features
* Keep trending posts fresh: 48h window, steeper age decay by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/361

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.26.0...v0.27.0

## [0.26.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.26.0) - 2026-11-03

### ✨ Features
* Bluesky: paint posts quoted inside reply and mention notifications by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/357
* Nostr: show quoted notes as cards instead of a "Quoted note" link by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/358
* Bluesky status: say a muted quote closed the post, still load its thread by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/359
* Nostr crosspost: drop "(media)" placeholder from media-only notes by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/360

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.25.0...v0.26.0

## [0.25.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.25.0) - 2026-11-03

### ✨ Features
* Nostr: "followed you" notifications with Follow back by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/356

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.24.0...v0.25.0

## [0.24.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.24.0) - 2026-11-03

### ✨ Features
* Nostr: keep the follow list in step with your real kind 3 by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/354
* Push notification ids resolve to the pushed DM, never a borrowed boost by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/355

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.23.0...v0.24.0

## [0.23.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.23.0) - 2026-11-03

### ✨ Features
* Paint VAAK boosts of Nostr notes with Nostr actions and real links by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/351
* Render Bluemoji custom emoji on Bluesky posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/352
* Inbox: Rust signs and fetches unknown sender keys itself by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/353

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.22.0...v0.23.0

## [0.22.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.22.0) - 2026-11-03

### ✨ Features
* Rank Nostr notes on Home like Bluesky posts by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/349
* Nostr follow packs: open a pack in Collections, follow picked members with one signature by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/350

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.21.0...v0.22.0

## [0.21.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.21.0) - 2026-11-03

### ✨ Features
* Search: flip Look up remote in place by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/348

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.20.0...v0.21.0

## [0.20.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.20.0) - 2026-11-03

### ✨ Features
* Resolve own posts quoted with reply text glued to the link by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/346
* Nostr boosts: clickable booster, booster follow in menu, hover cards, visible follow toast by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/347

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.19.0...v0.20.0

## [0.19.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.19.0) - 2026-11-02

### ✨ Features
* Let sampled feed posts reach Home recommendations by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/345

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.18.0...v0.19.0

## [0.18.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.18.0) - 2026-11-02

### ✨ Features
* Close the zap pay panel once paid; drop the stuck Saving pill by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/342
* Notifications: paint grouped like/boost stacks in Rust instead of PHP by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/343
* Remove "Bluesky for @handle · Open profile" line from Bluesky feed view by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/344

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.17.0...v0.18.0

## [0.17.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.17.0) - 2026-11-02

### ✨ Features
* Nostr zaps: fill Lightning addresses for already-read profiles now by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/341

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.16.0...v0.17.0

## [0.16.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.16.0) - 2026-11-02

### ✨ Features
* Opt-in backfill of past Bluesky likes, reposts and bookmarks for Home ranking by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/340

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.15.0...v0.16.0

## [0.15.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.15.0) - 2026-11-02

### ✨ Features
* Nostr zaps: ⚡ button, Lightning invoice, zap notifications by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/339

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.14.0...v0.15.0

## [0.14.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.14.0) - 2026-11-02

### ✨ Features
* Bluesky feeds: background sampling for Home, scroll shimmer, back-to-top by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/337
### 🐛 Fixes
* Fix "List update failed" when adding to Bluesky-linked block lists by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/338

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.13.0...v0.14.0

## [0.13.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.13.0) - 2026-11-02

### ✨ Features
* Keep the selected Home feed chip in view by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/334
* Open and edit Library > Feeds without a page reload by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/335
* Switch DM conversations and actions without a page load by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/336

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.12.0...v0.13.0

## [0.12.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.12.0) - 2026-11-02

### ✨ Features
* Keep the page Saving pill off DM sends by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/329
* Add + "Add to list" button on posts; moderation lists block/mute any account by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/331
* Count Bluesky likes, reposts and bookmarks toward Home ranking by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/332
* Inbox: Rust spools signer/actor mismatches; the drain forwards or recovers them by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/333
### 🐛 Fixes
* Fix "Invalid feed" on pin; add Library > Feeds page by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/330

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.11.0...v0.12.0

## [0.11.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.11.0) - 2026-11-02

### ✨ Features
* Bluesky DMs on the DM screen (behind VAAK_BSKY_DMS=1) by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/324
* DM screen: no underlines when hovering conversations by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/325
* Home feed chips (VAAK first), Bluesky feed search, smoother feed switching by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/326
* Bluesky DMs: requests, reactions, mute/leave, DM on Bluesky profiles by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/327
### 🐛 Fixes
* Keep Bluesky posting working through AppView takedowns by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/328

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.10.0...v0.11.0

## [0.10.0](https://github.com/cmdr-nova/VAAK/releases/tag/v0.10.0) - 2026-11-02

### ✨ Features
* Releases: SemVer versions, generated notes, CHANGELOG.md by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/323
### Other changes
* Bluesky custom feeds: soft-nav chips, Redis page cache, no background polling by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/318
* Home and trends: Unicode hashtags, signal caps, people-based trends, burst spreading by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/319
* Rework the DM screen and keep local DMs on this server by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/320
* Explain VAAK to remote admins in NodeInfo and User-Agents by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/321
* Redesign the Search page by @cmdr-nova in https://github.com/cmdr-nova/VAAK/pull/322

**Full Changelog**: https://github.com/cmdr-nova/VAAK/compare/v0.9.83...v0.10.0

