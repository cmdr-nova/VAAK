<?php
/** Wafrn-compatible ActivityPub Asks. */
declare(strict_types=1);

require_once __DIR__ . '/ap-db.php';
function ap_asks_migrate(): void
{
    static $done = false; if ($done) return; $done = true;
    try {
        $idDef = ap_db_driver() === 'pgsql' ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        ap_db()->exec("CREATE TABLE IF NOT EXISTS ap_asks (
            id {$idDef},
            ask_id TEXT NOT NULL UNIQUE,
            question TEXT NOT NULL,
            asker_actor TEXT,
            asked_actor TEXT NOT NULL,
            owner_user_id INTEGER NOT NULL DEFAULT 1,
            answered INTEGER NOT NULL DEFAULT 0,
            answer_note_id TEXT,
            ap_object TEXT,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        // Portable upgrade for databases created before Ask answers were linked
        // to their resulting public post. Skip when the column is already
        // there: ADD COLUMN takes ACCESS EXCLUSIVE even if it is a no-op.
        try {
            if (!ap_column_exists(ap_db(), 'ap_asks', 'answer_note_id')) {
                ap_db()->exec('ALTER TABLE ap_asks ADD COLUMN answer_note_id TEXT');
            }
        } catch (Throwable $e) { /* already exists */ }
        // Asks that arrive as Bluesky net.wafrn.feed.ask records keep their
        // AT-URI here so a delete or an answer can find them again.
        try {
            if (!ap_column_exists(ap_db(), 'ap_asks', 'bsky_uri')) {
                ap_db()->exec('ALTER TABLE ap_asks ADD COLUMN bsky_uri TEXT');
            }
        } catch (Throwable $e) { /* already exists */ }
        ap_db()->exec('CREATE INDEX IF NOT EXISTS idx_ap_asks_owner ON ap_asks(owner_user_id, answered, created_at DESC)');
        ap_db()->exec('CREATE INDEX IF NOT EXISTS idx_ap_asks_bsky_uri ON ap_asks(bsky_uri)');
        // Who may ask each account (Wafrn's wafrn.public.allowAsksFrom).
        // bsky_synced is the value last written to the account's Bluesky
        // net.wafrn.feed.askSettings record ('off' when the record was removed).
        ap_db()->exec("CREATE TABLE IF NOT EXISTS ap_ask_settings (
            owner_user_id INTEGER PRIMARY KEY,
            allow_from TEXT NOT NULL DEFAULT 'anyone',
            bsky_synced TEXT,
            updated_at TEXT NOT NULL
        )");
        ap_db()->exec("CREATE TABLE IF NOT EXISTS ap_wafrn_friend_servers (
            host TEXT PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 1,
            note TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        )");
    } catch (Throwable $e) { error_log('[asks] migrate: ' . $e->getMessage()); }
}

function ap_ask_answer_for_note(string $noteId): ?array
{
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '') return null;
    try {
        $st = ap_db()->prepare('SELECT * FROM ap_asks WHERE answer_note_id = ? OR answer_note_id = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) { return null; }
}

function ap_ask_by_id(string $askId): ?array
{
    $askId = rtrim(trim($askId), '/');
    if ($askId === '') return null;
    try {
        $st = ap_db()->prepare('SELECT * FROM ap_asks WHERE ask_id = ? OR ask_id = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$askId, $askId . '/']);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) { return null; }
}

/** Match a remote Wafrn answer to one of our outbound Asks. */
function ap_ask_record_remote_answer(string $remoteActor, string $question, string $answerId, int $ownerUserId): ?array
{
    $remoteActor = rtrim(trim($remoteActor), '/');
    $question = trim($question);
    $answerId = rtrim(trim($answerId), '/');
    if ($remoteActor === '' || $question === '' || $answerId === '' || $ownerUserId <= 0) return null;
    try {
        $st = ap_db()->prepare(
            'SELECT * FROM ap_asks WHERE owner_user_id = ? AND asker_actor = ? AND asked_actor = ? AND question = ? ORDER BY id DESC LIMIT 1'
        );
        $st->execute([$ownerUserId, rtrim(ap_db_owner_actor_id_for_user_id($ownerUserId), '/'), $remoteActor, $question]);
        $row = $st->fetch();
        if (!is_array($row)) return null;
        $now = ap_db_now();
        ap_db()->prepare('UPDATE ap_asks SET answered = 1, answer_note_id = ?, updated_at = ? WHERE id = ?')
            ->execute([$answerId, $now, (int) $row['id']]);
        $row['answered'] = 1;
        $row['answer_note_id'] = $answerId;
        return $row;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Resolve the cached identity shown alongside an answered Ask.
 * Never performs a synchronous remote actor fetch; the normal actor warmers
 * can fill remote_actors/media caches for the next render.
 *
 * @return array{display_name:string,handle:string,avatar:string}
 */
function ap_ask_actor_identity(string $actor): array
{
    $actor = rtrim(trim($actor), '/');
    $fallback = defined('AP_REMOTE_AVATAR_FALLBACK')
        ? AP_REMOTE_AVATAR_FALLBACK
        : 'https://mkultra.monster/img/avatar/default.webp';
    if ($actor === '' || !str_starts_with($actor, 'https://')) {
        return ['display_name' => 'Anonymous', 'handle' => '', 'avatar' => $fallback];
    }
    $local = function_exists('ap_local_user_by_actor_id') ? ap_local_user_by_actor_id($actor) : null;
    if (is_array($local)) {
        $key = (string) ($local['actor_key'] ?? '');
        $profile = $key !== '' && function_exists('ap_profile_get') ? ap_profile_get($key) : [];
        $avatar = function_exists('ap_local_avatar_url')
            ? ap_local_avatar_url((string) ($profile['icon_url'] ?? ''))
            : $fallback;
        return [
            'display_name' => trim((string) (($profile['name'] ?? '') ?: ($key !== '' ? $key : 'Local user'))),
            'handle' => $key !== '' ? '@' . $key . '@mkultra.monster' : '',
            'avatar' => $avatar,
        ];
    }
    // Bluesky askers (net.wafrn.feed.ask) are stored as bsky.app profile
    // URLs. Read the cached Bluesky profile; an ActivityPub lookup of a
    // bsky.app URL would only produce a DID-shaped placeholder.
    if (preg_match('~^https://bsky\.app/profile/(did:[a-z]+:[A-Za-z0-9._:%-]+)$~', $actor, $bm)) {
        $cached = function_exists('ap_bsky_actor_profile_cache_get') ? ap_bsky_actor_profile_cache_get($bm[1]) : null;
        $bp = is_array($cached['profile'] ?? null) ? $cached['profile'] : [];
        $bHandle = trim((string) ($bp['handle'] ?? ''));
        $bAvatar = (string) ($bp['avatar'] ?? '');
        return [
            'display_name' => trim((string) (($bp['displayName'] ?? '') ?: ($bHandle !== '' ? $bHandle : 'Bluesky user'))),
            'handle' => $bHandle !== '' ? '@' . $bHandle : '',
            'avatar' => str_starts_with($bAvatar, 'https://') ? $bAvatar : $fallback,
        ];
    }
    $label = function_exists('ap_remote_actor_label')
        ? ap_remote_actor_label($actor, false)
        : ['display_name' => '', 'handle' => ''];
    $row = function_exists('ap_remote_actor_get') ? ap_remote_actor_get($actor) : null;
    $avatar = '';
    if (function_exists('ap_peer_avatar_override')) {
        $avatar = (string) (ap_peer_avatar_override($actor) ?? '');
    }
    if ($avatar === '' && is_array($row)) {
        $avatar = (string) ($row['icon_source_url'] ?? '');
    }
    if ($avatar === '' && function_exists('ap_remote_media_get')) {
        $cached = ap_remote_media_get($actor, 'avatar');
        if (is_array($cached)) {
            $avatar = (string) ($cached['public_url'] ?? '');
        }
    }
    if (!str_starts_with($avatar, 'https://')) {
        $avatar = $fallback;
    }
    return [
        'display_name' => trim((string) (($label['display_name'] ?? '') ?: ($label['username'] ?? 'user'))),
        'handle' => (string) ($label['handle'] ?? ''),
        'avatar' => $avatar,
    ];
}

/** Build the exact Wafrn-compatible Ask context fragment for an answer Note. */
function ap_ask_representation_html(string $answerNoteId, string $question, string $askerActor): string
{
    $identity = ap_ask_actor_identity($askerActor);
    $display = trim((string) ($identity['display_name'] ?? ''));
    $handle = trim((string) ($identity['handle'] ?? ''));
    if ($display === '') $display = $handle !== '' ? $handle : 'Someone';
    $label = htmlspecialchars($display, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $handleHtml = ($handle !== '' && strcasecmp($display, $handle) !== 0)
        ? ' <span class="h-card">' . htmlspecialchars($handle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>'
        : '';
    return '<p><a href="' . htmlspecialchars($askerActor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $label . '</a>' . $handleHtml
        . ' <a href="' . htmlspecialchars($answerNoteId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">asked</a> </p> <blockquote>'
        . htmlspecialchars($question, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</blockquote> ';
}

/**
 * Canonical VAAK Ask card (accent box).
 *
 * Theme-aware: uses --primary / --primary-dim when the surface defines them
 * (VAAK accent settings). Fallbacks keep public profiles and Mastodon-compatible
 * status HTML readable when those vars are absent.
 *
 * Wire format for federation stays ap_ask_representation_html(); this is
 * presentation only (timeline, note pages, profiles, status.content HTML).
 *
 * @param array{
 *   question:string,
 *   asker_actor?:string,
 *   asker_label?:string,
 *   answer?:string|null,
 *   show_avatar?:bool
 * } $opts
 */
function ap_ask_card_html(array $opts): string
{
    $question = trim((string) ($opts['question'] ?? ''));
    if ($question === '') {
        return '';
    }
    $askerActor = rtrim(trim((string) ($opts['asker_actor'] ?? '')), '/');
    $answer = isset($opts['answer']) ? trim((string) $opts['answer']) : '';
    $showAvatar = !array_key_exists('show_avatar', $opts) || !empty($opts['show_avatar']);

    $display = '';
    $handle = '';
    $avatar = '';
    if ($askerActor !== '' && function_exists('ap_ask_actor_identity')) {
        $identity = ap_ask_actor_identity($askerActor);
        $display = trim((string) ($identity['display_name'] ?? ''));
        $handle = trim((string) ($identity['handle'] ?? ''));
        $avatar = trim((string) ($identity['avatar'] ?? ''));
    }
    $labelOpt = trim((string) ($opts['asker_label'] ?? ''));
    if ($display === '') {
        $display = $labelOpt !== '' ? $labelOpt : ($handle !== '' ? $handle : 'Someone');
    }

    $border = 'var(--primary, #ff70c7)';
    $bg = 'var(--primary-dim, rgba(255,112,199,.12))';
    $labelColor = 'var(--primary, #ff70c7)';

    $nameEsc = htmlspecialchars($display, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $labelInner = $nameEsc . ' asked';
    if ($handle !== '' && strcasecmp($display, $handle) !== 0) {
        $labelInner = $nameEsc
            . ' <span class="ask-handle" style="font-weight:500;opacity:.85">'
            . htmlspecialchars($handle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</span> asked';
    }

    $avatarHtml = '';
    if ($showAvatar && str_starts_with($avatar, 'https://')) {
        $avatarHtml = '<img class="ask-avatar" src="'
            . htmlspecialchars($avatar, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '" alt="" width="32" height="32" loading="lazy" referrerpolicy="no-referrer"'
            . ' style="border-radius:50%;object-fit:cover;flex:0 0 auto">';
    }

    // Keep profile navigation inside VAAK. Local actors use the canonical
    // pretty on-VAAK profile; remote actors use VAAK's remote-profile view.
    $askerUrl = '';
    if ($askerActor !== '' && str_starts_with($askerActor, 'https://')) {
        if (function_exists('admin_profile_app_href')) {
            $askerUrl = admin_profile_app_href($askerActor, 'home');
        } elseif (function_exists('ap_vaak_pretty_profile_path')
            && preg_match('#^https://mkultra\.monster/users/([A-Za-z0-9_]+)$#i', $askerActor, $mLocalAsk)) {
            $askerUrl = ap_vaak_pretty_profile_path(strtolower($mLocalAsk[1]));
        } else {
            $askerUrl = '/vaak/?view=remote_profile&actor=' . rawurlencode($askerActor) . '&from=home';
        }
    }
    if ($askerUrl !== '') {
        $labelBlock = '<a class="ask-label" href="'
            . htmlspecialchars($askerUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '" style="display:inline-block;font-weight:700;margin-bottom:.4rem;color:'
            . $labelColor . ';text-decoration:none">' . $labelInner . '</a>';
    } else {
        $labelBlock = '<div class="ask-label" style="font-weight:700;margin-bottom:.4rem;color:'
            . $labelColor . '">' . $labelInner . '</div>';
    }

    $html = '<div class="ask-container" style="display:flex;gap:.65rem;align-items:flex-start;margin:.35rem 0 .65rem;padding:.7rem .8rem;border:1px solid '
        . $border . ';border-radius:8px;background:' . $bg . '">'
        . $avatarHtml
        . '<div class="ask-body" style="min-width:0;flex:1 1 auto">'
        . $labelBlock
        . '<blockquote class="ask-text" style="margin:0;padding:.15rem 0 .15rem .75rem;border-left:3px solid '
        . $border . ';white-space:pre-wrap">'
        . nl2br(htmlspecialchars($question, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
        . '</blockquote>';

    if ($answer !== '') {
        // Text fallback: some Mastodon-compatible clients strip HR / styles.
        $html .= '<hr class="ask-divider" style="margin:.7rem 0;border:0;border-top:1px solid '
            . $border . '">'
            . '<p class="ask-divider-fallback" aria-hidden="true">────────────</p>'
            . '<div class="ask-answer" style="white-space:pre-wrap">'
            . nl2br(htmlspecialchars($answer, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
            . '</div>';
    }

    return $html . '</div></div>';
}

/** Ask card from an ap_asks / mention ask row (question only unless $includeAnswer). */
function ap_ask_card_html_from_row(array $askRow, bool $includeAnswer = false): string
{
    $answer = '';
    if ($includeAnswer) {
        $answer = (string) ($askRow['ask_answer'] ?? $askRow['answer'] ?? '');
    }
    $label = trim((string) ($askRow['asker_label'] ?? ''));
    return ap_ask_card_html([
        'question' => (string) ($askRow['question'] ?? $askRow['ask_question'] ?? ''),
        'asker_actor' => (string) ($askRow['asker_actor'] ?? $askRow['ask_actor'] ?? ''),
        'asker_label' => $label,
        'answer' => $answer,
        'show_avatar' => (($askRow['asker_actor'] ?? $askRow['ask_actor'] ?? '') !== ''),
    ]);
}

/**
 * Parse Wafrn/VAAK compact Ask text into structured parts.
 *
 * @return array{asker_label:string,question:string,answer:string}|null
 */
function ap_ask_parse_compact_text(string $text): ?array
{
    $raw = trim($text);
    if ($raw === '') {
        return null;
    }
    $asker = '';
    $question = '';
    $answer = '';
    // HTML form: <p>@user asked</p><blockquote>q</blockquote>answer
    if (preg_match('~^\s*<p>(.*?)\s+asked\s*</p>\s*<blockquote[^>]*>(.*?)</blockquote>\s*(.*)$~isu', $raw, $m)) {
        $asker = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $question = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $answer = trim(html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    } else {
        $plain = trim(html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        // Multiline Wafrn firehose summary: "@user@host asked\n\nquestion\n\nanswer"
        if (preg_match('/^(@[^\s]+)\s+asked\s*\n+(.+)$/isu', $plain, $m)) {
            $asker = trim($m[1]);
            $rest = trim($m[2]);
            if (preg_match('/^(.*?)\n\s*\n+(.+)$/su', $rest, $parts)) {
                $question = trim($parts[1]);
                $answer = trim($parts[2]);
            } else {
                $question = $rest;
            }
        } elseif (preg_match('/^(.{1,240}?)\s+asked\s+(.{1,20000})$/isu', $plain, $m)) {
            $asker = trim($m[1]);
            $rest = trim($m[2]);
            if (preg_match('/^(.*?)\n\s*\n+(.+)$/su', $rest, $parts)) {
                $question = trim($parts[1]);
                $answer = trim($parts[2]);
            } else {
                $question = $rest;
            }
        } else {
            return null;
        }
    }
    $anonymous = strcasecmp(trim($asker), 'anonymous') === 0;
    if ($asker === '' || $question === '' || (!$anonymous && !str_contains($asker, '@'))) {
        return null;
    }
    return [
        'asker_label' => $asker,
        'question' => $question,
        'answer' => $answer,
    ];
}

/**
 * Resolve Ask context for any object URL (local answer, outbound→remote answer,
 * federated Wafrn answer via mentions, or compact text parse).
 *
 * @return array{question:string,asker_actor:string,asker_label:string,answer:string}|null
 */
function ap_ask_context_for_object(string $objectId, ?string $fallbackText = null): ?array
{
    $objectId = rtrim(trim($objectId), '/');
    if ($objectId !== '' && function_exists('ap_ask_answer_for_note')) {
        $local = ap_ask_answer_for_note($objectId);
        if (is_array($local) && trim((string) ($local['question'] ?? '')) !== '') {
            return [
                'question' => trim((string) $local['question']),
                'asker_actor' => (string) ($local['asker_actor'] ?? ''),
                'asker_label' => '',
                'answer' => '',
            ];
        }
    }
    if ($objectId !== '' && str_starts_with($objectId, 'https://')) {
        try {
            $st = ap_db()->prepare(
                'SELECT ask_actor, ask_question, ask_answer FROM mentions
                 WHERE (object_id = ? OR object_id = ?) AND deleted_at IS NULL AND ask_question <> \'\'
                 ORDER BY id DESC LIMIT 1'
            );
            $st->execute([$objectId, $objectId . '/']);
            $row = $st->fetch();
            if (is_array($row) && trim((string) ($row['ask_question'] ?? '')) !== '') {
                return [
                    'question' => trim((string) $row['ask_question']),
                    'asker_actor' => (string) ($row['ask_actor'] ?? ''),
                    'asker_label' => '',
                    'answer' => trim((string) ($row['ask_answer'] ?? '')),
                ];
            }
        } catch (Throwable $e) {
            // table/columns may be mid-migrate
        }
    }
    if (is_string($fallbackText) && trim($fallbackText) !== '') {
        $parsed = ap_ask_parse_compact_text($fallbackText);
        if (is_array($parsed)) {
            return [
                'question' => $parsed['question'],
                'asker_actor' => '',
                'asker_label' => $parsed['asker_label'],
                'answer' => $parsed['answer'],
            ];
        }
    }
    return null;
}

/**
 * Render Wafrn's compact remote Ask representation for Mastodon-compatible
 * clients. Wafrn intentionally sends this as ordinary Note text, so it needs
 * a presentation hint at the VAAK status boundary rather than in storage.
 */
function ap_wafrn_remote_ask_html(string $text): ?string
{
    $parsed = ap_ask_parse_compact_text($text);
    if ($parsed === null) {
        return null;
    }
    return ap_ask_card_html([
        'question' => $parsed['question'],
        'asker_label' => $parsed['asker_label'],
        'answer' => $parsed['answer'],
        'show_avatar' => false,
    ]);
}

/** Format an answered Ask for the connected Bluesky mirror. */
function ap_ask_bluesky_mirror_text(string $answer, array $ask): string
{
    $identity = ap_ask_actor_identity((string) ($ask['asker_actor'] ?? ''));
    $label = trim((string) (($identity['handle'] ?? '') ?: ($identity['display_name'] ?? 'User')));
    if ($label === '') {
        $label = 'User';
    }
    $question = trim((string) ($ask['question'] ?? ''));
    $answer = trim($answer);
    if ($question === '') {
        return $answer;
    }
    return $label . ' asked: ' . $question . "\n\n" . $answer;
}

function ap_wafrn_ask_level_from_actor(array $doc): int
{
    $v = (int) ($doc['_wafrn_asks'] ?? 0);
    return in_array($v, [1, 2], true) ? $v : 0;
}

/*
 * Ask authorization (Wafrn 2026.11 "asks rework").
 *
 * Wafrn now lets each account choose who may ask it: anyone, people it
 * follows ("following"), people who follow it ("followers") or mutuals.
 * The choice travels in two places, and VAAK reads and writes both:
 *  - ActivityPub: the actor document's _wafrn_allowAsksFrom, next to the
 *    _wafrn_asks level marker.
 *  - Bluesky: a net.wafrn.feed.askSettings record with rkey "self" whose
 *    "allow" field holds the same value. Bluesky asks themselves are
 *    net.wafrn.feed.ask records ({subject, question}) in the asker's repo,
 *    and the answer post carries askUri pointing back at that record.
 * Anything other than "anyone" needs a signed-in asker, so it also rules out
 * anonymous asks. A value VAAK does not know is read as "mutuals", the
 * strictest choice, as Wafrn does.
 */

/** @return list<string> */
function ap_ask_allow_values(): array
{
    return ['anyone', 'following', 'followers', 'mutuals'];
}

function ap_ask_normalize_allow(mixed $value): string
{
    $value = is_string($value) ? strtolower(trim($value)) : '';
    if ($value === '') return 'anyone';
    return in_array($value, ap_ask_allow_values(), true) ? $value : 'mutuals';
}

/** Who may ask this account. Defaults to anyone, like Wafrn. */
function ap_ask_allow_from(int $ownerUserId): string
{
    if ($ownerUserId < 1) return 'anyone';
    ap_asks_migrate();
    try {
        $st = ap_db()->prepare('SELECT allow_from FROM ap_ask_settings WHERE owner_user_id = ?');
        $st->execute([$ownerUserId]);
        $value = $st->fetchColumn();
        return ap_ask_normalize_allow(is_string($value) ? $value : '');
    } catch (Throwable $e) {
        return 'anyone';
    }
}

/** Save who may ask this account. @return array{ok:bool,allow:string,changed:bool,error?:string} */
function ap_ask_allow_from_save(int $ownerUserId, string $allow): array
{
    $allow = strtolower(trim($allow));
    if ($ownerUserId < 1 || !in_array($allow, ap_ask_allow_values(), true)) {
        return ['ok' => false, 'allow' => 'anyone', 'changed' => false, 'error' => 'Pick who can send you Asks.'];
    }
    $before = ap_ask_allow_from($ownerUserId);
    try {
        ap_db()->prepare(
            'INSERT INTO ap_ask_settings (owner_user_id, allow_from, updated_at) VALUES (?, ?, ?)
             ON CONFLICT(owner_user_id) DO UPDATE SET allow_from = excluded.allow_from, updated_at = excluded.updated_at'
        )->execute([$ownerUserId, $allow, ap_db_now()]);
    } catch (Throwable $e) {
        error_log('[asks] allow save: ' . $e->getMessage());
        return ['ok' => false, 'allow' => $before, 'changed' => false, 'error' => 'Could not save your Ask settings right now.'];
    }
    return ['ok' => true, 'allow' => $allow, 'changed' => $before !== $allow];
}

/**
 * The rule itself. $askerFollowsAsked / $askedFollowsAsker are accepted
 * follows only. An anonymous asker passes only "anyone".
 */
function ap_ask_allow_permits(string $allow, bool $askerFollowsAsked, bool $askedFollowsAsker, bool $signedIn = true): bool
{
    $allow = ap_ask_normalize_allow($allow);
    if ($allow === 'anyone') return true;
    if (!$signedIn) return false;
    return match ($allow) {
        'following' => $askedFollowsAsker,
        'followers' => $askerFollowsAsked,
        default => $askerFollowsAsked && $askedFollowsAsker,
    };
}

/** Short sentence for the UI, e.g. "Only people @x follows can ask." */
function ap_ask_allow_sentence(string $allow, string $who): string
{
    return match (ap_ask_normalize_allow($allow)) {
        'following' => 'Only people ' . $who . ' follows can send Asks.',
        'followers' => 'Only people who follow ' . $who . ' can send Asks.',
        'mutuals' => 'Only mutuals of ' . $who . ' can send Asks.',
        default => 'Anyone signed in can send Asks.',
    };
}

/**
 * Accepted ActivityPub follow edges between a local account and another
 * actor (remote or local).
 *
 * @return array{0:bool,1:bool} [other follows local, local follows other]
 */
function ap_ask_ap_follow_edges(string $localActor, string $otherActor): array
{
    $localActor = rtrim(trim($localActor), '/');
    $otherActor = rtrim(trim($otherActor), '/');
    if ($localActor === '' || $otherActor === '') return [false, false];
    $followsLocal = false;
    $localFollows = false;
    try {
        $st = ap_db()->prepare('SELECT 1 FROM followers WHERE owner_actor_id = ? AND (actor_id = ? OR actor_id = ?) LIMIT 1');
        $st->execute([$localActor, $otherActor, $otherActor . '/']);
        $followsLocal = $st->fetchColumn() !== false;
    } catch (Throwable $e) { /* no follower rows */ }
    try {
        $hasState = function_exists('ap_following_has_state') ? ap_following_has_state(ap_db()) : false;
        $st = ap_db()->prepare('SELECT ' . ($hasState ? 'follow_state' : "'accepted'") . ' FROM following WHERE owner_actor_id = ? AND (actor_id = ? OR actor_id = ?) LIMIT 1');
        $st->execute([$localActor, $otherActor, $otherActor . '/']);
        $state = $st->fetchColumn();
        // Rows from before follow_state was tracked read 'unknown'; treat
        // them as the accepted follows they almost always are.
        $localFollows = $state !== false && !in_array(strtolower((string) $state), ['pending', 'rejected'], true);
    } catch (Throwable $e) { /* no following rows */ }
    return [$followsLocal, $localFollows];
}

/**
 * Bluesky follow edges between a local account (its synced Bluesky graph)
 * and a DID.
 *
 * @return array{0:bool,1:bool} [DID follows local, local follows DID]
 */
function ap_ask_bsky_follow_edges(int $ownerUserId, string $did): array
{
    if ($ownerUserId < 1 || !str_starts_with($did, 'did:') || !function_exists('ap_bsky_graph_sync_get')) {
        return [false, false];
    }
    return [
        is_array(ap_bsky_graph_sync_get($ownerUserId, 'follower', $did)),
        is_array(ap_bsky_graph_sync_get($ownerUserId, 'follow', $did)),
    ];
}

/** Whether a local account takes Asks at all (Settings > Profile). */
function ap_ask_owner_accepts_asks(string $actorKey): bool
{
    if ($actorKey === '' || !function_exists('ap_profile_get')) return true;
    $profile = ap_profile_get($actorKey);
    return !array_key_exists('asks_enabled', $profile) || !empty($profile['asks_enabled']);
}

function ap_wafrn_ask_allow_from_actor(array $doc): string
{
    return ap_ask_normalize_allow($doc['_wafrn_allowAsksFrom'] ?? '');
}

/**
 * Keep the account's Bluesky net.wafrn.feed.askSettings record in step with
 * its Ask settings, so Wafrn (and anything else reading the record) knows
 * whether and from whom this account takes Asks on Bluesky. Writes only
 * when the wanted state differs from the last one written.
 *
 * @return array{ok:bool,skipped?:bool,state?:string,error?:string}
 */
function ap_ask_bsky_settings_sync(int $ownerUserId, bool $force = false): array
{
    if ($ownerUserId < 1 || !function_exists('ap_bsky_session_row') || !function_exists('ap_bsky_xrpc')) {
        return ['ok' => true, 'skipped' => true];
    }
    $session = ap_bsky_session_row($ownerUserId);
    if ($session === null) return ['ok' => true, 'skipped' => true];
    ap_asks_migrate();
    $actorKey = '';
    try {
        $st = ap_db()->prepare('SELECT actor_key FROM ap_users WHERE id = ?');
        $st->execute([$ownerUserId]);
        $actorKey = (string) ($st->fetchColumn() ?: '');
    } catch (Throwable $e) { /* keep default */ }
    $wanted = ap_ask_owner_accepts_asks($actorKey) ? ap_ask_allow_from($ownerUserId) : 'off';
    $synced = null;
    try {
        $st = ap_db()->prepare('SELECT bsky_synced FROM ap_ask_settings WHERE owner_user_id = ?');
        $st->execute([$ownerUserId]);
        $v = $st->fetchColumn();
        $synced = is_string($v) ? $v : null;
    } catch (Throwable $e) { /* write it */ }
    if (!$force && $synced === $wanted) return ['ok' => true, 'skipped' => true, 'state' => $wanted];

    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) $tok = ap_bsky_access_token($ownerUserId, true);
    if (empty($tok['ok'])) return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No Bluesky session')];
    $pds = rtrim((string) ($session['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $did = (string) ($session['did'] ?? '');
    if (!str_starts_with($did, 'did:')) return ['ok' => false, 'error' => 'No Bluesky DID'];
    $collection = 'net.wafrn.feed.askSettings';
    if ($wanted === 'off') {
        $endpoint = 'com.atproto.repo.deleteRecord';
        $body = ['repo' => $did, 'collection' => $collection, 'rkey' => 'self'];
    } else {
        $endpoint = 'com.atproto.repo.putRecord';
        $body = ['repo' => $did, 'collection' => $collection, 'rkey' => 'self', 'record' => [
            '$type' => $collection,
            'allow' => $wanted,
            'createdAt' => gmdate('Y-m-d\TH:i:s.000\Z'),
        ]];
    }
    $res = ap_bsky_xrpc($pds, $endpoint, 'POST', null, $body, (string) $tok['access'], 8);
    if (empty($res['ok']) && (int) ($res['status'] ?? 0) === 401) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) $res = ap_bsky_xrpc($pds, $endpoint, 'POST', null, $body, (string) $tok['access'], 8);
    }
    if (empty($res['ok'])) return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Bluesky write failed')];
    try {
        ap_db()->prepare(
            "INSERT INTO ap_ask_settings (owner_user_id, allow_from, bsky_synced, updated_at) VALUES (?, 'anyone', ?, ?)
             ON CONFLICT(owner_user_id) DO UPDATE SET bsky_synced = excluded.bsky_synced"
        )->execute([$ownerUserId, $wanted, ap_db_now()]);
    } catch (Throwable $e) { /* next save retries */ }
    return ['ok' => true, 'state' => $wanted];
}

/** "did:plc:x" or "at://did:plc:x" → the DID, as Wafrn's parseAskSubjectDid. */
function ap_ask_parse_subject_did(mixed $subject): ?string
{
    if (!is_string($subject)) return null;
    $did = rtrim(preg_replace('~^at://~', '', trim($subject)) ?? '', '/');
    return preg_match('/^did:[a-z]+:[a-zA-Z0-9._:%-]+$/', $did) ? $did : null;
}

/**
 * Take a net.wafrn.feed.ask commit from Jetstream. A create addressed to a
 * VAAK account's Bluesky DID becomes an Ask in that account's inbox when the
 * account's Ask settings allow the asker; a delete removes the Ask while it
 * is still unanswered.
 *
 * @return array{ok:bool,ignored?:bool,stored?:int,removed?:int,error?:string}
 */
function ap_ask_bsky_ingest_commit(string $repoDid, string $action, string $rkey, array $record): array
{
    if (!str_starts_with($repoDid, 'did:') || $rkey === '' || !preg_match('/^[A-Za-z0-9._~:-]{1,512}$/', $rkey)) {
        return ['ok' => false, 'ignored' => true];
    }
    ap_asks_migrate();
    $uri = 'at://' . $repoDid . '/net.wafrn.feed.ask/' . $rkey;
    if ($action === 'delete') {
        try {
            $st = ap_db()->prepare('DELETE FROM ap_asks WHERE bsky_uri = ? AND answered = 0');
            $st->execute([$uri]);
            return ['ok' => true, 'removed' => $st->rowCount()];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
    if ($action !== 'create') return ['ok' => true, 'ignored' => true];
    $subjectDid = ap_ask_parse_subject_did($record['subject'] ?? null);
    $question = is_string($record['question'] ?? null) ? $record['question'] : '';
    $question = trim(html_entity_decode(strip_tags(mb_substr($question, 0, 10240)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($subjectDid === null || $subjectDid === $repoDid || $question === '') {
        return ['ok' => true, 'ignored' => true];
    }
    $owners = function_exists('ap_bsky_jetstream_own_session_owners') ? ap_bsky_jetstream_own_session_owners($subjectDid) : [];
    if ($owners === []) return ['ok' => true, 'ignored' => true];
    // An account asking itself through a second connection is still itself.
    $askerOwners = function_exists('ap_bsky_jetstream_own_session_owners') ? ap_bsky_jetstream_own_session_owners($repoDid) : [];
    $askerActor = 'https://bsky.app/profile/' . $repoDid;
    if (function_exists('ap_is_blocked_actor') && ap_is_blocked_actor($askerActor)) {
        return ['ok' => true, 'ignored' => true];
    }
    $stored = 0;
    foreach ($owners as $owner) {
        $owner = (int) $owner;
        if ($owner < 1 || in_array($owner, $askerOwners, true)) continue;
        $ownerActor = rtrim(ap_db_owner_actor_id_for_user_id($owner), '/');
        $local = ap_local_user_by_actor_id($ownerActor);
        if (!is_array($local) || !ap_ask_owner_accepts_asks((string) ($local['actor_key'] ?? ''))) continue;
        if (function_exists('ap_bsky_hide_did_set') && !empty(ap_bsky_hide_did_set($owner)[$repoDid])) continue;
        if (function_exists('ap_bsky_graph_sync_get') && is_array(ap_bsky_graph_sync_get($owner, 'block', $repoDid))) continue;
        if (function_exists('ap_user_block_find') && ap_user_block_find($askerActor, null, $owner) !== null) continue;
        [$askerFollows, $ownerFollows] = ap_ask_bsky_follow_edges($owner, $repoDid);
        if (!ap_ask_allow_permits(ap_ask_allow_from($owner), $askerFollows, $ownerFollows)) continue;
        $askId = 'https://mkultra.monster/received-asks/bsky/' . substr(hash('sha256', $owner . '|' . $uri), 0, 32);
        $now = ap_db_now();
        $st = ap_db()->prepare('INSERT INTO ap_asks (ask_id,question,asker_actor,asked_actor,owner_user_id,ap_object,bsky_uri,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?) ON CONFLICT(ask_id) DO NOTHING');
        $st->execute([$askId, $question, $askerActor, $ownerActor, $owner,
            json_encode(['uri' => $uri, 'record' => $record], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $uri, $now, $now]);
        $stored += $st->rowCount();
        if ($st->rowCount() > 0 && function_exists('ap_bsky_actor_refresh_enqueue')) {
            // Warm the asker's name and avatar for the Asks list.
            ap_bsky_actor_refresh_enqueue($owner, $repoDid, true);
        }
    }
    return ['ok' => true, 'stored' => $stored];
}

/**
 * Fetch a Wafrn actor, tolerating the common /users/name form used by
 * Mastodon-style search results. Wafrn's canonical actor path is
 * /fediverse/blog/name, and that is where its _wafrn_asks marker lives.
 *
 * @return array{actor:string,document:array<string,mixed>}|null
 */
function ap_wafrn_ask_actor_document(string $targetActor): ?array
{
    $targetActor = rtrim(trim($targetActor), '/');
    if ($targetActor === '' || !str_starts_with($targetActor, 'https://')) return null;
    $candidates = [$targetActor];
    $parts = parse_url($targetActor);
    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = trim((string) ($parts['path'] ?? ''), '/');
    if ($host !== '' && preg_match('~^(?:users|@)/([^/]+)$~i', $path, $m)) {
        $candidates[] = 'https://' . $host . '/fediverse/blog/' . rawurlencode($m[1]);
    }
    foreach (array_values(array_unique($candidates)) as $candidate) {
        $doc = ap_fetch_as2_object($candidate);
        if (!is_array($doc) || ap_wafrn_ask_level_from_actor($doc) === 0) continue;
        $canonical = rtrim((string) ($doc['id'] ?? $candidate), '/');
        return ['actor' => $canonical !== '' ? $canonical : $candidate, 'document' => $doc];
    }
    return null;
}

function ap_wafrn_actor_host_known(string $actor): bool
{
    $host = strtolower((string) (parse_url($actor, PHP_URL_HOST) ?: ''));
    if ($host === '') return false;
    foreach (ap_wafrn_friend_inboxes(100) as $inbox) {
        if (strtolower((string) (parse_url($inbox, PHP_URL_HOST) ?: '')) === $host) return true;
    }
    return false;
}

/**
 * Add Wafrn's JSON-LD RsaSignature2017 envelope to an AskQuestion.  Wafrn
 * verifies this embedded signature in addition to the normal HTTP signature.
 * The small helper uses the same URDNA2015 normalization as Wafrn and keeps
 * the optional Python dependency out of the PHP request process.
 */
function ap_wafrn_sign_ask_activity(array $activity, string $creator, string $privPath, string $targetActor): ?array
{
    $script = __DIR__ . '/ap-ask-jsonld-sign.py';
    if (!is_file($script) || !is_readable($privPath)) return null;
    $host = strtolower((string) (parse_url($targetActor, PHP_URL_HOST) ?: ''));
    if ($host === '') return null;
    $context = 'https://' . $host . '/contexts/identity-v1.jsonld';
    // The helper caps itself at 20 s; timeout(1) is the backstop so a stuck
    // child can never hold this PHP worker.
    $cmd = 'timeout -k 5 30 python3 ' . escapeshellarg($script)
        . ' --key ' . escapeshellarg($privPath)
        . ' --creator ' . escapeshellarg($creator)
        . ' --context ' . escapeshellarg($context);
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) return null;
    fwrite($pipes[0], json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $status = proc_close($proc);
    if ($status !== 0 || trim($out) === '') {
        error_log('[asks] JSON-LD signing failed: ' . trim($err));
        return null;
    }
    $signed = json_decode($out, true);
    return is_array($signed) && is_array($signed['signature'] ?? null) ? $signed : null;
}

function ap_ask_store_inbound(array $activity, int $ownerUserId, string $ownerActor): bool
{
    ap_asks_migrate();
    $target = ap_as_id($activity['target'] ?? null) ?: ap_as_id($activity['object'] ?? null);
    $actor = ap_as_id($activity['actor'] ?? null);
    $question = trim(strip_tags((string) ($activity['content'] ?? '')));
    $askId = ap_as_id($activity['id'] ?? null) ?: ('https://mkultra.monster/received-asks/' . bin2hex(random_bytes(12)));
    if ($target === null || $actor === null || $question === '' || strlen($question) > 10240) return false;
    $local = ap_local_user_by_actor_id($target);
    if (!is_array($local) || (int) ($local['id'] ?? 0) !== $ownerUserId) return false;
    $key = (string) ($local['actor_key'] ?? '');
    if ($key !== '' && function_exists('ap_profile_get')) {
        $profile = ap_profile_get($key);
        if (array_key_exists('asks_enabled', $profile) && empty($profile['asks_enabled'])) return false;
    }
    if (function_exists('ap_is_blocked_actor') && ap_is_blocked_actor($actor)) return false;
    $actor = rtrim($actor, '/');
    if (strcasecmp($actor, rtrim($target, '/')) === 0) return false;
    if (function_exists('ap_user_block_find') && ap_user_block_find($actor, null, $ownerUserId) !== null) return false;
    // The account's "who can ask me" choice, as Wafrn's userAllowsAskFrom.
    // The HTTP signature already binds $actor to the sender.
    $allow = ap_ask_allow_from($ownerUserId);
    if ($allow !== 'anyone') {
        [$askerFollows, $ownerFollows] = ap_ask_ap_follow_edges($target, $actor);
        if (!ap_ask_allow_permits($allow, $askerFollows, $ownerFollows)) return false;
    }
    $now = ap_db_now();
    $st = ap_db()->prepare('INSERT INTO ap_asks (ask_id,question,asker_actor,asked_actor,owner_user_id,ap_object,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(ask_id) DO NOTHING');
    $st->execute([$askId, mb_substr($question, 0, 10240), $actor, $target, $ownerUserId, json_encode($activity, JSON_UNESCAPED_SLASHES), $now, $now]);
    return $st->rowCount() > 0;
}

function ap_ask_send(string $targetActor, string $question, int $ownerUserId): array
{
    ap_asks_migrate();
    $targetActor = rtrim(trim($targetActor), '/');
    $question = trim(strip_tags($question));
    if (!str_starts_with($targetActor, 'https://') || $question === '') return ['ok'=>false,'error'=>'Actor and question are required.'];
    if (strlen($question) > 10240) $question = mb_substr($question, 0, 10240);
    $actorDoc = ap_wafrn_ask_actor_document($targetActor);
    if (!is_array($actorDoc)) return ['ok'=>false,'error'=>'This profile does not advertise Wafrn Asks.'];
    $targetActor = (string) ($actorDoc['actor'] ?? $targetActor);
    $doc = is_array($actorDoc['document'] ?? null) ? $actorDoc['document'] : [];
    $inbox = (string) (($doc['endpoints']['sharedInbox'] ?? '') ?: ($doc['inbox'] ?? ''));
    if ($inbox === '') return ['ok'=>false,'error'=>'That profile has no reachable inbox.'];
    $owner = ap_db_owner_actor_id_for_user_id($ownerUserId);
    $actor = rtrim($owner, '/');
    if (strcasecmp($actor, rtrim($targetActor, '/')) === 0) return ['ok'=>false,'error'=>'You cannot Ask yourself.'];
    // Wafrn drops an Ask its recipient does not allow without telling the
    // sender, so check the recipient's published rule first and say why.
    $allow = ap_wafrn_ask_allow_from_actor($doc);
    if ($allow !== 'anyone') {
        [$theyFollowUs, $weFollowThem] = ap_ask_ap_follow_edges($actor, $targetActor);
        if (!ap_ask_allow_permits($allow, $weFollowThem, $theyFollowUs)) {
            $who = function_exists('actor_handle') ? (string) actor_handle($targetActor) : 'this account';
            return ['ok'=>false,'error'=>ap_ask_allow_sentence($allow, $who)];
        }
    }
    $id = 'https://mkultra.monster/fediverse/asks/' . bin2hex(random_bytes(12));
    // VAAK never sends anonymous Asks: the authenticated local actor is always
    // included, regardless of the recipient's Wafrn level marker.
    $activity = ['@context'=>['https://www.w3.org/ns/activitystreams',['AskQuestion'=>'https://wafrn.net/ns#AskQuestion']], 'id'=>$id, 'type'=>'AskQuestion', 'actor'=>$actor, 'object'=>$targetActor, 'target'=>$targetActor, 'content'=>$question, 'to'=>[$targetActor]];
    $activity = ap_wafrn_sign_ask_activity($activity, ap_local_key_id(), ap_local_priv_path(), $targetActor);
    if (!is_array($activity)) return ['ok'=>false,'error'=>'The Wafrn-compatible JSON-LD signer is unavailable.'];
    $ok = ap_deliver_signed_json($inbox, $activity, ap_local_key_id(), ap_local_priv_path(), 8.0);
    if (!$ok) return ['ok'=>false,'error'=>'The Ask could not be delivered.'];
    $now = ap_db_now();
    ap_db()->prepare('INSERT INTO ap_asks (ask_id,question,asker_actor,asked_actor,owner_user_id,ap_object,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(ask_id) DO NOTHING')->execute([$id,$question,$actor,$targetActor,$ownerUserId,json_encode($activity,JSON_UNESCAPED_SLASHES),$now,$now]);
    return ['ok'=>true,'id'=>$id];
}
