<?php
declare(strict_types=1);

/** Classify the committed Note, never a queue's potentially stale copy of the text. */
function ap_bsky_mirror_route(string $actor, string $parent, string $quote, bool $authorized, bool $ask): string
{
    if ($quote !== '' && !$authorized && !str_starts_with($quote, $actor . '/notes/')) {
        $host = strtolower((string)parse_url($quote, PHP_URL_HOST));
        if (!str_starts_with($quote, 'at://') && !in_array($host, ['bsky.app', 'bsky.brid.gy'], true)
            && !str_ends_with($host, '.bsky.brid.gy')) {
            return 'wait';
        }
    }
    if ($ask) return 'ask';
    return $parent !== '' ? 'reply' : 'root';
}

/** Resolve only from local rows. Called once before preparation, never when resuming saved records. */
function ap_bsky_mirror_inputs(int $owner, string $note, array $row): array
{
    $object = $row['object'];
    $actor = rtrim((string)($object['attributedTo'] ?? ''), '/');
    // Old poll rows may predate Question serialization. This indexed check
    // runs only during worker preparation, never on Ice Cubes timeline reads.
    $poll = ap_db()->prepare('SELECT 1 FROM masto_polls WHERE status_local_id = ? OR note_id IN (?, ?) LIMIT 1');
    $poll->execute([(int)$row['local_id'], $note, $note.'/']);
    if ($poll->fetchColumn()) throw new DomainException('Polls are Fediverse-only');
    $parent = trim((string)($object['inReplyTo'] ?? '')) ?: trim((string)$row['in_reply_to']);
    $quote = trim((string)($object['quote'] ?? ''));
    $askTag = false;
    foreach ($object['tag'] ?? [] as $tag) {
        if (($tag['type'] ?? '') === 'AskQuestion') $askTag = true;
    }
    $ask = null;
    // VAAK omits inReplyTo on Ask answers but keeps the Ask ID in outbox_notes.
    if ($askTag || ($parent !== '' && empty($object['inReplyTo']))) {
        if (!function_exists('ap_ask_answer_for_note')) require_once __DIR__ . '/ap-asks.php';
        $ask = ap_ask_answer_for_note($note) ?? ap_ask_by_id($parent);
        if ($ask && ((int)$ask['owner_user_id'] !== $owner
            || (!empty($ask['answer_note_id']) && rtrim($ask['answer_note_id'], '/') !== $note))) {
            throw new DomainException('Ask does not belong to this answer');
        }
        if ($askTag && !$ask) throw new RuntimeException('Ask context unavailable');
    }
    if (!$ask && $parent === '' && (int)$row['in_reply_to_local_id'] > 0) {
        $st = ap_db()->prepare('SELECT note_id FROM masto_statuses WHERE local_id = ?');
        $st->execute([(int)$row['in_reply_to_local_id']]);
        $parent = (string)$st->fetchColumn();
        if ($parent === '') throw new RuntimeException('Missing reply parent');
    }
    $route = ap_bsky_mirror_route($actor, $parent, $quote, !empty($object['quoteAuthorization']), $ask !== null);
    if ($route === 'wait') throw new DomainException('Quote awaits Fediverse authorization');
    $media = [];
    $attachments = array_filter($object['attachment'] ?? [], static fn($a) =>
        in_array($a['type'] ?? '', ['Document','Video','Image','Audio'], true));
    if ($attachments) {
        $st = ap_db()->prepare('SELECT local_id FROM masto_media WHERE status_local_id = ? AND owner_user_id = ? ORDER BY local_id');
        $st->execute([(int)$row['local_id'], $owner]);
        $media = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (count($media) !== count($attachments)) throw new RuntimeException('Incomplete media for mirror');
    }
    $text = (string)$row['content_text'];
    if ($route === 'root' && $media === [] && ap_bsky_note_is_site_blog_share($note)) {
        // mkultra.monster blog shares (api/ap-site-publish.php) carry a long
        // excerpt for the fediverse. On Bluesky that split into a thread with
        // the link in the last part, so mirror title + link (+ tags) as one
        // post; the link card carries the page's own description.
        $text = ap_bsky_site_blog_mirror_text($object) ?? $text;
    }
    $extra = [];
    if ($route === 'ask') {
        $text = ap_ask_bluesky_mirror_text($text, $ask);
        if (!empty($ask['bsky_uri'])) $extra['askUri'] = $ask['bsky_uri'];
    }
    return [
        'text' => $text, 'media' => $media, 'spoiler' => (string)$row['spoiler_text'],
        'parent' => $route === 'reply' ? $parent : null,
        'quote' => $quote !== '' ? $quote : null, 'extra' => $extra,
    ];
}

/** Stamp only the version read for this attempt. A racing edit must survive. */
function ap_bsky_mirror_finish(string $note, array $row, array $result): array
{
    if (empty($result['ok']) || !empty($result['skipped']) || empty($result['uri'])) return $result;
    // Never use ap_outbox_store here. It records a new publication signal
    // for VAAK suggestions. A mirror retry must not train Home or fan out a Create.
    $create = json_decode($row['raw_create_json'], true, 512, JSON_THROW_ON_ERROR);
    $object = ap_note_attach_bsky_proxy($row['object'], $result['uri'], $result['cid'] ?? null);
    if ($object !== $row['object']) {
        $create['object'] = $object;
        $st = ap_db()->prepare("UPDATE outbox_notes SET raw_create_json = ?
            WHERE id IN (?, ?) AND visibility = 'public' AND raw_create_json = ?");
        $st->execute([json_encode($create, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $note, $note.'/', $row['raw_create_json']]);
        if ($st->rowCount() !== 1) throw new RuntimeException('Outbox changed during mirror');
    }
    ap_bsky_crosspost_retry_mark_done($note);
    return $result;
}

/**
 * True for a Note that api/ap-site-publish.php made for an mkultra.monster
 * blog post (kind post/blog). VAAK's own blog composer teasers are kind
 * 'blog' in outbox_notes too, so the outbox kind can't tell them apart.
 */
function ap_bsky_note_is_site_blog_share(string $note): bool
{
    try {
        $st = ap_db()->prepare("SELECT 1 FROM site_syndications WHERE note_id IN (?, ?) AND kind IN ('post', 'blog') LIMIT 1");
        $st->execute([$note, $note . '/']);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * One-post Bluesky text for a site blog share: "Today on NovaLandia: <title>",
 * the post URL, then as many hashtags as still fit in 300 graphemes. Null when
 * the Note lacks a title or an https URL (the caller keeps its text).
 */
function ap_bsky_site_blog_mirror_text(array $object, int $limit = 300): ?string
{
    $title = trim(preg_replace('/\s+/u', ' ', (string) ($object['summary'] ?? '')) ?? '');
    $url = trim((string) ($object['url'] ?? ''));
    if ($title === '' || !str_starts_with($url, 'https://') || preg_match('/\s/', $url)) {
        return null;
    }
    $len = static fn(string $s): int => function_exists('grapheme_strlen')
        ? (int) grapheme_strlen($s) : mb_strlen($s);
    $head = 'Today on NovaLandia: ';
    $room = $limit - $len($head) - 2 - $len($url);
    if ($room < 10) {
        return null;
    }
    if ($len($title) > $room) {
        $title = rtrim(mb_substr($title, 0, $room - 1)) . '…';
    }
    $text = $head . $title . "\n\n" . $url;
    $tags = [];
    foreach ($object['tag'] ?? [] as $tag) {
        $name = is_array($tag) && ($tag['type'] ?? '') === 'Hashtag' ? (string) ($tag['name'] ?? '') : '';
        $name = '#' . ltrim(trim($name), '#');
        if ($name === '#' || preg_match('/\s/u', $name)) {
            continue;
        }
        $next = $tags === [] ? $text . "\n\n" . $name : $text . "\n\n" . implode(' ', [...$tags, $name]);
        if ($len($next) > $limit) {
            break;
        }
        $tags[] = $name;
    }
    return $tags === [] ? $text : $text . "\n\n" . implode(' ', $tags);
}
