<?php
// AntiFake Extended in the admin panel: Multi-accounts - the pairs (worth a look, all, judged), the shared computers, addresses
// and places, the statistics; the groups are in pages/antifake_settings.php. Loaded by pages/antifake.php, which has the
// frame and the shared pieces.
declare(strict_types=1);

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
    $res = af_pairs($tab, $f, $order, get_int('page', 1));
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
                . af_score((int) $r['score']) . '</td><td>' . af_why((int) $r['bits'], (int) $r['name_sim'], (int) $r['shared_computers'], (int) $r['shared_addresses'])
                . '<br>' . af_pair_link((int) $r['a'], (int) $r['b']) . '</td>'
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

// ---------------- one pair: the same person? ----------------

// the names of two accounts for the sentences about them: with their numbers when both have the same one
function af_pair_labels(array $accounts): array
{
    $names = array_map(static fn(array $acc): string => (string) $acc['name'], $accounts);
    $same = af_name_plain($names[0]) === af_name_plain($names[1]);
    foreach ($accounts as $i => $acc) {
        if ($same || $names[$i] === '') $names[$i] = trim($names[$i] . ' #' . af_no((int) $acc['id']));
    }
    return $names;
}

// The facts about two accounts in plain sentences: 'for' one person, 'against' it, and 'unknown', what the data do not say.
// Counts and dates, never a verdict. $p: what af_pair() read; $year: the first day of a whole window of days
function af_pair_facts(array $p, string $year): array
{
    [$x, $y] = $p['accounts'];
    $names = af_pair_labels($p['accounts']);
    $each = static fn(string $key, $a, $b, ...$more): string => t($key, $names[0], $a, $names[1], $b, ...$more);
    $times = static fn(int $n): string => count_label($n, 'time', 'times', 'raz', 'razy', 'razy');
    $l = $p['link'];
    $live = $l['live'];
    $out = ['for' => [], 'against' => [], 'unknown' => []];
    $shared = [];
    foreach ($p['shared'] as $r) $shared[(int) $r['kind']][] = $r;
    foreach ([AF_KIND_STEAM => 'steam', AF_KIND_COMPUTER => 'computer', AF_KIND_ADDRESS => 'address'] as $kind => $word) {
        $rows = $shared[$kind] ?? [];
        if ($rows) {
            $have = min(array_map('intval', array_column($rows, 'accounts')));
            $out['for'][] = $each('af_pair_' . $word . (count($rows) > 1 ? '_many' : ''), fmt_num(array_sum(array_column($rows, 'logins_a'))), fmt_num(array_sum(array_column($rows, 'logins_b'))),
                count($rows)) . ($have > 2 ? ' ' . t('af_pair_common', $have) : '');
        } elseif ($kind === AF_KIND_STEAM && (string) $x['steam'] !== '' && (string) $y['steam'] !== '') {
            $out['against'][] = t('af_pair_no_steam');
        } elseif ($kind === AF_KIND_COMPUTER && (int) $x['computers'] > 0 && (int) $y['computers'] > 0) {
            $out['against'][] = $each('af_pair_no_computer', (int) $x['computers'], (int) $y['computers']);
        } elseif ($kind === AF_KIND_ADDRESS && (int) $l['bits'] & AF_LINK_NETWORK) {
            $out['for'][] = t('af_pair_network');
        } elseif ($kind === AF_KIND_ADDRESS && (int) $x['addresses'] > 0 && (int) $y['addresses'] > 0) {
            $out['against'][] = $each('af_pair_no_address', (int) $x['addresses'], (int) $y['addresses']);
        }
    }
    if (isset($shared[AF_KIND_NAME])) $out['for'][] = t('af_pair_names', implode(', ', array_slice(array_column($shared[AF_KIND_NAME], 'value'), 0, 5)));
    elseif ((int) $l['name_sim'] >= 60) $out['for'][] = t('af_pair_alike', $names[0], $names[1], (int) $l['name_sim']);
    foreach ($p['places'] as $r) {
        $out['for'][] = t('af_pair_place', implode(' · ', array_filter([(string) $r['country_code'], (string) $r['region'], (string) $r['city'], (string) $r['isp']], 'strlen')), (int) $r['accounts']);
    }
    $countries = array_map(static fn(int $id): array => $p['countries'][$id] ?? [], [(int) $x['id'], (int) $y['id']]);
    if ($countries[0] && $countries[1] && !array_intersect($countries[0], $countries[1])) $out['against'][] = $each('af_pair_countries', implode(', ', $countries[0]), implode(', ', $countries[1]));
    // the visits: the switches of account, the time played together, the days
    if ((int) $live['handovers'] > 0) $out['for'][] = t('af_pair_handovers', $times((int) $live['handovers']));
    if ((int) $live['overlaps'] > 0) array_unshift($out['against'], t('af_pair_overlaps', $times((int) $live['overlaps'])));
    $from = substr((string) $live['days_from'], 0, 10);
    $days = [(int) $live['days_a'] + (int) $live['days_both'], (int) $live['days_b'] + (int) $live['days_both']];
    $labels = af_days_labels((int) $live['days_both'], (int) $live['days_a'], (int) $live['days_b'], (int) $live['day_turns'], $p['window']);
    if ($labels) $out['for'][] = $each('af_pair_never', $days[0], $days[1]) . (isset($labels[1]) ? ' ' . t('af_pair_' . $labels[1]) : '');
    // what is not known
    foreach ([$x, $y] as $i => $acc) {
        if ((int) $acc['state'] !== 0) $out['unknown'][] = $names[$i] . ': ' . t('af_acc_note_' . (int) $acc['state']);
        elseif ((int) ($acc['arch']['hold'] ?? 0) === 1) $out['unknown'][] = $names[$i] . ': ' . t('af_acc_held');
    }
    if (!$p['archive']) $out['unknown'][] = t('af_archive_off_note');
    if (min($days) < AF_PATTERN_LABEL_EACH) $out['unknown'][] = $each('af_pair_few', $days[0], $days[1]);
    if ($from > $year) $out['unknown'][] = t('af_pair_since', $from);
    foreach ($p['gaps'] as $range => $who) {
        [$gapFrom, $gapTo] = explode(' ', (string) $range);
        if ($gapTo >= $from) $out['unknown'][] = t('af_pair_gap', $gapFrom, $gapTo, implode(', ', array_map(static fn(int $i): string => $names[$i], $who)));
    }
    $none = array_values(array_filter($names, static fn(int $i): bool => (string) [$x, $y][$i]['steam'] === '', ARRAY_FILTER_USE_KEY));
    if ($none) $out['unknown'][] = t('af_pair_steamless', implode(', ', $none));
    return $out;
}

// The page of a pair (n and m, the numbers of the game): the two accounts side by side, what speaks for one person and what
// against it, the days of both, what the data do not say, the decision
function af_page_pair(): void
{
    [$n, $m] = [get_int('n', -1), get_int('m', -1)];
    $p = $n >= 0 && $m >= 0 ? af_pair(af_id($n), af_id($m)) : null;
    $crumbs = '<p class="crumbs"><a href="' . h(af_url('afmulti')) . '">' . site_icon('prev') . h(t('af_menu_afmulti')) . '</a></p>';
    if ($p === null) {
        af_shell('afmulti', t('af_menu_afpair'), AF_ICON['afpair']);
        echo $crumbs . '<p class="note warn">' . h(t('af_pair_missing')) . '</p>';
        page_foot();
        return;
    }
    [$x, $y] = $p['accounts'];
    $names = af_pair_labels($p['accounts']);
    $back = af_back_key('afpair', (string) $n, $m);
    af_shell('afmulti', t('af_pair_title', $names[0], $names[1]), AF_ICON['afpair'], $back);
    echo $crumbs . af_lead('af_pair_lead');
    $full = af_reveal_active();
    // both accounts are looked at whole (the page Privacy promises the journal)
    if ($full) foreach ([$x, $y] as $acc) af_audit('account_full', (int) $acc['id']);
    $l = $p['link'];
    // the two side by side
    $row = static fn(string $label, callable $cell): string => '<tr><th scope="row">' . h($label) . '</th><td>' . $cell($x) . '</td><td>' . $cell($y) . '</td></tr>';
    $dash = '<span class="dim">—</span>';
    echo '<section class="card"><div class="scroll"><table class="list af-table af-two"><thead><tr><td></td><th>' . af_acc((int) $x['id'], (string) $x['name']) . '</th><th>'
        . af_acc((int) $y['id'], (string) $y['name']) . '</th></tr></thead><tbody>'
        . $row(t('af_pair_names_used'), static fn(array $acc): string => h(implode(', ', array_slice($p['names'][(int) $acc['id']] ?? [], 0, 5)))
            . (count($p['names'][(int) $acc['id']] ?? []) > 5 ? ' <span class="dim small">' . h(t('af_more_names', count($p['names'][(int) $acc['id']]) - 5)) . '</span>' : ''))
        . $row(t('af_tile_registered'), static fn(array $acc): string => h(substr((string) $acc['registered'], 0, 10)) ?: $dash)
        . $row(t('af_tile_last'), static fn(array $acc): string => af_when($acc['last_played']))
        . $row(t('af_tile_time'), static fn(array $acc): string => h(fmt_hours((int) $acc['time_played'])))
        . $row(t('af_col_logins'), static fn(array $acc): string => fmt_num((int) $acc['logins']))
        . $row(t('af_col_country'), static fn(array $acc): string => implode(', ', array_map('country_abbr', $p['countries'][(int) $acc['id']] ?? [])) ?: $dash)
        . '</tbody></table></div></section>';
    $facts = af_pair_facts($p, af_pattern_from(af_today()));
    $list = static function (array $lines, string $icon, string $none): string {
        if (!$lines) return af_empty($none);
        return '<ul class="af-facts">' . implode('', array_map(static fn(string $s): string => '<li>' . site_icon($icon) . '<span>' . h($s) . '</span></li>', $lines)) . '</ul>';
    };
    echo '<div class="admin-pair"><section class="card"><h2>' . site_icon('account') . h(t('af_pair_for')) . '</h2>' . $list($facts['for'], 'check', 'af_pair_none');
    if (array_filter($p['shared'], static fn(array $r): bool => (int) $r['kind'] !== AF_KIND_NAME)) {
        echo '<details class="af-more"><summary>' . h(t('af_shared_values')) . '</summary>' . af_shared_values((int) $x['id'], (int) $y['id'], $full) . '</details>';
    }
    echo '</section><section class="card"><h2>' . site_icon('teams') . h(t('af_pair_against')) . '</h2>' . $list($facts['against'], 'check', 'af_pair_none') . '</section></div>'
        . '<div class="admin-pair"><section class="card"><h2>' . site_icon('calendar') . h(t('af_pair_days')) . '</h2>' . af_lead('af_pair_days_lead') . af_strip($l['strip'], $names[0], $names[1])
        . '<p>' . h(t('af_pair_days_sum', (int) $l['live']['days_both'], $names[0], (int) $l['live']['days_a'], $names[1], (int) $l['live']['days_b'],
            substr((string) $l['live']['days_from'], 0, 10))) . '</p></section>'
        . '<section class="card"><h2>' . site_icon('question') . h(t('af_pair_unknown')) . '</h2>' . $list($facts['unknown'], 'question', 'af_pair_whole') . '</section></div>'
        . '<section class="card"><h2>' . site_icon('review') . h(t('af_col_verdict')) . '</h2><p>' . h(t('af_col_score')) . ' ' . af_score((int) $l['score']) . '</p>'
        . af_verdict_cell((int) $l['verdict'], $l['decided_by'], (int) $x['id'], (int) $y['id'], $back, $l['decided'] !== null ? (string) $l['decided'] : null)
        . '<p class="dim small">' . h(t('af_score_note')) . '</p></section>';
    page_foot();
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
