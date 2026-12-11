<?php
// php tests/website/webchat_retention.php: 7.7.0 (audit WWW-07). The lines written from the website into the game's chat
// are kept for the moderation WEBCHAT_KEEP_DAYS (14) days: the hourly clean-up removes the older ones also when nobody
// writes (webchat_gc), and the moderation counts and lists only the days it promises (webchat_keep_from). SQLite in
// memory stands in for the database.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/webchat.php';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function q(string $sql, array $args = []): PDOStatement
{
    global $pdo;
    // SQLite has no DELETE ... LIMIT (MariaDB has): the batch of the clean-up is one statement here
    if (str_starts_with($sql, 'DELETE')) $sql = (string) preg_replace('/ LIMIT \d+$/', '', $sql);
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st;
}
function has_table(string $t): bool { return $t === 'zs_web_chat_lines'; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}

$pdo->exec('CREATE TABLE zs_web_chat_lines (id INTEGER PRIMARY KEY, server_id INT, owner BLOB, name TEXT, text TEXT, at INT)');
$day = 86400;
$now = time();
$ins = $pdo->prepare('INSERT INTO zs_web_chat_lines (server_id, owner, name, text, at) VALUES (1, ?, ?, ?, ?)');
$ins->execute([str_repeat("\1", 32), 'Newer', 'thirteen days ago', $now - 13 * $day]);
$ins->execute([str_repeat("\2", 32), 'Older', 'fifteen days ago', $now - 15 * $day]);

// before the clean-up: the moderation's count and list (pages/moderate.php) see only the last 14 days
$from = webchat_keep_from();
check($from <= $now - 14 * $day + 1 && $from >= $now - 14 * $day - 1, 'the moderation keeps 14 days');
check((int) q('SELECT COUNT(*) FROM zs_web_chat_lines WHERE server_id=? AND at>=?', [1, $from])->fetchColumn() === 1, 'the count of the moderation leaves the old line out');
// no new line is written; the clean-up of the hour removes the old one
webchat_gc();
$left = q('SELECT name FROM zs_web_chat_lines')->fetchAll(PDO::FETCH_COLUMN);
check($left === ['Newer'], 'the clean-up removes the line older than 14 days without a new line');
webchat_gc();
check(q('SELECT COUNT(*) FROM zs_web_chat_lines')->fetchColumn() == 1, 'and keeps the newer one');
echo "Web chat retention OK\n";
