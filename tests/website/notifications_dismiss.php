<?php
// php tests/website/notifications_dismiss.php: 7.12.1 (the owner's review of 7.12.0, point 3). Every notification can go
// on its own (before, only "Delete all"), and a decided request (approved, rejected, failed: of the rotation, an
// unrotation, a coop map) can leave "Your requests", one or all of them, while the open ones stay. The member's vote and
// its count stay (the website may only add and delete votes): a hidden request is a row of zs_web_notifications of its
// own kind that is never shown, counted or deleted as a notification. pages/notifications.php on SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/../../website/pages/notifications.php';

final class CommunityRefusal extends RuntimeException
{
    public function __construct(public int $status, string $message, public int $retry = 0) { parent::__construct($message); }
}
final class Redirected extends RuntimeException {}
$GLOBALS['post'] = [];
$GLOBALS['get'] = [];
$GLOBALS['flash'] = [];
$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$GLOBALS['pdo']->sqliteCreateFunction('LEFT', static fn(?string $s, int $n): ?string => $s === null ? null : substr($s, 0, $n), 2);
$GLOBALS['pdo']->sqliteCreateFunction('GREATEST', static fn($a, $b) => max($a, $b), 2);
function talk_ready(): bool { return false; }
function people_friends_on(): bool { return false; }
function follows_on(): bool { return false; }
function notifications_ready(): bool { return true; }
function requests_ready(): bool { return true; }
function has_table(string $t): bool { return true; }
function csrf_ok(): bool { return true; }
function csrf_field(): string { return ''; }
function post_str(string $k, int $max = 100): string { return substr((string) ($GLOBALS['post'][$k] ?? ''), 0, $max); }
function get_str(string $k, int $max = 100): string { return substr((string) ($GLOBALS['get'][$k] ?? ''), 0, $max); }
function get_int(string $k, int $d = 0): int { return (int) ($GLOBALS['get'][$k] ?? $d); }
function t(string $k, ...$a): string { return $a ? $k . '(' . implode('|', $a) . ')' : $k; }
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }
function site_icon(string $k): string { return ''; }
function flash(string $tone, string $text): void { $GLOBALS['flash'][] = [$tone, $text]; }
function url(array $p = []): string { return '?' . http_build_query($p); }
function redirect(string $to): void { throw new Redirected($to); }
function registered_servers(): array { return [1 => ['name' => 'Climb']]; }
function fmt_num($n): string { return (string) $n; }
function request_kind_badge(string $k): string { return '<b>' . $k . '</b>'; }
function community_date(int $t): string { return 'date'; }
function notify_view(array $n): array { return ['check', 'text of ' . $n['kind'], '']; }
function notify_tone(string $kind): string { return 'info'; }
function pager(int $page, int $pages, array $params): string { return ''; }
function community_atomic(callable $f) { return $f(); }
function sql(string $sql): string { return str_replace('UNHEX(?)', '?', $sql); }
function q(string $sql, array $args = []): PDOStatement
{
    $st = $GLOBALS['pdo']->prepare(sql($sql));
    $st->execute($args);
    return $st;
}
function rows(string $sql, array $args = []): array { return q($sql, $args)->fetchAll(PDO::FETCH_ASSOC); }
function val(string $sql, array $args = []) { $v = q($sql, $args)->fetchColumn(); return $v === false ? null : $v; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}
function act(array $post, array $get = []): string
{
    $GLOBALS['post'] = $post;
    $GLOBALS['get'] = $get;
    $GLOBALS['flash'] = [];
    try {
        notifications_post(['owner' => 'aa']);
    } catch (Redirected $e) {
        return $e->getMessage();
    }
    return '';
}
function shown(string $owner = 'aa'): string
{
    ob_start();
    notifications_requests($owner);
    return (string) ob_get_clean();
}
function votes(): int { return (int) val('SELECT COUNT(*) FROM zs_web_request_votes'); }

$db = $GLOBALS['pdo'];
$db->exec('CREATE TABLE zs_web_notifications (id INTEGER PRIMARY KEY, owner TEXT, created INT, seen INT DEFAULT 0, kind TEXT, server_id INT DEFAULT 0, target TEXT DEFAULT "", detail TEXT DEFAULT "")');
$db->exec('CREATE TABLE zs_web_requests (id INTEGER PRIMARY KEY, server_id INT, kind TEXT, target TEXT, name TEXT, state TEXT, created INT, decided_at INT DEFAULT 0, reason TEXT DEFAULT "", result TEXT DEFAULT "")');
$db->exec('CREATE TABLE zs_web_request_votes (request_id INT, owner TEXT, created INT, PRIMARY KEY (request_id, owner))');
$now = time();
foreach ([['req_ok_rotation', 'aa'], ['up_done', 'aa'], ['req_no_unrotate', 'aa'], ['req_ok_coop', 'bb']] as [$kind, $owner]) {
    q('INSERT INTO zs_web_notifications (owner, created, seen, kind, server_id, target) VALUES (?, ?, 0, ?, 1, ?)', [$owner, $now, $kind, 'ctf_X']);
}
// his requests: open, approved and done, rejected, approved and waiting for the game host, rejected 70 days ago; another one's
foreach ([[1, 'open', 0, ''], [2, 'approved', $now - 3600, 'removed'], [3, 'rejected', $now - 7200, ''], [4, 'approved', $now - 60, ''], [5, 'rejected', $now - 70 * 86400, ''],
    [6, 'rejected', $now - 600, '']] as [$id, $state, $decided, $result]) {
    q('INSERT INTO zs_web_requests (id, server_id, kind, target, name, state, created, decided_at, result) VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $id === 2 ? 'unrotate' : 'rotation', 'map' . $id, 'map' . $id, $state, $now - 90000, $decided, $result]);
    q('INSERT INTO zs_web_request_votes (request_id, owner, created) VALUES (?, ?, ?)', [$id, $id === 6 ? 'bb' : 'aa', $now - 90000]);
}
q('INSERT INTO zs_web_request_votes (request_id, owner, created) VALUES (3, ?, ?)', ['cc', $now - 80000]);

// one notification, of any kind, his only
$list = (function (): string {
    ob_start();
    notifications_list(rows('SELECT * FROM zs_web_notifications WHERE owner=? ORDER BY id DESC', ['aa']), 3, 1, 1);
    return (string) ob_get_clean();
})();
check(substr_count($list, 'name="op" value="delete"') === 3 && str_contains($list, 'name="id" value="2"'), 'every notification has its own delete');
act(['op' => 'delete', 'id' => '2']);
check(val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='up_done'") === 0 && $GLOBALS['flash'] === [['ok', 'nt_deleted']], 'the decision of a package: deleted');
act(['op' => 'delete', 'id' => '4']);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE id=4') === 1 && $GLOBALS['flash'] === [['bad', 'nt_gone']], 'another member\'s: refused, kept');
$back = act(['op' => 'delete', 'id' => '3'], ['f' => 'me', 'page' => '2']);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE id=3') === 0 && str_contains($back, 'page=2'), 'the request\'s refusal: deleted, back on the same page');

// Your requests: the open one with "Withdraw", the decided ones with "Remove", the old and the other's not at all
$html = shown();
check(str_contains($html, 'map1') && str_contains($html, 'map2') && str_contains($html, 'map3') && str_contains($html, 'map4'), 'his open and decided requests are listed');
check(!str_contains($html, 'map5') && !str_contains($html, 'map6'), 'not one decided 70 days ago, not another member\'s');
check(substr_count($html, 'value="reqhide"') === 3 && substr_count($html, 'value="withdraw"') === 1, 'each decided one can be removed, the open one withdrawn');
check(str_contains($html, 'value="reqall"'), 'and all decided ones at once');
$before = votes();
act(['op' => 'reqhide', 'rid' => '3']);
check(!str_contains(shown(), 'map3') && $GLOBALS['flash'] === [['ok', 'req_hidden']], 'a rejected request leaves his list');
check(votes() === $before && (int) val('SELECT COUNT(*) FROM zs_web_request_votes WHERE request_id=3') === 2, 'its votes stay (his and the other supporter\'s)');
check(str_contains(shown('cc'), 'map3'), 'the other supporter still sees it');
act(['op' => 'reqhide', 'rid' => '1']);
check(str_contains(shown(), 'map1') && $GLOBALS['flash'] === [['bad', 'req_gone']], 'an open request cannot be removed (it is withdrawn)');
act(['op' => 'reqhide', 'rid' => '6']);
check($GLOBALS['flash'] === [['bad', 'req_gone']], 'another member\'s request: refused');
act(['op' => 'reqall']);
$html = shown();
check(!str_contains($html, 'map2') && !str_contains($html, 'map4') && str_contains($html, 'map1'), 'all decided ones removed (an approval waiting for the game host too), the open one stays');
check($GLOBALS['flash'] === [['ok', 'req_hidden_all(2)']] && !str_contains($html, 'value="reqall"'), 'two removed; nothing left to remove');
check(votes() === $before, 'still every vote');

// the marks are no notifications: "Delete all" keeps them (the requests stay off the list), the list and the badge skip them
$marks = (int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='req_hide' AND seen>0 AND owner='aa'");
check($marks === 3, 'three marks, seen at once (the badge counts unseen ones)');
check((int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE owner=?' . NOTIFY_SKIP . notifications_where(''), ['aa']) === 1, 'the list counts only the notification left');
act(['op' => 'delete', 'id' => (string) val("SELECT id FROM zs_web_notifications WHERE kind='req_hide' LIMIT 1")]);
check($GLOBALS['flash'] === [['bad', 'nt_gone']], 'a mark cannot be deleted as a notification');
act(['op' => 'clear', 'f' => '']);
check((int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE owner='aa' AND kind<>'req_hide'") === 0
    && (int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE owner='aa' AND kind='req_hide'") === 3, 'Delete all: every notification, no mark');
check(!str_contains(shown(), 'map2') && !str_contains(shown(), 'map3') && str_contains(shown(), 'map1'), 'and the removed requests stay off the list');
echo "Notifications dismiss OK\n";
