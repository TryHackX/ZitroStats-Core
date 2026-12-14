<?php
// php tests/website/profile_names.php: 7.9.0. The names a player played under (data.names of zs_players): the card
// of the profile shows the ten most played and links to the page of every name when there are more; that page sorts
// by a head of its table on the server and pages by 25. A record's odd entries are left out, and without the activity
// (hidden by the member) the order and the columns tell no time. A climb profile shows the names and the achievements
// too (player_profile_extras), the hidden parts left out.
declare(strict_types=1);

require __DIR__ . '/../../website/lib/util.php';
function t(string $key, ...$args): string { return $args ? $key . ':' . implode(',', $args) : $key; }
function site_icon(string $key): string { return ''; }
function stat_fmt(string $key, $v): string { return $v === null ? '-' : 'd' . substr((string) $v, 0, 10); }
function cfg(string $key, $default = null) { return $default; }
function all_servers_view(): bool { return false; }
require __DIR__ . '/../../website/pages/player.php';

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}

$names = [];
for ($i = 1; $i <= 14; $i++) {
    $names[] = ['name' => 'Nick' . $i, 'time_sec' => $i * 60, 'joins' => 20 - $i, 'first' => sprintf('2026-11-%02d 10:00:00', $i),
        'last' => sprintf('2026-12-%02d 10:00:00', $i)];
}
$names[] = 'broken';
$names[] = ['name' => '', 'time_sec' => 5];
$names[] = ['name' => 'NoDates', 'time_sec' => -3, 'joins' => 'x', 'first' => ['bad'], 'last' => null];

$rows = player_names_rows($names);
check(count($rows) === 15, 'odd entries of the record are left out');
$odd = $rows[14];
check($odd === ['name' => 'NoDates', 'time' => 0, 'joins' => 0, 'first' => '', 'last' => ''], 'odd values become zero and empty');

$sorted = array_values(ordered_records($rows, player_names_default_order(false), PLAYER_NAME_COLUMNS));
check($sorted[0]['name'] === 'Nick14' && $sorted[13]['name'] === 'Nick1' && $sorted[14]['name'] === 'NoDates', 'the most played first');
$byJoins = array_values(ordered_records($rows, player_names_default_order(true), PLAYER_NAME_COLUMNS));
check($byJoins[0]['name'] === 'Nick1' && $byJoins[1]['name'] === 'Nick2', 'without the activity the most joined first');
$byName = array_values(ordered_records($rows, ['name' => 'asc'], PLAYER_NAME_COLUMNS));
check($byName[0]['name'] === 'Nick1' && $byName[1]['name'] === 'Nick2' && $byName[2]['name'] === 'Nick3', 'names in a natural order');

// the card: ten rows and the link to every name
ob_start();
player_names_card($names, false, 2, 77);
$card = (string) ob_get_clean();
check(substr_count($card, '<tr><td>') === PROFILE_NAMES_CARD, 'the card shows ten names');
check(str_contains($card, 'Nick14') && !str_contains($card, '>Nick1<') && str_contains($card, 'names_all:15'), 'the most played and the link to all 15');
check(str_contains($card, 'list=names') && str_contains($card, 'id=77'), 'the link opens the page of every name');
check(str_contains($card, '<table class="list sortable">'), 'the card sorts in the browser');

// the card without the activity: no time, no dates
ob_start();
player_names_card($names, true, 2, 77);
$quiet = (string) ob_get_clean();
check(!str_contains($quiet, 'st_playtime_sec') && !str_contains($quiet, 'first_used') && !str_contains($quiet, 'd2026'), 'without the activity no time or dates');

// a short list: no link
ob_start();
player_names_card(array_slice($names, 0, 3), false, 2, 77);
check(!str_contains((string) ob_get_clean(), 'names_all'), 'three names: no link');

// the table of the page: heads that sort on the server, no sorting in the browser
$table = player_names_table(array_slice($rows, 0, 2), false, [['time' => 'desc'], ['s' => 2, 'p' => 'player', 'id' => 77, 'list' => 'names']]);
check(str_contains($table, 'class="order-link"') && !str_contains($table, 'sortable'), 'the page sorts on the server');

// a climb profile: the names and the achievements, the hidden parts left out
$j = ['names' => array_slice($names, 0, 2), 'achievements' => ['First climb']];
ob_start();
player_profile_extras($j, [], 1, 5);
$all = (string) ob_get_clean();
check(str_contains($all, 'names_title') && str_contains($all, 'First climb'), 'a climb profile shows the names and the achievements');
ob_start();
player_profile_extras($j, ['names' => true, 'achievements' => true], 1, 5);
check((string) ob_get_clean() === '', 'the hidden parts are left out');

// paging of the page of every name: 25 to a page
[$offset, $pages, $page] = paging(30, 2, PROFILE_NAMES_PAGE);
check($offset === 25 && $pages === 2 && $page === 2, 'thirty names make two pages');
