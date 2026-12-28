<?php
// php tests/website/uploads_refused.php: the map packages of a member (lib/uploads.php). The public profile shows no
// refused map; the member's own list shows them until the member takes them off it, one package or all at once. A
// package that got in partly loses only its refused maps. SQLite in memory, reviews in a temporary folder.
declare(strict_types=1);
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');

// a PHP without SQLite ends here: only then the folders, which the end of the test takes away
$GLOBALS['db'] = new PDO('sqlite::memory:');
$GLOBALS['dir'] = sys_get_temp_dir() . '/zs-uploads-' . bin2hex(random_bytes(6));
mkdir($GLOBALS['dir'] . '/reviews', 0777, true);
mkdir($GLOBALS['dir'] . '/jobs', 0777, true);
$GLOBALS['db']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['db']->sqliteCreateFunction('UNHEX', static fn($v) => hex2bin((string) $v), 1);
$GLOBALS['hidden_column'] = true;
$GLOBALS['db']->exec('CREATE TABLE zs_web_uploads (id TEXT PRIMARY KEY, server_id INT, owner BLOB, created INT, told INT DEFAULT 0, hidden INT DEFAULT 0)');

function q(string $sql, array $args = []): PDOStatement { $s = $GLOBALS['db']->prepare($sql); $s->execute($args); return $s; }
function rows(string $sql, array $args = []): array { return q($sql, $args)->fetchAll(PDO::FETCH_ASSOC); }
function val(string $sql, array $args = []): mixed { return q($sql, $args)->fetchColumn(); }
function community_ready(): bool { return true; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return $GLOBALS['hidden_column']; }
function rotation_dir(int $sid): ?string { return $sid === 1 ? $GLOBALS['dir'] : null; }
function read_json_file(string $file, array $default = [], int $depth = 8): array
{
    $v = is_file($file) ? json_decode((string) file_get_contents($file), true, $depth) : null;
    return is_array($v) ? $v : $default;
}
function registered_servers(): array { return [1 => ['name' => 'Climb'], 2 => ['name' => 'RSCS']]; }
function url(array $q): string { return '/?' . http_build_query($q); }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES); }
function t(string $key, ...$args): string { return $key . ($args ? ':' . implode(',', $args) : ''); }
function fmt_num($n): string { return (string) $n; }
function site_icon(string $k): string { return '<i ' . $k . '>'; }
function csrf_field(): string { return '<csrf>'; }
function stat_tiles(array $t): string { return json_encode($t); }
require ZS_ROOT . '/lib/uploads.php';

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
function package(string $c, string $owner, int $created, ?array $review, ?array $job = null): string
{
    $id = str_repeat($c, 32);
    q('INSERT INTO zs_web_uploads (id, server_id, owner, created) VALUES (?, 1, UNHEX(?), ?)', [$id, $owner, $created]);
    if ($review !== null) file_put_contents($GLOBALS['dir'] . '/reviews/' . $id . '.json', json_encode($review));
    if ($job !== null) file_put_contents($GLOBALS['dir'] . '/jobs/' . $id . '.json', json_encode($job));
    return $id;
}
function names(array $packages): array
{
    $out = [];
    foreach ($packages as [, $id, , $maps]) foreach ($maps as [$name, $state]) $out[] = $id[0] . ':' . $name . ':' . $state;
    return $out;
}

try {
    $me = str_repeat('ab', 32);
    $other = str_repeat('cd', 32);
    $two = [['name' => 'climb_a'], ['name' => 'climb_b']];
    $in = package('1', $me, 100, ['status' => 'approved', 'maps' => $two, 'decisions' => ['climb_a' => 'rotation', 'climb_b' => 'skip']]);
    $no = package('2', $me, 200, ['status' => 'rejected', 'maps' => $two]);
    $bad = package('3', $me, 300, ['status' => 'invalid', 'maps' => []]);
    $gone = package('4', $me, 400, null, ['status' => 'ok', 'outcome' => 'invalid_removed']);
    $wait = package('5', $me, 500, ['status' => 'pending', 'maps' => [['name' => 'climb_c']]]);
    $check = package('6', $me, 600, null);
    $theirs = package('7', $other, 700, ['status' => 'rejected', 'maps' => $two]);

    [$own, $n] = uploads_of($me);
    check(names($own) === ['6::waiting', '5:climb_c:pending', '4::rejected', '3::rejected', '2:climb_a:rejected', '2:climb_b:rejected',
        '1:climb_a:rotation', '1:climb_b:rejected'], 'the own list has every package, the newest first');
    check($n['rejected'] === 5 && $n['rotation'] === 1 && $n['pending'] === 1 && $n['waiting'] === 1, 'its numbers');
    [$public, $n] = uploads_of($me, 0, 30, true);
    check(names($public) === ['6::waiting', '5:climb_c:pending', '1:climb_a:rotation'], 'the public profile has no refused map and no refused package');
    check($n['rejected'] === 0 && $n['failed'] === 0 && array_sum($n) === 3, 'nor their numbers');
    check(names(uploads_of($me, 0, 1, true)[0]) === ['6::waiting'] && names(uploads_of($other, 0, 1, true)[0]) === [], 'a short public list; a member with refused packages only has none');

    check(uploads_count($me) === 6, 'the number beside the tab');
    check(uploads_hide($me, $wait) === 0 && uploads_hide($me, $check) === 0, 'a waiting and an unchecked package stay');
    check(uploads_hide($me, $theirs) === 0 && uploads_hide($me, "x' OR 1") === 0 && uploads_hide($me, '') === 0, 'nobody else\'s package, no odd number');
    check(uploads_hide($me, $no) === 2 && uploads_hide($me, $no) === 0 && uploads_count($me) === 5, 'a refused package goes once, with both its maps');
    $html = uploads_table(uploads_of($me)[0], true, '/?p=account');
    check(substr_count($html, 'value="uploadhide"') === 3 && str_contains($html, 'value="' . $bad . '"') && str_contains($html, 'value="' . $gone . '"'), 'a button for each package with refused maps, no other');
    check(preg_match('~climb_b</td>.*?row-actions"><form.*?value="' . $in . '" title="up_hide_tip_part:1"~', $html) === 1, 'of a package that got in partly: beside its refused map');
    check(substr_count($html, '<td class="row-actions">') === substr_count($html, '<td class="cell-main">'), 'the same number of cells in every line');
    check(!str_contains(uploads_table($public, true), 'row-actions'), 'no buttons on the public list');
    check(uploads_hide($me, 'all') === 3 && names(uploads_of($me)[0]) === ['6::waiting', '5:climb_c:pending', '1:climb_a:rotation'], 'all refused ones at once, the accepted map stays');
    check(uploads_count($me) === 3 && names(uploads_of($me, 0, 30, true)[0]) === ['6::waiting', '5:climb_c:pending', '1:climb_a:rotation'], 'the accepted map stays on the public profile and in the number');
    check(uploads_hide($me, $in) === 0 && uploads_hide($me, 'all') === 0, 'nothing goes twice');
    check(names(uploads_of($other)[0]) === ['7:climb_a:rejected', '7:climb_b:rejected'], 'the other member\'s list is untouched');
    check(!str_contains(uploads_table(uploads_of($me)[0], true, '/?p=account'), 'row-actions'), 'nothing left to remove: no column');
    echo "Refused uploads OK\n";
} finally {
    foreach (['reviews', 'jobs'] as $d) {
        foreach ((array) glob($GLOBALS['dir'] . '/' . $d . '/*') as $f) unlink($f);
        rmdir($GLOBALS['dir'] . '/' . $d);
    }
    rmdir($GLOBALS['dir']);
}
