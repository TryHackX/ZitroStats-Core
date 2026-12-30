<?php
// php tests/website/privacy_page.php: the page Privacy tells what the site keeps and nothing it does not: a sentence of a
// part that is off is left out, AntiFake is described only where there is AntiFake, and every period is the one the code
// deletes by. The page is drawn once for each site below, in a process of its own (it remembers its settings).
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
foreach (['login_security', 'captcha', 'mail', 'webchat', 'server_live', 'uploads', 'follows', 'fightlog', 'antifake_public', 'game_settings', 'webcmd_words', 'webcmd'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';
require ZS_ROOT . '/pages/privacy.php';
function page_head(string $title, string $nav = '', string $description = ''): void {}
function page_foot(): void {}

const SITES = [
    // no AntiFake, no e-mail, no community tables
    'bare' => ['tables' => [], 'community' => false],
    // everything a site can have
    'full' => ['tables' => ['zs_web_mail', 'zs_mail_contacts', 'zs_web_mail_prefs', 'zs_web_login_events'], 'settings' => ['fav_enabled' => true, 'lists_enabled' => true, 'fr_enabled' => true,
        'cmt_maps' => true, 'pm_enabled' => true, 'crep_comments' => true, 'crep_messages' => true, 'follow' => true], 'state' => ['webchat.json' => ['on' => true],
        'mail.json' => ['keep_days' => 45], 'captcha.json' => ['provider' => 'hcaptcha', 'site' => 'a', 'secret' => 'b', 'admin' => false, 'player' => true]],
        'live' => ['{"map":"a","players":[]}', '{"map":"b","players":[],"chat":[]}']],
    // a server that takes the commands of the game from the chat
    'commands' => ['tables' => [], 'commands' => true, 'state' => ['webchat.json' => ['on' => true]]],
    // the social parts switched off
    'quiet' => ['tables' => ['zs_web_login_events'], 'settings' => ['fav_enabled' => false, 'lists_enabled' => false, 'fr_enabled' => false, 'cmt_maps' => false, 'cmt_runs' => false,
        'pm_enabled' => false, 'crep_comments' => false, 'follow' => false], 'live' => ['{"map":"\"chat\":[","players":[]}']],
    'antifake file' => ['tables' => [], 'cfg' => ['antifake_file' => '/etc/zitrostats/antifake.php']],
    'antifake contact' => ['tables' => [], 'state' => ['antifake.json' => ['privacy_contact' => 'the forum', 'privacy_address_days' => 180]]],
    'antifake archive' => ['tables' => [], 'afpub' => ['arch_days' => 730, 'day_days' => 1825]],
    // the game servers state their periods, and the panel still holds others from before
    'antifake periods' => ['tables' => [], 'state' => ['antifake.json' => ['privacy_address_days' => 777, 'privacy_visit_days' => 888]], 'afpub' => ['address_days' => 200, 'visit_days' => 0]],
    'antifake no limit' => ['tables' => [], 'afpub' => ['address_days' => 0, 'visit_days' => 0]],
    'antifake said' => ['tables' => [], 'cfg' => ['privacy_antifake' => true]],
    'antifake denied' => ['tables' => [], 'cfg' => ['privacy_antifake' => false, 'antifake_file' => '/etc/zitrostats/antifake.php'], 'afpub' => ['arch_days' => 730]],
];

if (isset($argv[1])) {
    $site = SITES[$argv[1]];
    $GLOBALS['cfg'] = $site['cfg'] ?? [];
    moderation_site('guest', $site['settings'] ?? []);
    $GLOBALS['ZS_LANG'] = $argv[2];
    foreach ($site['state'] ?? [] as $file => $data) write_site_file($file, json_encode($data));
    if (isset($site['commands'])) {
        // its exchange with the game
        $box = sys_get_temp_dir() . '/zs-privacy-' . bin2hex(random_bytes(6));
        foreach (['', '/inbox', '/commands'] as $folder) mkdir($box . $folder);
        file_put_contents($box . '/webcmd-zs.json', json_encode(['v' => 1, 'script' => 'zs', 'level' => 1, 'commands' => [['n' => ['top'], 'u' => '!top', 'w' => 'x', 't' => 'top', 'k' => 'p']]]));
        $GLOBALS['cfg'] += ['rotation_dirs' => [1 => $box]];
        register_shutdown_function(static function () use ($box): void {
            unlink($box . '/webcmd-zs.json');
            foreach (['/inbox', '/commands', ''] as $folder) rmdir($box . $folder);
        });
    }
    foreach ($site['tables'] as $table) if (!has_table($table)) db()->exec("CREATE TABLE $table (id INTEGER)");
    if (isset($site['live'])) db()->exec('CREATE TABLE zs_server_live (server_id INTEGER, data TEXT)');
    foreach ($site['live'] ?? [] as $i => $sample) q('INSERT INTO zs_server_live VALUES (?, ?)', [$i + 1, $sample]);
    if (!($site['community'] ?? true)) foreach (array_column(rows("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'zs_web_%'"), 'name') as $table) db()->exec("DROP TABLE $table");
    if (isset($site['afpub'])) {
        foreach (['accounts', 'visits', 'profiles'] as $table) db()->exec("CREATE TABLE zs_afpub_$table (id INTEGER)");
        db()->exec('CREATE TABLE zs_afpub_state (name TEXT, value INTEGER)');
        foreach ($site['afpub'] as $name => $value) q('INSERT INTO zs_afpub_state VALUES (?, ?)', [$name, $value]);
    }
    ob_start();
    page_privacy();
    echo json_encode((string) ob_get_clean());
    exit(0);
}

$page = static fn(string $site, string $lang = 'en'): string => html_entity_decode((string) json_decode(moderation_as(__FILE__, $site, $lang)), ENT_QUOTES);
$has = static function (string $html, array $yes, array $no, string $site): void {
    foreach ($yes as $words) check(str_contains($html, $words), "$site: tells of \"$words\"");
    foreach ($no as $words) check(!str_contains($html, $words), "$site: does not tell of \"$words\"");
};
$antifake = ['AntiFake', 'ip-api.com', 'shorter than three minutes', 'from the archive of the website'];

$bare = $page('bare');
$has($bare, ['Statistics of the game servers', 'only the cookies it needs', 'It loads nothing from other websites.', 'contact the administration'],
    array_merge($antifake, ['e-mail', 'Private messages', 'moderation', 'These stay until', 'sign-in leaves', 'hCaptcha', 'lost account', 'without its last number']), 'a bare site');

check(!str_contains($bare, '!top') && str_contains($page('commands'), 'A command you type in the chat (!top, /stats) goes to the game server'), 'the commands typed in the chat, where a server takes them');

$full = $page('full');
$has($full, ['ratings, favourite maps, lists of maps, comments, friends, followed players', 'came from you', 'only to its two people', 'and the one before it', 'Some forms ask hCaptcha', 'last lines of the public chat'],
    array_merge($antifake, ['loads nothing']), 'a site with everything');
// the periods are the ones the code deletes by
foreach (['after a restart of the game, for at most ' . LIVE_CHAT_DAYS . ' days', 'chat of a game server is kept with your account for ' . WEBCHAT_KEEP_DAYS . ' days', 'comment or message for ' . CREP_KEEP_DAYS . ' days', 'about an account are kept for ' . COMMUNITY_LOG_DAYS . ' days',
    'came from for about ' . LOGIN_KEEP_SECONDS / 86400 . ' days', 'list of sent e-mails is kept for 45 days', 'counts for ' . COMMUNITY_EVENT_DAYS . ' days'] as $words) $has($full, [$words], [], 'the periods');
check(!preg_match('/15552000/', (string) preg_replace('/^const LOGIN_PENALTIES.*$/m', '', aft_source(ZS_ROOT . '/lib/login_security.php'))), 'the sign-ins are deleted by the constant the page names');

// the networks of the accounts and the reports of lost ones, as long as the game keeps them by itself
$has($full, ['the address without its last number', 'the last game, for 365 days', 'a lost account is read by the administration only and deleted after 365 days'], [], 'the lost accounts');
$has($page('quiet'), ['stay until you delete them: ratings.', 'Decisions of the moderation', 'sign-in leaves'],
    ['favourite maps', 'lists of maps', 'comments,', 'friends', 'Private messages', 'reported comment', 'chat of a game', 'e-mail'], 'the social parts off');

$names = 'the identifier of the computer: without a time limit, unless';
$has($page('antifake file'), array_merge($antifake, ['is not stated here', $names]), ['that long because'], 'AntiFake in the panel');
$has($page('antifake contact'), array_merge($antifake, ['Addresses: 180 days.', 'that long because', 'write to: the forum']), ['is not stated here', 'Visits:'], 'a word for the page in the panel');
$has($page('antifake periods'), ['Addresses: 200 days.', 'Visits: without a time limit.', 'that long because', $names], ['777', '888', 'is not stated here'], 'the periods of the game servers');
$has($page('antifake no limit'), ['Addresses: without a time limit.', 'Visits: without a time limit.'], ['that long because', 'is not stated here'], 'no limit at all');
$has($page('antifake archive'), array_merge($antifake, ['730', '1825']), [], 'the archive of the visits');
$has($page('antifake said'), $antifake, [], 'config.php says so');
$has($page('antifake denied'), [], $antifake, 'config.php says it is not there');

// the same page in Polish: every sentence is there, none of them twice
foreach (array_keys(SITES) as $site) {
    [$en, $pl] = [$page($site), $page($site, 'pl')];
    same(substr_count($en, '<p>'), substr_count($pl, '<p>'), "$site: as many sentences in both languages");
    preg_match_all('~<p>(.*?)</p>~', $en . $pl, $all);
    same(count($all[1]), count(array_unique($all[1])), "$site: nothing twice, nothing untranslated");
}
echo "Privacy page OK\n";
