<?php
// php tests/website/servers_address.php: the address players join a game server at (Admin -> Servers): checked, kept in the
// registry only when there is one, shown on the website with its copy button, and on the pages of maps and runs with the
// command that brings the map; a registry without addresses works as it is.
declare(strict_types=1);
require __DIR__ . '/common.inc';
$file = tempnam(sys_get_temp_dir(), 'zs');
register_shutdown_function(static function () use ($file): void { @unlink($file); @unlink($file . '.lock'); });
$GLOBALS['ZS_CFG'] = ['servers' => [1 => 'Climb', 2 => 'RSCS'], 'server_modes' => [1 => 'climb', 2 => 'rscs'], 'server_registry_file' => $file];
function read_json_file(string $path, array $default = [], int $depth = 64): array { return json_decode((string) file_get_contents($path), true) ?: $default; }
function cfg(string $key, $default = null) { return $GLOBALS['ZS_CFG'][$key] ?? $default; }
function t(string $k, ...$a): string { return $k; }
function site_icon(string $k): string { return ''; }
function has_table(string $t): bool { return $t === 'zs_server'; }
function has_column(string $t, string $c): bool { return true; }
function row(string $sql, array $args = []): ?array { return null; }
// what the game servers sent of their settings: the vote of maps of server 5 is off
function val(string $sql, array $args = [])
{
    return json_encode(['hash' => 'x', 'keys' => [['section' => 'MapVote', 'key' => 'Enabled', 'type' => 'bool', 'value' => $args[0] === 5 ? '0' : '1', 'def' => '1']]]);
}
function rotation_ready(int $sid): bool { return $sid !== 6; }
function rotation_has(int $sid, string $map): bool { return $map === 'ctf_In'; }
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/servers.php';
require __DIR__ . '/../../website/lib/game_settings.php';
require __DIR__ . '/../../website/lib/server_live.php';

foreach (['203.0.113.5:23073', 'play.example.com:1', 'Soldat-1.example:65535', ' 203.0.113.5:23073 '] as $good) {
    same(trim($good), server_address_clean($good), "an address: $good");
}
same('', server_address_clean('  '), 'an empty field: no address');
foreach (['203.0.113.5', '203.0.113.5:0', '203.0.113.5:65536', '203.0.113.5:023073', ':23073', 'a b:23073', 'host_name:23073', '-host:23073', 'a..b:23073',
    'http://host:23073', 'host:23073/x', '[2001:db8::1]:23073', '<b>:23073', "host:23073\n1", str_repeat('a', 254) . ':23073'] as $bad) {
    same(null, server_address_clean($bad), 'no address: ' . $bad);
}

$rows = static fn(): array => json_decode((string) file_get_contents($file), true);
file_put_contents($file, '{}');
save_server_entry(1, 'Climb', 'climb', 1, '203.0.113.5:23073');
save_server_entry(3, 'No address', 'dm');
same([1 => ['name' => 'Climb', 'mode' => 'climb', 'address' => '203.0.113.5:23073'], 3 => ['name' => 'No address', 'mode' => 'dm']], $rows(), 'only an address there is is kept');
foreach (['203.0.113.5:0', '<b>:1'] as $bad) {
    $refused = '';
    try {
        save_server_entry(1, 'Climb', 'climb', 1, $bad);
    } catch (InvalidArgumentException $e) {
        $refused = $e->getMessage();
    }
    same('invalid_address', $refused, "refused: $bad");
}
same('203.0.113.5:23073', $rows()[1]['address'], 'a refusal changes nothing');
save_server_entry(1, 'Climb', 'climb', 1, '');
check(!isset($rows()[1]['address']), 'an emptied field takes the address away');

// the pages: the registry is read once, so every case is a server of its own (4: written by hand, 2: of config.php only)
file_put_contents($file, json_encode([1 => ['name' => 'Climb', 'mode' => 'climb', 'address' => '203.0.113.5:23073'], 3 => ['name' => 'Old', 'mode' => 'dm'],
    4 => ['name' => 'By hand', 'mode' => 'dm', 'address' => '"><script>:1'], 5 => ['name' => 'No vote', 'mode' => 'dm', 'address' => '203.0.113.5:1'],
    6 => ['name' => 'No rotation', 'mode' => 'dm', 'address' => '203.0.113.5:2']]));
$line = server_join_html(1);
check(str_contains($line, '203.0.113.5:23073') && str_contains($line, 'data-copy-text="203.0.113.5:23073"'), 'the address and its copy button');
same(['', '', ''], [server_join_html(2), server_join_html(3), server_join_html(4)], 'without an address nothing is shown');
check(str_starts_with(server_now_html(1), '<section class="card">') && server_now_html(3) === '', 'a server that never sent anything: the address alone');

$play = play_map_html(1, 'ctf_In');
check(str_contains($line, 'p=start') && str_contains($play, 'p=start'), 'both lines lead a newcomer to "Start here"');
check(str_contains($play, 'data-copy-text="203.0.113.5:23073"') && str_contains($play, 'data-copy-text="!map ctf_In"'), 'the page of a map: the address and the command');
check(!str_contains($play, 'play_map_missing') && str_contains(play_map_html(1, 'ctf_Out'), 'play_map_missing'), 'a map out of the rotation is said so');
check(!str_contains(play_map_html(6, 'ctf_Out'), 'play_map_missing'), 'nothing is said of a rotation the website does not know');
same(['', ''], [play_map_html(3, 'ctf_In'), play_map_html(5, 'ctf_In')], 'nothing without an address, nor where the game has no vote of maps');
check(str_contains(play_map_html(1, 'ctf_"<b>'), 'data-copy-text="!map ctf_&quot;&lt;b&gt;"'), 'the name of a map is escaped');
echo "Addresses of the servers OK\n";
