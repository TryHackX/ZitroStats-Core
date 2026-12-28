<?php
// php tests/website/antifake_7101.php: 7.10.1, the four findings on the AntiFake panel of 7.10.0. (1) a box of the panel
// that is a .note keeps the space of every .note below it (the warnings were glued to the next block); (2) why a server
// holds the trimming is said in the page's language - AntiFake's English sentences (RetHoldText of AntiFake 2.2.0) become
// their translations with their numbers, an unknown one a sentence of the panel, the original only in System; (3) the
// computer of Players: a column masked unless the full view is on, a "who else" by POST with the reference of the entry
// (never its value), the filters of the list kept, a search of "everything" that finds a computer journaled as one, the
// visits with their computer; (4) the names of the countries for the codes (ISO 3166-1 alpha-2, Polish and English, no
// intl). SQLite in memory for the queries.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';

$GLOBALS['aft_admin'] = false;
function is_admin(): bool
{
    return $GLOBALS['aft_admin'];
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
    return '<input type="hidden" name="csrf" value="t">';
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
preg_match('/^const AF_ADMIN_PAGES = \[([^\]]*)\];/m', (string) file_get_contents(AFT_ROOT . '/website/pages/admin.php'), $pm);
preg_match_all("/'([a-z]+)'/", $pm[1] ?? '', $pl);
define('AF_ADMIN_PAGES', $pl[1]);
require_once AFT_ROOT . '/website/pages/antifake.php';
$page = aft_source(AFT_ROOT . '/website/pages/antifake.php');
// the code of the page without its comments (what it does, not what it says)
$code = '';
foreach (token_get_all($page) as $tk) $code .= is_array($tk) ? (in_array($tk[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $tk[1]) : $tk;
$lang = static function (string $l): void {
    $GLOBALS['ZS_LANG'] = $l;
};

// ---------------- (1) the space below a box of the panel ----------------
$css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(AFT_ROOT . '/website/assets/style.css'));
preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
$noteRule = null;
foreach ($rules as [, $sel, $body]) if (trim($sel) === '.note') $noteRule = $body;
check($noteRule !== null && (bool) preg_match('/margin-bottom:\s*\d/', $noteRule), 'a .note has its space below it');
preg_match_all('/class="note(?: [a-z-]+)*"/', $page, $nm);
$extra = [];
foreach ($nm[0] as $c) foreach (array_slice(explode(' ', trim(substr($c, 6), '"')), 1) as $x) if (!in_array($x, ['ok', 'bad', 'warn', 'info'], true)) $extra[$x] = true;
check(isset($extra['af-warnings'], $extra['af-reveal-bar']), 'the boxes of the panel with a class of their own: ' . implode(', ', array_keys($extra)));
foreach (array_keys($extra) as $x) {
    foreach ($rules as [, $sel, $body]) {
        foreach (explode(',', $sel) as $s) {
            // a rule on the box itself (the class ends the selector) that sets a margin takes the space of .note away
            if (preg_match('/\.' . preg_quote($x, '/') . '(?::[a-z-]+)?\s*$/', trim($s)) && preg_match('/(^|;)\s*margin(-bottom|-block|-block-end)?\s*:/', $body)) {
                check(false, "the box .$x loses the space of .note: " . trim($s) . ' {' . trim($body) . '}');
            }
        }
    }
}
check(str_contains($css, '.af-warnings > ul {'), 'the list of the warnings has its own margins inside the box');

// ---------------- (2) why a server holds the trimming, in the page's language ----------------
// RetHoldText of AntiFake 2.2.0 (af_settings.inc): the two sentences it can publish in "retention"."hold"
$peer = 'trimming paused: server 1 has not published its limits (AntiFake before 2.2.0, or not started since) - nothing is cut until it does or is retired';
$first = 'trimming waits for the first exchange with the shared database in this run';
$english = ['trimming', 'published', 'nothing is cut', 'retired', 'exchange', 'this run'];
$lang('pl');
$w = t('af_warn_retention_paused', ...af_warning_args('retention_paused', [2, $peer]));
same('Serwer 2 wstrzymuje przycinanie danych: ' . t('af_hold_peer', '1'), $w, 'PL: the reason of a server that waits for another, in Polish');
foreach ($english as $e) check(!str_contains($w, $e), "PL: no English ($e) in the warning");
check(str_contains(af_hold_reason(str_replace('server 1 ', 'server 13 ', $peer)), ' 13 '), 'the number of the server is kept (13)');
same(t('af_hold_first_exchange'), af_hold_reason($first), 'PL: a server that waits for its first exchange');
same(t('af_hold_unknown'), af_hold_reason('trimming paused for a reason of AntiFake 2.3'), 'an unknown sentence: the sentence of the panel');
same(t('af_hold_unknown'), af_hold_reason(''), 'no sentence at all: the sentence of the panel');
foreach (['af_hold_first_exchange', 'af_hold_unknown'] as $k) foreach ($english as $e) check(!str_contains(t($k), $e), "PL: no English ($e) in $k");
$lang('en');
check(str_contains(t('af_warn_retention_paused', ...af_warning_args('retention_paused', [2, $peer])), 'Server 2 holds the trimming of data: server 1 has not published its limits'),
    'EN: the same warning in English');
same(['3', '0'], af_warning_args('map_missing', [3, 0]), 'the values of other warnings as they are');
// the box: the translated sentence on Overview, AntiFake's own words only as a detail of System -> Connection
$st = ['code' => 'ok', 'warnings' => [['retention_paused', 2, $peer]], 'beat_age' => 5];
$lang('pl');
ob_start();
af_warnings($st);
$box = (string) ob_get_clean();
check(str_contains($box, 'class="note warn af-warnings"') && str_contains($box, h(t('af_hold_peer', '1'))) && !str_contains($box, 'trimming'), 'Overview: the box in Polish only');
ob_start();
af_warnings($st, true);
$box = (string) ob_get_clean();
check(str_contains($box, '<q lang="en">' . h($peer) . '</q>') && str_contains($box, h(t('af_hold_words'))), 'System: AntiFake\'s own words as a detail, marked English');
check(substr_count($page, 'af_warnings($st, true)') === 1 && str_contains($code, "function af_system_link(array \$st): void\n{\n    echo af_lead('af_link_lead');\n    af_warnings(\$st, true);"),
    'only System -> Connection shows the original words');
// the other texts AntiFake publishes (af_web_servers: version, name, settings, status) reach no page: the status gives
// only "held" and "hold" to the panel
$lib = aft_source(AFT_ROOT . '/website/lib/antifake.php');
$row = substr($lib, (int) strpos($lib, 'function af_server_row('));
preg_match_all('/\$st\[\'([a-z_]+)\'\]\[\'([a-z_]+)\'\]/', substr($row, 0, (int) strpos($row, "\n}\n")), $sm);
same(['retention.held', 'retention.hold', 'shared.gen', 'shared.wanted'], array_values(array_unique(array_map(static fn($a, $b): string => "$a.$b", $sm[1], $sm[2]))),
    'what the panel reads of the status of a server');

// ---------------- (3) the computer of Players ----------------
$_SESSION = [];
$GLOBALS['aft_admin'] = true;
$pc = 'A1B2C3D4E5F60718';
$steam = '76561198000000000';
$keep = ['country' => 'PL', 'links' => '2', 'evil' => 'x'];
$masked = af_key_cell(5, 'computer', $pc, $keep);
check(str_contains($masked, '<code>A1B***</code>') && !str_contains($masked, $pc) && !str_contains($masked, 'A1B2C3'), 'masked view: the computer of a row masked, nowhere whole');
check(str_contains($masked, '<form method="post"') && str_contains($masked, 'name="do" value="whoelse"') && str_contains($masked, 'name="kind" value="computer"')
    && str_contains($masked, 'name="n" value="' . af_no(5) . '"') && str_contains($masked, 'name="ref" value="' . af_entry_ref('computer', $pc) . '"'),
    'the computer is a "who else" by POST naming the entry by its reference');
check(str_contains($masked, 'name="country" value="PL"') && str_contains($masked, 'name="links" value="2"') && !str_contains($masked, 'evil'),
    'the filters of the list go along, nothing else');
check(!preg_match('/action="[^"]*(A1B2|7656)/', $masked) && str_contains($masked, 'title="' . h(t('af_whoelse_computer')) . '"'), 'the address of the form holds no value');
same('<span class="dim">—</span>', af_key_cell(5, 'computer', '', $keep), 'an account without a computer: a dash');
$s = af_key_cell(5, 'steam', $steam, []);
check(str_contains($s, '<code>765***</code>') && !str_contains($s, $steam) && str_contains($s, 'name="kind" value="steam"'), 'the Steam account of a row behaves the same');
same('<code>A1B***</code>', af_computer_code($pc, false), 'the computer of a visit, masked');
same('<code>' . $pc . '</code>', af_computer_code($pc, true), 'the computer of a visit in the full view');
same('<span class="dim">—</span>', af_computer_code('', false), 'a visit without a computer');
af_reveal_on(10);
$full = af_key_cell(5, 'computer', $pc, []);
check(str_contains($full, '<code>' . $pc . '</code>') && substr_count($full, $pc) === 1, 'full view: the whole computer, only as the text of the button');
unset($_SESSION['af_reveal_until']);
// a "who else" of the list: the phrase in the session marked as an entry, so the field of Players stays empty and the chip masked
same(['', 'A1B***'], af_search_field(['q' => $pc, 'in' => 'computer', 'entry' => true], false), 'the field of Players after a "who else" of a computer');
// the queries: the list gives the computer; "everything" that finds a computer is a search by computer
$db = aft_pdo();
foreach (aft_ddl(AFT_ROOT . '/website/tools/antifake.sql') as $sql) $db->exec($sql);
af_db($db);
$db->exec("INSERT INTO afx_accounts (id, state, name, name_plain, steam, computer, address, last_played, last_country, computers, addresses, indexed_at)
    VALUES (5, 0, 'Kowal', 'kowal', '$steam', '$pc', '198.18.43.68', '2026-12-14 20:00:00', 'PL', 1, 1, '2026-12-15 10:00:00'),
           (6, 0, 'Kowal2', 'kowal2', NULL, '$pc', '198.18.43.69', '2026-12-14 21:00:00', 'DE', 1, 1, '2026-12-15 10:00:00')");
$db->exec("INSERT INTO afx_entries (account_id, kind, value, plain) VALUES (5, 0, 'Kowal', 'kowal'), (5, 2, '$pc', ''), (6, 2, '$pc', ''), (5, 1, '$steam', '')");
$res = af_find_accounts(['q' => '', 'in' => 'all'], [], 1);
same([$pc, $pc], array_map(static fn(array $r): string => (string) $r['computer'], $res['rows']), 'the list of Players reads the computer of each account');
$res = af_find_accounts(['q' => $pc, 'in' => 'computer', 'sim' => 75], [], 1);
$ids = array_map(static fn(array $r): int => (int) $r['id'], $res['rows']);
sort($ids);
same([5, 6], $ids, 'the "who else" of a computer finds both accounts');
same('computer', af_search_audit_kind('A1B2', 'all'), '"everything" that finds a computer: a search by computer');
same('', af_search_audit_kind('Kowal', 'all'), '"everything" with a name: no search by a value');
same('address', af_search_audit_kind('198.18.43.68', 'all'), '"everything" with an address');
same('steam', af_search_audit_kind('S100015838', 'all'), '"everything" with a Steam id');
same('', af_search_audit_kind('#5', 'all'), '"everything" with a number');
same('computer', af_search_audit_kind('ZZZZ', 'computer'), 'in computers: always a search by computer');
same('', af_search_audit_kind('A1B2', 'names'), 'in names: no search by a value');
af_audit('search', null, 'computer', $pc, t('af_in_all'));
same('A1B***', (string) $db->query("SELECT target_show FROM afx_audit WHERE action = 'search'")->fetchColumn(), 'the journal keeps a computer masked');
check(strlen((string) $db->query("SELECT target_hash FROM afx_audit WHERE action = 'search'")->fetchColumn()) === 64, 'and as its keyed hash');
// one entry is found by every way its value is written, also an entry with the digest of the text as it was typed
foreach ([['steam', $steam, af_steam_forms($steam)], ['computer', strtolower($pc), [$pc, strtolower($pc)]]] as [$kind, $typed, $ways]) {
    foreach (['now', 'typed'] as $when) {
        $db->exec('DELETE FROM afx_audit');
        af_audit('search', null, $kind, $typed);
        if ($when === 'typed') $db->prepare('UPDATE afx_audit SET target_hash = ?')->execute([af_audit_hash($kind === 'steam' ? $ways[1] : $pc)]);
        foreach ($ways as $n => $way) same(1, af_audit_rows(['value' => $way], 1)['total'], "the journal finds a $kind ($when) by its writing " . ($n + 1));
        same(0, af_audit_rows(['value' => 'S100099999'], 1)['total'], 'and not by another one');
    }
}
// shared computers in the full view are a list like the others: an entry, but none for the masked list
$keys = static function () use ($db): int {
    ob_start();
    af_multi_keys('computers');
    ob_end_clean();
    return (int) $db->query("SELECT COUNT(*) FROM afx_audit WHERE action = 'keys_full'")->fetchColumn();
};
same(0, $keys(), 'shared computers, masked: no entry');
af_reveal_on(10);
same(1, $keys(), 'shared computers in the full view: an entry in the journal');
unset($_SESSION['af_reveal_until']);
$GLOBALS['aft_admin'] = false;
// the page: the column, the visits, the handlers
check(str_contains($code, "'<th>' . h(t('af_col_steam')) . '</th><th>' . h(t('af_col_computer')) . '</th>'"), 'Players: the column Computer beside Steam');
check(str_contains($code, "af_key_cell(\$id, 'computer', (string) (\$r['computer'] ?? ''), \$keep)") && str_contains($code, "af_key_cell(\$id, 'steam', (string) \$r['steam'], \$keep)"),
    'Players: the Steam account and the computer of a row through af_key_cell');
check(substr_count($code, 'af_computer_code(') === 3, 'the visits (an account, Activity) and the last visitors show the computer of a visit');
check(str_contains($code, "af_search_put(\$value, \$k, 75, true)] + \$keep") && str_contains($code, '$kind = af_search_audit_kind($q, $in);'),
    '"who else" keeps the filters; the search journals by what it looks among');
check(str_contains($code, "af_audit('players_full', null)") && str_contains($code, "'account_full', 'players_full',"), 'the list in the full view is journaled and the journal can show it');
// a computer of the page is printed only through the mask (af_show, af_key_cell, af_computer_code)
preg_match_all("/\[\s*'computer'\s*\]/", $code, $cm, PREG_OFFSET_CAPTURE);
foreach ($cm[0] as [$m, $at]) {
    $line = substr($code, (int) strrpos(substr($code, 0, $at), "\n"), 400);
    check((bool) preg_match('/af_key_cell\(|af_computer_code\(/', $line), 'a computer printed without its mask near: ' . trim(substr($line, 0, 120)));
}
$sql = aft_source(AFT_ROOT . '/website/lib/antifake_query.php');
check(str_contains($sql, "'a.computer, a.computers, a.addresses,") && str_contains($sql, 'SELECT account_id, started, seconds, name, address, computer, country,'), 'the queries read the computer');

// ---------------- (4) the names of the countries ----------------
check(count(ZS_COUNTRIES) === 250, 'every code of ISO 3166-1 alpha-2 (249) and XK: ' . count(ZS_COUNTRIES));
$keys = array_keys(ZS_COUNTRIES);
$sorted = $keys;
sort($sorted);
same($sorted, $keys, 'the table in the order of the codes');
foreach (ZS_COUNTRIES as $c => $n) {
    check(preg_match('/^[A-Z]{2}$/D', $c) === 1 && count($n) === 2 && trim($n[0]) !== '' && trim($n[1]) !== '' && mb_check_encoding($n[0] . $n[1], 'UTF-8'), "the names of $c");
}
foreach (['PL' => ['Polska', 'Poland'], 'DE' => ['Niemcy', 'Germany'], 'NL' => ['Holandia', 'Netherlands'], 'GB' => ['Wielka Brytania', 'United Kingdom'],
    'US' => ['Stany Zjednoczone', 'United States'], 'CZ' => ['Czechy', 'Czechia'], 'UA' => ['Ukraina', 'Ukraine'], 'XK' => ['Kosowo', 'Kosovo']] as $c => [$p, $e]) {
    same([$p, $e], [country_name($c, 'pl'), country_name($c, 'en')], "$c in both languages");
}
$lang('pl');
same('<abbr class="cc" title="Niemcy">DE</abbr>', country_abbr('DE'), 'PL: the code with its Polish name in the tooltip');
same('Polska', country_name('pl'), 'a code in small letters is known too');
same('PL · Polska', country_label('PL'), 'a list of choices: the name beside the code');
$lang('en');
same('<abbr class="cc" title="Germany">DE</abbr>', country_abbr('DE'), 'EN: the English name');
same('ZZ', country_abbr('ZZ'), 'an unknown code: no tooltip');
same('EU', country_abbr('EU'), 'not a country of the standard: no tooltip');
same('', country_abbr(''), 'no code: nothing');
same('&lt;b&gt;', country_abbr('<b>'), 'whatever comes is escaped');
same('ZZ', country_label('ZZ'), 'an unknown code in a list: only the code');
// every code the panel prints goes through the table
preg_match_all("/h\(\(string\) \(?\\\$[a-z]+(?:\['[a-z]+'\])*\['(?:country|last_country|steam_country|country_code)'\]/", $code, $raw);
same([], $raw[0], 'the panel prints no country code without its name');
check(substr_count($code, 'country_abbr(') >= 9 && substr_count($code, 'af_place_text(') >= 3, 'the codes of the panel: ' . substr_count($code, 'country_abbr(') . ' places');
check(str_contains($code, "country_label((string) \$r['last_country'])"), 'the lists of countries of the filters name them');
// the pages for everybody print no country (lib/antifake_public.php holds none, PLAN.md 8.1)
foreach (['lib/antifake_public.php', 'pages/visitors.php', 'pages/privacy.php'] as $f) {
    $pub = '';
    foreach (token_get_all((string) file_get_contents(AFT_ROOT . '/website/' . $f)) as $tk) $pub .= is_array($tk) ? (in_array($tk[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $tk[1]) : $tk;
    check(!preg_match('/country/i', $pub), "$f shows no country");
}

// ---------------- the version ----------------
// 7.11.0: a later version keeps the section of 7.10.1
preg_match("/define\\('ZS_WEB_VERSION', '([0-9.]+)'\\);/", (string) file_get_contents(AFT_ROOT . '/website/lib/bootstrap.php'), $vm);
check(version_compare($vm[1] ?? '0', '7.10.1', '>='), 'the website is 7.10.1 or later');
// AF-14: INSTALL.md is read as text, whatever line ends the checkout gave it; INSTALL-PL.md and
// install.py keep CRLF in the package (.gitattributes says so for both)
$en = aft_source(AFT_ROOT . '/INSTALL.md');
$plText = (string) file_get_contents(AFT_ROOT . '/INSTALL-PL.md');
check(str_starts_with($en, "# ZitroStats {$vm[1]} installation and upgrade guide\n") && str_contains($en, "\n## Upgrade from 7.10.0 to 7.10.1\n"), 'INSTALL.md: 7.10.1 and its upgrade');
check(str_contains($plText, "\r\n## ZitroStats {$vm[1]}\r\n") && str_contains($plText, "\r\n## Aktualizacja z 7.10.0 do 7.10.1\r\n")
    && substr_count($plText, "\r\n") === substr_count($plText, "\n"), 'INSTALL-PL.md: 7.10.1 and its upgrade, CRLF throughout');

echo "antifake 7.10.1: the boxes keep their space, the reasons of AntiFake in the page's language, the computer of Players masked and by reference, the countries named\n";
