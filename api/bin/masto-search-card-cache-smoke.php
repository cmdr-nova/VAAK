<?php
declare(strict_types=1);
/**
 * Ice Cubes post search spent 1.8-4.4 s building cards (2026-12-29), on
 * every keystroke, for mostly the same posts. The Mastodon API search now
 * reuses a card built from the same stored row for a few minutes and reads
 * the viewer's flags fresh. Cards keep empty objects ({}), web Search
 * (no budget) is unchanged, and a changed row builds a new card. No database.
 */
$checks = 0;
function card_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    $GLOBALS['checks']++;
}

final class CardRedis
{
    public array $kv = [];
    public array $ttl = [];
    public function get(string $k) { return $this->kv[$k] ?? false; }
    public function set(string $k, string $v, array $opt = []): bool { $this->kv[$k] = $v; $this->ttl[$k] = $opt['ex'] ?? 0; return true; }
}
final class CardStmt
{
    private array $args = [];
    public function __construct(private string $sql) {}
    public function execute(array $a): bool { $this->args = $a; return true; }
    public function fetchAll(): array
    {
        if (str_contains($this->sql, 'FROM events WHERE id IN')) {
            return array_values(array_filter($GLOBALS['events'], fn($r) => in_array($r['id'], $this->args, false)));
        }
        return [];
    }
}
final class CardDb
{
    public function prepare(string $sql): CardStmt { return new CardStmt($sql); }
    public function getAttribute(int $a): string { return 'pgsql'; }
}
$GLOBALS['redis'] = new CardRedis();
$GLOBALS['builds'] = 0;
$GLOBALS['liked'] = false;
$GLOBALS['events'] = [
    ['id' => 1, 'type' => 'Create', 'object_id' => 'https://a.example/notes/1', 'summary' => 'linux one'],
    ['id' => 2, 'type' => 'Create', 'object_id' => 'https://a.example/notes/2', 'summary' => 'linux two'],
];
function ap_db(): CardDb { return new CardDb(); }
function ap_redis_client(string $p = 'cache'): CardRedis { return $GLOBALS['redis']; }
function ap_fix_utf8(?string $s): string { return (string) $s; }
function ap_db_masto_owner_user_id(): int { return 1; }
function ap_search_fts_available(): bool { return true; }
function ap_search_fts_query(string $q, int $limit, string $tag): array
{
    return [['source' => 'event', 'source_pk' => 1, 'object_id' => 'https://a.example/notes/1'],
        ['source' => 'event', 'source_pk' => 2, 'object_id' => 'https://a.example/notes/2']];
}
function ap_search_fts_meta_get(string $k): ?string { return 'done'; }
function ap_masto_status_from_event(array $row): array
{
    $GLOBALS['builds']++;
    return ap_masto_apply_interaction_flags([
        'id' => (string) $row['id'], 'uri' => $row['object_id'], 'content' => $row['summary'],
        'media_attachments' => [['id' => 'm1', 'meta' => new stdClass()]], 'favourited' => false,
    ]);
}
function ap_masto_apply_interaction_flags(array $s): array { $s['favourited'] = $GLOBALS['liked']; return $s; }

$src = (string) file_get_contents(dirname(__DIR__) . '/ap-masto-entities.php');
foreach (['ap_masto_search_statuses', 'ap_masto_search_like_escape_sql', 'ap_masto_normalize_tag_name',
    'ap_masto_search_card_secs', 'ap_masto_search_api_mode', 'ap_masto_search_budget_allows',
    'ap_masto_search_budget_left', 'ap_masto_search_budget_start', 'ap_masto_search_budget_end'] as $name) {
    if (!preg_match('/^function ' . preg_quote($name, '/') . '\(.*?^}/ms', $src, $m)) {
        throw new RuntimeException('missing ' . $name);
    }
    eval($m[0]);
}

// Web Search: no budget, no card cache.
$out = ap_masto_search_statuses('linux', 20);
card_check(count($out) === 2 && $GLOBALS['builds'] === 2, 'web Search builds every card');
card_check($GLOBALS['redis']->kv === [], 'web Search caches nothing');

// Mastodon API search: first keystroke builds, the next reuses.
ap_masto_search_budget_start(4.0);
$out = ap_masto_search_statuses('lin', 20);
card_check($GLOBALS['builds'] === 4 && count($GLOBALS['redis']->kv) === 2, 'API search caches the cards it built');
card_check(array_values($GLOBALS['redis']->ttl) === [300, 300], 'cards live 300 s by default');
$GLOBALS['liked'] = true;
$out = ap_masto_search_statuses('linux', 20);
card_check($GLOBALS['builds'] === 4, 'next keystroke reuses the cards');
card_check(count($out) === 2 && $out[0]['id'] === '1' && $out[1]['id'] === '2', 'same posts, same order');
card_check($out[0]['favourited'] === true, 'viewer flags are read fresh on a cached card');
card_check($out[0]['media_attachments'][0]['meta'] instanceof stdClass, 'empty media meta stays an object');
card_check(json_encode($out[0]['media_attachments'][0]['meta']) === '{}', 'empty media meta encodes as {}');

// A changed row (deleted, edited) is a different card.
$GLOBALS['events'][0]['summary'] = 'linux one (edited)';
$out = ap_masto_search_statuses('linux', 20);
card_check($GLOBALS['builds'] === 5 && $out[0]['content'] === 'linux one (edited)', 'changed row builds a new card');

// Off switch.
putenv('VAAK_MASTO_SEARCH_CARD_SECS=0');
$before = $GLOBALS['builds'];
ap_masto_search_statuses('linux', 20);
card_check($GLOBALS['builds'] === $before + 2, 'VAAK_MASTO_SEARCH_CARD_SECS=0 turns the cache off');
putenv('VAAK_MASTO_SEARCH_CARD_SECS');
ap_masto_search_budget_end();

echo "masto-search-card-cache: {$checks} checks ok\n";
