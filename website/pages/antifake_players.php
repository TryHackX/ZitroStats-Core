<?php
// AntiFake Extended in the admin panel: Players and the page of an account with its cards (the links, the hints, the calendar,
// the entries, the visits). Loaded by pages/antifake.php, which has the frame and the shared pieces.
declare(strict_types=1);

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
        // the full view shows the whole Steam accounts and computers of the list: the journal says so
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

// ---------------- an account ----------------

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
    echo '<div class="af-id">' . ($badges ? '<div class="af-badges">' . implode(' ', $badges) . '</div>' : '');
    af_profiles_chips($id);
    echo '</div>';
    $tiles = [t('af_tile_registered') => substr((string) $acc['registered'], 0, 10) ?: '—',
        t('af_tile_last') => ['value' => af_when_text($acc['last_played']) ?: '—', 'title' => substr((string) $acc['last_played'], 0, 16)],
        t('af_tile_time') => ['value' => fmt_hours((int) $acc['time_played']), 'detail' => t('af_tile_watching', fmt_hours((int) $acc['time_spectator']))],
        t('af_col_logins') => fmt_num((int) $acc['logins'])];
    if ($state !== 0) {
        echo stat_tiles($tiles);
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
        $tiles += [t('af_tile_days') => ['value' => t('af_tile_days_of', $ds['d30']), 'detail' => t('af_tile_days_more', $ds['d7'], $ds['d365'])
                . ($ds['short'] && $ds['since'] !== '' ? ' · ' . t('af_data_since', $ds['since']) : '')],
            t('af_col_visits') => ['value' => fmt_num($ds['visits']), 'detail' => t('af_tile_visit_avg', fmt_hours($ds['avg']))],
            t('af_tile_run') => count_label((int) $ds['run'], 'day', 'days', 'dzień', 'dni', 'dni')];
    }
    echo stat_tiles($tiles);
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
        echo af_empty('af_none_links') . af_compare_form($id) . '</section>';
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
            . '<td>' . af_score((int) $l['score']) . '</td><td>' . af_why((int) $l['bits'], (int) $l['name_sim'], (int) $l['shared_computers'], (int) $l['shared_addresses'])
            . '<br>' . af_pair_link($id, (int) $other) . '</td><td class="r">' . ($p ? (int) $p['handovers'] : '…') . '</td><td class="r">' . ($p ? (int) $p['overlaps'] : '…') . '</td>'
            . '<td>' . ($p ? af_days_cell($p, $name, (string) $l['name']) : '…') . '</td><td>' . af_verdict_cell((int) $l['verdict'], $l['decided_by'], $id, (int) $other,
            af_back_key('afaccount', '', af_no($id)), isset($l['decided']) ? (string) $l['decided'] : null) . '</td></tr>';
    }
    echo '</tbody></table></div><p class="dim small">' . h(t('af_days_note')) . '</p>' . af_compare_form($id) . '</section>';
}

// any other account beside this one, by its number: the page of the pair
function af_compare_form(int $id): string
{
    return '<form class="toolbar af-filters" method="get" action="' . h(base_path() . 'index.php') . '">' . af_get_fields('afpair', ['n' => (string) af_no($id)])
        . '<label class="af-field">' . h(t('af_pair_compare')) . ' <input type="number" name="m" min="0" max="999999999" required></label><button type="submit">'
        . site_icon('af_multi') . h(t('compare')) . '</button></form>';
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
        echo '<tr><td class="cell-main">' . af_acc((int) $r['id'], (string) $r['name']) . '</td><td>' . h(implode(' · ', $why)) . '<br>' . af_pair_link($id, (int) $r['id']) . '</td><td class="r">'
            . ($p ? (int) $p['handovers'] : '—') . '</td><td class="r">' . ($p ? (int) $p['overlaps'] : '—') . '</td><td>' . ($p ? af_days_cell($p, $name, (string) $r['name']) : '—') . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}

// the calendar of 12 months: a shade by the time of each day, the days without data crossed out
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
    // the country of the Steam profile with its name in a tooltip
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
