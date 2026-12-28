<?php
// php tests/website/notifications_dismiss.php: 7.12.1 (the owner's review of 7.12.0, point 3) and 7.12.2 (of 7.12.1).
// Every notification can go on its own (before, only "Delete all"). 7.12.2: the page of notifications shows only
// notifications; the member's requests are a page of their own, "My requests" (p=requests, pages/my-requests.php): every
// request his account sent or supports, the newest first, in every state, 20 a page, a filter of the state; an open one
// can be withdrawn, a decided one is history (7.12.1's "Remove" and "Remove the decided ones" are gone). The marks those
// buttons wrote (rows of kind req_hide) are never listed and go at the next clean-up; a decision is still a notification
// and leads to the new page. pages/notifications.php and pages/my-requests.php on SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/common.inc';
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
function notify_prefs_ready(): bool { return true; }
function sounds_on(): bool { return false; }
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
// as lib/util.php
function paging(int $total, int $page, int $per = 30): array
{
    $pages = max(1, (int) ceil($total / $per));
    $page = min(max(1, $page), $pages);
    return [($page - 1) * $per, $pages, $page, $per];
}
function community_atomic(callable $f) { return $f(); }
function sql(string $sql): string { return str_replace([' FOR UPDATE', 'UNHEX(?)'], ['', '?'], $sql); }
function q(string $sql, array $args = []): PDOStatement
{
    $st = $GLOBALS['pdo']->prepare(sql($sql));
    $st->execute($args);
    return $st;
}
function rows(string $sql, array $args = []): array { return q($sql, $args)->fetchAll(PDO::FETCH_ASSOC); }
function row(string $sql, array $args = []): ?array { $r = q($sql, $args)->fetch(PDO::FETCH_ASSOC); return $r === false ? null : $r; }
function val(string $sql, array $args = []) { $v = q($sql, $args)->fetchColumn(); return $v === false ? null : $v; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}
function act(array $post, array $get = [], string $page = 'notifications', string $owner = 'aa'): string
{
    $GLOBALS['post'] = $post;
    $GLOBALS['get'] = $get;
    $GLOBALS['flash'] = [];
    try {
        $page === 'requests' ? my_requests_post(['owner' => $owner]) : notifications_post(['owner' => $owner]);
    } catch (Redirected $e) {
        return $e->getMessage();
    }
    return '';
}
// "My requests" of a member: one page of a state
function mine(string $owner = 'aa', string $state = '', int $page = 1): string
{
    ob_start();
    my_requests_list($owner, $state, $page);
    return (string) ob_get_clean();
}
function maps_in(string $html): array
{
    preg_match_all('/map=(map\d+)"/', $html, $m);
    return $m[1];
}
function votes(): int { return (int) val('SELECT COUNT(*) FROM zs_web_request_votes'); }

$db = $GLOBALS['pdo'];
$db->exec('CREATE TABLE zs_web_notifications (id INTEGER PRIMARY KEY, owner TEXT, created INT, seen INT DEFAULT 0, kind TEXT, server_id INT DEFAULT 0, target TEXT DEFAULT "", detail TEXT DEFAULT "")');
$db->exec('CREATE TABLE zs_web_requests (id INTEGER PRIMARY KEY, server_id INT, kind TEXT, target TEXT, name TEXT, state TEXT, created INT, decided_at INT DEFAULT 0, reason TEXT DEFAULT "", result TEXT DEFAULT "")');
$db->exec('CREATE TABLE zs_web_request_votes (request_id INT, owner TEXT, created INT, PRIMARY KEY (request_id, owner))');
$now = time();
foreach ([['req_ok_rotation', 'aa', 0], ['up_done', 'aa', 0], ['req_no_unrotate', 'aa', 0], ['req_ok_coop', 'bb', 0], ['req_hide', 'aa', $now], ['req_hide', 'aa', $now]] as [$kind, $owner, $seen]) {
    q('INSERT INTO zs_web_notifications (owner, created, seen, kind, server_id, target, detail) VALUES (?, ?, ?, ?, 1, ?, ?)', [$owner, $now, $seen, $kind, 'ctf_X', $kind === 'req_hide' ? '3' : '']);
}
// his requests: open (1), approved and done (2), rejected (3, also supported by cc), approved and waiting for the game
// host (4), rejected 70 days ago (5), failed (7); another member's (6)
foreach ([[1, 'open', $now - 50000, 0, ''], [2, 'approved', $now - 90000, $now - 3600, 'removed'], [3, 'rejected', $now - 90000, $now - 7200, ''],
    [4, 'approved', $now - 90000, $now - 60, ''], [5, 'rejected', $now - 80 * 86400, $now - 70 * 86400, ''], [6, 'rejected', $now - 90000, $now - 600, ''],
    [7, 'failed', $now - 95000, $now - 90500, '']] as [$id, $state, $created, $decided, $result]) {
    q('INSERT INTO zs_web_requests (id, server_id, kind, target, name, state, created, decided_at, result) VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $id === 2 ? 'unrotate' : 'rotation', 'map' . $id, 'map' . $id, $state, $created, $decided, $result]);
    q('INSERT INTO zs_web_request_votes (request_id, owner, created) VALUES (?, ?, ?)', [$id, $id === 6 ? 'bb' : 'aa', $created]);
}
q('INSERT INTO zs_web_request_votes (request_id, owner, created) VALUES (3, ?, ?)', ['cc', $now - 80000]);

// ---- the notifications: one at a time, his only
$list = (function (): string {
    ob_start();
    notifications_list(rows("SELECT * FROM zs_web_notifications WHERE owner=? AND kind<>'req_hide' ORDER BY id DESC", ['aa']), 3, 1, 1);
    return (string) ob_get_clean();
})();
check(substr_count($list, 'name="op" value="delete"') === 3 && str_contains($list, 'name="id" value="2"'), 'every notification has its own delete');
act(['op' => 'delete', 'id' => '2']);
check(val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='up_done'") === 0 && $GLOBALS['flash'] === [['ok', 'nt_deleted']], 'the decision of a package: deleted');
act(['op' => 'delete', 'id' => '4']);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE id=4') === 1 && $GLOBALS['flash'] === [['bad', 'nt_gone']], 'another member\'s: refused, kept');
$back = act(['op' => 'delete', 'id' => '3'], ['f' => 'me', 'page' => '2']);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE id=3') === 0 && str_contains($back, 'page=2'), 'the request\'s refusal: deleted, back on the same page');

// ---- only notifications: no list of requests, no "Remove", a link to My requests
check(!function_exists('notifications_requests') && !function_exists('notifications_hide_requests') && !defined('NOTIFY_HIDE_KIND'), 'the page of notifications has no list of requests and no marks to write');
$links = notifications_links(true);
check(str_contains($links, 'href="?p=requests"') && str_contains($links, 'req_mine'), 'it links to My requests');
foreach (['reqhide', 'reqall'] as $op) {
    act(['op' => $op, 'rid' => '3']);
    check($GLOBALS['flash'] === [['bad', 'failed']], "the 7.12.1 form \"$op\" is refused");
}
// the marks of 7.12.1: never listed or counted; "Delete all" takes them with the rest; the clean-up removes them all
check((int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE owner=?' . NOTIFY_SKIP . notifications_where(''), ['aa']) === 1, 'the list counts the one notification left, not the two marks');
$lib = aft_source(__DIR__ . '/../../website/lib/requests.php');
check(str_contains($lib, "q(\"DELETE FROM zs_web_notifications WHERE kind='req_hide' LIMIT 5000\");"), 'requests_gc removes the marks at the first clean-up after the upgrade (no SQL to run)');
// the real notify_view, beside the stub the pages use here: where the notification of a decision leads
check(preg_match('/\nfunction notify_view\(.*?\n}\n/s', $lib, $m) === 1, 'notify_view is in lib/requests.php');
eval(str_replace('function notify_view(', 'function real_notify_view(', $m[0]));
$leads = [];
foreach (['rotation', 'coop', 'unrotate', 'tele', 'telefix'] as $kind) {
    foreach (['req_ok_', 'req_no_', 'req_failed_'] as $answer) {
        $view = real_notify_view(['kind' => $answer . $kind, 'server_id' => 1, 'target' => 'ctf_X', 'detail' => '']);
        // the flag is the view of a kind it does not know (teleports never fail: the editor publishes them)
        if ($view[0] !== 'flag') $leads[$view[2]][] = $answer . $kind;
    }
}
check($leads['?p=requests'] === ['req_ok_rotation', 'req_no_rotation', 'req_failed_rotation', 'req_ok_coop', 'req_no_coop', 'req_failed_coop',
    'req_ok_unrotate', 'req_no_unrotate', 'req_failed_unrotate', 'req_no_tele', 'req_no_telefix'], 'the decision of a request leads to My requests');
check($leads['?s=1&p=map&map=ctf_X'] === ['req_ok_tele', 'req_ok_telefix'], 'published teleports lead to their map');
act(['op' => 'clear', 'f' => '']);
check((int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE owner='aa'") === 0 && (int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE owner='bb'") === 1,
    'Delete all: every notification of his, the marks too; another member\'s stay');

// ---- My requests: every one of his, in every state, the newest first; Withdraw on the open one only
$html = mine();
check(maps_in($html) === ['map4', 'map2', 'map3', 'map1', 'map7', 'map5'], 'his requests, every state, the newest first (by the later of sending and decision): ' . implode(' ', maps_in($html)));
check(!str_contains($html, 'map6'), 'not another member\'s');
check(substr_count($html, 'value="withdraw"') === 1 && str_contains($html, 'name="rid" value="1"'), 'only the open one can be withdrawn');
check(!str_contains($html, 'reqhide') && !str_contains($html, 'reqall') && !str_contains($html, 'req_hide'), 'a decided one is history: no Remove, no Remove the decided ones');
check(str_contains($html, 'title="req_my_sent(date) · req_my_decided(date)"') && str_contains($html, 'title="req_my_sent(date)"'), 'when: sent, and decided for a decided one');
foreach (['?p=requests' => 'req_my_all <span class="dim">6</span>', '?p=requests&amp;state=open' => 'req_state_open <span class="dim">1</span>',
    '?p=requests&amp;state=approved' => 'req_state_approved <span class="dim">2</span>', '?p=requests&amp;state=rejected' => 'req_state_rejected <span class="dim">2</span>',
    '?p=requests&amp;state=failed' => 'req_state_failed <span class="dim">1</span>'] as $href => $chip) {
    check(str_contains($html, 'href="' . $href . '">' . $chip . '</a>'), "the filter $chip");
}
check(maps_in(mine('aa', 'rejected')) === ['map3', 'map5'] && str_contains(mine('aa', 'rejected'), 'aria-current="true" href="?p=requests&amp;state=rejected"'), 'the filter Rejected: his two rejected ones');
check(str_contains(mine('cc'), 'map3') && !str_contains(mine('cc'), 'value="withdraw"'), 'a supporter sees the request he supports');
check(str_contains(mine('zz'), 'req_mine_empty') && !str_contains(mine('zz'), 'class="chip'), 'none at all: how to make one, no filter');
check(str_contains(mine('cc', 'open'), 'req_my_none_state'), 'none in a state: said so');
// withdraw: his open one goes (no supporter left: the request with it); a decided one and another member's are refused
$before = votes();
$to = act(['op' => 'withdraw', 'rid' => '3'], ['state' => 'rejected'], 'requests');
check($GLOBALS['flash'] === [['bad', 'req_gone']] && votes() === $before && $to === '?p=requests&state=rejected', 'a decided one cannot be withdrawn; back to the same filter');
act(['op' => 'withdraw', 'rid' => '6'], [], 'requests');
check($GLOBALS['flash'] === [['bad', 'req_gone']] && votes() === $before, 'another member\'s: refused');
act(['op' => 'hide', 'rid' => '2'], [], 'requests');
check($GLOBALS['flash'] === [['bad', 'failed']], 'no other action');
$to = act(['op' => 'withdraw', 'rid' => '1'], ['page' => '2'], 'requests');
check($GLOBALS['flash'] === [['ok', 'req_withdrawn(map1)']] && (int) val('SELECT COUNT(*) FROM zs_web_requests WHERE id=1') === 0 && votes() === $before - 1
    && $to === '?p=requests&page=2', 'his open one withdrawn (nobody else supported it: gone), back on the same page');
// a page of 7.12.1 still open: Withdraw posted to the notifications goes on to My requests
q("INSERT INTO zs_web_requests (id, server_id, kind, target, name, state, created) VALUES (8, 1, 'coop', 'map8', 'map8', 'open', ?)", [$now]);
q("INSERT INTO zs_web_request_votes (request_id, owner, created) VALUES (8, 'aa', ?), (8, 'cc', ?)", [$now, $now]);
$to = act(['op' => 'withdraw', 'rid' => '8']);
check($to === '?p=requests' && $GLOBALS['flash'] === [['ok', 'req_withdrawn(map8)']] && (int) val('SELECT COUNT(*) FROM zs_web_requests WHERE id=8') === 1,
    'Withdraw from an old page of notifications: done, the request stays for its other supporter, on to My requests');

// 20 a page, the newest first
for ($i = 100; $i < 125; $i++) {
    q("INSERT INTO zs_web_requests (id, server_id, kind, target, name, state, created, decided_at) VALUES (?, 1, 'rotation', ?, ?, 'approved', ?, ?)",
        [$i, 'map' . $i, 'map' . $i, $now - 900000 + $i, $now - 800000 + $i]);
    q("INSERT INTO zs_web_request_votes (request_id, owner, created) VALUES (?, 'dd', ?)", [$i, $now - 900000 + $i]);
}
$one = maps_in(mine('dd'));
$two = maps_in(mine('dd', '', 2));
check(count($one) === 20 && $one[0] === 'map124' && $one[19] === 'map105' && $two === ['map104', 'map103', 'map102', 'map101', 'map100'], '25 requests: 20 on the first page, newest first, 5 on the second');
check(MY_REQUESTS_PER_PAGE === 20 && MY_REQUESTS_STATES === ['open', 'approved', 'rejected', 'failed'], 'the page and the states');
// the menus: the account's frame and the menu of the site lead to the page; index.php knows it
$account = (string) file_get_contents(__DIR__ . '/../../website/pages/account.php');
$layout = (string) file_get_contents(__DIR__ . '/../../website/lib/layout.php');
$index = (string) file_get_contents(__DIR__ . '/../../website/index.php');
check(str_contains($account, "h(url(['p'=>'requests']))") && str_contains($account, "requests_mine_any((string) \$viewer['owner'])"), 'the account\'s menu has My requests beside Notifications');
check(str_contains($layout, "[t('req_mine'), url(['p'=>'requests'])]") && str_contains($index, "'requests' => 'my-requests.php'") && str_contains($index, "'notifications','requests',"),
    'the site\'s menu without notifications, the route, the view of all servers');
echo "Notifications dismiss OK\n";
