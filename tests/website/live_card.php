<?php
// php tests/website/live_card.php: the card "Now on the server" (lib/server_live.php). Every fact of a sample is shown only
// when the game sent it as it should be; the players stand in the order of the game's kind; a server that stopped sending
// keeps its last state, marked as such; an empty one names who was there last, but nobody who hides it.
declare(strict_types=1);
require __DIR__ . '/common.inc';
$file = tempnam(sys_get_temp_dir(), 'zs');
register_shutdown_function(static fn() => @unlink($file));
file_put_contents($file, json_encode([1 => ['name' => 'Climb', 'mode' => 'climb', 'address' => '203.0.113.5:23073'], 2 => ['name' => 'Fights', 'mode' => 'rscs'], 3 => ['name' => 'Both', 'mode' => 'mixed']]));
$GLOBALS['ZS_CFG'] = ['server_registry_file' => $file, 'servers' => []];
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
const LAST_SEEN = [[7, 'Hidden', 60], [8, 'Ann', 2100], [9, 'Bob <b>', 7200], [10, 'Cid', 90000], [11, 'Dan', 90001]];
function read_json_file(string $path, array $default = [], int $depth = 64): array { return json_decode((string) @file_get_contents($path), true) ?: $default; }
function cfg(string $key, $default = null) { return $key === 'servers' ? array_map(static fn(array $s): string => $s['name'], registered_servers()) : $default; }
function has_table(string $t): bool { return in_array($t, ['zs_server_live', 'zs_players', 'zs_web_ratings'], true); }
function has_column(string $t, string $c): bool { return true; }
function climb_ready(): bool { return true; }
function site_icon(string $k): string { return ''; }
function row(string $sql, array $args = []): ?array
{
    if (str_contains($sql, 'FROM zs_server_live')) return $GLOBALS['live'];
    if (str_contains($sql, 'FROM zs_climb_maps')) return $args[1] === 'climb_a' ? ['tier_used' => 3, 'pure_wr_ticks' => 3600, 'pure_wr_id' => 5, 'holder' => 'Champion <i>'] : null;
    return null;
}
function rows(string $sql, array $args = []): array
{
    return str_contains($sql, 'FROM zs_players') && !str_contains($sql, 'GROUP BY name') ? array_map(static fn(array $p): array => ['profile_id' => $p[0], 'name' => $p[1], 'last_seen' => date('Y-m-d H:i:s', time() - $p[2])], LAST_SEEN) : [];
}
function val(string $sql, array $args = []) { return str_contains($sql, 'zs_climb_runs') ? 77 : null; }
function cached_for(string $what, int $seconds, callable $calculate): array { return $calculate(); }
function profile_hide_gen(): int { return 0; }
function community_hidden_batch(int $sid, array $pids): array { return [7 => ['activity' => true], 8 => ['stats' => true]]; }
function community_viewer(): ?array { return null; }
function is_admin(): bool { return $GLOBALS['admin'] ?? false; }
function mod_may(string $right): bool { return is_admin() || community_can_moderate(); }
function page_script(string $file, ?callable $words = null): void { $GLOBALS['scripts'][$file] = true; }
function webcmd_texts(): array { return []; }
function accounts_by_old_name(array $sids, string $find, bool $exact = false): array { return $exact && $find === 'Before' ? [1 => [9 => 'Before']] : []; }
function community_can_moderate(): bool { return $GLOBALS['moderates'] ?? false; }
function community_here(): string { return 's=1'; }
function csrf_field(): string { return '<csrf>'; }
function site_state_path(string $f): string { return sys_get_temp_dir() . '/zs-none-' . getmypid() . '-' . $f; }
function community_map_name(int $sid, string $map): ?string { return $map; }
function community_list_heart(...$a): string { return '<heart>'; }
function list_add_button(...$a): string { return '<plus>'; }
function map_acts(string $heart, string $plus): string { return $heart . $plus; }
function rating_widget(...$a): string { return '<stars>'; }
function map_list_scores(...$a): array { return ['war_a' => [2 => [16, 2]]]; }
function rating_table_stars(int $n, ?float $mean, string $url): string { return "<average $n $mean>"; }
function thumb_urls(string $map, array $widths, ?int $sid = null): array { return $map === 'climb_a' ? [320 => 'small', 640 => 'large'] : []; }
function map_preview_link(string $name, int $sid, string $content): string { return "<preview $sid $name>$content</preview>"; }
function map_file_here(int $sid, string $map): bool { return $map !== 'war_gone'; }
function webchat_recent(int $sid): array { return []; }
function webchat_form(int $sid): string { return '<form>'; }
require ZS_ROOT . '/lib/util.php';
require ZS_ROOT . '/lib/lang.php';
require ZS_ROOT . '/lib/servers.php';
require ZS_ROOT . '/lib/server_live.php';
$GLOBALS['ZS_LANG'] = 'en';
// the words of lib/people.php for a time past
function soc_time(int $t, string $class = ''): string { return '<time>' . intdiv(time() - $t, 60) . ' min</time>'; }

// the card of server $sid with a sample that is good for $left seconds more
function shown(int $sid, array $sample, int $left = 30, string $at = 'home'): string
{
    $GLOBALS['live'] = ['sampled_at' => gmdate('Y-m-d H:i:s', time() - 5), 'data' => json_encode($sample), 'remaining' => $left];
    return server_live_card($sid, $at);
}
// the facts as [label => text]
function facts(string $html): array
{
    preg_match_all('~<dt>(.*?)</dt><dd>(.*?)</dd>~s', $html, $m);
    return array_combine($m[1], array_map(static fn(string $v): string => trim((string) preg_replace('/\s+/', ' ', strip_tags($v))), $m[2]));
}
$key = static function (string $html, string $part): string {
    check(preg_match('~data-live-part="' . $part . '" data-key="([0-9a-f]{12})"~', $html, $m) === 1, "the card has the part $part");
    return $m[1];
};
$order = static function (string $html, array $words, string $what): void {
    $at = -1;
    foreach ($words as $w) {
        $next = strpos($html, $w, $at + 1);
        check($next !== false, "$what: \"$w\" in its place");
        $at = $next;
    }
};
$player = static fn(string $name, array $more = []): array => $more + ['id' => 3, 'name' => $name, 'status' => 'playing'];

// ---- a server of fights with everything a new library sends
$ends = time() + 754;
$team = ['map' => 'war_a', 'max' => 16, 'mode' => 3, 'ends' => $ends, 'next' => 'war_b', 'score' => [4, 2, 0, 0], 'chat' => [], 'players' => [
    $player('Watcher', ['status' => 'spectating', 'team' => 5, 'kills' => 9, 'deaths' => 0]), $player('Second <b>', ['team' => 1, 'kills' => 3, 'deaths' => 1]),
    $player('Blue', ['team' => 2, 'kills' => 1, 'deaths' => 7, 'id' => 0]), $player('First', ['team' => 1, 'kills' => 7, 'deaths' => 3])]];
$html = shown(2, $team);
$facts = facts($html);
same(['Players' => '4/16', 'Mode' => 'Capture the Flag', 'Score' => 'Alpha 4 : 2 Bravo', 'Next map' => 'war_b'], array_diff_key($facts, ['Time left' => 1]), 'the facts of a match of teams');
check(preg_match('/^12:3[34]$/', $facts['Time left']) === 1 && preg_match('/data-live-left="75[34]"/', $html) === 1, 'the time left, for the clock of the page');
$order($html, ['kills / deaths', 'Alpha</h4>', 'First', '7 / 3', 'Second &lt;b&gt;', '3 / 1', 'Bravo</h4>', '<span>Blue</span>', '1 / 7', 'Spectators</h4>', 'Watcher', 'spectating'], 'the teams, the best first, the spectators last');
check(!str_contains($html, '9 / 0') && !str_contains($html, 'Climb') && !str_contains($html, 'No PURE record'), 'a spectator has no figures, a map of fights no record');
check(str_contains($html, '<heart><plus><stars>') && str_contains($html, 'title="No picture of this map"'), 'what to do with the map; a placeholder without a picture');
check(str_contains($html, 'Nobody has written in the public chat lately.') && str_contains($html, '</div><div data-live-part="form"') && str_contains($html, '<form>'), 'an empty chat: a sentence and the form');
$quiet = '<span class="thumb md none" title="No picture of this map"></span>';
check(str_contains($html, "<preview 2 war_a>$quiet</preview>"), 'the preview of a map without a picture whose file is here');
check(str_contains($gone = shown(2, ['map' => 'war_gone'] + $team), "<div class=\"sl-pic\">$quiet</div>") && !str_contains($gone, '<preview'), 'a map whose file is nowhere has none');
check(str_contains(shown(2, $team, 30, 'several'), '<average 2 8>') && !str_contains(shown(2, $team, 30, 'several'), '<heart>'), 'beside other servers: the average alone');
// four teams, no teams
$four = shown(2, ['mode' => 2, 'score' => [40, 25, 0, 0], 'players' => [$player('Third', ['team' => 3, 'kills' => 0, 'deaths' => 0])]] + $team);
same(['Teammatch', 'Alpha 40 Bravo 25 Charlie 0'], [facts($four)['Mode'], facts($four)['Score']], 'a third team counts as soon as somebody plays in it');
$alone = shown(2, ['map' => 'war_a', 'mode' => 0, 'chat' => [], 'players' => [$player('Low', ['kills' => 1, 'deaths' => 0]), $player('Worse', ['kills' => 5, 'deaths' => 9]), $player('Better', ['kills' => 5, 'deaths' => 2])]]);
same(['Players' => '3', 'Mode' => 'Deathmatch'], facts($alone), 'only the facts there are');
$order($alone, ['Better', 'Worse', 'Low'], 'by kills, then by deaths');
check(!str_contains($alone, '<h4>'), 'no teams, no headings');

// ---- what is not as it should be is not shown
$wrong = shown(2, ['max' => '16', 'mode' => 9, 'ends' => $ends * 1.5, 'next' => ['x'], 'score' => [1, 'x', 0, 0], 'players' => [$player('', []), 'x', $player('Only', ['team' => 9, 'kills' => -4, 'deaths' => 1])]] + $team);
same(['Players' => '1'], facts($wrong), 'wrong types and ranges');
check(str_contains($wrong, 'Only</a><span class="dim">playing</span>'), 'a player with wrong figures: only playing');
same(['Players' => '1', 'Mode' => 'Capture the Flag', 'Next map' => 'war_b'], facts(shown(2, ['ends' => time() - 5, 'score' => null, 'players' => [$player('A')]] + array_diff_key($team, ['max' => 1]))), 'a time that has passed is no time left');
foreach (['', 'nothing', '{"map":5,"players":[]}', '{"map":"x"}'] as $data) {
    $GLOBALS['live'] = ['sampled_at' => gmdate('Y-m-d H:i:s'), 'data' => $data, 'remaining' => 30];
    $bare = server_live_card(1);
    check(str_contains($bare, 'data-remaining="0"') && str_contains($bare, '203.0.113.5:23073') && !str_contains($bare, 'sl-body'), 'no sample: how to join, and no fresh data');
}

// ---- Climb
$climb = ['map' => 'climb_a', 'motion' => 1, 'mode' => 3, 'score' => [1, 0, 0, 0], 'chat' => [['n' => 5, 't' => time() - 8 * 86400, 'name' => 'Old', 'text' => 'too old'], ['n' => 6, 't' => time() - 60, 'name' => 'Eve <u>', 'text' => 'hi <i>', 'web' => 1]],
    'players' => [$player('Saver', ['status' => 'save']), $player('Looker', ['status' => 'spectating']), $player('Newcomer')]];
$html = shown(1, $climb);
same(['Players' => '3', 'Mode' => 'Climb'], facts($html), 'Climb: no score, its own name');
$order($html, ['<preview 1 climb_a><img', '</preview>', 'p=live', '>Live</a>', 'p=map', 'climb_a</a>', 'tier t3', '<stars>', 'run=77', '1:00.000', 'PURE', 'id=5', 'Champion &lt;i&gt;', 'Saver', 'SAVE', 'Newcomer', 'playing', 'Looker', 'spectating'], 'the map with its record, the players');
check(substr_count($html, 'p=live') === 1 && preg_match('~<a class="sl-live" href="[^"]*p=live[^"]*" aria-label="Live map" title="Live map"[^>]*>Live</a>~', $html) === 1, 'one way to the live map: the badge on the picture, with its name');
check(str_contains($html, '<a href="soldat://203.0.113.5:23073" title="Starts the game and joins this server"><strong class="mono">203.0.113.5:23073</strong></a>')
    && str_contains($html, 'data-copy-text="203.0.113.5:23073"'), 'the address starts the game, the button copies it');
check(preg_match('~<h2>Now on the server · <a href="[^"]*s=1[^"]*">~', shown(1, $climb, 30, 'several')) === 1 && !preg_match('~<h2>Now on the server · <a~', $html), 'beside other servers its name leads to its own page');
check(str_contains(shown(1, $climb, 30, 'several'), '<preview 1 climb_a><img') && str_contains(shown(1, $climb, -60), '<preview 1 climb_a><img'), 'the preview beside other servers, and of the last map known');
check(!str_contains($html, 'kills / deaths'), 'nobody counts kills there');
check(!str_contains($html, 'too old') && str_contains($html, '<li data-key="g6" class="from-web">') && str_contains($html, 'Eve &lt;u&gt;') && str_contains($html, 'hi &lt;i&gt;'), 'the lines of the last seven days, as text');
$new = shown(1, ['map' => 'climb_new', 'motion' => 0] + $climb);
check(str_contains($new, 'No PURE record yet') && !str_contains($new, 'p=live'), 'a new map; no live map without positions');
check(!str_contains(shown(3, $climb), 'p=live') && facts(shown(3, $climb))['Mode'] === 'Climb' && facts(shown(3, ['map' => 'war_a'] + $climb))['Mode'] === 'Capture the Flag', 'a server of both kinds: by the map');
$head = shown(1, $climb, 30, 'head');
check(str_contains($head, '<dl') && str_contains($head, '203.0.113.5:23073') && !str_contains($head, 'sl-body'), 'over the live map only the head');
check(!str_contains(shown(1, array_diff_key($climb, ['chat' => 1])), 'sl-chat'), 'no chat sent: no section');
$GLOBALS['admin'] = true;
check(str_contains(shown(1, array_diff_key($climb, ['chat' => 1])), 'WebLiveChat = 1') && !str_contains(shown(1, $climb), 'WebLiveChat'), 'an admin reads how to switch the chat on');
$GLOBALS['admin'] = false;
$old = live_chat_people(1, [['n' => 1, 't' => 1, 'name' => 'Before', 'text' => 'x', 'spec' => false], ['n' => 2, 't' => 1, 'name' => 'Nobody', 'text' => 'x', 'spec' => false]]);
same([9, null], [$old[0]['pid'] ?? null, $old[1]['pid'] ?? null], 'a line under an earlier name leads to the account that had it');
$GLOBALS['moderates'] = true;
$theirs = shown(1, $climb);
$GLOBALS['moderates'] = false;
$order($theirs, ['class="chat-hide-form"', '<csrf>', 'value="chat_hide"', 'name="line" value="g6.', '</ol></form>', '<form>'], 'the moderation takes a line off the website, beside the form that writes');
check(!str_contains($html, 'chat-hide'), 'nobody else sees that');

// ---- the last known state
$old = shown(1, $climb, -100);
check(str_contains($old, 'server-live is-stale') && str_contains($old, 'data-remaining="0"') && str_contains($old, 'No fresh data since <time'), 'since when it knows nothing new');
$order($old, ['class="sl-note" data-live-stale>', 'climb_a</a>', 'Saver', 'Eve'], 'marked, with everything of the last sample');
check(preg_match_all('/data-live-stale hidden|data-live-fresh>/', $old) === 0 && preg_match_all('/data-live-stale>|data-live-fresh hidden/', $html) === 0, 'what is of a fresh sample and what of an old one never stand together');

// ---- nobody plays
$empty = shown(2, ['players' => []] + $team);
$order($empty, ['Players', '>0<', 'Nobody is playing right now', 'Last seen here', 'Ann', '35 min', 'Bob &lt;b&gt;', '120 min', 'Cid'], 'who was there last');
check(!str_contains($empty, 'Hidden') && !str_contains($empty, 'Dan'), 'three of them, nobody who hides the activity');

// ---- a refresh changes only what is new (assets/app.js compares the keys)
$again = shown(2, $team);
$later = shown(2, ['score' => [5, 2, 0, 0], 'players' => array_slice($team['players'], 0, 3)] + $team);
foreach (['map', 'chat', 'form'] as $part) same($key($again, $part), $key($later, $part), "the same $part, the same key");
foreach (['facts', 'count', 'players'] as $part) check($key($again, $part) !== $key($later, $part), "another $part, another key");
$GLOBALS['live']['data'] = str_replace('"ends":' . $ends, '"ends":' . ($ends + 60), $GLOBALS['live']['data']);
check($key(server_live_card(2), 'facts') !== $key($later, 'facts'), 'the clock starts anew when the match ends at another time');
sleep(1);
$next = shown(2, $team);
check(preg_replace('/^.*data-live-left="(\d+)".*$/s', '$1', $next) !== preg_replace('/^.*data-live-left="(\d+)".*$/s', '$1', $again), 'a second later there is less time left');
same($key($again, 'facts'), $key($next, 'facts'), 'but the clock of the page runs on by itself');
echo "The card of a server OK\n";
