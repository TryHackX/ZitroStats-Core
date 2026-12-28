<?php
// php tests/website/server_switch.php: another server chosen in the header opens the same page there (lib/menu.php). The page
// of one run, map or player gives its list, since its number is another thing on another server, and a page the new server does
// not have gives the nearest one it has. The form carries the page, its tab and its search, nothing else. The link of the other
// language, in the footer, keeps the whole page.
declare(strict_types=1);
require __DIR__ . '/whole_site.inc';
whole_site('owner', [1 => ['Climb', 'climb'], 2 => ['RSCS', 'rscs'], 3 => ['Both', 'mixed']], [], ['allmaps.json' => ['servers' => [2 => true], 'who' => 'all']]);
q('INSERT INTO zs_fight_state (server_id, enabled, fights) VALUES (2, 1, 5)');
// a run that waits on Climb puts its page into the panel's menu on RSCS too, but RSCS has no such page
q("INSERT INTO zs_climb_runs (server_id, run_id, status) VALUES (1, 1, 'pending')");

$to = static function (string $server, string $page): string {
    parse_str($page, $_GET);
    $_GET['s'] = $server;
    parse_str((string) parse_url(server_switch_url(), PHP_URL_QUERY), $q);
    $s = $q['s'] ?? '';
    unset($q['s']);
    return $s . ' ' . http_build_query($q);
};
$cases = [
    // [the page, the new server, where it leads]
    ['p=run&id=5', '1', '1 p=recent'], ['p=run&id=5', '2', '2 p=players'], ['p=run&id=5', 'all', 'all p=recent'],
    ['p=map&map=ctf_Ash&mode=save', '2', '2 p=maps'], ['p=preview&map=ctf_Ash', '1', '1 p=maps'],
    ['p=player&id=7', '2', '2 p=players'], ['p=list&id=4', '3', '3 p=lists'],
    ['p=fight&id=9', '2', '2 p=fights'], ['p=fights&w=3', '1', '1 p=server'], ['p=fights', 'all', 'all '],
    ['p=climbers', '3', '3 p=climbers'], ['p=climbers', '2', '2 p=players'], ['p=climbers', 'all', 'all p=players'],
    ['p=recent&player=7', '1', '1 p=recent'], ['p=weapons', '2', '2 p=weapons'], ['p=weapons', '1', '1 p=players'], ['p=weapons', '3', '3 p=weapons'],
    ['p=maps&t=all&q=ash&page=4', '2', '2 p=maps&t=all&q=ash'], ['p=maplist&q=ash', '1', '1 p=maplist&q=ash'],
    ['p=allmaps', '2', '2 p=allmaps'], ['p=allmaps', '1', '1 p=maps'],
    ['p=server', '2', '2 p=server'], ['p=live', '2', '2 p=server'], ['p=server', 'all', 'all '], ['p=demo', 'all', 'all '],
    ['p=account&tab=privacy', '2', '2 p=account&tab=privacy'], ['p=messages&c=3', '2', '2 p=messages'],
    ['p=moderate&t=runs', '2', '2 p=moderate&t=runs'], ['p=moderate&t=member&m=3', '2', '2 p=moderate'],
    // the page "Start here" is about one server only and leads back to it
    ['p=start', '2', '2 '], ['p=home', '2', '2 '], ['p=login', '2', '2 '], ['', '2', '2 '],
    // the panel: a page both servers have stays, without its numbers
    ['p=admin&a=gamesettings', '2', '2 p=admin&a=gamesettings'], ['p=admin&a=data&tab=season&n=4', '2', '2 p=admin&a=data&tab=season'],
    ['p=admin&a=reports&run=9', '2', '2 p=admin&a=reports'], ['p=admin', '1', '1 p=admin'],
];
foreach ($cases as [$page, $server, $where]) same($where, $to($server, $page), "$page, then the server $server");
// a page of the panel the server has not, and all the servers together, open the first page of the panel
foreach (['short' => 'system', 'full' => 'servers'] as $menu => $home) {
    $GLOBALS['ZS_MENU'] = $menu;
    foreach (['p=admin', 'p=admin&a=maps', 'p=admin&a=rules', 'p=admin&a=submissions', 'p=admin&a=afaccount&n=5', 'p=admin&a=nothing'] as $page) {
        same("2 p=admin&a=$home", $to('2', $page), "$menu: $page on a server of fights");
    }
    same("1 p=admin&a=$home", $to('all', 'p=admin&a=gamesettings'), "$menu: the panel with all servers");
}

// the fields the form of the header sends
$fields = static function (string $page, int $code = 200): array {
    parse_str($page, $_GET);
    http_response_code($code);
    preg_match_all('~name="([^"]+)" value="([^"]*)"~', server_switch_fields(), $m);
    return array_combine($m[1], array_map('html_entity_decode', $m[2]));
};
same(['sw' => '1'], $fields('s=1'), 'the start page');
same(['sw' => '1', 'p' => 'run'], $fields('s=1&p=run&id=5'), 'a run without its number');
same(['sw' => '1', 'p' => 'maps', 't' => 'all', 'q' => '"><b>'], $fields('s=1&p=maps&t=all&q=' . urlencode('"><b>') . '&page=2&sort=-time'), 'the maps with their tab and search');
same(['sw' => '1', 'p' => 'admin', 'a' => 'data', 'tab' => 'season'], $fields('s=1&p=admin&a=data&tab=season'), 'a page of the panel');
same(['sw' => '1'], $fields('s=1&p=run&id=5', 404), 'a page that is not there');
http_response_code(200);

// the other language: the same page with its filters and the way back of a sign-in, without what the sign-in itself brought
$other = static function (string $page): string {
    parse_str($page, $_GET);
    ob_start();
    page_foot();
    preg_match('~hreflang="pl" lang="pl" href="/index\.php\?([^"]*)"~', (string) ob_get_clean(), $m);
    return html_entity_decode($m[1] ?? '');
};
same('s=1&p=maps&t=all&q=a&page=3&lang=pl', $other('s=1&p=maps&t=all&q=a&page=3'), 'a page of a list');
same('p=login&back=run&run=5&lang=pl', $other('p=login&back=run&run=5&steam=1&state=ab&openid.mode=id_res&openid.sig=x&sw=1'), 'the sign-in keeps the way back');
same('p=account&s=2&tab=notify&lang=pl', $other('s=2&p=account&tab=notify&lang=en'), 'a page of the account');
echo "Another server in the header OK\n";
