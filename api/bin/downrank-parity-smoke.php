<?php
declare(strict_types=1);

/** Guarded PHP/Rust downranking parity fixture; isolated DB only. */
$dsn = trim((string) (getenv('VAAK_DOWNRANK_DATABASE_URL') ?: ''));
if ($dsn === '' || preg_match('/novalandia|mkultra/i', $dsn)) {
    fwrite(STDERR, "downrank-parity: requires a non-production isolated DB URL\n");
    exit(2);
}
try {
    putenv('AP_DB_DSN=' . $dsn);
    define('AP_ADMIN_LIB_ONLY', true);
    require_once dirname(__DIR__) . '/ap-admin.php';
    $db = ap_db();
    $owner = 201;
    $actor = 'https://remote.example/users/repeat-offender';
    $object1 = 'https://remote.example/notes/evidence-1';
    $object2 = 'https://remote.example/notes/evidence-2';
    $db->prepare('DELETE FROM ap_home_suppression WHERE owner_user_id = ?')->execute([$owner]);
    $db->prepare('DELETE FROM ap_home_downrank_terms WHERE phrase = ?')->execute(['My Added Phrase']);
    $db->prepare('INSERT INTO ap_home_downrank_terms (phrase, category, enabled, created_at, updated_at) VALUES (?, ?, 1, ?, ?)')->execute(['My Added Phrase', 'custom', gmdate('c'), gmdate('c')]);

    if (admin_home_downrank_actor_exempt($actor) || !admin_home_downrank_actor_exempt('https://mkultra.monster/users/cmdr_nova')) {
        throw new RuntimeException('actor exemption parity mismatch');
    }
    $cats = admin_home_toxicity_categories('MY ADDED PHRASE and GO FUCK YOURSELF');
    if (!in_array('custom', $cats, true) || !in_array('direct_abuse', $cats, true)) {
        throw new RuntimeException('case-insensitive category matching failed');
    }

    admin_home_record_suppression($owner, $actor, ['custom'], $object1);
    admin_home_record_suppression($owner, $actor, ['custom'], $object1);
    $score = (int) $db->query("SELECT score FROM ap_home_suppression WHERE owner_user_id = {$owner}")->fetchColumn();
    if ($score !== 1) throw new RuntimeException('duplicate evidence incremented suppression score');
    admin_home_record_suppression($owner, $actor, ['custom'], $object2);
    $score = (int) $db->query("SELECT score FROM ap_home_suppression WHERE owner_user_id = {$owner}")->fetchColumn();
    if ($score !== 2) throw new RuntimeException('new evidence did not increase suppression score');

    // The stored row may survive until nightly cleanup. A replay must not
    // reactivate it, even in the request-local sort map.
    $db->beginTransaction();
    $stamp = gmdate('c');
    $db->prepare("UPDATE ap_home_suppression SET score=8, categories_json='[\"old\"]',
        seen_object_ids_json='[]', suppressed_until=? WHERE owner_user_id=? AND actor_id=?")
        ->execute([$stamp, $owner, $actor]);
    $read = static function () use ($db, $owner, $actor): array {
        $s = $db->prepare('SELECT * FROM ap_home_suppression WHERE owner_user_id=? AND actor_id=?');
        $s->execute([$owner, $actor]);
        return $s->fetch(PDO::FETCH_ASSOC);
    };
    $post = static fn(string $id, string $text = 'slop'): array => ['sort'=>20000, 'row'=>[
        'visibility'=>'public', 'actor_id'=>$actor, 'object_id'=>$id, 'content'=>$text,
    ]];
    $before = $read();
    $replay = admin_home_apply_temporary_toxicity_downrank([$post($object2 . '/')], $owner);
    if ($read() !== $before || $replay[0]['sort'] !== 20000 || !empty($replay[0]['temporary_suppression'])) {
        throw new RuntimeException('expired last-object replay revived the penalty');
    }
    $start = time();
    $fresh = 'https://remote.example/notes/new';
    $timeline = admin_home_apply_temporary_toxicity_downrank([
        $post($fresh), $post($object2), $post($fresh . '/'), $post('clean', 'ordinary text'),
    ], $owner);
    $saved = $read();
    $until = strtotime($saved['suppressed_until']);
    if (array_column($timeline, 'sort') !== [18200,18200,18200,18200] || (int)$saved['score'] !== 1
        || $until < $start+3600 || $until > time()+3600
        || json_decode($saved['categories_json'], true) !== ['ai_slogan']
        || json_decode($saved['seen_object_ids_json'], true) !== [$object2, $fresh]) {
        throw new RuntimeException('fresh window must start at one without losing prior IDs');
    }
    $timeline = admin_home_apply_temporary_toxicity_downrank([$post('second'), $post('second'), $post('third')], $owner);
    if (array_column($timeline, 'sort') !== [16400,16400,14600] || (int)$read()['score'] !== 3) {
        throw new RuntimeException('active duplicates changed the in-memory or stored score');
    }
    $ids = array_map(static fn($n) => "z$n", range(0,255));
    $db->prepare("UPDATE ap_home_suppression SET suppressed_until=?, seen_object_ids_json=?, last_object_id='z255'
        WHERE owner_user_id=? AND actor_id=?")->execute([$stamp, json_encode($ids), $owner, $actor]);
    $timeline = admin_home_apply_temporary_toxicity_downrank([$post('a'),$post('a')], $owner);
    $kept = json_decode($read()['seen_object_ids_json'], true);
    if ($kept !== array_merge(array_slice($ids,1), ['a']) || array_column($timeline,'sort') !== [18200,18200]) {
        throw new RuntimeException('bounded history must retain the newest ID');
    }
    $db->rollBack();

    $db->prepare('INSERT INTO events (created_at, type, actor_id, object_id, summary, visibility) VALUES (?, ?, ?, ?, ?, ?)')->execute([gmdate('c'), 'Create', $actor, $object2, 'MY ADDED PHRASE', 'public']);
    $evidence = admin_home_downrank_evidence_rows($actor, ['custom'], 5, $object2);
    if ($evidence === [] || ($evidence[0]['object_id'] ?? '') !== $object2) throw new RuntimeException('evidence link lookup failed');

    $db->prepare('INSERT INTO ap_home_suppression (owner_user_id, actor_id, score, categories_json, suppressed_until, last_object_id, seen_object_ids_json, updated_at) VALUES (?, ?, 8, ?, ?, ?, ?, ?) ON CONFLICT (owner_user_id, actor_id) DO UPDATE SET suppressed_until = EXCLUDED.suppressed_until')->execute([$owner, 'https://remote.example/users/expired', '["custom"]', gmdate('c', time() - 60), '', '[]', gmdate('c')]);
    $db->beginTransaction();
    $db->exec('SET TRANSACTION READ ONLY');
    $actors = array_column(admin_home_downranked_actor_rows(), 'actor_id');
    $db->rollBack();
    if (!in_array($actor, $actors, true) || in_array('https://remote.example/users/expired', $actors, true)) {
        throw new RuntimeException('read-only review must return only active signals');
    }
    $expired = $db->prepare('SELECT 1 FROM ap_home_suppression WHERE owner_user_id = ? AND actor_id = ?');
    $expired->execute([$owner, 'https://remote.example/users/expired']);
    if (!$expired->fetchColumn()) throw new RuntimeException('admin read deleted a signal');
    echo "downrank-parity: PASS (normalization, exemptions, duplicate evidence, scoring, expiry, evidence links)\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'downrank-parity: FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
