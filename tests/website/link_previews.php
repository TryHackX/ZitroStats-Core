<?php
// php tests/website/link_previews.php: what a pasted link of a run, of the start page and of a server says: the time and
// the map instead of the run's number, the names of the servers.
declare(strict_types=1);
require __DIR__ . '/common.inc';
$GLOBALS['ZS_CFG'] = ['servers' => [1 => 'Climb', 2 => 'RSCS'], 'server_registry_file' => __DIR__ . '/none.json'];
function read_json_file(string $path, array $default = [], int $depth = 64): array { return $default; }
function cfg(string $key, $default = null) { return $GLOBALS['ZS_CFG'][$key] ?? $default; }
function has_column(string $t, string $c): bool { return true; }
// the run that holds the record of the map now
function val(string $sql, array $args = []) { return 606; }
function row(string $sql, array $args = []): ?array { return ['run_id' => 606]; }
function rows(string $sql, array $args = []): array { return [['run_id' => 606]]; }
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/servers.php';
require __DIR__ . '/../../website/lib/run_community.php';

$run = ['run_id' => 606, 'ms' => 27900, 'map_name' => 'ctf_kasheist', 'climb_mode' => 'pure', 'player_name' => 'Kamyk', 'run_date' => '2026-12-25 23:00:11',
    'flag_bits' => CRF_WR, 'status' => 'approved'];
$GLOBALS['ZS_LANG'] = 'pl';
same(['0:27.900 na ctf_kasheist, rekord', 'Kamyk · PURE · Climb · 2026-12-25'], run_head($run), 'the record of a map');
same('0:27.900 na ctf_kasheist', run_head(['run_id' => 605] + $run)[0], 'a record beaten since');
same('0:27.900 na ctf_kasheist', run_head(['status' => 'pending'] + $run)[0], 'a run that waits for a decision');
$GLOBALS['ZS_LANG'] = 'en';
same('0:27.900 on ctf_kasheist, record', run_head($run)[0], 'in English');
same('Soldat game servers: Climb, RSCS. Records, replays, maps and player statistics.', servers_description(['Climb', 'RSCS']), 'two servers');
same('Soldat game server: Climb. Records, replays, maps and player statistics.', servers_description(['Climb']), 'one server');
echo "Previews of links OK\n";
