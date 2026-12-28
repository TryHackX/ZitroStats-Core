<?php
// The climbers (?p=climbers) and the last runs (?p=recent).
declare(strict_types=1);

function page_climbers(): void
{
    $sid = server_id();
    page_head(t('nav_climbers'), 'climbers');
    if (!climb_ready()) {
        echo no_climb_note();
        page_foot();
        return;
    }
    $mode = mode_of(get_str('mode', 8));
    $find = get_str('q', 40);
    echo '<h1>' . h(t('nav_climbers')) . '</h1>' . climb_points_switch() . climb_points_rules_card() . '<section class="card">'
        . mode_tabs(modes_used($sid, $mode), $mode, ['p' => 'climbers', 'q' => $find]) . list_search('climbers', $find, t('find_player'), ['mode' => $mode]);
    $base = 'FROM zs_climb_times WHERE server_id = ? AND climb_mode = ? AND best_ticks > 0';
    // RankedMaps = marked: a map without points counts for no maps, records or places of the list either (as in the game)
    $base .= climb_counted_sql();
    $args = [$sid, $mode];
    // the sum rounded to 6 places in every order of this list, as in the game and on the account page
    $agg = 'SELECT account_id, ROUND(SUM(points), 6) pts, SUM(rank_pos = 1) recs, SUM(rank_pos BETWEEN 1 AND 3) podium, COUNT(*) maps, '
        . 'MAX(best_date) last ';
    $place = [];
    if ($find !== '') {
        // the places stay those of the whole list: numbered in SQL before the names are matched
        [$match, $matchArgs] = account_match_sql('ranked.account_id', $find);
        $ranked = '(' . $agg . ', ROW_NUMBER() OVER (ORDER BY ROUND(SUM(points), 6) DESC, SUM(rank_pos = 1) DESC, account_id) place '
            . "$base GROUP BY account_id) ranked WHERE $match";
        $total = (int) val("SELECT COUNT(*) FROM $ranked", array_merge($args, $matchArgs));
        [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
        $list = rows("SELECT * FROM $ranked ORDER BY place LIMIT ?, ?", array_merge($args, $matchArgs, [$off, $per]));
        foreach ($list as $r) {
            $place[(int) $r['account_id']] = (int) $r['place'];
        }
    } else {
        $total = (int) val("SELECT COUNT(DISTINCT account_id) $base", $args);
        [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
        $list = rows($agg . "$base GROUP BY account_id ORDER BY pts DESC, recs DESC, account_id LIMIT ?, ?", array_merge($args, [$off, $per]));
    }
    if (!$list) {
        echo '<p class="dim">' . h(t($find !== '' ? 'search_none' : 'none_yet')) . '</p></section>';
        page_foot();
        return;
    }
    $names = names_for(array_column($list, 'account_id'));
    $own = my_profile_ids($sid);
    $counts = player_run_counts($sid,array_column($list,'account_id'),$mode);
    $caps = recent_player_caps($sid,array_keys($counts),$mode);
    echo '<div class="scroll"><table class="list stack-sm"><thead><tr><th>#</th><th>' . h(t('player')) . '</th><th class="r">' . h(t('points'))
        . '</th><th class="r">' . h(t('maps')) . '</th><th class="r">' . h(t('records')) . '</th><th class="r">' . h(t('top3'))
        . '</th><th class="r">' . h(t('saved_runs')) . '</th><th class="r">' . h(t('last_best')) . '</th><th>' . h(t('recent_caps')) . '</th></tr></thead><tbody>';
    foreach ($list as $i => $r) {
        $id = (int) $r['account_id'];
        $pos = $place[$id] ?? $off + $i + 1;
        $me = in_array($id, $own, true);
        echo '<tr' . ($me ? ' class="mine"' : '') . '><td class="pos cell-rank p' . $pos . '">' . $pos . '</td><td class="cell-main">' . player_link($id, $names[$id] ?? null)
            . ($me ? mine_badge() : '') . '</td><td class="r mono">'
            . h(fmt_num($r['pts'], 1)) . '</td><td class="r">' . (int) $r['maps'] . '</td><td class="r">' . (int) $r['recs'] . '</td><td class="r">'
            . (int) $r['podium'] . '</td><td class="r">' . fmt_num($counts[$id]['saved'] ?? 0) . '</td><td class="r dim">' . h(fmt_date($r['last']))
            . '</td><td class="cell-wide">' . recent_caps_list($caps[$id] ?? []) . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['p' => 'climbers', 'mode' => $mode, 'q' => $find]) . '</section>';
    page_foot();
}

function run_time_ms(string $value): ?int
{
    if (!preg_match('/^(?:(?:(\d{1,3}):)?(\d{1,4}):)?(\d{1,6})(?:[.,](\d{1,3}))?$/D', $value, $m)) return null;
    if (($m[2] !== '' && (int)$m[3] >= 60) || ($m[1] !== '' && (int)$m[2] >= 60)) return null;
    return (((int)$m[1]*60+(int)$m[2])*60+(int)$m[3])*1000 + (int)str_pad($m[4] ?? '',3,'0');
}

function page_recent(): void
{
    $sid = server_id();
    page_head(t('nav_recent'), 'recent');
    if (!climb_ready()) {
        echo no_climb_note();
        page_foot();
        return;
    }
    $status = get_str('status', 12);
    if (!in_array($status, ['approved', 'pending', 'rejected', 'superseded'], true)) {
        $status = '';
    }
    $flags = ['record'=>CRF_WR,'flag_toofast'=>CRF_TOO_FAST,'flag_teleport'=>CRF_TELEPORT,'flag_noreplay'=>CRF_NO_REPLAY,
        'flag_paused'=>CRF_PAUSED,'flag_review'=>CRF_REVIEW,'flag_exploited'=>CRF_EXPLOITED,
        'flag_legit'=>CRF_CLASSIFIED,'flag_extended'=>CRF_EXTENDED];
    $flag = get_str('flag', 20);
    if (!isset($flags[$flag])) $flag = get_str('wr',1)==='1' ? 'record' : '';
    $mode = strtolower(get_str('mode', 8));
    if (!in_array($mode, MODES, true)) {
        $mode = '';
    }
    $find = get_str('q', 64);
    $network = all_servers_view();
    $player = $network ? 0 : max(0, get_int('player'));
    $map = get_str('map', 64);
    $where = stats_scope($network);
    $args = $network ? [] : [$sid];
    $order = table_order(RUN_COLUMNS);
    $from = get_str('from',24);
    $to = get_str('to',24);
    $min = run_time_ms($from);
    $max = run_time_ms($to);
    $invalid = ($from !== '' && $min === null) || ($to !== '' && $max === null) || ($min !== null && $max !== null && $min > $max);
    if ($min !== null) { $where .= ' AND ms >= ?'; $args[] = $min; }
    if ($max !== null) { $where .= ' AND ms <= ?'; $args[] = $max; }
    if ($status !== '') {
        $where .= ' AND status = ?';
        $args[] = $status;
    }
    if ($flag !== '') {
        $where .= ' AND (flag_bits & ?) <> 0';
        $args[] = $flags[$flag];
        if ($flag === 'flag_legit') $where .= ' AND (flag_bits & '.CRF_EXPLOITED.') = 0';
        if ($flags[$flag] & CRF_PENDING_WARNINGS) $where .= " AND status='pending'";
    }
    if ($mode !== '') {
        $where .= ' AND climb_mode = ?';
        $args[] = $mode;
    }
    if ($player > 0) {
        $where .= ' AND ' . run_member_filter($player, $args, $sid);
    }
    if ($map !== '') {
        $where .= ' AND map_name = ?';
        $args[] = $map;
    }
    if ($find !== '') {
        $search = [];
        if (!$player) {
            $search[] = 'player_name LIKE ?';
            $args[] = like($find);
            if (has_column('zs_climb_runs','squad')) {
                $search[] = "(climb_mode='coop' AND JSON_SEARCH(IF(JSON_VALID(squad),squad,'[]'),'one',?,NULL,'$[*].name') IS NOT NULL)";
                $args[] = like($find);
            }
        }
        if ($map === '') { $search[] = 'map_name LIKE ?'; $args[] = like($find); }
        if (preg_match('/^#(\d{1,9})$/D', $find, $mm) || (!$player && $map==='' && preg_match('/^(\d{1,9})$/D', $find, $mm))) {
            $search[] = 'run_id = ?'; $args[] = (int)$mm[1];
        }
        $where .= ' AND (' . ($search ? implode(' OR ', $search) : '0=1') . ')';
    }
    // the list of a player or of a map
    $title = t('nav_recent');
    $name = $player > 0 ? names_for([$player])[$player] ?? null : null;
    if ($player > 0) {
        $title = t('runs_of', $name ?? '#' . $player);
    } elseif ($map !== '') {
        $title = t('runs_on', $map);
    }
    echo '<h1>' . h($title) . '</h1>';
    $keep = ['player'=>$player ?: '', 'map'=>$map, 'mode'=>$mode, 'status'=>$status, 'flag'=>$flag,
        'from'=>$from,'to'=>$to,'order'=>order_param($order)];
    $params = ['p'=>'recent','q'=>$find] + $keep;
    if ($player > 0 || $map !== '') {
        echo '<p class="sub">' . ($player > 0 ? player_link($player, $name) : ($network ? h($map) : map_cell($map))) . ' &middot; <a href="'
            . h(url(['player'=>'','map'=>''] + $params)) . '">' . h(t('clear')) . '</a></p>';
    }
    $hint = $player ? 'find_map' : ($map === '' ? 'find_run' : 'find_player');
    echo '<div class="toolbar">' . list_search('recent', $find, $player && $map!=='' ? t('run').' #' : t($hint), $keep, '', 'run-search', ['from','to','flag']) . '<div class="filters">';
    foreach (['','approved','pending','rejected','superseded'] as $k) {
        echo '<a class="chip' . ($status === $k ? ' on' : '') . '" href="' . h(url(['status'=>$k] + $params)) . '">' . h(first_upper(t($k === '' ? 'all' : 'st_'.$k))) . '</a>';
    }
    $modes = modes_used($network ? null : $sid, $mode);
    if (count($modes) > 1) {
        echo '</div><div class="filters">';
        foreach (array_merge([''], $modes) as $md) {
            echo '<a class="chip' . ($mode === $md ? ' on' : '') . '" href="' . h(url(['p' => 'recent', 'mode' => $md] + $keep + ['q' => $find]))
                . '"' . ($md === '' ? '' : ' title="' . h(t('mode_hint_' . $md)) . '"') . '>' . h($md === '' ? t('all') : mode_name($md)) . '</a>';
        }
    }
    // the same list as !topruns in the game: every saved run, the fastest first
    $fastest = $order === ['time' => 'asc'];
    echo '</div><div class="filters">';
    foreach ([['order_newest', ''], ['order_fastest', 'time']] as [$label, $by]) {
        $on = $by === 'time' ? $fastest : !$order;
        echo '<a class="chip' . ($on ? ' on' : '') . '" href="' . h(url(['order' => $by] + $params)) . '">'
            . site_icon($by === 'time' ? 'timer' : 'calendar') . h(t($label)) . '</a>';
    }
    echo '</div></div>';
    echo '<details class="run-filters"'.($from!=='' || $to!=='' || $flag!=='' ? ' open' : '').'><summary>'.site_icon('filters').h(t('run_filters')).'</summary>'
        .'<div class="run-filter-fields">';
    foreach (['from'=>$from,'to'=>$to] as $key=>$value) {
        echo '<label>'.h(t('run_'.$key)).'<input form="run-search" name="'.$key.'" value="'.h($value).'" maxlength="24" placeholder="0:19.100"></label>';
    }
    echo '<label>'.h(t('marks')).'<select form="run-search" name="flag"><option value="">'.h(t('all')).'</option>';
    foreach ($flags as $key=>$bit) echo '<option value="'.$key.'"'.($key===$flag ? ' selected' : '').'>'.h(t($key)).'</option>';
    echo '</select></label><button form="run-search">'.h(t('find')).'</button>';
    if ($flag!=='' || $from!=='' || $to!=='') echo '<a href="'.h(url(['flag'=>'','from'=>'','to'=>'']+$params)).'">'.h(t('clear')).'</a>';
    echo '</div></details>';
    if ($invalid) { echo '<p class="note warn">'.h(t('run_time_invalid')).'</p>'; page_foot(); return; }
    $total = (int) val("SELECT COUNT(*) FROM zs_climb_runs p WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $by = table_order_sql($order, RUN_COLUMNS, 'run_date DESC, server_id, run_id DESC');
    $views=run_views_sql();
    $list = rows("SELECT $views,server_id,run_id,account_id,map_name,climb_mode,player_name,ms,run_date,status,decided_at,decided_by,prev_ticks,flag_bits
        FROM zs_climb_runs p WHERE $where ORDER BY $by LIMIT ?, ?", array_merge($args, [$off, $per]));
    echo '<section class="card flush">';
    runs_table($list, $params, $order);
    echo pager($page, $pages, ['p' => 'recent'] + $keep + ['q' => $find]) . '</section>';
    page_foot();
}
