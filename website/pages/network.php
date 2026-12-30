<?php
// The pages of several servers at once (index.php sends them here): the start with a card for each, the maps and the runs of
// them together, a player's profiles, the weapons; the other lists are the pages of one server, which know how to add up.
declare(strict_types=1);

require_once __DIR__ . '/server.php';
require_once __DIR__ . '/maps.php';
require_once __DIR__ . '/runs.php';
require_once __DIR__ . '/players.php';
require_once __DIR__ . '/player.php';
require_once __DIR__ . '/allmaps.php';
require_once __DIR__ . '/../lib/duels.php';

function network_page(string $page): void
{
    // the servers of several stand on their start page
    if ($page === 'server') { redirect(url()); }
    if ($page === 'recent') { page_recent(); return; }
    if ($page === 'seasons') {
        page_head(t('seasons_title'),'seasons');
        echo '<h1>'.site_icon('seasons') . h(t('seasons_title')).'</h1><div class="runner-grid">';
        foreach (selected_servers() as $id=>$server) {
            $url=url(['p'=>'seasons','s'=>$id]);
            echo '<article class="card"><h2><a href="'.h($url).'">'.h($server['name']).'</a></h2></article>';
        }
        echo '</div>'; page_foot(); return;
    }
    if ($page === 'players') { page_players(); return; }
    if ($page === 'allmaps') { allmaps_network(); return; }
    if ($page === 'player') { network_player(); return; }
    if ($page === 'weapons') { network_weapons(); return; }
    if ($page === 'mapranks') { page_mapranks(); return; }
    $titles = ['home'=>'network_all', 'maps'=>'nav_maps', 'search'=>'search'];
    if (!isset($titles[$page])) { page_error(404,t('not_found')); return; }
    page_head(t($titles[$page]),$page,$page === 'home' ? servers_description(array_column(selected_servers(),'name')) : '');
    // the link to the map rotation in the title row
    echo page_title('<h1>'.h($page === 'home' && server_scope_param() !== 'all' ? t('select_servers') : t($titles[$page])).'</h1>',
        $page === 'home' ? rotation_link() : '');
    $find = get_str('q',64);
    if ($page === 'maps' && climb_ready()) {
        $tab = get_str('t',8) === 'activity' ? 'activity' : 'all';
        map_list_tabs(['all'=>[t('maps_tab_all'),null], 'activity'=>[t('maps_tab_activity'),null]],$tab,t('maps_tab_'.$tab.'_help'));
        if ($tab === 'activity') {
            maps_activity_list();
            page_foot();
            return;
        }
    }
    if ($page === 'home') {
        echo '<form method="get" class="card toolbar"><input type="hidden" name="choose_servers" value="1">';
        echo '<fieldset class="filters"><legend>'.h(t('select_servers')).'</legend>';
        $selected = selected_servers();
        foreach (registered_servers() as $id=>$entry)
            echo '<label class="chip"><input type="checkbox" name="ids[]" value="'.(int)$id.'"'.(isset($selected[$id])?' checked':'').'> '.h($entry['name']).'</label>';
        echo '</fieldset><button type="submit">'.h(t('apply_servers')).'</button></form>';
        $scope = stats_scope(true);
        if (has_table('zs_players')) {
            $totals = public_totals('network-activity',array_keys(selected_servers()),static function() use ($scope) {
                $numbers = row('SELECT COUNT(DISTINCT '.stats_account_key().') players, SUM(kills) kills, SUM(playtime_sec) secs FROM zs_players p WHERE '.$scope);
                if (climb_ready()) {
                    $numbers += row('SELECT SUM(finishes) finishes,SUM(seconds) climb_secs FROM zs_climb_maps p WHERE '.$scope);
                    $numbers['saved'] = val('SELECT COUNT(*) FROM zs_climb_runs p WHERE '.$scope);
                }
                return $numbers;
            });
            $tiles = [t('nav_players')=>fmt_num($totals['players']),t('play_time')=>fmt_hours($totals['secs'])];
            if (array_diff(array_column(selected_servers(),'mode'),['climb'])) $tiles[t('st_kills')] = fmt_num($totals['kills']);
            if (climb_ready()) {
                $tiles[t('saved_runs')] = fmt_num($totals['saved']);
                $tiles[t('finishes')] = fmt_num($totals['finishes']);
                $tiles[t('time_climbed')] = fmt_hours($totals['climb_secs']);
            }
            echo stat_tiles($tiles, '', server_stat_routes());
        }
        $published = has_table('zs_server') ? array_flip(array_column(rows('SELECT server_id FROM zs_server p WHERE '.$scope),'server_id')) : [];
        // a card for each server: what happens on it now, or for one that never said so its name, its mode and the way to it
        echo '<div class="live-servers">';
        foreach (selected_servers() as $id=>$server) {
            $card = server_live_card((int)$id,'several');
            echo $card !== '' ? $card : '<section class="card"><h2>'.site_icon('server').'<a href="'.h(url(['s'=>$id])).'">'.h($server['name']).'</a> <span class="mode">'
                .h(strtoupper($server['mode'])).'</span></h2>'.(isset($published[$id]) ? '' : '<p class="dim">'.h(t('server_awaiting')).'</p>').server_join_html((int)$id).'</section>';
        }
        echo '</div>';
    } else {
        echo list_search($page,$find,t($page==='maps' ? 'map' : 'search'),['order'=>order_param(table_order(network_map_columns()))]);
        if ($page === 'search' && $find !== '' && has_table('zs_players')) {
            [$list] = stats_list(['playtime_sec'],'playtime_sec',false,$find,true,server_id(),1);
            echo '<section class="card"><h2>'.site_icon('players') . h(t('nav_players')).'</h2>';
            foreach ($list as $r) {
                echo '<a class="chip" href="'.h(url(['p'=>'player','s'=>server_scope_param(),'origin'=>(int)$r['sid'],'id'=>(int)$r['id']])).'">'.h($r['name']).'</a> ';
            }
            echo ($list ? '<p><a href="'.h(url(['p'=>'players','q'=>$find])).'">'.h(t('all_players')).'</a></p>' : '<p>'.h(t('none_yet')).'</p>').'</section>';
        }
    }
    if ($page==='maps' || ($page==='search' && $find!=='')) network_maps($page,$find);
    if ($page==='home' || ($page==='search' && $find!=='')) network_runs($page,$find);
    page_foot();
}

function network_map_columns(): array
{
    $columns=['map'=>'p.name','plays'=>'plays','time'=>'secs'];
    if (has_table('zs_web_ratings')) $columns['rating']='(rating_steps IS NULL), rating_steps';
    return $columns;
}

function network_maps(string $page, string $find): void
{
    if (!has_table('zs_maps')) return;
    $from = ' FROM '.all_maps_sql().' p WHERE '.stats_scope(true);
    $args = [];
    if ($find !== '') { $from .= ' AND p.name LIKE ?'; $args[] = like($find); }
    $total = (int)val('SELECT COUNT(DISTINCT BINARY LOWER(p.name))'.$from,$args);
    [$off,$pages,$n,$per] = paging($total,get_int('mp',1));
    $columns = network_map_columns();
    $order = table_order($columns);
    $params = ['p'=>$page,'q'=>$find,'order'=>order_param($order)];
    $by = table_order_sql($order,$columns,'secs DESC, p.name');
    $servers=array_keys(selected_servers());
    $groupKey='BINARY LOWER(p.name)';
    if (isset($order['rating'])) {
        // One row per origin keeps a server's votes independent of its map ID history.
        $originStats='SELECT p.server_id,MIN(p.name) name,SUM(p.plays) plays,SUM(p.playtime_sec) secs'.$from." GROUP BY p.server_id,$groupKey";
        $join=map_rating_sort_join('p','name',$servers);
        $combined="SELECT MIN(p.name) name,SUM(p.plays) plays,SUM(p.secs) secs,GROUP_CONCAT(p.server_id ORDER BY p.server_id) origins,
            SUM(score_sum)/NULLIF(SUM(vote_count),0) AS rating_steps FROM ($originStats) p $join GROUP BY $groupKey";
    } else {
        $combined='SELECT MIN(p.name) name,SUM(p.plays) plays,SUM(p.playtime_sec) secs,GROUP_CONCAT(DISTINCT p.server_id ORDER BY p.server_id) origins'
            .$from." GROUP BY $groupKey";
    }
    $maps=rows("SELECT * FROM ($combined) p ORDER BY $by LIMIT ?,?",array_merge($args,[$off,$per]));
    $rated=isset($columns['rating']);
    $scores=$rated ? map_list_scores($maps,'name',$servers) : [];
    $singleOrigin=[];
    foreach ($maps as $r) {
        if (!str_contains($r['origins'],',')) $singleOrigin[(int)$r['origins']][]=$r['name'];
    }
    $mine=$rated && $singleOrigin ? rating_map_votes_by_server($singleOrigin) : [];
    echo '<section class="card" id="maps">';
    if ($page !== 'maps') echo '<h2>'.site_icon('maps') . h(t('nav_maps')).'</h2>';
    if ($maps) {
        echo '<div class="scroll"><table class="list"><thead><tr>'.order_header('map',t('map'),$order,$params,'','maps')
            .($rated ? order_header('rating',t('network_map_rating'),$order,$params,'','maps') : '')
            .'<th>'.h(t('network_servers')).'</th>'.order_header('plays',t('matches'),$order,$params,'','maps')
            .order_header('time',t('play_time'),$order,$params,'','maps').'</tr></thead><tbody>';
        foreach ($maps as $r) {
            $origins=array_map('intval',explode(',',$r['origins']));
            echo '<tr><td>'.map_cell($r['name'],'xs',$origins[0]).'</td>'
                .($rated ? '<td class="map-score">'.map_list_stars($scores,$r['name'],$origins,count($origins)===1 ? ($mine[$origins[0]] ?? []) : []).'</td>' : '').'<td>';
            foreach ($origins as $sid) {
                echo '<a class="chip" href="'.h(url(['s'=>$sid,'p'=>'map','map'=>$r['name']])).'">'.h(cfg('servers')[(int)$sid]).'</a> ';
            }
            echo '</td><td>'.fmt_num($r['plays']).'</td><td>'.h(fmt_hours($r['secs'])).'</td></tr>';
        }
        echo '</tbody></table></div>'.pager($n,$pages,$params,'maps','mp');
    } else echo '<p class="dim">'.h(t('none_yet')).'</p>';
    echo '</section>';
}

function network_runs(string $page, string $find): void
{
    if (!climb_ready()) return;
    $from = ' FROM zs_climb_runs p WHERE '.stats_scope(true);
    $args = [];
    if ($find !== '') {
        $from .= ' AND (p.map_name LIKE ? OR p.player_name LIKE ? OR p.run_id=?)';
        $args = [like($find),like($find),preg_match('/^#?(\d{1,9})$/D',$find,$m) ? (int)$m[1] : -1];
    }
    $total = (int)val('SELECT COUNT(*)'.$from,$args);
    [$off,$pages,$n,$per] = paging($total,$page==='home' ? 1 : get_int('rp',1),$page==='home' ? 8 : 0);
    $columns=['map'=>'map_name','player'=>'player_name','time'=>'ms','views'=>'views','date'=>'run_date','server'=>'server_id'];
    $order=table_order($columns,'rorder');
    $params=['p'=>$page,'q'=>$find,'order'=>order_param(table_order(network_map_columns())),'mp'=>get_int('mp',1)];
    $runs = rows('SELECT '.run_views_sql().',server_id,run_id,map_name,climb_mode,ms,status,decided_at,decided_by,player_name,run_date'.$from
        .' ORDER BY '.table_order_sql($order,$columns,'run_date DESC,server_id,run_id DESC').' LIMIT ?,?',array_merge($args,[$off,$per]));
    echo '<section class="card" id="runs">';
    echo '<h2>'.site_icon('history') . h(t('last_runs')).'</h2>';
    if ($runs) {
        $ratings=run_list_scores($runs);
        echo '<div class="scroll"><table class="list"><thead><tr>';
        foreach (['server'=>'nav_server','map'=>'map','player'=>'player','time'=>'time','views'=>'run_views','date'=>'date'] as $key=>$label)
            echo order_header($key,t($label),$order,$params,'','runs','rorder');
        echo '<th>'.h(t('stars_run')).'</th></tr></thead><tbody>';
        foreach ($runs as $r) {
            $sid=(int)$r['server_id'];
            echo '<tr><td>'.h(cfg('servers')[$sid]).'</td><td>'.map_cell($r['map_name'],'xs',$sid,null,true,'<span class="mode">'.h(mode_name($r['climb_mode'])).'</span>').'</td><td>'.h($r['player_name']).'</td><td><a href="'.h(url(['s'=>$sid,'p'=>'run','run'=>$r['run_id']])).'">'.h(fmt_ms($r['ms'])).'</a> '
                .($r['status']==='approved' ? '' : run_status_badge($r)).'</td><td>'.fmt_num($r['views']).'</td><td>'.h(fmt_date($r['run_date'])).'</td><td>'.run_list_stars($r,$ratings).'</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($page !== 'home') echo pager($n,$pages,$params+['rorder'=>order_param($order)],'runs','rp')
            .'<p><a href="'.h(url(['p'=>'recent','q'=>$find])).'">'.h(t('all_runs')).' &rarr;</a></p>';
        elseif ($pages>1) echo '<p><a href="'.h(url(['p'=>'recent'])).'">'.h(t('all_runs')).'</a></p>';
    } else echo '<p class="dim">'.h(t('none_yet')).'</p>';
    echo '</section>';
}

function network_player(): void
{
    $sid=get_int('origin');
    $id=get_int('id');
    $key=stats_account_key();
    $source = isset(selected_servers()[$sid]) && has_table('zs_players')
        ? row("SELECT p.name,$key AS identity_key FROM zs_players p WHERE p.server_id=? AND p.profile_id=?",[$sid,$id]) : null;
    if (!$source) { page_error(404,t('no_player')); return; }
    $climbTime = has_column('zs_players','data') ? "JSON_EXTRACT(IF(JSON_VALID(p.data),p.data,'{}'),'$.climb_sec')" : 'NULL';
    $metric = get_str('stat',32);
    if (!in_array($metric,array_merge(...array_values(STAT_GROUPS)),true)
        || (STAT_DEFS[$metric][0] === 'j' && !has_column('zs_players','data'))) $metric='';
    $where = ' FROM zs_players p WHERE '.stats_scope(true)." AND $key=?";
    $field = $metric === '' ? '' : ','.stat_sql($metric).' AS metric';
    $members = rows('SELECT p.server_id,p.profile_id,p.name,p.playtime_sec,p.kills,p.deaths,p.caps,p.last_seen,'.$climbTime.' AS climb_sec'.$field
        .$where.' ORDER BY p.server_id,p.profile_id',[$source['identity_key']]);
    // the parts the members of these profiles hide from this visitor, as on the profile of each
    // server (the member and the admins see them, with the note): the activity (online now, the play time and the time
    // climbed), the statistics (the figures and the table of one of them), the Climb (the podium and the time climbed)
    $hide = $hidden = [];
    foreach ($members as $member) {
        [$memberHide, $memberHidden] = community_profile_hidden((int)$member['server_id'],(int)$member['profile_id']);
        $hide += $memberHide;
        $hidden += $memberHidden;
    }
    page_head($source['name'],'players');
    echo '<h1>'.h($source['name']).'</h1>';
    if (!isset($hide['activity'])) echo player_presence($sid,$id,array_keys(selected_servers()));
    player_hidden_note($hide,$hidden);
    $tiles = [];
    $climb = [];
    $combat = false;
    foreach ($members as $member) {
        $s=(int)$member['server_id'];
        $mode=selected_servers()[$s]['mode'];
        if (in_array($mode,['climb','mixed'],true)) $climb[$s][]=(int)$member['profile_id'];
        if ($mode!=='climb') $combat=true;
    }
    if ($climb && !isset($hide['climb']) && !isset($hide['activity'])) {
        $seconds=array_filter(array_column($members,'climb_sec'),'is_numeric');
        $tiles[t('time_climbed')] = $seconds ? fmt_hours(array_sum($seconds)) : '–';
    }
    if ($combat && !isset($hide['stats'])) {
        if (!isset($hide['activity'])) $tiles[t('play_time')] = fmt_hours(array_sum(array_column($members,'playtime_sec')));
        $kills=array_sum(array_column($members,'kills'));
        $deaths=array_sum(array_column($members,'deaths'));
        $tiles += [t('st_kills')=>fmt_num($kills),t('st_deaths')=>fmt_num($deaths),t('st_kd')=>stat_fmt('kd',$deaths ? $kills/$deaths : $kills),t('st_caps')=>fmt_num(array_sum(array_column($members,'caps')))];
    }
    if ($tiles) echo stat_tiles($tiles);
    // one figure over the servers: a part of the statistics (a figure of the activity goes with the activity too)
    if (isset($hide['stats']) || (isset($hide['activity']) && in_array($metric,ACTIVITY_KEYS,true))
        || (isset($hide['climb']) && in_array($metric,STAT_CARDS['climb'],true))) $metric='';
    if ($metric !== '') {
        $value = val('SELECT '.stat_sql_all($metric).$where,[$source['identity_key']]);
        echo '<section class="card" id="network-stat" tabindex="-1"><h2>'.h(t('st_'.$metric)).' · '.h(stat_fmt($metric,$value)).'</h2>'
            .'<div class="scroll"><table class="list sortable"><thead><tr><th>'.h(t('nav_server')).'</th><th>'.h(t('player')).'</th><th class="r">'.h(t('st_'.$metric)).'</th></tr></thead><tbody>';
        foreach ($members as $member) {
            $s=(int)$member['server_id'];
            echo '<tr><td>'.h(cfg('servers')[$s]).'</td><td><a href="'.h(url(['s'=>$s,'p'=>'player','id'=>$member['profile_id']])).'">'.h($member['name']).'</a></td><td class="r" data-v="'.(float)$member['metric'].'">'.h(stat_fmt($metric,$member['metric'])).'</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }
    // one player, a profile on each server: every server keeps its own statistics and numbers its profiles itself
    $activity = !isset($hide['activity']);
    $figures = !isset($hide['stats']) && $combat;
    echo '<section class="card" id="profiles"><h2>'.site_icon('server') . h(t('player_profiles')).'</h2><p class="dim small">'.h(t('player_profiles_help')).'</p>'
        .'<div class="scroll"><table class="list"><thead><tr><th>'.h(t('nav_server')).'</th><th>'.h(t('player_profile')).'</th>'
        .($activity ? '<th class="r">'.h(t('play_time')).'</th>' : '').($figures ? '<th class="r">'.h(t('st_kills')).'</th><th class="r">'.h(t('st_deaths')).'</th>' : '')
        .($activity ? '<th class="r">'.h(t('last_seen')).'</th>' : '').'</tr></thead><tbody>';
    foreach ($members as $member) {
        $s=(int)$member['server_id'];
        $fights=selected_servers()[$s]['mode']!=='climb';
        echo '<tr><td>'.h(cfg('servers')[$s]).'</td><td><a href="'.h(url(['s'=>$s,'p'=>'player','id'=>$member['profile_id']])).'">'.h($member['name']).'</a> <span class="dim">#'.(int)$member['profile_id'].'</span></td>'
            .($activity ? '<td class="r">'.h(fmt_hours($member['playtime_sec'])).'</td>' : '')
            .($figures ? '<td class="r">'.($fights ? fmt_num($member['kills']) : '–').'</td><td class="r">'.($fights ? fmt_num($member['deaths']) : '–').'</td>' : '')
            .($activity ? '<td class="r dim">'.h(fmt_date($member['last_seen'],false)).'</td>' : '').'</tr>';
    }
    echo '</tbody></table></div></section>';
    if ($climb && climb_ready() && !isset($hide['climb'])) player_podium($climb,['p'=>'player','origin'=>$sid,'id'=>$id]);
    page_foot();
}

function network_weapons(): void
{
    $combat = array_filter(selected_servers(),static fn($s)=>$s['mode'] !== 'climb');
    if (!$combat) { page_error(404,t('not_found')); return; }
    page_head(t('nav_weapons'),'weapons');
    echo '<h1>'.h(t('nav_weapons')).'</h1>';
    $totals = $duels = [];
    $columns=['kills'=>'st_kills','deaths'=>'st_deaths','shots'=>'st_shots','hits'=>'st_hits','headshots'=>'st_headshots','damage'=>'damage','picks'=>'picks'];
    if (has_column('zs_server','data')) {
        $ids=array_map('intval',array_keys($combat));
        $query=q("SELECT JSON_EXTRACT(data,'$.weapons'), JSON_EXTRACT(data,'$.matchups') FROM zs_server WHERE server_id IN (".implode(',',$ids).') AND JSON_VALID(data)');
        while (($result=$query->fetch(PDO::FETCH_NUM)) !== false) {
            array_push($duels,...array_values((array)json_decode($result[1] ?? '[]',true)));
            foreach ((array)json_decode($result[0] ?? '[]',true) as $weapon) {
                $key=$weapon['key'] ?? '';
                if ($key==='') continue;
                $totals[$key] ??= array_fill_keys(array_keys($columns),0);
                foreach ($columns as $col=>$_) $totals[$key][$col]+=(int)($weapon[$col] ?? 0);
            }
        }
    }
    uasort($totals,static fn($a,$b)=>($b['kills']<=>$a['kills']) ?: ($b['shots']<=>$a['shots']));
    if ($totals) {
        echo '<section class="card scroll"><table class="list sortable"><thead><tr><th>'.h(t('weapon')).'</th>';
        foreach ($columns as $label) echo '<th class="r">'.h(t($label)).'</th>';
        echo '<th class="r">'.h(t('st_acc')).'</th></tr></thead><tbody>';
        foreach ($totals as $key=>$weapon) {
            echo '<tr><td>'.h(WEAPON_NAMES[$key] ?? $key).'</td>';
            foreach ($columns as $col=>$_) echo '<td class="r" data-v="'.$weapon[$col].'">'.fmt_num($weapon[$col]).'</td>';
            echo '<td class="r">'.($weapon['shots'] ? fmt_num(100*$weapon['hits']/$weapon['shots'],1).'%' : '–').'</td></tr>';
        }
        echo '</tbody></table></section>';
    } else echo '<p class="dim">'.h(t('none_yet')).'</p>';
    $grid = duel_grid($duels);
    if ($grid !== '') echo '<section class="card flush" id="duels"><h2 class="pad">'.site_icon('teams').h(t('duels_title')).'</h2>'.$grid.'</section>';
    echo '<div class="filters">';
    foreach ($combat as $s=>$server) echo '<a class="chip" href="'.h(url(['s'=>$s,'p'=>'weapons'])).'">'.h($server['name']).'</a>';
    echo '</div>';
    page_foot();
}
