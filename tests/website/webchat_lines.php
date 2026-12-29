<?php
// php tests/website/webchat_lines.php: 7.8.0. The website's chat: a message wrapped at its words into the lines of the
// game (lib/webchat.php webchat_wrap; the same cases as assets/app.js in webchat_lines.cjs, webchat_wrap_cases.json),
// the room on a line after "[WWW] Name: ", the flood guard that counts the lines of the game against the whole server,
// and the messages only for the website merged with the game's chat by their time (lib/server_live.php).
declare(strict_types=1);

require __DIR__ . '/common.inc';
$GLOBALS['dir'] = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zs-webchat-' . getmypid();
@mkdir($GLOBALS['dir']);
function site_state_path(string $f): string { return $GLOBALS['dir'] . DIRECTORY_SEPARATOR . $f; }
function read_json_file(string $path, array $default = [], int $depth = 64): array
{
    return is_file($path) && is_array($v = json_decode((string) file_get_contents($path), true)) ? $v : $default;
}
function write_site_file(string $name, string $data): void { file_put_contents(site_state_path($name), $data); }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function t(string $k, ...$a): string { return $k; }
function site_icon(string $k): string { return ''; }
// APCu as the website has it (the CLI has none): webchat_recent keeps what a server has there
$GLOBALS['apcu'] = [];
function apcu_enabled(): bool { return true; }
function apcu_fetch(string $k, &$found = null) { $found = array_key_exists($k, $GLOBALS['apcu']); return $found ? $GLOBALS['apcu'][$k] : false; }
function apcu_store(string $k, $v, int $ttl = 0): bool { $GLOBALS['apcu'][$k] = $v; return true; }
function apcu_delete(string $k): bool { unset($GLOBALS['apcu'][$k]); return true; }
function cfg(string $k, $default = null) { return $default; }
const ZS_ROOT = __DIR__;
require __DIR__ . '/../../website/lib/webchat.php';
require __DIR__ . '/../../website/lib/server_live.php';

try {
    // the settings first: webchat_settings keeps what it read for the rest of the request
    write_site_file('webchat.json', json_encode(['on' => true, 'gap' => 2, 'minute' => 20, 'server_minute' => 5, 'width' => 160]));

    // ---- the lines of the game: the words whole where they fit, the same as the script of the page
    $cases = json_decode((string) file_get_contents(__DIR__ . '/webchat_wrap_cases.json'), true, 8, JSON_THROW_ON_ERROR);
    foreach ($cases['wrap'] as [$text, $room, $lines]) {
        check(webchat_wrap($text, $room) === $lines, 'wrapped in ' . $room . ': ' . json_encode($text, JSON_UNESCAPED_UNICODE));
    }
    foreach ($cases['clean'] as [$typed, $taken]) {
        check(ltrim(webchat_clean($typed, WEBCHAT_MAX), '/!^ ') === $taken, 'cleaned: ' . json_encode($typed, JSON_UNESCAPED_UNICODE));
    }
    // the room after "[WWW] Name: " (15 letters for Player1) in a line of 160, never less than 10
    check(webchat_line_room('Player1') === 145, 'the room on a line of 160 after "[WWW] Player1: "');
    check(webchat_line_room(str_repeat('ż', 24)) === 160 - 32, 'a name of 24 letters, counted in letters, not bytes');
    // the example of the request: three lines of 145 letters take 435 letters at most, a fourth line is refused
    $long = trim(str_repeat('słowo ', 80));
    $lines = webchat_wrap($long, webchat_line_room('Player1'));
    check(count($lines) > WEBCHAT_GAME_LINES && max(array_map('mb_strlen', $lines)) <= 145, 'a long message: more than three lines, none longer than the room');
    check(implode(' ', $lines) === $long, 'the lines joined with spaces give the message back');

    // ---- the flood guard: the whole server counts the lines of the game (5 a minute here); a player counts messages
    check(webchat_admit(1, 'ann', 'first message', 3) === null, 'a message of three lines goes');
    $wait = webchat_admit(1, 'bob', 'second message', 3);
    check(is_int($wait) && $wait > 0, 'three more lines would pass the five of the server: wait (' . var_export($wait, true) . ')');
    check(webchat_admit(1, 'bob', 'second message', 2) === null, 'two lines still fit');
    check(webchat_admit(1, 'cid', 'third', 1) > 0, 'the server is full for the minute');
    check(webchat_admit(2, 'cid', 'third', 1) === null, 'another server counts on its own');
    $state = read_json_file(site_state_path('webchat-1.json'));
    check(array_column($state['lines'], 'n') === [3, 2], 'the lines of each message are kept with it');
    check(webchat_admit(3, 'dan', 'too many lines', 99) === null, 'a weight above the limit of the server counts as the whole limit');

    // words that went only to the website may go once more to the game; the same way twice is a repeat
    $later = static function (): void {   // a quarter of a minute goes by
        $state = read_json_file(site_state_path('webchat-4.json'));
        foreach (['lines', 'said'] as $part) foreach ($state[$part] as $k => $row) $state[$part][$k]['t'] = $row['t'] - 15;
        write_site_file('webchat-4.json', json_encode($state, JSON_THROW_ON_ERROR));
    };
    check(webchat_admit(4, 'eve', 'anybody here?', 1, false) === null, 'a message only for the website goes');
    $later();
    check(webchat_admit(4, 'eve', 'anybody here?', 1, true) === null, 'the same words then go to the game');
    $later();
    check(webchat_admit(4, 'eve', 'anybody here?', 1, true) === -1, 'a second time to the game they are a repeat');

    // ---- the live chat: the game's lines and the messages only for the website, by time, the newest 50
    $game = [['n' => 1, 't' => 100, 'name' => 'A', 'text' => 'one', 'spec' => false, 'web' => false],
        ['n' => 2, 't' => 110, 'name' => 'B', 'text' => 'two', 'spec' => false, 'web' => true, 'wid' => 'abcdef12']];
    $web = [['id' => 7, 'at' => 105, 'name' => 'W', 'text' => 'site <b>'], ['id' => 8, 'at' => 110, 'name' => 'W', 'text' => 'site two']];
    $merged = live_chat_merge($game, $web);
    check(array_map(static fn(array $l) => $l['n'] ?? 'w' . $l['id'], $merged) === [1, 'w7', 2, 'w8'], 'by time; in the same second the game\'s line first');
    check($merged[1]['site'] === true && $merged[1]['web'] === true && $merged[1]['t'] === 105, 'a message of the website: its badge and its mark');
    check(live_chat_merge($game, []) === $game, 'no messages of the website: the game\'s chat as it is');
    $many = [];
    for ($i = 1; $i <= 40; $i++) $many[] = ['n' => $i, 't' => 1000 + $i, 'name' => 'g', 'text' => 'g', 'spec' => false, 'web' => false];
    $web = [];
    for ($i = 1; $i <= 20; $i++) $web[] = ['id' => $i, 'at' => 1000 + 2 * $i, 'name' => 'w', 'text' => 'w'];
    $merged = live_chat_merge($many, $web);
    check(count($merged) === 50 && (end($merged)['id'] ?? 0) === 20 && reset($merged)['t'] === 1008, 'the newest 50 of both (the ten oldest out)');
    $html = live_chat_html(live_chat_merge($game, [['id' => 7, 'at' => 105, 'name' => 'W', 'text' => 'site <b>']]));
    check(str_contains($html, 'data-wid="abcdef12"') && str_contains($html, 'class="from-web web-only"') && str_contains($html, '(webchat_site_mark)'),
        'the card: the job of a message the game said, the mark of a message only for the website');
    check(str_contains($html, 'site &lt;b&gt;') && !str_contains($html, '<b>'), 'the text of the website escaped');
    // a line of the game: its job only as 8 small hex digits
    $sample = ['chat' => [['n' => 3, 't' => time(), 'name' => 'X', 'text' => str_repeat('a', 700), 'web' => 1, 'wid' => 'ABCDEF12'],
        ['n' => 4, 't' => time(), 'name' => 'Y', 'text' => 'ok', 'web' => 1, 'wid' => '0123abcd']]];
    $lines = live_chat_lines($sample, 1);
    check(!isset($lines[0]['wid']) && $lines[1]['wid'] === '0123abcd', 'a job of other characters is left out');
    check(mb_strlen($lines[0]['text']) === 600, 'a message of three lines of the game is kept up to 600 letters');

    // ---- a line the moderation took off the website: known by its number and its time, for as long as a line is shown
    $now = time();
    $talk = ['chat' => [['n' => 1, 't' => $now - 90, 'name' => 'A', 'text' => 'one'], ['n' => 2, 't' => $now - 80, 'name' => 'B', 'text' => 'two'], ['n' => 1, 't' => $now - 5, 'name' => 'C', 'text' => 'after a new start']]];
    write_site_file('chat-hidden-1.json', json_encode(['7.' . ($now - 8 * 86400) => $now, '8.' . ($now - 6 * 86400) => $now, '9.' . $now => 'x']));
    live_chat_hide(1, 1, $now - 90);
    check(array_column(live_chat_lines($talk, 1), 'text') === ['two', 'after a new start'], 'the line is gone, another one of the same number stays');
    check(count(live_chat_lines($talk, 2)) === 3, 'only on the server it was taken off');
    check(array_keys(live_chat_hidden(1)) === ['8.' . ($now - 6 * 86400), '1.' . ($now - 90)], 'a mark goes when its line is too old to be shown');
    check(live_chat_lines(['chat' => [['n' => 4, 't' => $now - 8 * 86400, 'name' => 'A', 'text' => 'old'], ['n' => 5, 'name' => 'A', 'text' => 'no time']]], 1) === [['n' => 5, 't' => 0, 'name' => 'A', 'text' => 'no time', 'spec' => false, 'web' => false]],
        'a line is shown for seven days');
    $button = live_chat_html(live_chat_merge([$game[0]], [['id' => 7, 'at' => 105, 'name' => 'W', 'text' => 'site']]), 'Take <it> off');
    check(str_contains($button, 'name="line" value="g1.100" title="Take &lt;it&gt; off"') && str_contains($button, 'name="line" value="w7"') && !str_contains($html, '<button'), 'the buttons of the moderation name their lines');

    // ---- every open live map asks four times a second: a kept answer comes from APCu before any check of the tables
    // (the community's functions are not loaded here: a call to them would end in [])
    $kept = [['id' => 5, 'at' => 100, 'name' => 'W', 'text' => 'kept']];
    $GLOBALS['apcu'][webchat_recent_key(1)] = $kept;
    check(webchat_recent(1) === $kept, 'the messages of the website come from APCu without the database');
    webchat_recent_forget(1);
    check(!isset($GLOBALS['apcu'][webchat_recent_key(1)]), 'a new message forgets them');
    check(webchat_recent_key(1) !== webchat_recent_key(2), 'one key a server');
    echo "Web chat lines OK\n";
} finally {
    foreach (glob($GLOBALS['dir'] . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
    @rmdir($GLOBALS['dir']);
}
