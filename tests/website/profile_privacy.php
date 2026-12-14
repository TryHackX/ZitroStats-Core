<?php
// php tests/website/profile_privacy.php: 7.7.0 (audit WWW-21). The parts of a profile its member hides (Account ->
// Privacy) stay hidden in the profile over all the servers too (pages/network.php network_player): online now, the
// play time and the time climbed (activity), the figures and the table of one of them (statistics), the podium (Climb);
// the member and the admins see them with the note. On the profile of one server the times that add up to the play time
// (the time of each weapon, of the chainsaw, the time climbed) go with the activity, and the presence of the API asks
// the same question. No database: the queries answer from here.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/stats.php';
require __DIR__ . '/../../website/pages/player.php';
require __DIR__ . '/../../website/pages/network.php';

$GLOBALS['who'] = 'guest';
$GLOBALS['hides'] = ['activity'=>true, 'stats'=>true, 'climb'=>true];
$GLOBALS['get'] = ['origin'=>1, 'id'=>5, 'stat'=>''];
$GLOBALS['sql'] = [];
function t(string $key, ...$args): string { return $key; }
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }
function url(array $p = []): string { return '?' . http_build_query($p); }
function cfg(string $key, $fallback = null) { return $key === 'servers' ? [1=>'Climb', 2=>'CTF'] : $fallback; }
function site_icon(string $k): string { return ''; }
function fmt_hours($s): string { return round((float) $s / 3600, 1) . ' h'; }
function fmt_num($n, int $dec = 0): string { return number_format((float) $n, $dec); }
function fmt_date($d, bool $time = true): string { return (string) $d; }
function stat_tiles(array $tiles, string $extra = '', array $routes = []): string { return '<div class="tiles">' . implode('|', array_keys($tiles)) . '</div>'; }
function selected_servers(): array { return [1=>['mode'=>'climb', 'name'=>'Climb'], 2=>['mode'=>'ctf', 'name'=>'CTF']]; }
function all_servers_view(): bool { return true; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return $c === 'data'; }
function get_int(string $k, int $d = 0): int { return (int) ($GLOBALS['get'][$k] ?? $d); }
function get_str(string $k, int $max = 100): string { return (string) ($GLOBALS['get'][$k] ?? ''); }
function climb_ready(): bool { return true; }
function page_head(...$a): void {}
function page_foot(): void {}
function player_presence(int $origin, int $id, array $scope = []): string { return '<div class="presence">online</div>'; }
function row(string $sql, array $args = []): ?array { return ['name'=>'Runner', 'identity_key'=>'steam:1']; }
function rows(string $sql, array $args = []): array
{
    $GLOBALS['sql'][] = $sql;
    return [['server_id'=>1, 'profile_id'=>5, 'name'=>'Runner', 'playtime_sec'=>0, 'kills'=>0, 'deaths'=>0, 'caps'=>0, 'climb_sec'=>7200, 'metric'=>3],
        ['server_id'=>2, 'profile_id'=>8, 'name'=>'Runner', 'playtime_sec'=>36000, 'kills'=>50, 'deaths'=>25, 'caps'=>4, 'climb_sec'=>null, 'metric'=>5]];
}
function val(string $sql, array $args = []) { $GLOBALS['sql'][] = $sql; return 0; }
// what the member of a profile hides: [from this visitor, at all]
function community_profile_hidden(int $sid, int $pid): array
{
    $all = $GLOBALS['hides'];
    return [$GLOBALS['who'] === 'guest' ? $all : [], $all];
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
function network_html(string $who, array $hides, string $stat = ''): string
{
    $GLOBALS['who'] = $who;
    $GLOBALS['hides'] = $hides;
    $GLOBALS['get']['stat'] = $stat;
    ob_start();
    network_player();
    return (string) ob_get_clean();
}

// ---- the profile over all the servers
$all = ['activity'=>true, 'stats'=>true, 'climb'=>true];
$guest = network_html('guest', $all, 'kills');
check(!str_contains($guest, 'class="presence"') && !str_contains($guest, 'time_climbed') && !str_contains($guest, 'play_time'), 'a guest: no presence, no play time, no time climbed');
check(!str_contains($guest, 'st_kills') && !str_contains($guest, 'network-stat'), 'a guest: no figures and no table of one');
check(!str_contains($guest, 'id="podium"') && !str_contains($guest, 'privacy_hidden_note'), 'a guest: no podium, no note');
check(str_contains($guest, 'network_servers'), 'a guest: the servers of the profile stay');
$owner = network_html('owner', $all, 'kills');
check(str_contains($owner, 'class="presence"') && str_contains($owner, 'time_climbed') && str_contains($owner, 'play_time') && str_contains($owner, 'st_kills'),
    'the member (or an admin): everything');
check(str_contains($owner, 'network-stat') && str_contains($owner, 'id="podium"') && str_contains($owner, 'privacy_hidden_note'), 'the member: the table, the podium and the note');
$open = network_html('guest', [], 'kills');
check(str_contains($open, 'class="presence"') && str_contains($open, 'id="podium"') && str_contains($open, 'network-stat') && !str_contains($open, 'privacy_hidden_note'),
    'nothing hidden: everything, without a note');
// the activity alone: the figures stay, the times and a figure of the activity go
$act = network_html('guest', ['activity'=>true], 'playtime_sec');
check(!str_contains($act, 'class="presence"') && !str_contains($act, 'play_time') && !str_contains($act, 'time_climbed'), 'the activity hidden: no presence, no play time, no time climbed');
check(str_contains($act, 'st_kills') && str_contains($act, 'id="podium"') && !str_contains($act, 'network-stat'), 'the activity hidden: the figures and the podium stay, the play time of each server goes');
check(str_contains(network_html('guest', ['activity'=>true], 'kills'), 'network-stat'), 'the activity hidden: a table of the kills stays');

// ---- one server: the times of the weapons and of the chainsaw go with the activity
$j = ['weapons'=>['ak'=>['kills'=>10, 'shots'=>100, 'hits'=>30, 'time_sec'=>3600]], 'chainsaw'=>['time_sec'=>600, 'hurts'=>3]];
ob_start();
player_stats([], $j, ['activity'=>true, 'stats'=>true]);
$hiddenTimes = (string) ob_get_clean();
ob_start();
player_stats([], $j, ['stats'=>true]);
$shownTimes = (string) ob_get_clean();
check(str_contains($shownTimes, 'w_time') && str_contains($shownTimes, '1 h') && str_contains($shownTimes, '0.2 h'), 'the activity shown: the time of the weapons and of the chainsaw');
check(!str_contains($hiddenTimes, 'w_time') && !str_contains($hiddenTimes, '1 h') && !str_contains($hiddenTimes, '0.2 h'), 'the activity hidden: neither time');
$weaponTable = explode('</section>', explode('<section id="weapons"', $hiddenTimes)[1])[0];
check(preg_match_all('/<th[ >]/', explode('</thead>', $weaponTable)[0]) === preg_match_all('/<td[ >]/', explode('</tr>', explode('<tbody>', $weaponTable)[1])[0]),
    'the activity hidden: as many heads as cells in the table of the weapons');
check(str_contains($hiddenTimes, 'sw_chainsaw') && str_contains($hiddenTimes, 'data-v="3"'), 'the activity hidden: the chainsaw keeps its hurts');

// ---- the code of the time climbed and of the presence of the API (read from the files)
$page = (string) file_get_contents(__DIR__ . '/../../website/pages/player.php');
// 7.9.0: the tiles of the activity are the time climbed, the play time, the first visit and the last one: all go
check(str_contains($page, "if (isset(\$hide['activity'])) \$lead = [];") && str_contains($page, "t('play_time')=>isset(\$p['playtime_sec'])"),
    'the Climb profile: the time climbed, the play time and the visits go with the activity');
$api = (string) file_get_contents(__DIR__ . '/../../website/pages/api.php');
$ask = strpos($api, "community_profile_hidden(server_id(),get_int('id'))[0]['activity']");
check($ask !== false && $ask < strpos($api, "api_out(200, ['html'=>player_presence("), 'the presence of the API asks first');
echo "Profile privacy OK\n";
