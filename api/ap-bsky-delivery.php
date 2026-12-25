<?php
declare(strict_types=1);

/** A mapping may be discovered via Jetstream before the last segment exists. */
function ap_bsky_delivery_load(string $note): ?array
{
    $st = ap_db()->prepare('SELECT * FROM bsky_delivery WHERE note_id = ?');
    $st->execute([rtrim($note, '/')]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Recheck live authority before writing. Never replay a snapshot after an edit or account switch. */
function ap_bsky_delivery_read(string $note, int $owner, string $did): array
{
    $st = ap_db()->prepare(
        "SELECT o.raw_create_json, o.in_reply_to, s.local_id, s.in_reply_to_local_id, s.content_text, s.spoiler_text
         FROM outbox_notes o JOIN masto_statuses s ON s.note_id IN (?, ?)
         JOIN ap_users u ON u.id = ? AND u.disabled_at IS NULL
         JOIN bsky_sessions b ON b.owner_user_id = u.id AND b.did = ?
         WHERE o.id IN (?, ?) AND o.visibility = 'public' AND s.visibility = 'public'
           AND substr(o.id,1,length(rtrim(u.actor_id, '/'))+7) = rtrim(u.actor_id, '/') || '/notes/' LIMIT 1"
    );
    $st->execute([$note, $note.'/', $owner, $did, $note, $note.'/']);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new DomainException('Mirror no longer public or owned by this account');
    $obj = json_decode($row['raw_create_json'], true, 512, JSON_THROW_ON_ERROR)['object'] ?? null;
    if (!is_array($obj) || ($obj['type'] ?? '') !== 'Note' || rtrim($obj['id'] ?? '', '/') !== $note) {
        throw new DomainException('Mirror source unavailable');
    }
    // Consent can disappear without the quote URL changing. Recheck even
    // when resuming a saved plan, without changing existing source hashes.
    if (!empty($obj['quote'])) {
        require_once __DIR__ . '/ap-bsky-mirror.php';
        if (ap_bsky_mirror_route(rtrim((string)($obj['attributedTo'] ?? ''), '/'), '',
            trim((string)$obj['quote']), !empty($obj['quoteAuthorization']), false) === 'wait') {
            throw new DomainException('Quote awaits Fediverse authorization');
        }
    }
    // Exclude delivery metadata and worker-expanded addressing.
    $fields = ['content','summary','updated','inReplyTo','quote','attachment','interactionPolicy','sensitive'];
    $snapshot = [$row['content_text'], $row['spoiler_text']];
    foreach ($fields as $field) $snapshot[] = $obj[$field] ?? null;
    $row['source_hash'] = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    $row['object'] = $obj;
    return $row;
}

/** Commit the keys and a recovery wake-up together before the first remote write. */
function ap_bsky_delivery_reserve(string $note, int $owner, string $did, string $source, array $plan): array
{
    ap_bsky_crosspost_retries_migrate();
    $db = ap_db();
    if ($db->inTransaction()) throw new RuntimeException('Cannot publish before local commit');
    $now = gmdate('c');
    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO bsky_delivery
            (note_id,owner_user_id,did,source_hash,plan_json,segment_count,updated_at)
            VALUES (?,?,?,?,?,?,?) ON CONFLICT (note_id) DO NOTHING')
            ->execute([$note,$owner,$did,$source,json_encode($plan, JSON_THROW_ON_ERROR),count($plan),$now]);
        // A killed request cannot run its normal error/enqueue path. Do not steal an active lease.
        $db->prepare("INSERT INTO bsky_crosspost_retries
            (note_id,owner_user_id,next_attempt_at,created_at,updated_at)
            VALUES (?,?,?,?,?) ON CONFLICT (note_id) DO NOTHING")
            ->execute([$note,$owner,gmdate('c', time()+600),$now,$now]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    // A competing publisher may have won. Always use the persisted keys.
    return ap_bsky_delivery_load($note) ?? throw new RuntimeException('Missing delivery plan');
}

function ap_bsky_delivery_action(int $step, int $count, int $confirmed): string
{
    if ($count < 1 || $count > 42 || $step < 0 || $step > 2*$count || intdiv($step, 2) !== $confirmed) {
        throw new RuntimeException('Invalid delivery checkpoint');
    }
    if ($confirmed === $count) return 'finish';
    return $step % 2 ? 'reconcile' : 'create';
}

/** Compare-and-set prevents a stale worker advancing or losing another worker's receipt. */
function ap_bsky_delivery_step(array $job, int $step, array $refs): void
{
    $st = ap_db()->prepare('UPDATE bsky_delivery SET step = step + 1, receipts_json = ?, updated_at = ?
        WHERE note_id = ? AND owner_user_id = ? AND did = ? AND step = ? AND plan_json IS NOT NULL');
    $st->execute([json_encode($refs, JSON_THROW_ON_ERROR),gmdate('c'),$job['note_id'],$job['owner_user_id'],$job['did'],$step]);
    if ($st->rowCount() !== 1) throw new RuntimeException('Delivery checkpoint changed');
}

/** Compare decoded record values without depending on JSON object key order. */
function ap_bsky_delivery_equal(mixed $a, mixed $b): bool
{
    if (!is_array($a) || !is_array($b)) return $a === $b;
    if (count($a) !== count($b)) return false;
    foreach ($a as $key => $value) {
        if (!array_key_exists($key, $b) || !ap_bsky_delivery_equal($value, $b[$key])) return false;
    }
    return true;
}

/** Only the PDS's explicit RecordNotFound permits another create. Never overwrite an unrelated record. */
function ap_bsky_delivery_probe(string $pds, string $access, string $did, array $part): ?array
{
    $post = null;
    $records = [['collection' => 'app.bsky.feed.post', 'record' => $part['record']], ...$part['gates']];
    foreach ($records as $i => $expected) {
        $query = ['repo'=>$did, 'collection'=>$expected['collection'], 'rkey'=>$part['rkey']];
        $res = ap_bsky_xrpc($pds, 'com.atproto.repo.getRecord', 'GET', $query, null, $access, 5);
        if (empty($res['ok'])) {
            if ($i === 0 && ($res['json']['error'] ?? '') === 'RecordNotFound'
                && in_array($res['status'] ?? 0, [400,404], true)) return null;
            return $res;
        }
        $doc = $res['json'] ?? [];
        $uri = 'at://'.$did.'/'.$expected['collection'].'/'.$part['rkey'];
        if (($doc['uri'] ?? '') !== $uri || empty($doc['cid'])
            || !ap_bsky_delivery_equal($doc['value'] ?? null, $expected['record'])) {
            return ['ok'=>false, 'error'=>'Bluesky record differs from reserved delivery'];
        }
        if ($i === 0) $post = ['ok'=>true, 'uri'=>$uri, 'cid'=>$doc['cid']];
    }
    return $post;
}

function ap_bsky_delivery_run(array $job, int $owner, string $did, string $source, string $pds, string $access): array
{
    $note = $job['note_id'];
    if ((int)$job['owner_user_id'] !== $owner || $job['did'] !== $did || $job['source_hash'] !== $source) {
        throw new DomainException('Bluesky delivery source or account changed');
    }
    $plan = json_decode($job['plan_json'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
    $refs = json_decode($job['receipts_json'], true, 512, JSON_THROW_ON_ERROR);
    $step = (int)$job['step'];
    $count = (int)$job['segment_count'];
    while (($action = ap_bsky_delivery_action($step, $count, count($refs))) !== 'finish') {
        if (ap_bsky_budget_exceeded()) return ['ok'=>false,'deferred'=>true,'error'=>'Bluesky delivery budget exceeded'];
        if ($source !== ap_bsky_delivery_read($note, $owner, $did)['source_hash']) {
            throw new DomainException('Bluesky delivery source changed');
        }
        $i = count($refs);
        $part = $plan[$i] ?? throw new RuntimeException('Incomplete delivery plan');
        if ($i > 0) {
            $part['record']['reply'] = ['root'=>$plan[0]['record']['reply']['root'] ?? $refs[0], 'parent'=>$refs[$i-1]];
        }
        if ($action === 'create') {
            ap_bsky_delivery_step($job, $step++, $refs);
        }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $res = $action === 'reconcile' ? ap_bsky_delivery_probe($pds, $access, $did, $part) : null;
            $res ??= ap_bsky_write_segment($pds, $access, $did, $part);
            if (!empty($res['ok']) || $attempt || !str_contains((string)($res['error'] ?? ''), 'Expired')) break;
            $tok = ap_bsky_access_token($owner, true, 4);
            if (empty($tok['ok'])) break;
            $access = $tok['access'];
        }
        if (empty($res['ok'])) {
            return $res + ['posts'=>$i, 'uris'=>array_column($refs,'uri'), 'cids'=>array_column($refs,'cid')];
        }
        $refs[] = ['uri'=>$res['uri'], 'cid'=>$res['cid']];
        ap_bsky_delivery_step($job, $step++, $refs);
    }
    $tip = $refs[$count-1];
    if ($job['plan_json'] !== null) {
        foreach ($refs as $ref) {
            if (!ap_bsky_post_link_upsert($ref['uri'], $ref['cid'], $note, $note)) {
                throw new RuntimeException('Could not persist segment link');
            }
        }
        if (!ap_bsky_crosspost_save($note, $tip['uri'], $tip['cid'], $owner)) {
            throw new RuntimeException('Could not persist mirror tip');
        }
        ap_db()->prepare('UPDATE bsky_delivery SET plan_json = NULL, updated_at = ? WHERE note_id = ? AND step = ?')
            ->execute([gmdate('c'),$note,$step]);
        ap_bsky_maybe_sync_pin_after_crosspost($owner, $note);
    }
    return $refs[0] + ['ok'=>true,'tip_uri'=>$tip['uri'],'tip_cid'=>$tip['cid'],
        'uris'=>array_column($refs,'uri'),'cids'=>array_column($refs,'cid'),'posts'=>$count,
        'reply_nested'=>isset($plan[0]['record']['reply']), 'reply_fallback'=>false];
}
