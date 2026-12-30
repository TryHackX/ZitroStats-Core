<?php
// The players (?p=players): the table of the statistics, on a Climb server the directory of its climbers.
declare(strict_types=1);

require_once __DIR__ . '/server.php';
require_once __DIR__ . '/../lib/player_names.php';

function page_players(): void
{
    $sid = server_id();
    page_head(t('nav_players'), 'players');
    if (!has_table('zs_players')) {
        echo '<section class="card"><p>' . public_note('no_tables', 'no_tables_admin') . '</p></section>';
        page_foot();
        return;
    }
    if (!all_servers_view() && server_mode() === 'climb' && get_str('scope',6) !== 'all' && climb_ready()) {
        climb_player_directory($sid);
        page_foot();
        return;
    }
    $group = get_str('g', 10);
    if (!isset(STAT_GROUPS[$group])) {
        $group = 'general';
    }
    $all = all_servers_view() || get_str('scope', 6) === 'all';
    $cols = stats_cols($group, $all);
    $sorts = stat_sorts($cols);
    $sort = get_str('sort', 24);
    if (!in_array($sort, $sorts, true)) {
        $sort = $sorts[0];
    }
    $dir = get_str('dir', 4);
    if (!in_array($dir, ['asc', 'desc'], true)) {
        $dir = '';
    }
    $asc = $dir === 'asc' || ($dir === '' && STAT_DEFS[$sort][3] < 0);
    $stack = table_order(array_fill_keys(array_merge(['player'],$sorts),true));
    $sorting = ['sort'=>$sort,'dir'=>$dir,'order'=>order_param($stack)];
    $find = get_str('q', 40);

    echo '<h1>' . h(t('nav_players')) . '</h1>';
    $sum = server_sum($all);
    echo server_tiles($sum, $all, []);

    $scope = $all ? 'all' : '';
    echo '<section class="card flush"><div class="tabs">';
    foreach (array_keys(STAT_GROUPS) as $g) {
        echo '<a class="tab' . ($g === $group ? ' on' : '') . '" href="' . h(url(['p' => 'players', 'g' => $g, 'q' => $find, 'scope' => $scope])) . '">'
            . h(t('grp_' . $g)) . '</a>';
    }
    echo '</div><div class="toolbar">' . list_search('players', $find, t('find_player'), ['g'=>$group,'scope'=>$scope]+$sorting);
    if (!$all && stats_many_servers()) {
        echo '<div class="filters">';
        foreach (['' => t('scope_server'), 'all' => t('scope_all')] as $k => $label) {
            echo '<a class="chip' . ($k === $scope ? ' on' : '') . '" href="' . h(url(['p' => 'players', 'g' => $group, 'sort' => $sort, 'dir' => $dir,
                'q' => $find, 's' => $k === 'all' ? 'all' : $sid]+$sorting)) . '">' . h($label) . '</a>';
        }
        echo '</div>';
    }
    [$list, $total, $off, $pages, $page] = stats_list($cols, $sort, $asc, $find, $all, $sid, get_int('page', 1),$stack);
    echo ($find !== '' ? '<span class="count">' . h(t('shown_of', $total, (int) $sum['n'])) . '</span>' : '') . '</div>';
    $params = ['p' => 'players', 'g' => $group, 'q' => $find, 'scope' => $scope]+$sorting;
    $caps = $all ? combined_player_caps($list) : null;
    echo stats_table($cols, $list, $off, array_key_first($stack) ?? $sort, $asc, $params,$stack,$caps) . pager($page, $pages, $params) . '</section>';
    if ($total > 0 && !stats_have_json($sid, $all)) {
        echo '<div class="note info">' . h(t('stats_nojson')) . '</div>';
    }
    page_foot();
}

// the columns of a group the database has: the JSON's only with FullJson
function stats_cols(string $group, bool $all = false): array
{
    $cols = STAT_GROUPS[$group] ?? STAT_GROUPS['general'];
    if (!stats_have_json(server_id(), $all)) {
        $cols = array_values(array_filter($cols, function ($k) {
            return STAT_DEFS[$k][0] !== 'j';
        }));
    }
    return $cols;
}

// the table of the players' figures: # (the place in the game's ranking when sorted by points on one server, else the place by
// the column sorted by), the player, the figures; the head of a column sorts by it (the better way first; on the
// column sorted by: the other way)
function stats_table(array $cols, array $rows, int $off, string $sort, bool $asc, array $params, ?array $stack=null, ?array $caps=null): string
{
    $out = '<div class="scroll"><table class="list stats"><thead><tr><th>#</th>'
        . ($stack === null ? '<th>'.h(t('player')).'</th>' : order_header('player',t('player'),$stack,$params));
    foreach ($cols as $k) {
        if (STAT_DEFS[$k][2] === 'text') {
            $out .= '<th class="r">' . h(t('st_' . $k)) . '</th>';
            continue;
        }
        if ($stack !== null) {
            $out .= order_header($k,t('st_'.$k),$stack,$params,'r');
            continue;
        }
        $better = STAT_DEFS[$k][3] < 0 ? 'asc' : 'desc';
        $on = $k === $sort;
        $dir = $on ? ($asc ? 'desc' : 'asc') : $better;
        $out .= '<th class="r"><a href="' . h(url($params + ['sort' => $k, 'dir' => $dir === $better ? '' : $dir])) . '"'
            . ($on ? ' class="on ' . ($asc ? 'asc' : 'desc') . '"' : '') . '>' . h(t('st_' . $k)) . '</a></th>';
    }
    if ($caps !== null) $out .= '<th>'.h(t('recent_caps')).'</th>';
    $out .= '</tr></thead><tbody>';
    $cards = [];
    if ($stack !== null) foreach (STAT_CARDS as $group=>$keys) $cards += array_fill_keys($keys,$group);
    $combined = all_servers_view() || ($params['scope'] ?? '') === 'all';
    $find = (string) ($params['q'] ?? '');
    $before = $find === '' ? [] : accounts_by_old_name($combined ? array_keys(selected_servers()) : [server_id()], $find);
    $dir = $stack ? $stack[$sort] : ($asc ? 'asc' : 'desc');
    $plain = array_keys(array_filter(STAT_DEFS, static fn(array $d): bool => in_array($d[2], ['text', 'date'], true)));
    $less = array_keys(array_filter(STAT_DEFS, static fn(array $d): bool => $d[3] < 0));
    $places = list_has_places((string) ($params['q'] ?? ''), $sort, $dir, ['player', ...$plain], $less);
    foreach ($rows as $i => $r) {
        $ranked = !$combined && in_array($sort, ['points', 'rank_pos'], true) && isset($r['place']);
        $s = (int) $r['sid'];
        $profile = ['s' => $combined ? (all_servers_view() ? server_scope_param() : 'all') : $s, 'origin'=>$combined ? $s : null, 'p'=>'player','id'=>(int)$r['id']];
        $href = url($profile);
        $out .= '<tr>' . ($ranked ? place_cell((int) $r['place'], t('place_hidden_hint')) : place_cell($places ? $off + $i + 1 : 0))
            . '<td><a href="' . h($href) . '">' . h((string) $r['name'] !== '' ? $r['name']
            : '#' . $r['id']) . '</a>' . old_name_note($before, $s, (int) $r['id']) . ((int) ($r['servers'] ?? 1) > 1 ? ' <span class="badge">' . h(t('servers_n', (int) $r['servers']))
            . '</span>' : '') . '</td>';
        foreach ($cols as $k) {
            $value = stat_fmt($k,$r[$k] ?? null);
            $content = h($value);
            if (isset($cards[$k]) && !in_array($value,['-','–'],true)) {
                $detail = $combined ? url($profile+['stat'=>$k]).'#network-stat' : $href.'#stats-'.$cards[$k];
                $content = '<a href="'.h($detail).'" aria-label="'.h($r['name'].' · '.t('st_'.$k).' · '.$value).'">'.$content.'</a>';
            }
            $out .= '<td class="r' . ($k === $sort ? ' sorted' : '') . '">' . $content . '</td>';
        }
        if ($caps !== null) $out .= '<td>'.recent_caps_list($caps[$r['account_key']] ?? []).'</td>';
        $out .= '</tr>';
    }
    if (!$rows) {
        $out .= '<tr><td colspan="' . (count($cols) + 2 + (int)($caps !== null)) . '" class="dim">' . h(t('none_yet')) . '</td></tr>';
    }
    return $out . '</tbody></table></div>';
}

function climb_player_directory(int $sid): void
{
    $find=get_str('q',40);
    $where='p.server_id=?'; $args=[$sid];
    if ($find!=='') {
        $old=array_map('intval',array_keys(accounts_by_old_name([$sid],$find)[$sid] ?? []));
        $where.=' AND (p.name LIKE ?'.($old ? ' OR p.profile_id IN ('.implode(',',$old).')' : '').')';
        $args[]=like($find);
    }
    $count=(int)val('SELECT COUNT(*) FROM zs_players p WHERE '.$where,$args);
    // 24 a page: the grid of 1 to 4 columns fills its rows
    [$off,$pages,$page,$per]=paging($count,get_int('page',1),24);
    $list=rows("SELECT p.profile_id,p.name,COALESCE(s.n,0) maps,COALESCE(s.podium,0) podium,s.latest,
        (SELECT MAX(r.run_id) FROM zs_climb_times pb JOIN zs_climb_runs r
            ON r.server_id=pb.server_id AND r.run_id=pb.best_run AND r.map_name=pb.map_name
            AND r.climb_mode=pb.climb_mode AND r.ticks=pb.best_ticks
            WHERE pb.server_id=p.server_id AND pb.account_id=p.profile_id AND pb.best_date=s.latest
            AND pb.best_ticks>0) latest_run
        FROM zs_players p LEFT JOIN (SELECT account_id,COUNT(DISTINCT CASE WHEN best_ticks>0 THEN map_name END) n,
        COUNT(DISTINCT CASE WHEN best_ticks>0 AND rank_pos BETWEEN 1 AND 3 THEN map_name END) podium,MAX(CASE WHEN best_ticks>0 THEN best_date END) latest
        FROM zs_climb_times WHERE server_id=? GROUP BY account_id) s ON s.account_id=p.profile_id
        WHERE $where ORDER BY s.latest DESC,p.last_seen DESC,p.profile_id LIMIT ?,?",array_merge([$sid],$args,[$off,$per]));
    echo '<div class="climb-directory"><header><h1>'.h(t('nav_players')).' <small>'.fmt_num($count).'</small></h1>'.head_tools().list_search('players',$find,t('find_player')).'</header>';
    if (!$list) echo '<p class="card">'.h(t('none_yet')).'</p>';
    $counts=player_run_counts($sid,array_column($list,'profile_id'));
    $caps=recent_player_caps($sid,array_keys($counts));
    $follows=follow_known($sid,array_column($list,'profile_id'));
    $also=also_played_as($sid,array_column($list,'profile_id'));
    echo '<div class="runner-grid">';
    foreach ($list as $p) {
        echo '<article class="card runner"><div class="runner-summary"><header><h2>'.player_link((int)$p['profile_id'],$p['name']).'</h2><small class="dim">#'.(int)$p['profile_id'].'</small>'
            .follow_button($sid,(int)$p['profile_id'],(string)$p['name'],true,$follows).'</header>'
            .(isset($also[(int)$p['profile_id']]) ? '<p class="dim small runner-also">'.h($also[(int)$p['profile_id']]).'</p>' : '');
        if ($p['latest']) {
            $label=t('dir_latest_pb').' · '.fmt_date($p['latest']);
            echo '<small class="dim">'.($p['latest_run'] ? run_link((int)$p['latest_run'],$label) : h($label)).'</small>';
        }
        echo '<dl>';
        $p += $counts[$p['profile_id']] ?? [];
        $history = ['s'=>$sid,'p'=>'recent','player'=>(int)$p['profile_id']];
        $profile = ['s'=>$sid,'p'=>'player','id'=>(int)$p['profile_id']];
        $metrics = ['saved'=>['saved_runs',url($history)],'approved'=>['approved_runs',url($history+['status'=>'approved'])],
            'maps'=>['maps',url($profile+['pbsort'=>'map','pbdir'=>'asc']).'#climb-pbs'],'podium'=>['dir_podium',url($profile).'#podium']];
        foreach ($metrics as $key=>[$label,$href]) {
            $count = fmt_num($p[$key] ?? 0);
            echo '<div><dt><a href="'.h($href).'">'.h(t($label)).'<span class="sr-only"> · '.$count.'</span></a></dt><dd>'.$count.'</dd></div>';
        }
        echo '</dl></div><section class="runner-caps"><h3>'.h(t('recent_caps')).'</h3>';
        $recent = $caps[$p['profile_id']] ?? [];
        echo $recent ? recent_caps_list($recent) : '<small class="dim">'.h(t('none_yet')).'</small>';
        echo '</section></article>';
    }
    echo '</div>'.pager($page,$pages,['p'=>'players','q'=>$find]);
    if ($find==='' && $page===1) {
        $runs=rows("SELECT map_name,player_name,ms,run_id,run_date,climb_mode,account_id,status,decided_at,decided_by FROM zs_climb_runs
            WHERE server_id=? AND ticks>0 ORDER BY run_date DESC,run_id DESC LIMIT 8",[$sid]);
        if ($runs) {
            echo '<section class="directory-history"><h2>'.site_icon('history').' '.h(t('last_runs')).'</h2><div class="recent-runners">';
            foreach ($runs as $r) {
                $preview = map_thumb_preview($r['map_name'],'md',$sid);
                if ($preview === '') {
                    $preview = '<a href="'.h(url(['p'=>'run','run'=>(int)$r['run_id']])).'" aria-label="'.h(t('run').' #'.$r['run_id'].' · '.$r['map_name']).'">'.site_icon('maps').'</a>';
                }
                echo '<article class="card recent-run"><span class="run-preview">'.$preview.'</span>'
                    .'<div class="run-caption"><strong>'.map_link($r['map_name']).'</strong><p>'.player_link((int)$r['account_id'],$r['player_name']).' <span class="mode">'.h(mode_name($r['climb_mode'])).'</span></p>'
                    .'<div class="run-clock">'.site_icon('timer').run_link((int)$r['run_id'],fmt_ms($r['ms'])).($r['status']==='approved' ? '' : run_status_badge($r, false)).'</div><small>'.h(fmt_date($r['run_date'])).'</small></div></article>';
            }
            echo '</div></section>';
        }
    }
    echo '</div>';
}
