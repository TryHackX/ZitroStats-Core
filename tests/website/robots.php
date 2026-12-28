<?php
// php tests/website/robots.php: robots.txt leaves the pages of maps, players and runs to the search engines and keeps every
// robot off the data of the scripts and the same lists with another filter, order or language; robots are told from
// browsers by the User-Agent.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/servers.php';

$_SERVER['SCRIPT_NAME'] = '/index.php';
$GLOBALS['ZS_CFG'] = ['servers' => [1 => 'Climb', 2 => 'RSCS'], 'server_registry_file' => __DIR__ . '/none.json'];
function read_json_file(string $path, array $default = [], int $depth = 64): array { return $default; }
function cfg(string $key, $default = null) { return $GLOBALS['ZS_CFG'][$key] ?? $default; }

// the rules of a robot: [allowed, pattern]; robots named one after another share the rules below them
$groups = [];
$names = [];
$ruled = true;
foreach (explode("\n", aft_source(__DIR__ . '/../../website/robots.txt')) as $line) {
    $line = trim(explode('#', $line)[0]);
    if ($line === '') continue;
    [$key, $value] = array_map('trim', explode(':', $line, 2));
    if ($key === 'User-agent') {
        if ($ruled) $names = [];
        $ruled = false;
        $names[] = $value;
        $groups[$value] = [];
        continue;
    }
    $ruled = true;
    check(in_array($key, ['Allow', 'Disallow', 'Crawl-delay'], true), "a rule robots know: $line");
    foreach ($names as $name) if ($key !== 'Crawl-delay') $groups[$name][] = [$key === 'Allow', $value];
}
// as the search engines read them: of the patterns that fit the longest one decides
function open_to(array $rules, string $address): bool
{
    $longest = -1;
    $open = true;
    foreach ($rules as [$allow, $pattern]) {
        if (!preg_match('~^' . str_replace('\*', '.*', preg_quote($pattern, '~')) . '~', $address)) continue;
        if (strlen($pattern) > $longest || (strlen($pattern) === $longest && $allow)) [$longest, $open] = [strlen($pattern), $allow];
    }
    return $open;
}

$everybody = $groups['*'];
foreach (['/', '/index.php', '/assets/style.css?v=1', url(), url(['p' => 'map', 'map' => 'ctf_Ash']), url(['p' => 'run', 'run' => 12]),
    url(['p' => 'player', 'id' => 4]), url(['p' => 'players', 'page' => 3]), url(['p' => 'maps', 't' => 'climb']), url(['p' => 'recent', 'page' => 3]),
    url(['p' => 'list', 'id' => 3]), url(['p' => 'seasons', 'season' => 2]), url(['p' => 'server']), url(['p' => 'climbers']), url(['p' => 'visitors']),
    url(['p' => 'api', 'f' => 'thumb', 'map' => 'ctf_Ash', 'w' => 640, 'v' => 'abc'])] as $address) {
    check(open_to($everybody, $address), "a search engine may read $address");
}
foreach ([url(['status' => 'approved', 'p' => 'recent']), url(['p' => 'recent', 'player' => 5]), url(['p' => 'recent', 'map' => 'x']),
    url(['order' => '-time', 'p' => 'recent']), url(['p' => 'maps', 't' => 'climb', 'lang' => 'en']), url(['p' => 'api', 'f' => 'demo', 'run' => 4]),
    url(['p' => 'preview', 'map' => 'x']), url(['p' => 'player', 'id' => 4, 'list' => 'names']), url(['p' => 'map', 'map' => 'x', 'mode' => 'save']),
    url(['p' => 'player', 'id' => 4, 'pbsort' => 'map', 'pbdir' => 'asc']), url(['p' => 'account', 'back' => 'map']), url(['p' => 'search', 'q' => 'x'])] as $address) {
    check(!open_to($everybody, $address), "no robot reads $address");
}
foreach (['meta-externalagent', 'GPTBot', 'ClaudeBot', 'CCBot', 'Google-Extended'] as $name) check(!open_to($groups[$name], '/'), "$name reads nothing");
foreach (['Googlebot', 'bingbot', 'facebookexternalhit', 'Discordbot'] as $name) check(!isset($groups[$name]), "$name keeps the rules of everybody");

foreach ([
    'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' => ['google', 30],
    'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)' => ['bing', 30],
    'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)' => ['facebookexternalhit', 30],
    'Mozilla/5.0 (compatible; Discordbot/2.0; +https://discordapp.com)' => ['discordbot', 30],
    'TelegramBot (like TwitterBot)' => ['telegrambot', 30],
    'meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)' => ['meta-external', 6],
    'Mozilla/5.0 (compatible; Baiduspider/2.0; +http://www.baidu.com/search/spider.html)' => ['baidu', 6],
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)' => ['gptbot', 6],
    'Mozilla/5.0 (compatible; MadeUpBot/1.0)' => ['other', 10],
    'AnotherMadeUpCrawler' => ['other', 10],
    'Mozilla/5.0 (Linux; Android 10; CUBOT NOTE 20) AppleWebKit/537.36 Chrome/131.0.0.0 Mobile Safari/537.36' => null,
    'Mozilla/5.0 (Linux; Android 10; CUBOT_X30) AppleWebKit/537.36 Chrome/131.0.0.0 Mobile Safari/537.36' => null,
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0' => null,
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1' => null,
    'WhatsApp/2.23.20.0' => null,
    'ZitroStats-Monitor/7.0' => null,
    '' => null,
] as $agent => $family) same($family, robot_family((string) $agent), 'the robot of: ' . $agent);

// the limit: one count for a family whatever its address (APCu, or this stand-in where PHP has none)
if (!extension_loaded('apcu')) {
    define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
    $GLOBALS['apcu'] = [];
    function apcu_enabled(): bool { return true; }
    function apcu_add(string $key, $value, int $ttl = 0): bool { $GLOBALS['apcu'][$key] ??= $value; return true; }
    function apcu_inc(string $key) { return ++$GLOBALS['apcu'][$key]; }
    // not over the end of a minute: the count starts again there
    if (60 - time() % 60 < 3) sleep(4);
    $answers = [];
    for ($i = 1; $i <= 8; ++$i) {
        $_SERVER['REMOTE_ADDR'] = '192.0.2.' . $i;
        $answers[] = client_rate_ok('robot', 6, 60, 'baidu');
    }
    same([true, true, true, true, true, true, false, false], $answers, 'a family of robots is counted as one');
    check(client_rate_ok('robot', 6, 60, 'other') && client_rate_ok('robot', 6, 60), 'another family and a network have counts of their own');
}
echo "robots.txt and the limit for robots OK\n";
