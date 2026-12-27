<?php
declare(strict_types=1);

// Claude: Security and scheduled PDO fallback share this policy. Only the
// explicit operator action may bypass the revoked-token grace period.
function ap_oauth_retention_pages(PDO $db, string $target, string $stamp, bool $dryRun): int
{
    if ($target === 'oauth-expired-prune') {
        // Claude: mirror OAUTH_EXPIRED_FILTER. Login accepts open-ended
        // refresh credentials. A legacy space sorts before T even later today.
        $expired = "revoked_at IS NULL AND expires_at < ?
            AND (expires_at LIKE '____-__-__T__:__:__+00:00'
                OR (expires_at LIKE '____-__-__ __:__:__'
                    AND replace(expires_at,' ','T') || '+00:00' < ?))
            AND ((refresh_expires_at IS NULL AND refresh_token_hash IS NULL)
                OR (refresh_expires_at LIKE '____-__-__T__:__:__+00:00' AND refresh_expires_at < ?))";
        return ap_retention_pages($db, 'oauth_tokens', 'expires_at', 'id', $expired,
            [$stamp, $stamp, $stamp], $dryRun, true);
    }
    if ($target === 'oauth-revoked-prune') {
        return ap_retention_pages($db, 'oauth_tokens', 'revoked_at', 'id', 'revoked_at < ?', [$stamp], $dryRun, true);
    }
    throw new InvalidArgumentException('Unknown OAuth retention target');
}

// Internal SQL fragments come only from fixed maintenance policies. Bind
// every cutoff twice so the DELETE rechecks the locked page. Never commit
// a transaction owned by the caller.
function ap_retention_pages(PDO $db, string $table, string $clock, string $keys, string $expired,
    array $params, bool $dryRun, bool $drain): int
{
    if ($dryRun) {
        $st = $db->prepare("SELECT COUNT(*) FROM $table WHERE $expired");
        $st->execute($params);
        return (int) $st->fetchColumn();
    }
    // Drain retained history and expired private Asks through the initial maximum ID.
    $bound = '';
    if ($drain) {
        $high = (int) $db->query("SELECT COALESCE(MAX(id),0) FROM $table")->fetchColumn();
        $bound = " AND id <= $high";
    }
    $select = "SELECT $keys FROM $table WHERE $expired$bound ORDER BY $clock LIMIT 500";
    $sql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
        ? "WITH expired AS MATERIALIZED ($select FOR UPDATE SKIP LOCKED)
           DELETE FROM $table WHERE $expired AND ($keys) IN (SELECT $keys FROM expired)"
        : "DELETE FROM $table WHERE $expired AND ($keys) IN ($select)";
    $st = $db->prepare($sql);
    $deleted = 0;
    for ($pass = 0; $drain || $pass < 20; $pass++) {
        $st->execute(array_merge($params, $params));
        $deleted += $st->rowCount();
        if ($st->rowCount() < 500) break;
    }
    return $deleted;
}
