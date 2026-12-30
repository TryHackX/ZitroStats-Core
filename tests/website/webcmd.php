<?php
// php tests/website/webcmd.php: 7.31.0. The commands of the game typed in the chat of the website (lib/webcmd.php): which
// text is a command and whose, what never leaves the website (passwords, commands of others), the request for the worker, the
// answer that comes back to the one who asked, the line of a public command and how long it stays, another page of it, the
// pauses, what a player hides, the words, players and maps offered behind a name (lib/webcmd_offer.php), and the Polish words
// for every command of the library. Runs itself once for each kind of visitor.
declare(strict_types=1);

require __DIR__ . '/moderation.inc';
const PLAYER_STEAM_BASE = '76561197960265728';
const ZS_WEB_VERSION = 'test';
foreach (['webchat', 'server_live', 'profile_hide', 'profile_links', 'webcmd_words', 'webcmd', 'webcmd_offer'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';
function csrf_ok(): bool { return $GLOBALS['csrf'] ?? true; }

$as = $argv[1] ?? '';
$rights = isset($argv[2]) ? array_fill_keys(explode(',', $argv[2]), true) : [];
moderation_site($as === '' ? 'member' : $as, $rights + ['show_stats' => true]);
db()->exec('ALTER TABLE zs_players ADD COLUMN site_steam TEXT');
db()->exec('ALTER TABLE zs_players ADD COLUMN last_seen TEXT');
$box = sys_get_temp_dir() . '/zs-commands-' . bin2hex(random_bytes(6));
foreach (['', '/inbox', '/commands'] as $folder) mkdir($box . $folder);
register_shutdown_function(static function () use ($box): void {
    foreach (['/inbox', '/commands', ''] as $folder) {
        foreach (glob($box . $folder . '/*') as $file) if (is_file($file)) unlink($file);
        rmdir($box . $folder);
    }
});
$GLOBALS['cfg'] = ['rotation_dirs' => [1 => $box]];
write_site_file('webchat.json', json_encode(['on' => true]));

// ---- the lists as the scripts of the game write them, with rows that are none
$zs = [['n' => ['top', 'toplist'], 'u' => '!top [pg|p|m]', 'w' => 'the best players by points; with a name: around that player', 't' => 'top', 'k' => 'p'],
    ['n' => ['stats'], 'u' => '!stats [p]', 'w' => 'x', 't' => 'stats', 'k' => 'p'], ['n' => ['bal'], 'u' => '!bal', 'w' => 'the teams', 't' => 'team', 'k' => 'p'],
    ['n' => ['bal'], 'u' => '/bal', 'w' => 'even the teams out', 't' => 'admin', 'k' => 'a'], ['n' => ['v'], 'u' => '!v', 'w' => 'the clock', 't' => 'run', 'k' => 'g'],
    ['n' => ['players'], 'u' => '/players', 'w' => 'who is on the server: slot, team, kills, account', 't' => 'game', 'k' => 's'],
    ['n' => ['kick'], 'u' => '/kick p*', 'w' => 'throw a player out of the server', 't' => 'game', 'k' => 's'],
    ['n' => ['map'], 'u' => '/map map*', 'w' => 'change the map now', 't' => 'game', 'k' => 's'],
    ['n' => ['removeolderthan'], 'u' => '/removeolderthan d*', 'w' => 'x', 't' => 'reset', 'k' => 'x'], ['n' => ['zs_next'], 'u' => '/zs_next', 'w' => 'x', 't' => 'page', 'k' => 'q'],
    ['n' => ['Bad Name'], 'u' => '', 'w' => '', 'k' => 'p'], ['n' => 'text', 'u' => '', 'w' => '', 'k' => 'p'], ['n' => ['odd'], 'u' => '', 'w' => '', 'k' => '?'], 'text'];
$af = [['n' => ['visits'], 'u' => 'visits [range]', 'w' => 'your visits: when, how long, from where', 't' => 'antifake', 'k' => 'q'],
    ['n' => ['top'], 'u' => 'top', 'w' => 'not this one', 't' => 'antifake', 'k' => 'q']];
// one with words for its arguments
$zs[] = ['n' => ['topby'], 'u' => '!topby m* [pg]', 'w' => 'x', 't' => 'top', 'k' => 'p', 's' => 'players'];
file_put_contents($box . '/webcmd-zs.json', json_encode(['v' => 1, 'script' => 'zs', 'level' => 2, 'paging' => true, 'commands' => $zs, 'sets' => ['players' => ['kills', 'deaths', 'two words', 5], 'w' => ['ak74'], 'maps' => 'text']]));
file_put_contents($box . '/webcmd-af.json', json_encode(['v' => 1, 'script' => 'af', 'level' => 1, 'commands' => $af, 'sets' => ['range' => ['7d', '30d']]]));

// a command of the visitor: [the HTTP code, its state or message, the request the worker gets (null: none)]
$type = static function (string $text, string $whose = 'player', array $more = []) use ($box): array {
    @unlink(site_state_path('webcmd-1.json'));
    foreach (glob($box . '/commands/*') as $old) unlink($old);
    $_POST = ['text' => $text, 'as' => $whose, 'csrf' => 'x'] + $more;
    [$code, $out] = webcmd_post(1);
    $file = glob($box . '/commands/*.json')[0] ?? null;
    return [$code, $out['message'] ?? (isset($out['job']) ? 'sent' : ''), $file === null ? null : json_decode((string) file_get_contents($file), true) + ['id' => basename($file, '.json')]];
};
// what the game answers to the request $job
$reply = static function (array $job, array $answer) use ($box): void {
    unlink($box . '/commands/' . $job['id'] . '.json');
    file_put_contents($box . '/commands/' . $job['id'] . '.out', json_encode($answer + ['v' => 1, 'state' => 'ok', 'page' => 0, 'pages' => 0, 'who' => [], 'cut' => false,
        'lines' => [['ff8000', '=== Top ==='], ['ffffff', '1  Major    1000']], 'ctx' => $job['ctx']]));
};

if ($as === 'guest') {
    same([401, t('webchat_signin'), null], $type('!top'), 'nobody is signed in');
    same('', webcmd_attributes(1), 'the field knows nothing of the commands');
    echo "guest OK\n";
    exit;
}
if ($as === 'other') {
    // muted in the chat: no command either, until the time is over
    q('UPDATE zs_web_members SET chat_until=? WHERE id=4', [time() + 600]);
    [$code, $said, $job] = $type('/stats');
    same([403, true, null], [$code, str_starts_with($said, t('chat_muted_until', community_date(time() + 600))), $job], 'a mute of the chat holds for the commands too');
    echo "muted OK\n";
    exit;
}
if ($as === 'admin') {
    // an admin of the panel without an account of the game
    [$code, $said, $job] = $type('/kick Frog', 'admin');
    same([200, 'sent', 'zs', '/kick Frog', 'root', 0, true, false], [$code, $said, $job['to'], $job['text'], $job['name'], $job['viewer'], $job['admin'], $job['mod']], 'the name for the log of the game');
    same([422, t('cmd_panel'), null], $type('/removeolderthan 5', 'admin'), 'what deletes stays in the panel');
    [, , $job] = $type('!top', 'player');
    same([false, true], [$job['ctx']['public'], $job['admin'] === false], 'without an account nothing is said to everybody');
    same('a', webcmd_find(1, 'bal', true)[1]['k'], '/bal of an admin is another one than the one of a player');
    $offer = webcmd_offer(1)['commands'];
    same(['top', 'stats', 'bal', 'bal', 'v', 'players', 'kick', 'map', 'removeolderthan', 'zs_next', 'topby', 'visits'], array_map(static fn(array $c): string => $c['n'][0], $offer), 'the hints: every command once');
    check(str_contains(webcmd_attributes(1), 'data-cmd-admin="1"') && str_contains(webcmd_attributes(1), 'data-cmd-private="1"'), 'the field of an admin');
    echo "admin OK\n";
    exit;
}
if ($as === 'moderator') {
    if (!$rights) {
        same([403, t('cmd_admin'), null], $type('/players', 'admin'), 'a moderator has no command of the admins by default');
        check(!str_contains(webcmd_attributes(1), 'data-cmd-admin') && !in_array('kick', array_merge(...array_column(webcmd_offer(1)['commands'], 'n')), true), 'nor sees one');
        echo "moderator OK\n";
        exit;
    }
    [$code, , $job] = $type('/kick Frog', 'admin');
    same([200, true, true, 'Mod (mod)'], [$code, $job['admin'], $job['mod'], $job['name']], 'the right to throw out: a moderator\'s, for the game to hold');
    same([['action' => 'command', 'detail' => '/kick Frog']], rows('SELECT action, detail FROM zs_web_moderation_log'), 'the log of the moderation has it');
    same([403, t('cmd_admin'), null], $type('/map ctf_Run', 'admin'), 'and nothing else');
    same([403, t('cmd_admin'), null], $type('/bal', 'admin'), 'no command of the admins of ZitroStats');
    [, , $job] = $type('/stats', 'admin');
    same(false, $job['admin'], 'a player\'s command runs as a player\'s');
    same(['top', 'stats', 'bal', 'v', 'players', 'kick', 'zs_next', 'topby', 'visits'], array_map(static fn(array $c): string => $c['n'][0], webcmd_offer(1)['commands']), 'the hints know the right');
    check(str_contains(webcmd_attributes(1), 'data-cmd-admin="mod"'), 'the field of a moderator');
    echo "moderator with a right OK\n";
    exit;
}

// ---- a text that is a command
foreach (['!top' => ['!', 'top', ''], '/Stats  Major ' => ['/', 'stats', 'Major'], '! top 2' => ['!', 'top', '2'], '//login x y' => ['/', 'login', 'x y'], '!mapa_2 a b' => ['!', 'mapa_2', 'a b'],
    'top' => null, '!' => null, '/ ' => null, 'a !top' => null] as $text => $parts) same($parts, webcmd_parse((string) $text), 'the parts of ' . $text);
same([['zs', 'af'], 11, 2], [array_keys(webcmd_lists(1)), count(webcmd_lists(1)['zs']['commands']), count(webcmd_lists(1)['af']['commands'])], 'the rows that are commands');
same([['players' => ['kills', 'deaths'], 'w' => ['ak74']], true, false], [webcmd_lists(1)['zs']['sets'], webcmd_lists(1)['zs']['paging'], webcmd_lists(1)['af']['paging']], 'the words of the arguments, without what is none; whether a page can be asked for');
same([], webcmd_lists(2), 'a server without the exchange has none');
same(['zs', 'p'], [webcmd_find(1, 'top', false)[0], webcmd_find(1, 'bal', false)[1]['k']], 'a name both scripts have belongs to ZitroStats; !bal is the one of a player');

// ---- what never leaves the website
foreach (['/login secret1', '!LOGIN secret1', '/ yes secret1', '//changepass a b', '/zs_setpass Major x'] as $text) same([422, t('cmd_secret'), null], $type($text), 'a password stays here: ' . strtok($text, ' '));
same([422, t('cmd_game', '!v'), null], $type('!v'), 'only in the game');
same([404, t('cmd_unknown', '/nothing'), null], $type('/nothing 1'), 'no such command');
same([422, t('cmd_empty'), null], $type('!'), 'nothing after the sign');
same([[403, t('cmd_admin'), null], [403, t('cmd_admin'), null], [403, t('cmd_admin'), null]], [$type('/kick Frog'), $type('/kick Frog', 'admin'), $type('/removeolderthan 3')], 'what is an admin\'s');
$GLOBALS['csrf'] = false;
same(403, $type('!top')[0], 'a form of another page');
$GLOBALS['csrf'] = true;

// ---- a public command: the request, its answer, its line in the chat
[$code, $said, $job] = $type("!top\u{200b}  2");
$key = substr(community_owner('steam:3'), 0, 32);
same([200, 'sent', 'zs', '!top 2', 'Player', $key, 30, false], [$code, $said, $job['to'], $job['text'], $job['name'], $job['key'], $job['viewer'], $job['admin']], 'the request for the worker');
same(['by' => $key, 'to' => 'zs', 'text' => '!top 2', 'public' => true, 'admin' => false, 'name' => 'top', 'topic' => 'top'], $job['ctx'], 'what the website notes for itself');
same([200, ['wait' => true]], webcmd_poll(1, $job['id'], false), 'no answer yet');
$reply($job, ['page' => 2, 'pages' => 5, 'lines' => [['ff8000', "=== Top\u{2028} ==="], ['red', '1  Major    1000  '], 'text', ['ffffff', 5]]]);
$stranger = json_decode((string) file_get_contents($box . '/commands/' . $job['id'] . '.out'), true);
same(null, webcmd_take(1, $job['id'], ['key' => str_repeat('0', 32)] + webcmd_person(1, false)), 'nobody else gets it');
[$code, $out] = webcmd_poll(1, $job['id'], false);
$a = $out['answer'];
same([200, 'ok', 'zs', 2, 5, [['ff8000', '=== Top  ==='], ['ffffff', '1  Major    1000']]], [$code, $a['state'], $a['to'], $a['page'], $a['pages'], $a['lines']], 'the answer, its colours and columns; a line that is none left out');
check(!is_file($box . '/commands/' . $job['id'] . '.out') && $a['line'] > 0, 'it is taken away, and the chat has its line');
$line = row('SELECT server_id, name, text, game, HEX(owner) AS owner FROM zs_web_chat_lines WHERE id=?', [$a['line']]);
same([1, 'Player', '!top 2', 0, strtoupper(community_owner('steam:3'))], [(int) $line['server_id'], $line['name'], $line['text'], (int) $line['game'], strtoupper($line['owner'])], 'the line of the chat');
$shared = webcmd_shared(1, $a['line']);
same(['!top 2', 'Player', 2, 5, $a['lines']], [$shared['text'], $shared['name'], $shared['page'], $shared['pages'], $shared['lines']], 'everybody can open the answer');
same(null, webcmd_shared(2, $a['line']), 'on its own server only');
// another page of it for one reader: the same command about the same player, and nothing new in the chat
[$code, , $job] = $type('/stats', 'player', ['line' => (string) $a['line'], 'page' => '4']);
same([200, '/top 2', 4, 30, false, false], [$code, $job['text'], $job['page'], $job['viewer'], $job['admin'], $job['ctx']['public']], 'page 4 of the public answer');
q('UPDATE zs_web_chat_lines SET answer=REPLACE(answer, \'"viewer":30\', \'"viewer":77\') WHERE id=?', [$a['line']]);
same(77, $type('', 'player', ['line' => (string) $a['line'], 'page' => '1'])[2]['viewer'], 'about the one who asked it, not about the reader');
same([404, t('cmd_gone'), null], $type('', 'player', ['line' => (string) ($a['line'] + 1), 'page' => '1']), 'a line that is none');
same([5, 0, 0], array_map(static fn(string $page): int => $type('/top', 'player', ['page' => $page])[2]['page'], ['5', '-3', 'x']), 'the page of one\'s own command');
q('UPDATE zs_web_chat_lines SET at=? WHERE id=?', [time() - WEBCMD_SHOWN - 5, $a['line']]);
same(null, webcmd_shared(1, $a['line']), 'an hour later it is gone from the chat');
webcmd_gc();
same(1, (int) val('SELECT COUNT(*) FROM zs_web_chat_lines'), 'its row stays for the moderation');
q('UPDATE zs_web_chat_lines SET at=? WHERE id=?', [time() - WEBCMD_KEEP - 5, $a['line']]);
q("INSERT INTO zs_web_chat_lines (server_id, owner, name, text, at, game) VALUES (1, UNHEX(?), 'Player', 'a message', ?, 0)", [community_owner('steam:3'), time() - WEBCMD_KEEP - 5]);
webcmd_gc();
same(['a message'], array_column(rows('SELECT text FROM zs_web_chat_lines'), 'text'), 'and goes after a day; a message of the chat keeps its own time');

// ---- a private one leaves nothing here; AntiFake is always private
foreach (['/stats Other' => 'zs', '!visits 7d' => 'af'] as $text => $script) {
    [, , $job] = $type($text);
    same([$script, false], [$job['to'], $job['ctx']['public']], "$text is for the one who asks");
    $reply($job, []);
    check(!isset(webcmd_poll(1, $job['id'], false)[1]['answer']['line']), "$text: no line in the chat");
}
// what a player hides on the website: not for others, still for themselves, and only where the command shows it
foreach ([30, 40] as $pid) {
    q('UPDATE zs_players SET site_steam=? WHERE server_id=1 AND profile_id=?', ['S' . $pid, $pid]);
    q('INSERT INTO zs_web_member_privacy (owner, hidden, updated) VALUES (UNHEX(?), ?, 1)', [community_owner('steam:' . community_steam_id64('S' . $pid)), 'stats']);
}
foreach ([['/stats Other', 40, 'hidden'], ['/stats', 30, 'ok'], ['!top 3', 40, 'ok']] as [$text, $shown, $state]) {
    [, , $job] = $type($text);
    $reply($job, ['who' => [$shown]]);
    $a = webcmd_poll(1, $job['id'], false)[1]['answer'];
    same([$state, $state === 'ok'], [$a['state'], isset($a['lines'])], "$text while somebody hides the statistics");
}
// what kept the game from answering, in words
foreach (['off' => t('cmd_off'), 'none' => t('cmd_none'), 'timeout' => t('cmd_timeout'), 'odd' => t('cmd_failed')] as $state => $words) {
    [, , $job] = $type('/stats');
    $reply($job, ['state' => $state]);
    same($words, webcmd_poll(1, $job['id'], false)[1]['answer']['message'], "the state $state");
}

// ---- the pauses: one second between two commands, none before the next page of a list
@unlink(site_state_path('webcmd-1.json'));
same([0, 1, 0], [webcmd_wait(1, 'k', false), webcmd_wait(1, 'k', false), webcmd_wait(1, 'k', false, true)], 'a second between two commands, the next page at once');
same(0, webcmd_wait(1, 'other', false), 'everybody has their own');
$many = static fn(int $n, int $public): string => json_encode(array_fill(0, $n, [microtime(true) - 10, 'k', $public]));
write_site_file('webcmd-1.json', $many(WEBCMD_LIMITS['minute'], 0));
check(($wait = webcmd_wait(1, 'k', false, true)) > 40 && $wait <= 50, 'the commands of a person in a minute');
write_site_file('webcmd-1.json', $many(WEBCMD_LIMITS['public'], 1));
check(webcmd_wait(1, 'k', true) > 40 && webcmd_wait(1, 'k', false) === 0, 'those for everybody are fewer');
write_site_file('webcmd-1.json', $many(WEBCMD_LIMITS['server'], 0));
check(webcmd_wait(1, 'other', false) > 40, 'the commands of the whole server');

// ---- the words behind the name of a command
$slots = static fn(string $usage, string $set = '', string $script = 'zs', string $kind = 'p', string $name = 'x'): array => webcmd_slots(['n' => [$name], 'u' => $usage, 'k' => $kind, 's' => $set], $script);
same([], $slots('!bal'), 'a command without arguments');
same([['g' => 0, 'r' => 1, 'm' => 5, 's' => ['zs.players']], ['n' => 1, 'g' => 1]], $slots('!topby m* [pg]', 'players'), 'a column, then a page');
same([1, 'player', 5, ['zs.players'], false], [($s = $slots('!top [pg|p|m]', 'players')[0])['n'], $s['f'], $s['m'], $s['s'], isset($s['r'])], 'one of three, or none');
same(['map', ['on', 'off'], 0], [($s = $slots('/x [map on|off]'))[0]['f'], $s[1]['w'], $s[1]['g']], 'two arguments in one pair of brackets');
same([['online', 1], [['site.time'], 1], [1, 0]], [[($s = $slots('/ban p* time* [why]', '', 'zs', 's'))[0]['f'], $s[0]['r']], [$s[1]['s'], $s[1]['r']], [$s[2]['x'], $s[2]['r'] ?? 0]], 'a player who is there, a time, a reason');
same([['0', '1', '2', '3', '4', '5', '6'], ['zs.topic'], ['zs.w']], [$slots('/climb_tier map* 0-6*')[1]['w'], $slots('!zitro [t|pg|all]', '', 'zs', 'p', 'zitro')[0]['s'], $slots('!x w* [p]')[0]['s']], 'digits, topics, weapons');
same([['site.which'], 'player', ['af.values']], [($s = $slots('checkd <n|s|h|i> <name/#id> [sort]', 'values', 'af'))[0]['s'], $s[1]['f'], $s[2]['s']], 'the arguments of AntiFake');
same([['af.range'], 'player', ['strong', 'top']], [$slots('visits [name/#id] [range]', '', 'af')[1]['s'], ($s = $slots('alts [name/#id|strong|top]', '', 'af'))[0]['f'], $s[0]['w']], 'its ranges and its own words');
$offer = webcmd_offer(1);
$row = array_column($offer['commands'], null, 'u')[webcmd_usage('!topby m* [pg]')];
same([['zs.players' => ['kills', 'deaths'], 'af.range' => ['7d', '30d']], 2, ['zs.players'], false], [$offer['sets'], count($row['a']), $row['a'][0]['s'], isset($row['af'])], 'the hints carry the words their commands name');
same(['data-cmd-pages="zs"', false], [preg_match('/data-cmd-pages="[^"]*"/', webcmd_attributes(1), $m) ? $m[0] : '', str_contains(webcmd_attributes(1), 'data-cmd-admin')], 'the script that takes a page');

// ---- the players and the maps for the word being typed
$found = static fn(string $what, string $q, string $script = 'zs'): array => array_map(static fn(array $f): string => $f['v'] . '=' . $f['w'], webcmd_suggest(1, $what, $q, $script, false));
$names = array_column(rows('SELECT profile_id, name FROM zs_players WHERE server_id=1'), 'name', 'profile_id');
check(count($names) > 2 && in_array('Other', $names, true), 'the players of the test');
same(['Other=Other'], $found('player', 'oth'), 'by the beginning of a name, letter case aside');
same(['#40=Other'], $found('player', '#40'), 'by the number of the account');
q('UPDATE zs_players SET name=? WHERE server_id=1 AND profile_id=30', ['Two Words']);
same(['#30=Two Words'], $found('player', 'words'), 'a name with a space goes in as the number of the account');
same(['"Two Words"=Two Words'], $found('player', 'words', 'af'), 'for AntiFake in quotes: its accounts have other numbers');
q('UPDATE zs_players SET name=? WHERE server_id=1 AND profile_id=30', ['Other']);
$two = $found('player', 'other');
sort($two);
same(['#30=Other', '#40=Other'], $two, 'two of one name are told apart by their numbers');
q('UPDATE zs_players SET name=? WHERE server_id=1 AND profile_id=30', ['kills']);
same(['#30=kills'], $found('player', 'kills'), 'a name that is a word of the commands as well');
same([[], [], []], [$found('player', '%'), $found('online', 'oth'), $found('account', 'oth')], 'no wildcard; nobody is on the server; the numbers of AntiFake are for admins');

// ---- the words
same(['<sort by> [page]', '[page|player|sort by]', '[range]', ''], [webcmd_usage('!topby m* [pg]'), webcmd_usage('!top [pg|p|m]'), webcmd_usage('visits [range]'), webcmd_usage('!bal')], 'the arguments written out');
$GLOBALS['ZS_LANG'] = 'pl';
same(['<według> [strona]', '[zakres]', 'Najlepsi gracze według punktów; z nickiem: okolice tego gracza', 'Nowa komenda'], [webcmd_usage('!topby m* [pg]'), webcmd_usage('visits [range]'),
    webcmd_words('the best players by points; with a name: around that player'), webcmd_words('nowa komenda')], 'in Polish; a sentence nobody translated stays');
// every sentence of the library (source_dll/zs_help.pas) has its Polish
$help = (string) file_get_contents(dirname(__DIR__, 2) . '/source_dll/zs_help.pas');
$text = "'((?:[^'\r\n]|'')*)'";
preg_match_all("~^  Cmd\\(ct\\w+,\\s*$text,\\s*$text~m", $help, $cmd);
preg_match_all("~^  Elsewhere\\(\\[[^\\]]*\\],\\s*$text,\\s*$text~m", $help, $other);
preg_match_all("~\\(Use: $text; What: $text\\)~", $help, $server);
$plain = static fn(string $s): string => str_replace(["''", '<key>'], ["'", ''], $s);
$all = [];
foreach ([[$cmd[1], $cmd[2]], [$other[1], $other[2]], [$server[1], $server[2]]] as [$uses, $whats]) foreach ($uses as $i => $use) {
    // a command of an account is typed in the game alone: the website never lists it
    if (!in_array(ltrim((string) strtok($use, ' '), '!/'), WEBCMD_SECRET, true)) $all[$plain($whats[$i])] = $use;
}
unset($all['']);
check(count($all) > 150, 'the table of the library is read: ' . count($all));
same([], array_diff_key($all, webcmd_sentences()), 'every one of its sentences is translated');
$words = (string) file_get_contents(ZS_ROOT . '/lib/webcmd_words.php');
preg_match_all("~^\\s*$text\\s*=>~m", substr($words, (int) strpos($words, 'function webcmd_sentences')), $keys);
same([], array_keys(array_filter(array_count_values($keys[1]), static fn(int $n): bool => $n > 1)), 'none of them twice');

foreach ([['guest'], ['other'], ['admin'], ['moderator'], ['moderator', 'mod_cmd_kick']] as $run) check(str_contains(moderation_as(__FILE__, ...$run), 'OK'), 'as ' . implode(' ', $run));
echo "The commands of the game OK\n";
