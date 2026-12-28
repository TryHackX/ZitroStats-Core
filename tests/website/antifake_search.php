<?php
// php tests/website/antifake_search.php: the search of the AntiFake panel and the "who else" of an entry, the filter of
// the pairs, what the panel and "My AntiFake data" say about bans Steam did not answer about, and the periods of the
// game servers. SQLite in memory; every account is made up.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';

function is_admin(): bool
{
    return true;
}
function admin_name(): string
{
    return 'tester';
}
function cfg(string $k, $d = null)
{
    return $d;
}
function read_json_file(string $p): array
{
    return [];
}
function site_state_path(string $f): string
{
    return $f;
}
function page_error(int $code, string $text): void
{
}
function all_servers_view(): bool
{
    return false;
}
function server_scope_param(): string
{
    return '1';
}
function csrf_field(): string
{
    return '';
}
function site_icon(string $key): string
{
    return '';
}
const ZS_ROOT = AFT_ROOT . '/website';
require_once AFT_ROOT . '/website/lib/util.php';
require_once AFT_ROOT . '/website/lib/lang.php';
require_once AFT_ROOT . '/website/lib/antifake.php';
require_once AFT_ROOT . '/website/lib/antifake_query.php';
define('AF_ADMIN_PAGES', ['afplayers', 'afaccount', 'afmulti']);
require_once AFT_ROOT . '/website/pages/antifake.php';
$shown = static function (callable $f): string {
    ob_start();
    $f();
    return (string) ob_get_clean();
};
// what MariaDB has and SQLite lacks: the lower case of every letter, the collation that compares the bytes
$as_mariadb = static function (PDO $db): void {
    $own = $db::class !== 'PDO';
    [$db, $own ? 'createFunction' : 'sqliteCreateFunction']('LOWER', static fn(?string $s): ?string => $s === null ? null : mb_strtolower($s, 'UTF-8'), 1);
    [$db, $own ? 'createCollation' : 'sqliteCreateCollation']('utf8mb4_bin', 'strcmp');
};

// ---------------- the accounts ----------------
$names = [1 => 'Żółw', 'Zolw', 'S4', '-_-', 'Иван', 'Player 11', 'John  Doe', 'Jan ', 'Jan', 'Janek', '***', '...'];
$e = new AftEnv(['codepage' => 65001]);
$as_mariadb($e->dst);
foreach ($names as $id => $n) {
    $e->record($id, aft_player($n, 'S70000' . $id, sprintf('AB%014X', $id), $id === 1 ? '192.0.2.4' : ($id === 2 ? '192.0.2.41' : '198.51.' . $id . '.1'), []));
}
$e->pass(['links' => true]);
af_db($e->dst);
$find = static function (string $q, string $in = 'all', bool $entry = false): array {
    $cut = false;
    $ids = array_keys(af_search_ids($q, $in, 75, $cut, $entry));
    sort($ids);
    return $ids;
};

// ---------------- a phrase the admin types ----------------
foreach (['all', 'address'] as $in) {
    same([1], $find('192.0.2.4', $in), "$in: a whole address is that address, not 192.0.2.41 too");
    same([1, 2], $find('192.0.2.', $in === 'all' ? 'address' : $in), "$in: a part of an address finds every one that begins with it");
}
same([1, 2], $find('zolw'), 'plain letters find the name with Polish ones too');
same([1, 2], $find('ŻÓŁW'), 'and the other way round, in any case');
same([3], $find('S4'), 'a phrase with the shape of a Steam account that no account has is a name');
same([7], $find('S700007'), 'one that an account has is that account');
same([4], $find('-_-'), 'a name of signs alone');
same([5], $find('иван'), 'a name in letters the plain form does not know');
same([6], $find('11'), 'a number alone is a name');
same([af_id(11)], $find('#11'), 'with # it is the number of an account');
same([], $find('%'), 'the signs of a pattern are looked for as they are');
$name = static fn(string $q): array => array_map(static fn(array $r): string => (string) $r['name'], af_find_accounts(['q' => $q, 'in' => 'names'], [], 1)['rows']);
same('Żółw', $name('żółw')[0], 'the name written the same way comes first');

// ---------------- "who else": the value of an entry, not a phrase ----------------
$entry = static function (string $value, string $in): array {
    $s = af_search_get(af_search_put($value, $in, 75, true));
    $ids = array_map(static fn(array $r): int => (int) $r['id'], af_find_accounts(['q' => $s['q'], 'in' => $s['in'], 'entry' => $s['entry']], [], 1)['rows']);
    sort($ids);
    return $ids;
};
same([1], $entry('192.0.2.4', 'address'), 'the address of the entry alone');
same([7], $entry('John  Doe', 'names'), 'a name with two spaces is found as it is');
same([8], $entry('Jan ', 'names'), 'a name with a space at its end is another name than the one without');
same([9], $entry('Jan', 'names'), 'and is not a part of a longer one');
same([4], $entry('-_-', 'names'), 'a name of signs alone');
same([11], $entry('***', 'names'), 'and another one');

// ---------------- the filter of the pairs ----------------
$e = new AftEnv();
$as_mariadb($e->dst);
$made = [1 => ['Kowal 11', 'AA'], ['Nowak', 'AA'], ['...', 'BB'], ['Lis', 'BB'], ['***', 'CC'], ['Wilk', 'CC']];
$made[af_id(11)] = ['Dab', 'DD'];
$made[af_id(12)] = ['Buk', 'DD'];
foreach ($made as $id => [$n, $pc]) $e->record($id, aft_player($n, 'S80000' . $id, $pc . '00000000000001', '203.0.' . $id . '.1', []));
$e->pass(['links' => true]);
af_db($e->dst);
$pairs = static fn(string $who): array => array_map(static fn(array $r): string => $r['a'] . '-' . $r['b'], af_pairs('all', ['text' => $who], [], 1)['rows']);
same([af_id(11) . '-' . af_id(12)], $pairs('#11'), '#11: the pairs of that account');
$both = $pairs('11');
sort($both);
$want = ['1-2', af_id(11) . '-' . af_id(12)];
sort($want);
same($want, $both, '11: of that account and of the names with 11 in them');
same(['3-4'], $pairs('...'), 'signs alone: the names that hold them');
same(['1-2'], $pairs('kowal'), 'a part of a name');

// ---------------- the rest of the accounts of a shared address ----------------
$e = new AftEnv();
$as_mariadb($e->dst);
for ($id = 1; $id <= 9; $id++) $e->record($id, aft_player('Guest' . $id, 'S90000' . $id, sprintf('CD%014X', $id), '203.0.113.7', []));
$e->pass(['links' => true]);
af_db($e->dst);
$_GET = [];
foreach (['en', 'pl'] as $l) {
    $GLOBALS['ZS_LANG'] = $l;
    $html = $shown(static fn() => af_multi_keys('addresses'));
    check((bool) preg_match('~<form method="post"[^>]*>.*?name="do" value="whoelse".*?name="kind" value="address".*?<button class="link" type="submit"[^>]*>' . preg_quote(h(t('af_and_more', 4)), '~') . '</button>~s', $html),
        "$l: nine accounts of an address, five named: the rest is a button");
    check(!str_contains($html, '203.0.113.7'), "$l: and no place of the page holds the address");
}

// ---------------- bans Steam did not answer about ----------------
// what the library writes: Fetched when the profile was read; the bit when the bans were not (then the counts are the
// ones known before, zeros when there were none)
$e = new AftEnv();
$as_mariadb($e->dst);
$steam = static fn(array $x): array => ['steam_info' => $x + ['steam_id' => '76561197960265729', 'persona' => 'Somebody', 'fetched' => aft_td('2026-12-14 10:00:00'), 'visible' => 1]];
$e->record(1, aft_player('Clean', 'S700001', 'AB00000000000001', '192.0.2.11', [], $steam([])));
$e->record(2, aft_player('Unknown', 'S700002', 'AB00000000000002', '192.0.2.12', [], $steam(['unsure' => true])));
$e->record(3, aft_player('Old', 'S700003', 'AB00000000000003', '192.0.2.13', [], $steam(['unsure' => true, 'vac_bans' => 1, 'days' => 400])));
$e->record(4, aft_player('Never', 'S700004', 'AB00000000000004', '192.0.2.14', []));
$e->pass();
af_db($e->dst);
$known = [];
foreach ([1, 2, 3, 4] as $id) $known[$id] = af_bans_known(af_account($id));
same([1 => '', 2 => 'unknown', 3 => 'old', 4 => 'unknown'], $known, 'known, never answered, known from before, never asked');
foreach (['en', 'pl'] as $l) {
    $GLOBALS['ZS_LANG'] = $l;
    $card = static fn(int $id): string => $shown(static fn() => af_card_steam(af_account($id), $id, false));
    $dd = static fn(string $html, string $k): string => preg_match('~<dt>' . preg_quote(h(t($k)), '~') . '</dt><dd>(.*?)</dd>~s', $html, $m) ? $m[1] : '(none)';
    same(['0', '0'], [$dd($card(1), 'af_bans_vac'), $dd($card(1), 'af_bans_game')], "$l: no bans, and Steam said so");
    same([h(t('af_bans_unknown')), h(t('af_bans_unknown'))], [$dd($card(2), 'af_bans_vac'), $dd($card(2), 'af_bans_game')], "$l: Steam did not say: not known, not 0");
    same('1', $dd($card(3), 'af_bans_vac'), "$l: a ban known from before stays");
    check(str_contains($card(3), h(t('af_bans_old'))) && !str_contains($card(1), h(t('af_bans_old'))), "$l: with a word that it may be out of date");
}
$own = static fn(int $id): string => (string) (af_own_account($e->w, $id, ['steam' => true] + array_fill_keys(array_keys(AF_OWN_PARTS), false))['steam']['bans'] ?? 'missing');
same(['', 'unknown', 'old'], [$own(1), $own(2), $own(3)], 'the answer of "My AntiFake data" carries the same');

// ---------------- the periods of the game servers ----------------
$GLOBALS['ZS_LANG'] = 'en';
$keys = ['AddressDays', 'VisitKeepDays', 'VisitKeepCount', 'RefreshDays', 'GeoKeepDays'];
same(array_combine($keys, [t('af_own_forever'), '365', '200', '30–90', '90']), af_retention_values([array_combine($keys, ['0', '180', '0', '30', '90']), array_combine($keys, ['180', '365', '50', '90', '90'])], $keys),
    'one server that keeps addresses for good keeps them for all; 0 visits are the 200 of the list; each server refreshes a place after its own days');
same(['AddressDays' => t('af_own_forever'), 'RefreshDays' => '60'], af_retention_values([['AddressDays' => '', 'RefreshDays' => '60'], ['RefreshDays' => '0']], $keys),
    'a value that is no number is no limit; what no server publishes is not shown');
check((bool) preg_match("/'RefreshDays' => 'af_ret_geo_refresh'/", aft_source(AFT_ROOT . '/website/pages/antifake.php')), 'under the names the servers publish');

echo "antifake search: phrases, the entries of an account, the filter of pairs, unknown bans and the periods of the servers behave\n";
