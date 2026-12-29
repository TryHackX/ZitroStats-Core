<?php
// php tests/website/rated_lists.php: the ratings a member gave (lib/community_lists.php). The tables of the account and of the
// profile: a picture in front of every row (a map, the map of a run, the maps of a list, the letter of a player), the player and
// the time of a run below its map, a kind with nothing in it without a search. The profile: a card for the maps, the runs and the
// lists with the pictures of what was rated last, and only what others may see.
declare(strict_types=1);
require __DIR__ . '/whole_site.inc';

if (isset($argv[1])) {
    try {
        // the files of the maps: a picture is only asked for, never drawn here
        $maps = sys_get_temp_dir() . '/zs-rated-' . getmypid();
        mkdir($maps . '/maps', 0700, true);
        register_shutdown_function(static function () use ($maps): void {
            array_map('unlink', glob("$maps/maps/*") ?: []);
            rmdir("$maps/maps");
            rmdir($maps);
        });
        foreach (range(1, 20) as $i) file_put_contents("$maps/maps/Map_$i.pms", "map $i");
        whole_site($argv[1], [1 => ['Climb', 'climb'], 2 => ['RSCS', 'rscs']], ['server_asset_dirs' => [1 => [$maps], 2 => [$maps]]]);
        community_save(array_merge(community_defaults(), ['enabled' => true, 'allow_public' => true, 'fav_default' => 'public', 'rated_default' => 'public']));
        ratings();
        $argv[1] === 'guest' ? seen_by_others() : own();
        echo $GLOBALS['checks'];
    } catch (Throwable $e) {
        while (ob_get_level() > 0) ob_end_clean();
        echo get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
        exit(1);
    }
    exit;
}
echo 'rated_lists: ' . array_sum(whole_site_each(__FILE__, ['guest', 'player'])) . " checks\n";

function owner(): string { return community_owner('steam:' . SITE_STEAM); }

// what the member of profile 7 rated: 14 runs on 13 maps, two lists of three (one private since), a player
function ratings(): void
{
    if (!val('SELECT 1 FROM zs_web_members WHERE owner=UNHEX(?)', [owner()])) {
        q('INSERT INTO zs_players VALUES (1, 7, ?, 0, ?, ?)', ['A name longer than sixteen', SITE_STEAM, gmdate('Y-m-d H:i:s')]);
        q('INSERT INTO zs_web_members (owner, display, home_sid, home_pid, role, created, last_seen, joined) VALUES (UNHEX(?), ?, 1, 7, ?, 1, 1, 1)', [owner(), 'A name longer than sixteen', 'member']);
    }
    $put = static function (string $kind, string $target, string $name, string $map, int $score, int $at): void {
        q("INSERT INTO zs_web_member_ratings (owner, server_id, kind, target, voter, score, state, name, map, created, updated) VALUES (UNHEX(?), 1, ?, ?, UNHEX(?), ?, 'counted', ?, ?, ?, ?)",
            [owner(), $kind, $target, hash('sha256', $kind . $target), $score, $name, $map, $at, $at]);
    };
    for ($i = 1; $i <= 14; $i++) {
        $map = 'Map_' . min(13, $i);
        $put('run', "$i@2026-12-01", "$map · Some<b>body · 1:0$i", $map, $i <= 7 ? 6 : 8, 1000 + $i);
    }
    foreach ([[1, 'First', 'public'], [2, 'Second', 'public'], [3, 'Hidden since', 'private']] as [$id, $title, $seen]) {
        q("INSERT INTO zs_web_lists (id, owner, server_id, title, visibility, state, items, created, updated) VALUES (?, UNHEX(?), 1, ?, ?, 'ok', 3, 100, 100)", [$id, community_owner('steam:3'), $title, $seen]);
        foreach ([1, 2, 3] as $n) q('INSERT INTO zs_web_list_items (list_id, target, name, created) VALUES (?, ?, ?, ?)', [$id, 'map_' . ($id * 3 + $n), 'Map_' . ($id * 3 + $n), $n]);
        $put('list', (string) $id, $title, '', 10, 2000 + $id);
    }
    $put('player', '12', 'żaba', '', 4, 3000);
}

function drawn(callable $draw): string
{
    ob_start();
    $draw();
    return (string) ob_get_clean();
}

function table_of(string $kind, bool $own, array $get = []): string
{
    $_GET = ['s' => '1', 'p' => 'player', 'id' => '7', 'list' => 'ratings', 'kind' => $kind] + $get;
    return drawn(static fn() => community_list_view('rated', community_member_by_owner(owner()), ['s' => 1, 'p' => 'player', 'id' => 7, 'list' => 'ratings'], $own, $own, $own ? 0 : 1));
}

// the maps whose pictures a piece of a page shows
function pictures(string $html): array
{
    preg_match_all('/<img [^>]*?src="[^"]*[?&](?:amp;)?map=([^&"]+)/', $html, $m);
    return $m[1];
}

function cards(string $html): array
{
    preg_match_all('~<li class="card ml-card">.*?</li>~s', $html, $m);
    $out = [];
    foreach ($m[0] as $card) {
        preg_match('~<h3 class="ml-card-title"><a href="([^"]*)">([^<]*)<~', $card, $title);
        preg_match('~ml-card-meta[^>]*>([^<]*)<~', $card, $count);
        preg_match('~<small>([^<]*)</small></span></p>~', $card, $mean);
        preg_match('~ml-cover-more">([^<]*)<~', $card, $more);
        $out[$title[2]] = [$count[1], $mean[1], pictures($card), $more[1] ?? '', html_entity_decode($title[1])];
    }
    return $out;
}

function seen_by_others(): void
{
    $html = drawn(static fn() => community_profile_sections(1, 7));
    $cards = cards($html);
    same([t('rated_runs'), t('rated_lists')], array_keys($cards), 'a card for each kind with ratings; the ratings of players are nobody else’s');
    // 14 ratings of runs on 13 maps: the maps of the latest ones, each once
    same([t('stars_votes', 14), '3.5', ['Map_13', 'Map_12', 'Map_11', 'Map_10'], t('ml_thumbs_more', 8)], array_slice($cards[t('rated_runs')], 0, 4), 'the runs: how many, their mean, the maps rated last');
    check(str_contains($cards[t('rated_runs')][4], 'list=ratings') && str_contains($cards[t('rated_runs')][4], 'kind=run'), 'the card leads to the whole list');
    // the first map of each list, then the second ones; the list its owner made private is left out
    same([t('stars_votes', 2), '5.0', ['Map_7', 'Map_4', 'Map_8', 'Map_5'], t('ml_thumbs_more', 2)], array_slice($cards[t('rated_lists')], 0, 4), 'the lists: their maps in turn, no private one');
    check(str_contains($html, '<span class="dim">16</span>') && !str_contains($html, 'Hidden since'), 'the number of the head counts what is shown');

    $table = table_of('list', false);
    same(2, substr_count($table, 'rated-cover'), 'the public lists with the pictures of their maps');
    check(!str_contains($table, 'Hidden since') && !str_contains(table_of('player', false), 'żaba'), 'neither the private list nor the player');

    // a profile without ratings has no such section for the others
    q('DELETE FROM zs_web_member_ratings');
    same('', drawn(static fn() => community_profile_sections(1, 7)), 'nothing rated: nothing');
}

function own(): void
{
    $table = table_of('run', true);
    preg_match_all('~<tbody>(.*)</tbody>~s', $table, $body);
    preg_match_all('~<tr>(.*?)</tr>~s', $body[1][0], $rows);
    same(14, count($rows[1]), 'the runs');
    check(str_contains($rows[1][0], '<td class="thumbcell">') && pictures($rows[1][0]) === ['Map_13'], 'each with the picture of its map');
    check(preg_match('~<td class="mapname-cell"><a href="[^"]*run=14[^"]*">Map_13</a><span class="rated-sub">Some&lt;b&gt;body · 1:014</span></td>~', $rows[1][0]) === 1, 'the name is the map, the player and the time stand below it');
    check(str_contains($table, 'placeholder="' . h(t('rated_find_run')) . '"') && str_contains($table, '<th class="thumbcell"></th>') && str_contains($table, h(t('list_server'))), 'the search says what it looks for');

    $table = table_of('list', true);
    check(substr_count($table, 'rated-cover') === 3 && str_contains($table, 'placeholder="' . h(t('rated_find_list')) . '"'), 'the own table has every list');
    $table = table_of('player', true);
    check(str_contains($table, 'rated-face') && str_contains($table, '>Ż</span>') && str_contains($table, 'placeholder="' . h(t('find_player')) . '"'), 'a player with their letter');

    // a kind with nothing in it: a line, no search; a search without a hit keeps the search
    $table = table_of('map', true);
    check(str_contains($table, 'class="list-empty"') && str_contains($table, h(t('rated_empty_map'))) && !str_contains($table, 'community-filters') && !str_contains($table, '<table'), 'no maps: a line in the middle');
    $table = table_of('run', true, ['q' => 'nothing like it']);
    check(str_contains($table, h(t('search_none'))) && str_contains($table, 'community-filters'), 'nothing found: the search stays');
    $GLOBALS['ZS_LANG'] = 'pl';
    foreach (['map', 'run', 'list', 'player'] as $kind) check(!str_contains(t('rated_empty_' . $kind), 'rated_'), "the words for no $kind");

    // a map without a file has a place of the same size
    q("UPDATE zs_web_member_ratings SET map='Gone', name='Gone · X · 1:00' WHERE kind='run' AND target='14@2026-12-01'");
    check(str_contains(table_of('run', true), '<span class="thumb sm none">'), 'no picture: an icon in its place');
    // the own profile shows the private list too, and says who sees the ratings
    $cards = cards(drawn(static fn() => community_profile_sections(1, 7)));
    same([t('stars_votes', 3), ['Map_10', 'Map_7', 'Map_4', 'Map_11']], [$cards[t('rated_lists')][0], $cards[t('rated_lists')][2]], 'the own profile counts it');
}
