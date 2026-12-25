<?php
declare(strict_types=1);

// Test-only comparison for the retired classic HTML tabs. Unlike in-app Posts,
// classic Posts exclude thread continuations. Keep their historical page caps.
function classic_profile_page_reference(string $tab, string $actorKey, int $limit = 40, int $offset = 0): array
{
    $actorKey = strtolower(trim($actorKey));
    if ($actorKey === '') {
        return [];
    }
    $filter = match ($tab) {
        'posts' => "TRIM(COALESCE(in_reply_to, '')) = ''",
        'replies' => "TRIM(COALESCE(in_reply_to, '')) <> ''",
        'media' => "raw_create_json LIKE '%\"attachment\"%'",
    };
    $prefix = 'https://mkultra.monster/users/' . rawurlencode($actorKey) . '/';
    $limit = max(1, min($tab === 'posts' ? 5000 : 200, $limit));
    $st = ap_db()->prepare("SELECT * FROM outbox_notes
        WHERE id LIKE ? ESCAPE '!' AND COALESCE(visibility, 'public') = 'public' AND $filter
        ORDER BY published DESC LIMIT ? OFFSET ?");
    $st->execute([ap_outbox_prefix_pattern($prefix), $limit, max(0, $offset)]);
    return $st->fetchAll() ?: [];
}
