<?php
// The climb of a profile (pages/player.php; over several servers pages/network.php): the podium, the points and the times, the
// progress, the maps not finished yet, the times beside those of another player.
declare(strict_types=1);

// rank_pos comes from the game. Members of a COOP squad share its place.
function player_podium(array $accounts, array $link): void
{
    $parts = $args = [];
    foreach ($accounts as $sid=>$ids) {
        foreach ($ids as $id) {
            $parts[] = '(server_id=? AND account_id=?)';
            array_push($args, $sid, $id);
        }
    }
    if (!$parts) return;
    $where = ' FROM zs_climb_times WHERE rank_pos BETWEEN 1 AND 3 AND best_ticks>0 AND ('.implode(' OR ',$parts).')';
    $total = (int)val('SELECT COUNT(*)'.$where,$args);
    echo '<section class="card" id="podium"><h2>'.site_icon('medal') . h(t('podium_maps')).'</h2>';
    if (!$total) {
        echo '<p class="dim">'.h(t('podium_empty')).'</p></section>';
        return;
    }
    [$off,$pages,$page,$per] = paging($total,get_int('podium',1),12);
    // the heads sort the whole list (podorder), as the other tables of the profile
    $cols = ['pos'=>'rank_pos', 'map'=>'map_name', 'mode'=>'climb_mode', 'time'=>'best_ticks'] + (all_servers_view() ? ['server'=>'server_id'] : []);
    $order = table_order($cols, 'podorder');
    $times = rows('SELECT server_id,map_name,climb_mode,rank_pos,best_ticks,status'.$where
        .' ORDER BY '.table_order_sql($order, $cols, 'rank_pos,map_name,climb_mode,server_id,account_id').' LIMIT ?,?',array_merge($args,[$off,$per]));
    echo '<div class="scroll"><table class="list stack-sm"><thead><tr>';
    foreach (['pos'=>'#', 'map'=>t('map'), 'mode'=>t('mode'), 'time'=>t('time'), 'server'=>t('nav_server')] as $key=>$label) {
        if (isset($cols[$key])) echo order_header($key, $label, $order, $link, $key === 'time' ? 'r' : '', 'podium', 'podorder');
    }
    echo '</tr></thead><tbody>';
    foreach ($times as $r) {
        $sid=(int)$r['server_id'];
        echo '<tr><td class="pos cell-rank p'.(int)$r['rank_pos'].'">'.(int)$r['rank_pos'].'</td><td class="cell-main">'.map_cell($r['map_name'],'xs',$sid,$r['climb_mode']).'</td><td><span class="mode">'.h(mode_name($r['climb_mode'])).'</span></td><td class="r mono">'.h(fmt_ticks($r['best_ticks']))
            .($r['status']==='approved' ? '' : ' '.status_badge($r['status'])).'</td>';
        if (all_servers_view()) echo '<td>'.h(cfg('servers')[$sid]).'</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>'.pager($page,$pages,$link + ['podorder'=>order_param($order)],'podium','podium').'</section>';
}

function player_climb_maps(int $id, string $name): void
{
    $view = get_str('view', 8);
    $mode = mode_of(get_str('mode', 8));
    $other = get_int('other');
    $base = ['p' => 'player', 'id' => $id, 's' => server_id()];
    echo '<details class="card" id="climb-maps"' . ($view === 'maps' ? ' open' : '') . '><summary>' . h(t('climb_map_tools')) . '</summary>';
    echo '<form class="filters" method="get" action="' . h(base_path() . 'index.php#climb-maps') . '">';
    foreach ($base + ['view' => 'maps'] as $key => $value) {
        echo '<input type="hidden" name="' . h($key) . '" value="' . h($value) . '">';
    }
    $modes = modes_used(server_id(), $mode);
    if (count($modes) > 1) {
        echo '<label>' . h(t('mode')) . ' <select name="mode">';
        foreach ($modes as $m) echo '<option value="' . h($m) . '"' . ($mode === $m ? ' selected' : '') . '>' . h(mode_name($m)) . '</option>';
        echo '</select></label> ';
    }
    echo '<label>' . h(t('compare_player_id')) . ' <input name="other" type="number" min="1" value="'
        . ($other > 0 ? $other : '') . '"></label> <button>' . h(t('show_maps')) . '</button></form>';
    if ($view !== 'maps') {
        echo '</details>';
        return;
    }
    if ($other > 0) {
        $otherName = names_for([$other])[$other] ?? null;
        if ($other === $id || $otherName === null) {
            echo '<p>' . h(t('other_player_needed')) . '</p></details>';
            return;
        }
        $from = ' FROM zs_climb_times a JOIN zs_climb_times b ON b.server_id = a.server_id AND b.map_name = a.map_name AND b.climb_mode = a.climb_mode'
            . ' WHERE a.server_id = ? AND a.account_id = ? AND b.account_id = ? AND a.climb_mode = ? AND a.approved_ticks > 0 AND b.approved_ticks > 0';
        $args = [server_id(), $id, $other, $mode];
        $select = 'a.map_name, a.approved_ticks own_ticks, b.approved_ticks other_ticks';
        $heading = t('common_pb');
    } else {
        $from = ' FROM ' . climb_maps_sql() . " m WHERE m.server_id = ? AND m.kind <> 'broken' AND (m.kind = 'coop') = ?"
            . ' AND NOT EXISTS (SELECT 1 FROM zs_climb_times a WHERE a.server_id = m.server_id AND a.map_name = m.map_name'
            . ' AND a.account_id = ? AND a.climb_mode = ? AND a.approved_ticks > 0)';
        $args = [server_id(), (int) ($mode === 'coop'), $id, $mode];
        $select = 'm.map_name';
        $heading = t('missing_pb');
    }
    $count = (int) val('SELECT COUNT(*)' . $from, $args);
    [$off, $pages, $page, $per] = paging($count, get_int('cp', 1));
    // the heads sort the whole list (cmorder): the map, both times and the gap between them
    $cols = $other > 0 ? ['map'=>'a.map_name', 'own'=>'a.approved_ticks', 'other'=>'b.approved_ticks',
        'gap'=>'(CAST(a.approved_ticks AS SIGNED) - CAST(b.approved_ticks AS SIGNED))'] : ['map'=>'m.map_name'];
    $order = table_order($cols, 'cmorder');
    $params = $base + ['view'=>'maps', 'mode'=>$mode, 'other'=>$other];
    $items = rows("SELECT $select" . $from . ' ORDER BY ' . table_order_sql($order, $cols, $other > 0 ? 'a.map_name' : 'm.map_name') . ' LIMIT ?, ?',
        array_merge($args, [$off, $per]));
    echo '<h3>' . h($heading) . '</h3><p>' . h($other > 0 ? t('common_map_count', $count) : t('missing_map_count', mode_name($mode), $count)) . '</p>';
    if ($items) {
        echo '<div class="scroll"><table class="list"><thead><tr>';
        foreach (['map'=>t('map'), 'own'=>$name, 'other'=>(string) ($otherName ?? ''), 'gap'=>t('gap')] as $key => $label) {
            if (isset($cols[$key])) echo order_header($key, $label, $order, $params, '', 'climb-maps', 'cmorder');
        }
        echo '</tr></thead><tbody>';
        foreach ($items as $r) {
            echo '<tr><td><a href="' . h(url(['p'=>'map', 'map'=>$r['map_name'], 'mode'=>$mode])) . '">' . h($r['map_name']) . '</a></td>';
            if ($other > 0) {
                $gap = (int) $r['own_ticks'] - (int) $r['other_ticks'];
                $delta = $gap === 0 ? '0:00.000' : ($gap < 0 ? '−' : '+') . fmt_ticks(abs($gap));
                echo '<td>' . h(fmt_ticks($r['own_ticks'])) . '</td><td>' . h(fmt_ticks($r['other_ticks'])) . '</td><td>' . h($delta) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
    echo pager($page, $pages, $params + ['cmorder'=>order_param($order)], 'climb-maps', 'cp') . '</details>';
}

// the share of the server's maps the player finished, by difficulty. A finish in any mode counts; the
// broken maps stay out, as in the server's list of maps.
function player_climb_progress(int $sid, int $id): void
{
    $rows = rows('SELECT m.tier_used tier, COUNT(*) total, COUNT(d.map_name) done FROM ' . climb_maps_sql() . ' m LEFT JOIN '
        . '(SELECT DISTINCT map_name FROM zs_climb_times WHERE server_id = ? AND account_id = ? AND best_ticks > 0) d ON d.map_name = m.map_name'
        . " WHERE m.server_id = ? AND m.kind <> 'broken' GROUP BY m.tier_used ORDER BY m.tier_used", [$sid, $id, $sid]);
    $total = (int) array_sum(array_column($rows, 'total'));
    $done = (int) array_sum(array_column($rows, 'done'));
    if ($done === 0) return;
    echo '<section class="card climb-progress" id="climb-progress"><h2>' . site_icon('finish') . h(t('climb_progress')) . '</h2>'
        . '<p class="dim">' . h(t('climb_progress_sum', fmt_num($done), fmt_num($total), climb_finish_share($done, $total))) . '</p><div class="bars tier-bars">';
    foreach ($rows as $r) {
        $tier = (int) $r['tier'];
        echo '<div class="bar-row t' . $tier . '"><span><span class="tier t' . $tier . '">' . h(tier_name($tier)) . '</span></span>'
            . bar_svg((int) $r['done'], (int) $r['total']) . '<span class="bv mono">' . fmt_num($r['done']) . '/' . fmt_num($r['total'])
            . ' <small class="dim">' . climb_finish_share((int) $r['done'], (int) $r['total']) . '</small></span></div>';
    }
    echo '</div></section>';
}

// The maps this player has not finished in any mode, the most played first: those of the rotation, which !randomuncaped
// in the game picks from, or without a known rotation those somebody climbed on. Broken maps stay out, and so do maps for
// a team (coop).
function player_climb_left(int $sid, int $id): array
{
    $key = static fn(array $r): string => mb_strtolower((string) $r['map_name'], 'UTF-8');
    $done = array_map($key, rows('SELECT DISTINCT map_name FROM zs_climb_times WHERE server_id = ? AND account_id = ? AND best_ticks > 0', [$sid, $id]));
    $maps = [];
    foreach (rows('SELECT map_name, kind, tier_used, runs, finishes, pure_finishers FROM zs_climb_maps WHERE server_id = ?', [$sid]) as $m) $maps[$key($m)] = $m;
    if ($rotation = rotation_index($sid)['maps']) {
        $maps = array_intersect_key($maps, $rotation);
        // the game writes a map down at its first run
        foreach (array_diff_key($rotation, $maps) as $k => [$name]) {
            $maps[$k] = ['map_name' => $name, 'kind' => '', 'tier_used' => 0, 'runs' => 0, 'finishes' => 0, 'pure_finishers' => 0];
        }
    }
    $maps = array_filter(array_diff_key($maps, array_flip($done)), static fn(array $m): bool => !in_array($m['kind'], ['coop', 'broken'], true));
    usort($maps, static fn(array $a, array $b): int => [$b['runs'], $b['pure_finishers'], $a['map_name']] <=> [$a['runs'], $a['pure_finishers'], $b['map_name']]);
    return $maps;
}

// how many of them stand on a page (their grid has 1, 2, 3, 4 or 6 columns, so every full page fills its rows)
const CLIMB_TODO_PAGE = 12;

function player_climb_todo(int $sid, int $id): void
{
    $maps = player_climb_left($sid, $id);
    echo '<section id="climb-todo" class="card"><h2>' . site_icon('maps') . h(t('climb_todo')) . '</h2>';
    if (!$maps) {
        echo '<p class="dim">' . h(t(rotation_index($sid)['maps'] ? 'climb_todo_done' : 'climb_todo_done_all')) . '</p></section>';
        return;
    }
    [$off, $pages, $page, $per] = paging(count($maps), get_int('todopage', 1), CLIMB_TODO_PAGE);
    echo '<p class="dim">' . h(t('climb_todo_n', count($maps))) . '</p><div class="todo-shelf"><ul class="todo-maps">';
    foreach (array_slice($maps, $off, $per) as $m) {
        $tier = (int) $m['tier_used'];
        $name = (string) $m['map_name'];
        echo '<li>' . map_thumb_preview($name, 'xs', $sid) . '<span class="todo-map"><span class="todo-name">' . map_link($name) . ' <span class="tier t' . $tier . '">' . h(tier_name($tier))
            . '</span></span>' . ((int) $m['runs'] > 0 ? '<small class="dim" title="' . h(climb_attempt_hint()) . '">' . h(t('finish_share')) . ' '
            . climb_finish_share($m['finishes'], $m['runs']) . '</small>' : '<small class="dim">' . h(t('climb_todo_new')) . '</small>') . '</span></li>';
    }
    echo '</ul></div>' . pager($page, $pages, ['p' => 'player', 'id' => $id], 'climb-todo', 'todopage') . '<p class="small dim">' . h(t('climb_todo_hint')) . '</p></section>';
}

// a player's climb: the points by mode and the records, every time (a click on a column's head sorts the
// table) and the last runs
function player_climb(int $id, array $lead = []): void
{
    $sid = server_id();
    $historyArgs = [$sid];
    $historyWhere = 'server_id = ? AND ' . run_member_filter($id, $historyArgs, $sid);
    $history = row("SELECT COUNT(*) saved, SUM(status='approved') approved FROM zs_climb_runs WHERE $historyWhere", $historyArgs);
    $total = (int)$history['saved'];
    $tiles = $lead + [t('saved_runs')=>fmt_num($total),t('approved_runs')=>fmt_num($history['approved'] ?? 0)];
    $where = ' FROM zs_climb_times WHERE server_id = ? AND account_id = ? AND best_ticks > 0';
    $args = [$sid, $id];
    // RankedMaps = marked: the first places and the maps of the maps that give points, as in the game and on
    // the list of climbers; the table below keeps every time
    $counted = climb_counted_cond();
    $on = $counted === '' ? '1' : $counted;
    $sums = row("SELECT COUNT(*) entries, COUNT(DISTINCT CASE WHEN $on THEN map_name END) maps, SUM(rank_pos = 1 AND $on) firsts,
        SUM(CASE WHEN climb_mode = 'pure' THEN points END) pure,
        SUM(CASE WHEN climb_mode = 'save' THEN points END) save,
        SUM(CASE WHEN climb_mode = 'coop' THEN points END) coop" . $where, $args);
    $entries = (int) $sums['entries'];
    if ($entries > 0) {
        foreach (MODES as $md) {
            if ($sums[$md] !== null) $tiles[t('points') . ' ' . mode_name($md)] = fmt_num($sums[$md], 1);
        }
        $tiles[t('profile_first_places')] = fmt_num($sums['firsts']);
    }
    // the maps finished (in any mode) of the maps tried, each map once: more attempts change nothing
    $tried = (int) val('SELECT COUNT(DISTINCT map_name) FROM zs_climb_times WHERE server_id = ? AND account_id = ? AND (runs > 0 OR best_ticks > 0)'
        . ($counted === '' ? '' : ' AND ' . $counted), $args);
    if ($tried > 0) $tiles[t('maps_done_tried')] = climb_share_tile((int) ($sums['maps'] ?? 0), max($tried, (int) ($sums['maps'] ?? 0)),
        t($counted === '' ? 'maps_done_tried_detail' : 'maps_done_tried_detail_marked'));
    elseif ($entries > 0) $tiles[t('maps')] = fmt_num($sums['maps']);
    echo stat_tiles($tiles);
    player_climb_progress($sid, $id);
    player_podium([$sid=>[$id]], ['p'=>'player','id'=>$id]);
    if ($entries > 0) {
        $cols = ['map' => 'map_name', 'mode' => 'climb_mode', 'time' => 'best_ticks', 'place' => 'rank_pos',
            'points' => 'points', 'finishes' => 'finishes', 'date' => 'best_date'];
        $sort = get_str('pbsort', 10);
        if (!isset($cols[$sort])) $sort = 'date';
        $dir = get_str('pbdir', 4);
        $descending = $dir === 'desc' || ($dir !== 'asc' && $sort === 'date');
        $order = ($sort === 'place' ? '(rank_pos = 0), ' : '') . $cols[$sort] . ($descending ? ' DESC' : ' ASC');
        [$off, $pages, $page, $per] = paging($entries, get_int('pbpage', 1));
        // does the map give points (a badge where it differs from the rule of the server)
        $scores = climb_scores_known() ? ', (SELECT m.scores FROM zs_climb_maps m WHERE m.server_id = zs_climb_times.server_id AND m.map_name = zs_climb_times.map_name) scores' : '';
        $times = rows('SELECT map_name, climb_mode, best_run, best_ticks, best_ms, rank_pos, points, finishes, runs, status, best_date' . $scores
            . $where . " ORDER BY $order, best_run DESC, map_name, climb_mode LIMIT ?, ?", array_merge($args, [$off, $per]));
        $base = ['p'=>'player', 'id'=>$id, 'runpage'=>get_int('runpage',1), 'order'=>order_param(table_order(RUN_COLUMNS))];
        echo '<section id="climb-pbs" class="card flush"><h2 class="pad">' . site_icon('timer') . h(t('climb_times')) . '</h2><div class="scroll"><table class="list stack-sm'
            . ($pages > 1 ? '' : ' sortable') . '"><thead><tr>';
        foreach ($cols as $key => $column) {
            $label = h(t($key));
            $active = $key === $sort;
            $aria = $active ? ' aria-sort="' . ($descending ? 'descending' : 'ascending') . '"' : '';
            if ($pages > 1) {
                $desc = $active ? !$descending : in_array($key, ['points', 'finishes', 'date'], true);
                $address = url($base + ['pbsort'=>$key, 'pbdir'=>$desc ? 'desc' : 'asc']) . '#climb-pbs';
                $label = '<a href="' . h($address) . '"' . ($active ? ' class="on ' . ($descending ? 'desc' : 'asc') . '"' : '') . '>' . $label . '</a>';
            }
            echo '<th scope="col"' . $aria . (!in_array($key, ['map','mode'], true) ? ' class="r"' : '') . '>' . $label . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($times as $r) {
            $time = (int) $r['best_run'] > 0 ? run_link((int) $r['best_run'], fmt_ms($r['best_ms'])) : h(fmt_ms($r['best_ms']));
            $place = (int) $r['rank_pos'];
            echo '<tr><td class="cell-main" data-v="' . h(strtolower($r['map_name'])) . '">' . map_cell($r['map_name']) . climb_points_badge($r['scores'] ?? null, true) . '</td><td><span class="mode">'
                . h(mode_name($r['climb_mode'])) . '</span></td><td class="r mono" data-v="' . (int) $r['best_ms'] . '">' . $time
                . ($r['status'] !== 'approved' ? ' ' . status_badge($r['status']) : '') . '</td><td class="r pos p' . $place . '" data-v="'
                . ($place > 0 ? $place : 99999) . '">' . ($place > 0 ? $place : '-') . '</td><td class="r mono" data-v="' . (float) $r['points'] . '">'
                . h(fmt_num($r['points'], 1)) . '</td><td class="r" data-v="' . (int) $r['finishes'] . '">' . (int) $r['finishes']
                . '<span class="dim">/' . (int) $r['runs'] . '</span></td><td class="r dim" data-v="' . h((string) $r['best_date']) . '">'
                . h(fmt_date($r['best_date'])) . '</td></tr>';
        }
        echo '</tbody></table></div>' . pager($page, $pages, $base + ['pbsort'=>$sort, 'pbdir'=>$descending ? 'desc' : 'asc'], 'climb-pbs', 'pbpage') . '</section>';
    } else {
        echo '<section id="climb-pbs" class="card"><h2>'.site_icon('timer').h(t('climb_times')).'</h2><p class="dim">'.h(t('none_yet')).'</p></section>';
    }
    player_climb_todo($sid, $id);
    if ($total > 0) {
        [$off,$pages,$page,$per] = paging($total,get_int('runpage',1),15);
        $order = table_order(RUN_COLUMNS);
        $by = table_order_sql($order,RUN_COLUMNS,'run_date DESC, run_id DESC');
        $params = ['p'=>'player','id'=>$id,'pbpage'=>get_int('pbpage',1),'pbsort'=>get_str('pbsort',10),'pbdir'=>get_str('pbdir',4)];
        $views=run_views_sql();
        $runs = rows("SELECT $views, run_id, account_id, map_name, climb_mode, player_name, ms, run_date, status, decided_at, prev_ticks, flag_bits
            FROM zs_climb_runs p WHERE $historyWhere ORDER BY $by LIMIT ?,?",array_merge($historyArgs,[$off,$per]));
        echo '<section class="card flush" id="run-history"><h2 class="pad">' . site_icon('history') . h(t('last_runs')) . '</h2>';
        runs_table($runs, $params, $order, 'run-history');
        echo pager($page,$pages,$params+['order'=>order_param($order)],'run-history','runpage');
        echo '<p class="more pad"><a href="' . h(url(['p' => 'recent', 'player' => $id,'order'=>order_param($order)])) . '">' . h(t('all_runs_player')) . ' (' . $total
            . ') &rarr;</a></p></section>';
    }
}
