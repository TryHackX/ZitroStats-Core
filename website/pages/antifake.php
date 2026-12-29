<?php
// AntiFake Extended in the admin panel: the frame of its pages, the pieces they share, the forms (POST), the full view and
// Overview; the other pages are in antifake_players.php (Players, an account), antifake_multi.php (Multi-accounts),
// antifake_activity.php, antifake_settings.php and antifake_system.php. Reached from page_admin() (pages/admin.php) for the
// keys of AF_ADMIN_PAGES after require_admin(); every read goes through lib/antifake_query.php (af_guard). Addresses,
// computers and Steam accounts are masked unless the full view is on (one page asks the password again: a=af&do=reveal);
// what an admin looks at in the full view and every change is written to the journal (afx_audit). No script in the page
// (CSP): assets/antifake.js.
declare(strict_types=1);

require_once __DIR__ . '/../lib/antifake_query.php';
// the names of the countries for the codes of the pages (a tooltip)
require_once __DIR__ . '/../lib/countries.php';
// AntiFake settings, decisions about pairs, groups, the words of the background service
require_once __DIR__ . '/antifake_settings.php';
require_once __DIR__ . '/antifake_players.php';
require_once __DIR__ . '/antifake_multi.php';
require_once __DIR__ . '/antifake_activity.php';
require_once __DIR__ . '/antifake_system.php';

const AF_TABS = ['afmulti' => ['watch', 'all', 'judged', 'groups', 'computers', 'addresses', 'places', 'stats'],
    'afactivity' => ['visits', 'visitors', 'days', 'places'], 'afsystem' => ['link', 'index', 'players', 'privacy', 'log']];
const AF_ICON = ['af' => 'af_overview', 'afplayers' => 'af_players', 'afaccount' => 'af_players', 'afpair' => 'af_multi', 'afmulti' => 'af_multi',
    'afactivity' => 'af_activity', 'afsettings' => 'filters', 'afsystem' => 'af_system'];
const AF_SPANS = [1, 7, 30, 0];
const AF_PLAYER_FILTERS = ['country', 'last', 'steam', 'bans', 'link', 'links'];   // the filters of Players (GET; a search and "who else" keep them)

function admin_antifake(string $a): void
{
    header('Cache-Control: private, no-store');
    if (!is_admin()) {
        page_error(403, t('form_expired'));
        return;
    }
    if (!in_array($a, AF_ADMIN_PAGES, true)) $a = 'af';
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            af_post($a);
            return;
        }
        $st = af_state();
        if (!$st['features']['read'] && !($a === 'afsystem' && in_array($st['code'], ['worker_down', 'index_stale', 'down', 'worker_never_ran', 'building'], true))) {
            af_shell(['afaccount' => 'afplayers', 'afpair' => 'afmulti'][$a] ?? $a, t('af_menu_' . $a), AF_ICON[$a]);
            af_unavailable($st);
            page_foot();
            return;
        }
        $GLOBALS['ZS_AF_WATCH'] = af_watch_count();
        match ($a) {
            'af' => get_str('do', 10) === 'reveal' ? af_page_reveal() : af_page_overview(),
            'afplayers' => af_page_players(),
            'afaccount' => af_page_account(),
            'afpair' => af_page_pair(),
            'afmulti' => af_page_multi(),
            'afactivity' => af_page_activity(),
            'afsettings' => af_page_settings(),
            default => af_page_system(),
        };
    } catch (AfRefusal $e) {
        // the half of the page drawn so far goes: the error has a page of its own
        if (ob_get_level() > 0) ob_clean();
        page_error(403, t('form_expired'));
    } catch (PDOException $e) {
        error_log('ZitroStats website: AntiFake panel: database error ' . ($e->errorInfo[1] ?? $e->getCode()));
        if (ob_get_level() > 0) ob_clean();
        page_error(503, t('af_db_error'));
    }
}

// ---------------- the frame ----------------

function af_url(string $a, array $more = []): string
{
    return url(['p' => 'admin', 'a' => $a] + $more);
}

// where the full view returns to: the key of a page, its tab, an account number - two of a pair (a whitelist, never an address)
function af_back_key(string $a, string $tab = '', int $no = -1): string
{
    return $a . ($tab !== '' ? '.' . $tab : '') . ($no >= 0 ? '.' . $no : '');
}

// What a list was showing (the page, the order, the filters, the word of a search in the session), kept in the session by
// the key of its page: a form of the list comes back to the same view. Half an hour, the last dozen of pages.
const AF_BACK_ARGS = ['page', 'ps', 'pp', 'vpage', 'order', 'country', 'last', 'steam', 'bans', 'link', 'links', 'q', 'geo', 'min', 'signal', 'played', 'text',
    'days', 'undone', 'span', 'day', 'from', 'to', 'srv', 'table', 'net', 'server', 'period', 'place', 'who', 'hints', 'action'];

function af_back_keep(string $key): void
{
    if (!session_need()) return;
    $args = [];
    foreach (AF_BACK_ARGS as $k) {
        $v = $_GET[$k] ?? null;
        if (is_string($v) && $v !== '' && strlen($v) <= 160 && preg_match('/^[^[:cntrl:]]+$/Du', $v)) $args[$k] = $v;
    }
    $kept = array_filter((array) ($_SESSION['back_af'] ?? []), static fn($r): bool => is_array($r) && ($r['t'] ?? 0) > time() - 1800);
    unset($kept[$key]);
    if ($args) $kept[$key] = ['t' => time(), 'q' => $args];
    $_SESSION['back_af'] = array_slice($kept, -12, null, true);
}

function af_back_url(string $key): string
{
    $parts = explode('.', $key);
    $a = $parts[0];
    if (!in_array($a, AF_ADMIN_PAGES, true)) return af_url('af');
    $more = [];
    foreach (array_slice($parts, 1, 2) as $p) {
        if (preg_match('/^\d{1,9}$/D', $p) && in_array($a, ['afaccount', 'afpair'], true)) $more[$a === 'afpair' && isset($more['n']) ? 'm' : 'n'] = (int) $p;
        elseif (in_array($p, AF_TABS[$a] ?? [], true)) $more['tab'] = $p;
    }
    $kept = $_SESSION['back_af'][$key] ?? null;
    if (is_array($kept) && $kept['t'] > time() - 1800) $more += $kept['q'];
    return af_url($a, $more);
}

function af_shell(string $menu, string $title, string $icon, string $back = ''): void
{
    if ($back !== '') af_back_keep($back);
    page_head($title, 'admin');
    admin_tabs($menu);
    $site = af_site_settings();
    echo '<div class="af-head"><h1>' . site_icon($icon) . h($title) . '</h1><span class="dim af-shared">' . h(t('af_shared_db', af_db_names())) . '</span>';
    echo head_tools(!empty($site['mask_default']) && !af_reveal_active() && $back !== ''
        ? '<a class="btn af-reveal-link" href="' . h(af_url('af', ['do' => 'reveal', 'back' => $back])) . '">' . site_icon('preview') . h(t('af_reveal_button')) . '</a>' : '');
    echo '</div>';
    if (!empty($site['mask_default']) && af_reveal_active()) {
        $until = af_reveal_until();
        echo '<div class="note info af-reveal-bar" data-af-secs="' . max(0, $until - time()) . '" data-af-left="' . h(t('af_reveal_left')) . '"><span>' . site_icon('preview')
            . h(t('af_reveal_until', date('H:i', $until))) . ' <span class="af-countdown dim"></span></span><form method="post" action="' . h(af_url('af')) . '">'
            . csrf_field() . '<input type="hidden" name="back" value="' . h($back) . '"><button class="small" name="do" value="hide">' . site_icon('hidden')
            . h(t('af_reveal_hide')) . '</button></form></div>';
    }
    echo '<script defer src="' . h(asset('antifake.js')) . '"></script>';
}

// the names of the ZitroStats servers that share the database of AntiFake ("Climb + RSCS")
function af_db_names(): string
{
    $names = [];
    $servers = cfg('servers', []);
    foreach (array_keys(af_state()['map']) as $zs) $names[] = (string) ($servers[$zs] ?? ('#' . $zs));
    if (!$names) {
        foreach (af_servers() as $s) {
            if (!$s['retired']) $names[] = $s['name'] !== '' ? $s['name'] : '#' . $s['id'];
        }
    }
    return $names ? implode(' + ', $names) : '—';
}

// the card of a website without a working connection
function af_unavailable(array $st): void
{
    echo '<section class="card"><h2>' . site_icon('warning') . h(t('af_unavailable_title')) . '</h2><p>' . h(t('af_state_' . $st['code'], '')) . '</p>'
        . '<p class="dim">' . h(t('af_unavailable_help')) . '</p></section>';
}

function af_lead(string $key, ...$args): string
{
    return '<p class="dim data-lead">' . h(t($key, ...$args)) . '</p>';
}

function af_empty(string $key, ...$args): string
{
    return '<p class="dim af-empty">' . h(t($key, ...$args)) . '</p>';
}

function af_tabs(string $a, string $on, array $counts = []): void
{
    echo '<nav class="tabs af-tabs" aria-label="' . h(t('af_menu_' . $a)) . '">';
    foreach (AF_TABS[$a] as $tab) {
        $count = isset($counts[$tab]) ? '<span class="tab-count">' . fmt_num($counts[$tab]) . '</span>' : '';
        echo '<a class="tab' . ($tab === $on ? ' on' : '') . '"' . ($tab === $on ? ' aria-current="page"' : '') . ' href="' . h(af_url($a, ['tab' => $tab])) . '">'
            . h(t('af_tab_' . $tab)) . $count . '</a>';
    }
    echo '</nav>';
}

function af_tab(string $a): string
{
    $tab = get_str('tab', 10);
    return in_array($tab, AF_TABS[$a], true) ? $tab : AF_TABS[$a][0];
}

// ---------------- small pieces ----------------

// "Kowal #11" linking to the account (the number of the game)
function af_acc(int $id, string $name): string
{
    return '<a class="af-acc" href="' . h(af_url('afaccount', ['n' => af_no($id)])) . '">' . h($name !== '' ? $name : t('af_no_name')) . ' ' . af_num($id) . '</a>';
}

function af_num(int $id): string
{
    return '<span class="af-no" title="' . h(t('af_no_tip')) . '">#' . af_no($id) . '</span>';
}

// how long ago a date of AntiFake was (the game's clock), '' for none
function af_when_text(?string $dt): string
{
    if ($dt === null || $dt === '' || strpos($dt, '0000') === 0) return '';
    $t = af_unix(substr($dt, 0, 19));
    if ($t === null) return '';
    $age = max(0, af_game_now() - $t);
    return $age < 60 ? t('soc_now') : ($age < 3600 ? t('soc_ago_min', intdiv($age, 60)) : ($age < 86400 ? t('soc_ago_h', intdiv($age, 3600))
        : ($age < 2 * 86400 ? t('soc_ago_day') : ($age < 30 * 86400 ? t('soc_ago_days', intdiv($age, 86400)) : substr($dt, 0, 10)))));
}

// the same for a cell or a sentence, the date itself in the hint
function af_when(?string $dt): string
{
    $text = af_when_text($dt);
    if ($text === '') return '<span class="dim">—</span>';
    // a date or "2 hours ago" in one piece (the cells of a table on a phone may break a word anywhere)
    return '<time class="nowrap" datetime="' . h(str_replace(' ', 'T', substr($dt, 0, 19))) . '" title="' . h(substr($dt, 0, 16)) . '">' . h($text) . '</time>';
}

function af_day_text(string $day): string
{
    $t = (int) af_unix($day . ' 00:00:00');
    $dow = (int) gmdate('N', $t);
    return t('af_dow_' . $dow) . ' ' . (int) gmdate('j', $t) . ' ' . t('af_mon_' . (int) gmdate('n', $t)) . ' ' . gmdate('Y', $t);
}

// the flags of a visit as words (never a colour alone)
function af_flags(int $flags): string
{
    $out = '';
    foreach ([1 => ['af_flag_proxy', 'warn'], 2 => ['af_flag_hosting', 'warn'], 4 => ['af_flag_mobile', 'info'], 8 => ['af_flag_new_ip', 'info'],
        16 => ['af_flag_new_hwid', 'info'], 32 => ['af_flag_unknown', '']] as $bit => [$key, $class]) {
        if ($flags & $bit) $out .= '<span class="badge ' . $class . '">' . h(t($key)) . '</span> ';
    }
    return trim($out);
}

function af_conf(int $c): string
{
    $class = $c >= 80 ? 'ok' : ($c >= 50 ? 'warn' : 'bad');
    return '<span class="badge ' . $class . '" title="' . h(t('af_confidence')) . '">' . $c . '%</span>';
}

// the place of an address: country, region, city, provider (masked view); the host and the postal code in the full view
function af_place(?array $g, bool $full = false): string
{
    if ($g === null) return '<span class="dim">—</span>';
    $kind = (int) ($g['proxy'] ?? 0) ? t('af_conn_proxy') : ((int) ($g['hosting'] ?? 0) ? t('af_conn_hosting') : ((int) ($g['mobile'] ?? 0) ? t('af_conn_mobile') : ''));
    $out = af_place_text((string) ($g['country_code'] ?? ''), (string) ($g['region'] ?? ''), (string) ($g['city'] ?? ''), (string) ($g['isp'] ?? ''));
    if ($kind !== '') $out .= ' <span class="badge warn">' . h($kind) . '</span>';
    if ($full && (($g['reverse_dns'] ?? '') !== '' || ($g['zip'] ?? '') !== '')) {
        $out .= '<br><span class="dim small">' . h(trim((string) ($g['reverse_dns'] ?? '') . ' ' . (string) ($g['zip'] ?? ''))) . '</span>';
    }
    return $out;
}

// "PL · Mazowieckie · Warszawa · provider" as HTML: the code of the country with its name in a tooltip, the
// empty parts left out
function af_place_text(string $country, string ...$rest): string
{
    $parts = array_map('h', array_values(array_filter($rest, 'strlen')));
    if ($country !== '') array_unshift($parts, country_abbr($country));
    return implode(' · ', $parts);
}

// what ties a pair: computer, Steam, address (n), network, the name
function af_why(int $bits, int $sim, int $pc = 0, int $ip = 0): string
{
    $out = [];
    if ($bits & AF_LINK_COMPUTER) $out[] = $pc > 1 ? t('af_why_computers', $pc) : t('af_why_computer');
    if ($bits & AF_LINK_STEAM) $out[] = t('af_why_steam');
    if ($bits & AF_LINK_ADDRESS) $out[] = $ip > 1 ? t('af_why_addresses', $ip) : t('af_why_address');
    if (($bits & AF_LINK_NETWORK) && !($bits & AF_LINK_ADDRESS)) $out[] = t('af_why_network');
    if ($sim >= 60) $out[] = t('af_why_name', $sim);
    return h(implode(' · ', $out));
}

// the way from a pair of a list to its page: what speaks for one person and what against it
function af_pair_link(int $a, int $b): string
{
    return '<a class="af-pair-link small" href="' . h(af_url('afpair', ['n' => af_no($a), 'm' => af_no($b)])) . '">' . h(t('af_pair_open')) . '</a>';
}

function af_score(int $score): string
{
    $rules = af_rules();
    $class = $score >= $rules['report'] ? 'bad' : ($score >= 25 ? 'warn' : 'info');
    return '<span class="badge ' . $class . ' af-score" title="' . h(t('af_score_tip')) . '">' . $score . '</span>';
}

// the days of a pair: "0 · 14 · 9" with the window and the labels
function af_days_cell(array $p, string $nameA = '', string $nameB = ''): string
{
    if (($p['days_from'] ?? null) === null) return '<span class="dim" title="' . h(t('af_days_pending')) . '">…</span>';
    $from = substr((string) $p['days_from'], 0, 10);
    $window = (int) round(((int) af_unix(af_today() . ' 00:00:00') - (int) af_unix($from . ' 00:00:00')) / 86400) + 1;
    $labels = af_days_labels((int) $p['days_both'], (int) $p['days_a'], (int) $p['days_b'], (int) $p['day_turns'], $window);
    $title = t('af_days_title', (int) $p['days_both'], (int) $p['days_a'], $nameA !== '' ? $nameA : 'A', (int) $p['days_b'], $nameB !== '' ? $nameB : 'B',
        (int) $p['day_turns']) . ((int) $p['days_skipped'] > 0 ? ' ' . t('af_days_skipped', (int) $p['days_skipped']) : '');
    $out = '<span class="af-days nowrap" title="' . h($title) . '">' . (int) $p['days_both'] . ' · ' . (int) $p['days_a'] . ' · ' . (int) $p['days_b'] . '</span>';
    foreach ($labels as $l) $out .= ' <span class="badge ' . ($l === 'never' ? 'warn' : 'info') . '">' . h(t('af_label_' . $l)) . '</span>';
    // the first day of the pair's window, not of the archive: a year back, or the first whole day of the data of
    // both accounts (af_pattern_from); the tooltip says so
    return $out . '<br><span class="dim small nowrap" title="' . h(t('af_days_since_tip')) . '">' . h(t('af_days_since', $from)) . '</span>';
}

// what a column means, in the tooltip of its sortable heading (order_header), before how to sort by it
function af_th_tip(string $th, string $tip): string
{
    return (string) preg_replace_callback('/ title="([^"]*)"/', static fn(array $m): string => ' title="' . h($tip) . ' · ' . $m[1] . '"', $th, 1);
}

// a date of the column "Last (A / B)": the day always (a column of the same kind of values), the time and how
// long ago in the tooltip
function af_when_day(?string $dt): string
{
    if ($dt === null || $dt === '' || strpos($dt, '0000') === 0) return '<span class="dim">—</span>';
    $t = af_unix(substr($dt, 0, 19));
    if ($t === null) return '<span class="dim">—</span>';
    $age = max(0, af_game_now() - $t);
    $ago = $age < 60 ? t('soc_now') : ($age < 3600 ? t('soc_ago_min', intdiv($age, 60)) : ($age < 86400 ? t('soc_ago_h', intdiv($age, 3600))
        : ($age < 2 * 86400 ? t('soc_ago_day') : t('soc_ago_days', intdiv($age, 86400)))));
    return '<time class="nowrap" datetime="' . h(str_replace(' ', 'T', substr($dt, 0, 19))) . '" title="' . h(substr($dt, 0, 16) . ' · ' . $ago) . '">' . h(substr($dt, 0, 10)) . '</time>';
}

// the verdict of a pair as a badge
function af_verdict(int $v): string
{
    return '<span class="badge ' . ($v === 1 ? 'bad' : 'info') . '">' . h(t('af_verdict_' . $v)) . '</span>';
}

// the servers of a visit (the mask of AntiFake 2.2.0), else "—"
function af_servers_of(int $mask): string
{
    if ($mask === 0) return '<span class="dim">—</span>';
    $names = [];
    foreach (af_servers() as $s) {
        if ($s['id'] >= 1 && $s['id'] <= 16 && ($mask & (1 << ($s['id'] - 1)))) $names[] = $s['name'] !== '' ? $s['name'] : '#' . $s['id'];
    }
    return h($names ? implode(', ', $names) : '—');
}

function af_select(string $name, string $label, array $options, string $value): string
{
    $out = '<label class="af-field">' . h($label) . ' <select name="' . h($name) . '">';
    foreach ($options as $k => $text) $out .= '<option value="' . h((string) $k) . '"' . ((string) $k === $value ? ' selected' : '') . '>' . h($text) . '</option>';
    return $out . '</select></label>';
}

// the hidden fields of a GET form of the panel (the server, the page, the tab)
function af_get_fields(string $a, array $keep = []): string
{
    $out = '';
    if (all_servers_view() || count(cfg('servers', [])) > 1) $out .= '<input type="hidden" name="s" value="' . h((string) server_scope_param()) . '">';
    foreach (['p' => 'admin', 'a' => $a] + $keep as $k => $v) {
        if ($v !== '' && $v !== null) $out .= '<input type="hidden" name="' . h((string) $k) . '" value="' . h((string) $v) . '">';
    }
    return $out;
}

function af_countries_options(): array
{
    $out = ['' => t('af_any')];
    foreach (afq_rows('SELECT DISTINCT last_country FROM afx_accounts WHERE state = 0 AND last_country IS NOT NULL AND last_country <> \'\' ORDER BY last_country') as $r) {
        // a list opens no tooltip: the name stands beside the code ("PL · Polska")
        $out[(string) $r['last_country']] = country_label((string) $r['last_country']);
    }
    return $out;
}

function af_span_options(bool $all = true): array
{
    $out = [];
    foreach (AF_SPANS as $d) {
        if ($d === 0 && !$all) continue;
        $out[(string) $d] = $d === 0 ? t('af_span_all') : ($d === 1 ? t('af_span_24h') : t('af_span_days', $d));
    }
    return $out;
}

// the state of the index under a table: "index state: 3 s ago"
function af_index_line(): string
{
    $age = af_state()['beat_age'];
    return '<p class="dim small af-index-line">' . h(t('af_index_line', $age === null ? '—' : soc_ago(time() - (int) $age))) . '</p>';
}

// the rate of one admin (APCu; without it the library's limits stand)
function af_rate_ok(string $what, int $limit, int $seconds): bool
{
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return true;
    $key = 'zitrostats.af.rate.' . $what . '.' . hash('sha256', admin_name()) . '.' . intdiv(time(), $seconds);
    apcu_add($key, 0, $seconds + 5);
    return (int) apcu_inc($key) <= $limit;
}

// The reference of an entry in a form of the page: a keyed hash of this session (an address or a computer is never in
// the page while masked; a bare hash of an IPv4 address could be reversed)
function af_entry_ref(string $kind, string $value): string
{
    if (!is_string($_SESSION['af_ref_key'] ?? null)) $_SESSION['af_ref_key'] = bin2hex(random_bytes(16));
    return substr(hash_hmac('sha256', $kind . "\0" . $value, $_SESSION['af_ref_key']), 0, 16);
}

// What the search field of Players shows of a phrase: what the admin typed, as typed; a value taken from the card of an
// account ("who else": an address, a computer, a Steam account) whole only in the full view - else the field stays
// empty and a chip names the value masked. [the value of the field, the masked value for the chip or '']
function af_search_field(?array $search, bool $full): array
{
    $q = (string) ($search['q'] ?? '');
    $in = (string) ($search['in'] ?? 'all');
    if ($q === '' || $full || empty($search['entry']) || !in_array($in, ['steam', 'computer', 'address'], true)) return [$q, ''];
    return ['', af_show($in, $q, false)];
}

// What a search of Players looks among, for the journal and the limit of searches: 'steam', 'computer' or
// 'address', '' for a name or a number. "Everything" with a phrase shaped like no Steam id, address or number looks
// among the computers too (af_search_ids): when one starts with the phrase it is a search by computer, journaled like
// a search by address.
function af_search_audit_kind(string $q, string $in): string
{
    $kind = $in === 'all' ? af_search_kind($q) : $in;
    if ($in === 'all' && $kind === 'name' && trim($q) !== '' && af_search_ids($q, 'computer', 75)) $kind = 'computer';
    return in_array($kind, ['steam', 'computer', 'address'], true) ? $kind : '';
}

// the filters of Players a POST carries back (a search, a "who else" of the list): their values are in the address of
// the list already, none of them an address, a computer or a Steam id
function af_player_filters_posted(): array
{
    $keep = [];
    foreach (AF_PLAYER_FILTERS as $k) {
        $v = $_POST[$k] ?? '';
        if (is_string($v) && $v !== '' && $v !== '0') $keep[$k] = mb_substr($v, 0, 8);
    }
    return $keep;
}

// "Who else" of one value of an account: a button showing the value as the panel may show it now ($label, HTML), its
// form naming the entry by its reference of this session, never by its value (af_entry_ref); af_post finds the value
// again among the entries of the account, writes the journal and opens Players with the phrase in the session. $keep:
// the filters of Players to keep.
function af_whoelse_form(int $id, string $k, string $value, string $label, string $tip = '', array $keep = []): string
{
    $out = '<form method="post" action="' . h(af_url('afaccount')) . '" class="inline">' . csrf_field() . '<input type="hidden" name="do" value="whoelse">'
        . '<input type="hidden" name="n" value="' . af_no($id) . '"><input type="hidden" name="kind" value="' . h($k) . '"><input type="hidden" name="ref" value="'
        . h(af_entry_ref($k, $value)) . '">';
    foreach ($keep as $f => $v) {
        if (in_array($f, AF_PLAYER_FILTERS, true)) $out .= '<input type="hidden" name="' . h((string) $f) . '" value="' . h((string) $v) . '">';
    }
    return $out . '<button class="link" type="submit"' . ($tip !== '' ? ' title="' . h($tip) . '"' : '') . '>' . $label . '</button></form>';
}

// the Steam account or the computer of a row of Players: masked unless the full view is on, a button listing
// the accounts that used it too (the filters of the list kept); a dash when the account has none
function af_key_cell(int $id, string $k, string $value, array $keep): string
{
    if ($value === '') return '<span class="dim">—</span>';
    return af_whoelse_form($id, $k, $value, '<code>' . h(af_show($k, $value)) . '</code>', $k === 'steam' ? t('af_whoelse_steam') : t('af_whoelse_computer'), $keep);
}

// a computer of a visit: masked unless the full view is on, a dash for none
function af_computer_code(string $value, bool $full): string
{
    return $value === '' ? '<span class="dim">—</span>' : '<code>' . h(af_show('computer', $value, $full)) . '</code>';
}

// ---------------- the actions (POST) ----------------

function af_post(string $a): void
{
    $do = post_str('do', 12);
    $back = post_str('back', 40);
    if (!csrf_ok()) {
        flash('bad', t('form_expired'));
        redirect($back !== '' ? af_back_url($back) : af_url($a));
    }
    // the settings of the game servers and the decisions about pairs (pages/antifake_settings.php)
    if ($a === 'afsettings') {
        af_settings_post();
        return;
    }
    if ($do === 'verdict' && in_array($a, ['afmulti', 'afaccount'], true)) af_verdict_post($back);
    if ($a === 'af' && $do === 'reveal') {
        if (($why = admin_reauth()) !== '') {
            flash('bad', $why);
            redirect(af_url('af', ['do' => 'reveal', 'back' => $back]));
        }
        if (af_audit_count('reveal_on', 3600) >= AF_REVEAL_PER_HOUR) {
            flash('bad', t('af_reveal_limit', AF_REVEAL_PER_HOUR));
            redirect(af_back_url($back));
        }
        $minutes = (int) af_site_set('reveal_minutes');
        af_reveal_on($minutes);
        af_audit('reveal_on', null, '', '', t('af_audit_minutes', $minutes));
        flash('ok', t('af_reveal_on', $minutes));
        redirect(af_back_url($back));
    }
    if ($a === 'af' && $do === 'hide') {
        unset($_SESSION['af_reveal_until']);
        af_audit('reveal_off', null);
        redirect(af_back_url($back));
    }
    // "who else" of an entry of an account (af_card_entries, and the Steam account and the computer of a row of Players):
    // the value found again by its reference; from Players the filters of the list stay
    if ($a === 'afaccount' && $do === 'whoelse') {
        $kinds = ['names' => AF_KIND_NAME, 'steam' => AF_KIND_STEAM, 'computer' => AF_KIND_COMPUTER, 'address' => AF_KIND_ADDRESS];
        $k = post_str('kind', 10);
        $no = post_str('n', 10);
        $ref = post_str('ref', 16);
        $keep = af_player_filters_posted();
        $value = null;
        if (isset($kinds[$k]) && ctype_digit($no) && $ref !== '') {
            foreach (af_account_entries(af_id((int) $no), $kinds[$k]) as $r) {
                if (hash_equals(af_entry_ref($k, (string) $r['value']), $ref)) {
                    $value = (string) $r['value'];
                    break;
                }
            }
        }
        if ($value === null) {
            flash('bad', t('af_search_expired'));
            redirect(af_url('afplayers'));
        }
        if ($k !== 'names') {
            if (!af_rate_ok('search', AF_SEARCH_PER_MINUTE, 60)) {
                flash('bad', t('af_search_limit', AF_SEARCH_PER_MINUTE));
                redirect(af_url('afaccount', ['n' => $no]));
            }
            af_audit('search', af_id((int) $no), $k, $value, t('af_in_' . $k));
        }
        redirect(af_url('afplayers', ['q' => af_search_put($value, $k, 75, true)] + $keep));
    }
    if ($a === 'afplayers' && $do === 'search') {
        $q = post_str('q', 64);
        $in = post_str('in', 10);
        if (!in_array($in, ['all', 'names', 'similar', 'steam', 'computer', 'address', 'number'], true)) $in = 'all';
        $kind = af_search_audit_kind($q, $in);
        $keep = af_player_filters_posted();
        if ($q === '') redirect(af_url('afplayers', $keep));
        if (in_array($kind, ['steam', 'computer', 'address'], true)) {
            if (!af_rate_ok('search', AF_SEARCH_PER_MINUTE, 60)) {
                flash('bad', t('af_search_limit', AF_SEARCH_PER_MINUTE));
                redirect(af_url('afplayers', $keep));
            }
            af_audit('search', null, $kind, $q, t('af_in_' . $in));
        }
        redirect(af_url('afplayers', ['q' => af_search_put($q, $in, (int) post_str('sim', 3) ?: 75)] + $keep));
    }
    // a full value searched for in the journal and the fields of a place: kept in the session, never in an address
    if ($a === 'afsystem' && $do === 'logsearch') {
        $keep = [];
        foreach (['who' => 64, 'action' => 24, 'days' => 4] as $k => $max) {
            if (post_str($k, $max) !== '') $keep[$k] = post_str($k, $max);
        }
        $v = post_str('value', 64);
        redirect(af_url('afsystem', ['tab' => 'log'] + $keep + ($v !== '' ? ['v' => af_search_put($v, 'log')] : [])));
    }
    if ($a === 'afactivity' && $do === 'geosearch') {
        $g = [];
        foreach (array_keys(AF_GEO_FIELDS) as $k) {
            if (post_str('g' . $k, 48) !== '') $g[$k] = post_str('g' . $k, 48);
        }
        foreach (['proxy', 'hosting', 'mobile'] as $k) {
            if (post_str('g' . $k, 1) === '1') $g[$k] = true;
        }
        $keep = ['tab' => 'places', 'span' => post_str('span', 3), 'country' => post_str('country', 4)];
        redirect(af_url('afactivity', $keep + ($g ? ['geo' => af_search_put(json_encode($g, JSON_UNESCAPED_UNICODE), 'geo')] : [])) . '#af-geo');
    }
    if ($a === 'afsystem') {
        af_system_post($do);
        return;
    }
    flash('bad', t('adm_bad_action'));
    redirect(af_url($a));
}

// ---------------- the full view ----------------

function af_page_reveal(): void
{
    $back = get_str('back', 40);
    af_shell('af', t('af_reveal_title'), 'preview');
    $minutes = (int) af_site_set('reveal_minutes');
    echo '<section class="card af-narrow"><h2>' . site_icon('lock') . h(t('af_reveal_button')) . '</h2>' . af_lead('af_reveal_lead', $minutes)
        . '<form class="form site-settings" method="post" action="' . h(af_url('af')) . '">' . csrf_field() . '<input type="hidden" name="back" value="' . h($back) . '">'
        . admin_reauth_fields() . '<div class="af-actions"><button class="primary" name="do" value="reveal">' . site_icon('preview') . h(t('af_reveal_confirm')) . '</button>'
        . '<a class="btn" href="' . h(af_back_url($back)) . '">' . h(t('confirm_cancel')) . '</a></div></form></section>';
    page_foot();
}

// ---------------- Overview ----------------

function af_page_overview(): void
{
    af_shell('af', t('af_menu_af'), AF_ICON['af'], af_back_key('af'));
    $st = af_state();
    af_warnings($st);
    af_card_who();
    $o = af_overview();
    $d = $o['days'];
    $tiles = [t('af_tile_accounts') => ['value' => fmt_num($o['accounts']), 'title' => t('af_tile_accounts_tip')],
        t('af_tile_today') => ['value' => fmt_num($d['today']), 'detail' => $d['yesterday'] === null ? '' : t('af_tile_yesterday', $d['yesterday']), 'title' => t('af_tile_today_tip')],
        t('af_tile_7') => ['value' => fmt_num($d['d7']), 'detail' => $d['prev7'] === null ? '' : t('af_tile_prev7', $d['prev7']), 'title' => t('af_tile_7_tip')],
        t('af_tile_30') => ['value' => fmt_num($d['d30']), 'title' => t('af_tile_30_tip')],
        t('af_tile_new7') => ['value' => fmt_num($o['new7']), 'title' => t('af_tile_new7_tip')],
        t('af_tile_addresses') => fmt_num($o['addresses']), t('af_tile_places') => fmt_num($o['places']),
        t('af_tile_watch') => ['value' => fmt_num($o['watch']), 'title' => t('af_tile_watch_tip')]];
    $days = ['p' => 'admin', 'a' => 'afactivity', 'tab' => 'days'];
    echo '<div class="af-tiles">' . stat_tiles($tiles, '', [t('af_tile_accounts') => ['p' => 'admin', 'a' => 'afplayers'], t('af_tile_today') => $days, t('af_tile_7') => $days,
        t('af_tile_30') => $days, t('af_tile_new7') => ['p' => 'admin', 'a' => 'afplayers', 'order' => '-no'],
        t('af_tile_places') => ['p' => 'admin', 'a' => 'afactivity', 'tab' => 'places'], t('af_tile_watch') => ['p' => 'admin', 'a' => 'afmulti', 'tab' => 'watch']]) . '</div>';
    echo '<div class="admin-pair">';
    af_card_servers($st);
    af_card_retention();
    echo '</div><div class="admin-pair">';
    $series = af_days_series(30);
    echo '<section class="card"><h2>' . site_icon('chart') . '<a href="' . h(af_url('afactivity', ['tab' => 'days'])) . '">' . h(t('af_card_daily')) . '</a></h2>'
        . af_lead('af_card_daily_lead') . af_days_chart($series) . '</section>';
    $weeks = $o['weeks'];
    echo '<section class="card"><h2>' . site_icon('chart') . h(t('af_card_weeks')) . '</h2>' . af_lead('af_card_weeks_lead')
        . activity_chart(array_values($weeks), array_map(static fn(string $d): string => substr($d, 5), array_keys($weeks)), t('af_card_weeks'), 0) . '</section>';
    echo '</div><div class="admin-pair">';
    $vis = af_last_visitors(['from' => af_ago_dt(30)], [], 1, 10);
    echo '<section class="card"><h2>' . site_icon('recent') . '<a href="' . h(af_url('afactivity', ['tab' => 'visitors'])) . '">' . h(t('af_card_visitors')) . '</a></h2>';
    if (!$vis['rows']) echo af_empty('af_none_visits');
    else {
        echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_account')) . '</th><th>' . h(t('af_col_last')) . '</th><th>'
            . h(t('af_col_country')) . '</th></tr></thead><tbody>';
        foreach ($vis['rows'] as $r) {
            echo '<tr><td class="cell-main">' . af_acc((int) $r['account_id'], (string) $r['account_name']) . '</td><td>' . af_when((string) $r['last_start'])
                . '</td><td>' . country_abbr((string) ($r['last']['country'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
    // the small countries together, so no small group stands alone
    $countries = array_slice(af_country_groups(af_countries(30)), 0, 12);
    echo '<section class="card"><h2>' . site_icon('map_pin') . '<a href="' . h(af_url('afactivity', ['tab' => 'places'])) . '">' . h(t('af_card_countries')) . '</a></h2>'
        . af_lead('af_card_countries_lead');
    af_country_table($countries, false);
    echo '</section></div><div class="admin-pair">';
    $watch = af_pairs('watch', [], [], 1, 5);
    echo '<section class="card"><h2>' . site_icon('af_multi') . '<a href="' . h(af_url('afmulti')) . '">' . h(t('af_card_watch')) . '</a></h2>';
    if (!$watch['rows']) echo af_empty('af_none_watch', af_rules()['report']);
    else {
        echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_pair')) . '</th><th>' . h(t('af_col_score')) . '</th><th>'
            . h(t('af_col_why')) . '</th></tr></thead><tbody>';
        foreach ($watch['rows'] as $r) {
            echo '<tr><td class="cell-main">' . af_acc((int) $r['a'], (string) $r['a_name']) . ' ↔ ' . af_acc((int) $r['b'], (string) $r['b_name']) . '</td><td>'
                . af_score((int) $r['score']) . '</td><td>' . af_why((int) $r['bits'], (int) $r['name_sim'], (int) $r['shared_computers'], (int) $r['shared_addresses'])
                . ' ' . af_pair_link((int) $r['a'], (int) $r['b']) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
    $steam = $o['steam'];
    $vpn = $o['vpn'];
    $isps = af_places(30, '', 'isp', 10);
    echo '<section class="card"><h2>' . site_icon('account') . h(t('af_card_steam')) . '</h2><dl class="af-dl">'
        . '<dt>' . h(t('af_steam_with')) . '</dt><dd>' . fmt_num((int) ($steam['steam'] ?? 0)) . ' / ' . fmt_num($o['accounts']) . '</dd>'
        . '<dt>' . h(t('af_steam_vac')) . '</dt><dd>' . fmt_num((int) ($steam['vac'] ?? 0)) . '</dd>'
        . '<dt>' . h(t('af_steam_game')) . '</dt><dd>' . fmt_num((int) ($steam['game'] ?? 0)) . '</dd>'
        . '<dt>' . h(t('af_vpn_share')) . '</dt><dd>' . ((int) ($vpn['n'] ?? 0) > 0 ? fmt_num(100 * (int) $vpn['vpn'] / (int) $vpn['n'], 1) . ' %' : '—') . '</dd></dl>';
    if ($isps) {
        echo '<h3>' . h(t('af_card_isps')) . '</h3><ol class="af-isps">';
        foreach ($isps as $i) echo '<li>' . h((string) ($i['isp'] ?? '') !== '' ? (string) $i['isp'] : '—') . ' <span class="dim">' . h(t('af_n_accounts', (int) $i['accounts'])) . '</span></li>';
        echo '</ol>';
    }
    echo '</section></div>';
    page_foot();
}

// "Who is this?", the first card of Overview: the search of Players, and who is on the servers now with the accounts tied to each
function af_card_who(): void
{
    echo '<section class="card af-who"><h2>' . site_icon('search') . h(t('af_card_who')) . '</h2>'
        . '<form class="toolbar af-search" method="post" action="' . h(af_url('afplayers')) . '">' . csrf_field() . '<input type="hidden" name="do" value="search">'
        . '<input type="hidden" name="in" value="all"><label class="af-field af-grow">' . h(t('af_search')) . ' <input type="search" name="q" maxlength="64" required placeholder="'
        . h(t('af_search_ph')) . '"></label><button class="primary" type="submit">' . site_icon('search') . h(t('find')) . '</button></form>'
        . '<h3>' . h(t('af_now_title')) . '</h3>';
    $now = af_now_players();
    if (!$now) {
        echo af_empty('af_now_none') . '</section>';
        return;
    }
    $links = af_link_counts(array_values(array_unique(array_merge([], ...array_map(static fn(array $p): array => array_map('intval', array_column($p['accounts'], 'id')), $now)))));
    echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_name')) . '</th><th>' . h(t('af_col_server')) . '</th><th>' . h(t('af_col_account'))
        . '</th><th title="' . h(t('af_col_links_tip')) . '">' . h(t('af_col_links')) . '</th></tr></thead><tbody>';
    foreach ($now as $p) {
        $accounts = [];
        $tied = ['n' => 0, 'top' => 0];
        foreach ($p['accounts'] as $r) {
            $accounts[] = af_acc((int) $r['id'], (string) $r['name']);
            $l = $links[(int) $r['id']] ?? ['n' => 0, 'top' => 0];
            $tied = ['n' => $tied['n'] + $l['n'], 'top' => max($tied['top'], $l['top'])];
        }
        $name = h($p['name']);
        echo '<tr><td class="cell-main">' . ($p['pid'] > 0 ? '<a href="' . h(url(['s' => $p['sid'], 'p' => 'player', 'id' => $p['pid']])) . '">' . $name . '</a>' : $name) . '</td><td>'
            . h($p['server']) . '</td><td>' . ($accounts ? implode(', ', $accounts) : '<span class="dim">' . h(t('af_now_untied')) . '</span>') . '</td><td>'
            . ($tied['n'] > 0 ? $tied['n'] . ' · ' . af_score($tied['top']) : '<span class="dim">—</span>') . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}

// the words of a warning's values: the reasons of a paused archive in words, not as the keys of afa_state;
// why a server holds the trimming in the page's language, not in AntiFake's English
function af_warning_args(string $code, array $values): array
{
    if ($code === 'archive_paused') {
        return [implode('; ', array_map(static fn(string $p): string => t('af_archive_' . $p), explode(',', (string) ($values[0] ?? ''))))];
    }
    if ($code === 'retention_paused') return [(string) ($values[0] ?? ''), af_hold_reason((string) ($values[1] ?? ''))];
    return array_map('strval', $values);
}

// under the warning of the cut histories, the admin accepts the known gaps (a job of the worker, afa_state
// gaps_ack): the newest gap the admin sees goes with it ($gaps of af_state_read), so a gap found later brings the
// warning back. $values: the warning's (count, full from)
function af_gaps_ack_form(array $gaps, array $values): string
{
    $upto = (string) ($gaps['upto'] ?? '');
    if ((int) ($gaps['open'] ?? 0) > 0) return ' <span class="badge info">' . h(t('af_gaps_ack_waiting')) . '</span>';
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $upto)) return '';
    return '<form class="af-gaps-form" method="post" action="' . h(af_url('afsystem')) . '" data-confirm="' . h(t('af_gaps_ack_confirm', (string) ($values[1] ?? '')))
        . '" data-title="' . h(t('af_gaps_ack_title')) . '" data-safe>' . csrf_field() . '<input type="hidden" name="tab" value="index"><input type="hidden" name="do" value="job">'
        . '<input type="hidden" name="kind" value="gaps_ack"><input type="hidden" name="upto" value="' . h($upto) . '">' . admin_reauth_guard()
        . '<button type="submit" class="btn small">' . site_icon('check') . h(t('af_gaps_ack_button')) . '</button></form>';
}

// Why a server of AntiFake holds the trimming of data, in the page's language. AntiFake publishes the reason in English
// ("retention"."hold" of its status in af_web_servers, RetHoldText of af_settings.inc): each sentence it can write
// becomes its translation with its numbers; any other text (a later AntiFake) a sentence of the panel - the original
// stays a detail of System -> Connection (af_warnings with $raw).
function af_hold_reason(string $raw): string
{
    $raw = trim($raw);
    if (preg_match('/^trimming paused: server (\d{1,9}) has not published its limits\b/', $raw, $m)) return t('af_hold_peer', $m[1]);
    if (str_starts_with($raw, 'trimming waits for the first exchange with the shared database')) return t('af_hold_first_exchange');
    // "AddressDays (AdressDays is not a key), NameDays": the keys alone
    if (preg_match('/^trimming paused: settings\.ini has no valid value for (.+) - nothing is cut\b/', $raw, $m)) return t('af_hold_bad_setting', preg_replace('/ \([^)]*\)/', '', $m[1]));
    return t('af_hold_unknown');
}

// the warnings of af_state(), one sentence each and where to look
function af_warnings(array $st, bool $raw = false): void
{
    if ($st['code'] !== 'ok') echo '<p class="note warn">' . site_icon('warning') . ' ' . h(t('af_state_' . $st['code'], (string) intdiv((int) ($st['beat_age'] ?? 0), 60))) . '</p>';
    $out = [];
    foreach ($st['warnings'] as $w) {
        $code = (string) array_shift($w);
        if (in_array($code, ['worker_down', 'index_stale'], true) && $st['code'] !== 'ok') continue;
        $words = trim((string) ($w[1] ?? ''));
        $out[] = '<li>' . h(t('af_warn_' . $code, ...af_warning_args($code, $w)))
            . ($raw && $code === 'retention_paused' && $words !== '' ? ' <span class="dim small">' . h(t('af_hold_words')) . ' <q lang="en">' . h($words) . '</q></span>' : '')
            . ($code === 'archive_gap' ? af_gaps_ack_form($st['gaps'] ?? [], $w) : '') . '</li>';
    }
    if ($out) {
        echo '<div class="note warn af-warnings"><ul>' . implode('', $out) . '</ul><a href="' . h(af_url('afsystem')) . '">' . site_icon('af_system') . ' ' . h(t('af_menu_afsystem')) . '</a></div>';
    }
}

function af_card_servers(array $st): void
{
    echo '<section class="card"><h2>' . site_icon('server') . h(t('af_card_servers')) . '</h2>';
    if (!$st['servers']) echo af_empty('af_no_servers');
    else {
        echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_server')) . '</th><th>' . h(t('af_col_version')) . '</th><th>'
            . h(t('af_col_state')) . '</th><th>' . h(t('af_col_exchange')) . '</th></tr></thead><tbody>';
        foreach ($st['servers'] as $s) {
            $state = $s['retired'] ? ['af_srv_retired', ''] : (!$s['published'] ? ['af_srv_unknown', 'info'] : (!$s['modern'] ? ['af_srv_old', 'warn']
                : ($s['running'] ? ['af_srv_running', 'ok'] : ['af_srv_offline', 'bad'])));
            echo '<tr><td class="cell-main">' . h($s['name'] !== '' ? $s['name'] : '#' . $s['id']) . ' <span class="dim">(' . (int) $s['id'] . ')</span></td><td>'
                . h($s['version'] !== '' ? $s['version'] : '—') . '</td><td><span class="badge ' . $state[1] . '">' . h(t($state[0])) . '</span></td><td>'
                . ($s['seen_age'] === null ? '—' : h(soc_ago(time() - (int) $s['seen_age']))) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    $beat = $st['beat_age'];
    echo '<p class="small">' . h(t('af_index_state')) . ': ' . h($st['code'] === 'ok' ? t('af_index_current') : t('af_state_' . $st['code'], (string) intdiv((int) $beat, 60)))
        . ($beat !== null ? ' · ' . h(soc_ago(time() - (int) $beat)) : '') . '</p>';
    $arch = af_archive_status();
    if ($arch['ok']) {
        $a = $arch['state'];
        $since = (string) ($a['since']['note'] ?? '');
        $line = !$arch['on'] ? t('af_archive_off') : ($since === '' ? t('af_archive_starting') : t('af_archive_since', $since));
        if ($arch['pauses']) $line .= ' · ' . t('af_archive_paused');
        elseif ((int) ($a['cut_accounts']['value'] ?? 0) > 0) $line .= ' · ' . t('af_archive_full_from', (string) ($a['full_from']['note'] ?? ''));
        echo '<p class="small">' . h(t('af_archive')) . ': ' . h($line) . '</p>';
    }
    echo '</section>';
}

// The periods of the game servers in words, by the key of settings.ini. What the servers share is kept as long as the one
// that keeps it longest wants (RetMoreKept of the library), and 0 or no number is no limit (VisitKeepCount: all the list
// holds); RefreshDays is of each server its own.
function af_retention_values(array $servers, array $keys): array
{
    $out = [];
    foreach ($keys as $k) {
        $all = [];
        foreach ($servers as $set) {
            if (isset($set[$k])) $all[] = preg_match('/^\d{1,6}$/D', trim($set[$k])) ? (int) $set[$k] : 0;
        }
        if ($k === 'RefreshDays') {
            $all = array_filter($all);
            if ($all) $out[$k] = fmt_num(min($all)) . (min($all) < max($all) ? '–' . fmt_num(max($all)) : '');
        } elseif ($all) {
            $most = in_array(0, $all, true) ? 0 : max($all);
            $out[$k] = $most > 0 ? fmt_num($most) : ($k === 'VisitKeepCount' ? fmt_num(AF_MAX_VISITS) : t('af_own_forever'));
        }
    }
    return $out;
}

function af_card_retention(): void
{
    echo '<section class="card"><h2>' . site_icon('clock') . h(t('af_card_retention')) . '</h2>';
    $keys = ['AddressDays' => 'af_ret_addresses', 'VisitKeepDays' => 'af_ret_visit_days', 'VisitKeepCount' => 'af_ret_visit_count',
        'RefreshDays' => 'af_ret_geo_refresh', 'GeoKeepDays' => 'af_ret_geo_keep'];
    $values = af_retention_values(af_settings_list(), array_keys($keys));
    if (!$values) {
        echo '<p>' . h(t('af_ret_pre220')) . '</p>';
        $site = af_site_settings();
        if ((int) $site['privacy_address_days'] > 0 || (int) $site['privacy_visit_days'] > 0) {
            echo '<p class="dim small">' . h(t('af_ret_manual', (int) $site['privacy_address_days'], (int) $site['privacy_visit_days'])) . '</p>';
        }
    } else {
        echo '<dl class="af-dl">';
        foreach ($values as $k => $v) echo '<dt>' . h(t($keys[$k])) . '</dt><dd>' . h($v) . '</dd>';
        echo '</dl>';
    }
    $a = af_archive_status()['state'];
    if (isset($a['keep_visits'])) echo '<p class="small">' . h(t('af_ret_archive', (int) $a['keep_visits']['value'], (int) ($a['keep_days']['value'] ?? 0))) . '</p>';
    echo '</section>';
}

// unique accounts a day (or a week) as bars of returning and new accounts, each bar a link to the visits of its day
function af_days_chart(array $series): string
{
    $rows = $series['rows'];
    if (!$rows) return '';
    $peak = max(1, max(array_column($rows, 'accounts')));
    $step = (int) ceil(count($rows) / 6);
    $week = $series['kind'] === 2;
    $out = '<ol class="activity-bars af-days-chart" aria-label="' . h(t($week ? 'af_chart_weeks' : 'af_chart_days')) . '">';
    $i = 0;
    foreach ($rows as $day => $r) {
        $text = ($week ? t('af_week_of', af_day_text($day)) : af_day_text($day)) . ' · ' . t('af_chart_detail', $r['accounts'], $r['new'], $r['accounts'] - $r['new'],
            $r['visits'], fmt_hours($r['seconds']));
        $h = round(100 * $r['accounts'] / $peak, 2);
        $hn = round(100 * min($r['new'], $r['accounts']) / $peak, 2);
        $href = $week ? af_url('afactivity', ['tab' => 'visits', 'span' => '0', 'from' => $day]) : af_url('afactivity', ['tab' => 'visits', 'span' => '0', 'day' => $day]);
        $out .= '<li title="' . h($text) . '"><a href="' . h($href) . '"><span class="sr-only">' . h($text) . '</span><span class="activity-plot"><svg viewBox="0 0 10 100" '
            . 'preserveAspectRatio="none" aria-hidden="true"><rect x="0" y="' . (100 - $h) . '" width="10" height="' . ($h - $hn) . '"></rect><rect class="af-new" x="0" y="'
            . (100 - $hn) . '" width="10" height="' . $hn . '"></rect></svg></span><span class="activity-axis" aria-hidden="true">'
            . ($i % $step === 0 ? h(substr($day, 5)) : '') . '</span></a></li>';
        $i++;
    }
    return $out . '</ol>';
}

function af_country_table(array $rows, bool $full): void
{
    if (!$rows) {
        echo af_empty('af_none_visits');
        return;
    }
    $max = max(1, max(array_map(static fn(array $r): int => (int) $r['visits'], $rows)));
    $total = max(1, array_sum(array_map(static fn(array $r): int => (int) $r['visits'], $rows)));
    echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_country')) . '</th><th class="r">' . h(t('af_col_accounts')) . '</th><th class="r">'
        . h(t('af_col_visits')) . '</th>' . ($full ? '<th class="r">' . h(t('af_col_time')) . '</th>' : '') . '<th>' . h(t('af_col_share')) . '</th>'
        . ($full ? '<th class="r">' . h(t('af_flag_proxy')) . '</th><th class="r">' . h(t('af_flag_hosting')) . '</th><th class="r">' . h(t('af_flag_mobile')) . '</th>' : '')
        . '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $c = (string) $r['country'] !== '' ? (string) $r['country'] : '—';
        $link = $full && $c !== '—' ? '<a href="' . h(af_url('afactivity', ['tab' => 'places', 'country' => $c, 'span' => get_str('span', 3)])) . '">' . country_abbr($c) . '</a>' : country_abbr($c);
        // the group of the small countries, the visits without a place
        if ($c === '*') $link = '<span title="' . h(t('af_cg_other_tip', AF_COUNTRY_MIN)) . '">' . h(t('af_cg_other', (int) $r['groups'])) . '</span>';
        elseif ($c === '—' && !$full) $link = h(t('af_cg_unknown'));
        echo '<tr><td class="cell-main">' . $link . '</td><td class="r">' . fmt_num((int) $r['accounts']) . '</td><td class="r">' . fmt_num((int) $r['visits']) . '</td>'
            . ($full ? '<td class="r">' . h(fmt_hours((int) $r['seconds'])) . '</td>' : '') . '<td class="af-share">' . bar_svg((int) $r['visits'], $max)
            . ' <span class="small">' . fmt_num(100 * (int) $r['visits'] / $total, 1) . ' %</span></td>'
            . ($full ? '<td class="r">' . fmt_num((int) $r['proxy']) . '</td><td class="r">' . fmt_num((int) $r['hosting']) . '</td><td class="r">' . fmt_num((int) $r['mobile']) . '</td>' : '')
            . '</tr>';
    }
    echo '</tbody></table></div>';
}

// the rows of visits (an account's or the list of the last ones)
function af_visit_table(array $rows, bool $full, bool $withAccount): void
{
    if (!$rows) {
        echo af_empty('af_none_visits');
        return;
    }
    echo '<div class="scroll"><table class="list stack-sm af-table af-visits"><thead><tr><th>' . h(t('af_col_when')) . '</th><th class="r">' . h(t('af_col_length')) . '</th>'
        . ($withAccount ? '<th>' . h(t('af_col_account')) . '</th>' : '') . '<th>' . h(t('af_col_name')) . '</th><th>' . h(t('af_col_address')) . '</th><th>'
        . h(t('af_col_computer')) . '</th><th>' . h(t('af_col_country')) . '</th><th>' . h(t('af_confidence')) . '</th><th>' . h(t('af_col_flags')) . '</th><th>'
        . h(t('af_col_server')) . '</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $conf = (int) $r['confidence'];
        echo '<tr class="af-conf-' . ($conf >= 80 ? 'hi' : ($conf >= 50 ? 'mid' : 'lo')) . '"><td class="cell-main">' . af_when((string) $r['started'])
            . ((int) $r['live'] === 0 ? ' <span class="badge info" title="' . h(t('af_archive_only_tip')) . '">' . h(t('af_archive_only')) . '</span>' : '') . '</td>'
            . '<td class="r">' . h(fmt_hours((int) $r['seconds'])) . '</td>'
            . ($withAccount ? '<td>' . af_acc((int) $r['account_id'], (string) $r['account_name']) . '</td>' : '')
            . '<td>' . h((string) $r['name']) . '</td><td><code>' . h(af_show('address', (string) $r['address'], $full)) . '</code></td>'
            . '<td>' . af_computer_code((string) ($r['computer'] ?? ''), $full) . '</td><td>' . country_abbr((string) $r['country']) . '</td>'
            . '<td>' . af_conf($conf) . '</td><td>' . af_flags((int) $r['flags']) . '</td><td>' . af_servers_of((int) $r['servers']) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
