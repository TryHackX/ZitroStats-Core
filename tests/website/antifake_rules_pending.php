<?php
declare(strict_types=1);

// 7.14.0 (AF-09): a change of the link rules of the servers (here MultiAccountByAddress) marks the pairs of the index
// as being worked out again: the panel warns (links_pending, with the minutes since the change and to the next run of
// the links) until the worker has run the links with the new rules, and then the pair of an address only is gone.
// Run: php tests/website/antifake_rules_pending.php

require __DIR__ . '/antifake_common.inc';
require_once AFT_ROOT . '/website/lib/util.php';
require_once AFT_ROOT . '/website/lib/antifake.php';

function is_admin(): bool { return true; }
function admin_name(): string { return 'Admin1'; }

$e = new AftEnv(['servers' => [1 => 1]], '2026-12-17 12:00:00');
$rules = static function (int $byAddress): string {
    return json_encode(['keys' => [['key' => 'MultiAccountMaxShared', 'value' => '3'], ['key' => 'MultiAccountMinLinks', 'value' => '1'],
        ['key' => 'MultiAccountByAddress', 'value' => (string) $byAddress]]], JSON_THROW_ON_ERROR);
};
$e->src->prepare("INSERT INTO af_web_servers (server_id, version, name, port, seen_at, settings) VALUES (1, '2.2.1', 'rules', 23073, ?, ?)")
    ->execute(['2026-12-17 12:00:00', $rules(1)]);
// two accounts that share only an address
$e->record(1, aft_player('Ala', '', 'AAAAAAAAAAAAAAA1', '198.51.100.7', [aft_visit('2026-12-16 10:00:00', 600, '198.51.100.7', 'AAAAAAAAAAAAAAA1')]));
$e->record(2, aft_player('Ola', '', 'BBBBBBBBBBBBBBB2', '198.51.100.7', [aft_visit('2026-12-16 11:00:00', 600, '198.51.100.7', 'BBBBBBBBBBBBBBB2')]));
$e->pass();
$e->pass(['links' => true]);
$pairs = static fn(): int => (int) $e->val('SELECT COUNT(*) FROM afx_links');
$pending = static function () use ($e): ?array {
    $st = af_state_read($e->dst, [], ['links_minutes' => 5], [1], $e->t, gmdate('Y-m-d H:i:s', $e->t), $e->src);
    foreach ($st['warnings'] as $w) {
        if ($w[0] === 'links_pending') return $w;
    }
    return null;
};
check($pairs() === 1, 'by address: the two accounts are a pair');
check($pending() === null, 'fresh pairs: no warning');

// the rules change; the last run of the links was a minute ago, so the worker waits for its next one
$e->at('2026-12-17 12:01:00');
$e->src->prepare('UPDATE af_web_servers SET settings = ?')->execute([$rules(0)]);
$e->at('2026-12-17 12:02:00');
$e->pass();
$w = $pending();
check($w !== null, 'the rules changed: the panel says the pairs are worked out again');
same(0, (int) ($w[1] ?? -1), 'since the change: 0 minutes');
same(3, (int) ($w[2] ?? -1), 'ready in about 3 minutes (5 minutes after the last run of the links)');
check($pairs() === 1, 'until then the pair of the rules before stays');

// three minutes later: still waiting, the minutes move on
$e->at('2026-12-17 12:05:00');
$w = $pending();
same(3, (int) ($w[1] ?? -1), 'three minutes since the change');

// the next run of the links: the pair of an address only goes, and so does the warning
$e->at('2026-12-17 12:07:30');
$e->pass();
check($pairs() === 0, 'without MultiAccountByAddress the address alone links nobody');
check($pending() === null, 'the pairs are fresh: no warning');
same(0, $e->xstate('links_dirty'), 'nothing left to work out');

echo "antifake_rules_pending: ALL OK\n";
