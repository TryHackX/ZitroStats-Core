<?php
// php tests/website/tier_reviews.php: 7.7.0 (audit WWW-27, WWW-28). The list "Difficulty" of the moderation
// (lib/tiers.php tier_reviews) looks at every map with enough votes, not at the 500 with the most votes only (which
// could all be decided already and hide a map that waits). A decision (tier_review_decide, from the moderation and
// from Admin -> Maps) carries the median the page showed: a median changed since is not sent to the game. SQLite in
// memory stands in for MariaDB.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/social.php';
require __DIR__ . '/../../website/lib/rights.php';
require __DIR__ . '/../../website/lib/tiers.php';

final class CommunityRefusal extends RuntimeException
{
    public function __construct(public int $status, string $message, public int $retry = 0) { parent::__construct($message); }
}
$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['admin'] = true;
$GLOBALS['sent'] = [];
function community_set(string $k) { return ['tier_votes'=>true, 'tier_min_votes'=>3, 'mod_tier'=>true][$k] ?? null; }
function coop_requests_on(int $sid): bool { return $sid !== 9; }
function has_column(string $t, string $c): bool { return true; }
function has_table(string $t): bool { return true; }
function is_admin(): bool { return $GLOBALS['admin']; }
function community_ready(): bool { return true; }
function community_role(): string { return 'moderator'; }
function community_viewer(): ?array { return ['member'=>['id'=>7, 'role'=>'moderator']]; }
function admin_name(): string { return 'root'; }
function t(string $k, ...$a): string { return $k . ($a ? ':' . implode(',', $a) : ''); }
function tier_name(int $t): string { return 'T' . $t; }
function community_atomic(callable $work) { return $work(); }
function climb_decision_add(int $sid, string $action, string $map, string $value, string $who): int
{
    $GLOBALS['sent'][] = [$sid, $action, $map, $value, $who];
    return count($GLOBALS['sent']);
}
// whole numbers bound as numbers (SQLite compares a number bound as text with none)
function bound(string $sql, array $args): PDOStatement
{
    $st = $GLOBALS['pdo']->prepare($sql);
    foreach (array_values($args) as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->execute();
    return $st;
}
function rows(string $sql, array $args = []): array { return bound($sql, $args)->fetchAll(); }
function row(string $sql, array $args = []): ?array { return rows($sql, $args)[0] ?? null; }
function val(string $sql, array $args = []) { $r = row($sql, $args); return $r === null ? null : reset($r); }
function q(string $sql, array $args = []): PDOStatement
{
    // MariaDB's upsert as SQLite's
    if (str_contains($sql, 'ON DUPLICATE KEY UPDATE')) $sql = str_replace('INSERT INTO', 'INSERT OR REPLACE INTO', preg_replace('/\s+ON DUPLICATE KEY UPDATE.*$/s', '', $sql));
    return bound($sql, $args);
}
function refusal(callable $f): string
{
    try {
        $f();
        return '';
    } catch (CommunityRefusal $e) {
        return $e->status . ' ' . $e->getMessage();
    }
}
$pdo = $GLOBALS['pdo'];
$pdo->exec('CREATE TABLE zs_web_tier_votes (server_id INT, target TEXT, owner TEXT, tier INT)');
$pdo->exec('CREATE TABLE zs_web_tier_reviews (server_id INT, target TEXT, name TEXT, median INT, votes INT, state TEXT, decided_at INT, decided_by TEXT, job INT, PRIMARY KEY (server_id, target))');
// (the names compared without the letter case, as MariaDB's collation does)
$pdo->exec('CREATE TABLE zs_climb_maps (server_id INT, map_name TEXT COLLATE NOCASE, tier INT, tier_used INT, tier_suggested INT)');
$pdo->exec('CREATE TABLE zs_climb_decisions (server_id INT, run_id INT, action TEXT, map_name TEXT, applied_at INT)');
$votes = $pdo->prepare('INSERT INTO zs_web_tier_votes VALUES (?, ?, ?, ?)');
$map = $pdo->prepare('INSERT INTO zs_climb_maps VALUES (?, ?, 0, ?, 0)');
// 520 popular maps that wait for nothing (their median is the one in force), 30 more of a server without the requests,
// and one map with fewer votes whose players' difficulty differs: the one to decide
for ($i = 0; $i < 520; $i++) {
    $map->execute([1, "pop_$i", 3]);
    for ($v = 0; $v < 6; $v++) $votes->execute([1, "pop_$i", "o$v", 3]);
}
for ($i = 0; $i < 30; $i++) {
    $map->execute([9, "off_$i", 1]);
    for ($v = 0; $v < 7; $v++) $votes->execute([9, "off_$i", "o$v", 4]);
}
$map->execute([1, 'Needle', 2]);
foreach ([4, 4, 4, 5] as $v => $t) $votes->execute([1, 'needle', "n$v", $t]);

// ---- WWW-28: the list finds the map behind the 520 with more votes
$list = tier_reviews();
check(count($list) === 1 && $list[0]['name'] === 'Needle' && $list[0]['median'] === 4, 'the map to decide is on the list behind 520 maps with more votes');
// (the list of a server is kept for the request: it is asked for after the votes below change)
check(tier_reviews(9) === [], 'a server without the requests has none');

// ---- WWW-27: the decision carries the median shown
check(refusal(fn() => tier_review_decide(1, 'Needle', true, ['admin', null, 'root'], 5)) === '409 tier_rev_changed:T4', 'a median other than the one shown: nothing is decided');
check($GLOBALS['sent'] === [], 'nothing went to the game');
// the votes change after the page was drawn (the median is 5 now): the median shown (4) is refused
foreach ([5, 5, 5] as $v => $t) $votes->execute([1, 'needle', "m$v", $t]);
check(refusal(fn() => tier_review_decide(1, 'Needle', true, ['admin', null, 'root'], 4)) === '409 tier_rev_changed:T5', 'the votes changed since the page: refused, with the new median');
// a moderator: the same
check(count(tier_reviews(1)) === 1 && tier_reviews(1)[0]['median'] === 5, 'the list of the server shows the new median');
$GLOBALS['admin'] = false;
check(refusal(fn() => tier_review_decide(1, 'Needle', false, ['mod', 7, 'mod:#7'], 4)) === '409 tier_rev_changed:T5', 'a moderator\'s skip of a changed median: refused');
check(refusal(fn() => tier_review_decide(1, 'Needle', true, ['mod', 7, 'mod:#7'], 5)) === '', 'the median shown is the one in force: decided');
check($GLOBALS['sent'] === [[1, 'tier', 'Needle', '5', 'mod:#7']], 'the game gets the median the moderator saw');
check((int) val("SELECT median FROM zs_web_tier_reviews WHERE target='needle'") === 5, 'the review keeps it');
// a page of before sends no median: as before
$GLOBALS['admin'] = true;
$pdo->exec('UPDATE zs_climb_decisions SET applied_at=1');
$pdo->exec("DELETE FROM zs_climb_decisions");
check(refusal(fn() => tier_review_decide(1, 'Needle', true, ['admin', null, 'root'])) === '', 'without a median shown (a page of before): decided as before');

// ---- the forms send the median shown
$mod = (string) file_get_contents(__DIR__ . '/../../website/pages/moderate.php');
check(str_contains($mod, '<input type="hidden" name="median" value="\' . (int) $r[\'median\'] . \'">'), 'the moderation sends the median shown');
$adm = (string) file_get_contents(__DIR__ . '/../../website/pages/admin_maps.php');
check(str_contains($adm, "h((int) \$v['median'] . ':' . (string) \$m['map_name'])") && str_contains($adm, "tier_review_decide(server_id(), \$tierNow, true, ['admin', null, admin_name()], \$shown)"),
    'Admin -> Maps sends it with the map');
echo "Tier reviews OK\n";
