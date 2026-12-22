<?php
/**
 * Server block-list subscriptions (api/ap-blocklist-sync.php): what a sync
 * decides to add, share, change and lift, and when it holds. No database.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/ap-blocklist-sync.php';

$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) {
        fwrite(STDERR, "blocklist-sync: FAIL {$why}\n");
        exit(1);
    }
    $n++;
};

$entries = [
    ['domain' => 'bad.example', 'severity' => 'suspend', 'comment' => 'spam'],
    ['domain' => 'loud.example', 'severity' => 'silence', 'comment' => ''],
    ['domain' => 'mkultra.monster', 'severity' => 'suspend', 'comment' => ''],
];
$desired = ap_blocklist_desired($entries, 'list');
$check(array_keys($desired) === ['bad.example', 'loud.example'], 'our own domain is never blocked: ' . json_encode(array_keys($desired)));
$check($desired['bad.example']['kind'] === 'block' && $desired['loud.example']['kind'] === 'mute', 'suspend = block, silence = mute');
$check(ap_blocklist_desired($entries, 'mute')['bad.example']['kind'] === 'mute', 'apply as mute');
$check(ap_blocklist_desired($entries, 'block')['loud.example']['kind'] === 'block', 'apply as block');
$check(ap_blocklist_apply_as('nonsense') === 'list', 'unknown apply_as falls back');

// First sync: everything new is added.
$plan = ap_blocklist_plan($desired, [], [], 0, false);
$check(array_keys($plan['add']) === ['bad.example', 'loud.example'] && $plan['held'] === null, 'first sync adds');

// Hand-made block stays untouched; another list's block is shared.
$existing = [
    'bad.example' => ['kind' => 'suspend', 'listed' => false],
    'loud.example' => ['kind' => 'block', 'listed' => true],
];
$plan = ap_blocklist_plan($desired, [], $existing, 0, false);
$check($plan['add'] === [] && !isset($plan['adopt']['bad.example']), 'a hand-made block is left alone');
$check(($plan['adopt']['loud.example'] ?? '') === 'block', 'another list\'s block is shared, kind kept');

// Later sync: changed severity, dropped domain, admin-lifted block not re-added.
$ours = ['bad.example' => 'block', 'loud.example' => 'block', 'gone.example' => 'block', 'lifted.example' => 'block'];
$desired2 = $desired + ['lifted.example' => ['kind' => 'block', 'comment' => '']];
$existing2 = [
    'bad.example' => ['kind' => 'block', 'listed' => true],
    'loud.example' => ['kind' => 'block', 'listed' => true],
    'gone.example' => ['kind' => 'block', 'listed' => true],
];
$plan = ap_blocklist_plan($desired2, $ours, $existing2, 4, false);
$check($plan['change'] === ['loud.example' => 'mute'], 'severity change is applied');
$check($plan['drop'] === ['gone.example'], 'a domain the list dropped is lifted');
$check($plan['add'] === [] && !isset($plan['change']['lifted.example']), 'a block the admin lifted by hand is not re-added');

// Holds.
$check(ap_blocklist_plan([], $ours, $existing2, 4, false)['held'] !== null, 'an empty list is held');
$check(ap_blocklist_plan([], $ours, $existing2, 4, true)['drop'] !== [], 'force applies an empty list');
$big = [];
for ($i = 0; $i < 9; $i++) {
    $big["d{$i}.example"] = ['kind' => 'block', 'comment' => ''];
}
$check(ap_blocklist_plan($big, [], [], 40, false)['held'] !== null, 'a list that shrank by more than half is held');
$check(ap_blocklist_plan($big, [], [], 15, false)['held'] === null, 'small lists are not held for shrinking');

echo "blocklist-sync: PASS ({$n} checks)\n";
