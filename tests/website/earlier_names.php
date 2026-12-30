<?php
// php tests/website/earlier_names.php: a player is found by the names he had before (lib/player_names.php), unless he hides them, and
// the lists say under which one.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
function cached_for(string $what, int $seconds, callable $calculate): array { return $calculate(); }
const PLAYER_STEAM_BASE = '76561197960265728';
foreach (['list_search', 'profile_links'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';
$seen_by = $argv[1] ?? '';
moderation_site($seen_by === '' ? 'guest' : $seen_by);
foreach (['data', 'site_steam'] as $column) db()->exec("ALTER TABLE zs_players ADD COLUMN $column TEXT");
// as the game writes the names of an account into its record
$record = static fn(array $names, string $more = ''): string => '{"kills": 0, "names": [' . implode(', ', array_map(static fn(string $n): string => '{"name": ' . json_encode($n, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ', "times": 1}', $names)) . ']' . $more . '}';
foreach ([[1, 124, 'LateComet', $record(['LateComet', 'HappyOtter', 'Otter <3'])], [1, 125, 'OtterFan', $record(['OtterFan'], ', "note": "HappyOtter"')], [2, 124, 'HappyOtter', $record(['HappyOtter'])],
    [1, 126, 'Broken', '{"names": [{"name": "HappyOtter"'], [1, 30, 'Player', $record(['Player', 'SecretOtter'])]] as $p) {
    q('DELETE FROM zs_players WHERE server_id = ? AND profile_id = ?', [$p[0], $p[1]]);
    q('INSERT INTO zs_players (server_id, profile_id, name, points, data) VALUES (?, ?, ?, 0, ?)', $p);
}
// the player #30 hides his names
$steam = 'S30';
q("UPDATE zs_players SET site_steam = ? WHERE server_id = 1 AND profile_id = 30", [$steam]);
q('INSERT INTO zs_web_member_privacy VALUES (UNHEX(?), ?, 1)', [community_owner('steam:' . community_steam_id64($steam)), $seen_by === 'other' ? 'climb' : 'names']);
if ($seen_by !== '') {
    echo json_encode(array_keys(accounts_by_old_name([1], 'SecretOtter')[1] ?? [])), "\n";
    exit(0);
}
same([1 => [124 => 'HappyOtter']], accounts_by_old_name([1, 2], 'happyotter'), 'found by an earlier name in any letters; the name of now, another field and a broken record do not count');
same([[1 => [124 => 'HappyOtter']], []], [accounts_by_old_name([1], 'HappyOtter', true), accounts_by_old_name([1], 'Happy', true)], 'the very name, for a line of the chat');
same([], accounts_by_old_name([1], 'm') + accounts_by_old_name([], 'HappyOtter') + accounts_by_old_name([1], 'LateC'), 'one letter, no server, the name of now');
$found = accounts_by_old_name([1], 'happy');
same([' <small class="dim">(before: HappyOtter)</small>', ''], [old_name_note($found, 1, 124), old_name_note($found, 1, 125)], 'the note beside the name');
same(['HappyOtter', 'Otter <3'], player_other_names((string) val("SELECT JSON_EXTRACT(data, '$.names') FROM zs_players WHERE server_id = 1 AND profile_id = 124"), 'LateComet'), 'the other names of a player');
// the lists search with it
[$sql, $args] = account_match_sql('profile_id', 'happy');
same([124], array_map('intval', array_column(rows("SELECT profile_id FROM zs_players WHERE server_id = 1 AND $sql ORDER BY profile_id", $args), 'profile_id')), 'the search of a list');

// a member who hides his names is found by them by an admin only; hiding something else changes nothing
foreach (['guest' => '[]', 'member' => '[]', 'admin' => '[30]', 'other' => '[30]'] as $who => $want) same($want, moderation_as(__FILE__, $who), "hidden names: $who");
echo "Earlier names OK\n";
