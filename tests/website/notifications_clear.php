<?php
// php tests/website/notifications_clear.php: "Delete all" of the notifications (pages/notifications.php) deletes what the
// page showed: its filter, also one the site switched off between the page and the click (the friends, the follows, the
// comments), and nothing that came after the page was drawn. Only "All" empties the list, and an unknown filter deletes
// nothing. The deletions run on an SQLite table in memory.
declare(strict_types=1);
require __DIR__ . '/../../website/pages/notifications.php';

final class CommunityRefusal extends RuntimeException
{
    public function __construct(public int $status, string $message, public int $retry = 0) { parent::__construct($message); }
}
final class Redirected extends RuntimeException {}
$GLOBALS['on'] = ['talk'=>true, 'friends'=>true, 'follows'=>true];
$GLOBALS['post'] = [];
$GLOBALS['flash'] = [];
$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
// MariaDB's LEFT() in SQLite
$GLOBALS['pdo']->sqliteCreateFunction('LEFT', static fn(?string $s, int $n): ?string => $s === null ? null : substr($s, 0, $n), 2);
function talk_ready(): bool { return $GLOBALS['on']['talk']; }
function people_friends_on(): bool { return $GLOBALS['on']['friends']; }
function follows_on(): bool { return $GLOBALS['on']['follows']; }
function notifications_ready(): bool { return true; }
function requests_ready(): bool { return false; }
function csrf_ok(): bool { return true; }
function post_str(string $k, int $max = 100): string { return substr((string) ($GLOBALS['post'][$k] ?? ''), 0, $max); }
function t(string $k, ...$a): string { return $k; }
function flash(string $tone, string $text): void { $GLOBALS['flash'][] = [$tone, $text]; }
function url(array $p = []): string { return '?' . http_build_query($p); }
function redirect(string $to): void { throw new Redirected($to); }
function q(string $sql, array $args = []): PDOStatement
{
    $sql = str_replace('UNHEX(?)', '?', $sql);
    $st = $GLOBALS['pdo']->prepare($sql);
    $st->execute($args);
    return $st;
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
function inbox(): array
{
    $GLOBALS['pdo']->exec('DELETE FROM zs_web_notifications');
    foreach (['cmt_reply', 'fr_ask', 'fw_run', 'req_done', 'mod_hidden'] as $kind) {
        foreach (['aa', 'bb'] as $owner) $GLOBALS['pdo']->exec("INSERT INTO zs_web_notifications(owner, kind, created) VALUES('$owner', '$kind', 1000)");
    }
    return kinds();
}
function kinds(string $owner = 'aa'): array
{
    $st = $GLOBALS['pdo']->query("SELECT kind FROM zs_web_notifications WHERE owner='$owner' ORDER BY kind");
    return $st->fetchAll(PDO::FETCH_COLUMN);
}
function clear(string $filter, string $until = ''): string
{
    $GLOBALS['post'] = ['op'=>'clear', 'f'=>$filter, 'until'=>$until];
    try {
        notifications_post(['owner'=>'aa']);
    } catch (Redirected $e) {
        return $e->getMessage();
    }
    return '';
}
$GLOBALS['pdo']->exec('CREATE TABLE zs_web_notifications (owner TEXT, kind TEXT, created INTEGER)');

// the filters offered: each deletes its own kind
inbox();
clear('fr');
check(kinds() === ['cmt_reply', 'fw_run', 'mod_hidden', 'req_done'], 'the friends filter: its notifications');
inbox();
clear('me');
check(kinds() === ['cmt_reply', 'fr_ask', 'fw_run'], 'About me: the rest');
// the page showed the friends filter; the friends are switched off before the click: still only theirs
inbox();
$GLOBALS['on']['friends'] = false;
$back = clear('fr');
check(kinds() === ['cmt_reply', 'fw_run', 'mod_hidden', 'req_done'], 'a filter switched off meanwhile deletes its own kind, not everything');
check(!str_contains($back, 'f=fr'), 'and the list it goes back to is not filtered by it');
// the follows and the comments off too: About me still keeps the kinds of the other filters
inbox();
$GLOBALS['on'] = ['talk'=>false, 'friends'=>false, 'follows'=>false];
clear('me');
check(kinds() === ['cmt_reply', 'fr_ask', 'fw_run'], 'About me with every filter switched off: still only the rest');
inbox();
clear('follows');
check(kinds() === ['cmt_reply', 'fr_ask', 'mod_hidden', 'req_done'], 'the follows switched off: their notifications only');
// an unknown filter: nothing; All: everything of this member, nothing of another
inbox();
$GLOBALS['flash'] = [];
clear('xyz');
check(count(kinds()) === 5 && $GLOBALS['flash'] === [['bad', 'failed']], 'an unknown filter deletes nothing');
clear('');
check(kinds() === [] && count(kinds('bb')) === 5, 'All: every notification of this member, none of another');

// the page was drawn at 1000; a removed comment and a counted reply came after it
inbox();
$GLOBALS['pdo']->exec("INSERT INTO zs_web_notifications(owner, kind, created) VALUES('aa', 'cmt_removed', 1001)");
$GLOBALS['pdo']->exec("UPDATE zs_web_notifications SET created=1002 WHERE kind='cmt_reply'");
clear('', '1000');
check(kinds() === ['cmt_removed', 'cmt_reply'], 'what came after the page was drawn stays');
foreach (['', '0', '-5', 'x', '99999999999999'] as $bad) {
    inbox();
    clear('', $bad);
    check(kinds() === [], 'without a time of the page: everything until now');
}
echo "Notifications clear OK\n";
