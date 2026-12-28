<?php
// php tests/website/antifake_panel.php: 7.10.0 (TEST-05, SEC-04). The pages of AntiFake in the panel are for the
// admins only: every function of lib/antifake_query.php that reads anything refuses (AfRefusal) without an admin,
// whatever its arguments, and every page of the group answers 403. The password is asked again only on the three pages
// of the list (af, afsettings, afsystem - the captcha's CSP of lib/bootstrap.php knows the same three). And the words:
// every key the panel asks for exists in English and Polish, no call gives fewer arguments than its text needs (a
// ValueError of vsprintf) and no text with a placeholder is shown without its argument. No database.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';

$GLOBALS['aft_admin'] = false;
$GLOBALS['aft_errors'] = [];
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
    $GLOBALS['aft_errors'][] = $code;
}
const ZS_ROOT = AFT_ROOT . '/website';
require_once AFT_ROOT . '/website/lib/util.php';
require_once AFT_ROOT . '/website/lib/lang.php';
require_once AFT_ROOT . '/website/lib/antifake.php';
require_once AFT_ROOT . '/website/lib/antifake_query.php';
// the list of the pages lives in pages/admin.php (its hook loads pages/antifake.php); taken from there
preg_match('/^const AF_ADMIN_PAGES = \[([^\]]*)\];/m', (string) file_get_contents(AFT_ROOT . '/website/pages/admin.php'), $pm);
preg_match_all("/'([a-z]+)'/", $pm[1] ?? '', $pl);
define('AF_ADMIN_PAGES', $pl[1]);
require_once AFT_ROOT . '/website/pages/antifake.php';

// ---------------- every query function refuses without an admin ----------------
// 7.15.0: af_quantile and af_country_groups work on what they are given (no database)
const AFT_PURE = ['af_no', 'af_id', 'afq_in', 'afq_like', 'af_day_add', 'af_search_kind', 'af_pair_strip', 'af_quantile', 'af_country_groups'];
$src = (string) file_get_contents(AFT_ROOT . '/website/lib/antifake_query.php');
preg_match_all('/^function (\w+)\(/m', $src, $m);
$functions = $m[1];
check(count($functions) > 50, 'lib/antifake_query.php defines its ' . count($functions) . ' functions');
$sample = static function (ReflectionParameter $p) {
    $type = $p->getType();
    $name = $type instanceof ReflectionNamedType ? $type->getName() : 'mixed';
    return match ($name) {
        'int' => 1,
        'string' => '1',
        'array' => ['1'],
        'bool' => true,
        default => null,
    };
};
$refused = 0;
foreach ($functions as $fn) {
    if (in_array($fn, AFT_PURE, true)) continue;
    $r = new ReflectionFunction($fn);
    $args = [];
    $values = [];
    foreach ($r->getParameters() as $i => $p) {
        $values[$i] = $sample($p);
        if ($p->isPassedByReference()) $args[$i] = &$values[$i];
        else $args[$i] = $values[$i];
    }
    try {
        $r->invokeArgs($args);
        throw new RuntimeException("$fn answered without an admin");
    } catch (AfRefusal $e) {
        $refused++;
    }
    // the guard comes first: nothing of the function runs before it
    // AF-14: the source as text, whatever line ends the checkout gave it
    $body = str_replace("\r\n", "\n", substr($src, strpos($src, "function $fn(")));
    $open = strpos($body, "{\n");
    check(str_starts_with(ltrim(substr($body, $open + 2)), 'af_guard();'), "$fn starts with af_guard()");
}
check($refused === count($functions) - count(array_intersect($functions, AFT_PURE)), "all $refused functions that read refuse without an admin");
foreach (AFT_PURE as $fn) {
    $body = str_replace("\r\n", "\n", substr($src, strpos($src, "function $fn(")));
    $body = substr($body, (int) strpos($body, "{\n"));
    $body = substr($body, 0, (int) strpos($body, "\n}\n"));
    check(!preg_match('/afq_|af_db\(|\$_SESSION|apcu_/', $body), "$fn reads nothing (a pure helper)");
}

// ---------------- every page of the group refuses ----------------
foreach (AF_ADMIN_PAGES as $page) {
    $GLOBALS['aft_errors'] = [];
    ob_start();
    admin_antifake($page);
    $out = ob_get_clean();
    check($GLOBALS['aft_errors'] === [403] && $out === '', "?p=admin&a=$page answers 403 and nothing else without an admin");
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['aft_errors'] = [];
admin_antifake('afsystem');
check($GLOBALS['aft_errors'] === [403], 'a POST to the group is refused too');
unset($_SERVER['REQUEST_METHOD']);
$admin = (string) file_get_contents(AFT_ROOT . '/website/pages/admin.php');
$hook = strpos($admin, "in_array(get_str('a', 12), AF_ADMIN_PAGES, true)");
check($hook !== false && $hook > strpos($admin, 'require_admin();') && substr_count(substr($admin, strpos($admin, 'function page_admin'), $hook - strpos($admin, 'function page_admin')), 'require_admin();') === 1,
    'pages/admin.php sends the group to pages/antifake.php only after require_admin()');

// ---------------- the password form only on af, afsettings and afsystem ----------------
$page = (string) file_get_contents(AFT_ROOT . '/website/pages/antifake.php');
$tokens = token_get_all($page);
$current = null;
$depth = 0;
$where = [];
foreach ($tokens as $i => $tk) {
    if (is_array($tk) && $tk[0] === T_FUNCTION && $depth === 0) {
        for ($j = $i + 1; is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE; $j++);
        $current = is_array($tokens[$j]) ? $tokens[$j][1] : null;
    }
    if ($tk === '{' || (is_array($tk) && in_array($tk[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $depth++;
    if ($tk === '}') {
        $depth--;
        if ($depth === 0) $current = null;
    }
    if (is_array($tk) && $tk[0] === T_STRING && in_array($tk[1], ['admin_reauth_fields', 'admin_reauth_guard', 'admin_reauth'], true)) $where[(string) $current] = true;
}
$allowed = ['af_post' => 'POST of af (the full view) and afsystem', 'af_page_reveal' => 'af', 'af_system_post' => 'afsystem', 'af_system_link' => 'afsystem',
    'af_system_index' => 'afsystem', 'af_system_players' => 'afsystem', 'af_system_privacy' => 'afsystem',
    // 7.12.4: the acceptance of the known gaps, in the warnings of af (the overview) and afsystem (the connection)
    'af_gaps_ack_form' => 'af and afsystem'];
foreach (array_keys($where) as $fn) check(isset($allowed[$fn]), "the password is asked in $fn, a function of " . ($allowed[$fn] ?? '?'));
check(AF_REAUTH_PAGES === ['af', 'afsettings', 'afsystem'], 'the list of the pages with the password: af, afsettings, afsystem');
$boot = (string) file_get_contents(AFT_ROOT . '/website/lib/bootstrap.php');
check(str_contains($boot, "'af', 'afsettings', 'afsystem'], true)"), 'the captcha of the password is allowed (CSP) on the same three pages');
// the dispatcher sends the POST of a page outside the list nowhere near the password
check((bool) preg_match("/if \(\\\$a === 'afsystem'\) \{\s*af_system_post/", $page), 'only afsystem reaches af_system_post');

// ---------------- the words ----------------
$words = lang_words_antifake();
$all = site_translations();
// audit AM1-11: no key twice in a language (the later one wins and the earlier text is never shown): every key the
// source names is one entry of the arrays
preg_match_all("/(?:^\\s*|, )'[a-z0-9_]+' => (?!\\$)/m",(string) file_get_contents(AFT_ROOT . '/website/lib/lang_antifake.php'), $km);
same(count($words['en']) + count($words['pl']), count($km[0]), 'the language file names each key once a language');
$placeholders = static function (string $text): int {
    preg_match_all('/%%|%(?:(\d+)\$)?[+-]?[0-9]*(?:\.\d+)?[bcdeEfFgGosuxX]/', $text, $mm, PREG_SET_ORDER);
    $max = 0;
    $next = 1;
    foreach ($mm as $x) {
        if ($x[0] === '%%') continue;
        $pos = ($x[1] ?? '') !== '' ? (int) $x[1] : $next++;
        $max = max($max, $pos);
    }
    return $max;
};
// every call t('...'), af_lead('...', ...), af_empty('...', ...) of the AntiFake pages: [key or prefix*, arguments]
$calls = static function (string $file): array {
    $tokens = token_get_all((string) file_get_contents($file));
    $stack = [];
    $prev = null;
    $out = [];
    foreach ($tokens as $tk) {
        if (is_array($tk)) {
            if (in_array($tk[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
            if ($tk[0] === T_STRING) {
                $prev = $tk[1];
                continue;
            }
            if ($tk[0] === T_CONSTANT_ENCAPSED_STRING && $stack) {
                $top = &$stack[count($stack) - 1];
                if ($top['arg'] === 0 && $top['key'] === null && $top['tokens'] === 0) $top['key'] = substr($tk[1], 1, -1);
                unset($top);
            }
            if ($tk[0] === T_ELLIPSIS && $stack) $stack[count($stack) - 1]['spread'] = true;
            if ($stack) $stack[count($stack) - 1]['tokens']++;
            $prev = null;
            continue;
        }
        if ($tk === '(' || $tk === '[') {
            if ($stack) $stack[count($stack) - 1]['tokens']++;
            $stack[] = ['name' => $tk === '[' ? '[' : ($prev ?? '('), 'arg' => 0, 'key' => null, 'tokens' => 0, 'spread' => false, 'prefix' => false];
        } elseif ($tk === ')' || $tk === ']') {
            $f = array_pop($stack);
            // every constant key (a shared one like confirm_cancel too: a missing one shows its name), and the af_ keys
            // built from a known set
            if ($f !== null && in_array($f['name'], ['t', 'af_lead', 'af_empty'], true) && $f['key'] !== null
                && (str_starts_with($f['key'], 'af_') || $f['key'] === 'adm_group_antifake' || !$f['prefix'])) {
                $out[] = [$f['key'] . ($f['prefix'] ? '*' : ''), $f['arg'], $f['spread']];
            }
        } elseif ($tk === ',' && $stack) {
            $stack[count($stack) - 1]['arg']++;
        } elseif ($tk === '.' && $stack) {
            $top = &$stack[count($stack) - 1];
            if ($top['arg'] === 0 && $top['key'] !== null) $top['prefix'] = true;
            unset($top);
        } elseif ($stack) {
            $stack[count($stack) - 1]['tokens']++;
        }
        $prev = null;
    }
    return $out;
};
$prefixes = [
    'af_menu_*' => array_merge(['antifake'], AF_ADMIN_PAGES),
    'af_state_*' => ['ok', 'not_configured', 'panel_db_down', 'no_index_tables', 'worker_never_ran', 'down', 'no_tables', 'mirror_only', 'format_unknown', 'worker_down', 'index_stale'],
    'af_tab_*' => array_values(array_unique(array_merge(...array_values(AF_TABS)))),
    'af_dow_*' => range(1, 7), 'af_dow_short_*' => range(1, 7), 'af_mon_*' => range(1, 12), 'af_mon_full_*' => range(1, 12),
    'af_label_*' => ['never', 'after', 'turns'], 'af_verdict_*' => [1, 2, 3],
    'af_in_*' => ['all', 'names', 'similar', 'steam', 'computer', 'address', 'number'],
    'af_match_*' => ['steam', 'computer', 'address', 'old_name', 'similar'],
    'af_acc_state_*' => [1, 2, 3, 4], 'af_acc_note_*' => [1, 2, 3, 4], 'af_kind_*' => ['steam', 'computer', 'address'],
    'af_hint_*' => ['place', 'net16', 'handovers'], 'af_multi_lead_*' => ['watch', 'all', 'judged', 'computers', 'addresses', 'places', 'stats'],
    'af_whoelse_*' => ['steam', 'computer', 'address'], 'af_geo_*' => array_keys(AF_GEO_FIELDS), 'af_flag_*' => ['proxy', 'hosting', 'mobile', 'new_ip', 'new_hwid', 'unknown'],
    'af_site_*' => ['sent', 'not_connected', 'failed'], 'af_archive_*' => AF_ARCHIVE_PAUSES, 'af_game_scope_*' => [0, 1, 2],
    'af_act_*' => ['search', 'account_full', 'players_full', 'reveal_on', 'reveal_off', 'places_full', 'visits_full', 'export', 'verdict', 'settings', 'shared', 'retire', 'map',
        'site', 'rebuild', 'verify', 'own_view', 'archive_remove', 'archive_pause', 'archive_accept', 'gaps_ack', 'gaps_unack'],
    // 7.11.0 (M2): the settings, the requests, the decisions, the words of the background service
    'af_set_why_*' => ['retired', 'unpublished', 'old', 'offline', 'web_off', 'web_restart', 'no_file', 'none'], 'af_set_group_*' => AF_SET_GROUPS,
    'af_req_state_*' => ['waiting', 'running', 'expired', 'done', 'refused', 'failed', 'unknown'], 'af_set_kind_*' => ['settings', 'shared', 'retire'],
    'af_verdict_btn_*' => [1, 2, 3], 'af_scope_*' => AF_SET_SCOPES, 'af_job_kind_*' => ['site', 'rebuild', 'verify', 'links', 'gaps_ack', 'gaps_unack'],
    'af_set_k_*' => array_map(static fn(string $n): string => strtolower(str_replace('.', '_', $n)), array_keys(AF_SET)),
    'af_set_d_*' => array_map(static fn(string $n): string => strtolower(str_replace('.', '_', $n)), array_keys(AF_SET)),
];
// the warnings the library raises
preg_match_all("/\\\$w\[\] = \['([a-z_0-9]+)'/", (string) file_get_contents(AFT_ROOT . '/website/lib/antifake.php'), $wm);
$prefixes['af_warn_*'] = array_values(array_unique($wm[1]));
check(in_array('site_pending', $prefixes['af_warn_*'], true), 'the warnings include site_pending (decision 0)');
// a text that keeps its placeholder for a script: the countdown, and the teleports of the map view (replay_labels)
$template = static fn(string $k): bool => $k === 'af_reveal_left' || preg_match('/^tle_(tip|event)_/', $k) === 1;
$keys = 0;
foreach (['pages/antifake.php', 'pages/admin.php', 'lib/layout.php', 'pages/antifake_settings.php', 'lib/antifake_requests.php'] as $file) {
    foreach ($calls(AFT_ROOT . '/website/' . $file) as [$key, $argc, $spread]) {
        $expanded = str_ends_with($key, '*') ? array_map(static fn($s): string => substr($key, 0, -1) . $s, $prefixes[$key] ?? throw new RuntimeException("$file: no known set for $key")) : [$key];
        foreach ($expanded as $k) {
            foreach (['en', 'pl'] as $l) {
                if (!isset($all[$l][$k])) throw new RuntimeException("$file: missing $l word $k");
                $need = $placeholders($all[$l][$k]);
                if (!$spread && $argc > 0 && $need > $argc) throw new RuntimeException("$file: $k ($l) needs $need arguments, the call gives $argc");
                if (!$spread && $argc === 0 && $need > 0 && !$template($k)) throw new RuntimeException("$file: $k ($l) is shown with its placeholder");
            }
            $keys++;
        }
    }
}
check($keys > 600, "every one of the $keys words the panel asks for exists in English and Polish, with enough arguments");
// and every other word-like literal of the page (a title chosen by a condition, a label from an array) exists too; the
// names of the icons are not words
preg_match_all("/'(af_[a-z0-9_]+)'(?!\s*\.)/", $page, $lm);
// the names of the icons and of the keys of the session are not words
$icons = array_merge(array_values(AF_ICON), ['af_ref_key']);
$literal = 0;
$missing = [];
foreach (array_unique($lm[1]) as $k) {
    if (in_array($k, $icons, true)) continue;
    foreach (['en', 'pl'] as $l) if (!isset($all[$l][$k])) $missing[] = "$k ($l)";
    $literal++;
}
check($missing === [], 'pages/antifake.php: literals that are no words: ' . implode(', ', $missing));
check($literal > 400, "all $literal word-like literals of pages/antifake.php are words in both languages");
// every function of AntiFake the page calls exists with the panel's own libraries; the worker's (the index, the
// archive) are not loaded by the panel
$bare = '';
foreach (token_get_all($page) as $tk) $bare .= is_array($tk) ? (in_array($tk[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING], true) ? ' ' : $tk[1]) : $tk;
preg_match_all('/\b(afq?_[a-z0-9_]+)\s*\(/', $bare, $fm);
foreach (array_unique($fm[1]) as $fn) check(function_exists($fn), "pages/antifake.php calls $fn, which the panel's libraries define");
$loaded = implode("\n", get_included_files());
check(!str_contains($loaded, 'antifake_index.php') && !str_contains($loaded, 'antifake_archive.php'), "the panel does not load the worker's libraries");
check(count($fm[1]) > 60, count(array_unique($fm[1])) . ' functions of AntiFake called by the page');
// no hidden field of the panel carries an address, a computer or a Steam id (a masked page would hold it in full):
// every computed hidden value is one of these; "who else" names its entry by a keyed reference of the session
const AFT_HIDDEN = ['back' => 'h($back)', 'span' => '$span', 's' => 'h((string) server_scope_param())', 'n' => 'af_no($id)', 'kind' => 'h($k)',
    'country' => 'h($country)', 'ref' => 'h(af_entry_ref($k, $value))',
    // 7.12.4: the newest known gap the admin accepts (a time of afa_gaps.found_at, checked by the page and the worker)
    'upto' => 'h($upto)'];
preg_match_all('/hidden" name="([a-z_]+)" value="\'\s*\.\s*(.+?)\s*\.\s*\'"/s', $page, $hm, PREG_SET_ORDER);
check(count($hm) >= 7, count($hm) . ' computed hidden fields');
foreach ($hm as [, $hname, $hexpr]) {
    check((AFT_HIDDEN[$hname] ?? null) === preg_replace('/\s+/', ' ', $hexpr), "the hidden field $hname holds $hexpr");
}
$_SESSION = [];
$ref = af_entry_ref('address', '198.18.43.68');
check(preg_match('/^[0-9a-f]{16}$/D', $ref) === 1 && $ref === af_entry_ref('address', '198.18.43.68'), 'the reference of an entry: 16 hex digits, the same within the session');
check($ref !== af_entry_ref('computer', '198.18.43.68') && $ref !== af_entry_ref('address', '198.18.43.69'), 'another kind or value, another reference');
$_SESSION = [];
check($ref !== af_entry_ref('address', '198.18.43.68'), 'another session, another reference (no bare hash of the address)');
// audit AM1-01: "who else" puts a value of the card into the search; the field of Players holds it whole only in the
// full view - masked, the field is empty and the chip shows the masked value; what the admin typed stays as typed
same(['', '198.18.*.*'], af_search_field(['q' => '198.18.43.68', 'in' => 'address', 'entry' => true], false), 'who else: an address of the card, masked view');
same(['', 'A1B***'], af_search_field(['q' => 'A1B2C3D4E5F60718', 'in' => 'computer', 'entry' => true], false), 'who else: a computer, masked view');
same(['', '765***'], af_search_field(['q' => '76561198000000000', 'in' => 'steam', 'entry' => true], false), 'who else: a Steam account, masked view');
same(['198.18.43.68', ''], af_search_field(['q' => '198.18.43.68', 'in' => 'address', 'entry' => true], true), 'who else in the full view: whole');
same(['Kowal', ''], af_search_field(['q' => 'Kowal', 'in' => 'names', 'entry' => true], false), 'who else of a name: a name is never masked');
same(['198.18.43.68', ''], af_search_field(['q' => '198.18.43.68', 'in' => 'address'], false), 'a phrase the admin typed stays as typed');
same(['', ''], af_search_field(null, false), 'no search');
$GLOBALS['aft_admin'] = true;
$token = af_search_put('198.18.43.68', 'address', 75, true);
same(true, af_search_get($token)['entry'] ?? null, 'the session keeps where the phrase came from');
check(empty(af_search_get(af_search_put('198.18.43.68', 'address'))['entry']), 'a typed phrase is no entry of a card');
$GLOBALS['aft_admin'] = false;
$pageSrc = aft_source(AFT_ROOT . '/website/pages/antifake.php');
check(str_contains($pageSrc, "af_search_put(\$value, \$k, 75, true)"), 'who else marks its phrase as an entry of a card');
check(!str_contains($pageSrc, "h((string) (\$search['q'] ?? ''))"), 'the search field never prints the stored phrase as it is');
// audit AM1-05: the consent hint of the panel is the command of the unit (its user, its file of the worker)
$unitSrc = aft_source(AFT_ROOT . '/website/tools/zitrostats-antifake.service');
preg_match('/^User=(\S+)$/m', $unitSrc, $um);
preg_match('/^Environment=ZS_AF_WORKER_CONFIG=(\S+)$/m', $unitSrc, $cm);
check(isset($um[1], $cm[1]) && str_contains($pageSrc, "'sudo -u {$um[1]} env ZS_AF_WORKER_CONFIG={$cm[1]} php '") && !str_contains($pageSrc, 'antifake-worker.json'),
    'the consent hint names the user and the file of zitrostats-antifake.service');
// audit AM1-04: every full view switched on is an entry of its own (the limit of 10 an hour counts the journal); the
// same search of one admin within 10 minutes stays one entry
$GLOBALS['aft_admin'] = true;
$jdb = aft_pdo();
foreach (aft_ddl(AFT_ROOT . '/website/tools/antifake.sql') as $s) $jdb->exec($s);
af_db($jdb);
for ($i = 0; $i < 3; $i++) af_audit('reveal_on', null, '', '', 'test');
for ($i = 0; $i < 3; $i++) af_audit('search', 5, 'address', '198.18.43.68', 'test');
same(3, af_audit_count('reveal_on', 3600), 'three full views switched on: three entries of the journal');
same(1, af_audit_count('search', 3600), 'the same search three times within 10 minutes: one entry');
same('198.18.*.*', (string) $jdb->query("SELECT target_show FROM afx_audit WHERE action = 'search'")->fetchColumn(), 'the journal keeps an address masked');
$GLOBALS['aft_admin'] = false;
// audit AM1-10: a paused archive names its reasons in words, not as the keys of afa_state
$paused = t('af_warn_archive_paused', ...af_warning_args('archive_paused', ['pause_source,pause_clock']));
check(str_contains($paused, t('af_archive_pause_source') . '; ' . t('af_archive_pause_clock')) && !str_contains($paused, 'pause_'), 'a paused archive names its reasons in words');
same(['3', '0'], af_warning_args('map_missing', [3, 0]), 'the values of other warnings as they are');
foreach (['en', 'pl'] as $lng) {
    foreach (['source', 'holes', 'accounts', 'retention', 'clock'] as $p) check(($words[$lng]['af_archive_pause_' . $p] ?? '') !== '', "$lng: the words of pause_$p");
}
// the cards of the entries take their title with the count
foreach (['af_card_names', 'af_card_computers', 'af_card_addresses'] as $k) check($placeholders($words['en'][$k]) === 1 && $placeholders($words['pl'][$k]) === 1, "$k shows the count");

echo "antifake panel: the queries and the pages refuse without an admin, the password only on af, afsettings and afsystem, every word in place\n";
