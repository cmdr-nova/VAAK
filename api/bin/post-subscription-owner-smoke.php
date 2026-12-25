<?php
declare(strict_types=1);

// Exercise the actual PHP point lookup and mutations with two independent owners.
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-db.php', [
    'ap_post_subscription_owner_user_id', 'ap_post_subscription_is', 'ap_post_subscription_set',
]);
function ap_db(): PDO {
    static $db;
    return $db ??= new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}
function ap_db_now(): string { return gmdate('c'); }
function ap_db_default_owner_user_id(): int { return 1; }
function check(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
ap_db()->exec("CREATE TABLE ap_users (id INTEGER PRIMARY KEY, actor_id TEXT);
    INSERT INTO ap_users VALUES (1, 'https://local.test/users/a'), (2, 'https://local.test/users/b');
    CREATE TABLE ap_post_subscriptions (owner_user_id INTEGER, target_actor_id TEXT, created_at TEXT,
        PRIMARY KEY (owner_user_id, target_actor_id))");
$target = 'https://remote.test/users/author';
check(!ap_post_subscription_set('https://local.test/users/b/', true, 2)['ok'], 'self subscription');
check(!ap_post_subscription_set('http://remote.test/users/author', true, 2)['ok'], 'invalid target');
check(ap_post_subscription_set($target . '/', true, 1)['ok'], 'subscribe first owner');
check(ap_post_subscription_is($target, 1) && !ap_post_subscription_is($target, 2), 'owner separation');
check(!empty(ap_post_subscription_set($target, true, 1)['already']), 'repeat subscribe');
ap_db()->prepare('INSERT INTO ap_post_subscriptions VALUES (2, ?, ?)')->execute([$target . '/', ap_db_now()]);
check(ap_post_subscription_is($target, 2), 'legacy trailing slash');
check(ap_post_subscription_set($target, false, 2)['ok'], 'unsubscribe second owner');
check(!ap_post_subscription_is($target, 2) && ap_post_subscription_is($target, 1), 'first owner remains subscribed');
check(!empty(ap_post_subscription_set($target, false, 2)['already']), 'repeat unsubscribe');
echo "post-subscription-owner: 9 checks passed\n";
