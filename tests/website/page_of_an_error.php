<?php
// php tests/website/page_of_an_error.php: a page that dies ends in a page that says so, whoever looks at it (lib/layout.php
// page_failed). When the database went away while the page was made, the header of a signed-in person cannot be drawn: the
// answer is then the page of a guest, and the sign-in stays in the session's file.
declare(strict_types=1);
require __DIR__ . '/whole_site.inc';

// a database that went away in the middle of a page
final class GoneDatabase extends PDO
{
    public function prepare(string $query, array $options = []): never { throw new PDOException('server has gone away'); }
}

if (isset($argv[1])) {
    [, $who, $state] = $argv;
    $dir = whole_site($who, [1 => ['Climb', 'climb']]);
    // something waits for each of them: the header counts it
    q("INSERT INTO zs_climb_runs (server_id, run_id, status) VALUES (1, 1, 'pending')");
    if ($who === 'player') q("INSERT INTO zs_web_notifications (owner, created, kind) VALUES (UNHEX(?), 1, 'x')", [community_owner('steam:' . SITE_STEAM)]);
    $_GET = ['s' => '1', 'p' => 'maps'];
    // what the page asked before it died: who looks, and which tables there are
    foreach (['community_viewer', 'is_admin', 'notifications_ready', 'talk_ready', 'lists_on'] as $asked) $asked();
    if ($state === 'gone') $GLOBALS['sqlite'] = new GoneDatabase('sqlite::memory:');
    $session = "$dir/sess_" . session_id();
    page_failed();
    $html = (string) ob_get_contents();
    ob_clean();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    preg_match('~<p>(.*?)</p>~', $html, $says);
    $says = html_entity_decode($says[1] ?? '');
    echo json_encode([http_response_code(), array_search($says, ['failed' => t('failed'), 'db_down' => t('db_down')], true), str_contains($html, 'class="nav-count"'),
        $who === 'guest' ? !is_file($session) : str_contains((string) file_get_contents($session), $who . '|'),
        substr_count($html, '<!doctype html>') === 1 && str_ends_with($html, '</html>')]);
    exit;
}
foreach ([
    // [the code, what the page says, does the header count what waits, is the session as it was, is it one whole page]
    'guest here' => [500, 'failed', false, true, true], 'guest gone' => [500, 'failed', false, true, true],
    'player here' => [500, 'failed', true, true, true], 'player gone' => [503, 'db_down', false, true, true],
    'admin here' => [500, 'failed', true, true, true], 'admin gone' => [503, 'db_down', false, true, true],
] as $case => $want) {
    [$who, $state] = explode(' ', $case);
    same($want, json_decode(whole_site_as(__FILE__, $who, $state)), "$who, the database $state");
}
echo "The page of an error OK\n";
