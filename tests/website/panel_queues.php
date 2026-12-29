<?php
// php tests/website/panel_queues.php: what waits for an admin (runs, reports, map packages) is counted on every server, so an
// admin who looks at one of them learns of the others (lib/menu.php panel_queues). An entry of the panel's menu leads to the
// chosen server while something waits there, else to one where it does. The number in the header is the sum: with the short
// menu together with the moderation, with the full one without the runs the moderation's own icon counts.
declare(strict_types=1);
require __DIR__ . '/whole_site.inc';

if (isset($argv[1])) {
    // one admin with one state of the queues: [server => how many] of each, and the number of ratings the moderation holds
    [$runs, $runReports, $mapReports, $packages, $held, $looksAt, $menu, $modRuns] = json_decode(base64_decode($argv[2]), true);
    // Climb and Both share one folder of packages
    $root = whole_site($argv[1], [1 => ['Climb', 'climb'], 2 => ['RSCS', 'rscs'], 3 => ['Both', 'mixed']], ['rotation_dirs' => [1 => 'one', 2 => 'two', 3 => 'one']],
        ['community.json' => ['mod_runs' => $modRuns], 'menu.json' => ['menu' => $menu]]);
    foreach ($packages as $d => $n) for ($i = 0; $i < $n; $i++) file_put_contents("$root/$d/reviews/" . bin2hex(random_bytes(16)) . '.json', '{"status":"pending"}');
    file_put_contents("$root/one/reviews/" . bin2hex(random_bytes(16)) . '.json', '{"status":"installed"}');
    require ZS_ROOT . '/pages/admin.php';
    foreach ($runs as $sid => $n) for ($i = 0; $i < $n; $i++) q("INSERT INTO zs_climb_runs (server_id, run_id, status) VALUES (?, ?, 'pending')", [$sid, $i + 1]);
    foreach (['zs_web_run_reports' => $runReports, 'zs_web_map_reports' => $mapReports] as $table => $of) {
        foreach ($of as $sid => $n) for ($i = 0; $i < $n; $i++) q("INSERT INTO $table VALUES (?, 'open')", [$sid]);
        q("INSERT INTO $table VALUES (1, 'closed')");
    }
    for ($i = 0; $i < $held; $i++) q("INSERT INTO zs_web_member_ratings (owner, server_id, kind, target, voter, score, state, name, map, updated, created) VALUES (?, 1, 'map', ?, 'v', 8, 'held', 'm', 'm', 1, 1)", ["o$i", "m$i"]);
    q("INSERT INTO zs_climb_runs (server_id, run_id, status) VALUES (1, 90, 'approved'), (2, 91, 'pending'), (9, 92, 'pending')");
    $_GET = ['s' => $looksAt, 'p' => 'admin', 'a' => 'gamesettings'];
    ob_start();
    admin_tabs('gamesettings');
    preg_match_all('~<a class="admin-side-link[^>]*href="([^"]*)">.*?<span class="admin-side-text">([^<]*)</span>(?:<span class="tab-count[^"]*" title="([^"]*)">(\d+)</span>)?</a>~', (string) ob_get_clean(), $m, PREG_SET_ORDER);
    $menuOf = [];
    foreach ($m as $e) if (isset($e[4]) || in_array($e[2], ['Waiting runs', 'Map submissions'], true)) $menuOf[$e[2]] = [$e[4] ?? '', html_entity_decode($e[3] ?? ''), substr(html_entity_decode($e[1]), strlen('/index.php?'))];
    [$n, $words, $link] = panel_badge();
    echo json_encode(['queues' => panel_queues(), 'menu' => $menuOf, 'badge' => [$n, $words, substr($link, strlen('/index.php?'))]]);
    exit;
}
$as = static fn(string $looksAt, string $menu, array $state, bool $modRuns = true): array
    => json_decode(whole_site_as(__FILE__, 'admin', base64_encode(json_encode([...$state, $looksAt, $menu, $modRuns]))), true);

$busy = [[1 => 2, 3 => 1], [1 => 1], [2 => 2], ['one' => 3, 'two' => 1], 4];
$r = $as('1', 'short', $busy);
same(['runs' => [1 => 2, 3 => 1], 'run_reports' => [1 => 1], 'map_reports' => [2 => 2], 'packages' => [1 => 3, 2 => 1], 'lost' => []], $r['queues'],
    'every server: not the runs of a server of fights or of one that is gone, and a folder two servers share once');
same(['Waiting runs' => ['3', 'Climb: 2 · Both: 1', 's=1&p=admin'], 'Reports' => ['3', 'Climb: 1 · RSCS: 2', 's=1&p=admin&a=reports'], 'Map submissions' => ['4', 'Climb: 3 · RSCS: 1', 's=1&p=admin&a=submissions'],
    'Moderation' => ['4', 'Waiting for the moderation: 4', 's=1&p=moderate']], $r['menu'], 'the menu on Climb');
same([14, 'Waiting: runs 3, reports 3, packages 4, moderation 4', 's=1&p=admin'], $r['badge'], 'the short menu has one number');

// a server without runs of its own shows that some wait elsewhere, and leads there
$r = $as('2', 'short', $busy);
same(['Waiting runs' => ['3', 'Climb: 2 · Both: 1', 's=1&p=admin'], 'Reports' => ['3', 'Climb: 1 · RSCS: 2', 's=2&p=admin&a=reports&kind=maps']],
    array_intersect_key($r['menu'], ['Waiting runs' => 0, 'Reports' => 0]), 'the menu on RSCS');
same('s=1&p=admin', $r['badge'][2], 'the icon leads to the runs');
$quiet = [[], [], [2 => 1], [], 0];
$r = $as('1', 'short', $quiet);
same(['Waiting runs' => ['', '', 's=1&p=admin'], 'Reports' => ['1', 'RSCS: 1', 's=2&p=admin&a=reports&kind=maps'], 'Map submissions' => ['', '', 's=1&p=admin&a=submissions']],
    $r['menu'], 'the only report waits on the other server');
same([1, 'Waiting: reports 1', 's=2&p=admin&a=reports&kind=maps'], $r['badge'], 'and the icon leads to it');
$r = $as('2', 'short', [[], [], [], [], 0]);
check(!isset($r['menu']['Waiting runs']), 'nothing waits: a server of fights has no such entry');
same([0, '', 's=2&p=admin'], $r['badge'], 'no number, and the way to the panel');
same([2, 'Waiting: moderation 2', 's=2&p=moderate&t=held'], $as('2', 'short', [[], [], [], [], 2])['badge'], 'only the moderation has something');

// the full menu: the moderation keeps its icon, so what it counts is not here
same([7, 'Waiting: reports 3, packages 4', 's=1&p=admin&a=reports'], $as('1', 'full', $busy)['badge'], 'the runs are those of the moderation');
same([10, 'Waiting: runs 3, reports 3, packages 4', 's=1&p=admin'], $as('1', 'full', $busy, false)['badge'], 'unless only the admin decides them');
echo "The queues of the panel OK\n";
