<?php
// Shared by the tests of the header, of the menus and of the account: the whole website (lib/bootstrap.php with everything it
// loads) over the tables of sqlite.inc, as one person sees it. Not a test itself. Much of lib/ remembers what it read for the
// length of a request, so a test that needs several people runs itself once for each (whole_site_as, whole_site_each).
declare(strict_types=1);
require_once __DIR__ . '/common.inc';
require_once __DIR__ . '/sqlite.inc';

const SITE_STEAM = '76561202255233023';   // whoever is signed in as a player: the last number Steam could give, nobody's

// $who: guest, player, moderator, admin (of the panel, without an account of the game) or owner (an admin with one).
// $servers: [id => [name, mode]]; $cfg: more of config.php, its rotation_dirs [id => a name] being made here;
// $files: [a file of the data folder => what it holds]. The folder of it all, removed at the end.
function whole_site(string $who, array $servers, array $cfg = [], array $files = []): string
{
    ob_start();   // the start of the website sends headers
    $lib = dirname(__DIR__, 2) . '/website/lib';
    $dir = str_replace('\\', '/', sys_get_temp_dir()) . '/zs-site-' . bin2hex(random_bytes(6));
    mkdir($dir . '/data', 0700, true);
    register_shutdown_function(static function () use ($dir): void {
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir((string) $f) : unlink((string) $f);
        }
        rmdir($dir);
    });
    foreach ($cfg['rotation_dirs'] ?? [] as $sid => $name) {
        $cfg['rotation_dirs'][$sid] = "$dir/$name";
        foreach (['inbox', 'reviews'] as $sub) if (!is_dir("$dir/$name/$sub")) mkdir("$dir/$name/$sub", 0700, true);
    }
    foreach ($files as $name => $data) file_put_contents("$dir/data/$name", json_encode($data));
    touch("$dir/data/community-gc.stamp");   // the hourly clean-up was just done
    file_put_contents("$dir/config.php", '<?php return ' . var_export($cfg + ['title' => 'ZitroStats', 'data_dir' => "$dir/data", 'db' => ['name' => 'test'], 'admins' => ['root' => 'x'],
        'servers' => array_map(static fn(array $s): string => $s[0], $servers), 'server_modes' => array_map(static fn(array $s): string => $s[1], $servers)], true) . ';');
    putenv("ZS_WEB_CONFIG=$dir/config.php");
    // lib/db.php without the functions sqlite.inc has instead of its own
    $db = aft_source("$lib/db.php");
    foreach (['db', 'q', 'rows', 'row', 'val', 'has_table', 'enum_has', 'has_column'] as $name) {
        $db = preg_replace("~^function $name\\(.*?^}\n~ms", '', $db, 1, $n);
        check($n === 1, "lib/db.php has $name()");
    }
    file_put_contents("$dir/db.php", $db);
    file_put_contents("$dir/bootstrap.php", strtr(aft_source("$lib/bootstrap.php"), ["__DIR__ . '/db.php'" => "'$dir/db.php'", 'dirname(__DIR__)' => var_export(dirname($lib), true), '__DIR__' => "'$lib'"]));

    $pdo = sqlite_site();
    $pdo->{method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction'}('INET6_ATON', static fn($ip) => (string) $ip);
    $pdo->exec('CREATE TABLE zs_web_login_limits (ip TEXT, permanent INTEGER, until_at INTEGER)');
    $pdo->exec('CREATE TABLE zs_web_ratings (server_id INTEGER, kind TEXT, target TEXT, voter TEXT, score INTEGER)');
    $pdo->exec('CREATE TABLE zs_web_run_reports (server_id INTEGER, status TEXT)');
    $pdo->exec('CREATE TABLE zs_web_map_reports (server_id INTEGER, status TEXT)');
    $pdo->exec('CREATE TABLE zs_server (server_id INTEGER, climb_review_web INTEGER)');
    $pdo->exec('CREATE TABLE zs_players (server_id INTEGER, profile_id INTEGER, name TEXT COLLATE NOCASE, points INTEGER, site_steam TEXT, last_seen TEXT)');
    $pdo->exec('CREATE TABLE zs_climb_runs (server_id INTEGER, run_id INTEGER, run_date TEXT, map_name TEXT, climb_mode TEXT, account_id INTEGER, player_name TEXT, ms INTEGER, ticks INTEGER, status TEXT)');
    $pdo->exec('CREATE TABLE zs_climb_decisions (id INTEGER PRIMARY KEY AUTOINCREMENT, server_id INTEGER, run_id INTEGER, action TEXT, admin TEXT, map_name TEXT, value TEXT, applied_at TEXT)');
    $pdo->exec('CREATE TABLE zs_climb_maps (server_id INTEGER, map_name TEXT COLLATE NOCASE, tier INTEGER, tier_used INTEGER, tier_suggested INTEGER, kind TEXT)');
    $pdo->exec('CREATE TABLE zs_climb_times (server_id INTEGER, account_id INTEGER, map_name TEXT, climb_mode TEXT, best_ticks INTEGER, approved_ticks INTEGER)');
    $pdo->exec('CREATE TABLE zs_fights (server_id INTEGER)');
    $pdo->exec('CREATE TABLE zs_fight_accounts (server_id INTEGER)');
    $pdo->exec('CREATE TABLE zs_fight_state (server_id INTEGER, enabled INTEGER, fights INTEGER, bytes INTEGER, oldest_id INTEGER, oldest_at TEXT, newest_id INTEGER, newest_at TEXT, lost INTEGER,
        keep_days INTEGER, limit_mb INTEGER)');
    foreach ($servers as $sid => [$name, $mode]) q('INSERT INTO zs_server VALUES (?, ?)', [$sid, $mode === 'climb' || $mode === 'mixed' ? 1 : 0]);

    $_SERVER = ['REMOTE_ADDR' => '203.0.113.5', 'REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php', 'SERVER_PORT' => '443', 'HTTPS' => 'on', 'HTTP_HOST' => 'stats.example'] + $_SERVER;
    ini_set('session.use_cookies', '0');
    ini_set('session.save_path', $dir);
    require "$dir/bootstrap.php";
    ini_set('display_errors', 'stderr');   // the website shows none
    ini_set('error_log', "$dir/php.log");
    $GLOBALS['ZS_LANG'] = 'en';

    // a guest has no session until a page needs one; whoever is signed in came with a cookie
    if ($who !== 'guest') session_need();
    $_SESSION = [];
    if ($who === 'admin' || $who === 'owner') $_SESSION += ['admin' => 'root', 'admin_since' => time(), 'admin_seen' => time(), 'admin_tag' => admin_hash_tag('root')];
    if (in_array($who, ['player', 'moderator', 'owner'], true)) {
        $_SESSION += ['player' => ['type' => 'steam', 'steam' => SITE_STEAM, 'expires' => time() + 3600]];
        foreach ($servers as $sid => $_) q('INSERT INTO zs_players VALUES (?, 7, ?, 0, ?, ?)', [$sid, 'A name longer than sixteen', SITE_STEAM, gmdate('Y-m-d H:i:s')]);
        q('INSERT INTO zs_web_members (owner, display, home_sid, home_pid, role, created, last_seen, joined) VALUES (UNHEX(?), ?, ?, 7, ?, 1, 1, 1)',
            [community_owner('steam:' . SITE_STEAM), 'A name longer than sixteen', array_key_first($servers), $who === 'moderator' ? 'moderator' : 'member']);
    }
    ob_end_clean();
    ob_start();   // what a test prints goes out at its end, after the last header
    return $dir;
}

// The last line a test prints when it runs once more as each of $people (its first argument), with the arguments $more after
// it: [who => the line]. They run side by side.
function whole_site_each(string $test, array $people, string ...$more): array
{
    $runs = $out = [];
    foreach ($people as $who) $runs[$who] = popen(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'xdebug.mode=off', $test, $who, ...$more])) . ' 2>&1', 'r');
    foreach ($runs as $who => $run) {
        $text = trim((string) stream_get_contents($run));
        if (pclose($run) !== 0) throw new RuntimeException(implode(' ', [$who, ...$more]) . ': ' . $text);
        $out[$who] = substr($text, (int) strrpos("\n" . $text, "\n"));
    }
    return $out;
}

function whole_site_as(string $test, string $who, string ...$more): string
{
    return whole_site_each($test, [$who], ...$more)[$who];
}
