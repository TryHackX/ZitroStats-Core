<?php
// Shared by the tests of the moderation and of what members do: the website with its real lib/ over tables in memory, as one
// person sees it. Not a test itself. Much of lib/ remembers who looks for the length of a request, so a test that needs
// several people runs itself once for each (moderation_as).
declare(strict_types=1);
require_once __DIR__ . '/common.inc';
require_once __DIR__ . '/sqlite.inc';
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');

// the accounts: [number, name of its row, role]; #1 and #2 are moderators
const PEOPLE = ['moderator' => [1, 'Mod', 'moderator'], 'peer' => [2, 'Peer', 'moderator'], 'member' => [3, 'Player', 'member'], 'other' => [4, 'Other', 'member']];

function cfg(string $key, $default = null) { return (['servers' => [1 => 'Climb', 2 => 'Fights', 3 => 'Quiet'], 'db' => ['name' => 'test']] + ($GLOBALS['cfg'] ?? []))[$key] ?? $default; }
// Quiet takes its decisions in the game only
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb'], 2 => ['name' => 'Fights', 'mode' => 'rscs'], 3 => ['name' => 'Quiet', 'mode' => 'climb']]; }
function selected_servers(): array { return registered_servers(); }
function all_servers_view(): bool { return false; }
function server_scope_param(): string { return (string) server_id(); }
function site_state_path(string $file): string { return $GLOBALS['state_dir'] . '/' . $file; }
function read_json_file(string $path, array $default = [], int $depth = 64): array
{
    return basename($path) === 'community.json' ? $GLOBALS['settings'] : (json_decode((string) @file_get_contents($path), true) ?? $default);
}
function write_site_file(string $name, string $data): void { file_put_contents(site_state_path($name), $data); }
function is_admin(): bool { return $GLOBALS['role'] === 'admin'; }
function admin_name(): string { return 'root'; }
function player_private_transport(): bool { return true; }
function player_current(): ?array
{
    if (!isset(PEOPLE[$GLOBALS['role']])) return null;
    [$id, $name] = PEOPLE[$GLOBALS['role']];
    return ['key' => 'steam:' . ($GLOBALS['as_steam'] ?? $id), 'profiles' => array_map(static fn(int $sid): array => ['server_id' => $sid, 'profile_id' => $id * 10, 'name' => $name], [1, 2, 3])];
}
function csrf_field(): string { return '<csrf>'; }
function site_icon(string $key): string { return ''; }
function climb_ready(): bool { return true; }
foreach (['util', 'lang', 'community', 'rights', 'favorites', 'ratings_members', 'community_lists', 'ratings', 'map_ratings', 'requests', 'notify', 'social', 'tiers', 'lists', 'climb_points', 'server_ops',
    'run_review', 'rotation', 'richtext', 'people', 'comments', 'messages', 'content_reports', 'notify_prefs', 'notify_events', 'uploads', 'mail', 'tele'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';

// The tables, the accounts and one Climb run of each state. $role: moderator, peer, member, other, admin or guest (an admin
// of the panel has no game account here)
function moderation_site(string $role, array $settings = []): void
{
    $GLOBALS['role'] = $role;
    $GLOBALS['settings'] = $settings + ['mod_rotation' => true, 'mod_coop' => true, 'mod_tier' => true, 'mod_runs' => true, 'mod_block' => true, 'mod_max_days' => 7,
        'cmt_mod' => true, 'crep_mod_messages' => true, 'tier_votes' => true, 'pm_who' => 'all'];
    $GLOBALS['ZS_LANG'] = 'en';
    $GLOBALS['state_dir'] = sys_get_temp_dir() . '/zs-mod-' . bin2hex(random_bytes(6));
    mkdir($GLOBALS['state_dir']);
    touch(site_state_path('community-gc.stamp'));
    register_shutdown_function(static function (): void {
        array_map('unlink', glob($GLOBALS['state_dir'] . '/*'));
        rmdir($GLOBALS['state_dir']);
    });
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
    $db = sqlite_site();
    $db->exec('CREATE TABLE zs_server (server_id INTEGER, climb_review_web INTEGER)');
    $db->exec('INSERT INTO zs_server VALUES (1, 1), (2, 1), (3, 0)');
    $db->exec('CREATE TABLE zs_players (server_id INTEGER, profile_id INTEGER, name TEXT COLLATE NOCASE, points INTEGER)');
    $db->exec('CREATE TABLE zs_climb_runs (server_id INTEGER, run_id INTEGER, run_date TEXT, map_name TEXT, climb_mode TEXT, account_id INTEGER, player_name TEXT, ms INTEGER,
        ticks INTEGER, status TEXT, flag_bits INTEGER DEFAULT 0, decided_at TEXT, decided_by TEXT, squad TEXT, demo TEXT)');
    $db->exec('CREATE TABLE zs_climb_decisions (id INTEGER PRIMARY KEY AUTOINCREMENT, server_id INTEGER, run_id INTEGER, action TEXT, reason TEXT, admin TEXT, map_name TEXT, value TEXT,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, applied_at TEXT, result TEXT)');
    $db->exec('CREATE TABLE zs_climb_maps (server_id INTEGER, map_name TEXT COLLATE NOCASE, tier INTEGER, tier_used INTEGER, tier_suggested INTEGER, kind TEXT)');
    $db->exec('CREATE TABLE zs_climb_times (server_id INTEGER, account_id INTEGER, map_name TEXT, climb_mode TEXT, best_ticks INTEGER, approved_ticks INTEGER)');
    $db->exec('CREATE TABLE zs_web_ratings (server_id INTEGER, kind TEXT, target TEXT, voter TEXT, score INTEGER)');
    foreach (PEOPLE as [$id, $name, $kind]) {
        q('INSERT INTO zs_web_members (id, owner, display, home_sid, home_pid, social_sid, social_pid, role, created, last_seen, joined) VALUES (?, UNHEX(?), ?, 1, ?, 1, ?, ?, 1, 1, 1)',
            [$id, community_owner('steam:' . $id), $name, $id * 10, $id * 10, $kind]);
        foreach ([1, 2, 3] as $sid) q('INSERT INTO zs_players VALUES (?, ?, ?, 0)', [$sid, $id * 10, $name]);
    }
}

// what a test prints when it runs once more as $role (its first argument), with the arguments $more after it
function moderation_as(string $test, string $role, string ...$more): string
{
    exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'xdebug.mode=off', $test, $role, ...$more])) . ' 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException("as $role: " . implode("\n", $out));
    return (string) end($out);
}

function refusal(callable $what): string
{
    try {
        $what();
        return '';
    } catch (CommunityRefusal $e) {
        return $e->status . ' ' . $e->getMessage();
    }
}
