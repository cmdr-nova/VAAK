<?php
declare(strict_types=1);

/**
 * Wafrn cross-post dedupe and text ask cards.
 * No Postgres. The fixture is the same input the Rust unit test replays.
 */

require_once dirname(__DIR__) . '/ap-wafrn-crosspost.php';
require_once dirname(__DIR__, 2) . '/deploy/remote/migrate.php';

$failures = [];
$checks = 0;
$check = static function (bool $ok, string $label) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures[] = $label;
    }
};

$fixturePath = dirname(__DIR__) . '/fixtures/wafrn-crosspost.json';
$fixture = json_decode((string) file_get_contents($fixturePath), true);
$check(is_array($fixture['cases'] ?? null) && count($fixture['cases']) >= 16, 'fixture has linkage, fallback, and ask cases');

foreach ($fixture['cases'] as $case) {
    if (!is_array($case)) {
        $check(false, 'fixture case is an object');
        continue;
    }
    $id = (string) ($case['id'] ?? '');
    $output = ap_wafrn_replay($case);
    $expect = $case['expect'] ?? null;
    $check($output == $expect, $id . ' matches the shared fixture');
}

$gabbo = 'at://did:plc:wvlbhx2c2srslifqzdiyaqpt/app.bsky.feed.post/3n3ot54mkbk23';
$check(
    ap_wafrn_bsky_fedi_twin($gabbo, ['fediverseId' => 'https://Gabboman.xyz/fediverse/post/01a236da/']) === 'https://gabboman.xyz/fediverse/post/01a236da',
    'card twin comes from the record fediverseId, normalised'
);
$check(
    ap_wafrn_bsky_fedi_twin($gabbo, ['text' => 'x'], 'https://gabboman.xyz/fediverse/activity/post/01a236da') === 'https://gabboman.xyz/fediverse/post/01a236da',
    'card twin falls back to the status stamp'
);
$check(ap_wafrn_bsky_fedi_twin('https://bsky.app/profile/x/post/1', ['fediverseId' => 'https://a.example/fediverse/post/1']) === '', 'only at:// cards get a twin');
$check(ap_wafrn_bsky_fedi_twin($gabbo, ['fediverseId' => 'https://bsky.app/profile/x/post/1']) === '', 'a bsky.app permalink is not a fediverse twin');

$api = dirname(__DIR__);
$root = dirname(__DIR__, 2);
$names = array_map('basename', vaak_migrate_deploy_sql_files($api));
$check(in_array('20261016_wafrn_bsky_actors_postgres.sql', $names, true), 'deploy applies the wafrn actor table');
$migration = (string) file_get_contents($api . '/migrations/20261016_wafrn_bsky_actors_postgres.sql');
$check(str_contains($migration, 'CREATE TABLE IF NOT EXISTS wafrn_bsky_actors'), 'the table is created only if it is missing');
$check(str_contains($migration, 'PRIMARY KEY (actor_id, bsky_did)'), 'actor lookups use the primary key');
$check(!str_contains($migration, 'CREATE INDEX CONCURRENTLY'), 'the additive file does not build the concurrent index');
$check(!preg_match('/\b(ALTER|DROP|TRUNCATE|INSERT\s+INTO|DELETE\s+FROM|UPDATE\s+\w+\s+SET)\b/i', $migration), 'the additive file does not change an existing table');

final class WafrnMigrationRecordingPdo extends PDO
{
    /** @var list<string> */
    public array $statements = [];

    public function exec(string $statement): int|false
    {
        $this->statements[] = $statement;
        return 0;
    }
}
$recording = new WafrnMigrationRecordingPdo('sqlite::memory:');
$created = vaak_migrate_apply_additive_sql($recording, $api . '/migrations/20261016_wafrn_bsky_actors_postgres.sql');
$check($created === ['wafrn_bsky_actors'], 'the additive plan creates wafrn_bsky_actors');
$check(count($recording->statements) === 2, 'the file applies the table and the grant');

$spec = vaak_migrate_wafrn_crosspost_index_spec();
$check(
    $spec['create'] === 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_wafrn_bsky_actors_did ON wafrn_bsky_actors (bsky_did)',
    'the DID lookup index is created concurrently'
);
$check(str_starts_with($spec['drop'], 'DROP INDEX CONCURRENTLY '), 'an invalid index is rebuilt without a blocking drop');
$check(vaak_migrate_wafrn_crosspost_index_statements('skip') === [], 'a valid index is left untouched');
$check(vaak_migrate_wafrn_crosspost_index_statements('missing-table') === [], 'a missing table waits for the additive file');
$check(
    vaak_migrate_wafrn_crosspost_index_statements('create') === [$spec['create']],
    'the first deploy only creates the DID index'
);
$check(
    vaak_migrate_wafrn_crosspost_index_statements('rebuild') === [$spec['drop'], $spec['create']],
    'an invalid DID index is rebuilt concurrently'
);
$migrate = (string) file_get_contents($root . '/deploy/remote/migrate.php');
$check(str_contains($migrate, 'vaak_migrate_wafrn_crosspost_indexes($lock)'), 'migrate.php builds the DID index on its autocommit connection');
$check(
    str_contains($migrate, 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_wafrn_bsky_actors_did'),
    'migrate.php contains CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_wafrn_bsky_actors_did'
);

$schema = (string) file_get_contents($api . '/ap-db.php');
$check(str_contains($schema, "require_once __DIR__ . '/ap-wafrn-crosspost.php';"), 'actor fetch can remember alsoKnownAs');
$check(str_contains($schema, 'ap_wafrn_remember_actor_document'), 'the existing actor fetch stores Wafrn DIDs');
$check(!preg_match('/CREATE\s+INDEX\b[^;]*idx_wafrn_bsky_actors_did/', $schema), 'a page load does not build the DID index');

$admin = (string) file_get_contents($api . '/ap-admin.php');
$check(str_contains($admin, 'ap_wafrn_filter_timeline_items'), 'timeline pages drop Wafrn twins');
$check(str_contains($admin, 'ap_wafrn_text_ask_for_linked'), 'the status card paints a linked text ask');
$check(!str_contains($admin, 'ap_wafrn_filter_timeline_items($notif'), 'notifications are not part of this filter');

$bsky = (string) file_get_contents($api . '/ap-bsky.php');
$check(!str_contains($bsky, 'wafrn_bsky_actors'), 'Bluesky notification ingestion is unchanged');

// Bridgy Fed twins: josh@hactivedirectory.com and josh.hactivedirectory.com.ap.brid.gy.
$check(ap_bridgy_handle_of_bsky_actor('https://bsky.app/profile/josh.hactivedirectory.com.ap.brid.gy') === 'josh.hactivedirectory.com.ap.brid.gy', 'Bridgy handle from a Bluesky mention actor');
$check(ap_bridgy_handle_of_bsky_actor('https://bsky.app/profile/alice.bsky.social') === '', 'ordinary Bluesky handle is not a Bridgy twin');
$check(ap_bridgy_handle_host('josh.hactivedirectory.com.ap.brid.gy') === 'hactivedirectory.com', 'host inside a Bridgy handle');
$check(ap_bridgy_handle_for_fedi_actor('https://hactivedirectory.com/users/josh') === 'josh.hactivedirectory.com.ap.brid.gy', 'Bridgy handle of a fediverse actor');
$check(ap_bridgy_handle_for_fedi_actor('https://Social.Example/@Chaotic_Evil') === 'chaotic-evil.social.example.ap.brid.gy', 'Bridgy turns underscores into hyphens');
$check(ap_bridgy_handle_for_fedi_actor('https://misskey.example/users/9abc12345', 'kit') === 'kit.misskey.example.ap.brid.gy', 'cached username wins over an id path');
$check(ap_bridgy_handle_for_fedi_actor('https://bsky.brid.gy/ap/did:plc:x') === '', 'Bridgy actors themselves are skipped');
$check(ap_wafrn_twin_text('<p><a href="https://mkultra.monster/users/cmdr_nova">@<span>cmdr_nova</span></a> <a href="https://x.example/@chaotic_evil">@chaotic_evil</a> Love Anna Faris.</p>')
    === ap_wafrn_twin_text('@cmdr-nova.mkultra.monster @chaotic-evil.x.example.ap.brid.gy Love Anna Faris.'), 'Bridgy copy text matches the fediverse note');

// Wafrn likes/boosts land on both networks (brinazarski@app.wafrn.net and brinazarski.at.app.wafrn.net).
$check(ap_wafrn_interaction_prefix('https://mkultra.monster/users/cmdr_nova/notes/abc#like-0123456789ab') === 'https://mkultra.monster/users/cmdr_nova/notes/abc#like-', 'like interaction prefix');
$check(ap_wafrn_interaction_prefix('https://mkultra.monster/users/cmdr_nova/notes/abc#reblog-0123456789ab') === 'https://mkultra.monster/users/cmdr_nova/notes/abc#reblog-', 'boost interaction prefix');
$check(ap_wafrn_interaction_prefix('https://mkultra.monster/users/cmdr_nova/notes/abc#quote-01') === '', 'quotes are not interaction twins');
$check(ap_wafrn_bsky_handle_of_actor('https://bsky.app/profile/brinazarski.at.app.wafrn.net') === 'brinazarski.at.app.wafrn.net', 'handle from a Bluesky actor URL');
$check(ap_wafrn_bsky_handle_of_actor('https://bsky.app/profile/did:plc:abc') === '', 'a DID is not a handle');
$wafrnActor = 'https://app.wafrn.net/fediverse/blog/brinazarski';
$check(ap_wafrn_handle_spells_fedi_actor('brinazarski.at.app.wafrn.net', $wafrnActor), 'Wafrn user.at.host handle pairs with the fediverse actor');
$check(ap_wafrn_handle_spells_fedi_actor('brinazarski.app.wafrn.net', $wafrnActor, 'brinazarski'), 'user.host handle pairs too');
$check(!ap_wafrn_handle_spells_fedi_actor('someone.at.app.wafrn.net', $wafrnActor), 'another user on the host does not pair');
$check(!ap_wafrn_handle_spells_fedi_actor('brinazarski.bsky.social', $wafrnActor), 'a handle on another host does not pair');
$check(ap_wafrn_notification_mention_db_id(['type' => 'favourite', 'id' => '4242']) === 4242, 'favourite notifications reach the twin check');
$check(ap_wafrn_notification_mention_db_id(['type' => 'follow', 'id' => '4242']) === 0, 'follow notifications do not');

if ($failures !== []) {
    fwrite(STDERR, "wafrn-crosspost-smoke failed\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "wafrn-crosspost-smoke ok checks={$checks}\n";
