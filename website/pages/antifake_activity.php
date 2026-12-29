<?php
// AntiFake Extended in the admin panel: Activity - the visits, the visitors, the days, the places. Loaded by pages/antifake.php,
// which has the frame and the shared pieces.
declare(strict_types=1);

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
    echo '<form class="toolbar af-filters" method="get" action="' . h(base_path() . 'index.php') . '">' . af_get_fields('afactivity', ['tab' => $tab])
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
    elseif ($from !== '') $q += ['from' => $from . ' 00:00:00', 'to' => af_day_add($from, 7) . ' 00:00:00'];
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
    // one server's chart while every mapped server marks its visits (AntiFake 2.2.0), 92 days at most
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
    // the first three count every server, also beside the chart of one: they say so
    $all = $srv > 0 ? t('af_days_all_servers') : '';
    echo stat_tiles([t('af_tile_today') => ['value' => fmt_num($tiles['today']), 'detail' => $all !== '' ? $all : t('af_tile_yesterday', (int) $tiles['yesterday']), 'title' => t('af_tile_today_tip')],
        t('af_tile_7') => ['value' => fmt_num($tiles['d7']), 'detail' => $all !== '' ? $all : t('af_tile_prev7', (int) $tiles['prev7']), 'title' => t('af_tile_7_tip')],
        t('af_tile_30') => ['value' => fmt_num($tiles['d30']), 'detail' => $all, 'title' => t('af_tile_30_tip')],
        t('af_tile_avg') => $avg === null ? '—' : fmt_num($avg, 1),
        t('af_tile_new_period') => fmt_num($sumNew),
        t('af_tile_best') => ['value' => fmt_num($best['accounts']), 'detail' => $best['day'] !== '' ? af_day_text($best['day']) : '']]);
    echo '<section class="card"><h2>' . site_icon('chart') . h(t($series['kind'] === 2 ? 'af_chart_weeks' : 'af_chart_days')) . ($srv > 0 ? ' · ' . h($servers[$srv]) : '') . '</h2>'
        . af_lead('af_chart_lead') . af_days_chart($series)
        . ($srv > 0 ? '<p class="dim small">' . h(t('af_days_srv_since', $series['since'] !== '' ? $series['since'] : '—')) . '</p>' : '') . '</section>';
    $order = table_order(AF_PERIOD_ORDER);
    $per = af_days_periods($kind, $order, get_int('page', 1));
    $one = $srv > 0 ? ['srv' => $srv] : [];
    $params = ['p' => 'admin', 'a' => 'afactivity', 'tab' => 'days', 'span' => $span, 'table' => $kind] + $one;
    echo '<section class="card" id="af-periods"><h2>' . site_icon('calendar') . h(t('af_periods')) . ($all !== '' ? ' · ' . h($all) : '') . '</h2><div class="filters">';
    foreach ([3 => 'af_period_months', 2 => 'af_period_weeks', 1 => 'af_period_days'] as $k => $label) {
        echo '<a class="chip' . ($k === $kind ? ' on' : '') . '" href="' . h(af_url('afactivity', ['tab' => 'days', 'span' => $span, 'table' => $k] + $one) . '#af-periods') . '">' . h(t($label)) . '</a>';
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
    echo af_returns_card($meta) . af_visit_length_card($meta);
}

// the returns of the new accounts by the week of their first day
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

// more visits or longer visits - the weeks with the quartiles of a visit and the change of the time split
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
        . af_select('span', t('af_f_period'), af_span_options(), (string) $span) . '<button type="submit">' . site_icon('filters') . h(t('af_filter')) . '</button>'
        . ($country !== '' ? '<a class="clear" href="' . h(af_url('afactivity', ['tab' => 'places', 'span' => $span])) . '">' . h(t('af_clear_filters')) . '</a>' : '') . '</form>';
    if ($country !== '') echo '<p class="filters"><span class="chip on">' . h(t('af_col_country')) . ': ' . country_abbr($country) . '</span></p>';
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
        // the code in the title with its name in a tooltip: the text with a mark where the code goes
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
    $more = count($at) > AF_PLACE_ACCOUNTS;
    $at = array_slice($at, 0, AF_PLACE_ACCOUNTS);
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
            if ($more) echo '<p class="note info">' . h(t('af_search_cut')) . '</p>';
        }
    }
    echo '</section>';
}
