<?php
// 7.10.0: AntiFake Extended in the admin panel (PLAN.md 7): Overview, Players, an account, Multi-accounts, Activity
// (visits, visitors, days, places), AntiFake settings (M1: a card) and System (link, index, what players see, privacy
// of the panel, the journal). Reached from page_admin() (pages/admin.php) for the keys of AF_ADMIN_PAGES after
// require_admin(); every read goes through lib/antifake_query.php (af_guard). Addresses, computers and Steam accounts
// are masked unless the full view is on (one page asks the password again: a=af&do=reveal, WWW-37); what an admin
// looks at in the full view and every change is written to the journal (afx_audit). No script in the page (CSP):
// assets/antifake.js.
declare(strict_types=1);

require_once __DIR__ . '/../lib/antifake_query.php';
// 7.10.1: the names of the countries for the codes of the pages (a tooltip)
require_once __DIR__ . '/../lib/countries.php';
// 7.11.0 (M2): AntiFake settings, decisions about pairs, groups, the words of the background service
require_once __DIR__ . '/antifake_settings.php';

const AF_TABS = ['afmulti' => ['watch', 'all', 'judged', 'groups', 'computers', 'addresses', 'places', 'stats'],
    'afactivity' => ['visits', 'visitors', 'days', 'places'], 'afsystem' => ['link', 'index', 'players', 'privacy', 'log']];
const AF_REAUTH_PAGES = ['af', 'afsettings', 'afsystem'];   // the only pages with the password form (PLAN.md 7.1)
const AF_ICON = ['af' => 'af_overview', 'afplayers' => 'af_players', 'afaccount' => 'af_players', 'afmulti' => 'af_multi', 'afactivity' => 'af_activity',
    'afsettings' => 'filters', 'afsystem' => 'af_system'];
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
            af_shell($a === 'afaccount' ? 'afplayers' : $a, t('af_menu_' . $a), AF_ICON[$a]);
            af_unavailable($st);
            page_foot();
            return;
        }
        $GLOBALS['ZS_AF_WATCH'] = af_watch_count();
        match ($a) {
            'af' => get_str('do', 10) === 'reveal' ? af_page_reveal() : af_page_overview(),
            'afplayers' => af_page_players(),
            'afaccount' => af_page_account(),
            'afmulti' => af_page_multi(),
            'afactivity' => af_page_activity(),
            'afsettings' => af_page_settings(),
            default => af_page_system(),
        };
    } catch (AfRefusal $e) {
        page_error(403, t('form_expired'));
    } catch (PDOException $e) {
        error_log('ZitroStats website: AntiFake panel: database error ' . ($e->errorInfo[1] ?? $e->getCode()));
        if (!headers_sent()) {
            page_error(503, t('af_db_error'));
        } else {
            echo '<p class="note bad">' . h(t('af_db_error')) . '</p>';
            page_foot();
        }
    }
}

// ---------------- the frame ----------------

function af_url(string $a, array $more = []): string
{
    return url(['p' => 'admin', 'a' => $a] + $more);
}

// where the full view returns to: the key of a page, its tab, an account number (a whitelist, never an address)
function af_back_key(string $a, string $tab = '', int $no = -1): string
{
    return $a . ($tab !== '' ? '.' . $tab : '') . ($no >= 0 ? '.' . $no : '');
}

function af_back_url(string $key): string
{
    $parts = explode('.', $key);
    $a = $parts[0];
    if (!in_array($a, AF_ADMIN_PAGES, true)) return af_url('af');
    $more = [];
    foreach (array_slice($parts, 1, 2) as $p) {
        if (preg_match('/^\d{1,9}$/D', $p) && $a === 'afaccount') $more['n'] = (int) $p;
        elseif (in_array($p, AF_TABS[$a] ?? [], true)) $more['tab'] = $p;
    }
    return af_url($a, $more);
}

function af_shell(string $menu, string $title, string $icon, string $back = ''): void
{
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

// the card of a website without a working connection (PLAN.md 3.8)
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

function af_tabs(string $a, string $on, array $counts = [], array $keep = []): void
{
    echo '<nav class="tabs af-tabs" aria-label="' . h(t('af_menu_' . $a)) . '">';
    foreach (AF_TABS[$a] as $tab) {
        $count = isset($counts[$tab]) ? '<span class="tab-count">' . fmt_num($counts[$tab]) . '</span>' : '';
        echo '<a class="tab' . ($tab === $on ? ' on' : '') . '"' . ($tab === $on ? ' aria-current="page"' : '') . ' href="' . h(af_url($a, ['tab' => $tab] + $keep)) . '">'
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

// "Kowal #11" linking to the account (the number of the game, PLAN.md 7.3)
function af_acc(int $id, string $name): string
{
    return '<a class="af-acc" href="' . h(af_url('afaccount', ['n' => af_no($id)])) . '">' . h($name !== '' ? $name : t('af_no_name')) . ' ' . af_num($id) . '</a>';
}

function af_num(int $id): string
{
    return '<span class="af-no" title="' . h(t('af_no_tip')) . '">#' . af_no($id) . '</span>';
}

// a date of AntiFake (the game's clock): how long ago, the date itself in the hint
function af_when(?string $dt): string
{
    if ($dt === null || $dt === '' || strpos($dt, '0000') === 0) return '<span class="dim">—</span>';
    $t = af_unix(substr($dt, 0, 19));
    if ($t === null) return '<span class="dim">—</span>';
    $age = max(0, af_game_now() - $t);
    $text = $age < 60 ? t('soc_now') : ($age < 3600 ? t('soc_ago_min', intdiv($age, 60)) : ($age < 86400 ? t('soc_ago_h', intdiv($age, 3600))
        : ($age < 2 * 86400 ? t('soc_ago_day') : ($age < 30 * 86400 ? t('soc_ago_days', intdiv($age, 86400)) : substr($dt, 0, 10)))));
    // 7.12.2: a date or "2 hours ago" in one piece (the cells of a table on a phone may break a word anywhere)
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

// "PL · Mazowieckie · Warszawa · provider" as HTML: the code of the country with its name in a tooltip (7.10.1), the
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

function af_score(int $score): string
{
    $rules = af_rules();
    $class = $score >= $rules['report'] ? 'bad' : ($score >= 25 ? 'warn' : 'info');
    return '<span class="badge ' . $class . ' af-score" title="' . h(t('af_score_tip')) . '">' . $score . '</span>';
}

// the days of a pair: "0 · 14 · 9" with the window and the labels (PLAN.md 7.7)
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
    // 7.12.1: the first day of the pair's window, not of the archive: a year back, or the first whole day of the data of
    // both accounts (af_pattern_from); the tooltip says so. 7.12.2: the date never breaks ("2025-12-" / "16")
    return $out . '<br><span class="dim small" title="' . h(t('af_days_since_tip')) . '">'
        . str_replace("\x01", '<span class="nowrap">' . h($from) . '</span>', h(t('af_days_since', "\x01"))) . '</span>';
}

// 7.12.1: what a column means, in the tooltip of its sortable heading (order_header), before how to sort by it
function af_th_tip(string $th, string $tip): string
{
    return (string) preg_replace_callback('/ title="([^"]*)"/', static fn(array $m): string => ' title="' . h($tip) . ' · ' . $m[1] . '"', $th, 1);
}

// 7.12.1: a date of the column "Last (A / B)": the day always (a column of the same kind of values), the time and how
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

// the verdict of a pair and the buttons of M2 (inactive until AntiFake 2.2.0 takes verdicts from the website)
function af_verdict(int $v, ?string $by = null, $when = null): string
{
    $out = $v > 0 ? '<span class="badge ' . ($v === 1 ? 'bad' : 'info') . '">' . h(t('af_verdict_' . $v)) . '</span>'
        . ($by ? ' <span class="dim small">' . h($by) . '</span>' : '') : '<span class="dim">—</span>';
    if (!af_feature('verdicts')) {
        $out .= '<span class="af-verdict-buttons">';
        foreach ([1, 2, 3] as $k) $out .= '<button type="button" class="small" disabled title="' . h(t('af_needs_220')) . '">' . h(t('af_verdict_' . $k)) . '</button>';
        $out .= '</span>';
    }
    return $out;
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
        // a list opens no tooltip: the name stands beside the code ("PL · Polska", 7.10.1)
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

// the rate of one admin (APCu; without it the library's limits stand, PLAN.md 7.2)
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
// empty and a chip names the value masked (audit AM1-01). [the value of the field, the masked value for the chip or '']
function af_search_field(?array $search, bool $full): array
{
    $q = (string) ($search['q'] ?? '');
    $in = (string) ($search['in'] ?? 'all');
    if ($q === '' || $full || empty($search['entry']) || !in_array($in, ['steam', 'computer', 'address'], true)) return [$q, ''];
    return ['', af_show($in, $q, false)];
}

// What a search of Players looks among, for the journal and the limit of searches (7.10.1): 'steam', 'computer' or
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

// the Steam account or the computer of a row of Players (7.10.1): masked unless the full view is on, a button listing
// the accounts that used it too (the filters of the list kept); a dash when the account has none
function af_key_cell(int $id, string $k, string $value, array $keep): string
{
    if ($value === '') return '<span class="dim">—</span>';
    return af_whoelse_form($id, $k, $value, '<code>' . h(af_show($k, $value)) . '</code>', $k === 'steam' ? t('af_whoelse_steam') : t('af_whoelse_computer'), $keep);
}

// a computer of a visit: masked unless the full view is on, a dash for none (7.10.1)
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
    // 7.11.0: the settings of the game servers and the decisions about pairs (pages/antifake_settings.php)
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
    // "who else" of an entry of an account (af_card_entries, and the Steam account and the computer of a row of Players,
    // 7.10.1): the value found again by its reference; from Players the filters of the list stay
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

// ---------------- the full view (WWW-37) ----------------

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

// ---------------- Overview (PLAN.md 7.4) ----------------

function af_page_overview(): void
{
    af_shell('af', t('af_menu_af'), AF_ICON['af'], af_back_key('af'));
    $st = af_state();
    af_warnings($st);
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
    af_card_retention($st);
    echo '</div><div class="admin-pair">';
    $series = af_days_series(30);
    echo '<section class="card"><h2>' . site_icon('chart') . '<a href="' . h(af_url('afactivity', ['tab' => 'days'])) . '">' . h(t('af_card_daily')) . '</a></h2>'
        . af_lead('af_card_daily_lead') . af_days_chart($series) . '</section>';
    $weeks = af_new_weeks(12);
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
    // 7.15.0 (IDEA-16): the small countries together, so no small group stands alone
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
                . af_score((int) $r['score']) . '</td><td>' . af_why((int) $r['bits'], (int) $r['name_sim'], (int) $r['shared_computers'], (int) $r['shared_addresses']) . '</td></tr>';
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

// the warnings of af_state(), one sentence each and where to look
// the words of a warning's values: the reasons of a paused archive in words, not as the keys of afa_state (audit AM1-10);
// why a server holds the trimming in the page's language, not in AntiFake's English (7.10.1)
function af_warning_args(string $code, array $values): array
{
    if ($code === 'archive_paused') {
        return [implode('; ', array_map(static fn(string $p): string => t('af_archive_' . $p), explode(',', (string) ($values[0] ?? ''))))];
    }
    if ($code === 'retention_paused') return [(string) ($values[0] ?? ''), af_hold_reason((string) ($values[1] ?? ''))];
    return array_map('strval', $values);
}

// 7.12.4: under the warning of the cut histories, the admin accepts the known gaps (a job of the worker, afa_state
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

function af_warnings(array $st, bool $raw = false): void
{
    if ($st['code'] !== 'ok') echo '<p class="note warn">' . site_icon('warning') . h(t('af_state_' . $st['code'], (string) intdiv((int) ($st['beat_age'] ?? 0), 60))) . '</p>';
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
        echo '<div class="note warn af-warnings"><ul>' . implode('', $out) . '</ul><a href="' . h(af_url('afsystem')) . '">' . site_icon('af_system') . h(t('af_menu_afsystem')) . '</a></div>';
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

function af_card_retention(array $st): void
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
        // 7.15.0 (IDEA-16): the group of the small countries, the visits without a place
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

// ---------------- Players (PLAN.md 7.5) ----------------

function af_page_players(): void
{
    $token = get_str('q', 16);
    $search = $token !== '' ? af_search_get($token) : null;
    $f = ['country' => get_str('country', 4), 'last' => (string) get_int('last'), 'steam' => get_str('steam', 3), 'bans' => get_str('bans', 4),
        'link' => get_str('link', 8), 'links' => (string) get_int('links')];
    $keep = array_filter($f, static fn(string $v): bool => $v !== '' && $v !== '0');
    af_shell('afplayers', t('af_menu_afplayers'), AF_ICON['afplayers'], af_back_key('afplayers'));
    echo af_lead('af_players_lead');
    $in = (string) ($search['in'] ?? 'all');
    [$field, $masked] = af_search_field($search, af_reveal_active());
    echo '<form class="toolbar af-search" method="post" action="' . h(af_url('afplayers')) . '">' . csrf_field() . '<input type="hidden" name="do" value="search">';
    foreach ($keep as $k => $v) echo '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    $ins = [];
    foreach (['all', 'names', 'similar', 'steam', 'computer', 'address', 'number'] as $k) $ins[$k] = t('af_in_' . $k);
    echo '<label class="af-field af-grow">' . h(t('af_search')) . ' <input type="search" name="q" maxlength="64" value="' . h($field) . '" placeholder="'
        . h(t('af_search_ph')) . '"></label>' . af_select('in', t('af_search_in'), $ins, $in)
        . '<label class="af-field">' . h(t('af_similar_min')) . ' <input type="number" name="sim" min="60" max="100" value="' . (int) ($search['sim'] ?? 75) . '"></label>'
        . '<button class="primary" type="submit">' . site_icon('search') . h(t('find')) . '</button></form>';
    if ($masked !== '') echo '<p class="filters"><span class="chip on">' . h(t('af_search_entry', $masked)) . '</span></p>';
    $countries = af_countries_options();
    echo '<form class="toolbar af-filters" method="get" action="' . h(base_path() . 'index.php') . '">' . af_get_fields('afplayers', ['q' => $token])
        . af_select('country', t('af_col_country'), $countries, $f['country'])
        . af_select('last', t('af_f_last'), ['0' => t('af_any')] + af_span_options(false), $f['last'])
        . af_select('steam', t('af_f_steam'), ['' => t('af_any'), 'yes' => t('af_f_steam_yes'), 'no' => t('af_f_steam_no')], $f['steam'])
        . af_select('bans', t('af_f_bans'), ['' => t('af_any'), 'vac' => t('af_f_bans_vac'), 'game' => t('af_f_bans_game'), 'any' => t('af_f_bans_any')], $f['bans'])
        . af_select('link', t('af_f_link'), ['' => t('af_any'), 'proxy' => t('af_flag_proxy'), 'hosting' => t('af_flag_hosting'), 'mobile' => t('af_flag_mobile')], $f['link'])
        . af_select('links', t('af_f_links'), ['0' => t('af_any'), '1' => '≥ 1', '2' => '≥ 2', '3' => '≥ 3', '5' => '≥ 5'], $f['links'])
        . '<button type="submit">' . site_icon('filters') . h(t('af_filter')) . '</button>'
        . ($keep ? '<a class="clear" href="' . h(af_url('afplayers', $token !== '' ? ['q' => $token] : [])) . '">' . h(t('af_clear_filters')) . '</a>' : '') . '</form>';
    if ($token !== '' && $search === null) {
        echo '<p class="note warn">' . h(t('af_search_expired')) . '</p>';
        echo af_index_line();
        page_foot();
        return;
    }
    $order = table_order(AF_PLAYER_ORDER);
    $res = af_find_accounts(['q' => (string) ($search['q'] ?? ''), 'in' => $in, 'sim' => (int) ($search['sim'] ?? 75), 'entry' => !empty($search['entry'])] + $f,
        $order, get_int('page', 1));
    $params = ['p' => 'admin', 'a' => 'afplayers'] + $keep + ($token !== '' ? ['q' => $token] : []);
    echo '<section class="card"><h2>' . site_icon('af_players') . h(t('af_players_found', fmt_num($res['total']))) . '</h2>';
    if ($res['cut']) echo '<p class="note info">' . h(t('af_search_cut')) . '</p>';
    if (!$res['rows']) {
        echo af_empty($search !== null ? 'af_none_found' : 'af_none_players');
    } else {
        // the full view shows the whole Steam accounts and computers of the list: the journal says so (7.10.1)
        if (af_reveal_active() && !empty(af_site_settings()['mask_default'])) af_audit('players_full', null);
        $th = static fn(string $k, string $label, string $class = ''): string => order_header($k, $label, $order, $params, $class);
        echo '<div class="scroll"><table class="list stack-sm af-table af-players"><thead><tr>' . $th('no', t('af_col_account')) . $th('name', t('af_col_name'))
            . '<th>' . h(t('af_col_steam')) . '</th><th>' . h(t('af_col_computer')) . '</th>' . $th('computers', t('af_col_computers'), 'r') . $th('addresses', t('af_col_addresses'), 'r')
            . '<th>' . h(t('af_col_country')) . '</th>' . $th('time', t('af_col_time'), 'r') . $th('logins', t('af_col_logins'), 'r') . $th('last', t('af_col_last'))
            . '<th title="' . h(t('af_col_links_tip')) . '">' . h(t('af_col_links')) . '</th></tr></thead><tbody>';
        foreach ($res['rows'] as $r) {
            $id = (int) $r['id'];
            $m = $r['match'];
            $matched = '';
            if ($m !== null && !in_array($m[1], ['name', 'number'], true)) {
                $kind = str_starts_with($m[1], 'similar') ? 'similar' : $m[1];
                $shown = in_array($kind, ['steam', 'computer', 'address'], true) ? af_show($kind, $m[2]) : $m[2];
                $matched = '<br><span class="dim small af-match">↳ ' . h(t('af_match_' . $kind, $shown, (int) substr($m[1], 8))) . '</span>';
            }
            echo '<tr><td>' . af_num($id) . '</td><td class="cell-main"><a href="' . h(af_url('afaccount', ['n' => af_no($id)])) . '">' . h((string) $r['name']) . '</a>'
                . ((int) $r['names'] > 1 ? ' <span class="dim small">' . h(t('af_more_names', (int) $r['names'] - 1)) . '</span>' : '')
                . ((int) $r['state'] !== 0 ? ' <span class="badge warn">' . h(t('af_acc_state_' . (int) $r['state'])) . '</span>' : '') . $matched . '</td>'
                . '<td>' . af_key_cell($id, 'steam', (string) $r['steam'], $keep) . '</td><td>' . af_key_cell($id, 'computer', (string) ($r['computer'] ?? ''), $keep) . '</td>'
                . '<td class="r">' . (int) $r['computers'] . '</td><td class="r">' . (int) $r['addresses'] . '</td><td>' . country_abbr((string) $r['last_country']) . '</td>'
                . '<td class="r">' . h(fmt_hours((int) $r['time_played'])) . '</td><td class="r">' . fmt_num((int) $r['logins']) . '</td><td>' . af_when($r['last_played']) . '</td>'
                . '<td>' . ((int) $r['links'] > 0 ? (int) $r['links'] . ' · ' . af_score((int) $r['top']) : '<span class="dim">—</span>') . '</td></tr>';
        }
        echo '</tbody></table></div>' . pager($res['page'], $res['pages'], $params + ['order' => order_param($order)]);
    }
    echo af_index_line() . '</section>';
    page_foot();
}

// ---------------- an account (PLAN.md 7.6) ----------------

function af_page_account(): void
{
    $no = get_int('n', -1);
    if ($no < 0 && get_int('pp', 0) > 0) {
        af_page_profile(get_int('ps', 0), get_int('pp', 0));
        return;
    }
    $id = af_id(max(-1, $no));
    $acc = $no >= 0 ? af_account($id) : null;
    $title = $acc ? t('af_account_title', (string) $acc['name'] !== '' ? (string) $acc['name'] : t('af_no_name'), $no) : t('af_menu_afaccount');
    af_shell('afplayers', $title, AF_ICON['afaccount'], af_back_key('afaccount', '', $no));
    echo '<p class="crumbs"><a href="' . h(af_url('afplayers')) . '">' . site_icon('prev') . h(t('af_menu_afplayers')) . '</a></p>';
    if ($acc === null) {
        echo '<p class="note warn">' . h(t('af_no_account', $no)) . '</p>';
        page_foot();
        return;
    }
    $full = af_reveal_active();
    // every look at the full data of an account goes to the journal, also with the mask switched off for good (the
    // page Privacy promises it); one person's looks at one account within AF_AUDIT_MERGE are one entry
    if ($full) af_audit('account_full', $id);
    $state = (int) $acc['state'];
    $links = $state === 0 ? af_links_of($id) : [];
    // the badges of the header
    $badges = [];
    if ((string) $acc['steam'] !== '') $badges[] = '<span class="badge info">Steam</span>';
    if ((int) $acc['vac_bans'] > 0) $badges[] = '<span class="badge bad">' . h(t('af_vac', (int) $acc['vac_bans'])) . '</span>';
    if ((int) $acc['game_bans'] > 0) $badges[] = '<span class="badge bad">' . h(t('af_game_bans', (int) $acc['game_bans'])) . '</span>';
    if (((int) $acc['visit_flags'] & 3) !== 0) $badges[] = '<span class="badge warn">' . h(t('af_vpn_seen')) . '</span>';
    if ($links) $badges[] = '<span class="badge warn">' . h(t('af_n_links', count($links))) . '</span>';
    if ($state !== 0) $badges[] = '<span class="badge warn">' . h(t('af_acc_state_' . $state)) . '</span>';
    echo '<div class="af-badges">' . implode(' ', $badges) . '</div>';
    af_profiles_chips($id);
    echo '<p class="af-summary">' . h(t('af_summary', substr((string) $acc['registered'], 0, 10) ?: '—')) . af_when($acc['last_played']) . ' · '
        . h(t('af_summary_time', fmt_hours((int) $acc['time_played']), fmt_hours((int) $acc['time_spectator']), fmt_num((int) $acc['logins']))) . '</p>';
    if ($state !== 0) {
        echo '<p class="note warn">' . h(t('af_acc_note_' . $state)) . '</p>';
        if ($state === 1 && af_archive_gone(af_archive_status()['state'], $id)) {
            echo '<p class="note warn">' . h(t('af_acc_gone')) . ' <a href="' . h(af_url('afsystem', ['tab' => 'index']) . '#af-archive') . '">'
                . h(t('af_menu_afsystem') . ' → ' . t('af_tab_index')) . '</a></p>';
        }
        af_card_source($acc);
        page_foot();
        return;
    }
    $arch = af_archive_on();
    $held = $arch && (int) ($acc['arch']['hold'] ?? 0) === 1;
    $ds = $arch && !$held ? af_account_day_stats($id) : null;
    if ($ds !== null) {
        echo '<p class="af-summary">' . h(t('af_active_days', $ds['d7'], $ds['d30'], $ds['d365'])) . ($ds['short'] && $ds['since'] !== '' ? ' ' . h(t('af_data_since', $ds['since'])) : '')
            . ' · ' . h(t('af_visits_avg', fmt_num($ds['visits']), fmt_hours($ds['avg']), $ds['run'])) . '</p>';
    }
    af_card_links($id, (string) $acc['name'], $links);
    af_card_hints($id, (string) $acc['name']);
    if ($held) echo '<p class="note warn">' . h(t('af_acc_held')) . '</p>';
    elseif (!$arch) echo '<p class="note info">' . h(t('af_archive_off_note')) . '</p>';
    else af_card_calendar($id, $ds);
    echo '<div class="admin-pair">';
    af_card_entries($id, AF_KIND_NAME, 'af_card_names', $full);
    af_card_steam($acc, $id, $full);
    echo '</div>';
    af_card_entries($id, AF_KIND_COMPUTER, 'af_card_computers', $full);
    af_card_entries($id, AF_KIND_ADDRESS, 'af_card_addresses', $full);
    af_card_visits($id, $full, $held);
    af_card_source($acc);
    page_foot();
}

// From the page of a player: the account of that profile, or the list when it is tied to several.
function af_page_profile(int $sid, int $pid): void
{
    $rows = af_profile_accounts($sid, $pid);
    if (count($rows) === 1) redirect(af_url('afaccount', ['n' => af_no((int) $rows[0]['id'])]));
    $name = (string) (val('SELECT name FROM zs_players WHERE server_id = ? AND profile_id = ?', [$sid, $pid]) ?? '#' . $pid);
    af_shell('afplayers', t('af_profile_title', $name), AF_ICON['afaccount'], af_back_key('afplayers'));
    echo '<section class="card">';
    if (!$rows) {
        echo af_empty('af_profile_none');
    } else {
        echo '<p class="dim">' . h(t('af_profile_many')) . '</p><ul class="af-values">';
        foreach ($rows as $r) echo '<li>' . af_acc((int) $r['id'], (string) $r['name']) . ' <span class="dim small">' . h((int) $r['how'] === 1 ? 'Steam' : t((int) $r['how'] === 2 ? 'af_how_computer' : 'af_how_name')) . '</span></li>';
        echo '</ul>';
    }
    echo '</section>';
    page_foot();
}

// the chips of the ZitroStats profiles of the account (afx_profiles), names from the site's database
function af_profiles_chips(int $id): void
{
    $rows = af_account_profiles($id);
    if (!$rows) return;
    $servers = cfg('servers', []);
    $out = [];
    foreach ($rows as $p) {
        $sid = (int) $p['server_id'];
        $pid = (int) $p['profile_id'];
        $name = (string) (val('SELECT name FROM zs_players WHERE server_id = ? AND profile_id = ?', [$sid, $pid]) ?? ('#' . $pid));
        $how = (int) $p['how'];
        $out[] = '<a class="chip" href="' . h(url(['s' => $sid, 'p' => 'player', 'id' => $pid])) . '">' . h((string) ($servers[$sid] ?? '#' . $sid) . ': ' . $name)
            . ($how === 1 ? ' · Steam' : ($how === 2 ? ' · ' . t('af_how_computer') : ' · ' . t('af_how_name'))) . '</a>';
    }
    echo '<div class="filters af-profiles"><span class="dim">' . h(t('af_profiles')) . '</span> ' . implode(' ', $out) . '</div>';
}

function af_card_links(int $id, string $name, array $links): void
{
    echo '<section class="card" id="af-links"><h2>' . site_icon('af_multi') . h(t('af_card_links', count($links))) . '</h2>' . af_lead('af_card_links_lead');
    if (!$links) {
        echo af_empty('af_none_links');
        echo '</section>';
        return;
    }
    $links = af_links_patterns($id, $links);
    $full = af_reveal_active();
    echo '<div class="scroll"><table class="list stack-sm af-table af-links"><thead><tr><th>' . h(t('af_col_account')) . '</th><th>' . h(t('af_col_score')) . '</th><th>'
        . h(t('af_col_why')) . '</th><th title="' . h(t('af_times_tip')) . '">' . h(t('af_col_handovers')) . '</th><th title="' . h(t('af_times_tip')) . '">'
        . h(t('af_col_overlaps')) . '</th><th>' . h(t('af_col_days')) . '</th><th>' . h(t('af_col_verdict')) . '</th></tr></thead><tbody>';
    foreach ($links as $other => $l) {
        $p = $l['live'] ?? $l['patterns'] ?? null;
        echo '<tr><td class="cell-main">' . af_acc((int) $other, (string) $l['name']) . '<details class="af-more"><summary>' . h(t('af_shared_values')) . '</summary>'
            . af_shared_values($id, (int) $other, $full) . (isset($l['strip']) ? af_strip($l['strip'], $name, (string) $l['name']) : '') . '</details></td>'
            . '<td>' . af_score((int) $l['score']) . '</td><td>' . af_why((int) $l['bits'], (int) $l['name_sim'], (int) $l['shared_computers'], (int) $l['shared_addresses']) . '</td>'
            . '<td class="r">' . ($p ? (int) $p['handovers'] : '…') . '</td><td class="r">' . ($p ? (int) $p['overlaps'] : '…') . '</td>'
            . '<td>' . ($p ? af_days_cell($p, $name, (string) $l['name']) : '…') . '</td><td>' . af_verdict_cell((int) $l['verdict'], $l['decided_by'], $id, (int) $other,
            af_back_key('afaccount', '', af_no($id)), isset($l['decided']) ? (string) $l['decided'] : null) . '</td></tr>';
    }
    echo '</tbody></table></div><p class="dim small">' . h(t('af_days_note')) . '</p></section>';
}

// the values two accounts share (masked or whole)
function af_shared_values(int $a, int $b, bool $full): string
{
    $rows = afq_rows('SELECT x.kind, x.value FROM afx_entries x JOIN afx_entries y ON y.kind = x.kind AND y.value = x.value AND y.account_id = ? '
        . 'WHERE x.account_id = ? AND x.kind IN (1, 2, 3) ORDER BY x.kind, x.value LIMIT 50', [$b, $a]);
    if (!$rows) return '<p class="dim small">' . h(t('af_shared_network_only')) . '</p>';
    $kinds = [AF_KIND_STEAM => 'steam', AF_KIND_COMPUTER => 'computer', AF_KIND_ADDRESS => 'address'];
    $out = '<ul class="af-values">';
    foreach ($rows as $r) {
        $k = $kinds[(int) $r['kind']] ?? 'computer';
        $out .= '<li><span class="dim">' . h(t('af_kind_' . $k)) . '</span> <code>' . h(af_show($k, (string) $r['value'], $full)) . '</code></li>';
    }
    return $out . '</ul>';
}

// the strip of the days of a pair (the last 90): two rows, who played which day
function af_strip(array $strip, string $nameA, string $nameB): string
{
    $out = '<div class="af-strip" role="img" aria-label="' . h(t('af_strip_label', $nameA, $nameB)) . '">';
    foreach ([1 => $nameA, 2 => $nameB] as $bit => $name) {
        $out .= '<div class="af-strip-row"><span class="af-strip-name">' . h($name) . '</span><span class="af-strip-days">';
        foreach ($strip as $day => $v) $out .= '<i class="' . (($v & $bit) ? 'on' : '') . ($v === 3 ? ' both' : '') . '" title="' . h($day) . '"></i>';
        $out .= '</span></div>';
    }
    return $out . '</div>';
}

function af_card_hints(int $id, string $name): void
{
    echo '<section class="card" id="af-hints"><h2>' . site_icon('question') . h(t('af_card_hints')) . '</h2>' . af_lead('af_card_hints_lead');
    if (get_str('hints', 1) !== '1') {
        echo '<p><a class="btn" href="' . h(af_url('afaccount', ['n' => af_no($id), 'hints' => '1']) . '#af-hints') . '">' . site_icon('search') . h(t('af_hints_show')) . '</a></p></section>';
        return;
    }
    $h = af_account_hints($id);
    if ($h['cut']) echo '<p class="note info">' . h(t('af_search_cut')) . '</p>';
    if (!$h['rows']) {
        echo af_empty('af_none_hints') . '</section>';
        return;
    }
    echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_account')) . '</th><th>' . h(t('af_col_why')) . '</th><th>' . h(t('af_col_handovers'))
        . '</th><th>' . h(t('af_col_overlaps')) . '</th><th>' . h(t('af_col_days')) . '</th></tr></thead><tbody>';
    foreach ($h['rows'] as $r) {
        $why = array_map(static fn(string $w): string => $w === 'name' ? t('af_hint_name', (int) $r['name_sim']) : t('af_hint_' . $w), $r['why']);
        $p = $r['patterns'];
        echo '<tr><td class="cell-main">' . af_acc((int) $r['id'], (string) $r['name']) . '</td><td>' . h(implode(' · ', $why)) . '</td><td class="r">'
            . ($p ? (int) $p['handovers'] : '—') . '</td><td class="r">' . ($p ? (int) $p['overlaps'] : '—') . '</td><td>' . ($p ? af_days_cell($p, $name, (string) $r['name']) : '—') . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}

// the calendar of 12 months (PLAN.md 7.6, UX-18): a shade by the time of each day, the days without data crossed out
function af_card_calendar(int $id, ?array $ds): void
{
    $today = af_today();
    $y = (int) substr($today, 0, 4);
    $m = (int) substr($today, 5, 2) - 11;
    if ($m < 1) {
        $m += 12;
        $y--;
    }
    $firstMonth = sprintf('%04d-%02d-01', $y, $m);
    $days = af_account_days($id, $firstMonth, $today);
    $gaps = af_account_gaps($id);
    $since = $ds['since'] ?? '';
    $scale = static fn(int $s): string => $s <= 0 ? 'h0' : ($s <= 900 ? 'h2' : ($s <= 3600 ? 'h4' : ($s <= 10800 ? 'h6' : 'h9')));
    echo '<section class="card" id="af-days"><h2>' . site_icon('calendar') . h(t('af_card_calendar')) . '</h2>'
        . '<a class="skip-link af-skip" href="#af-after-calendar">' . h(t('af_skip_calendar')) . '</a>'
        . '<p class="af-legend small"><span>' . h(t('af_legend')) . '</span> <i class="h0"></i> ' . h(t('af_legend_none')) . ' <i class="h2"></i> ' . h(t('af_legend_15'))
        . ' <i class="h4"></i> ' . h(t('af_legend_60')) . ' <i class="h6"></i> ' . h(t('af_legend_180')) . ' <i class="h9"></i> ' . h(t('af_legend_more'))
        . ' <i class="af-nodata"></i> ' . h(t('af_legend_nodata')) . '</p><div class="af-calendar">';
    $month = $firstMonth;
    $blocks = [];
    while ($month <= $today) {
        $t = (int) af_unix($month . ' 00:00:00');
        $html = '<table class="af-month"><caption>' . h(t('af_mon_full_' . (int) gmdate('n', $t)) . ' ' . gmdate('Y', $t)) . '</caption><thead><tr>';
        for ($d = 1; $d <= 7; $d++) $html .= '<th scope="col" abbr="' . h(t('af_dow_' . $d)) . '">' . h(t('af_dow_short_' . $d)) . '</th>';
        $html .= '</tr></thead><tbody><tr>';
        $lead = (int) gmdate('N', $t) - 1;
        for ($i = 0; $i < $lead; $i++) $html .= '<td></td>';
        $len = (int) gmdate('t', $t);
        $col = $lead;
        for ($day = 1; $day <= $len; $day++) {
            $date = gmdate('Y-m-', $t) . sprintf('%02d', $day);
            if ($col === 7) {
                $html .= '</tr><tr>';
                $col = 0;
            }
            $col++;
            if ($date > $today) {
                $html .= '<td></td>';
                continue;
            }
            $nodata = ($since !== '' && $date < $since);
            $gapWhy = '';
            foreach ($gaps as $g) {
                if ($date >= substr((string) $g['from_day'], 0, 10) && $date <= substr((string) $g['to_day'], 0, 10)) {
                    $nodata = true;
                    $gapWhy = t((int) $g['kind'] === 1 ? 'af_gap_1' : 'af_gap_2');
                }
            }
            $d = $days[$date] ?? null;
            if ($d !== null) {
                $label = af_day_text($date) . ' · ' . t('af_day_detail', (int) $d['visits'], fmt_hours((int) $d['seconds'])) . ((int) $d['servers'] ? ' · ' . strip_tags(af_servers_of((int) $d['servers'])) : '');
                $html .= '<td class="' . $scale((int) $d['seconds']) . '"><a href="' . h(af_url('afaccount', ['n' => af_no($id), 'day' => $date]) . '#af-visits') . '" title="' . h($label)
                    . '" aria-label="' . h($label) . '">' . $day . '</a></td>';
            } elseif ($nodata) {
                $html .= '<td class="af-nodata" title="' . h(af_day_text($date) . ' · ' . ($gapWhy !== '' ? $gapWhy : t('af_before_data'))) . '"><span>' . $day . '</span></td>';
            } else {
                $html .= '<td class="h0" title="' . h(af_day_text($date)) . '"><span>' . $day . '</span></td>';
            }
        }
        while ($col < 7) {
            $html .= '<td></td>';
            $col++;
        }
        $blocks[] = $html . '</tr></tbody></table>';
        $month = gmdate('Y-m-01', $t + 32 * 86400);
    }
    // the last three months open, the earlier ones under a summary (a phone gets them only when asked)
    $old = array_slice($blocks, 0, max(0, count($blocks) - 3));
    $new = array_slice($blocks, -3);
    if ($old) echo '<details class="af-older"><summary>' . h(t('af_older_months')) . '</summary><div class="af-calendar-grid">' . implode('', $old) . '</div></details>';
    echo '<div class="af-calendar-grid">' . implode('', $new) . '</div></div>';
    if ($ds !== null && $ds['first'] !== '') {
        echo '<p class="small">' . h(t('af_first_day', $ds['first'])) . ($ds['cut'] ? ' ' . h(t('af_first_in_data')) : '') . ' · ' . h(t('af_last_day', $ds['last'])) . '</p>';
    }
    echo '<span id="af-after-calendar"></span></section>';
}

function af_card_entries(int $id, int $kind, string $title, bool $full): void
{
    $rows = af_account_entries($id, $kind);
    $kinds = [AF_KIND_NAME => 'names', AF_KIND_STEAM => 'steam', AF_KIND_COMPUTER => 'computer', AF_KIND_ADDRESS => 'address'];
    $k = $kinds[$kind];
    echo '<section class="card"><h2>' . site_icon($kind === AF_KIND_ADDRESS ? 'map_pin' : ($kind === AF_KIND_NAME ? 'account' : 'database')) . h(t($title, count($rows))) . '</h2>';
    if (!$rows) {
        echo af_empty('af_none_entries') . '</section>';
        return;
    }
    $active = 30;
    foreach (af_settings_list() as $set) {
        if (isset($set['ActiveDays']) && (int) $set['ActiveDays'] > 0) $active = (int) $set['ActiveDays'];
    }
    echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_value')) . '</th>' . ($kind === AF_KIND_ADDRESS ? '<th>' . h(t('af_col_place')) . '</th>' : '')
        . '<th class="r">' . h(t('af_col_logins')) . '</th><th class="r">' . h(t('af_col_time')) . '</th><th>' . h(t('af_col_first')) . '</th><th>' . h(t('af_col_last'))
        . '</th><th title="' . h(t('af_col_others_tip')) . '">' . h(t('af_col_others')) . '</th></tr></thead><tbody>';
    $now = af_game_now();
    foreach ($rows as $r) {
        $value = (string) $r['value'];
        $shown = $kind === AF_KIND_NAME ? $value : af_show($k, $value, $full);
        $used = $r['last_used'] !== null && $now - (int) af_unix(substr((string) $r['last_used'], 0, 19)) <= $active * 86400;
        $others = (int) $r['others'];
        // "who else": the form names the entry by a reference of this session, never by its value
        $who = $others > 0 ? af_whoelse_form($id, $k, $value, h(t('af_n_accounts', $others))) : '<span class="dim">—</span>';
        echo '<tr><td class="cell-main"><code>' . h($shown) . '</code>' . ((int) $r['is_current'] === 1 ? ' <span class="badge ok">' . h(t('af_now')) . '</span>' : '')
            . ($used && (int) $r['is_current'] !== 1 ? ' <span class="badge info">' . h(t('af_used')) . '</span>' : '') . '</td>'
            . ($kind === AF_KIND_ADDRESS ? '<td>' . af_place($r['geo'], $full) . '</td>' : '')
            . '<td class="r">' . fmt_num((int) $r['logins']) . '</td><td class="r">' . h(fmt_hours((int) $r['time_played'])) . '</td><td>' . af_when($r['first_used'])
            . '</td><td>' . af_when($r['last_used']) . '</td><td>' . $who . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}

function af_card_steam(array $acc, int $id, bool $full): void
{
    $steams = af_account_entries($id, AF_KIND_STEAM);
    echo '<section class="card"><h2>' . site_icon('account') . h(t('af_card_steam_acc', count($steams))) . '</h2>';
    if (!$steams) {
        echo af_empty('af_no_steam') . '</section>';
        return;
    }
    echo '<ul class="af-values">';
    foreach ($steams as $s) echo '<li><code>' . h(af_show('steam', (string) $s['value'], $full)) . '</code> <span class="dim small">' . h(t('af_n_logins', (int) $s['logins'])) . '</span></li>';
    echo '</ul><dl class="af-dl">';
    $known = af_bans_known($acc);
    $bans = static fn(string $k): string => $known === 'unknown' ? t('af_bans_unknown') : (string) (int) $acc[$k];
    $rows = [[t('af_steam_name'), (string) $acc['steam_persona']], [t('af_col_country'), (string) $acc['steam_country']], [t('af_steam_since'), (string) $acc['steam_created']],
        [t('af_steam_public'), (int) $acc['steam_visible'] === 1 ? t('yes') : t('no')], [t('af_bans_vac'), $bans('vac_bans')], [t('af_bans_game'), $bans('game_bans')],
        [t('af_steam_days_ban'), (int) $acc['vac_bans'] + (int) $acc['game_bans'] > 0 ? (string) (int) $acc['days_since_ban'] : '—'],
        [t('af_steam_checked'), substr((string) $acc['steam_fetched'], 0, 16)]];
    // the country of the Steam profile with its name in a tooltip (7.10.1)
    foreach ($rows as [$k, $v]) echo '<dt>' . h($k) . '</dt><dd>' . ($v === '' ? '—' : ($k === t('af_col_country') ? country_abbr($v) : h($v))) . '</dd>';
    echo '</dl>';
    if ($known === 'old') echo '<p class="dim small">' . h(t('af_bans_old')) . '</p>';
    if ((string) $acc['steam_id'] !== '' && $full) {
        echo '<p><a href="https://steamcommunity.com/profiles/' . h(rawurlencode((string) $acc['steam_id'])) . '" rel="noopener noreferrer" target="_blank">' . h(t('af_steam_profile')) . '</a></p>';
    }
    echo '</section>';
}

function af_card_visits(int $id, bool $full, bool $held): void
{
    $day = get_str('day', 10);
    if (!preg_match('/^\d{4}-\d\d-\d\d$/D', $day)) $day = '';
    $res = $held ? ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'archive' => true] : af_visit_rows(['account' => $id, 'day' => $day], [], get_int('vpage', 1));
    echo '<section class="card" id="af-visits"><h2>' . site_icon('recent') . h(t('af_card_visits', fmt_num($res['total']))) . '</h2>'
        . af_lead($res['archive'] ? 'af_visits_lead_archive' : 'af_visits_lead_mirror');
    if ($day !== '') echo '<p class="filters"><span class="chip on">' . h(af_day_text($day)) . '</span> <a class="clear" href="' . h(af_url('afaccount', ['n' => af_no($id)]) . '#af-visits') . '">' . h(t('af_clear_filters')) . '</a></p>';
    af_visit_table($res['rows'], $full, false);
    echo pager($res['page'], $res['pages'], ['p' => 'admin', 'a' => 'afaccount', 'n' => af_no($id), 'day' => $day], 'af-visits', 'vpage');
    if (!$held && $res['rows']) {
        $c = afq_rows('SELECT country, COUNT(*) AS visits, SUM(seconds) AS seconds FROM ' . ($res['archive'] ? 'afa_visits' : 'afx_visits') . ' WHERE account_id = ? GROUP BY country ORDER BY visits DESC LIMIT 20', [$id]);
        $sum = max(1, array_sum(array_map(static fn(array $r): int => (int) $r['visits'], $c)));
        echo '<h3>' . h(t('af_card_places')) . '</h3><ul class="af-values">';
        foreach ($c as $r) echo '<li>' . ((string) $r['country'] !== '' ? country_abbr((string) $r['country']) : '—') . ' <span class="dim small">' . h(t('af_place_share', (int) $r['visits'], fmt_hours((int) $r['seconds']), fmt_num(100 * (int) $r['visits'] / $sum, 0))) . '</span></li>';
        echo '</ul>';
    }
    echo '</section>';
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

function af_card_source(array $acc): void
{
    $id = (int) $acc['id'];
    echo '<section class="card af-source"><h2>' . site_icon('database') . h(t('af_card_source')) . '</h2><dl class="af-dl">'
        . '<dt>' . h(t('af_src_id')) . '</dt><dd>' . $id . ' (' . h(t('af_src_game_no', af_no($id))) . ')</dd>'
        . '<dt>' . h(t('af_src_version')) . '</dt><dd>' . fmt_num((int) $acc['src_version']) . '</dd>'
        . '<dt>seq</dt><dd>' . fmt_num((int) $acc['src_seq']) . '</dd>'
        . '<dt>' . h(t('af_src_server')) . '</dt><dd>' . (int) $acc['src_server'] . '</dd>'
        . '<dt>' . h(t('af_src_bytes')) . '</dt><dd>' . fmt_num((int) $acc['src_bytes']) . ' B</dd>'
        . '<dt>' . h(t('af_src_indexed')) . '</dt><dd>' . h(substr((string) $acc['indexed_at'], 0, 19)) . '</dd>'
        . ((string) ($acc['note'] ?? '') !== '' ? '<dt>' . h(t('af_src_note')) . '</dt><dd>' . h((string) $acc['note']) . '</dd>' : '') . '</dl></section>';
}

// ---------------- Multi-accounts (PLAN.md 7.7) ----------------

function af_page_multi(): void
{
    $tab = af_tab('afmulti');
    af_shell('afmulti', t('af_menu_afmulti'), AF_ICON['afmulti'], af_back_key('afmulti', $tab));
    $rules = af_rules();
    $at = af_state()['x']['links_at']['value'] ?? 0;
    echo '<p class="dim">' . h(t('af_multi_head', $at ? date('H:i', (int) $at) : '—', $rules['report'], $rules['signals'])) . '</p>';
    af_tabs('afmulti', $tab, ['watch' => af_watch_count(), 'all' => af_pairs_count('all'), 'judged' => af_pairs_count('judged')]);
    if (in_array($tab, ['watch', 'all', 'judged'], true)) af_multi_pairs($tab);
    elseif ($tab === 'groups') af_multi_groups();
    elseif ($tab === 'computers' || $tab === 'addresses') af_multi_keys($tab);
    elseif ($tab === 'places') af_multi_places();
    else af_multi_stats();
    page_foot();
}

function af_multi_pairs(string $tab): void
{
    $f = ['min' => (string) get_int('min'), 'signal' => (string) get_int('signal'), 'played' => (string) get_int('played'), 'text' => get_str('text', 32),
        'days' => $tab === 'all' && get_str('days', 6) === 'never' ? 'never' : '', 'undone' => $tab === 'judged' && get_str('undone', 1) === '1' ? '1' : ''];
    $keep = array_filter($f, static fn(string $v): bool => $v !== '' && $v !== '0');
    $params = ['p' => 'admin', 'a' => 'afmulti', 'tab' => $tab] + $keep;
    echo af_lead('af_multi_lead_' . $tab);
    echo '<form class="toolbar af-filters" method="get" action="' . h(base_path() . 'index.php') . '">' . af_get_fields('afmulti', ['tab' => $tab])
        . af_select('min', t('af_f_min_score'), ['0' => t('af_any'), '25' => '≥ 25', '55' => '≥ 55', '80' => '≥ 80'], $f['min'])
        . af_select('signal', t('af_f_signal'), ['0' => t('af_any'), (string) AF_LINK_COMPUTER => t('af_why_computer'), (string) AF_LINK_STEAM => t('af_why_steam'),
            (string) AF_LINK_ADDRESS => t('af_why_address'), (string) AF_LINK_NETWORK => t('af_why_network')], $f['signal'])
        . af_select('played', t('af_f_played'), ['0' => t('af_any'), '1' => t('af_span_24h'), '7' => t('af_span_days', 7), '30' => t('af_span_days', 30)], $f['played'])
        . '<label class="af-field">' . h(t('af_f_text')) . ' <input type="search" name="text" maxlength="32" value="' . h($f['text']) . '"></label>'
        . ($tab === 'all' ? af_select('days', t('af_f_days'), ['' => t('af_any'), 'never' => t('af_f_days_never')], $f['days']) : '')
        . ($tab === 'judged' ? af_select('undone', t('af_f_judged'), ['' => t('af_f_judged_now'), '1' => t('af_f_judged_undone')], $f['undone']) : '')
        . '<button type="submit">' . site_icon('filters') . h(t('af_filter')) . '</button>'
        . ($keep ? '<a class="clear" href="' . h(af_url('afmulti', ['tab' => $tab])) . '">' . h(t('af_clear_filters')) . '</a>' : '') . '</form>';
    $order = table_order(AF_PAIR_ORDER);
    $res = af_pairs($tab, $f + ['undone' => $f['undone'] === '1'], $order, get_int('page', 1));
    echo '<section class="card"><h2>' . site_icon('af_multi') . h(t('af_pairs_found', fmt_num($res['total']))) . '</h2>';
    if (!$res['rows']) {
        echo af_empty($tab === 'watch' ? 'af_none_watch' : 'af_none_pairs', af_rules()['report']);
    } else {
        $th = static fn(string $k, string $label, string $class = ''): string => order_header($k, $label, $order, $params, $class);
        echo '<div class="scroll"><table class="list stack-sm af-table af-pairs"><thead><tr><th>' . h(t('af_col_a')) . '</th><th>' . h(t('af_col_b')) . '</th>'
            . $th('score', t('af_col_score')) . '<th>' . h(t('af_col_why')) . '</th>' . $th('handovers', t('af_col_handovers'), 'r') . $th('overlaps', t('af_col_overlaps'), 'r')
            . af_th_tip($th('days', t('af_col_days_abc')), t('af_col_days_tip')) . af_th_tip($th('last', t('af_col_last_ab')), t('af_col_last_ab_tip')) . '<th>' . h(t('af_col_verdict')) . '</th></tr></thead><tbody>';
        foreach ($res['rows'] as $r) {
            echo '<tr><td class="cell-main">' . af_acc((int) $r['a'], (string) $r['a_name']) . '</td><td>' . af_acc((int) $r['b'], (string) $r['b_name']) . '</td><td>'
                . af_score((int) $r['score']) . '</td><td>' . af_why((int) $r['bits'], (int) $r['name_sim'], (int) $r['shared_computers'], (int) $r['shared_addresses']) . '</td>'
                . '<td class="r" title="' . h(t('af_times_tip')) . '">' . (int) $r['handovers'] . '</td><td class="r" title="' . h(t('af_times_tip')) . '">' . (int) $r['overlaps'] . '</td>'
                . '<td>' . af_days_cell($r, (string) $r['a_name'], (string) $r['b_name']) . '</td><td>' . af_when_day($r['a_last']) . ' / ' . af_when_day($r['b_last']) . '</td>'
                . '<td>' . af_verdict_cell((int) ($r['verdict'] ?? 0), $r['decided_by'] ?? null, (int) $r['a'], (int) $r['b'], af_back_key('afmulti', $tab),
                isset($r['decided']) ? (string) $r['decided'] : null) . '</td></tr>';
        }
        echo '</tbody></table></div>' . pager($res['page'], $res['pages'], $params + ['order' => order_param($order)]);
    }
    if ($tab === 'watch') {
        if (!af_feature('verdicts')) echo '<p class="dim small">' . h(t('af_verdict_off')) . '</p>';
        $never = af_pairs_count('all', ['days' => 'never']);
        if ($never > 0) echo '<p class="small"><a href="' . h(af_url('afmulti', ['tab' => 'all', 'days' => 'never'])) . '">' . h(t('af_never_pairs', $never)) . '</a></p>';
    }
    echo '<p class="dim small">' . h(t('af_days_note')) . '</p><p class="dim small">' . h(t('af_score_note')) . '</p>' . af_index_line() . '</section>';
}

function af_multi_keys(string $tab): void
{
    $kind = $tab === 'computers' ? AF_KIND_COMPUTER : AF_KIND_ADDRESS;
    echo af_lead('af_multi_lead_' . $tab);
    $res = af_top_keys($kind, get_int('page', 1));
    $k = $kind === AF_KIND_ADDRESS ? 'address' : 'computer';
    echo '<section class="card"><h2>' . site_icon($kind === AF_KIND_ADDRESS ? 'map_pin' : 'database') . h(t($k === 'address' ? 'af_addresses_found' : 'af_computers_found', fmt_num($res['total']))) . '</h2>';
    if (!$res['rows']) {
        echo af_empty('af_none_keys') . '</section>';
        return;
    }
    $full = af_reveal_active();
    if ($full && !empty(af_site_settings()['mask_default'])) af_audit('keys_full', null, '', '', t('af_audit_list', $tab));
    echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_value')) . '</th><th class="r">' . h(t('af_col_accounts')) . '</th><th>'
        . h(t('af_col_names')) . '</th><th>' . h(t('af_col_last')) . '</th>' . ($kind === AF_KIND_ADDRESS ? '<th>' . h(t('af_col_place')) . '</th>' : '') . '</tr></thead><tbody>';
    foreach ($res['rows'] as $r) {
        $names = array_map(static fn(array $n): string => af_acc((int) $n['id'], (string) $n['name']), $r['names']);
        $more = $names ? (int) $r['accounts'] - count($names) : 0;
        // the rest of them: the "who else" of the first account's entry
        $rest = $more > 0 ? ' ' . af_whoelse_form((int) $r['names'][0]['id'], $k, (string) $r['value'], h(t('af_and_more', $more)), t('af_whoelse_' . $k)) : '';
        echo '<tr><td class="cell-main"><code>' . h(af_show($k, (string) $r['value'], $full)) . '</code>'
            . ($r['public'] ? ' <span class="badge info" title="' . h(t('af_public_key_tip', $res['limit'])) . '">' . h(t('af_public_key')) . '</span>' : '') . '</td>'
            . '<td class="r">' . (int) $r['accounts'] . '</td><td>' . implode(', ', $names) . $rest . '</td><td>' . af_when($r['last_used']) . '</td>'
            . ($kind === AF_KIND_ADDRESS ? '<td>' . af_place($r['geo'], $full) . '</td>' : '') . '</tr>';
    }
    echo '</tbody></table></div>' . pager($res['page'], $res['pages'], ['p' => 'admin', 'a' => 'afmulti', 'tab' => $tab]) . '</section>';
}

function af_multi_places(): void
{
    $days = in_array(get_int('period', 90), [30, 90, 365], true) ? get_int('period', 90) : 90;
    $country = get_str('country', 4);
    $min = max(2, min(30, get_int('min', 2)));
    $place = get_int('place');
    $judged = get_str('judged', 1) === '1';
    echo af_lead('af_multi_lead_places');
    echo '<form class="toolbar af-filters" method="get" action="' . h(base_path() . 'index.php') . '">' . af_get_fields('afmulti', ['tab' => 'places'])
        . af_select('period', t('af_f_period'), ['30' => t('af_span_days', 30), '90' => t('af_span_days', 90), '365' => t('af_span_days', 365)], (string) $days)
        . af_select('country', t('af_col_country'), af_countries_options(), $country)
        . af_select('min', t('af_f_min_accounts'), ['2' => '2', '3' => '3', '5' => '5', '10' => '10'], (string) $min)
        . '<button type="submit">' . site_icon('filters') . h(t('af_filter')) . '</button></form>';
    $params = ['p' => 'admin', 'a' => 'afmulti', 'tab' => 'places', 'period' => $days, 'country' => $country, 'min' => $min];
    if ($place > 0) {
        $pp = af_place_pairs($place, $days, $judged);
        echo '<section class="card" id="af-place"><h2>' . site_icon('map_pin') . h(t('af_place_pairs')) . '</h2>';
        if ($pp === null) echo '<p class="note warn">' . h(t('af_place_too_big', (int) af_site_set('place_group_max'))) . '</p>';
        else {
            $p = $pp['place'];
            echo '<p>' . af_place_text((string) $p['country_code'], (string) $p['region'], (string) $p['city'], (string) $p['isp']) . ' · '
                . h(t('af_n_accounts', $pp['accounts'])) . ' · <a href="' . h(url($params + ['place' => $place, 'judged' => $judged ? '' : '1']) . '#af-place') . '">'
                . h(t($judged ? 'af_hide_judged' : 'af_show_judged')) . '</a></p>';
            af_pairs_hint_table($pp['pairs']);
        }
        echo '</section>';
    }
    $res = af_place_groups($days, $country, $min, get_int('page', 1));
    echo '<section class="card"><h2>' . site_icon('map_pin') . h(t('af_places_found', fmt_num($res['total']))) . '</h2>';
    if (!$res['rows']) {
        echo af_empty('af_none_places') . '</section>';
        return;
    }
    echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_place')) . '</th><th>' . h(t('af_col_isp')) . '</th><th class="r">'
        . h(t('af_col_accounts')) . '</th><th>' . h(t('af_col_last')) . '</th><th></th></tr></thead><tbody>';
    foreach ($res['rows'] as $r) {
        echo '<tr><td class="cell-main">' . af_place_text((string) $r['country_code'], (string) $r['city']) . '</td><td>' . h((string) $r['isp']) . '</td>'
            . '<td class="r">' . (int) $r['accounts'] . '</td><td>' . af_when($r['last_used']) . '</td><td>'
            . ($r['big'] ? '<span class="dim">' . h(t('af_place_big')) . '</span>' : '<a class="btn small" href="' . h(url($params + ['place' => (int) $r['place_id']]) . '#af-place') . '">' . h(t('af_show')) . '</a>')
            . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($res['page'], $res['pages'], $params) . '</section>';
}

// the pairs of a place (or any few accounts) with their hints
function af_pairs_hint_table(array $pairs): void
{
    if (!$pairs) {
        echo af_empty('af_none_pairs_place');
        return;
    }
    echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_pair')) . '</th><th>' . h(t('af_col_why')) . '</th><th class="r">' . h(t('af_col_handovers'))
        . '</th><th class="r">' . h(t('af_col_overlaps')) . '</th><th>' . h(t('af_col_days')) . '</th><th>' . h(t('af_col_linked')) . '</th></tr></thead><tbody>';
    foreach ($pairs as $p) {
        $why = [];
        if ($p['name_sim'] >= 60) $why[] = t('af_hint_name', (int) $p['name_sim']);
        if ($p['same24']) $why[] = t('af_why_network');
        if ($p['handovers'] >= 2) $why[] = t('af_hint_handovers');
        echo '<tr' . ($p['suspect'] ? ' class="af-suspect"' : '') . '><td class="cell-main">' . af_acc((int) $p['a'], (string) $p['a_name']) . ' ↔ ' . af_acc((int) $p['b'], (string) $p['b_name'])
            . ($p['suspect'] ? ' <span class="badge warn">' . h(t('af_suspect')) . '</span>' : '') . '</td><td>' . h(implode(' · ', $why)) . '</td><td class="r">' . (int) $p['handovers']
            . '</td><td class="r">' . (int) $p['overlaps'] . '</td><td>' . af_days_cell($p, (string) $p['a_name'], (string) $p['b_name']) . '</td><td>'
            . ($p['linked'] !== null ? '<a href="' . h(af_url('afaccount', ['n' => af_no((int) $p['a'])]) . '#af-links') . '">' . h(t('af_linked_yes', (int) $p['linked'])) . '</a>'
                : '<span class="dim">' . h(t('no')) . '</span>') . ($p['verdict'] > 0 ? ' ' . af_verdict((int) $p['verdict']) : '') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function af_multi_stats(): void
{
    $s = af_pair_stats();
    echo af_lead('af_multi_lead_stats');
    echo stat_tiles([t('af_stat_pairs') => fmt_num($s['all']), t('af_tile_watch') => fmt_num($s['watch']), t('af_verdict_1') => fmt_num($s['verdicts'][1]),
        t('af_verdict_2') => fmt_num($s['verdicts'][2]), t('af_verdict_3') => fmt_num($s['verdicts'][3]), t('af_stat_undone') => fmt_num($s['undone'])]);
    echo '<section class="card"><h2>' . site_icon('chart') . h(t('af_stat_scores')) . '</h2>'
        . activity_chart($s['scores'], ['0–24', '25–54', '55–79', '80–100'], t('af_stat_scores'), 0)
        . '<table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_score')) . '</th><th class="r">' . h(t('af_stat_pairs')) . '</th></tr></thead><tbody>';
    foreach (['0–24', '25–54', '55–79', '80–100'] as $i => $label) echo '<tr><td>' . h($label) . '</td><td class="r">' . fmt_num($s['scores'][$i]) . '</td></tr>';
    echo '</tbody></table><p class="dim small">' . h(t('af_score_note')) . '</p></section>';
}

// ---------------- Activity (PLAN.md 7.8, 7.9, 7.9a) ----------------

function af_page_activity(): void
{
    $tab = af_tab('afactivity');
    af_shell('afactivity', t('af_menu_afactivity'), AF_ICON['afactivity'], af_back_key('afactivity', $tab));
    af_tabs('afactivity', $tab);
    if ($tab === 'days') af_activity_days();
    elseif ($tab === 'places') af_activity_places();
    else af_activity_visits($tab === 'visitors');
    page_foot();
}

function af_activity_visits(bool $visitors): void
{
    $span = get_str('span', 3) === '' ? 7 : get_int('span', 7);
    if (!in_array($span, AF_SPANS, true)) $span = 7;
    $day = preg_match('/^\d{4}-\d\d-\d\d$/D', get_str('day', 10)) ? get_str('day', 10) : '';
    $from = preg_match('/^\d{4}-\d\d-\d\d$/D', get_str('from', 10)) ? get_str('from', 10) : '';
    $f = ['country' => get_str('country', 4), 'net' => in_array(get_str('net', 5), ['vpn', 'novpn'], true) ? get_str('net', 5) : '', 'server' => (string) get_int('server')];
    $keep = array_filter($f + ['span' => (string) $span, 'day' => $day, 'from' => $from], static fn(string $v): bool => $v !== '' && $v !== '0') + ['span' => (string) $span];
    $tab = $visitors ? 'visitors' : 'visits';
    echo af_lead($visitors ? 'af_visitors_lead' : 'af_visits_lead');
    $servers = ['0' => t('af_any')];
    if (af_feature('masks')) {
        foreach (af_servers() as $s) {
            if (!$s['retired'] && $s['id'] >= 1 && $s['id'] <= 16) $servers[(string) $s['id']] = $s['name'] !== '' ? $s['name'] : '#' . $s['id'];
        }
    }
    echo '<form class="toolbar af-filters" method="get" action="' . h(base_path() . 'index.php') . '">' . af_get_fields('afactivity', ['tab' => $tab, 'day' => $day, 'from' => $from])
        . af_select('span', t('af_f_period'), af_span_options(), (string) $span)
        . (count($servers) > 1 ? af_select('server', t('af_col_server'), $servers, $f['server']) : '')
        . af_select('country', t('af_col_country'), af_countries_options(), $f['country'])
        . af_select('net', t('af_f_link'), ['' => t('af_any'), 'vpn' => t('af_f_vpn_only'), 'novpn' => t('af_f_vpn_none')], $f['net'])
        . '<button type="submit">' . site_icon('filters') . h(t('af_filter')) . '</button>'
        . (count($keep) > 1 || $span !== 7 ? '<a class="clear" href="' . h(af_url('afactivity', ['tab' => $tab])) . '">' . h(t('af_clear_filters')) . '</a>' : '') . '</form>';
    if ($day !== '' || $from !== '') {
        echo '<p class="filters"><span class="chip on">' . h($day !== '' ? af_day_text($day) : t('af_week_of', af_day_text($from))) . '</span></p>';
    }
    $q = $f;
    if ($day !== '') $q['day'] = $day;
    elseif ($from !== '') $q['from'] = $from . ' 00:00:00';
    elseif ($span > 0) $q['from'] = af_ago_dt($span);
    $full = af_reveal_active();
    $params = ['p' => 'admin', 'a' => 'afactivity', 'tab' => $tab] + $keep;
    if ($visitors) {
        $order = table_order(AF_VISITOR_ORDER);
        $res = af_last_visitors($q, $order, get_int('page', 1));
        if ($full && !empty(af_site_settings()['mask_default']) && $res['rows']) af_audit('visits_full', null, '', '', t('af_audit_list', $tab));
        echo '<section class="card"><h2>' . site_icon('recent') . h(t('af_visitors_found', fmt_num($res['total']))) . '</h2>';
        if (!$res['rows']) echo af_empty('af_none_visits');
        else {
            $th = static fn(string $k, string $label, string $class = ''): string => order_header($k, $label, $order, $params, $class);
            echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr>' . $th('when', t('af_col_last')) . $th('visits', t('af_col_visits'), 'r') . '<th class="r">' . h(t('af_col_time'))
                . '</th>' . $th('account', t('af_col_account')) . '<th>' . h(t('af_col_name')) . '</th><th>' . h(t('af_col_address')) . '</th><th>' . h(t('af_col_computer'))
                . '</th><th>' . h(t('af_col_country')) . '</th></tr></thead><tbody>';
            foreach ($res['rows'] as $r) {
                $l = $r['last'] ?? [];
                echo '<tr><td class="cell-main">' . af_when((string) $r['last_start']) . '</td><td class="r">' . fmt_num((int) $r['n']) . '</td><td class="r">' . h(fmt_hours((int) $r['seconds']))
                    . '</td><td>' . af_acc((int) $r['account_id'], (string) $r['account_name']) . '</td><td>' . h((string) ($l['name'] ?? '')) . '</td><td><code>'
                    . h(af_show('address', (string) ($l['address'] ?? ''), $full)) . '</code></td><td>' . af_computer_code((string) ($l['computer'] ?? ''), $full) . '</td><td>'
                    . country_abbr((string) ($l['country'] ?? '')) . '</td></tr>';
            }
            echo '</tbody></table></div>' . pager($res['page'], $res['pages'], $params + ['order' => order_param($order)]);
        }
    } else {
        $order = table_order(AF_VISIT_ORDER);
        $res = af_visit_rows($q, $order, get_int('page', 1));
        if ($full && !empty(af_site_settings()['mask_default']) && $res['rows']) af_audit('visits_full', null, '', '', t('af_audit_list', $tab));
        echo '<section class="card"><h2>' . site_icon('recent') . h(t('af_visits_found', fmt_num($res['total']))) . '</h2>';
        af_visit_table($res['rows'], $full, true);
        echo pager($res['page'], $res['pages'], $params + ['order' => order_param($order)]);
    }
    echo af_index_line() . '</section>';
}

function af_activity_days(): void
{
    $span = in_array(get_int('span', 30), [30, 90, 365], true) ? get_int('span', 30) : 30;
    // 7.11.0 (WWW-50): one server's chart while every mapped server marks its visits (AntiFake 2.2.0), 92 days at most
    $servers = af_feature('masks') ? af_days_servers() : [];
    $srv = get_int('srv');
    if (!isset($servers[$srv])) $srv = 0;
    if ($srv > 0 && $span > 90) $span = 90;
    $kind = in_array(get_int('table', 3), [1, 2, 3], true) ? get_int('table', 3) : 3;
    echo af_lead('af_days_lead');
    if (!af_archive_on()) {
        echo '<p class="note info">' . h(t('af_archive_off_note')) . '</p>';
        return;
    }
    $meta = af_days_meta();
    if ($meta['since'] === '') {
        echo '<p class="note info">' . h(t('af_days_empty')) . '</p>';
        return;
    }
    $arch = af_archive_status();
    if ($arch['pauses']) echo '<p class="note warn">' . h(t('af_archive_paused')) . '</p>';
    $stretch = (int) ($meta['state']['stretched']['value'] ?? 0) > 0;
    foreach (af_settings_list() as $set) {
        $c = $set['VisitCooldownMinutes'] ?? null;
        if ($c !== null && ((int) $c === 0 || (int) $c > 60)) $stretch = true;
    }
    if ($stretch) echo '<p class="note warn">' . h(t('af_days_stretched')) . '</p>';
    echo '<div class="filters">';
    foreach ($srv > 0 ? [30, 90] : [30, 90, 365] as $s) echo '<a class="chip' . ($s === $span ? ' on' : '') . '" href="' . h(af_url('afactivity', ['tab' => 'days', 'span' => $s, 'table' => $kind]
        + ($srv > 0 ? ['srv' => $srv] : []))) . '">' . h($s === 365 ? t('af_span_12m') : t('af_span_days', $s)) . '</a>';
    if ($servers) {
        echo '<span class="af-srv-chips"><a class="chip' . ($srv === 0 ? ' on' : '') . '" href="' . h(af_url('afactivity', ['tab' => 'days', 'span' => $span, 'table' => $kind])) . '">'
            . h(t('af_days_all_servers')) . '</a>';
        foreach ($servers as $id => $label) echo ' <a class="chip' . ($srv === $id ? ' on' : '') . '" href="' . h(af_url('afactivity', ['tab' => 'days', 'span' => min($span, 90), 'table' => $kind, 'srv' => $id]))
            . '">' . h($label) . '</a>';
        echo '</span>';
    }
    echo '<span class="dim small af-since" title="' . h($meta['cut'] > 0 ? t('af_days_cut_tip', $meta['full_from'], $meta['cut']) : '') . '">' . h(t('af_data_since_full', $meta['since'],
        $meta['full_from'] !== '' ? $meta['full_from'] : $meta['since'])) . '</span></div>';
    $tiles = af_days_tiles();
    $series = $srv > 0 ? af_days_series_server($span, $srv) : af_days_series($span);
    $rows = $series['rows'];
    $sumNew = array_sum(array_column($rows, 'new'));
    $best = ['accounts' => 0, 'day' => ''];
    foreach ($rows as $d => $r) {
        if ($r['accounts'] > $best['accounts']) $best = ['accounts' => $r['accounts'], 'day' => $d];
    }
    $avg = $series['kind'] === 1 ? array_sum(array_column($rows, 'accounts')) / max(1, count($rows)) : null;
    echo stat_tiles([t('af_tile_today') => ['value' => fmt_num($tiles['today']), 'detail' => t('af_tile_yesterday', (int) $tiles['yesterday']), 'title' => t('af_tile_today_tip')],
        t('af_tile_7') => ['value' => fmt_num($tiles['d7']), 'detail' => t('af_tile_prev7', (int) $tiles['prev7']), 'title' => t('af_tile_7_tip')],
        t('af_tile_30') => ['value' => fmt_num($tiles['d30']), 'title' => t('af_tile_30_tip')],
        t('af_tile_avg') => $avg === null ? '—' : fmt_num($avg, 1),
        t('af_tile_new_period') => fmt_num($sumNew),
        t('af_tile_best') => ['value' => fmt_num($best['accounts']), 'detail' => $best['day'] !== '' ? af_day_text($best['day']) : '']]);
    echo '<section class="card"><h2>' . site_icon('chart') . h(t($series['kind'] === 2 ? 'af_chart_weeks' : 'af_chart_days')) . ($srv > 0 ? ' · ' . h($servers[$srv]) : '') . '</h2>'
        . af_lead('af_chart_lead') . af_days_chart($series)
        . ($srv > 0 ? '<p class="dim small">' . h(t('af_days_srv_since', $series['since'] !== '' ? $series['since'] : '—')) . '</p>' : '') . '</section>';
    $order = table_order(AF_PERIOD_ORDER);
    $per = af_days_periods($kind, $order, get_int('page', 1));
    $params = ['p' => 'admin', 'a' => 'afactivity', 'tab' => 'days', 'span' => $span, 'table' => $kind];
    echo '<section class="card" id="af-periods"><h2>' . site_icon('calendar') . h(t('af_periods')) . '</h2><div class="filters">';
    foreach ([3 => 'af_period_months', 2 => 'af_period_weeks', 1 => 'af_period_days'] as $k => $label) {
        echo '<a class="chip' . ($k === $kind ? ' on' : '') . '" href="' . h(af_url('afactivity', ['tab' => 'days', 'span' => $span, 'table' => $k]) . '#af-periods') . '">' . h(t($label)) . '</a>';
    }
    echo '</div>';
    if (!$per['rows']) echo af_empty('af_days_empty');
    else {
        $th = static fn(string $k, string $label, string $class = ''): string => order_header($k, $label, $order, $params, $class, 'af-periods');
        echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr>' . $th('period', t('af_col_period')) . $th('accounts', t('af_col_unique'), 'r') . $th('new', t('af_col_new'), 'r')
            . $th('back', t('af_col_back'), 'r') . $th('visits', t('af_col_visits'), 'r') . $th('seconds', t('af_col_time'), 'r') . '<th class="r">' . h(t('af_col_avg_day')) . '</th></tr></thead><tbody>';
        $today = af_today();
        foreach ($per['rows'] as $r) {
            $first = substr((string) $r['first_day'], 0, 10);
            $running = af_period_last($kind, $first) >= $today;
            $label = $kind === 3 ? substr($first, 0, 7) : ($kind === 2 ? t('af_week_of', $first) : $first);
            echo '<tr><td class="cell-main">' . h($label) . ($running ? ' <span class="dim" title="' . h(t('af_running')) . '">*</span>' : '') . '</td><td class="r">' . fmt_num((int) $r['accounts'])
                . '</td><td class="r">' . fmt_num((int) $r['new_accounts']) . '</td><td class="r">' . fmt_num((int) $r['back']) . '</td><td class="r">' . fmt_num((int) $r['visits'])
                . '</td><td class="r">' . h(fmt_hours((int) $r['seconds'])) . '</td><td class="r">' . ($kind === 1 ? '—' : fmt_num($r['avg'], 1)) . '</td></tr>';
        }
        echo '</tbody></table></div><p class="dim small">* ' . h(t('af_running')) . '</p>' . pager($per['page'], $per['pages'], $params + ['order' => order_param($order)], 'af-periods');
    }
    if ($meta['cut'] > 0) echo '<p class="dim small">' . h(t('af_days_cut_note', $meta['full_from'], $meta['cut'])) . '</p>';
    if ((int) ($meta['gap2']['accounts'] ?? 0) > 0) echo '<p class="dim small">' . h(t('af_days_gap2_note', (int) $meta['gap2']['accounts'], (string) $meta['gap2']['from_day'], (string) $meta['gap2']['to_day'])) . '</p>';
    echo '<p class="dim small">' . h(t('af_days_server_note')) . '</p></section>';
    // 7.15.0 (IDEA-13, IDEA-14)
    echo af_returns_card($meta) . af_visit_length_card($meta);
}

// 7.15.0 (IDEA-13): the returns of the new accounts by the week of their first day
function af_returns_card(array $meta): string
{
    $rows = af_cohorts($meta['full_from'] !== '' ? $meta['full_from'] : $meta['since']);
    $out = '<section class="card" id="af-returns"><h2>' . site_icon('players') . h(t('af_ret_title')) . '</h2>' . af_lead('af_ret_lead');
    if (!$rows) return $out . af_empty('af_ret_none') . '</section>';
    $out .= '<div class="scroll"><table class="list compact af-table af-cohorts"><thead><tr><th>' . h(t('af_ret_week')) . '</th><th class="r">' . h(t('af_ret_new'))
        . '</th><th class="r">' . h(t('af_ret_d', 1)) . '</th><th class="r">' . h(t('af_ret_d', 7)) . '</th><th class="r">' . h(t('af_ret_d', 30)) . '</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $out .= '<tr><td class="nowrap mono">' . h($r['week']) . '</td><td class="r">' . fmt_num($r['n']) . '</td>';
        foreach ([1, 7, 30] as $d) {
            $s = $r['share'][$d];
            $out .= $s === null ? '<td class="r dim" title="' . h($r['n'] < AF_COHORT_MIN ? t('af_ret_small', AF_COHORT_MIN) : t('af_ret_young')) . '">—</td>'
                : '<td class="r cohort-cell s' . min(9, (int) floor(10 * $s)) . '"><strong>' . fmt_num(100 * $s, 0) . '%</strong><span class="dim small">' . fmt_num($r['back'][$d]) . '/' . fmt_num($r['n']) . '</span></td>';
        }
        $out .= '</tr>';
    }
    return $out . '</tbody></table></div></section>';
}

// 7.15.0 (IDEA-14): more visits or longer visits - the weeks with the quartiles of a visit and the change of the time split
function af_visit_length_card(array $meta): string
{
    $rows = af_visit_weeks();
    $out = '<section class="card" id="af-visit-length"><h2>' . site_icon('clock') . h(t('af_vl_title')) . '</h2>' . af_lead('af_vl_lead');
    if (!$rows) return $out . af_empty('af_none_visits') . '</section>';
    $gap = $meta['gap2'] ?? [];
    $hours = static fn(?float $s): string => $s === null ? '—' : ($s >= 0 ? '+' : '−') . fmt_num(abs($s) / 3600, 1) . ' h';
    $out .= '<div class="scroll"><table class="list compact af-table"><thead><tr><th>' . h(t('af_ret_week')) . '</th><th class="r">' . h(t('af_col_visits')) . '</th><th class="r">'
        . h(t('af_vl_median')) . '</th><th class="r">' . h(t('af_vl_quart')) . '</th><th class="r">' . h(t('af_col_time')) . '</th><th class="r">' . h(t('af_vl_by_count'))
        . '</th><th class="r">' . h(t('af_vl_by_length')) . '</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $end = af_period_last(2, $r['week']);
        $broken = !empty($gap['from_day']) && (string) $gap['from_day'] <= $end && (string) ($gap['to_day'] ?? '') >= $r['week'];
        $out .= '<tr><td class="nowrap mono">' . h($r['week']) . ($r['running'] ? ' <span class="dim" title="' . h(t('af_running')) . '">*</span>' : '')
            . ($broken ? ' <span class="badge warn" title="' . h(t('af_vl_gap_tip')) . '">!</span>' : '') . '</td><td class="r">'
            . fmt_num($r['visits']) . '</td><td class="r mono">' . h(fmt_hours($r['med'])) . '</td><td class="r mono dim">' . h(fmt_hours($r['q1']) . '–' . fmt_hours($r['q3']))
            . '</td><td class="r">' . h(fmt_hours($r['seconds'])) . '</td><td class="r mono">' . h($hours($r['by_count'])) . '</td><td class="r mono">' . h($hours($r['by_length'])) . '</td></tr>';
    }
    return $out . '</tbody></table></div>' . ($rows[0]['running'] ? '<p class="dim small">* ' . h(t('af_running')) . '</p>' : '') . '<p class="dim small">' . h(t('af_vl_note')) . '</p></section>';
}

function af_activity_places(): void
{
    $span = get_str('span', 3) === '' ? 30 : get_int('span', 30);
    if (!in_array($span, AF_SPANS, true)) $span = 30;
    $country = get_str('country', 4);
    $full = af_reveal_active();
    echo af_lead('af_places_lead');
    echo '<form class="toolbar af-filters" method="get" action="' . h(base_path() . 'index.php') . '">' . af_get_fields('afactivity', ['tab' => 'places', 'country' => $country])
        . af_select('span', t('af_f_period'), af_span_options(), (string) $span) . '<button type="submit">' . site_icon('filters') . h(t('af_filter')) . '</button></form>';
    echo '<div class="admin-pair"><section class="card"><h2>' . site_icon('map_pin') . h(t('af_card_countries_all')) . '</h2>';
    af_country_table(af_countries($span), true);
    echo '</section><section class="card"><h2>' . site_icon('server') . h(t('af_card_isps_20')) . '</h2>';
    $isps = af_places($span, $country, 'isp', 20);
    if (!$isps) echo af_empty('af_none_visits');
    else {
        echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_isp')) . '</th><th class="r">' . h(t('af_col_accounts')) . '</th><th class="r">'
            . h(t('af_col_visits')) . '</th></tr></thead><tbody>';
        foreach ($isps as $i) echo '<tr><td class="cell-main">' . h((string) ($i['isp'] ?? '') !== '' ? (string) $i['isp'] : '—') . '</td><td class="r">' . (int) $i['accounts'] . '</td><td class="r">' . (int) $i['visits'] . '</td></tr>';
        echo '</tbody></table></div>';
    }
    echo '</section></div>';
    if ($country !== '') {
        $cities = af_places($span, $country, 'city', 100);
        // the code in the title with its name in a tooltip: the text with a mark where the code goes (7.10.1)
        echo '<section class="card"><h2>' . site_icon('map_pin') . str_replace("\x01", country_abbr($country), h(t('af_card_cities', "\x01"))) . '</h2>';
        if (!$cities) echo af_empty('af_none_visits');
        else {
            echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_region')) . '</th><th>' . h(t('af_col_city')) . '</th><th class="r">' . h(t('af_col_accounts'))
                . '</th><th class="r">' . h(t('af_col_visits')) . '</th></tr></thead><tbody>';
            foreach ($cities as $c) echo '<tr><td>' . h((string) $c['region']) . '</td><td class="cell-main">' . h((string) $c['city']) . '</td><td class="r">' . (int) $c['accounts'] . '</td><td class="r">' . (int) $c['visits'] . '</td></tr>';
            echo '</tbody></table></div>';
        }
        echo '</section>';
    }
    // the search of a place (/geosearch): the fields instead of its syntax, sent by POST and kept in the session (a host
    // name or a postal code is never in an address of a page)
    $token = get_str('geo', 16);
    $saved = $token !== '' ? af_search_get($token) : null;
    $g = $saved !== null && $saved['in'] === 'geo' ? (array) json_decode((string) $saved['q'], true) : [];
    foreach (array_keys(AF_GEO_FIELDS) as $k) $g[$k] = is_string($g[$k] ?? null) ? $g[$k] : '';
    foreach (['proxy', 'hosting', 'mobile'] as $k) $g[$k] = ($g[$k] ?? false) === true;
    echo '<section class="card" id="af-geo"><h2>' . site_icon('search') . h(t('af_geo_search')) . '</h2><form class="toolbar af-filters" method="post" action="' . h(af_url('afactivity')) . '">'
        . csrf_field() . '<input type="hidden" name="do" value="geosearch"><input type="hidden" name="span" value="' . $span . '"><input type="hidden" name="country" value="' . h($country) . '">';
    foreach (AF_GEO_FIELDS as $k => $col) {
        if (in_array($k, ['host', 'zip'], true) && !$full) continue;
        echo '<label class="af-field">' . h(t('af_geo_' . $k)) . ' <input type="text" name="g' . $k . '" maxlength="48" value="' . h((string) $g[$k]) . '"></label>';
    }
    foreach (['proxy', 'hosting', 'mobile'] as $k) echo '<label class="chip"><input type="checkbox" name="g' . $k . '" value="1"' . ($g[$k] ? ' checked' : '') . '> ' . h(t('af_flag_' . $k)) . '</label>';
    echo '<button type="submit">' . site_icon('search') . h(t('find')) . '</button></form>';
    if ($token !== '' && $saved === null) echo '<p class="note warn">' . h(t('af_search_expired')) . '</p>';
    if (!$full) {
        $g['host'] = '';
        $g['zip'] = '';
    }
    $at = af_accounts_at($g);
    if (array_filter($g)) {
        if ($full && !empty(af_site_settings()['mask_default'])) af_audit('places_full', null, '', '', t('af_audit_list', 'places'));
        if (!$at) echo af_empty('af_none_found');
        else {
            echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_account')) . '</th><th class="r">' . h(t('af_col_addresses_here')) . '</th><th>'
                . h(t('af_col_last')) . '</th><th>' . h(t('af_col_isp')) . '</th></tr></thead><tbody>';
            foreach ($at as $r) {
                echo '<tr><td class="cell-main">' . af_acc((int) $r['account_id'], (string) $r['name']) . '</td><td class="r">' . (int) $r['addresses'] . '</td><td>' . af_when($r['last_used'])
                    . '</td><td>' . h((string) $r['isp']) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
    }
    echo '</section>';
}

// ---------------- AntiFake settings (PLAN.md 7.10: M2; in M1 a card) ----------------

// ---------------- System (PLAN.md 7.11, 7.12) ----------------

function af_system_post(string $do): void
{
    $back = af_url('afsystem', ['tab' => post_str('tab', 10)]);
    if (!in_array($do, ['map', 'switches', 'privacy', 'resend', 'job'], true)) {
        flash('bad', t('adm_bad_action'));
        redirect($back);
    }
    if (($why = admin_reauth(true)) !== '') {
        flash('bad', $why);
        redirect($back);
    }
    $site = af_site_settings();
    if ($do === 'job') {
        $kind = post_str('kind', 10);
        // 7.12.4: the known gaps accepted up to the newest one the admin saw (af_gaps_ack_form)
        $payload = null;
        if ($kind === 'gaps_ack') {
            $upto = post_str('upto', 19);
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $upto)) {
                flash('bad', t('adm_bad_action'));
                redirect($back);
            }
            $payload = json_encode(['upto' => $upto], JSON_THROW_ON_ERROR);
        }
        if (af_job_add($kind, $payload)) {
            af_audit(in_array($kind, ['rebuild', 'gaps_ack', 'gaps_unack'], true) ? $kind : 'verify', null);
            flash('ok', t('af_job_added'));
        } else {
            flash('warn', t('af_job_waiting'));
        }
        redirect($back);
    }
    if ($do === 'map') {
        $map = [];
        foreach (array_keys(cfg('servers', [])) as $zs) {
            $v = $_POST['map'][$zs] ?? '0';
            if (is_string($v) && preg_match('/^\d{1,4}$/D', $v)) $map[] = [(int) $zs, (int) $v];
        }
        $site['map'] = $map;
        $detail = af_map_note(af_map_clean($map));
    } elseif ($do === 'switches') {
        $was = $site;
        $site['pub_visitors'] = post_str('pub_visitors', 1) === '1';
        $site['pub_unknown_ok'] = post_str('pub_unknown_ok', 1) === '1';
        $site['visitors_rows'] = (int) post_str('visitors_rows', 4);
        $site['visitors_span'] = post_str('visitors_span', 2);
        // a confirmation when a switch goes on, not at every save while it is on
        if ($site['pub_visitors'] && empty($was['pub_visitors']) && post_str('confirm', 1) !== '1') {
            flash('bad', t('af_confirm_needed'));
            redirect($back);
        }
        if ($site['pub_unknown_ok'] && empty($was['pub_unknown_ok']) && post_str('confirm_unknown', 1) !== '1') {
            flash('bad', t('af_confirm_needed'));
            redirect($back);
        }
        $site['own_view'] = post_str('own_view', 1) === '1';
        if ($site['own_view'] && empty($was['own_view']) && post_str('confirm_own', 1) !== '1') {
            flash('bad', t('af_confirm_needed'));
            redirect($back);
        }
        $detail = 'pub_visitors=' . ($site['pub_visitors'] ? 1 : 0) . ' pub_unknown_ok=' . ($site['pub_unknown_ok'] ? 1 : 0) . ' rows=' . $site['visitors_rows']
            . ' own_view=' . ($site['own_view'] ? 1 : 0);
    } elseif ($do === 'privacy') {
        $site['mask_default'] = post_str('mask_default', 1) === '1';
        foreach (['reveal_minutes', 'audit_days', 'privacy_address_days', 'privacy_visit_days'] as $k) $site[$k] = (int) post_str($k, 5);
        $site['privacy_contact'] = post_str('privacy_contact', 200);
        $detail = 'mask=' . ($site['mask_default'] ? 1 : 0) . ' reveal=' . $site['reveal_minutes'] . ' audit=' . $site['audit_days'];
    } else {
        $detail = 'resend';
    }
    $result = af_site_save($site);
    af_audit($do === 'map' ? 'map' : 'site', null, '', '', $detail);
    flash($result === 'sent' ? 'ok' : 'warn', t('af_site_' . $result));
    redirect($back);
}

function af_page_system(): void
{
    $tab = af_tab('afsystem');
    af_shell('afsystem', t('af_menu_afsystem'), AF_ICON['afsystem'], af_back_key('afsystem', $tab));
    af_tabs('afsystem', $tab);
    $st = af_state();
    if ($tab === 'link') af_system_link($st);
    elseif ($tab === 'index') af_system_index($st);
    elseif ($tab === 'players') af_system_players($st);
    elseif ($tab === 'privacy') af_system_privacy();
    else af_system_log();
    page_foot();
}

function af_system_link(array $st): void
{
    echo af_lead('af_link_lead');
    af_warnings($st, true);
    $cfg = af_cfg();
    $db = (array) ($cfg['db'] ?? []);
    echo '<div class="admin-pair"><section class="card"><h2>' . site_icon('database') . h(t('af_link_db')) . '</h2><dl class="af-dl">'
        . '<dt>' . h(t('af_link_name')) . '</dt><dd><code>' . h((string) ($db['name'] ?? '')) . '</code></dd>'
        . '<dt>' . h(t('af_link_user')) . '</dt><dd><code>' . h((string) ($db['user'] ?? '')) . '</code></dd>'
        . '<dt>' . h(t('af_link_format')) . '</dt><dd>' . h((string) ($st['x']['src_format']['value'] ?? '—')) . '</dd>'
        . '<dt>' . h(t('af_link_clock')) . '</dt><dd>' . h($st['db_now'] !== '' ? $st['db_now'] : '—') . ' · ' . h(t('af_link_offset', (int) ($st['a']['clock_offset']['value'] ?? 0))) . '</dd></dl>';
    $rights = af_table_rights();
    if ($rights !== null) {
        echo '<h3>' . h(t('af_link_rights')) . '</h3><div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_table')) . '</th><th>' . h(t('af_col_read'))
            . '</th><th>' . h(t('af_col_write')) . '</th></tr></thead><tbody>';
        foreach ($rights as $table => $r) {
            echo '<tr><td class="cell-main"><code>' . h($table) . '</code></td><td>' . ($r['read'] ? '✓' : '—') . '</td><td>' . ($r['write'] ? '✓' : '—') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
    // the servers and the mapping (PLAN.md 4.3)
    echo '<section class="card"><h2>' . site_icon('server') . h(t('af_link_map')) . '</h2>' . af_lead('af_link_map_lead');
    $map = $st['map'];
    $options = ['0' => t('af_map_none')];
    foreach ($st['servers'] as $s) $options[(string) $s['id']] = ($s['name'] !== '' ? $s['name'] : '#' . $s['id']) . ' (' . $s['id'] . ')';
    echo '<form class="form site-settings" method="post" action="' . h(af_url('afsystem')) . '">' . csrf_field() . '<input type="hidden" name="tab" value="link">';
    foreach (cfg('servers', []) as $zs => $name) {
        echo af_select('map[' . (int) $zs . ']', (string) $name, $options, (string) ($map[(int) $zs] ?? 0));
    }
    echo admin_reauth_guard(true, 'map') . '<button class="primary" name="do" value="map">' . site_icon('save') . h(t('af_save')) . '</button></form></section></div>';
}

function af_system_index(array $st): void
{
    echo af_lead('af_index_lead');
    $x = $st['x'];
    $v = static fn(string $k): int => (int) ($x[$k]['value'] ?? 0);
    echo stat_tiles([t('af_idx_seq') => fmt_num($v('seq')), t('af_tile_accounts') => fmt_num($v('accounts')), t('af_idx_bad') => fmt_num($v('bad')), t('af_idx_failed') => fmt_num($v('failed')),
        t('af_idx_technical') => fmt_num($v('technical')), t('af_idx_links_ms') => fmt_num($v('links_ms')) . ' ms']);
    echo '<div class="admin-pair"><section class="card"><h2>' . site_icon('database') . h(t('af_idx_state')) . '</h2><dl class="af-dl">'
        . '<dt>' . h(t('af_idx_beat')) . '</dt><dd>' . ($st['beat_age'] === null ? '—' : h(soc_ago(time() - (int) $st['beat_age']))) . '</dd>'
        . '<dt>' . h(t('af_idx_links_at')) . '</dt><dd>' . ($v('links_at') ? h(soc_ago($v('links_at'))) : '—') . '</dd>'
        . '<dt>' . h(t('af_idx_full_at')) . '</dt><dd>' . ($v('full_at') ? h(soc_ago($v('full_at'))) : '—') . '</dd></dl>';
    foreach ([2 => 'af_idx_bad', 3 => 'af_idx_failed', 4 => 'af_idx_technical'] as $state => $label) {
        $rows = af_accounts_in_state($state);
        if (!$rows) continue;
        echo '<h3>' . h(t($label)) . '</h3><ul class="af-values">';
        foreach ($rows as $r) echo '<li><a href="' . h(af_url('afaccount', ['n' => af_no((int) $r['id'])])) . '">#' . af_no((int) $r['id']) . '</a> <span class="dim small">' . af_note_text((string) ($r['note'] ?? '')) . '</span></li>';
        echo '</ul>';
        if ($state === 4) echo '<p class="dim small">' . h(t('af_idx_technical_note')) . '</p>';
    }
    echo '<form class="form" method="post" action="' . h(af_url('afsystem')) . '">' . csrf_field() . '<input type="hidden" name="tab" value="index"><input type="hidden" name="do" value="job">'
        . '<p class="dim small">' . h(t('af_idx_jobs_note')) . '</p>' . admin_reauth_guard()
        . '<div class="af-actions"><button name="kind" value="verify">' . site_icon('check') . h(t('af_idx_verify')) . '</button>'
        . '<button class="ghost" name="kind" value="rebuild">' . site_icon('reset') . h(t('af_idx_rebuild')) . '</button></div></form>';
    $jobs = af_jobs_recent();
    if ($jobs) {
        echo '<h3>' . h(t('af_idx_jobs')) . '</h3><div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>#</th><th>' . h(t('af_col_kind')) . '</th><th>' . h(t('af_col_who'))
            . '</th><th>' . h(t('af_col_when')) . '</th><th>' . h(t('af_col_result')) . '</th></tr></thead><tbody>';
        foreach ($jobs as $j) {
            $jk = (string) $j['kind'];
            echo '<tr><td>' . (int) $j['id'] . '</td><td class="cell-main">' . h(in_array($jk, ['site', 'rebuild', 'verify', 'links', 'gaps_ack', 'gaps_unack'], true) ? t('af_job_kind_' . $jk) : $jk) . '</td><td>'
                . h((string) $j['admin']) . '</td><td>' . h(substr((string) $j['created_at'], 0, 16))
                . '</td><td>' . ($j['done_at'] === null ? '<span class="badge info">' . h(t('af_job_open')) . '</span>' : af_job_text((string) $j['result'])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
    // the archive of visits (PLAN.md 3.9, 7.12)
    $arch = af_archive_status();
    echo '<section class="card" id="af-archive"><h2>' . site_icon('box') . h(t('af_archive')) . '</h2>' . af_lead('af_archive_lead');
    if (!$arch['ok']) echo af_empty('af_archive_missing');
    else {
        $a = $arch['state'];
        $av = static fn(string $k): int => (int) ($a[$k]['value'] ?? 0);
        echo '<dl class="af-dl"><dt>' . h(t('af_archive_state')) . '</dt><dd>' . h(!$arch['on'] ? t('af_archive_off') : ($arch['pauses'] ? t('af_archive_paused') : t('af_archive_running'))) . '</dd>'
            . '<dt>' . h(t('af_archive_since_l')) . '</dt><dd>' . h((string) ($a['since']['note'] ?? '—')) . ' · ' . h(t('af_archive_full_l', (string) ($a['full_from']['note'] ?? '—'))) . '</dd>'
            . '<dt>' . h(t('af_col_visits')) . '</dt><dd>' . fmt_num($av('visits')) . ' (' . h(t('af_archive_live', fmt_num($av('live')))) . ')</dd>'
            . '<dt>' . h(t('af_archive_days_rows')) . '</dt><dd>' . fmt_num($av('days')) . '</dd>'
            . '<dt>' . h(t('af_archive_oldest')) . '</dt><dd>' . h((string) ($a['oldest']['note'] ?? '—')) . '</dd>'
            . '<dt>' . h(t('af_archive_periods')) . '</dt><dd>' . h(t('af_ret_archive', $av('keep_visits'), $av('keep_days'))) . '</dd>'
            . '<dt>' . h(t('af_archive_cleaned')) . '</dt><dd>' . ($av('cleaned_at') ? h(soc_ago($av('cleaned_at'))) : '—') . '</dd>'
            . '<dt>' . h(t('af_link_offset_l')) . '</dt><dd>' . h(t('af_link_offset', $av('clock_offset'))) . '</dd>'
            . '<dt>' . h(t('af_archive_counts')) . '</dt><dd>' . h(t('af_archive_counts_v', $av('cut_accounts'), $av('holes'), $av('held'), $av('stretched'), $av('bad_visits'), $av('future_visits'))) . '</dd></dl>';
        // 7.12.4: the known gaps an admin accepted (the warning is gone until a new one is found), and the way back
        $ack = $av('cut_accounts') > 0 ? af_gaps_ack_state($a) : null;
        if ($ack !== null) {
            echo '<div class="af-gaps-ok"><p class="small">' . site_icon('check') . h(t('af_gaps_ack_done', $ack['at'] > 0 ? gmdate('Y-m-d', $ack['at']) : '—',
                $ack['admin'] !== '' ? $ack['admin'] : '—', (string) ($a['full_from']['note'] ?? '—'))) . '</p>'
                . '<form class="af-gaps-form" method="post" action="' . h(af_url('afsystem')) . '" data-confirm="' . h(t('af_gaps_unack_confirm')) . '" data-title="'
                . h(t('af_gaps_unack_button')) . '" data-safe>' . csrf_field() . '<input type="hidden" name="tab" value="index"><input type="hidden" name="do" value="job">'
                . '<input type="hidden" name="kind" value="gaps_unack">' . admin_reauth_guard()
                . '<button type="submit" class="btn small">' . site_icon('undo') . h(t('af_gaps_unack_button')) . '</button></form></div>';
        }
        foreach ($arch['pauses'] as $p => $note) {
            // 7.11.0 (Q-A1): the hold after a shorter period says what the clean-up removes, in the page's language
            echo '<p class="note warn">' . h(t('af_archive_' . $p)) . ($p === 'pause_shorten' ? ' ' . h(af_shorten_text($note)) : ($note !== '' ? ' <span class="dim small">(' . h($note) . ')</span>' : ''))
                . '</p>';
        }
        if ($arch['gone']) echo '<p class="note warn">' . h(af_gone_text($arch['gone'])) . '</p>';
        // the command of the unit's comment and of INSTALL.md (audit AM1-05): sudo resets the environment, so the file is
        // named in it; the panel knows its own folder, not the worker's file
        if ($arch['pauses'] || $arch['gone']) echo '<p class="small">' . h(t('af_archive_accept_hint', 'sudo -u soldataf env ZS_AF_WORKER_CONFIG=/etc/zitrostats/af-worker.json php '
            . ZS_ROOT . '/tools/antifake-worker.php --archive-accept')) . '</p>';
        echo '<p class="dim small">' . h(t('af_archive_rebuild_note')) . '</p>';
    }
    echo '</section></div>';
}

// the removed accounts that wait in the archive (af_archive_gone), by their numbers in the game
function af_gone_text(array $gone): string
{
    $nos = implode(', ', array_map(static fn(int $id): string => '#' . af_no($id), array_slice($gone, 0, AF_GONE_MAX)));
    return t('af_archive_gone', count($gone) > AF_GONE_MAX ? t('af_archive_gone_more', $nos) : $nos);
}

function af_system_players(array $st): void
{
    echo af_lead('af_players_sys_lead');
    $site = af_site_settings();
    if (in_array(['site_pending'], $st['warnings'], true)) {
        echo '<form class="note warn" method="post" action="' . h(af_url('afsystem')) . '">' . csrf_field() . '<input type="hidden" name="tab" value="players"><p>' . h(t('af_warn_site_pending')) . '</p>'
            . admin_reauth_guard(true, 'resend') . '<button name="do" value="resend">' . site_icon('send') . h(t('af_resend')) . '</button></form>';
    }
    $scope = af_scope('PlayerLastVisitors');
    $game = $scope === -1 ? t('af_game_unknown') : t('af_game_scope_' . $scope);
    echo '<section class="card af-narrow"><h2>' . site_icon('community') . h(t('af_pub_title')) . '</h2><form class="form site-settings" method="post" action="' . h(af_url('afsystem')) . '">'
        . csrf_field() . '<input type="hidden" name="tab" value="players">'
        . '<label class="check"><input type="checkbox" name="pub_visitors" value="1"' . ($site['pub_visitors'] ? ' checked' : '') . '> ' . h(t('af_pub_visitors')) . '</label>'
        . '<p class="dim small">' . h(t('af_pub_game', $game)) . '</p>'
        . '<label class="check"><input type="checkbox" name="confirm" value="1"> ' . h(t('af_pub_confirm')) . '</label>'
        . '<label class="check"><input type="checkbox" name="pub_unknown_ok" value="1"' . ($site['pub_unknown_ok'] ? ' checked' : '') . '> ' . h(t('af_pub_unknown')) . '</label>'
        . '<label class="check"><input type="checkbox" name="confirm_unknown" value="1"> ' . h(t('af_pub_unknown_confirm')) . '</label>'
        . '<label>' . h(t('af_pub_rows')) . ' <input type="number" name="visitors_rows" min="10" max="500" value="' . (int) $site['visitors_rows'] . '"></label>'
        . af_select('visitors_span', t('af_pub_span'), ['1' => t('af_span_24h'), '7' => t('af_span_days', 7), '30' => t('af_span_days', 30), '0' => t('af_span_all')], (string) $site['visitors_span'])
        . '<p class="dim small">' . h(t('af_pub_note')) . '</p>'
        // 7.11.0 (WWW-32): "My AntiFake data", off by default
        . '<h3>' . h(t('af_own_title')) . '</h3><label class="check"><input type="checkbox" name="own_view" value="1"' . ($site['own_view'] ? ' checked' : '') . '> ' . h(t('af_own_switch')) . '</label>'
        . '<label class="check"><input type="checkbox" name="confirm_own" value="1"> ' . h(t('af_own_confirm')) . '</label><p class="dim small">' . h(t('af_own_switch_note')) . '</p>'
        . admin_reauth_guard(true, 'switches') . '<button class="primary" name="do" value="switches">' . site_icon('save') . h(t('af_save')) . '</button></form></section>';
}

function af_system_privacy(): void
{
    echo af_lead('af_privacy_sys_lead');
    $site = af_site_settings();
    $a = af_archive_status()['state'];
    echo '<section class="card af-narrow"><h2>' . site_icon('hidden') . h(t('af_privacy_panel')) . '</h2><form class="form site-settings" method="post" action="' . h(af_url('afsystem')) . '">'
        . csrf_field() . '<input type="hidden" name="tab" value="privacy">'
        . '<label class="check"><input type="checkbox" name="mask_default" value="1"' . ($site['mask_default'] ? ' checked' : '') . '> ' . h(t('af_mask_default')) . '</label>'
        . '<label>' . h(t('af_reveal_minutes')) . ' <input type="number" name="reveal_minutes" min="5" max="120" value="' . (int) $site['reveal_minutes'] . '"></label>'
        . '<label>' . h(t('af_audit_days')) . ' <input type="number" name="audit_days" min="90" max="730" value="' . (int) $site['audit_days'] . '"></label>'
        . '<h3>' . h(t('af_privacy_page')) . '</h3>'
        . '<label>' . h(t('af_privacy_contact')) . ' <input type="text" name="privacy_contact" maxlength="200" value="' . h((string) $site['privacy_contact']) . '"></label>'
        . '<label>' . h(t('af_privacy_address_days')) . ' <input type="number" name="privacy_address_days" min="0" max="3650" value="' . (int) $site['privacy_address_days'] . '"></label>'
        . '<label>' . h(t('af_privacy_visit_days')) . ' <input type="number" name="privacy_visit_days" min="0" max="3650" value="' . (int) $site['privacy_visit_days'] . '"></label>'
        . '<p class="dim small">' . h(t('af_privacy_archive_ro', (int) ($a['keep_visits']['value'] ?? 0), (int) ($a['keep_days']['value'] ?? 0))) . '</p>'
        . admin_reauth_guard(true, 'privacy') . '<button class="primary" name="do" value="privacy">' . site_icon('save') . h(t('af_save')) . '</button></form></section>';
}

// 7.12.1: the detail of a journal entry in words of the page's language where the panel wrote keys: the switches of the
// panel ("pub_visitors=1 pub_unknown_ok=0 rows=100 own_view=1"), its privacy ("mask=1 reveal=10 audit=90"), a resend,
// and the worker's "ask 12" of My AntiFake data. The stored text stays in the tooltip; any other detail is shown as it is.
function af_log_detail(string $action, string $detail): string
{
    $words = [];
    $onoff = static fn(string $v): string => t($v === '1' ? 'af_logd_on' : 'af_logd_off');
    if ($action === 'own_view' && preg_match('/^ask (\d{1,12})$/D', $detail, $m)) {
        $words[] = t('af_logd_ask', $m[1]);
    } elseif ($action === 'site' && $detail === 'resend') {
        $words[] = t('af_logd_resend');
    } elseif ($action === 'site' && preg_match('/^[a-z_]+=\d{1,6}(?: [a-z_]+=\d{1,6})*$/D', $detail)) {
        preg_match_all('/([a-z_]+)=(\d{1,6})/', $detail, $all, PREG_SET_ORDER);
        $names = ['pub_visitors' => ['af_logd_visitors', true], 'pub_unknown_ok' => ['af_logd_unknown', true], 'rows' => ['af_pub_rows', false],
            'own_view' => ['af_own_title', true], 'mask' => ['af_logd_mask', true], 'reveal' => ['af_reveal_minutes', false], 'audit' => ['af_audit_days', false]];
        foreach ($all as [, $key, $value]) {
            if (!isset($names[$key])) return h($detail);
            [$label, $switch] = $names[$key];
            $words[] = t($label) . ': ' . ($switch ? $onoff($value) : $value);
        }
    }
    return $words ? '<span title="' . h($detail) . '">' . h(implode(' · ', $words)) . '</span>' : h($detail);
}

function af_system_log(): void
{
    echo af_lead('af_log_lead');
    // the value looked for: its token (the full address, computer or Steam account never goes into an address)
    $token = get_str('v', 16);
    $saved = $token !== '' ? af_search_get($token) : null;
    $value = $saved !== null && $saved['in'] === 'log' ? (string) $saved['q'] : '';
    $f = ['who' => get_str('who', 64), 'action' => get_str('action', 24), 'days' => (string) get_int('days'), 'value' => $value];
    if ($token !== '' && $saved === null) echo '<p class="note warn">' . h(t('af_search_expired')) . '</p>';
    $res = af_audit_rows($f, get_int('page', 1));
    $actions = ['' => t('af_any')];
    foreach (['search', 'account_full', 'players_full', 'reveal_on', 'reveal_off', 'places_full', 'visits_full', 'keys_full', 'export', 'verdict', 'settings', 'shared', 'retire', 'map', 'site', 'rebuild', 'verify',
        'own_view', 'archive_remove', 'archive_pause', 'archive_accept', 'gaps_ack', 'gaps_unack'] as $k) $actions[$k] = t('af_act_' . $k);
    $who = ['' => t('af_any')];
    foreach ($res['actors'] as $n) $who[(string) $n] = (string) $n;
    echo '<form class="toolbar af-filters" method="post" action="' . h(af_url('afsystem')) . '">' . csrf_field() . '<input type="hidden" name="do" value="logsearch">'
        . af_select('who', t('af_col_who'), $who, $f['who']) . af_select('action', t('af_col_action'), $actions, $f['action'])
        . af_select('days', t('af_f_period'), ['0' => t('af_span_all'), '1' => t('af_span_24h'), '7' => t('af_span_days', 7), '30' => t('af_span_days', 30)], $f['days'])
        . '<label class="af-field">' . h(t('af_log_value')) . ' <input type="search" name="value" maxlength="64" value="' . h($f['value']) . '" autocomplete="off"></label>'
        . '<button type="submit">' . site_icon('filters') . h(t('af_filter')) . '</button></form>';
    echo '<section class="card"><h2>' . site_icon('af_system') . h(t('af_log_found', fmt_num($res['total']))) . '</h2>';
    if (!$res['rows']) echo af_empty('af_log_empty');
    else {
        echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_when')) . '</th><th>' . h(t('af_col_who')) . '</th><th>' . h(t('af_col_action')) . '</th><th>'
            . h(t('af_col_target')) . '</th><th>' . h(t('af_col_detail')) . '</th></tr></thead><tbody>';
        foreach ($res['rows'] as $r) {
            $target = ($r['account_id'] !== null ? af_num((int) $r['account_id']) . ' ' : '') . ((string) $r['target_show'] !== '' ? '<code>' . h((string) $r['target_show']) . '</code>' : '');
            echo '<tr><td class="cell-main">' . h(date('Y-m-d H:i', (int) $r['at_time'])) . '</td><td>' . h((string) $r['actor_name']) . ((string) $r['actor_type'] !== 'admin' ? ' <span class="dim small">('
                . h((string) $r['actor_type']) . ')</span>' : '') . '</td><td>' . h(t('af_act_' . (string) $r['action'])) . '</td><td>' . ($target !== '' ? $target : '<span class="dim">—</span>') . '</td><td>'
                . af_log_detail((string) $r['action'], (string) $r['detail']) . '</td></tr>';
        }
        $keep = array_filter(['who' => $f['who'], 'action' => $f['action'], 'days' => $f['days'], 'v' => $saved !== null ? $token : ''], static fn(string $v): bool => $v !== '' && $v !== '0');
        echo '</tbody></table></div>' . pager($res['page'], $res['pages'], ['p' => 'admin', 'a' => 'afsystem', 'tab' => 'log'] + $keep);
    }
    echo '<p class="dim small">' . h(t('af_log_note', (int) af_site_set('audit_days'))) . '</p></section>';
}
