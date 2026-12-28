<?php
// php tests/website/maps_last_record.php: 7.12.1 (the owner's review of 7.12.0, point 2) and 7.12.2. The list of climb
// maps has the date and time of each map's last record - the date of the best time of the holder of its PURE or SAVE
// record - and is ordered by it by default, the newest first, maps without a record last; every other order (the sort=
// words of older links and each sortable heading, both ways) still runs. 7.12.2: which record is the admins' choice in
// Admin -> Settings -> Times (times.json): PURE, else SAVE (the default); PURE only; SAVE only; SAVE, else PURE; the
// newer of the two (7.12.1); the better (lower) time of the two, PURE on equal times - the only mode that compares the
// times. The cell names the record (PURE or SAVE). The queries of
// pages/public.php (maps_climb_orders, climb_record_at_sql, lib/util.php table_order_sql) on SQLite in memory; the
// setting of lib/site_settings.php in a folder of its own; the card and the form of pages/settings.php.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/pages/public.php';
require __DIR__ . '/../../website/pages/settings.php';

$GLOBALS['zsDataDir'] = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zs-last-record-' . getmypid();
if (!is_dir($GLOBALS['zsDataDir']) && !mkdir($GLOBALS['zsDataDir'])) throw new RuntimeException('cannot make ' . $GLOBALS['zsDataDir']);
$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function cfg(string $k, $d = null) { return $k === 'data_dir' ? $GLOBALS['zsDataDir'] : $d; }
function t(string $k, ...$a): string { return $k; }
// as lib/bootstrap.php
function read_json_file(string $path, array $default = [], int $depth = 64): array
{
    if (!is_file($path)) return $default;
    try {
        $value = json_decode((string) file_get_contents($path), true, $depth, JSON_THROW_ON_ERROR);
        if (is_array($value)) return $value;
    } catch (Throwable $e) {
    }
    return $default;
}
require __DIR__ . '/../../website/lib/site_settings.php';
if (!function_exists('all_servers_view')) {
    function all_servers_view(): bool { return false; }
}
function site_icon(string $k): string { return ''; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="x">'; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}
// the maps of server 1 in an order: "map@date@kind" ("-" without a record)
function names(string $by, string $mode, int $server = 1): array
{
    $sql = 'SELECT cm.*, ' . climb_record_at_sql('cm', $mode) . ' AS record_at, ' . climb_record_at_sql('cm', $mode, 'kind') . ' AS record_kind'
        . ', ' . climb_last_finish_sql('cm') . ' AS last_finish FROM zs_climb_maps cm WHERE server_id = ? ORDER BY ' . $by;
    $st = $GLOBALS['pdo']->prepare($sql);
    $st->execute([$server]);
    return array_map(static fn(array $r): string => $r['map_name'] . '@' . ($r['record_at'] ?? '-') . '@' . ($r['record_kind'] ?? '-'), $st->fetchAll(PDO::FETCH_ASSOC));
}

$db = $GLOBALS['pdo'];
$db->exec('CREATE TABLE zs_climb_maps (server_id INT, map_name TEXT, kind TEXT, tier INT, tier_used INT, pure_wr_ticks INT, pure_wr_id INT, save_wr_ticks INT, save_wr_id INT,
    pure_finishers INT, save_finishers INT, runs INT, finishes INT, resets INT, seconds INT, first_date TEXT)');
$db->exec('CREATE TABLE zs_climb_times (server_id INT, account_id INT, map_name TEXT, climb_mode TEXT, best_ticks INT, best_date TEXT, PRIMARY KEY (server_id, account_id, map_name, climb_mode))');
$db->exec('CREATE TABLE zs_climb_runs (server_id INT, map_name TEXT, status TEXT, run_date TEXT)');
// [server, map, PURE record (ticks, holder), SAVE record (ticks, holder), runs]; ctf_Both: PURE better and older;
// ctf_Faster: the SAVE record is better (faster) and newer than the PURE one; ctf_PureNewer: the PURE record better and
// newer; ctf_Tie (server 3): both the same second; ctf_Equal (server 4): the same time, SAVE newer
$maps = [[1, 'ctf_Old', 900, 1, 0, 0, 5], [1, 'ctf_New', 800, 2, 0, 0, 9], [1, 'ctf_SaveOnly', 0, 0, 700, 3, 2], [1, 'ctf_None', 0, 0, 0, 0, 7],
    [1, 'ctf_Both', 600, 1, 650, 4, 3], [1, 'ctf_Faster', 900, 5, 400, 6, 4], [1, 'ctf_PureNewer', 500, 7, 600, 8, 6], [3, 'ctf_Tie', 500, 1, 400, 2, 1],
    [4, 'ctf_Equal', 700, 1, 700, 2, 1]];
foreach ($maps as [$server, $name, $pt, $pid, $st, $sidAcc, $runs]) {
    $db->prepare("INSERT INTO zs_climb_maps VALUES (?, ?, 'normal', 0, 1, ?, ?, ?, ?, 1, 0, ?, 1, 0, 60, '2026-01-01 10:00:00')")->execute([$server, $name, $pt, $pid, $st, $sidAcc, $runs]);
}
// the best times: the holders' own dates are the records' dates; a faster time of another account that is not the record
// (pending, not approved) and the holder's time in the other mode do not count
foreach ([[1, 1, 'ctf_Old', 'pure', 900, '2026-03-01 12:00:00'], [1, 2, 'ctf_New', 'pure', 800, '2026-12-14 18:45:00'], [1, 9, 'ctf_New', 'pure', 500, '2026-12-15 09:00:00'],
    [1, 3, 'ctf_SaveOnly', 'save', 700, '2026-06-10 08:30:00'], [1, 3, 'ctf_SaveOnly', 'pure', 0, '2026-12-01 00:00:00'],
    [1, 1, 'ctf_Both', 'pure', 600, '2026-05-05 05:05:00'], [1, 4, 'ctf_Both', 'save', 650, '2026-11-11 11:11:00'], [1, 5, 'ctf_None', 'pure', 0, null],
    [1, 5, 'ctf_Faster', 'pure', 900, '2026-01-10 10:00:00'], [1, 6, 'ctf_Faster', 'save', 400, '2026-12-10 10:00:00'],
    [1, 7, 'ctf_PureNewer', 'pure', 500, '2026-12-12 12:00:00'], [1, 8, 'ctf_PureNewer', 'save', 600, '2026-02-02 02:02:00'],
    [3, 1, 'ctf_Tie', 'pure', 500, '2026-04-04 04:04:04'], [3, 2, 'ctf_Tie', 'save', 400, '2026-04-04 04:04:04'],
    [4, 1, 'ctf_Equal', 'pure', 700, '2026-07-07 07:07:07'], [4, 2, 'ctf_Equal', 'save', 700, '2026-08-08 08:08:08']] as [$server, $acc, $name, $mode, $ticks, $date]) {
    $db->prepare('INSERT INTO zs_climb_times VALUES (?, ?, ?, ?, ?, ?)')->execute([$server, $acc, $name, $mode, $ticks, $date]);
}
// another server's map of the same name with a newer date: not this one's record
$db->exec("INSERT INTO zs_climb_times VALUES (2, 2, 'ctf_Old', 'pure', 100, '2026-12-15 10:00:00')");

[$sorts, $columns] = maps_climb_orders();
check(array_key_first($sorts) === 'record' && isset($columns['record']), 'the last record is an order and a sortable column');
$default = static fn(string $mode): array => names(table_order_sql([], $columns, $sorts['record'] . ', map_name'), $mode);
// each mode by default: the newest first, a map without that record last
$want = [
    'pure' => ['ctf_New@2026-12-14 18:45:00@pure', 'ctf_PureNewer@2026-12-12 12:00:00@pure', 'ctf_SaveOnly@2026-06-10 08:30:00@save', 'ctf_Both@2026-05-05 05:05:00@pure',
        'ctf_Old@2026-03-01 12:00:00@pure', 'ctf_Faster@2026-01-10 10:00:00@pure', 'ctf_None@-@-'],
    'pure_only' => ['ctf_New@2026-12-14 18:45:00@pure', 'ctf_PureNewer@2026-12-12 12:00:00@pure', 'ctf_Both@2026-05-05 05:05:00@pure', 'ctf_Old@2026-03-01 12:00:00@pure',
        'ctf_Faster@2026-01-10 10:00:00@pure', 'ctf_None@-@-', 'ctf_SaveOnly@-@-'],
    'save_only' => ['ctf_Faster@2026-12-10 10:00:00@save', 'ctf_Both@2026-11-11 11:11:00@save', 'ctf_SaveOnly@2026-06-10 08:30:00@save', 'ctf_PureNewer@2026-02-02 02:02:00@save',
        'ctf_New@-@-', 'ctf_None@-@-', 'ctf_Old@-@-'],
    'save' => ['ctf_New@2026-12-14 18:45:00@pure', 'ctf_Faster@2026-12-10 10:00:00@save', 'ctf_Both@2026-11-11 11:11:00@save', 'ctf_SaveOnly@2026-06-10 08:30:00@save',
        'ctf_Old@2026-03-01 12:00:00@pure', 'ctf_PureNewer@2026-02-02 02:02:00@save', 'ctf_None@-@-'],
    'newer' => ['ctf_New@2026-12-14 18:45:00@pure', 'ctf_PureNewer@2026-12-12 12:00:00@pure', 'ctf_Faster@2026-12-10 10:00:00@save', 'ctf_Both@2026-11-11 11:11:00@save',
        'ctf_SaveOnly@2026-06-10 08:30:00@save', 'ctf_Old@2026-03-01 12:00:00@pure', 'ctf_None@-@-'],
    'better' => ['ctf_New@2026-12-14 18:45:00@pure', 'ctf_PureNewer@2026-12-12 12:00:00@pure', 'ctf_Faster@2026-12-10 10:00:00@save', 'ctf_SaveOnly@2026-06-10 08:30:00@save',
        'ctf_Both@2026-05-05 05:05:00@pure', 'ctf_Old@2026-03-01 12:00:00@pure', 'ctf_None@-@-'],
];
foreach ($want as $mode => $list) {
    $got = $default($mode);
    check($got === $list, "mode $mode by default: " . implode(', ', $got));
}
check(array_keys($want) === LAST_RECORD_MODES, 'the six modes, in the order of the card');
check($default('pure')[5] === 'ctf_Faster@2026-01-10 10:00:00@pure', 'PURE first takes the PURE record although the SAVE one is faster and newer (only "better" compares the times)');
// the better time: PURE better (older or newer), SAVE better, equal times, one record only, none
$better = array_combine(array_map(static fn(string $n): string => explode('@', $n)[0], $want['better']), $want['better']);
check($better['ctf_Both'] === 'ctf_Both@2026-05-05 05:05:00@pure' && $better['ctf_PureNewer'] === 'ctf_PureNewer@2026-12-12 12:00:00@pure', 'better time: PURE better (600 < 650 ticks, 500 < 600) - its date, older or newer');
check($better['ctf_Faster'] === 'ctf_Faster@2026-12-10 10:00:00@save', 'better time: SAVE better (400 < 900 ticks) - its date');
check(names('map_name', 'better', 4) === ['ctf_Equal@2026-07-07 07:07:07@pure'] && names('map_name', 'newer', 4) === ['ctf_Equal@2026-08-08 08:08:08@save'],
    'better time: equal times - PURE (the newer one would be SAVE)');
check($better['ctf_Old'] === 'ctf_Old@2026-03-01 12:00:00@pure' && $better['ctf_SaveOnly'] === 'ctf_SaveOnly@2026-06-10 08:30:00@save', 'better time: one record only - that one');
check($better['ctf_None'] === 'ctf_None@-@-', 'better time: no record - no date, last');
check(names('map_name', 'newer', 3) === ['ctf_Tie@2026-04-04 04:04:04@pure'] && names('map_name', 'pure', 3) === ['ctf_Tie@2026-04-04 04:04:04@pure']
    && names('map_name', 'save', 3) === ['ctf_Tie@2026-04-04 04:04:04@save'], 'the same second: the newer one is PURE; SAVE first takes SAVE');
foreach (LAST_RECORD_MODES as $mode) {
    $asc = names(table_order_sql(['record' => 'asc'], $columns, $sorts['record'] . ', map_name'), $mode);
    $desc = names(table_order_sql(['record' => 'desc'], $columns, $sorts['name'] . ', map_name'), $mode);
    $real = array_values(array_filter($want[$mode], static fn(string $n): bool => !str_contains($n, '@-@')));
    check($asc[0] === end($real) && str_contains(end($asc), '@-@') && $desc[0] === $real[0] && str_contains(end($desc), '@-@'),
        "mode $mode, its heading: the oldest first once, the newest first twice, maps without the record last both ways");
    foreach (array_keys($sorts) as $sort) {
        check(count(names(table_order_sql([], $columns, $sorts[$sort] . ', map_name'), $mode)) === 7, "mode $mode: sort=$sort still runs");
    }
}
foreach (array_keys($columns) as $col) {
    foreach (['asc', 'desc'] as $dir) check(count(names(table_order_sql([$col => $dir], $columns, $sorts['record'] . ', map_name'), 'pure')) === 7, "the heading $col ($dir) still runs");
}
check(names(table_order_sql(['name' => 'asc'], $columns, $sorts['record'] . ', map_name'), 'pure')[0] === 'ctf_Both@2026-05-05 05:05:00@pure', 'by name: the names first, the date only breaks ties');
// the last finish: the newest run of the map that was not rejected, of this server; a map without a run last both ways
foreach ([[1, 'ctf_Old', 'approved', '2026-12-16 10:00:00'], [1, 'ctf_New', 'approved', '2026-12-14 18:45:00'], [1, 'ctf_New', 'rejected', '2026-12-17 10:00:00'],
    [1, 'ctf_Both', 'superseded', '2026-12-15 10:00:00'], [2, 'ctf_None', 'approved', '2026-12-18 10:00:00']] as $r) {
    $db->prepare('INSERT INTO zs_climb_runs VALUES (?, ?, ?, ?)')->execute($r);
}
$last = static fn(string $dir): array => array_map(static fn(string $n): string => explode('@', $n)[0],
    names(table_order_sql(['last' => $dir], $columns, $sorts['name']), 'pure'));
check(array_slice($last('desc'), 0, 3) === ['ctf_Old', 'ctf_Both', 'ctf_New'] && array_slice($last('asc'), 0, 3) === ['ctf_New', 'ctf_Both', 'ctf_Old'],
    'by the last finish: ' . implode(', ', $last('desc')));

// the heading and the cell
$th = '<th scope="col" class="r"><a class="order-link" rel="nofollow" data-column="record" href="?x" title="order_help">Last record</a></th>';
foreach (['pure' => 'maps_last_record_tip_pure', 'pure_only' => 'maps_last_record_tip_pure_only', 'save_only' => 'maps_last_record_tip_save_only',
    'save' => 'maps_last_record_tip_save', 'newer' => 'maps_last_record_tip', 'better' => 'maps_last_record_tip_better'] as $mode => $tip) {
    check(str_contains(maps_record_head($th, $mode), 'title="' . $tip . ' · order_help"'), "the heading of mode $mode says what the date is, before how to sort");
}
$cell = maps_record_cell('2026-12-14 18:45:00', 'pure');
check($cell === '<span class="nowrap">2026-12-14</span> <span class="nowrap">18:45:00 <span class="mode" title="maps_record_of">PURE</span></span>',
    'the cell: the day, the time and PURE beside it, breaking only between the day and the time');
check(str_contains(maps_record_cell('2026-06-10 08:30:00', 'save'), '>SAVE</span>') && maps_record_cell(null, null) === '<span class="dim">-</span>', 'SAVE; a map without the record: -');
$list = (string) file_get_contents(__DIR__ . '/../../website/pages/public.php');
check(str_contains($list, '$recordMode = last_record_mode();') && str_contains($list, "climb_record_at_sql('cm', \$recordMode, 'kind')")
    && str_contains($list, 'maps_record_cell($m[\'record_at\'], $m[\'record_kind\'])')
    && preg_match('/maps_record_head\(\$head\(\'record\', t\(\'maps_last_record\'\)[^)]*\), \$recordMode\)/', $list) === 1,
    'the list takes the mode of the setting for its column, its order and its heading');

// the setting: PURE, else SAVE until an admin chooses; a save keeps the seconds of the tooltip and the other way round
$file = $GLOBALS['zsDataDir'] . DIRECTORY_SEPARATOR . 'times.json';
try {
    check(!is_file($file) && last_record_mode() === 'pure', 'nothing saved: PURE, else SAVE');
    foreach (LAST_RECORD_MODES as $mode) {
        last_record_mode_save($mode);
        check(last_record_mode() === $mode, "saved and read: $mode");
    }
    sec_tips_save(false);
    check(last_record_mode() === 'better' && !sec_tips_on(), 'the seconds switched off: the mode stays');
    last_record_mode_save('save_only');
    check(json_decode((string) file_get_contents($file), true) === ['seconds_tip' => false, 'last_record' => 'save_only'], 'the mode saved: the seconds stay off');
    try {
        last_record_mode_save('faster');
        check(false, 'an unknown mode is refused');
    } catch (InvalidArgumentException $e) {
        check(last_record_mode() === 'save_only' && $e->getMessage() === 'adm_bad_action', 'an unknown mode is refused, nothing changes');
    }
    file_put_contents($file, '{"last_record": "pu');
    check(last_record_mode() === 'pure' && sec_tips_on(), 'a damaged file: PURE, else SAVE, and the tooltips on');
    file_put_contents($file, '{"last_record": "save", "seconds_tip": "no"}');
    sec_tips_save(true);
    check(json_decode((string) file_get_contents($file), true) === ['last_record' => 'save', 'seconds_tip' => true], 'a damaged value dropped on the next save, the good one kept');

    // the card: the six choices in the owner's order, the saved one checked, and the hint which one compares the times
    ob_start();
    times_settings_card(['p' => 'admin', 'a' => 'settings']);
    $card = (string) ob_get_clean();
    preg_match_all('/<input type="radio" name="last_record" value="([a-z_]+)"( checked)?>/', $card, $m);
    check($m[1] === ['pure', 'pure_only', 'save_only', 'save', 'newer', 'better'] && $m[2] === ['', '', '', ' checked', '', ''], 'the card: six choices, the saved one checked');
    foreach (['times_last_record_pure', 'times_last_record_pure_only', 'times_last_record_save_only', 'times_last_record_save', 'times_last_record_newer',
        'times_last_record_better', 'times_last_record_help', 'name="csrf"', 'name="action" value="times"', 'name="sec_tip"'] as $part) {
        check(str_contains($card, $part), "the card has $part");
    }
} finally {
    if (is_file($file)) unlink($file);
    rmdir($GLOBALS['zsDataDir']);
}
$settings = (string) file_get_contents(__DIR__ . '/../../website/pages/settings.php');
$save = strpos($settings, "last_record_mode_save(post_str('last_record', 12));");
check($save !== false && $save < (int) strpos($settings, "sec_tips_save(post_str('sec_tip', 1) === '1');"), 'the form: the mode checked first, then both saved behind the CSRF check, as the other cards (site settings have no journal)');
echo "Maps last record OK\n";
