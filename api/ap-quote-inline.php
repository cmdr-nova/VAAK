<?php
declare(strict_types=1);

// Claude: authenticated web partial only. Never fetch a URL from the browser.
// The timeline warmer owns remote IO. Read only public sources, never mentions,
// DMs, private outbox rows or a cached HTML fragment from another viewer.
function admin_inline_quote_status(string $url, int $owner): ?array
{
    $url = rtrim(trim($url), '/');
    if ($owner < 1 || $owner !== admin_owner_user_id() || strlen($url) > 2000 || !str_starts_with($url, 'https://')
        || !filter_var($url, FILTER_VALIDATE_URL)) return null;
    $at = ap_bsky_at_uri_from_any_url($url, false, $owner);
    if ($at !== null) {
        if (ap_bsky_post_is_gone($at)) return null;
        $item = ap_bsky_post_item_by_uri($at);
        $post = $item['post'] ?? null;
        $did = (string)($post['author']['did'] ?? '');
        if (!is_array($post) || !str_starts_with($did, 'did:') || ($post['uri'] ?? '') !== $at
            || !str_starts_with($at, 'at://'.$did.'/app.bsky.feed.post/')
            || !empty($post['author']['viewer']['blockedBy']) || !empty($post['author']['viewer']['blocking'])
            || !empty($post['author']['viewer']['muted']) || !ap_bsky_filter_hidden_authors($owner, [$item])
            || ap_bsky_post_labels_stale($post) || ap_bsky_post_label_vals($post)) return null;
        $status = ap_masto_bsky_trend_status($post);
    } else {
        $keys = [];
        foreach (array_slice(ap_masto_object_url_lookup_candidates($url), 0, 12) as $candidate) {
            $keys[] = rtrim($candidate, '/');
            $keys[] = rtrim($candidate, '/').'/';
        }
        if (!$keys) return null;
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $st = ap_db()->prepare("SELECT * FROM events WHERE object_id IN ($marks)
            AND type IN ('Create','Update','Delete') ORDER BY id DESC LIMIT 1");
        $st->execute($keys);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['type'] === 'Delete' || ($row['visibility'] ?? '') !== 'public'
            || !in_array($row['action_taken'] ?? '', ['log','local_observe','local_fav_update'], true)
            || empty($row['actor_id']) || ap_visibility_actor_hidden($row['actor_id'], $owner)
            || ap_object_target_unavailable_reason($url) === 'deleted') return null;
        $status = ap_masto_status_from_event($row);
    }
    if (!is_array($status) || ($status['visibility'] ?? '') !== 'public' || !empty($status['reblog'])
        || !empty($status['vaak_degraded']) || !ap_visibility_public_status($status)
        || !ap_visibility_status_audience_allowed($status, $owner, 0, true)
        || ap_visibility_status_hidden($status, $owner) || !admin_quote_status_paintable($status)) return null;
    return $status;
}

function admin_inline_quotes(array $urls, int $owner, string $from): array
{
    $out = [];
    $GLOBALS['admin_quote_link_preview_budget'] = 0;
    $GLOBALS['admin_quote_fetch_budget'] = 0;
    $GLOBALS['admin_boost_fetch_budget'] = 0;
    foreach (array_slice($urls, 0, 4) as $url) {
        $out[] = null;
        if (!is_string($url)) continue;
        try {
            $status = admin_inline_quote_status($url, $owner);
            if (!$status) continue;
            $opts = admin_quote_opts_from_status($status, $url);
            if (!empty($opts['is_rss']) || (empty($opts['text']) && empty($opts['media']))) continue;
            $html = admin_feed_quote_embed_html($status, $from, $opts);
            $cw = trim((string)($status['spoiler_text'] ?? ''));
            if ($cw !== '' || !empty($status['sensitive'])) {
                $html = '<div class="quote-block">'.admin_cw_gate_html($cw, true, $html).'</div>';
            }
            $out[count($out)-1] = $html;
        } catch (Throwable $e) {
            // Keep the in-app link if policy, cache or rendering is unavailable.
        }
    }
    return $out;
}
