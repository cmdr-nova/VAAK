<?php
/**
 * Wafrn ActivityPub ↔ Bluesky cross-post dedupe and text ask cards.
 *
 * Wafrn (https://github.com/gabboman/wafrn) links the two copies itself:
 * - Actor: packages/backend/utils/activitypub/userToJSONLD.ts pushes
 *   `at://${user.bskyDid}` onto alsoKnownAs when the user has a Bluesky DID.
 * - Post: packages/backend/atproto/utils/postToAtproto.ts sets the Bluesky
 *   record field fediverseId to `${frontendUrl}/fediverse/post/${post.id}`.
 *   Asks are prefixed `[Name asked:](url) ${question}\n\n${answer}` and then
 *   markdown is stripped, which arrives as "Name asked: question\n\nanswer".
 * - bskyUri / bskyCid are internal columns written by sendPostBsky.ts after
 *   the post. postToJSONLD.ts does not put them on the ActivityPub Note, so
 *   the inbound Note is not a reliable join key. The Bluesky record's
 *   fediverseId is.
 *
 * The ActivityPub copy stays. It already carries VAAK's ask card. A Bluesky
 * twin is dropped when its fediverseId matches an ActivityPub object on the
 * timeline (activity URLs and note URLs count as the same post). When that
 * record field is missing, a linked author, a 10 minute window, and
 * identical normalized text can still drop the twin. Bluesky posts with no
 * Wafrn link are left alone.
 */
declare(strict_types=1);

/**
 * Canonical post or actor URL. Host is lowercased, http becomes https, a
 * trailing slash is removed, and Wafrn's Create activity id
 * (/fediverse/activity/post/) collapses onto the Note id
 * (/fediverse/post/) that the Bluesky record stores.
 */
function ap_wafrn_post_identity(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (str_starts_with($url, 'http://')) {
        $url = 'https://' . substr($url, 7);
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || !is_string($parts['host'])) {
        return rtrim($url, '/');
    }
    $path = (string) ($parts['path'] ?? '');
    $path = preg_replace('#/fediverse/activity/post/#i', '/fediverse/post/', $path) ?? $path;
    $path = rtrim($path, '/');
    $host = strtolower($parts['host']);
    if (!empty($parts['port'])) {
        $host .= ':' . (int) $parts['port'];
    }

    return 'https://' . $host . $path;
}

/** Strip tags, one leading ask header ("X asked:" or Wafrn's Note "X asked"), and every whitespace character. */
function ap_wafrn_normalize_text(string $text): string
{
    $plain = ap_wafrn_plain_text($text);
    // Wafrn's federated asks end with this line; the Bluesky copy never does.
    $plain = preg_replace('/\s*To properly see this ask,\s*check the post in the original instance\.?\s*$/isu', '', $plain) ?? $plain;
    $plain = preg_replace('/^.{1,240}? asked:[ \t]*/u', '', $plain, 1) ?? $plain;
    // The ActivityPub Note opens with "<p>anonymous asked </p>" (no colon).
    $plain = preg_replace('/^(?:anonymous|@\S{1,240}?)\s+asked/iu', '', $plain, 1) ?? $plain;
    $plain = preg_replace('/\s+/u', '', $plain) ?? $plain;

    return $plain;
}

/**
 * Bluesky text from a Wafrn-linked account: "Name asked: question" then a
 * blank line, then the answer. Name, question, and answer must all be
 * non-empty. A missing blank line is not this form.
 *
 * @return array{asker_label:string,question:string,answer:string}|null
 */
function ap_wafrn_parse_text_ask(string $text): ?array
{
    $plain = ap_wafrn_plain_text($text);
    if (!preg_match('/^([^\n]{1,240}?)[ \t]+asked:[ \t]*([^\n]*)\n[ \t]*\n(.+)$/su', $plain, $m)) {
        return null;
    }
    $name = trim($m[1]);
    $question = trim($m[2]);
    $answer = trim($m[3]);
    if ($name === '' || $question === '' || $answer === '') {
        return null;
    }

    return [
        'asker_label' => $name,
        'question' => $question,
        'answer' => $answer,
    ];
}

/**
 * Ask card fields for a linked Wafrn Bluesky account. Unlinked accounts keep
 * whatever card the existing ask parser already produced.
 *
 * @return array{question:string,asker_label:string,answer:string,asker_actor:string}|null
 */
function ap_wafrn_text_ask_for_linked(string $text, bool $linked): ?array
{
    if (!$linked) {
        return null;
    }
    $parsed = ap_wafrn_parse_text_ask($text);
    if ($parsed === null) {
        return null;
    }

    return [
        'question' => $parsed['question'],
        'asker_label' => $parsed['asker_label'],
        'answer' => $parsed['answer'],
        'asker_actor' => '',
    ];
}

/**
 * DIDs Wafrn puts on alsoKnownAs. The published form is `at://did:plc:...`.
 * A bsky.app profile URL that contains a DID is accepted too.
 *
 * @return list<string>
 */
function ap_wafrn_dids_from_also_known_as(mixed $aka): array
{
    if (is_string($aka)) {
        $aka = [$aka];
    }
    if (!is_array($aka)) {
        return [];
    }
    $out = [];
    foreach ($aka as $item) {
        if (is_array($item)) {
            $item = (string) ($item['id'] ?? $item['href'] ?? '');
        }
        if (!is_string($item) || $item === '') {
            continue;
        }
        if (preg_match('~(did:(?:plc|web):[A-Za-z0-9._:%-]+)~', $item, $m)) {
            $out[$m[1]] = true;
        }
    }
    ksort($out);

    return array_keys($out);
}

/**
 * Decide which Bluesky ids to drop, and which actor/DID pairs the linkage
 * proved. ActivityPub ids are never returned.
 *
 * A non-empty fediverse_id is a post link. It drops the Bluesky copy only
 * when that post is already in $posts. It does not fall through to the text
 * match: the linked ActivityPub post simply is not on this timeline.
 *
 * @param list<array<string,mixed>> $posts
 * @param array<string,list<string>> $didToActors
 * @return array{drop:list<string>,learn:list<array{actor_id:string,bsky_did:string}>}
 */
function ap_wafrn_plan(array $posts, array $didToActors): array
{
    $ap = [];
    $identities = [];
    foreach ($posts as $post) {
        if (!is_array($post) || (string) ($post['network'] ?? '') !== 'ap') {
            continue;
        }
        $object = ap_wafrn_post_identity((string) ($post['object_id'] ?? ''));
        if ($object === '' || isset($identities[$object])) {
            continue;
        }
        $identities[$object] = true;
        $ap[] = [
            'object' => $object,
            'actor' => ap_wafrn_post_identity((string) ($post['actor_id'] ?? '')),
            'created_at' => (int) ($post['created_at'] ?? 0),
            'text' => ap_wafrn_normalize_text((string) ($post['text'] ?? '')),
        ];
    }
    $actorsByDid = [];
    foreach ($didToActors as $did => $actors) {
        if (!is_string($did) || !is_array($actors)) {
            continue;
        }
        foreach ($actors as $actor) {
            $id = ap_wafrn_post_identity((string) $actor);
            if ($id !== '') {
                $actorsByDid[$did][$id] = true;
            }
        }
    }
    $drop = [];
    $learn = [];
    $learnSeen = [];
    // Require a unique match in both directions, regardless of page order.
    $claimed = [];
    $contenders = [];
    $fallback = [];
    foreach ($posts as $post) {
        if (!is_array($post) || (string) ($post['network'] ?? '') !== 'bsky') {
            continue;
        }
        $id = (string) ($post['id'] ?? '');
        if ($id === '' || isset($drop[$id])) {
            continue;
        }
        $fedi = ap_wafrn_post_identity((string) ($post['fediverse_id'] ?? ''));
        if ($fedi !== '') {
            if (!isset($identities[$fedi])) {
                continue;
            }
            $drop[$id] = true;
            $claimed[$fedi] = true;
            $did = trim((string) ($post['author_did'] ?? ''));
            if (!str_starts_with($did, 'did:')) {
                continue;
            }
            foreach ($ap as $row) {
                if ($row['object'] !== $fedi || $row['actor'] === '') {
                    continue;
                }
                $key = $row['actor'] . "\n" . $did;
                if (isset($learnSeen[$key])) {
                    continue;
                }
                $learnSeen[$key] = true;
                $learn[] = ['actor_id' => $row['actor'], 'bsky_did' => $did];
            }
            continue;
        }
        $did = trim((string) ($post['author_did'] ?? ''));
        $linked = $actorsByDid[$did] ?? [];
        if ($linked === []) {
            continue;
        }
        $bskyTs = (int) ($post['created_at'] ?? 0);
        if ($bskyTs <= 0) {
            continue;
        }
        $norm = ap_wafrn_normalize_text((string) ($post['text'] ?? ''));
        if ($norm === '') {
            continue;
        }
        $matches = 0;
        foreach ($ap as $row) {
            if ($row['actor'] === '' || empty($linked[$row['actor']])) {
                continue;
            }
            if ($row['created_at'] <= 0 || abs($row['created_at'] - $bskyTs) > 600) {
                continue;
            }
            if ($row['text'] === '' || $row['text'] !== $norm) {
                continue;
            }
            $matches++;
            $object = $row['object'];
            $contenders[$object] ??= $id;
            if ($contenders[$object] !== $id) {
                $claimed[$object] = true;
            }
        }
        if ($matches === 1) {
            $fallback[$id] = $object;
        }
    }
    foreach ($fallback as $id => $object) {
        if (!isset($claimed[$object])) {
            $drop[$id] = true;
        }
    }
    $ordered = [];
    foreach ($posts as $post) {
        $id = (string) ($post['id'] ?? '');
        if (($post['network'] ?? '') === 'bsky' && isset($drop[$id])) {
            $ordered[] = $id;
            unset($drop[$id]);
        }
    }
    return ['drop' => $ordered, 'learn' => $learn];
}

/**
 * Pure replay used by the PHP/Rust parity harness. Database lookups stay
 * outside this function.
 *
 * @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function ap_wafrn_replay(array $input): array
{
    $op = (string) ($input['op'] ?? '');
    if ($op === 'plan') {
        $posts = is_array($input['posts'] ?? null) ? $input['posts'] : [];
        $links = is_array($input['did_to_actors'] ?? null) ? $input['did_to_actors'] : [];

        return ap_wafrn_plan($posts, $links);
    }
    if ($op === 'ask') {
        return [
            'card' => ap_wafrn_text_ask_for_linked(
                (string) ($input['text'] ?? ''),
                !empty($input['linked'])
            ),
        ];
    }
    if ($op === 'identity') {
        return ['identity' => ap_wafrn_post_identity((string) ($input['value'] ?? ''))];
    }
    if ($op === 'normalize') {
        return ['text' => ap_wafrn_normalize_text((string) ($input['value'] ?? ''))];
    }
    if ($op === 'dids') {
        return ['dids' => ap_wafrn_dids_from_also_known_as($input['also_known_as'] ?? [])];
    }
    if ($op === 'twin_match') {
        return ['match' => ap_wafrn_twin_texts_match(
            ap_wafrn_twin_text((string) ($input['bsky'] ?? '')),
            ap_wafrn_twin_text((string) ($input['fedi'] ?? ''))
        )];
    }

    return ['error' => 'unknown op'];
}

/**
 * Drop Wafrn Bluesky twins from a timeline page. Items may be the internal
 * {kind,row} shape or Mastodon statuses. Bluesky posts that are not Wafrn
 * twins stay in the list.
 *
 * @param list<array<string,mixed>> $items
 * @return list<array<string,mixed>>
 */
function ap_wafrn_filter_timeline_items(array $items): array
{
    if ($items === []) {
        return $items;
    }
    $posts = [];
    $bskyAt = [];
    foreach ($items as $index => $item) {
        if (!is_array($item)) {
            continue;
        }
        $post = ap_wafrn_post_from_item($item);
        if ($post === null) {
            continue;
        }
        $post['_index'] = $index;
        $posts[] = $post;
        if ($post['network'] === 'bsky') {
            $bskyAt[] = count($posts) - 1;
        }
    }
    if ($bskyAt === []) {
        return $items;
    }
    $needLinks = [];
    foreach ($bskyAt as $pi) {
        if (trim((string) ($posts[$pi]['fediverse_id'] ?? '')) === '') {
            $needLinks[] = (string) $posts[$pi]['id'];
        }
    }
    $links = ap_wafrn_lookup_post_links($needLinks);
    foreach ($bskyAt as $pi) {
        $uri = (string) $posts[$pi]['id'];
        if (trim((string) ($posts[$pi]['fediverse_id'] ?? '')) === '' && isset($links[$uri])) {
            $posts[$pi]['fediverse_id'] = $links[$uri];
        }
    }
    $dids = [];
    $actors = [];
    foreach ($posts as $post) {
        if ($post['network'] === 'bsky' && str_starts_with((string) $post['author_did'], 'did:')) {
            $dids[(string) $post['author_did']] = true;
        }
        if ($post['network'] === 'ap' && (string) $post['actor_id'] !== '') {
            $actors[(string) $post['actor_id']] = true;
        }
    }
    $didToActors = ap_wafrn_lookup_actor_links(array_keys($dids), array_keys($actors));
    $plan = ap_wafrn_plan($posts, $didToActors);
    $drop = array_fill_keys($plan['drop'], true);
    $undecided = [];
    foreach ($bskyAt as $pi) {
        $id = (string) $posts[$pi]['id'];
        if (isset($drop[$id])) {
            continue;
        }
        if (ap_wafrn_post_identity((string) ($posts[$pi]['fediverse_id'] ?? '')) !== '') {
            continue;
        }
        $did = (string) $posts[$pi]['author_did'];
        if ($did === '' || empty($didToActors[$did]) || (int) $posts[$pi]['created_at'] <= 0) {
            continue;
        }
        $undecided[] = $pi;
    }
    if ($undecided !== []) {
        $extra = ap_wafrn_lookup_fallback_events($undecided, $posts, $didToActors);
        if ($extra !== []) {
            $again = ap_wafrn_plan(array_merge($posts, $extra), $didToActors);
            // Extra events can invalidate a previously unique match.
            $drop = array_fill_keys($again['drop'], true);
        }
    }
    ap_wafrn_remember_pairs($plan['learn']);
    if ($drop === []) {
        return $items;
    }
    $skip = [];
    foreach ($bskyAt as $pi) {
        if (isset($drop[(string) $posts[$pi]['id']])) {
            $skip[(int) $posts[$pi]['_index']] = true;
        }
    }
    $out = [];
    foreach ($items as $index => $item) {
        if (!isset($skip[$index])) {
            $out[] = $item;
        }
    }

    return $out;
}

/**
 * Object identities already present on a ranked list. Event rows that have
 * not yet stored `o` are resolved with one primary-key lookup so an older
 * Bluesky page cannot reintroduce a twin of an earlier ActivityPub post.
 *
 * @param list<array<string,mixed>> $ranked
 * @return array<string,true>
 */
function ap_wafrn_ranked_identities(array $ranked): array
{
    $seen = [];
    $missing = [];
    foreach ($ranked as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $object = ap_wafrn_post_identity((string) ($entry['o'] ?? ''));
        if ($object !== '') {
            $seen[$object] = true;
        }
        $kind = (string) ($entry['k'] ?? '');
        if ($kind === 'outbox') {
            $id = ap_wafrn_post_identity((string) ($entry['id'] ?? ''));
            if ($id !== '') {
                $seen[$id] = true;
            }
        } elseif ($kind === 'event' && $object === '') {
            $id = (int) ($entry['id'] ?? 0);
            if ($id > 0) {
                $missing[$id] = true;
            }
        }
    }
    if ($missing !== [] && function_exists('ap_db')) {
        try {
            foreach (array_chunk(array_keys($missing), 200) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $st = ap_db()->prepare("SELECT object_id FROM events WHERE id IN ($ph)");
                $st->execute($chunk);
                foreach ($st->fetchAll() ?: [] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $id = ap_wafrn_post_identity((string) ($row['object_id'] ?? ''));
                    if ($id !== '') {
                        $seen[$id] = true;
                    }
                }
            }
        } catch (Throwable $e) {
            // The page filter still drops a twin that lands in the same window.
        }
    }

    return $seen;
}

/** Remember Wafrn alsoKnownAs DIDs from an actor document already being fetched. */
function ap_wafrn_remember_actor_document(string $actorId, array $doc): void
{
    $aka = $doc['alsoKnownAs'] ?? $doc['also_known_as'] ?? null;
    $pairs = [];
    foreach (ap_wafrn_dids_from_also_known_as($aka) as $did) {
        $pairs[] = ['actor_id' => $actorId, 'bsky_did' => $did];
    }
    ap_wafrn_remember_pairs($pairs);
}

function ap_wafrn_did_is_linked(string $did): bool
{
    static $memo = [];
    $did = trim($did);
    if ($did === '' || !str_starts_with($did, 'did:')) {
        return false;
    }
    if (array_key_exists($did, $memo)) {
        return $memo[$did];
    }
    if (!empty($GLOBALS['ap_wafrn_actors_missing']) || !function_exists('ap_db')) {
        $memo[$did] = false;

        return false;
    }
    try {
        $st = ap_db()->prepare('SELECT 1 FROM wafrn_bsky_actors WHERE bsky_did = ? LIMIT 1');
        $st->execute([$did]);
        $memo[$did] = $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        ap_wafrn_mark_missing_table($e);
        $memo[$did] = false;
    }

    return $memo[$did];
}

/**
 * The fediverse post a Bluesky card mirrors, for the card's data-fedi-twin
 * alias (Rust: wafrn_crosspost::stamp_fedi_twins). The browser's seen-card
 * check then drops whichever copy of a Wafrn dual-publish arrives second,
 * even across live polls. Order: the record carried on the card, the status
 * stamp, then bsky_post_links. Returns '' when the post mirrors nothing.
 *
 * @param array<string,mixed>|null $record
 */
function ap_wafrn_bsky_fedi_twin(string $uri, ?array $record = null, string $stamped = ''): string
{
    static $memo = [];
    $uri = rtrim(trim($uri), '/');
    if (!str_starts_with($uri, 'at://')) {
        return '';
    }
    $pick = static function (string $raw): string {
        $id = ap_wafrn_post_identity($raw);
        return str_starts_with($id, 'https://') && !str_starts_with($id, 'https://bsky.app/') ? $id : '';
    };
    foreach ([(string) ($record['fediverseId'] ?? ''), $stamped] as $raw) {
        $id = $pick($raw);
        if ($id !== '') {
            return $id;
        }
    }
    if (array_key_exists($uri, $memo)) {
        return $memo[$uri];
    }
    $link = function_exists('ap_bsky_post_link_by_uri') ? ap_bsky_post_link_by_uri($uri) : null;
    $memo[$uri] = is_array($link) ? $pick((string) ($link['fediverse_id'] ?? '')) : '';

    return $memo[$uri];
}

/** @param array<string,mixed> $st */
function ap_wafrn_status_did(array $st): string
{
    $did = trim((string) ($st['author_did'] ?? ''));
    if (str_starts_with($did, 'did:')) {
        return $did;
    }
    $account = is_array($st['account'] ?? null) ? $st['account'] : [];
    $id = trim((string) ($account['id'] ?? ''));
    if (str_starts_with($id, 'did:')) {
        return $id;
    }
    $uri = trim((string) ($st['uri'] ?? ''));
    if (preg_match('~^at://(did:[^/]+)/~', $uri, $m)) {
        return $m[1];
    }
    $post = is_array($st['bsky_post'] ?? null) ? $st['bsky_post'] : [];
    $postDid = trim((string) ($post['author']['did'] ?? ''));
    if (str_starts_with($postDid, 'did:')) {
        return $postDid;
    }

    return '';
}

function ap_wafrn_plain_text(string $text): string
{
    $withBreaks = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
    $withBreaks = preg_replace('/<\/p>\s*<p[^>]*>/i', "\n\n", $withBreaks) ?? $withBreaks;
    $plain = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return trim($plain);
}

/**
 * @param array<string,mixed> $item
 * @return array{id:string,network:string,object_id:string,fediverse_id:string,actor_id:string,author_did:string,created_at:int,text:string}|null
 */
function ap_wafrn_post_from_item(array $item): ?array
{
    $kind = (string) ($item['kind'] ?? '');
    $row = is_array($item['row'] ?? null) ? $item['row'] : null;
    if ($row !== null && $kind !== '') {
        if ($kind === 'bsky') {
            $uri = rtrim(trim((string) ($row['bsky_uri'] ?? ($row['post']['uri'] ?? ''))), '/');
            if (!str_starts_with($uri, 'at://')) {
                return null;
            }
            $ts = (int) ($item['sort'] ?? 0);
            if ($ts <= 0) {
                $raw = (string) ($row['indexed_at'] ?? ($row['post']['indexedAt'] ?? ($row['post']['record']['createdAt'] ?? '')));
                $ts = strtotime($raw) ?: 0;
            }

            return [
                'id' => $uri,
                'network' => 'bsky',
                'object_id' => '',
                'fediverse_id' => (string) ($row['fediverse_id'] ?? ''),
                'actor_id' => '',
                'author_did' => (string) ($row['post']['author']['did'] ?? ($row['author_did'] ?? '')),
                'created_at' => $ts,
                'text' => (string) ($row['post']['record']['text'] ?? ($row['text'] ?? '')),
            ];
        }
        if ($kind === 'event') {
            $object = (string) ($row['object_id'] ?? '');
            if ($object === '') {
                return null;
            }
            $ts = (int) ($item['sort'] ?? 0);
            if ($ts <= 0) {
                $ts = strtotime((string) ($row['created_at'] ?? '')) ?: 0;
            }

            return [
                'id' => 'event:' . $object,
                'network' => 'ap',
                'object_id' => $object,
                'fediverse_id' => '',
                'actor_id' => (string) ($row['actor_id'] ?? ''),
                'author_did' => '',
                'created_at' => $ts,
                'text' => (string) ($row['summary'] ?? ''),
            ];
        }
        if ($kind === 'outbox') {
            $object = (string) ($row['id'] ?? '');
            if ($object === '') {
                return null;
            }
            $ts = (int) ($item['sort'] ?? 0);
            if ($ts <= 0) {
                $ts = strtotime((string) ($row['published'] ?? '')) ?: 0;
            }

            return [
                'id' => 'outbox:' . $object,
                'network' => 'ap',
                'object_id' => $object,
                'fediverse_id' => '',
                'actor_id' => (string) ($row['actor_id'] ?? ''),
                'author_did' => '',
                'created_at' => $ts,
                'text' => (string) ($row['content_text'] ?? ($row['content'] ?? '')),
            ];
        }
        if ($kind === 'boost') {
            $object = (string) ($row['object_id'] ?? '');
            if (!str_starts_with($object, 'http')) {
                return null;
            }
            $ts = (int) ($item['sort'] ?? 0);

            return [
                'id' => 'boost:' . $object,
                'network' => 'ap',
                'object_id' => $object,
                'fediverse_id' => '',
                'actor_id' => (string) ($row['actor_id'] ?? ''),
                'author_did' => '',
                'created_at' => $ts,
                'text' => (string) ($row['summary'] ?? ($row['content'] ?? '')),
            ];
        }

        return null;
    }
    $source = (string) ($item['source'] ?? '');
    $sid = (string) ($item['id'] ?? '');
    if ($source === 'rss' || str_starts_with($sid, 'rss:')) {
        return null;
    }
    $uri = rtrim(trim((string) ($item['uri'] ?? $item['url'] ?? '')), '/');
    $isBsky = $source === 'bluesky' || str_starts_with($uri, 'at://') || str_starts_with($sid, 'bsky:');
    if ($isBsky) {
        if (!str_starts_with($uri, 'at://')) {
            return null;
        }

        return [
            'id' => $uri,
            'network' => 'bsky',
            'object_id' => '',
            'fediverse_id' => (string) ($item['fediverse_id'] ?? ''),
            'actor_id' => '',
            'author_did' => ap_wafrn_status_did($item),
            'created_at' => strtotime((string) ($item['created_at'] ?? '')) ?: 0,
            'text' => (string) ($item['content'] ?? ''),
        ];
    }
    if (!str_starts_with($uri, 'http')) {
        return null;
    }
    $account = is_array($item['account'] ?? null) ? $item['account'] : [];
    $actor = (string) ($account['uri'] ?? ($account['url'] ?? ''));

    return [
        'id' => 'ap:' . $uri,
        'network' => 'ap',
        'object_id' => $uri,
        'fediverse_id' => '',
        'actor_id' => $actor,
        'author_did' => '',
        'created_at' => strtotime((string) ($item['created_at'] ?? '')) ?: 0,
        'text' => (string) ($item['content'] ?? ''),
    ];
}

/**
 * @param list<string> $uris
 * @return array<string,string>
 */
function ap_wafrn_lookup_post_links(array $uris): array
{
    $uris = array_values(array_unique(array_filter($uris, static fn($uri): bool => is_string($uri) && str_starts_with($uri, 'at://'))));
    if ($uris === [] || !function_exists('ap_db')) {
        return [];
    }
    $out = [];
    try {
        foreach (array_chunk($uris, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = ap_db()->prepare("SELECT bsky_uri, fediverse_id FROM bsky_post_links WHERE bsky_uri IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll() ?: [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $fedi = trim((string) ($row['fediverse_id'] ?? ''));
                if ($fedi !== '') {
                    $out[(string) $row['bsky_uri']] = $fedi;
                }
            }
        }
    } catch (Throwable $e) {
        return [];
    }

    return $out;
}

/**
 * @param list<string> $dids
 * @param list<string> $actors
 * @return array<string,list<string>>
 */
function ap_wafrn_lookup_actor_links(array $dids, array $actors): array
{
    if (!empty($GLOBALS['ap_wafrn_actors_missing']) || !function_exists('ap_db')) {
        return [];
    }
    $dids = array_values(array_filter($dids, static fn($did): bool => is_string($did) && str_starts_with($did, 'did:')));
    $actorIds = [];
    foreach ($actors as $actor) {
        $id = ap_wafrn_post_identity((string) $actor);
        if ($id !== '') {
            $actorIds[$id] = true;
        }
    }
    $actorIds = array_keys($actorIds);
    if ($dids === [] && $actorIds === []) {
        return [];
    }
    try {
        $where = [];
        $params = [];
        if ($dids !== []) {
            $where[] = 'bsky_did IN (' . implode(',', array_fill(0, count($dids), '?')) . ')';
            array_push($params, ...$dids);
        }
        if ($actorIds !== []) {
            $where[] = 'actor_id IN (' . implode(',', array_fill(0, count($actorIds), '?')) . ')';
            array_push($params, ...$actorIds);
        }
        $st = ap_db()->prepare('SELECT actor_id, bsky_did FROM wafrn_bsky_actors WHERE ' . implode(' OR ', $where));
        $st->execute($params);
        $map = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $did = (string) ($row['bsky_did'] ?? '');
            $actor = (string) ($row['actor_id'] ?? '');
            if ($did !== '' && $actor !== '') {
                $map[$did][] = $actor;
            }
        }

        return $map;
    } catch (Throwable $e) {
        ap_wafrn_mark_missing_table($e);

        return [];
    }
}

/**
 * @param list<int> $indexes
 * @param list<array<string,mixed>> $posts
 * @param array<string,list<string>> $didToActors
 * @return list<array<string,mixed>>
 */
function ap_wafrn_lookup_fallback_events(array $indexes, array $posts, array $didToActors): array
{
    if (!function_exists('ap_db')) {
        return [];
    }
    $actors = [];
    $min = PHP_INT_MAX;
    $max = 0;
    foreach ($indexes as $pi) {
        $did = (string) ($posts[$pi]['author_did'] ?? '');
        foreach ($didToActors[$did] ?? [] as $actor) {
            $id = ap_wafrn_post_identity((string) $actor);
            if ($id === '') {
                continue;
            }
            $actors[$id] = true;
            $actors[$id . '/'] = true;
        }
        $ts = (int) ($posts[$pi]['created_at'] ?? 0);
        if ($ts > 0) {
            $min = min($min, $ts - 600);
            $max = max($max, $ts + 600);
        }
    }
    if ($actors === [] || $min > $max) {
        return [];
    }
    // created_at is text. A suffix-wide upper bound covers both `Z` and `+00:00`.
    $from = gmdate('Y-m-d\TH:i:s', $min);
    $to = gmdate('Y-m-d\TH:i:s', $max) . '~';
    try {
        $ids = array_keys($actors);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = ap_db()->prepare(
            "SELECT actor_id, object_id, summary, created_at FROM events
             WHERE actor_id IN ($ph)
               AND created_at >= ? AND created_at <= ?
               AND type IN ('Create', 'Announce', 'Quote', 'QuotePost')
               AND action_taken IN ('log', 'local_observe')
             ORDER BY created_at DESC
             LIMIT 64"
        );
        $st->execute(array_merge($ids, [$from, $to]));
        $rows = $st->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
    if (count($rows) >= 64) {
        return [];
    }
    $extra = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $object = (string) ($row['object_id'] ?? '');
        if ($object === '') {
            continue;
        }
        $extra[] = [
            'id' => 'fallback:' . $object,
            'network' => 'ap',
            'object_id' => $object,
            'fediverse_id' => '',
            'actor_id' => (string) ($row['actor_id'] ?? ''),
            'author_did' => '',
            'created_at' => strtotime((string) ($row['created_at'] ?? '')) ?: 0,
            'text' => (string) ($row['summary'] ?? ''),
        ];
    }

    return $extra;
}

/** @param list<array{actor_id?:string,bsky_did?:string}> $pairs */
function ap_wafrn_remember_pairs(array $pairs): void
{
    if ($pairs === [] || !empty($GLOBALS['ap_wafrn_actors_missing']) || !function_exists('ap_db')) {
        return;
    }
    try {
        $st = ap_db()->prepare(
            'INSERT INTO wafrn_bsky_actors (actor_id, bsky_did, updated_at) VALUES (?, ?, ?)
             ON CONFLICT (actor_id, bsky_did) DO NOTHING'
        );
        $now = gmdate('c');
        foreach ($pairs as $pair) {
            if (!is_array($pair)) {
                continue;
            }
            $actor = ap_wafrn_post_identity((string) ($pair['actor_id'] ?? ''));
            $did = trim((string) ($pair['bsky_did'] ?? ''));
            if ($actor === '' || !str_starts_with($did, 'did:')) {
                continue;
            }
            $st->execute([$actor, $did, $now]);
        }
    } catch (Throwable $e) {
        ap_wafrn_mark_missing_table($e);
    }
}

function ap_wafrn_mark_missing_table(Throwable $e): void
{
    $message = $e->getMessage();
    if (str_contains($message, 'wafrn_bsky_actors') || str_contains($message, '42P01')) {
        $GLOBALS['ap_wafrn_actors_missing'] = true;
    }
}

/**
 * Notification side of the cross-post dedupe (Rust: wafrn_crosspost::twin_mention_ids).
 * A Wafrn user with a linked Bluesky account reaches the owner twice for one
 * mention: an ActivityPub Note and a Bluesky notification. The fediverse copy
 * stays. A Bluesky mention row is a twin when its record's fediverseId
 * (bsky_post_links) names a post the owner also got as a fediverse mention, or
 * its DID is a learned Wafrn actor link and that actor sent the owner a mention
 * within 10 minutes with the same text once mentions and links are removed.
 * Database reads, not the page, so a twin on another page still counts.
 *
 * @param list<int> $ids mentions.id values
 * @return array<int,true>
 */
function ap_wafrn_twin_mention_ids(int $ownerUserId, array $ids): array
{
    $out = ap_wafrn_twin_mention_ids_wafrn($ownerUserId, $ids);
    $rest = array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => !isset($out[$id])));
    foreach (ap_bridgy_twin_mention_ids($ownerUserId, $rest) as $id => $_) {
        $out[$id] = true;
    }
    $rest = array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => !isset($out[$id])));
    foreach (ap_wafrn_twin_interaction_ids($ownerUserId, $rest) as $id => $_) {
        $out[$id] = true;
    }

    return $out;
}

/**
 * Likes and boosts from a dual-published account (Rust: wafrn_crosspost::twin_interaction_ids).
 * Wafrn keeps one post for the owner's Note and its Bluesky mirror, and a
 * Wafrn user with Bluesky on likes or boosts it on both networks. The
 * fediverse copy stays: a Bluesky like/repost row is a twin when a fediverse
 * Like/Announce of the same post and kind exists from that account's learned
 * Wafrn link, or from the actor its handle spells (user.host or user.at.host).
 *
 * @param list<int> $ids mentions.id values
 * @return array<int,true>
 */
function ap_wafrn_twin_interaction_ids(int $ownerUserId, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if ($ownerUserId < 1 || $ids === [] || !function_exists('ap_db')) {
        return [];
    }
    $out = [];
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = ap_db()->prepare(
            "SELECT id, actor_id, object_id, activity_id FROM mentions
             WHERE owner_user_id = ? AND id IN ($ph) AND deleted_at IS NULL
               AND activity_id LIKE 'at://%'
               AND COALESCE(activity_type, '') IN ('Like', 'Announce')"
        );
        $st->execute(array_merge([$ownerUserId], $ids));
        $cands = [];
        $dids = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $prefix = ap_wafrn_interaction_prefix((string) ($row['object_id'] ?? ''));
            if ($prefix === '') {
                continue;
            }
            $did = '';
            if (preg_match('~^at://(did:[^/]+)/~', (string) ($row['activity_id'] ?? ''), $m)) {
                $did = $m[1];
                $dids[$did] = true;
            }
            $cands[] = [(int) $row['id'], $prefix, $did, ap_wafrn_bsky_handle_of_actor((string) ($row['actor_id'] ?? ''))];
        }
        if ($cands === []) {
            return [];
        }
        $linked = [];
        if ($dids !== []) {
            try {
                $dph = implode(',', array_fill(0, count($dids), '?'));
                $lst = ap_db()->prepare("SELECT bsky_did, actor_id FROM wafrn_bsky_actors WHERE bsky_did IN ($dph)");
                $lst->execute(array_keys($dids));
                foreach ($lst->fetchAll() ?: [] as $link) {
                    $linked[(string) $link['bsky_did']][ap_wafrn_post_identity((string) $link['actor_id'])] = true;
                }
            } catch (Throwable $e) {
                // Missing link table: the handle check still runs.
            }
        }
        $fst = ap_db()->prepare(
            "SELECT m.actor_id, ra.username FROM mentions m
             LEFT JOIN remote_actors ra ON ra.actor_id = m.actor_id
             WHERE m.owner_user_id = ? AND m.deleted_at IS NULL
               AND m.object_id LIKE ? ESCAPE '\\'
               AND COALESCE(m.activity_id, '') NOT LIKE 'at://%'
               AND COALESCE(m.actor_id, '') NOT LIKE 'https://bsky.app/%'
             LIMIT 64"
        );
        foreach ($cands as [$id, $prefix, $did, $handle]) {
            $links = $linked[$did] ?? [];
            if ($links === [] && $handle === '') {
                continue;
            }
            $fst->execute([$ownerUserId, addcslashes($prefix, '\\%_') . '%']);
            foreach ($fst->fetchAll() ?: [] as $fedi) {
                $actor = (string) ($fedi['actor_id'] ?? '');
                if (isset($links[ap_wafrn_post_identity($actor)])
                    || ($handle !== '' && ap_wafrn_handle_spells_fedi_actor($handle, $actor, (string) ($fedi['username'] ?? '')))) {
                    $out[$id] = true;
                    break;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-wafrn] interaction twin check: ' . $e->getMessage());
    }

    return $out;
}

/** target#like- / target#reblog- from a stored interaction object id, or ''. */
function ap_wafrn_interaction_prefix(string $objectId): string
{
    if (!preg_match('~^(https://[^#]+)#(like|reblog)-~', trim($objectId), $m)) {
        return '';
    }

    return $m[1] . '#' . $m[2] . '-';
}

/** Lowercased handle from a bsky.app profile URL or bare handle, or '' (DIDs too). */
function ap_wafrn_bsky_handle_of_actor(string $actor): string
{
    $actor = rtrim(trim($actor), '/');
    if (stripos($actor, 'https://bsky.app/profile/') === 0) {
        $actor = substr($actor, 25);
    }
    $handle = strtolower(ltrim($actor, '@'));
    if (!str_contains($handle, '.') || str_starts_with($handle, 'did:') || strpbrk($handle, "/?#@ :") !== false) {
        return '';
    }

    return $handle;
}

/** True when a Bluesky handle is the fediverse actor's own name on its host (user.host or user.at.host). */
function ap_wafrn_handle_spells_fedi_actor(string $handle, string $actor, string $cachedUsername = ''): bool
{
    if (str_ends_with($handle, '.ap.brid.gy')) {
        return false;
    }
    if (!preg_match('~^https://([^/?#]+)(/[^?#]*)?$~i', rtrim(trim($actor), '/'), $m)) {
        return false;
    }
    $host = strtolower($m[1]);
    if (!str_ends_with($handle, '.' . $host)) {
        return false;
    }
    $user = substr($handle, 0, -strlen('.' . $host));
    if (str_ends_with($user, '.at')) {
        $user = substr($user, 0, -3);
    }
    if ($user === '' || str_contains($user, '.')) {
        return false;
    }
    $norm = static fn(string $s): string => str_replace('_', '-', strtolower($s));
    $cached = explode('@', ltrim(trim($cachedUsername), '@'))[0];
    $path = (string) ($m[2] ?? '');
    $last = ltrim((string) substr($path, (int) strrpos($path, '/') + 1), '@');

    return ($cached !== '' && $norm($cached) === $norm($user)) || ($last !== '' && $norm($last) === $norm($user));
}

/**
 * Bridgy Fed copies of fediverse mentions (Rust: wafrn_crosspost::bridgy_twin_mention_ids).
 * A fediverse account bridged to Bluesky is user.host.ap.brid.gy there, and
 * when it mentions the owner Bridgy also mentions the owner's Bluesky account,
 * so one reply arrives twice. The fediverse copy stays: a Bluesky mention row
 * is a twin when its author is user.host.ap.brid.gy, an actor on host with that
 * Bridgy handle sent the owner a fediverse mention within an hour, and the
 * texts match once mentions and links are removed.
 *
 * @param list<int> $ids mentions.id values
 * @return array<int,true>
 */
function ap_bridgy_twin_mention_ids(int $ownerUserId, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if ($ownerUserId < 1 || $ids === [] || !function_exists('ap_db')) {
        return [];
    }
    $out = [];
    $window = 3600;
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = ap_db()->prepare(
            "SELECT id, actor_id, content, created_at FROM mentions
             WHERE owner_user_id = ? AND id IN ($ph) AND deleted_at IS NULL
               AND activity_id LIKE 'at://%'
               AND lower(COALESCE(actor_id, '')) LIKE '%.ap.brid.gy'
               AND COALESCE(activity_type, '') IN ('Create', 'Quote')"
        );
        $st->execute(array_merge([$ownerUserId], $ids));
        foreach ($st->fetchAll() ?: [] as $row) {
            $handle = ap_bridgy_handle_of_bsky_actor((string) ($row['actor_id'] ?? ''));
            $host = $handle !== '' ? ap_bridgy_handle_host($handle) : '';
            $ts = strtotime((string) ($row['created_at'] ?? '')) ?: 0;
            $text = ap_wafrn_twin_text((string) ($row['content'] ?? ''));
            if ($host === '' || $ts <= 0 || $text === '') {
                continue;
            }
            $pattern = 'https://' . addcslashes($host, '\\%_') . '/%';
            $fst = ap_db()->prepare(
                "SELECT m.actor_id, ra.username, m.content, m.created_at
                 FROM mentions m
                 LEFT JOIN remote_actors ra ON ra.actor_id = m.actor_id
                 WHERE m.owner_user_id = ? AND m.deleted_at IS NULL
                   AND lower(m.actor_id) LIKE ?
                   AND m.created_at >= ? AND m.created_at <= ?
                   AND COALESCE(m.activity_id, '') NOT LIKE 'at://%'
                 ORDER BY m.id DESC LIMIT 32"
            );
            $fst->execute([$ownerUserId, $pattern, gmdate('Y-m-d\TH:i:s', $ts - $window), gmdate('Y-m-d\TH:i:s', $ts + $window) . '~']);
            foreach ($fst->fetchAll() ?: [] as $fedi) {
                $fediTs = strtotime((string) ($fedi['created_at'] ?? '')) ?: 0;
                if ($fediTs > 0 && abs($fediTs - $ts) <= $window
                    && ap_bridgy_handle_for_fedi_actor((string) ($fedi['actor_id'] ?? ''), (string) ($fedi['username'] ?? '')) === $handle
                    && ap_wafrn_twin_texts_match($text, ap_wafrn_twin_text((string) ($fedi['content'] ?? '')))) {
                    $out[(int) $row['id']] = true;
                    break;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-wafrn] bridgy twin mention check: ' . $e->getMessage());
    }

    return $out;
}

/** user.host.ap.brid.gy (lowercased) from a Bluesky actor URL or handle, or ''. */
function ap_bridgy_handle_of_bsky_actor(string $actor): string
{
    $actor = rtrim(trim($actor), '/');
    if (stripos($actor, 'https://bsky.app/profile/') === 0) {
        $actor = substr($actor, 25);
    }
    $handle = strtolower(ltrim($actor, '@'));
    if (!str_ends_with($handle, '.ap.brid.gy') || strpbrk($handle, "/?#@ ") !== false) {
        return '';
    }
    $inner = substr($handle, 0, -strlen('.ap.brid.gy'));

    return str_contains($inner, '.') ? $handle : '';
}

/** The fediverse host inside a Bridgy handle: user.host.ap.brid.gy -> host. */
function ap_bridgy_handle_host(string $handle): string
{
    if (!str_ends_with($handle, '.ap.brid.gy')) {
        return '';
    }
    $inner = substr($handle, 0, -strlen('.ap.brid.gy'));
    $dot = strpos($inner, '.');

    return $dot === false ? '' : substr($inner, $dot + 1);
}

/** The Bridgy Fed Bluesky handle of a fediverse actor (username with _ as -, host, .ap.brid.gy), or ''. */
function ap_bridgy_handle_for_fedi_actor(string $actor, string $cachedUsername = ''): string
{
    $actor = rtrim(trim($actor), '/');
    if (!preg_match('~^https://([^/?#]+)(?:/([^?#]*))?$~i', $actor, $m)) {
        return '';
    }
    $host = strtolower($m[1]);
    if (str_ends_with($host, 'brid.gy')) {
        return '';
    }
    $path = (string) ($m[2] ?? '');
    $user = ltrim(trim($cachedUsername), '@');
    if ($user === '' && preg_match('~^(?:users/|@)([^/]+)$~', $path, $pm)) {
        $user = rawurldecode($pm[1]);
    }
    $user = explode('@', $user)[0];
    if ($user === '' || !preg_match('/^[A-Za-z0-9_.\-]+$/', $user)) {
        return '';
    }

    return strtolower(str_replace('_', '-', $user)) . '.' . $host . '.ap.brid.gy';
}

/** Wafrn half of ap_wafrn_twin_mention_ids (fediverseId link or learned DID link + same text). */
function ap_wafrn_twin_mention_ids_wafrn(int $ownerUserId, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if ($ownerUserId < 1 || $ids === [] || !function_exists('ap_db')) {
        return [];
    }
    $out = [];
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = ap_db()->prepare(
            "SELECT id, activity_id, content, created_at FROM mentions
             WHERE owner_user_id = ? AND id IN ($ph) AND deleted_at IS NULL
               AND activity_id LIKE 'at://%'
               AND COALESCE(activity_type, '') IN ('Create', 'Quote')"
        );
        $st->execute(array_merge([$ownerUserId], $ids));
        $cands = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $uri = trim((string) ($row['activity_id'] ?? ''));
            if (!str_contains($uri, '/app.bsky.feed.post/')) {
                continue;
            }
            $did = preg_match('~^at://(did:[^/]+)/~', $uri, $m) ? $m[1] : '';
            $cands[] = [
                'id' => (int) $row['id'],
                'uri' => $uri,
                'did' => $did,
                'text' => (string) ($row['content'] ?? ''),
                'created_at' => strtotime((string) ($row['created_at'] ?? '')) ?: 0,
            ];
        }
        if ($cands === []) {
            return [];
        }

        $links = ap_wafrn_lookup_post_links(array_column($cands, 'uri'));
        $fediOf = [];
        foreach ($cands as $cand) {
            $fedi = ap_wafrn_post_identity((string) ($links[$cand['uri']] ?? ''));
            if (str_starts_with($fedi, 'https://') && !str_starts_with($fedi, 'https://bsky.app/')) {
                $fediOf[$cand['id']] = $fedi;
            }
        }
        if ($fediOf !== []) {
            $objects = [];
            foreach ($fediOf as $fedi) {
                $objects[] = $fedi;
                $objects[] = $fedi . '/';
            }
            $ph = implode(',', array_fill(0, count($objects), '?'));
            $st = ap_db()->prepare(
                "SELECT object_id FROM mentions
                 WHERE owner_user_id = ? AND deleted_at IS NULL AND object_id IN ($ph)
                   AND COALESCE(activity_id, '') NOT LIKE 'at://%'"
            );
            $st->execute(array_merge([$ownerUserId], $objects));
            $seen = [];
            foreach ($st->fetchAll() ?: [] as $row) {
                $seen[ap_wafrn_post_identity((string) ($row['object_id'] ?? ''))] = true;
            }
            foreach ($fediOf as $id => $fedi) {
                if (isset($seen[$fedi])) {
                    $out[$id] = true;
                }
            }
        }

        $undecided = array_values(array_filter($cands, static fn(array $c): bool => !isset($out[$c['id']])
            && !isset($fediOf[$c['id']]) && str_starts_with($c['did'], 'did:') && $c['created_at'] > 0));
        if ($undecided === []) {
            return $out;
        }
        $didToActors = ap_wafrn_lookup_actor_links(array_column($undecided, 'did'), []);
        $actors = [];
        $min = PHP_INT_MAX;
        $max = 0;
        foreach ($undecided as $cand) {
            foreach ($didToActors[$cand['did']] ?? [] as $actor) {
                $id = ap_wafrn_post_identity((string) $actor);
                if ($id !== '') {
                    $actors[$id] = true;
                    $actors[$id . '/'] = true;
                }
            }
            if (isset($didToActors[$cand['did']])) {
                $min = min($min, $cand['created_at'] - 600);
                $max = max($max, $cand['created_at'] + 600);
            }
        }
        if ($actors === [] || $min > $max) {
            return $out;
        }
        $actorIds = array_keys($actors);
        $ph = implode(',', array_fill(0, count($actorIds), '?'));
        $st = ap_db()->prepare(
            "SELECT actor_id, content, created_at FROM mentions
             WHERE owner_user_id = ? AND deleted_at IS NULL AND actor_id IN ($ph)
               AND created_at >= ? AND created_at <= ?
               AND COALESCE(activity_id, '') NOT LIKE 'at://%'
             ORDER BY id DESC LIMIT 64"
        );
        $st->execute(array_merge([$ownerUserId], $actorIds, [gmdate('Y-m-d\TH:i:s', $min), gmdate('Y-m-d\TH:i:s', $max) . '~']));
        $fediRows = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $fediRows[] = [
                ap_wafrn_post_identity((string) ($row['actor_id'] ?? '')),
                strtotime((string) ($row['created_at'] ?? '')) ?: 0,
                ap_wafrn_twin_text((string) ($row['content'] ?? '')),
            ];
        }
        foreach ($undecided as $cand) {
            $linked = [];
            foreach ($didToActors[$cand['did']] ?? [] as $actor) {
                $linked[ap_wafrn_post_identity((string) $actor)] = true;
            }
            if ($linked === []) {
                continue;
            }
            $text = ap_wafrn_twin_text($cand['text']);
            foreach ($fediRows as [$actor, $created, $fediText]) {
                if (isset($linked[$actor]) && $created > 0 && abs($created - $cand['created_at']) <= 600
                    && ap_wafrn_twin_texts_match($text, $fediText)) {
                    $out[$cand['id']] = true;
                    break;
                }
            }
        }
    } catch (Throwable $e) {
        ap_wafrn_mark_missing_table($e);
        error_log('[ap-wafrn] twin mention check: ' . $e->getMessage());
    }

    return $out;
}

/** Mention text without anchors, @mentions, #tags, "↪ QT" lines, links, bare domains, or whitespace. */
function ap_wafrn_twin_text(string $raw): string
{
    // Mentions, links, and hashtags are anchors in the Note HTML; their text differs per side.
    $raw = preg_replace('~<a\b[^>]*>.*?</a>~isu', ' ', $raw) ?? $raw;
    $plain = ap_wafrn_plain_text($raw);
    $plain = preg_replace('/^\s*↪ QT \S*\s*$/mu', ' ', $plain) ?? $plain;
    $plain = preg_replace('/(?:^|\s)[@#][\w.\-]+(?:@[\w.\-]+)?/u', ' ', $plain) ?? $plain;
    $plain = preg_replace('~https?://\S+~iu', ' ', $plain) ?? $plain;
    $plain = preg_replace('~(?:^|\s)[\w\-]+(?:\.[\w\-]+)+(?:/\S*)?~u', ' ', $plain) ?? $plain;

    return mb_strtolower(ap_wafrn_normalize_text($plain), 'UTF-8');
}

/** Same text, or (Bluesky's 300-character cut) one copy starts with the other. */
function ap_wafrn_twin_texts_match(string $a, string $b): bool
{
    if ($a === '' || $b === '') {
        return false;
    }
    if ($a === $b) {
        return true;
    }
    $a = rtrim($a, '….');
    $b = rtrim($b, '….');
    $shorter = min(mb_strlen($a, 'UTF-8'), mb_strlen($b, 'UTF-8'));

    return $shorter >= 24 && (str_starts_with($a, $b) || str_starts_with($b, $a));
}

/** The mentions.id behind a notification item (entity or page pool row). */
function ap_wafrn_notification_mention_db_id(mixed $item): int
{
    if (!is_array($item)) {
        return 0;
    }
    $row = is_array($item['row'] ?? null) ? $item['row'] : null;
    if ($row !== null) {
        $kind = (string) ($item['kind'] ?? 'mention');
        return $kind === 'mention' ? max(0, (int) ($row['id'] ?? 0)) : 0;
    }
    $type = (string) ($item['type'] ?? '');
    // Favourites and boosts are mentions rows too (ap_wafrn_twin_interaction_ids).
    if (!in_array($type, ['mention', 'quote', 'status', 'favourite', 'reblog'], true)) {
        return 0;
    }
    $raw = preg_replace('/\D/', '', (string) ($item['id'] ?? '')) ?? '';
    if ($raw === '' || strlen($raw) > 19) {
        return 0;
    }
    $id = (int) $raw;
    if ($id > 0 && $id < 1000000) {
        return $id;
    }
    if ($id >= 1000000000000000000 && intdiv($id % 1000000000, 100000000) === 5) {
        return $id % 100000000;
    }

    return 0;
}

/**
 * Drop Bluesky copies of Wafrn mentions from a notification list.
 *
 * @param array<int,mixed> $items
 * @return array<int,mixed> a list, or the surviving keys when $keepKeys
 */
function ap_notifications_drop_wafrn_twins(array $items, int $ownerUserId, bool $keepKeys = false): array
{
    if ($items === [] || $ownerUserId < 1) {
        return $items;
    }
    $ids = [];
    foreach ($items as $index => $item) {
        $id = ap_wafrn_notification_mention_db_id($item);
        if ($id > 0) {
            $ids[$index] = $id;
        }
    }
    if ($ids === []) {
        return $items;
    }
    $twins = ap_wafrn_twin_mention_ids($ownerUserId, array_values($ids));
    if ($twins === []) {
        return $items;
    }
    $out = [];
    foreach ($items as $index => $item) {
        if (isset($ids[$index]) && isset($twins[$ids[$index]])) {
            continue;
        }
        if ($keepKeys) {
            $out[$index] = $item;
        } else {
            $out[] = $item;
        }
    }

    return $out;
}
