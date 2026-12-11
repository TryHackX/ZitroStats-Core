<?php
// php tests/website/tier_notify_sync.php: 7.7.0 (audit WWW-29). Once the game applied a difficulty set from the votes,
// its voters hear of it (lib/social.php tier_reviews_sync). The review lost its job before the notifications were
// written (in parts of 200): a failure between them left the other voters without one for good. Now both are one
// transaction: a failure leaves the job, the next pass tells every voter, and once. SQLite in memory; notify() writes
// as lib/requests.php does (200 a statement) and can be made to fail at its second part.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/social.php';

$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['fail_part'] = 0;
function bound(string $sql, array $args): PDOStatement
{
    $st = $GLOBALS['pdo']->prepare($sql);
    foreach (array_values($args) as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->execute();
    return $st;
}
function rows(string $sql, array $args = []): array { return bound($sql, $args)->fetchAll(); }
function val(string $sql, array $args = []) { $r = rows($sql, $args)[0] ?? null; return $r === null ? null : reset($r); }
function q(string $sql, array $args = []): PDOStatement { return bound($sql, $args); }
function community_atomic(callable $work)
{
    $GLOBALS['pdo']->beginTransaction();
    try {
        $out = $work();
        $GLOBALS['pdo']->commit();
        return $out;
    } catch (Throwable $e) {
        $GLOBALS['pdo']->rollBack();
        throw $e;
    }
}
function notify(array $owners, string $kind, int $sid, string $target, string $detail = ''): void
{
    foreach (array_chunk(array_values(array_unique($owners)), 200) as $part => $chunk) {
        if ($GLOBALS['fail_part'] === $part + 1) throw new RuntimeException('the database went away');
        $ins = $GLOBALS['pdo']->prepare('INSERT INTO zs_web_notifications (owner, kind, server_id, target, detail) VALUES (?, ?, ?, ?, ?)');
        foreach ($chunk as $owner) $ins->execute([$owner, $kind, $sid, $target, $detail]);
    }
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
$pdo = $GLOBALS['pdo'];
$pdo->exec('CREATE TABLE zs_web_tier_reviews (server_id INT, target TEXT, name TEXT, median INT, job INT)');
$pdo->exec('CREATE TABLE zs_climb_decisions (id INTEGER PRIMARY KEY, result TEXT, applied_at INT)');
$pdo->exec('CREATE TABLE zs_web_tier_votes (server_id INT, target TEXT, owner BLOB, tier INT)');
$pdo->exec('CREATE TABLE zs_web_notifications (owner TEXT, kind TEXT, server_id INT, target TEXT, detail TEXT)');
$pdo->exec("INSERT INTO zs_climb_decisions VALUES (11, 'ok: set', 1765400000)");
$pdo->exec("INSERT INTO zs_web_tier_reviews VALUES (1, 'needle', 'Needle', 4, 11)");
$vote = $pdo->prepare('INSERT INTO zs_web_tier_votes VALUES (1, ?, ?, 4)');
for ($i = 0; $i < 250; $i++) $vote->execute(['needle', hash('sha256', "voter $i", true)]);
$vote->execute(['other', hash('sha256', 'someone else', true)]);
$told = static fn(): int => (int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='tier_set' AND target='Needle'");
$job = static fn() => val("SELECT job FROM zs_web_tier_reviews WHERE target='needle'");

// the second part of the notifications fails: nothing is told, the job stays for the next pass
$GLOBALS['fail_part'] = 2;
$failed = false;
try { tier_reviews_sync(1); } catch (RuntimeException $e) { $failed = true; }
check($failed && $told() === 0 && (int) $job() === 11, 'a failure between the parts: no notification, the job stays');
// the next pass: every voter once
$GLOBALS['fail_part'] = 0;
tier_reviews_sync(1);
check($told() === 250 && $job() === null, 'the next pass tells all 250 voters and the job goes');
check((int) val("SELECT COUNT(DISTINCT owner) FROM zs_web_notifications") === 250, 'each voter once, nobody else');
tier_reviews_sync(1);
check($told() === 250, 'a pass after it tells nobody again');
echo "Tier notify sync OK\n";
