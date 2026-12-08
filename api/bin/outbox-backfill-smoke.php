<?php
/**
 * Remote outbox backfill smoke (no network, no database).
 *
 * Loads the real ap_outbox_backfill_actor and its addressing helpers from
 * ap-inbox.php with stubbed fetches, an in-memory events table and a
 * recording ap_metrics_record. Checks page walking (`first`, `next`), the
 * known-post stop, and that only the actor's own public/unlisted posts on its
 * own host are stored, with CW and visibility kept.
 *
 * Usage: php api/bin/outbox-backfill-smoke.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$source = (string) file_get_contents(dirname(__DIR__) . '/ap-inbox.php');
function declaration(string $source, string $name): string {
    $start = strpos($source, "\nfunction " . $name . '(');
    if ($start === false) throw new RuntimeException('missing ' . $name);
    $depth = 0; $opened = false; $out = '';
    foreach (array_slice(token_get_all('<?php ' . substr($source, $start + 1)), 1) as $t) {
        $out .= is_array($t) ? $t[1] : $t;
        if (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) $depth++;
        if ($t === '{') { $depth++; $opened = true; }
        if ($t === '}') $depth--;
        if ($opened && $depth === 0) break;
    }
    return $out;
}
foreach (['ap_as_id', 'ap_as_id_is_public_audience', 'ap_visibility_from_to_cc', 'ap_visibility_from_activity', 'ap_outbox_backfill_actor'] as $fn) {
    eval(declaration($source, $fn));
}

const ACTOR = 'https://example.social/users/alice';
const PUB = 'https://www.w3.org/ns/activitystreams#Public';
$GLOBALS['docs'] = [];
$GLOBALS['fetches'] = [];
$GLOBALS['recorded'] = [];
$GLOBALS['pdo'] = new PDO('sqlite::memory:');
$GLOBALS['pdo']->exec('CREATE TABLE events (id INTEGER PRIMARY KEY, type TEXT, object_id TEXT)');

function ap_db(): PDO { return $GLOBALS['pdo']; }
function ap_is_blocked_actor(string $a): bool { return false; }
function ap_host_resolves_public(string $h): bool { return $h === 'example.social'; }
function ap_fetch_actor_doc(string $a): ?array { return $GLOBALS['docs'][$a] ?? null; }
function ap_fetch_as2_object(string $u): ?array { $GLOBALS['fetches'][] = $u; return $GLOBALS['docs'][$u] ?? null; }
function ap_enrich_activity_for_feed(array $activity, string $type, ?string $objectId): array {
    $o = $activity['object'];
    return ['summary' => $o['content'] ?? null, 'media' => [], 'in_reply_to' => $o['inReplyTo'] ?? null,
        'spoiler_text' => $o['summary'] ?? '', 'sensitive' => !empty($o['sensitive'])];
}
function ap_metrics_record(string $type, ?string $actor, ?string $object, ?string $target, int $bytes, string $action,
    ?string $summary = null, ?array $media = null, ?string $created = null, ?string $reply = null,
    string $spoiler = '', bool $sensitive = false, string $visibility = 'public'): void {
    $GLOBALS['recorded'][] = compact('type', 'actor', 'object', 'summary', 'created', 'reply', 'spoiler', 'sensitive', 'visibility');
    ap_db()->prepare('INSERT INTO events (type, object_id) VALUES (?, ?)')->execute([$type, $object]);
}

$fail = 0;
function check(bool $ok, string $label): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n"; if (!$ok) $fail++; }
function note(string $id, array $extra = []): array {
    return $extra + ['id' => ACTOR . '/statuses/' . $id, 'type' => 'Note', 'attributedTo' => ACTOR,
        'content' => '<p>post ' . $id . '</p>', 'published' => '2026-12-0' . (int) $id . 'T10:00:00Z', 'to' => [PUB], 'cc' => []];
}
function create(array $note): array {
    return ['type' => 'Create', 'actor' => ACTOR, 'object' => $note, 'to' => $note['to'], 'cc' => $note['cc']];
}

$GLOBALS['docs'][ACTOR] = ['id' => ACTOR, 'outbox' => ACTOR . '/outbox'];
$GLOBALS['docs'][ACTOR . '/outbox'] = ['type' => 'OrderedCollection', 'first' => ACTOR . '/outbox?page=1'];
$GLOBALS['docs'][ACTOR . '/outbox?page=1'] = ['id' => ACTOR . '/outbox?page=1', 'type' => 'OrderedCollectionPage',
    'next' => ACTOR . '/outbox?page=2',
    'orderedItems' => [
        create(note('9')),
        create(note('8', ['to' => [ACTOR . '/followers'], 'cc' => []])),          // followers-only
        create(note('7', ['to' => [ACTOR . '/followers'], 'cc' => [PUB], 'summary' => 'cw', 'sensitive' => true])), // unlisted + CW
        ['type' => 'Announce', 'actor' => ACTOR, 'object' => 'https://other.example/notes/1'],
        create(note('6', ['id' => 'https://other.example/notes/6'])),             // foreign host
        ['type' => 'Create', 'actor' => 'https://example.social/users/bob', 'object' => note('5'), 'to' => [PUB], 'cc' => []],
    ]];
$GLOBALS['docs'][ACTOR . '/outbox?page=2'] = ['id' => ACTOR . '/outbox?page=2', 'type' => 'OrderedCollectionPage',
    'next' => ACTOR . '/outbox?page=3',
    'orderedItems' => [ACTOR . '/statuses/4', create(note('3', ['inReplyTo' => 'https://other.example/notes/2']))]];
$GLOBALS['docs'][ACTOR . '/statuses/4'] = note('4');
$GLOBALS['docs'][ACTOR . '/outbox?page=3'] = ['id' => ACTOR . '/outbox?page=3', 'orderedItems' => [create(note('2'))]];

$res = ap_outbox_backfill_actor(ACTOR, 40, 2);
$ids = array_map(static fn(array $r): string => basename((string) $r['object']), $GLOBALS['recorded']);
check(!empty($res['ok']), 'run ok');
check($ids === ['9', '7', '4', '3'], 'stores own public/unlisted posts from two pages: ' . implode(',', $ids));
check(!in_array(ACTOR . '/outbox?page=3', $GLOBALS['fetches'], true), 'stops at the page cap');
$byId = array_column($GLOBALS['recorded'], null, 'object');
$seven = $byId[ACTOR . '/statuses/7'] ?? [];
check(($seven['visibility'] ?? '') === 'unlisted' && ($seven['spoiler'] ?? '') === 'cw' && !empty($seven['sensitive']), 'unlisted post keeps CW and visibility');
check(($byId[ACTOR . '/statuses/9']['created'] ?? '') === '2026-12-09T10:00:00Z', 'created_at is the post time');
check(($byId[ACTOR . '/statuses/3']['reply'] ?? '') === 'https://other.example/notes/2', 'reply pointer kept');

// Second run: everything known, nothing new stored, stops at the limit.
$GLOBALS['recorded'] = [];
$GLOBALS['fetches'] = [];
$res = ap_outbox_backfill_actor(ACTOR, 2, 3);
check($GLOBALS['recorded'] === [], 'known posts are not stored twice');
check(!in_array(ACTOR . '/outbox?page=2', $GLOBALS['fetches'], true), 'stops once the limit of known posts is reached');

// Embedded first page (no extra fetch) and a plain-text outbox (Wafrn).
$GLOBALS['docs'][ACTOR . '/outbox'] = ['type' => 'OrderedCollection', 'first' => ['type' => 'OrderedCollectionPage', 'orderedItems' => [create(note('1'))]]];
$GLOBALS['recorded'] = [];
ap_outbox_backfill_actor(ACTOR, 40, 3);
check(array_column($GLOBALS['recorded'], 'object') === [ACTOR . '/statuses/1'], 'embedded first page is read');
unset($GLOBALS['docs'][ACTOR . '/outbox']);
$res = ap_outbox_backfill_actor(ACTOR, 40, 3);
check(empty($res['ok']) && ($res['error'] ?? '') === 'outbox_fetch', 'unusable outbox reports outbox_fetch');
$res = ap_outbox_backfill_actor('https://mkultra.monster/users/someone', 40, 3);
check(!empty($res['ok']) && $res['imported'] === 0, 'local accounts are skipped');

echo $fail === 0 ? "outbox-backfill-smoke PASS\n" : "outbox-backfill-smoke FAIL ($fail)\n";
exit($fail === 0 ? 0 : 1);
