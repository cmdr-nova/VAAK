<?php
/**
 * VAAK post normalizer (10.2).
 *
 * Owned front door: foreign objects → Mastodon-compatible status → one card.
 * Cards and Ice Cubes should not special-case Mastodon vs Sharkey vs Akkoma vs
 * Bluesky vs RSS vs Ask wire formats.
 *
 * Converters that already feed this:
 *   ap_masto_status_from_row / from_event / from_mention / from_as2_note
 *   ap_rss_item_to_masto_status
 *   ap_normalize_from_bsky_post (thin wrapper)
 *
 * Web render target: admin_render_masto_status_card (Home Create/Update/Announce,
 * RSS, and Bluesky feed items via admin_render_timeline_item). Thin Announces
 * without a cached Create paint as Mastodon reblog + vaak_degraded announce_only
 * (AJAX hydrate_boost). Legacy remote_boost_card HTML is last-resort only.
 *
 * @see Documents/cmdr-nova/Projects/NovaLandia/Additional Fixes/10.2 Features and Fixes.md
 */
declare(strict_types=1);

require_once __DIR__ . '/ap-asks.php';

/**
 * Attach Ask metadata onto a Mastodon-compatible status (local + remote).
 *
 * @param array<string,mixed> $status
 * @return array<string,mixed>
 */
function ap_normalize_attach_ask(array $status): array
{
    if (!empty($status['vaak_ask']) && is_array($status['vaak_ask'])) {
        return $status;
    }
    $uri = rtrim((string) ($status['uri'] ?? $status['url'] ?? ''), '/');
    $content = (string) ($status['content'] ?? '');
    $plain = trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $ask = function_exists('ap_ask_context_for_object')
        ? ap_ask_context_for_object($uri, $plain !== '' ? $plain : $content)
        : null;
    if (!is_array($ask) || trim((string) ($ask['question'] ?? '')) === '') {
        return $status;
    }

    $status['vaak_ask'] = [
        'question' => (string) $ask['question'],
        'asker_actor' => (string) ($ask['asker_actor'] ?? ''),
        'asker_label' => (string) ($ask['asker_label'] ?? ''),
        'answer' => (string) ($ask['answer'] ?? ''),
    ];

    if (str_contains($content, 'ask-container')) {
        return $status;
    }

    $card = function_exists('ap_ask_card_html_from_row')
        ? ap_ask_card_html_from_row($status['vaak_ask'], false)
        : '';
    if ($card === '') {
        return $status;
    }

    $answer = trim((string) ($ask['answer'] ?? ''));
    if ($answer !== '') {
        $answerHtml = function_exists('ap_plain_text_to_html')
            ? ap_plain_text_to_html($answer)
            : ('<p>' . nl2br(htmlspecialchars($answer, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . '</p>');
        $status['content'] = $card . $answerHtml;
        return $status;
    }

    if ($content !== '' && !preg_match('/\basked\b/iu', $plain)) {
        $status['content'] = $card . $content;
        return $status;
    }

    $withAnswer = function_exists('ap_ask_card_html_from_row')
        ? ap_ask_card_html_from_row($status['vaak_ask'], trim((string) ($ask['answer'] ?? '')) !== '')
        : $card;
    $status['content'] = $withAnswer !== '' ? $withAnswer : $card;
    return $status;
}

/** @deprecated use ap_normalize_attach_ask */
function ap_normalize_attach_local_ask(array $status): array
{
    return ap_normalize_attach_ask($status);
}

/**
 * Map Bluesky adult/graphic labels onto Mastodon sensitive (CW gate).
 * Bridgy/AP mirrors often omit `sensitive`; focus views that load ATProto
 * already blur — keep timeline boosts/Create cards consistent.
 *
 * @param array<string,mixed> $status
 * @return array<string,mixed>
 */
function ap_normalize_apply_bsky_sensitivity(array $status): array
{
    $applyOne = static function (array $st): array {
        if (!empty($st['sensitive'])) {
            return $st;
        }
        $uri = trim((string) ($st['uri'] ?? $st['url'] ?? ''));
        if ($uri === '') {
            return $st;
        }
        $looksBsky = str_contains($uri, 'bsky.app/')
            || str_starts_with($uri, 'at://')
            || (!empty($st['source']) && (string) $st['source'] === 'bluesky');
        if (!$looksBsky) {
            return $st;
        }
        if (!function_exists('ap_bsky_post_is_sensitive')) {
            $bsky = __DIR__ . '/ap-bsky.php';
            if (is_file($bsky)) {
                require_once $bsky;
            }
        }
        if (!function_exists('ap_bsky_post_is_sensitive')) {
            return $st;
        }
        $post = null;
        if (function_exists('ap_bsky_at_uri_from_any_url') && function_exists('ap_bsky_post_item_by_uri')) {
            $at = ap_bsky_at_uri_from_any_url($uri);
            if (is_string($at) && $at !== '') {
                $item = ap_bsky_post_item_by_uri($at);
                if (is_array($item) && is_array($item['post'] ?? null)) {
                    $post = $item['post'];
                }
            }
        }
        // Trend / thin status may already carry labels on a nested blob.
        if ($post === null && is_array($st['bsky_post'] ?? null)) {
            $post = $st['bsky_post'];
        }
        if (!is_array($post)) {
            return $st;
        }
        if (ap_bsky_post_is_sensitive($post)) {
            $st['sensitive'] = true;
            if (trim((string) ($st['spoiler_text'] ?? '')) === '') {
                $st['spoiler_text'] = 'Sensitive content';
            }
            $st['vaak_bsky_sensitive'] = true;
        }
        return $st;
    };

    $status = $applyOne($status);
    // Outer boost shell stays non-sensitive; gate follows the inner post.
    if (isset($status['reblog']) && is_array($status['reblog'])) {
        $status['reblog'] = $applyOne($status['reblog']);
    }
    // Quote nests: NSFW labels on the quoted Bluesky post → CW on that nest.
    if (isset($status['quote']['quoted_status']) && is_array($status['quote']['quoted_status'])) {
        $status['quote']['quoted_status'] = $applyOne($status['quote']['quoted_status']);
    }
    return $status;
}

/**
 * Card-only quotes/quote-boosts: never leave raw ↪ QT / AS2 / RE: lines in content.
 * Nested quote cards own that payload; body keeps commentary only.
 *
 * @param array<string,mixed> $status
 * @return array<string,mixed>
 */
function ap_normalize_scrub_quote_pollution(array $status): array
{
    $scrubOne = static function (array $st): array {
        $content = (string) ($st['content'] ?? '');
        if ($content === '') {
            return $st;
        }
        $plain = trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($plain === '') {
            return $st;
        }
        $quotedPlain = null;
        if (is_array($st['quote']['quoted_status'] ?? null)) {
            $quotedPlain = trim(html_entity_decode(
                strip_tags((string) ($st['quote']['quoted_status']['content'] ?? '')),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            ));
            if ($quotedPlain === '') {
                $quotedPlain = null;
            }
        }
        $hasQt = str_contains($plain, '↪ QT') || str_contains($plain, '↪QT')
            || (bool) preg_match('/(?:↪|➡|→)\s*QT(?:Create|Announce|Update|Note|QuotePost)?\b/u', $plain)
            || str_contains($plain, 'RE: https://')
            || (function_exists('ap_text_looks_like_as2_json') && ap_text_looks_like_as2_json($plain));
        // Always strip when a nest exists or the body still carries raw QT/AS2 form.
        if (!$hasQt && $quotedPlain === null) {
            return $st;
        }
        $next = function_exists('ap_plain_strip_raw_quote_lines')
            ? ap_plain_strip_raw_quote_lines($plain, $quotedPlain)
            : $plain;
        if ($next === $plain) {
            return $st;
        }
        if ($next === '') {
            $st['content'] = '';
            return $st;
        }
        $st['content'] = function_exists('ap_plain_text_to_html')
            ? ap_plain_text_to_html($next)
            : ('<p>' . nl2br(htmlspecialchars($next, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . '</p>');
        return $st;
    };

    $status = $scrubOne($status);
    if (isset($status['reblog']) && is_array($status['reblog'])) {
        $status['reblog'] = $scrubOne($status['reblog']);
        if (isset($status['reblog']['quote']['quoted_status']) && is_array($status['reblog']['quote']['quoted_status'])) {
            $status['reblog']['quote']['quoted_status'] = $scrubOne($status['reblog']['quote']['quoted_status']);
        }
    }
    if (isset($status['quote']['quoted_status']) && is_array($status['quote']['quoted_status'])) {
        $status['quote']['quoted_status'] = $scrubOne($status['quote']['quoted_status']);
    }
    return $status;
}

/**
 * Canonical pass for an already-built Mastodon-compatible status.
 *
 * @param array<string,mixed> $status
 * @return array<string,mixed>
 */
function ap_normalize_status(array $status): array
{
    $status = ap_normalize_attach_ask($status);
    $status = ap_normalize_apply_bsky_sensitivity($status);
    $status = ap_normalize_scrub_quote_pollution($status);
    if (function_exists('ap_masto_api_strip_reply_context')) {
        $status = ap_masto_api_strip_reply_context($status);
        if (isset($status['reblog']) && is_array($status['reblog'])) {
            $status['reblog'] = ap_masto_api_strip_reply_context($status['reblog']);
        }
        if (isset($status['quote']['quoted_status']) && is_array($status['quote']['quoted_status'])) {
            $status['quote']['quoted_status'] = ap_masto_api_strip_reply_context($status['quote']['quoted_status']);
        }
    }
    return $status;
}

/**
 * ActivityPub firehose / remote Create→status.
 *
 * @param array<string,mixed> $eventRow events table row
 * @return array<string,mixed>|null
 */
function ap_normalize_from_activitypub_event(array $eventRow, ?string $profileBoostActor = null): ?array
{
    if (!function_exists('ap_masto_status_from_event')) {
        require_once __DIR__ . '/ap-masto-entities.php';
    }
    if (!function_exists('ap_masto_status_from_event')) {
        return null;
    }
    $st = ap_masto_status_from_event($eventRow, $profileBoostActor);
    if (is_array($st)) {
        $evType = strtolower((string) ($eventRow['type'] ?? ''));
        if (
            function_exists('ap_normalize_status_has_visible_body')
            && !ap_normalize_status_has_visible_body($st)
        ) {
            // Announce → mark the INNER (original) status announce_only so fav /
            // bookmark / boost keys stay on the reblog target Ice Cubes uses.
            if ($evType === 'announce' && is_array($st['reblog'] ?? null)) {
                $st['reblog']['vaak_degraded'] = true;
                $st['reblog']['vaak_degraded_reason'] = (string) (
                    $st['reblog']['vaak_degraded_reason'] ?? 'announce_only'
                );
                if (empty($st['vaak_announce_event_id'])) {
                    $st['vaak_announce_event_id'] = (int) ($eventRow['id'] ?? 0) ?: null;
                }
            } else {
                $st['vaak_degraded'] = true;
                $st['vaak_degraded_reason'] = (string) ($st['vaak_degraded_reason'] ?? 'empty_shell');
            }
        }
        return $st;
    }

    // Empty Create/Update stubs (from_event returns null without allow-empty):
    // still emit a degraded status so Home paints one card + hydrate instead of
    // falling through to a parallel event_tweet dialect.
    $type = strtolower((string) ($eventRow['type'] ?? 'create'));
    if (!in_array($type, ['create', 'update'], true)) {
        return null;
    }
    $actorId = rtrim((string) ($eventRow['actor_id'] ?? ''), '/');
    $objectId = rtrim((string) ($eventRow['object_id'] ?? ''), '/');
    if ($actorId === '' || $objectId === '' || !str_starts_with($objectId, 'https://')) {
        return null;
    }
    $reason = 'empty_shell';
    $sum = trim((string) ($eventRow['summary'] ?? ''));
    if ($sum !== '' && !in_array($sum, ['(media)', '(attachment)', '(poll)', '(quote)', '(boost)'], true)) {
        $reason = 'half_parsed';
    }
    $bits = [
        'id' => ap_masto_event_status_id(
            (int) ($eventRow['id'] ?? 0),
            isset($eventRow['created_at']) ? (string) $eventRow['created_at'] : null
        ),
        'uri' => $objectId,
        'actor_id' => $actorId,
        'created_at' => (string) ($eventRow['created_at'] ?? gmdate('c')),
        'content_plain' => $sum,
        'spoiler_text' => (string) ($eventRow['spoiler_text'] ?? ''),
        'sensitive' => !empty($eventRow['sensitive']),
        'visibility' => (string) ($eventRow['visibility'] ?? 'public'),
        'reason' => $reason,
    ];
    $replyTo = rtrim((string) ($eventRow['in_reply_to'] ?? ''), '/');
    if ($replyTo !== '' && str_starts_with($replyTo, 'https://')) {
        $bits['vaak_in_reply_to_url'] = $replyTo;
    }
    return ap_normalize_degraded_status($bits);
}

/**
 * Bluesky PostView (or feed item with post) → Mastodon status.
 *
 * @param array<string,mixed> $postOrItem
 * @return array<string,mixed>|null
 */
function ap_normalize_from_bsky_post(array $postOrItem): ?array
{
    // Wafrn-style: fill handle/avatar/display from local profile cache before paint
    // so Home never shows raw did:plc… for authors we have already seen.
    if (!function_exists('ap_bsky_enrich_feed_item_authors') && is_file(__DIR__ . '/ap-bsky.php')) {
        require_once __DIR__ . '/ap-bsky.php';
    }
    if (function_exists('ap_bsky_enrich_feed_item_authors')) {
        $ownerId = (int) ($GLOBALS['vaak_owner_id'] ?? 0);
        $postOrItem = ap_bsky_enrich_feed_item_authors($postOrItem, $ownerId);
    }
    $post = is_array($postOrItem['post'] ?? null) ? $postOrItem['post'] : $postOrItem;
    $reason = is_array($postOrItem['reason'] ?? null) ? $postOrItem['reason'] : null;
    // Repair missing/thin AppView embeds (Jetstream rows often lack view embeds;
    // NSFW-labeled posts must keep images/gifs/videos behind a CW, not drop them).
    // Sync AppView only when admin_bsky_gallery_repair_budget > 0 (status focus);
    // timeline/soft-nav leave budget at 0 and warm asynchronously.
    if (function_exists('ap_bsky_repair_thin_media_embed')) {
        $ownerId = (int) ($GLOBALS['vaak_owner_id'] ?? 0);
        $recEmbed = is_array($post['record']['embed'] ?? null) ? $post['record']['embed'] : null;
        $expectMedia = (function_exists('ap_bsky_record_embed_looks_media') && ap_bsky_record_embed_looks_media($recEmbed))
            || (function_exists('ap_bsky_post_is_sensitive') && ap_bsky_post_is_sensitive($post))
            || !empty($GLOBALS['vaak_bsky_force_media_repair']);
        // Mark thin for the media-thin check; budget still gates sync getPosts.
        // Status focus raises admin_bsky_gallery_repair_budget before paint.
        if ($expectMedia && !is_array($post['embed'] ?? null)) {
            $GLOBALS['vaak_bsky_force_media_repair'] = true;
        }
        $post = ap_bsky_repair_thin_media_embed($post, $ownerId);
        if ($expectMedia) {
            unset($GLOBALS['vaak_bsky_force_media_repair']);
        }
        if (is_array($postOrItem['post'] ?? null)) {
            $postOrItem['post'] = $post;
        }
    }
    if (!function_exists('ap_masto_bsky_trend_status')) {
        require_once __DIR__ . '/ap-masto-entities.php';
    }
    if (!function_exists('ap_masto_bsky_trend_status')) {
        return null;
    }
    $st = ap_masto_bsky_trend_status($post);
    if (!is_array($st)) {
        return null;
    }
    if (!isset($st['bsky_post'])) {
        $st['bsky_post'] = $post;
    } else {
        $st['bsky_post'] = $post;
    }
    $st['source'] = 'bluesky';
    $st['bsky_cid'] = (string) ($post['cid'] ?? ($st['bsky_cid'] ?? ''));
    if (isset($postOrItem['_vaak_feed_source'])) {
        $st['vaak_feed_source'] = (string) $postOrItem['_vaak_feed_source'];
    }
    // Bluesky external link embeds → Mastodon preview card for shared paint.
    // Skip media-like externals (Tenor/Klipy/Giphy GIF/MP4): those belong in
    // media_attachments (see ap_masto_bsky_media_attachments) above the quote nest.
    if (
        empty($st['card'])
        && empty($st['media_attachments'])
        && is_array($post['embed'] ?? null)
    ) {
        $emb = $post['embed'];
        $embType = (string) ($emb['$type'] ?? '');
        $ext = null;
        if (str_contains($embType, 'external') && is_array($emb['external'] ?? null)) {
            $ext = $emb['external'];
        } elseif (
            str_contains($embType, 'recordWithMedia')
            && is_array($emb['media']['external'] ?? null)
        ) {
            $ext = $emb['media']['external'];
        }
        if (is_array($ext)) {
            $extUri = trim((string) ($ext['uri'] ?? ''));
            $looksMedia = $extUri !== '' && (
                (function_exists('ap_bsky_url_looks_like_media') && ap_bsky_url_looks_like_media($extUri))
                || (bool) preg_match('/\.(gif|png|jpe?g|webp|mp4|webm)(\?|#|$)/i', $extUri)
                || (bool) preg_match('#https?://(?:(?:media|static)\.)?(?:tenor\.com|giphy\.com|klipy\.com)/#i', $extUri)
            );
            if ($extUri !== '' && preg_match('#^https?://#i', $extUri) && !$looksMedia) {
                $host = parse_url($extUri, PHP_URL_HOST);
                $st['card'] = [
                    'url' => $extUri,
                    'title' => trim((string) ($ext['title'] ?? '')) !== ''
                        ? trim((string) $ext['title'])
                        : (is_string($host) ? $host : $extUri),
                    'description' => mb_substr(trim((string) ($ext['description'] ?? '')), 0, 280),
                    'image' => trim((is_string($ext['thumb'] ?? null) ? $ext['thumb'] : '')) !== ''
                        ? trim((string) $ext['thumb'])
                        : null,
                    'type' => 'link',
                    'provider_name' => is_string($host) ? strtolower($host) : '',
                ];
            }
        }
    }
    // Structured reply parent for shared-card ↩ reply to chrome (handle + snippet).
    if (
        empty($st['vaak_reply_parent'])
        && function_exists('ap_bsky_reply_parent_preview')
    ) {
        $replyPrev = ap_bsky_reply_parent_preview($postOrItem);
        if (is_array($replyPrev)) {
            $st['vaak_reply_parent'] = $replyPrev;
            if (empty($st['vaak_in_reply_to_url'])) {
                $pUrl = trim((string) ($replyPrev['url'] ?? ''));
                $pUri = trim((string) ($replyPrev['uri'] ?? ''));
                if ($pUrl !== '' && $pUrl !== 'https://bsky.app/') {
                    $st['vaak_in_reply_to_url'] = $pUrl;
                } elseif (str_starts_with($pUri, 'at://')) {
                    $st['vaak_in_reply_to_url'] = $pUri;
                }
            }
            if (($st['in_reply_to_id'] ?? null) === null || $st['in_reply_to_id'] === '') {
                $pUri = trim((string) ($replyPrev['uri'] ?? ''));
                if ($pUri !== '') {
                    $st['in_reply_to_id'] = $pUri;
                }
            }
        }
    }

    // Structured quote embed → Mastodon-ish quote for the shared card.
    if (
        empty($st['quote'])
        && function_exists('ap_bsky_quote_preview')
        && function_exists('ap_masto_bsky_trend_status')
    ) {
        $qPrev = ap_bsky_quote_preview($post);
        if (is_array($qPrev)) {
            $qPost = is_array($qPrev['post'] ?? null) ? $qPrev['post'] : null;
            if (is_array($qPost) && function_exists('ap_bsky_repair_thin_media_embed')) {
                $qRec = is_array($qPost['record']['embed'] ?? null) ? $qPost['record']['embed'] : null;
                $qExpect = (function_exists('ap_bsky_record_embed_looks_media') && ap_bsky_record_embed_looks_media($qRec))
                    || (function_exists('ap_bsky_post_is_sensitive') && ap_bsky_post_is_sensitive($qPost))
                    || !empty($GLOBALS['vaak_bsky_force_media_repair']);
                if ($qExpect && !is_array($qPost['embed'] ?? null)) {
                    $GLOBALS['vaak_bsky_force_media_repair'] = true;
                }
                $qPost = ap_bsky_repair_thin_media_embed(
                    $qPost,
                    (int) ($GLOBALS['vaak_owner_id'] ?? 0)
                );
                if ($qExpect) {
                    unset($GLOBALS['vaak_bsky_force_media_repair']);
                }
            }
            $qSt = is_array($qPost) ? ap_masto_bsky_trend_status($qPost) : null;
            $prevMedia = is_array($qPrev['media'] ?? null) ? $qPrev['media'] : [];
            if (!is_array($qSt)) {
                // Thin preview without full PostView — synthesize a minimal status.
                $qHandle = trim((string) ($qPrev['handle'] ?? ''));
                $qText = trim((string) ($qPrev['text'] ?? ''));
                // "📷 Image" / "🎬 Video" only stand in for a missing body; the
                // attachments below already show the media, so don't publish
                // the label as the quoted post's text (VAAK + Mastodon clients).
                $qBody = ($prevMedia !== [] && in_array($qText, ['📷 Image', '🎬 Video'], true)) ? '' : $qText;
                $qUrl = trim((string) ($qPrev['url'] ?? ''));
                $qAvatar = trim((string) ($qPrev['avatar'] ?? ''));
                if (!str_starts_with($qAvatar, 'https://')) {
                    $qAvatar = '';
                }
                $synthId = $qUrl !== '' ? $qUrl : ('bsky-quote:' . substr(hash('sha256', $qText . $qHandle), 0, 16));
                $qSt = [
                    'id' => $synthId,
                    'uri' => $qUrl,
                    'url' => $qUrl,
                    'content' => $qBody !== ''
                        ? ('<p>' . nl2br(htmlspecialchars($qBody, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . '</p>')
                        : '',
                    'created_at' => trim((string) ($qPrev['created_at'] ?? '')) !== ''
                        ? (string) $qPrev['created_at']
                        : gmdate('c'),
                    'account' => [
                        'acct' => $qHandle,
                        'username' => $qHandle,
                        'display_name' => trim((string) ($qPrev['display'] ?? $qHandle)),
                        'url' => $qHandle !== '' ? ('https://bsky.app/profile/' . rawurlencode($qHandle)) : '',
                        'avatar' => $qAvatar,
                        'avatar_static' => $qAvatar,
                    ],
                    'media_attachments' => function_exists('ap_masto_bsky_preview_media_as_attachments')
                        ? ap_masto_bsky_preview_media_as_attachments($prevMedia, $synthId)
                        : $prevMedia,
                    'source' => 'bluesky',
                ];
                if (is_array($qPrev['card'] ?? null)) {
                    $qSt['card'] = $qPrev['card'];
                }
            } else {
                // trend_status succeeded but may lack media while the quote preview
                // still has images/video from the embedded record — merge them in.
                $qMedia = is_array($qSt['media_attachments'] ?? null) ? $qSt['media_attachments'] : [];
                $qCachedAvatar = trim((string) ($qPrev['avatar'] ?? ''));
                if (str_starts_with($qCachedAvatar, 'https://')
                    && !str_starts_with(trim((string) ($qSt['account']['avatar'] ?? '')), 'https://')) {
                    if (!is_array($qSt['account'] ?? null)) {
                        $qSt['account'] = [];
                    }
                    $qSt['account']['avatar'] = $qCachedAvatar;
                    $qSt['account']['avatar_static'] = $qCachedAvatar;
                }
                if ($qMedia === [] && $prevMedia !== []) {
                    $qSt['media_attachments'] = function_exists('ap_masto_bsky_preview_media_as_attachments')
                        ? ap_masto_bsky_preview_media_as_attachments($prevMedia, (string) ($qSt['id'] ?? 'bsky-quote'))
                        : $prevMedia;
                }
            }
            $st['quote'] = [
                'quoted_status' => $qSt,
                'state' => 'accepted',
            ];
        }
    }

    $st = ap_normalize_status($st);

    // reasonRepost → Mastodon reblog wrapper (outer booster, empty body).
    if (is_array($reason)) {
        $rt = (string) ($reason['$type'] ?? '');
        if (str_contains($rt, 'reasonRepost')) {
            $by = is_array($reason['by'] ?? null) ? $reason['by'] : [];
            $byDid = trim((string) ($by['did'] ?? ''));
            $byHandle = trim((string) ($by['handle'] ?? ''));
            $byName = trim((string) ($by['displayName'] ?? ''));
            if ($byName === '') {
                $byName = $byHandle !== '' ? $byHandle : 'someone';
            }
            $byAvatar = (string) ($by['avatar'] ?? '');
            $byUrl = $byDid !== ''
                ? (function_exists('ap_bsky_actor_profile_url')
                    ? ap_bsky_actor_profile_url($byDid)
                    : ('https://bsky.app/profile/' . $byDid))
                : ($byHandle !== ''
                    ? (function_exists('ap_bsky_actor_profile_url')
                        ? ap_bsky_actor_profile_url($byHandle)
                        : ('https://bsky.app/profile/' . rawurlencode($byHandle)))
                    : '');
            $outerCreated = trim((string) ($reason['indexedAt'] ?? ''));
            if ($outerCreated === '') {
                $outerCreated = (string) ($st['created_at'] ?? gmdate('c'));
            }
            $outer = [
                'id' => 'bsky-repost:' . substr(hash('sha256', $byDid . '|' . (string) ($st['uri'] ?? '')), 0, 24),
                'created_at' => $outerCreated,
                'content' => '',
                'sensitive' => false,
                'spoiler_text' => '',
                'visibility' => 'public',
                'uri' => (string) ($st['uri'] ?? ''),
                'url' => (string) ($st['url'] ?? ''),
                'reblog' => $st,
                'account' => [
                    'id' => $byDid !== '' ? $byDid : ('bsky:' . $byHandle),
                    'acct' => $byHandle !== '' ? $byHandle : $byDid,
                    'username' => $byHandle !== '' ? $byHandle : $byDid,
                    'display_name' => $byName,
                    'url' => $byUrl,
                    'uri' => $byUrl,
                    'avatar' => $byAvatar,
                    'avatar_static' => $byAvatar,
                ],
                'media_attachments' => [],
                'source' => 'bluesky',
                'bsky_repost' => true,
            ];
            return ap_normalize_status($outer);
        }
    }

    return $st;
}

/**
 * Whether a Mastodon-shaped status (or its reblog) has body/media worth painting
 * without AJAX hydrate.
 *
 * @param array<string,mixed> $status
 */
function ap_normalize_status_has_visible_body(array $status): bool
{
    $inner = (isset($status['reblog']) && is_array($status['reblog'])) ? $status['reblog'] : $status;
    $plain = trim(html_entity_decode(strip_tags((string) ($inner['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($plain !== '' && !preg_match('/^\(boost\)$/i', $plain)) {
        return true;
    }
    $media = is_array($inner['media_attachments'] ?? null) ? $inner['media_attachments'] : [];
    if ($media !== []) {
        return true;
    }
    if (!empty($inner['vaak_ask']) && is_array($inner['vaak_ask'])) {
        return true;
    }
    if (is_array($inner['quote'] ?? null)) {
        return true;
    }
    if (is_array($inner['card'] ?? null) && trim((string) (($inner['card']['url'] ?? ''))) !== '') {
        return true;
    }
    return false;
}

/**
 * Half-parsed / empty-shell → Mastodon-shaped status that the shared card can
 * always paint (author, time, optional plain text, Open remote). Never drop the
 * item because one field was weird.
 *
 * Reasons: empty_shell | half_parsed | fetch_failed | announce_only
 *
 * @param array<string,mixed> $bits
 * @return array<string,mixed>
 */
function ap_normalize_degraded_status(array $bits): array
{
    $uri = rtrim(trim((string) ($bits['uri'] ?? $bits['url'] ?? $bits['object_id'] ?? '')), '/');
    $actorId = rtrim(trim((string) ($bits['actor_id'] ?? $bits['attributedTo'] ?? '')), '/');
    $reason = trim((string) ($bits['reason'] ?? 'half_parsed'));
    if ($reason === '') {
        $reason = 'half_parsed';
    }
    $created = trim((string) ($bits['created_at'] ?? $bits['published'] ?? ''));
    if ($created === '') {
        $created = gmdate('c');
    }
    $plain = trim((string) ($bits['content_plain'] ?? $bits['summary'] ?? $bits['text'] ?? ''));
    if ($plain !== '' && str_contains($plain, '<')) {
        $plain = function_exists('ap_html_to_plain_text')
            ? ap_html_to_plain_text($plain)
            : trim(html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    if ($plain !== '') {
        $plain = preg_replace('/\s+/u', ' ', $plain) ?? $plain;
        $plain = mb_substr($plain, 0, 2000);
    }
    if (in_array($plain, ['(attachment)', '(media)', '(poll)', '(quote)', '(boost)'], true)) {
        $plain = '';
    }
    $content = $plain !== ''
        ? ('<p>' . htmlspecialchars($plain, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>')
        : '';

    $account = is_array($bits['account'] ?? null) ? $bits['account'] : null;
    if ($account === null && $actorId !== '' && str_starts_with($actorId, 'https://')) {
        if (function_exists('ap_masto_remote_account')) {
            $account = ap_masto_remote_account($actorId);
        } else {
            $host = strtolower((string) (parse_url($actorId, PHP_URL_HOST) ?: 'unknown'));
            $user = basename(parse_url($actorId, PHP_URL_PATH) ?: 'user');
            $user = ltrim((string) $user, '@');
            $account = [
                'id' => $actorId,
                'acct' => $user . '@' . $host,
                'username' => $user,
                'display_name' => $user,
                'url' => $actorId,
                'uri' => $actorId,
                'avatar' => '',
            ];
        }
    }
    if (!is_array($account)) {
        $account = [
            'id' => $actorId !== '' ? $actorId : 'unknown',
            'acct' => 'unknown',
            'username' => 'unknown',
            'display_name' => 'Unknown',
            'url' => $uri !== '' ? $uri : '',
            'uri' => $actorId,
            'avatar' => '',
        ];
    }

    $media = is_array($bits['media_attachments'] ?? null) ? $bits['media_attachments'] : [];
    $id = (string) ($bits['id'] ?? '');
    if ($id === '') {
        $id = $uri !== '' ? $uri : ('degraded:' . substr(hash('sha256', $actorId . '|' . $reason . '|' . $created), 0, 20));
    }

    $status = [
        'id' => $id,
        'uri' => $uri,
        'url' => $uri !== '' ? $uri : (string) ($account['url'] ?? ''),
        'content' => $content,
        'created_at' => $created,
        'sensitive' => !empty($bits['sensitive']),
        'spoiler_text' => (string) ($bits['spoiler_text'] ?? ''),
        'visibility' => (string) ($bits['visibility'] ?? 'public'),
        'account' => $account,
        'media_attachments' => $media,
        'reblog' => null,
        'quote' => null,
        'vaak_degraded' => true,
        'vaak_degraded_reason' => $reason,
    ];
    if (isset($bits['source']) && is_string($bits['source']) && $bits['source'] !== '') {
        $status['source'] = $bits['source'];
    }
    $replyUrl = rtrim((string) ($bits['vaak_in_reply_to_url'] ?? $bits['in_reply_to'] ?? ''), '/');
    if ($replyUrl !== '' && (str_starts_with($replyUrl, 'https://') || str_starts_with($replyUrl, 'at://'))) {
        $status['vaak_in_reply_to_url'] = $replyUrl;
    }
    return function_exists('ap_normalize_status') ? ap_normalize_status($status) : $status;
}

/**
 * RSS item row → Mastodon status.
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed>|null
 */
function ap_normalize_from_rss_item(array $row): ?array
{
    if (!function_exists('ap_rss_item_to_masto_status')) {
        $rss = __DIR__ . '/ap-rss.php';
        if (is_file($rss)) {
            require_once $rss;
        }
    }
    if (!function_exists('ap_rss_item_to_masto_status')) {
        return null;
    }
    // ap_rss_item_to_masto_status already ends in ap_normalize_status.
    $st = ap_rss_item_to_masto_status($row);
    return is_array($st) ? $st : null;
}
