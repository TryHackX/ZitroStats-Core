<?php
// php tests/website/tele_state_login.php: what the editor of teleports gets about a map (pages/tele.php op=state) names
// the admin's login to admins only: a guest and a member read "admin". SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/tele.php';
require __DIR__ . '/../../website/pages/tele.php';

$GLOBALS['ZS_LANG'] = 'en';
$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['who'] = 'guest';
function rows(string $sql, array $args = []): array
{
    $st = $GLOBALS['pdo']->prepare(str_replace('UNHEX(?)', '?', $sql));
    $st->execute($args);
    return $st->fetchAll();
}
function row(string $sql, array $args = []): ?array { return rows($sql, $args)[0] ?? null; }
function val(string $sql, array $args = []) { $r = row($sql, $args); return $r === null ? null : reset($r); }
function has_table(string $t): bool { return $t !== 'zs_climb_mapgeo'; }
function has_column(string $t, string $c): bool { return $t !== 'zs_climb_maps'; }
function enum_has(string $t, string $c, string $v): bool { return true; }
function requests_ready(): bool { return true; }
function community_ready(): bool { return true; }
function community_settings(): array { return []; }
function community_date(int $t): string { return 'date'; }
function community_viewer(): ?array { return $GLOBALS['who'] === 'member' ? ['owner' => str_repeat('aa', 32)] : null; }
function is_admin(): bool { return $GLOBALS['who'] === 'admin'; }
function climb_map_kind(int $sid, string $map): ?array { return ['name' => $map]; }
function map_reset_ready(): bool { return true; }
function game_setting_value(int $sid, string $name): ?string { return null; }

$db = $GLOBALS['pdo'];
// as MariaDB: NULL of NULL
$db->sqliteCreateFunction('HEX', static fn(?string $v): ?string => $v === null ? null : strtoupper(bin2hex($v)), 1);
$db->exec("CREATE TABLE zs_web_tele_sets (id INTEGER PRIMARY KEY, server_id INT, map_name TEXT, geo_hash TEXT DEFAULT '', state TEXT, based_on INT DEFAULT 0,
    data TEXT DEFAULT '{}', tunnels INT DEFAULT 1, pads INT DEFAULT 0, owner BLOB, admin TEXT, request_id INT DEFAULT 0, created INT DEFAULT 1, published INT DEFAULT 1, note TEXT DEFAULT '')");
$db->exec('CREATE TABLE zs_climb_decisions (id INTEGER PRIMARY KEY, server_id INT, run_id INT, map_name TEXT, action TEXT, value TEXT, created_at TEXT, applied_at TEXT, result TEXT)');
$db->exec('CREATE TABLE zs_climb_maps (server_id INT, map_name TEXT, min_ticks INT)');
$db->exec('CREATE TABLE zs_web_members (owner BLOB, display TEXT)');
$db->exec('CREATE TABLE zs_web_requests (id INT, reason TEXT)');
$db->exec("INSERT INTO zs_web_tele_sets (server_id, map_name, state, admin) VALUES (1, 'ctf_X', 'superseded', 'PanelLogin'), (1, 'ctf_X', 'published', 'PanelLogin')");
$db->exec("INSERT INTO zs_web_tele_sets (server_id, map_name, state, admin, owner) VALUES (1, 'ctf_X', 'draft', '', x'" . str_repeat('aa', 32) . "')");

foreach (['guest' => 2, 'member' => 3, 'admin' => 3] as $who => $versions) {
    $GLOBALS['who'] = $who;
    $state = tele_get(1, 'ctf_X', 'state');
    same($versions, count($state['versions']), "$who: the versions this one may see");
    $by = array_column($state['versions'], 'by', 'state');
    same($who === 'admin', str_contains(json_encode($state), 'PanelLogin'), "$who: the login of the panel");
    same($who === 'admin' ? 'PanelLogin' : 'admin', $state['published']['by'], "$who: who published the version");
    same($state['published']['by'], $by['superseded'], "$who: who published the one before");
}
echo "Teleport state without the admin's login OK\n";
