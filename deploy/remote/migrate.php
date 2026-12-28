<?php
/**
 * Apply pending VAAK schema changes before the release symlink swaps.
 *
 * CLI only. Loads a DDL-capable DSN from /etc/mkultra/vaak-migrate.env
 * (override with VAAK_MIGRATE_ENV). Does not read or print application secrets.
 *
 * api/ap-db.php applies missing tables and columns when the role can CREATE,
 * and logs a provisioning error when it cannot. This command fails if that
 * log is non-empty, if the role lacks CREATE, or if ap_users is missing.
 * A few historical catch blocks in ap_db_migrate_postgres() do not log;
 * those still need a role that can actually run the DDL.
 *
 * SQL files named by vaak_migrate_deploy_sql_files() are applied here, not
 * from ap_db_migrate_postgres(). That keeps a request with the feature
 * switch off from querying for those tables. Each file may only create new
 * tables (CREATE TABLE IF NOT EXISTS), index those new tables, and grant
 * on the objects it creates. Re-running a file is a no-op once they exist.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "migrate: CLI only\n");
    exit(1);
}

function vaak_migrate_fail(string $message): never
{
    fwrite(STDERR, "migrate: {$message}\n");
    exit(1);
}

/** @return array<string, string> */
function vaak_migrate_load_env(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        vaak_migrate_fail("migration env is not readable: {$path}");
    }
    $vars = [];
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        vaak_migrate_fail("could not read migration env");
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (str_starts_with($line, 'export ')) {
            $line = trim(substr($line, 7));
        }
        if (!str_contains($line, '=')) {
            vaak_migrate_fail('migration env contains a line without =');
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'") && str_ends_with($value, $value[0])) {
            $value = substr($value, 1, -1);
        }
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
            vaak_migrate_fail('migration env contains an invalid name');
        }
        $vars[$key] = $value;
    }
    return $vars;
}

function vaak_migrate_redact(string $message, string $password): string
{
    if ($password !== '') {
        $message = str_replace($password, '[redacted]', $message);
    }
    return $message;
}

function vaak_migrate_is_true(mixed $value): bool
{
    return in_array($value, [true, 1, '1', 't', 'true'], true);
}

function vaak_migrate_is_entry_script(): bool
{
    $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
    if (!is_string($script) || $script === '') {
        return false;
    }
    $scriptReal = realpath($script);
    $selfReal = realpath(__FILE__);
    return $scriptReal !== false && $selfReal !== false && $scriptReal === $selfReal;
}

/**
 * Additive SQL files applied by this command and not by ap_db().
 *
 * Other 2026-10-14 files are already created from ap_db_migrate_postgres(),
 * which migrate.php reaches by calling ap_db(). The clans file is not.
 * Keep that list explicit: api/migrations also contains ALTER and
 * CREATE INDEX CONCURRENTLY scripts that must not run from this loop.
 *
 * @return list<string> absolute paths, in apply order
 */
function vaak_migrate_deploy_sql_files(string $apiRoot): array
{
    $root = realpath($apiRoot);
    if ($root === false || !is_dir($root)) {
        throw new RuntimeException('deploy migration api root is not a directory');
    }
    $names = [
        '20261014_phyrian_clans_postgres.sql',
        '20261014_event_quote_targets_postgres.sql',
        '20261016_wafrn_bsky_actors_postgres.sql',
        '20261019_phyrian_grid_lineage_postgres.sql',
        '20261021_bsky_follow_carry_postgres.sql',
        '20261026_ml_shadow_scorecard_postgres.sql',
        '20261027_fanout_host_health_postgres.sql',
        '20261027_listenbrainz_links_postgres.sql',
        '20261028_nostr_postgres.sql',
        '20261028_nostr_actions_postgres.sql',
        '20261028_nostr_shares_postgres.sql',
        '20261028_nostr_relays_postgres.sql',
        '20261028_nostr_moderation_postgres.sql',
        '20261028_nostr_notifs_postgres.sql',
        '20261028_nostr_archive_postgres.sql',
        '20261029_inbox_spool_postgres.sql',
        '20261227_inbox_push_postgres.sql',
        '20261030_nostr_bunkers_postgres.sql',
        '20261102_bsky_chat_postgres.sql',
        '20261102_bsky_chat_reactions_postgres.sql',
        '20261102_nostr_zaps_postgres.sql',
        '20261103_nostr_followers_postgres.sql',
        '20261103_nostr_quote_links_postgres.sql',
        '20261103_nostr_note_counts_postgres.sql',
        '20261104_inbox_route_shadow_postgres.sql',
        '20261109_phyrian_sl_links_postgres.sql',
        '20261109_phyrian_grid_lineage_worlds_postgres.sql',
        '20261215_dm_peer_requests_postgres.sql',
        '20261220_nostr_outbox_postgres.sql',
        '20261221_bsky_follow_mirror_optout_postgres.sql',
        '20261222_favourite_reactions_postgres.sql',
        '20261222_post_interaction_policies_postgres.sql',
        '20261222_blocklist_subscriptions_postgres.sql',
        '20261225_bsky_delivery_postgres.sql',
        '20261225_masto_status_keys_postgres.sql',
    ];
    $files = [];
    $migrations = $root . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR;
    foreach ($names as $name) {
        if ($name === '' || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) {
            throw new RuntimeException('deploy migration name is not a file name');
        }
        $real = realpath($migrations . $name);
        if ($real === false || !is_file($real) || !str_starts_with($real, $migrations)) {
            throw new RuntimeException('deploy migration is not in the release: ' . $name);
        }
        $files[] = $real;
    }
    return $files;
}

/**
 * Split a migration into statements. Line comments are dropped. Semicolons
 * inside single or double quotes stay part of the statement.
 *
 * @return list<string>
 */
function vaak_migrate_sql_statements(string $sql): array
{
    $length = strlen($sql);
    $statements = [];
    $current = '';
    $inSingle = false;
    $inDouble = false;
    $inLineComment = false;
    for ($i = 0; $i < $length; $i++) {
        $ch = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';
        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
            }
            continue;
        }
        if (!$inSingle && !$inDouble && $ch === '-' && $next === '-') {
            $inLineComment = true;
            $i++;
            continue;
        }
        if ($ch === "'" && !$inDouble) {
            if ($inSingle && $next === "'") {
                $current .= "''";
                $i++;
                continue;
            }
            $inSingle = !$inSingle;
            $current .= $ch;
            continue;
        }
        if ($ch === '"' && !$inSingle) {
            $inDouble = !$inDouble;
            $current .= $ch;
            continue;
        }
        if ($ch === ';' && !$inSingle && !$inDouble) {
            $statement = trim($current);
            if ($statement !== '') {
                $statements[] = $statement;
            }
            $current = '';
            continue;
        }
        $current .= $ch;
    }
    $tail = trim($current);
    if ($tail !== '') {
        $statements[] = $tail;
    }
    return $statements;
}

function vaak_migrate_flat_sql(string $statement): string
{
    $flat = preg_replace('/\s+/', ' ', trim($statement));
    return is_string($flat) ? $flat : trim($statement);
}

/**
 * Accept only CREATE TABLE IF NOT EXISTS, indexes on those new tables, and
 * grants on the objects this file creates. Anything else, including ALTER
 * on a table that already exists, is refused before the first statement runs.
 *
 * @param list<string> $statements
 * @return array{statements: list<string>, tables: list<string>}
 */
function vaak_migrate_additive_plan(array $statements, string $name): array
{
    $created = [];
    $planned = [];
    foreach ($statements as $statement) {
        if (!is_string($statement) || trim($statement) === '') {
            throw new RuntimeException($name . ' has an empty statement');
        }
        $flat = vaak_migrate_flat_sql($statement);
        if (preg_match('/^GRANT\s+.+\s+ON\s+(?:SEQUENCE\s+)?("?[A-Za-z_][A-Za-z0-9_]*"?)\s+TO\s+/', $flat, $grant)) {
            $object = strtolower(trim($grant[1], '"'));
            $owner = str_ends_with($object, '_id_seq') ? substr($object, 0, -strlen('_id_seq')) : $object;
            if (!isset($created[$owner])) {
                throw new RuntimeException($name . ' grants on an object it does not create');
            }
            $planned[] = $statement;
            continue;
        }
        if (preg_match('/\b(ALTER|DROP|TRUNCATE|DELETE|UPDATE|INSERT|REPLACE|REFERENCES)\b/i', $flat)) {
            throw new RuntimeException($name . ' would change an existing table');
        }
        if (preg_match('/^CREATE TABLE IF NOT EXISTS\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/i', $flat, $table)) {
            $created[strtolower($table[1])] = true;
            $planned[] = $statement;
            continue;
        }
        if (preg_match('/^CREATE INDEX IF NOT EXISTS\s+[A-Za-z_][A-Za-z0-9_]*\s+ON\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/i', $flat, $index)) {
            $tableName = strtolower($index[1]);
            if (!isset($created[$tableName])) {
                throw new RuntimeException($name . ' indexes a table it does not create');
            }
            $planned[] = $statement;
            continue;
        }
        throw new RuntimeException($name . ' is not an additive create-if-not-exists migration');
    }
    if ($created === []) {
        throw new RuntimeException($name . ' creates no tables');
    }
    return ['statements' => $planned, 'tables' => array_keys($created)];
}

/**
 * Notification read indexes on tables that already exist.
 *
 * Not part of vaak_migrate_deploy_sql_files(): that loop refuses indexes on
 * existing tables and runs ordinary CREATE INDEX, which blocks writes for
 * the whole build. CREATE INDEX CONCURRENTLY takes only a brief
 * ShareUpdateExclusiveLock, so reads and writes on events continue. It
 * cannot run inside a transaction. A valid index is left untouched. An
 * invalid index left by a failed concurrent build is dropped and created
 * again. Both steps are no-ops once the index is valid.
 *
 * @return array<string, array{table: string, create: string, drop: string}>
 */
function vaak_migrate_notification_index_specs(): array
{
    return [
        'idx_events_object_key_id' => [
            'table' => 'events',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_events_object_key_id ON events (rtrim(object_id, '/'), id DESC)",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_events_object_key_id',
        ],
        'idx_mentions_owner_live_id' => [
            'table' => 'mentions',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_mentions_owner_live_id ON mentions (owner_user_id, id DESC) WHERE deleted_at IS NULL',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_mentions_owner_live_id',
        ],
        'idx_followers_actor_key' => [
            'table' => 'followers',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_followers_actor_key ON followers (rtrim(actor_id, '/'))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_followers_actor_key',
        ],
        'idx_following_owner_actor_key' => [
            'table' => 'following',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_following_owner_actor_key ON following (rtrim(owner_actor_id, '/')) WHERE actor_id NOT LIKE 'https://mkultra.monster/users/%'",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_following_owner_actor_key',
        ],
        'idx_mentions_owner_object_live' => [
            'table' => 'mentions',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_mentions_owner_object_live ON mentions (owner_user_id, object_id) WHERE deleted_at IS NULL',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_mentions_owner_object_live',
        ],
        // ap_ask_context_for_object runs once per status card (Ice Cubes
        // Home: ~20% of a warm head build, 2026-12-20) and looks up by
        // object_id alone, which no other mentions index leads with. Asks are
        // rare, so this partial index stays tiny.
        'idx_mentions_ask_object' => [
            'table' => 'mentions',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_mentions_ask_object ON mentions (object_id) WHERE deleted_at IS NULL AND ask_question <> ''",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_mentions_ask_object',
        ],
    ];
}

/** @return 'skip'|'create'|'rebuild'|'missing-table' */
function vaak_migrate_notification_index_plan(bool $tableExists, ?bool $valid): string
{
    if (!$tableExists) {
        return 'missing-table';
    }
    if ($valid === true) {
        return 'skip';
    }
    if ($valid === false) {
        return 'rebuild';
    }
    return 'create';
}

/** @return list<string> */
function vaak_migrate_notification_index_statements(string $name, string $action): array
{
    $specs = vaak_migrate_notification_index_specs();
    if (!isset($specs[$name])) {
        throw new RuntimeException('unknown notification read index');
    }
    if ($action === 'skip') {
        return [];
    }
    if ($action === 'create') {
        return [$specs[$name]['create']];
    }
    if ($action === 'rebuild') {
        return [$specs[$name]['drop'], $specs[$name]['create']];
    }
    throw new RuntimeException('notification read index was not created');
}

function vaak_migrate_pg_bool(mixed $value): ?bool
{
    if ($value === null) {
        return null;
    }
    if (vaak_migrate_is_true($value)) {
        return true;
    }
    if (in_array($value, [false, 0, '0', 'f', 'false'], true)) {
        return false;
    }
    return null;
}

function vaak_migrate_notification_read_indexes(PDO $db): void
{
    if ($db->inTransaction()) {
        throw new RuntimeException('notification read indexes must not run inside a transaction');
    }
    foreach (vaak_migrate_notification_index_specs() as $name => $spec) {
        $table = $db->prepare(
            'SELECT 1 FROM pg_tables WHERE schemaname = current_schema() AND tablename = ?'
        );
        $table->execute([$spec['table']]);
        $tableExists = $table->fetchColumn() !== false;
        $index = $db->prepare(
            'SELECT i.indisvalid FROM pg_class c
             JOIN pg_index i ON i.indexrelid = c.oid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relname = ?'
        );
        $index->execute([$name]);
        $row = $index->fetch();
        $valid = is_array($row) ? vaak_migrate_pg_bool($row['indisvalid'] ?? null) : null;
        if (is_array($row) && $valid === null) {
            throw new RuntimeException('notification read index validity is unknown');
        }
        $action = vaak_migrate_notification_index_plan($tableExists, $valid);
        if ($action === 'missing-table') {
            throw new RuntimeException($spec['table'] . ' is missing; notification read index was not created');
        }
        foreach (vaak_migrate_notification_index_statements($name, $action) as $statement) {
            $db->exec($statement);
        }
    }
}

/**
 * Home Bluesky indexes on bsky_posts, which already exists in production.
 *
 * Same rules as the notification read indexes: not part of
 * vaak_migrate_deploy_sql_files(), CREATE INDEX CONCURRENTLY outside a
 * transaction, a valid index is left untouched, and an invalid leftover
 * from a failed concurrent build is dropped and created again.
 *
 * idx_bsky_posts_post_rkey matches
 * split_part(bsky_uri, '/app.bsky.feed.post/', 2) used by Home rkey lookup.
 * idx_bsky_posts_embed_indexed is a partial index for the thin-media scan
 * (WHERE embed_json IS NOT NULL, ordered by indexed_at).
 *
 * @return array<string, array{table: string, create: string, drop: string}>
 */
function vaak_migrate_home_bsky_index_specs(): array
{
    return [
        'idx_bsky_posts_post_rkey' => [
            'table' => 'bsky_posts',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_posts_post_rkey ON bsky_posts (split_part(bsky_uri, '/app.bsky.feed.post/', 2))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_bsky_posts_post_rkey',
        ],
        'idx_bsky_posts_embed_indexed' => [
            'table' => 'bsky_posts',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_posts_embed_indexed ON bsky_posts (indexed_at DESC NULLS LAST) WHERE embed_json IS NOT NULL',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_bsky_posts_embed_indexed',
        ],
    ];
}

/** @return list<string> */
function vaak_migrate_home_bsky_index_statements(string $name, string $action): array
{
    $specs = vaak_migrate_home_bsky_index_specs();
    if (!isset($specs[$name])) {
        throw new RuntimeException('unknown home bsky index');
    }
    if ($action === 'skip') {
        return [];
    }
    if ($action === 'create') {
        return [$specs[$name]['create']];
    }
    if ($action === 'rebuild') {
        return [$specs[$name]['drop'], $specs[$name]['create']];
    }
    throw new RuntimeException('home bsky index was not created');
}

function vaak_migrate_home_bsky_indexes(PDO $db): void
{
    if ($db->inTransaction()) {
        throw new RuntimeException('home bsky indexes must not run inside a transaction');
    }
    foreach (vaak_migrate_home_bsky_index_specs() as $name => $spec) {
        $table = $db->prepare(
            'SELECT 1 FROM pg_tables WHERE schemaname = current_schema() AND tablename = ?'
        );
        $table->execute([$spec['table']]);
        $tableExists = $table->fetchColumn() !== false;
        $index = $db->prepare(
            'SELECT i.indisvalid FROM pg_class c
             JOIN pg_index i ON i.indexrelid = c.oid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relname = ?'
        );
        $index->execute([$name]);
        $row = $index->fetch();
        $valid = is_array($row) ? vaak_migrate_pg_bool($row['indisvalid'] ?? null) : null;
        if (is_array($row) && $valid === null) {
            throw new RuntimeException('home bsky index validity is unknown');
        }
        $action = vaak_migrate_notification_index_plan($tableExists, $valid);
        if ($action === 'missing-table') {
            throw new RuntimeException($spec['table'] . ' is missing; home bsky index was not created');
        }
        foreach (vaak_migrate_home_bsky_index_statements($name, $action) as $statement) {
            $db->exec($statement);
        }
    }
}

/**
 * Indexes for the recommendation interaction lookup.
 *
 * The lookup used to materialize every note and signal an owner had stored,
 * then hash-join that set to a small candidate list. work_mem is 16MB, so
 * the hash spilled to temp files. The rewritten lookup probes one candidate
 * at a time. These expressions are the probes (owner plus trimmed object id,
 * note id prefix plus trimmed reply or quote, requester plus trimmed quote
 * target, owner plus trimmed signal key). Existing tables, so they are not
 * part of vaak_migrate_deploy_sql_files(). CREATE INDEX CONCURRENTLY runs
 * outside a transaction. A valid index is left untouched. An invalid leftover
 * is dropped and created again. A page load must not build them.
 *
 * The helpers are CREATE OR REPLACE (signature unchanged) and each index is
 * CREATE INDEX CONCURRENTLY IF NOT EXISTS. A failed concurrent build leaves
 * an INVALID index that still depends on the helper, and IF NOT EXISTS would
 * skip that index forever. The drop runs before the helpers are replaced, so
 * a server that refuses CREATE OR REPLACE FUNCTION while that dependency
 * exists can still install the new bodies. Valid indexes are not rebuilt:
 * the helper results are unchanged, so an index already built on them stays
 * correct and the next deploy replaces the same signature in place.
 *
 * Both helpers stay IMMUTABLE and PARALLEL SAFE. A PL/pgSQL EXCEPTION block
 * starts a subtransaction, which a parallel index build cannot do (PostgreSQL
 * 16 raises SQLSTATE 25000 inside the maintenance worker). Invalid JSON is
 * rejected with pg_input_is_valid instead. That function exists on PostgreSQL
 * 16; CI uses postgres:16. The expressions stay vaak_reco_quote_key and
 * vaak_reco_signal_key, so the recommendation queries match these indexes.
 */
/** @return list<string> */
function vaak_migrate_recommendation_function_statements(): array
{
    return [
        <<<'SQL'
CREATE OR REPLACE FUNCTION vaak_reco_quote_key(raw text) RETURNS text
LANGUAGE plpgsql IMMUTABLE PARALLEL SAFE
SET search_path = pg_catalog
AS $fn$
DECLARE
  doc jsonb;
BEGIN
  IF raw IS NULL OR strpos(raw, 'quote') <= 0 THEN
    RETURN '';
  END IF;
  IF NOT pg_catalog.pg_input_is_valid(raw, 'jsonb') THEN
    RETURN '';
  END IF;
  doc := raw::jsonb;
  RETURN rtrim(COALESCE(doc #>> '{object,quote}', doc #>> '{object,quoteUrl}', doc #>> '{object,_misskey_quote}', ''), '/');
END;
$fn$
SQL,
        <<<'SQL'
CREATE OR REPLACE FUNCTION vaak_reco_signal_key(raw text, field text) RETURNS text
LANGUAGE plpgsql IMMUTABLE PARALLEL SAFE
SET search_path = pg_catalog
AS $fn$
DECLARE
  doc jsonb;
  val text;
BEGIN
  IF raw IS NULL OR raw = '' OR field IS NULL OR field = '' THEN
    RETURN NULL;
  END IF;
  IF NOT pg_catalog.pg_input_is_valid(raw, 'jsonb') THEN
    RETURN NULL;
  END IF;
  doc := raw::jsonb;
  val := doc ->> field;
  IF val IS NULL THEN
    RETURN NULL;
  END IF;
  RETURN rtrim(val, '/');
END;
$fn$
SQL,
    ];
}

/**
 * ap-recommendations.php for the index expressions.
 *
 * Production passes the --api-root directory vaak_migrate_main() already
 * checked. assemble-release.sh copies this script to the release root, next
 * to api/, so dirname(__DIR__, 2) is above that tree and must not be the
 * require. Callers that omit the directory (smokes, a direct function call)
 * try the assembled layout first, then this checkout.
 */
function vaak_migrate_recommendations_php(?string $apiRoot = null): string
{
    if (is_string($apiRoot) && $apiRoot !== '') {
        $path = rtrim($apiRoot, '/') . '/ap-recommendations.php';
        if (!is_file($path)) {
            throw new RuntimeException('ap-recommendations.php is missing from the release api directory: ' . $path);
        }
        return $path;
    }
    $assembled = __DIR__ . '/api/ap-recommendations.php';
    if (is_file($assembled)) {
        return $assembled;
    }
    $repo = dirname(__DIR__, 2) . '/api/ap-recommendations.php';
    if (is_file($repo)) {
        return $repo;
    }
    throw new RuntimeException(
        'ap-recommendations.php was not found for recommendation indexes (tried ' . $assembled . ' and ' . $repo . ')'
    );
}

/** @return array<string, array{table: string, create: string, drop: string}> */
function vaak_migrate_recommendation_index_specs(?string $apiRoot = null): array
{
    require_once vaak_migrate_recommendations_php($apiRoot);
    $quote = ap_home_recommendation_pgsql_quote_key('raw_create_json');
    $metaObject = ap_home_recommendation_pgsql_signal_key('metadata_json', 'object_id');
    $metaUri = ap_home_recommendation_pgsql_signal_key('metadata_json', 'uri');
    $types = ap_home_recommendation_signal_types_sql();
    $signalWhere = "WHERE weight>0 AND signal_type IN ($types)";
    return [
        'idx_reco_favourites_owner_object' => [
            'table' => 'masto_favourites',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_reco_favourites_owner_object ON masto_favourites (owner_user_id, (rtrim(object_id,'/')))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_reco_favourites_owner_object',
        ],
        'idx_reco_bookmarks_owner_object' => [
            'table' => 'masto_bookmarks',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_reco_bookmarks_owner_object ON masto_bookmarks (owner_user_id, (rtrim(object_id,'/')))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_reco_bookmarks_owner_object',
        ],
        'idx_reco_reblogs_owner_object' => [
            'table' => 'masto_reblogs',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_reco_reblogs_owner_object ON masto_reblogs (owner_user_id, (rtrim(object_id,'/')))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_reco_reblogs_owner_object',
        ],
        'idx_reco_outbox_reply_key' => [
            'table' => 'outbox_notes',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_reco_outbox_reply_key ON outbox_notes ((rtrim(in_reply_to,'/')), id)",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_reco_outbox_reply_key',
        ],
        'idx_reco_outbox_quote_key' => [
            'table' => 'outbox_notes',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_reco_outbox_quote_key ON outbox_notes (($quote), id) WHERE strpos(raw_create_json,'quote')>0 AND $quote<>''",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_reco_outbox_quote_key',
        ],
        'idx_reco_quote_auth_actor_target' => [
            'table' => 'quote_authorizations',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_reco_quote_auth_actor_target ON quote_authorizations ((rtrim(requester_actor,'/')), (rtrim(quoted_note_id,'/')))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_reco_quote_auth_actor_target',
        ],
        'idx_reco_signals_owner_target' => [
            'table' => 'ap_user_signals',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_reco_signals_owner_target ON ap_user_signals (owner_user_id, (rtrim(target_key,'/'))) $signalWhere",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_reco_signals_owner_target',
        ],
        'idx_reco_signals_owner_meta_object' => [
            'table' => 'ap_user_signals',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_reco_signals_owner_meta_object ON ap_user_signals (owner_user_id, ($metaObject)) $signalWhere",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_reco_signals_owner_meta_object',
        ],
        'idx_reco_signals_owner_meta_uri' => [
            'table' => 'ap_user_signals',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_reco_signals_owner_meta_uri ON ap_user_signals (owner_user_id, ($metaUri)) $signalWhere",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_reco_signals_owner_meta_uri',
        ],
    ];
}

/** @return list<string> */
function vaak_migrate_recommendation_index_statements(string $name, string $action, ?string $apiRoot = null): array
{
    $specs = vaak_migrate_recommendation_index_specs($apiRoot);
    if (!isset($specs[$name])) {
        throw new RuntimeException('unknown recommendation index');
    }
    if ($action === 'skip') {
        return [];
    }
    if ($action === 'create') {
        return [$specs[$name]['create']];
    }
    if ($action === 'rebuild') {
        return [$specs[$name]['drop'], $specs[$name]['create']];
    }
    throw new RuntimeException('recommendation index was not created');
}

/**
 * Drops of invalid indexes, then the helper replace, then creates.
 *
 * @param array<string, string> $actions name => skip|create|rebuild
 * @return list<string>
 */
function vaak_migrate_recommendation_statements(array $actions, ?string $apiRoot = null): array
{
    $drops = [];
    $creates = [];
    foreach ($actions as $name => $action) {
        if ($action === 'skip') {
            continue;
        }
        $statements = vaak_migrate_recommendation_index_statements($name, $action, $apiRoot);
        if ($action === 'rebuild') {
            $drops[] = $statements[0];
            $creates[] = $statements[1];
            continue;
        }
        if ($action === 'create') {
            $creates[] = $statements[0];
            continue;
        }
        throw new RuntimeException('recommendation index was not created');
    }
    return array_merge($drops, vaak_migrate_recommendation_function_statements(), $creates);
}

function vaak_migrate_recommendation_indexes(PDO $db, ?string $apiRoot = null): void
{
    if ($db->inTransaction()) {
        throw new RuntimeException('recommendation indexes must not run inside a transaction');
    }
    $version = trim((string) $db->query('SHOW server_version_num')->fetchColumn());
    if (!ctype_digit($version) || (int) $version < 160000) {
        throw new RuntimeException('recommendation helpers need PostgreSQL 16 (pg_input_is_valid)');
    }
    $actions = [];
    foreach (vaak_migrate_recommendation_index_specs($apiRoot) as $name => $spec) {
        $table = $db->prepare(
            'SELECT 1 FROM pg_tables WHERE schemaname = current_schema() AND tablename = ?'
        );
        $table->execute([$spec['table']]);
        $tableExists = $table->fetchColumn() !== false;
        $index = $db->prepare(
            'SELECT i.indisvalid FROM pg_class c
             JOIN pg_index i ON i.indexrelid = c.oid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relname = ?'
        );
        $index->execute([$name]);
        $row = $index->fetch();
        $valid = is_array($row) ? vaak_migrate_pg_bool($row['indisvalid'] ?? null) : null;
        if (is_array($row) && $valid === null) {
            throw new RuntimeException('recommendation index validity is unknown');
        }
        $action = vaak_migrate_notification_index_plan($tableExists, $valid);
        if ($action === 'missing-table') {
            throw new RuntimeException($spec['table'] . ' is missing; recommendation index was not created');
        }
        $actions[$name] = $action;
    }
    foreach (vaak_migrate_recommendation_statements($actions, $apiRoot) as $statement) {
        $db->exec($statement);
    }
}

/**
 * Indexes that make the hot Bluesky reads and the observation sync index
 * range scans. Existing tables, so they are not part of
 * vaak_migrate_deploy_sql_files(). CREATE INDEX CONCURRENTLY runs outside a
 * transaction. A valid index is left untouched. An invalid leftover is
 * dropped and created again.
 *
 * idx_bsky_posts_lower_author_did matches
 * `WHERE lower(author_did) IN (...)` on bsky_posts.
 * idx_bsky_posts_seen matches the observation sync's seen_at window.
 * idx_bsky_post_observations_last_seen matches the fresh-window predicate.
 * idx_remote_actors_lower_host_username matches the actor alias lookup
 * `lower(COALESCE(host,'')) = ? AND lower(COALESCE(username,'')) = ?`.
 * idx_remote_actors_lower_username matches the bare @user lookup
 * `WHERE lower(username) = ?` (ap_masto_resolve_bare_username), which the
 * host-first index above cannot serve. It runs once per prefix of every bare
 * @handle in a post, so timeline pages did many full scans of remote_actors.
 * idx_bsky_actor_profiles_did matches `WHERE did = ?` / `WHERE did = ANY(?)`
 * on bsky_actor_profiles. did is not unique: one account is stored under the
 * DID and under each profile URL, so this is a plain index, not a unique one.
 * The table is created by owner provisioning, not by an additive migration,
 * so a database that does not have it yet skips this index instead of failing
 * the deploy.
 * idx_bsky_actor_profiles_lower_ref matches the Rust moderation identity
 * lookup `did = ANY($1) OR lower(actor_ref) = ANY($2) OR lower(actor_ref) =
 * ANY($3)` (hidden.rs). Without it the OR forced a full scan of the table
 * on every call: ~29 ms x 2.7M calls, the #2 query by total time
 * (pg_stat_statements, 2026-12-03).
 * idx_outbox_notes_rtrim_id and idx_masto_statuses_rtrim_note match the
 * notification lookups `rtrim(id, '/') = ANY($1)` and
 * `rtrim(note_id, '/') = ANY($1)` (notif/mod.rs, notif_page.rs,
 * notif_entity.rs): ~16 ms full scans, 1.4M calls each.
 *
 * @return array<string, array{table: string, create: string, drop: string}>
 */
function vaak_migrate_cpu_index_specs(): array
{
    return [
        'idx_ap_cold_archive_archived' => [
            'table' => 'ap_cold_archive',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_cold_archive_archived ON ap_cold_archive (archived_at)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_ap_cold_archive_archived',
        ],
        'idx_oauth_tokens_revoked_retention' => [
            'table' => 'oauth_tokens',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_oauth_tokens_revoked_retention ON oauth_tokens (revoked_at) WHERE revoked_at IS NOT NULL',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_oauth_tokens_revoked_retention',
        ],
        'idx_oauth_tokens_expired_retention' => [
            'table' => 'oauth_tokens',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_oauth_tokens_expired_retention ON oauth_tokens (expires_at) WHERE revoked_at IS NULL AND expires_at IS NOT NULL',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_oauth_tokens_expired_retention',
        ],
        'idx_ap_inbox_spool_recovery' => [
            'table' => 'ap_inbox_spool',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_inbox_spool_recovery ON ap_inbox_spool (claimed_at, id) WHERE state = 'processing'",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_ap_inbox_spool_recovery',
        ],
        'idx_remote_actors_retention' => [
            'table' => 'remote_actors',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_actors_retention ON remote_actors (updated_at, actor_id)",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_remote_actors_retention',
        ],
        'idx_following_actor_key' => [
            'table' => 'following',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_following_actor_key ON following (rtrim(actor_id, '/'))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_following_actor_key',
        ],
        'idx_pending_request_actor_key' => [
            'table' => 'ap_follow_requests',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_pending_request_actor_key ON ap_follow_requests (rtrim(actor_id, '/')) WHERE status = 'pending'",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_pending_request_actor_key',
        ],
        'idx_masto_account_actor_key' => [
            'table' => 'masto_account_actors',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_masto_account_actor_key ON masto_account_actors (rtrim(actor_id, '/'))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_masto_account_actor_key',
        ],
        'idx_mentions_deleted_retention' => [
            'table' => 'mentions',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_mentions_deleted_retention ON mentions (deleted_at) WHERE deleted_at IS NOT NULL',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_mentions_deleted_retention',
        ],
        'idx_direct_messages_deleted_retention' => [
            'table' => 'direct_messages',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_direct_messages_deleted_retention ON direct_messages (deleted_at) WHERE deleted_at IS NOT NULL',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_direct_messages_deleted_retention',
        ],
        'idx_ap_home_suppression_expiry' => [
            'table' => 'ap_home_suppression',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_home_suppression_expiry ON ap_home_suppression (suppressed_until)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_ap_home_suppression_expiry',
        ],
        'idx_ap_asks_unanswered_created' => [
            'table' => 'ap_asks',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_asks_unanswered_created ON ap_asks (created_at) WHERE answered = 0',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_ap_asks_unanswered_created',
        ],
        'idx_ap_user_signals_created' => [
            'table' => 'ap_user_signals',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_user_signals_created ON ap_user_signals (created_at)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_ap_user_signals_created',
        ],
        'idx_ap_notif_projection_updated' => [
            'table' => 'ap_notification_projection',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_notif_projection_updated ON ap_notification_projection (updated_at)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_ap_notif_projection_updated',
        ],
        'idx_remote_custom_emojis_updated_at' => [
            'table' => 'remote_custom_emojis',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_custom_emojis_updated_at ON remote_custom_emojis (updated_at)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_remote_custom_emojis_updated_at',
        ],
        'idx_remote_emoji_host_meta_fetched_at' => [
            'table' => 'remote_emoji_host_meta',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_emoji_host_meta_fetched_at ON remote_emoji_host_meta (fetched_at)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_remote_emoji_host_meta_fetched_at',
        ],
        'idx_bsky_posts_lower_author_did' => [
            'table' => 'bsky_posts',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_posts_lower_author_did ON bsky_posts (lower(author_did))',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_bsky_posts_lower_author_did',
        ],
        'idx_bsky_posts_seen' => [
            'table' => 'bsky_posts',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_posts_seen ON bsky_posts (seen_at)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_bsky_posts_seen',
        ],
        'idx_bsky_post_observations_last_seen' => [
            'table' => 'bsky_post_observations',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_post_observations_last_seen ON bsky_post_observations (last_seen_at)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_bsky_post_observations_last_seen',
        ],
        'idx_remote_actors_lower_host_username' => [
            'table' => 'remote_actors',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_actors_lower_host_username ON remote_actors (lower(COALESCE(host, '')), lower(COALESCE(username, '')))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_remote_actors_lower_host_username',
        ],
        'idx_remote_actors_lower_username' => [
            'table' => 'remote_actors',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_actors_lower_username ON remote_actors (lower(username))',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_remote_actors_lower_username',
        ],
        // Composer @mention suggestions: lower(username) LIKE 'abc%' needs
        // text_pattern_ops under a non-C collation (ap-mention-suggest.php).
        'idx_remote_actors_username_prefix' => [
            'table' => 'remote_actors',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_actors_username_prefix ON remote_actors (lower(username) text_pattern_ops)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_remote_actors_username_prefix',
        ],
        'idx_events_local_timeline_created' => [
            'table' => 'events',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_events_local_timeline_created ON events (created_at DESC, id DESC) WHERE action_taken IN ('log', 'local_observe') AND actor_id LIKE 'https://mkultra.monster/users/%'",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_events_local_timeline_created',
        ],
        'idx_events_in_reply_to' => [
            'table' => 'events',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_events_in_reply_to ON events (in_reply_to)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_events_in_reply_to',
        ],
        'idx_masto_favourites_object' => [
            'table' => 'masto_favourites',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_masto_favourites_object ON masto_favourites (object_id)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_masto_favourites_object',
        ],
        'idx_masto_reblogs_object' => [
            'table' => 'masto_reblogs',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_masto_reblogs_object ON masto_reblogs (object_id)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_masto_reblogs_object',
        ],
        'idx_nostr_events_reply_to' => [
            'table' => 'nostr_events',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_nostr_events_reply_to ON nostr_events (reply_to) WHERE reply_to <> ''",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_nostr_events_reply_to',
        ],
        'idx_bsky_actor_profiles_did' => [
            'table' => 'bsky_actor_profiles',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_actor_profiles_did ON bsky_actor_profiles (did)',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_bsky_actor_profiles_did',
        ],
        'idx_bsky_actor_profiles_lower_ref' => [
            'table' => 'bsky_actor_profiles',
            'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_actor_profiles_lower_ref ON bsky_actor_profiles (lower(actor_ref))',
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_bsky_actor_profiles_lower_ref',
        ],
        'idx_outbox_notes_rtrim_id' => [
            'table' => 'outbox_notes',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_outbox_notes_rtrim_id ON outbox_notes (rtrim(id, '/'))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_outbox_notes_rtrim_id',
        ],
        'idx_masto_statuses_rtrim_note' => [
            'table' => 'masto_statuses',
            'create' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_masto_statuses_rtrim_note ON masto_statuses (rtrim(note_id, '/'))",
            'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_masto_statuses_rtrim_note',
        ],
    ];
}

/** @return list<string> */
function vaak_migrate_cpu_index_statements(string $name, string $action): array
{
    $specs = vaak_migrate_cpu_index_specs();
    if (!isset($specs[$name])) {
        throw new RuntimeException('unknown cpu index');
    }
    if ($action === 'skip') {
        return [];
    }
    if ($action === 'create') {
        return [$specs[$name]['create']];
    }
    if ($action === 'rebuild') {
        return [$specs[$name]['drop'], $specs[$name]['create']];
    }
    throw new RuntimeException('cpu index was not created');
}

function vaak_migrate_observation_unique_sql(): string
{
    return 'CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS uniq_bsky_post_observations_uri_owner ON bsky_post_observations (bsky_uri, owner_user_id)';
}

/**
 * True when (bsky_uri, owner_user_id) already has a valid unique index or
 * primary key. A second unique index would tax every observation write.
 */
function vaak_migrate_observation_unique_exists(PDO $db): bool
{
    $st = $db->query(
        "SELECT 1
         FROM pg_index i
         JOIN pg_class t ON t.oid = i.indrelid
         JOIN pg_namespace n ON n.oid = t.relnamespace
         WHERE n.nspname = current_schema()
           AND t.relname = 'bsky_post_observations'
           AND i.indisunique
           AND i.indisvalid
           AND (
             SELECT array_agg(a.attname::text ORDER BY k.ord)
             FROM unnest(i.indkey) WITH ORDINALITY AS k(attnum, ord)
             JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = k.attnum
             WHERE k.attnum > 0
           ) = ARRAY['bsky_uri', 'owner_user_id']::text[]"
    );
    return $st !== false && $st->fetchColumn() !== false;
}

/** @return list<string> */
function vaak_migrate_observation_unique_statements(bool $tableExists, bool $uniqueExists): array
{
    if (!$tableExists || $uniqueExists) {
        return [];
    }
    return [vaak_migrate_observation_unique_sql()];
}

function vaak_migrate_wafrn_crosspost_index_spec(): array
{
    return [
        'table' => 'wafrn_bsky_actors',
        'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_wafrn_bsky_actors_did ON wafrn_bsky_actors (bsky_did)',
        'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_wafrn_bsky_actors_did',
    ];
}

/** @return list<string> */
function vaak_migrate_wafrn_crosspost_index_statements(string $action): array
{
    $spec = vaak_migrate_wafrn_crosspost_index_spec();
    if ($action === 'skip' || $action === 'missing-table') {
        return [];
    }
    if ($action === 'create') {
        return [$spec['create']];
    }
    if ($action === 'rebuild') {
        return [$spec['drop'], $spec['create']];
    }
    throw new RuntimeException('wafrn actor index was not created');
}

/**
 * DID lookup for Wafrn alsoKnownAs links. The table is created by the
 * additive file. This index is concurrent so deploy does not block reads
 * of wafrn_bsky_actors, and a page load never builds it.
 */
function vaak_migrate_wafrn_crosspost_indexes(PDO $db): void
{
    if ($db->inTransaction()) {
        throw new RuntimeException('wafrn actor index must not run inside a transaction');
    }
    $spec = vaak_migrate_wafrn_crosspost_index_spec();
    $table = $db->prepare(
        'SELECT 1 FROM pg_tables WHERE schemaname = current_schema() AND tablename = ?'
    );
    $table->execute([$spec['table']]);
    $tableExists = $table->fetchColumn() !== false;
    $index = $db->prepare(
        'SELECT i.indisvalid FROM pg_class c
         JOIN pg_index i ON i.indexrelid = c.oid
         JOIN pg_namespace n ON n.oid = c.relnamespace
         WHERE n.nspname = current_schema() AND c.relname = ?'
    );
    $index->execute(['idx_wafrn_bsky_actors_did']);
    $row = $index->fetch();
    $valid = is_array($row) ? vaak_migrate_pg_bool($row['indisvalid'] ?? null) : null;
    if (is_array($row) && $valid === null) {
        throw new RuntimeException('wafrn actor index validity is unknown');
    }
    $action = vaak_migrate_notification_index_plan($tableExists, $valid);
    if ($action === 'missing-table') {
        return;
    }
    foreach (vaak_migrate_wafrn_crosspost_index_statements($action) as $statement) {
        $db->exec($statement);
    }
}

function vaak_migrate_cpu_indexes(PDO $db): void
{
    if ($db->inTransaction()) {
        throw new RuntimeException('cpu indexes must not run inside a transaction');
    }
    foreach (vaak_migrate_cpu_index_specs() as $name => $spec) {
        $table = $db->prepare(
            'SELECT 1 FROM pg_tables WHERE schemaname = current_schema() AND tablename = ?'
        );
        $table->execute([$spec['table']]);
        $tableExists = $table->fetchColumn() !== false;
        // The base PostgreSQL fixture predates OAuth expiry columns.
        // Never invent an expiry for an existing session during index setup.
        if ($name === 'idx_oauth_tokens_expired_retention' && $tableExists
            && !$db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=current_schema()
                AND table_name='oauth_tokens' AND column_name='expires_at'")->fetchColumn()) {
            continue;
        }
        $index = $db->prepare(
            'SELECT i.indisvalid FROM pg_class c
             JOIN pg_index i ON i.indexrelid = c.oid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relname = ?'
        );
        $index->execute([$name]);
        $row = $index->fetch();
        $valid = is_array($row) ? vaak_migrate_pg_bool($row['indisvalid'] ?? null) : null;
        if (is_array($row) && $valid === null) {
            throw new RuntimeException('cpu index validity is unknown');
        }
        $action = vaak_migrate_notification_index_plan($tableExists, $valid);
        if ($action === 'missing-table') {
            // Maintenance creates the archive lazily. Index it on the next deploy.
            if ($spec['table'] === 'ap_cold_archive') continue;
            // Home suppression, Asks and the rebuildable projection are optional on older installations.
            if ($spec['table'] === 'direct_messages') continue;
            if ($spec['table'] === 'ap_home_suppression') continue;
            if ($spec['table'] === 'ap_asks') continue;
            if ($spec['table'] === 'ap_notification_projection') continue;
            // bsky_posts is already required by the home Bluesky indexes.
            // Observations are created on first Bluesky use; skip until then.
            if ($spec['table'] === 'bsky_post_observations' || $spec['table'] === 'nostr_events' || $spec['table'] === 'bsky_actor_profiles') {
                continue;
            }
            throw new RuntimeException($spec['table'] . ' is missing; cpu index was not created');
        }
        foreach (vaak_migrate_cpu_index_statements($name, $action) as $statement) {
            $db->exec($statement);
        }
    }
    $observations = $db->query(
        "SELECT 1 FROM pg_tables WHERE schemaname = current_schema() AND tablename = 'bsky_post_observations'"
    );
    $observationsExist = $observations !== false && $observations->fetchColumn() !== false;
    if (!$observationsExist) {
        return;
    }
    foreach (vaak_migrate_observation_unique_statements($observationsExist, vaak_migrate_observation_unique_exists($db)) as $statement) {
        $db->exec($statement);
    }
}

/**
 * Distinct Bluesky-follow actors for Home suggestions.
 * events already exists, so this is not part of
 * vaak_migrate_deploy_sql_files(). CREATE INDEX CONCURRENTLY runs outside a
 * transaction. A valid index is left untouched. An invalid leftover is
 * dropped and created again. A page load must not build this index.
 *
 * @return array{table: string, create: string, drop: string}
 */
function vaak_migrate_events_action_actor_index_spec(): array
{
    return [
        'table' => 'events',
        'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_events_action_actor ON events (action_taken, actor_id) WHERE actor_id IS NOT NULL',
        'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_events_action_actor',
    ];
}

/** @return list<string> */
function vaak_migrate_events_action_actor_index_statements(string $action): array
{
    $spec = vaak_migrate_events_action_actor_index_spec();
    if ($action === 'skip') {
        return [];
    }
    if ($action === 'create') {
        return [$spec['create']];
    }
    if ($action === 'rebuild') {
        return [$spec['drop'], $spec['create']];
    }
    throw new RuntimeException('events action actor index was not created');
}

function vaak_migrate_events_action_actor_indexes(PDO $db): void
{
    if ($db->inTransaction()) {
        throw new RuntimeException('events action actor index must not run inside a transaction');
    }
    $spec = vaak_migrate_events_action_actor_index_spec();
    $table = $db->prepare(
        'SELECT 1 FROM pg_tables WHERE schemaname = current_schema() AND tablename = ?'
    );
    $table->execute([$spec['table']]);
    $tableExists = $table->fetchColumn() !== false;
    $index = $db->prepare(
        'SELECT i.indisvalid FROM pg_class c
         JOIN pg_index i ON i.indexrelid = c.oid
         JOIN pg_namespace n ON n.oid = c.relnamespace
         WHERE n.nspname = current_schema() AND c.relname = ?'
    );
    $index->execute(['idx_events_action_actor']);
    $row = $index->fetch();
    $valid = is_array($row) ? vaak_migrate_pg_bool($row['indisvalid'] ?? null) : null;
    if (is_array($row) && $valid === null) {
        throw new RuntimeException('events action actor index validity is unknown');
    }
    $action = vaak_migrate_notification_index_plan($tableExists, $valid);
    if ($action === 'missing-table') {
        throw new RuntimeException($spec['table'] . ' is missing; events action actor index was not created');
    }
    foreach (vaak_migrate_events_action_actor_index_statements($action) as $statement) {
        $db->exec($statement);
    }
}

/**
 * Apply one additive migration. The statement list is checked before any
 * SQL runs, so a rejected file leaves the schema untouched.
 *
 * @return list<string> tables the file creates
 */
function vaak_migrate_apply_additive_sql(PDO $db, string $path): array
{
    $sql = file_get_contents($path);
    if (!is_string($sql) || trim($sql) === '') {
        throw new RuntimeException(basename($path) . ' is empty');
    }
    $statements = vaak_migrate_sql_statements($sql);
    if ($statements === []) {
        throw new RuntimeException(basename($path) . ' has no statements');
    }
    $plan = vaak_migrate_additive_plan($statements, basename($path));
    foreach ($plan['statements'] as $statement) {
        $db->exec($statement);
    }
    return $plan['tables'];
}

function vaak_migrate_quote_target_index_spec(): array
{
    return [
        'table' => 'event_quote_targets',
        'create' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_event_quote_targets_target ON event_quote_targets (quote_target)',
        'drop' => 'DROP INDEX CONCURRENTLY IF EXISTS idx_event_quote_targets_target',
    ];
}

/** @return list<string> */
function vaak_migrate_quote_target_index_statements(string $action): array
{
    $spec = vaak_migrate_quote_target_index_spec();
    if ($action === 'skip') {
        return [];
    }
    if ($action === 'create') {
        return [$spec['create']];
    }
    if ($action === 'rebuild') {
        return [$spec['drop'], $spec['create']];
    }
    throw new RuntimeException('quote target index was not created');
}

/**
 * Create the quote-target table if the additive file has not run yet, plus
 * the backfill cursor. Both statements are no-ops once the objects exist.
 */
function vaak_migrate_quote_target_ensure(PDO $db): void
{
    $db->exec(
        "CREATE TABLE IF NOT EXISTS event_quote_targets (
            event_id BIGINT NOT NULL,
            quote_target TEXT NOT NULL,
            object_id TEXT NOT NULL DEFAULT '',
            PRIMARY KEY (event_id, quote_target)
        )"
    );
    $db->exec(
        'CREATE TABLE IF NOT EXISTS event_quote_target_backfill (
            id SMALLINT PRIMARY KEY CHECK (id = 1),
            last_event_id BIGINT NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL
        )'
    );
    $db->exec(
        "INSERT INTO event_quote_target_backfill (id, last_event_id, updated_at)
         SELECT 1, 0, '1970-01-01T00:00:00Z'
         WHERE NOT EXISTS (SELECT 1 FROM event_quote_target_backfill WHERE id = 1)"
    );
}

/**
 * One primary-key slice of historical Creates. The cursor commits with the
 * inserts, so a re-run resumes after the last finished slice and does not
 * lock the events table for the whole scan.
 *
 * @return array{scanned:int,stored:int,last_id:int,done:bool}
 */
function vaak_migrate_quote_target_backfill_batch(PDO $db, int $batchSize = 1000): array
{
    if (!function_exists('ap_event_quote_targets_from_summary')) {
        throw new RuntimeException('quote target extractor is not loaded');
    }
    $batchSize = max(1, $batchSize);
    vaak_migrate_quote_target_ensure($db);
    $max = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM events')->fetchColumn();
    $last = (int) $db->query('SELECT last_event_id FROM event_quote_target_backfill WHERE id = 1')->fetchColumn();
    if ($last >= $max) {
        return ['scanned' => 0, 'stored' => 0, 'last_id' => $last, 'done' => true];
    }
    $hi = min($max, $last + $batchSize);
    $sel = $db->prepare(
        "SELECT id, summary, object_id FROM events
         WHERE id > ? AND id <= ? AND type = 'Create'
           AND summary IS NOT NULL AND summary LIKE '%https://%'"
    );
    $sel->execute([$last, $hi]);
    $rows = $sel->fetchAll();
    if (!is_array($rows)) {
        $rows = [];
    }
    $started = !$db->inTransaction();
    if ($started) {
        $db->beginTransaction();
    }
    $stored = 0;
    try {
        $ins = $db->prepare(
            'INSERT INTO event_quote_targets (event_id, quote_target, object_id)
             SELECT ?, ?, ?
             WHERE NOT EXISTS (
               SELECT 1 FROM event_quote_targets WHERE event_id = ? AND quote_target = ?
             )'
        );
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $eventId = (int) ($row['id'] ?? 0);
            $objectId = trim((string) ($row['object_id'] ?? ''));
            foreach (ap_event_quote_targets_from_summary((string) ($row['summary'] ?? '')) as $target) {
                $ins->execute([$eventId, $target, $objectId, $eventId, $target]);
                $changed = $ins->rowCount();
                if ($changed > 0) {
                    $stored += $changed;
                }
            }
        }
        $mark = $db->prepare('UPDATE event_quote_target_backfill SET last_event_id = ?, updated_at = ? WHERE id = 1');
        $mark->execute([$hi, gmdate('c')]);
        if ($started) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return [
        'scanned' => count($rows),
        'stored' => $stored,
        'last_id' => $hi,
        'done' => $hi >= $max,
    ];
}

/** @return array{scanned:int,stored:int,batches:int,last_id:int} */
function vaak_migrate_quote_target_backfill(PDO $db, int $batchSize = 1000): array
{
    $totals = ['scanned' => 0, 'stored' => 0, 'batches' => 0, 'last_id' => 0];
    for ($i = 0; $i < 100000; $i++) {
        $batch = vaak_migrate_quote_target_backfill_batch($db, $batchSize);
        $totals['scanned'] += $batch['scanned'];
        $totals['stored'] += $batch['stored'];
        $totals['batches']++;
        $totals['last_id'] = $batch['last_id'];
        if ($batch['done']) {
            return $totals;
        }
    }
    throw new RuntimeException('quote target backfill did not finish');
}

function vaak_migrate_quote_target_index(PDO $db): void
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
        throw new RuntimeException('quote target index requires postgres');
    }
    if ($db->inTransaction()) {
        throw new RuntimeException('quote target index must not run inside a transaction');
    }
    $spec = vaak_migrate_quote_target_index_spec();
    $table = $db->prepare(
        'SELECT 1 FROM pg_tables WHERE schemaname = current_schema() AND tablename = ?'
    );
    $table->execute([$spec['table']]);
    $tableExists = $table->fetchColumn() !== false;
    $index = $db->prepare(
        'SELECT i.indisvalid FROM pg_class c
         JOIN pg_index i ON i.indexrelid = c.oid
         JOIN pg_namespace n ON n.oid = c.relnamespace
         WHERE n.nspname = current_schema() AND c.relname = ?'
    );
    $index->execute(['idx_event_quote_targets_target']);
    $row = $index->fetch();
    $valid = is_array($row) ? vaak_migrate_pg_bool($row['indisvalid'] ?? null) : null;
    if (is_array($row) && $valid === null) {
        throw new RuntimeException('quote target index validity is unknown');
    }
    $action = vaak_migrate_notification_index_plan($tableExists, $valid);
    if ($action === 'missing-table') {
        throw new RuntimeException('event_quote_targets is missing; quote target index was not created');
    }
    foreach (vaak_migrate_quote_target_index_statements($action) as $statement) {
        $db->exec($statement);
    }
}

/**
 * Backfill indexed quote targets, then build the read index concurrently.
 * Returns how many target rows this run inserted.
 */
function vaak_migrate_event_quote_targets(PDO $db): int
{
    if ($db->inTransaction()) {
        throw new RuntimeException('quote target backfill must not run inside a transaction');
    }
    if (!function_exists('ap_event_quote_targets_from_summary')) {
        throw new RuntimeException('quote target extractor is not loaded');
    }
    $filled = vaak_migrate_quote_target_backfill($db);
    vaak_migrate_quote_target_index($db);
    return $filled['stored'];
}

function vaak_migrate_main(array $argv): void
{
    $apiRoot = '';
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--api-root=')) {
            $apiRoot = substr($arg, strlen('--api-root='));
        } elseif ($arg === '--help') {
            fwrite(STDOUT, "php migrate.php --api-root=/path/to/release/api\n");
            exit(0);
        } else {
            vaak_migrate_fail('unknown argument');
        }
    }
    $apiRoot = $apiRoot !== '' ? realpath($apiRoot) : false;
    if ($apiRoot === false || !is_file($apiRoot . '/ap-db.php')) {
        vaak_migrate_fail('--api-root must be a release api directory');
    }

    $envPath = getenv('VAAK_MIGRATE_ENV');
    if (!is_string($envPath) || $envPath === '') {
        $envPath = '/etc/mkultra/vaak-migrate.env';
    }
    $env = vaak_migrate_load_env($envPath);
    $dsn = $env['AP_DB_DSN'] ?? '';
    $user = $env['AP_DB_USER'] ?? '';
    $password = $env['AP_DB_PASSWORD'] ?? '';
    if (!str_starts_with($dsn, 'pgsql:')) {
        vaak_migrate_fail('AP_DB_DSN must be a pgsql: DSN');
    }
    foreach ($env as $key => $value) {
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    $log = tempnam(sys_get_temp_dir(), 'vaak-migrate-');
    if ($log === false) {
        vaak_migrate_fail('could not create migration log');
    }
    ini_set('log_errors', '1');
    ini_set('error_log', $log);
    ini_set('display_errors', '0');

    $applied = [];
    try {
        $lock = new PDO($dsn, $user !== '' ? $user : null, $password !== '' ? $password : null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $locked = false;
        for ($try = 0; $try < 30; $try++) {
            $locked = vaak_migrate_is_true($lock->query('SELECT pg_try_advisory_lock(4815, 162342)')->fetchColumn());
            if ($locked) {
                break;
            }
            sleep(1);
        }
        if (!$locked) {
            vaak_migrate_fail('another migration holds the advisory lock');
        }
        $canCreate = $lock->query("SELECT has_schema_privilege(current_user, current_schema(), 'CREATE')")->fetchColumn();
        if (!vaak_migrate_is_true($canCreate)) {
            vaak_migrate_fail('migration role cannot CREATE in the current schema');
        }
        $role = (string) $lock->query('SELECT current_user')->fetchColumn();

        foreach (vaak_migrate_deploy_sql_files($apiRoot) as $sqlFile) {
            foreach (vaak_migrate_apply_additive_sql($lock, $sqlFile) as $table) {
                $applied[] = $table;
            }
        }

        // Existing links keep their success timestamp. New installs get these
        // nullable fields from ap_phyrian_bridge_migrate when the bridge is created.
        if ($lock->query("SELECT to_regclass('phyrian_bridge_links')")->fetchColumn()) {
            foreach (['sync_failed_at' => 'TIMESTAMPTZ', 'sync_failures' => 'SMALLINT'] as $column => $type) {
                if (!$lock->query("SELECT 1 FROM information_schema.columns WHERE table_schema=current_schema()
                    AND table_name='phyrian_bridge_links' AND column_name='$column'")->fetchColumn()) {
                    $lock->exec("ALTER TABLE phyrian_bridge_links ADD COLUMN IF NOT EXISTS $column $type");
                }
            }
        }
        // Owner-only, nullable metadata. Avoid ALTER's exclusive lock on repeat deployments.
        if (!$lock->query("SELECT 1 FROM information_schema.columns WHERE table_schema=current_schema()
            AND table_name='ap_inbox_spool' AND column_name='follow_progress'")->fetchColumn()) {
            $lock->exec("ALTER TABLE ap_inbox_spool ADD COLUMN IF NOT EXISTS follow_progress jsonb");
        }

        if (!$lock->query("SELECT 1 FROM information_schema.columns WHERE table_schema=current_schema()
            AND table_name='ap_inbox_spool' AND column_name='delivery_receipts'")->fetchColumn()) {
            $lock->exec("ALTER TABLE ap_inbox_spool ADD COLUMN IF NOT EXISTS delivery_receipts jsonb");
        }

        // Existing installations may use a runtime role without ALTER. Fresh tables
        // are created by ap_registration_approvals_schema with both nullable fields.
        if ($lock->query("SELECT to_regclass('ap_registration_applications')")->fetchColumn()) {
            foreach (['application_ip', 'vpn_hint'] as $column) {
                if (!$lock->query("SELECT 1 FROM information_schema.columns WHERE table_schema=current_schema()
                    AND table_name='ap_registration_applications' AND column_name='$column'")->fetchColumn()) {
                    $lock->exec("ALTER TABLE ap_registration_applications ADD COLUMN IF NOT EXISTS $column TEXT");
                }
            }
        }

        require $apiRoot . '/ap-db.php';
        if (!function_exists('ap_db')) {
            vaak_migrate_fail('ap_db() is missing from the release');
        }
        $db = ap_db();
        if (ap_db_driver($db) !== 'pgsql') {
            vaak_migrate_fail('migration connected with a non-pgsql driver');
        }
        $tables = (int) $db->query(
            "SELECT COUNT(*) FROM pg_tables WHERE schemaname = current_schema()"
        )->fetchColumn();
        $users = vaak_migrate_is_true($db->query(
            "SELECT 1 FROM pg_tables WHERE schemaname = current_schema() AND tablename = 'ap_users'"
        )->fetchColumn());
        if ($tables < 1 || !$users) {
            vaak_migrate_fail('schema is missing ap_users after migration');
        }
        vaak_migrate_notification_read_indexes($lock);
        vaak_migrate_home_bsky_indexes($lock);
        vaak_migrate_cpu_indexes($lock);
        vaak_migrate_recommendation_indexes($lock, $apiRoot);
        vaak_migrate_events_action_actor_indexes($lock);
        vaak_migrate_wafrn_crosspost_indexes($lock);
        $quoteTargets = vaak_migrate_event_quote_targets($lock);
    } catch (Throwable $e) {
        vaak_migrate_fail(vaak_migrate_redact($e->getMessage(), $password));
    }

    $logged = (string) file_get_contents($log);
    @unlink($log);
    $problems = [];
    foreach (preg_split("/\r\n|\n|\r/", $logged) ?: [] as $line) {
        if ($line !== '' && (str_contains($line, 'not provisioned') || str_contains($line, 'probe failed'))) {
            $problems[] = vaak_migrate_redact($line, $password);
        }
    }
    if ($problems !== []) {
        fwrite(STDERR, implode("\n", $problems) . "\n");
        vaak_migrate_fail('pending schema changes were not applied');
    }

    fwrite(STDOUT, "migrate_ok role={$role} tables={$tables} additive=" . count($applied) . " quote_targets={$quoteTargets}\n");
    exit(0);
}

if (vaak_migrate_is_entry_script()) {
    vaak_migrate_main($argv);
}
