<?php
// What several pages show of climb runs: the replay and the demo of one, the tabs of the modes, the finishes of a player,
// the table of runs.
declare(strict_types=1);

function no_climb_note(): string
{
    return '<section class="card"><p>' . public_note('no_climb_tables', 'no_climb_tables_admin') . '</p></section>';
}

// is the replay of the run in zs_climb_replays
function has_replay(int $run): bool
{
    if ($run <= 0 || !has_table('zs_climb_replays')) {
        return false;
    }
    return val('SELECT 1 FROM zs_climb_replays WHERE server_id = ? AND run_id = ? AND bytes > 0', [server_id(), $run]) !== null;
}

// is the run's own demo (cut by the server's script out of its demo of the map) in zs_climb_demos
function has_demo(int $run): bool
{
    if ($run <= 0 || !has_table('zs_climb_demos')) {
        return false;
    }
    static $matches = [];
    $sid = server_id();
    if (isset($matches[$sid][$run])) return $matches[$sid][$run];
    // The check reads up to 128 KB of the demo. Its answer only changes with the demo (its size) or the
    // run's map, so APCu keeps it for an hour once the small row says the demo is still the same.
    $meta = row('SELECT d.bytes, d.updated_at, u.map_name FROM zs_climb_demos d JOIN zs_climb_runs u USING (server_id, run_id) '
        . 'WHERE d.server_id = ? AND d.run_id = ? AND d.bytes > 0', [$sid, $run]);
    if ($meta === null) return $matches[$sid][$run] = false;
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    $db = cfg('db', []);
    $key = 'zitrostats.demo.' . hash('sha256', serialize([ZS_ROOT, $db['host'] ?? '', $db['port'] ?? 3306, $db['name'] ?? '', $sid, $run, $meta['updated_at'], (int) $meta['bytes'], $meta['map_name']]));
    if ($apcu) {
        $hit = apcu_fetch($key, $found);
        if ($found) return $matches[$sid][$run] = (bool) $hit;
    }
    $header = val('SELECT LEFT(data, 131076) FROM zs_climb_demos WHERE server_id = ? AND run_id = ?', [$sid, $run]);
    $ok = $header !== null && run_sdm_matches((string) $header, $meta['map_name']);
    if ($apcu) apcu_store($key, $ok, 3600);
    return $matches[$sid][$run] = $ok;
}

function play_track_meta(int $run): array
{
    static $dates=[];
    $dates[$run] ??= val('SELECT run_date FROM zs_climb_runs WHERE server_id=? AND run_id=?',[server_id(),$run]);
    return ['viewUrl'=>url(['p'=>'api','f'=>'runview']),'date'=>$dates[$run]];
}

function demo_track(int $run, string $label, string $color): array
{
    return ['url' => url(['p' => 'api', 'f' => 'demo', 'run' => $run, 'v' => 2]), 'label' => $label, 'color' => $color, 'run' => $run]+play_track_meta($run);
}

// the link that downloads a run's demo (it plays in the game)
function demo_link(int $run): string
{
    return '<a class="btn small" title="'.h(t('demo_download_hint')).'" href="' . h(url(['p' => 'api', 'f' => 'demo', 'run' => $run, 'dl' => 1, 'v' => 2])) . '">'
        . site_icon('download') . h(t('demo_download')) . '</a>';
}

function replay_track(int $run, string $label, string $color, bool $pending = false): array
{
    $track = ['url' => url(['p' => 'api', 'f' => 'replay', 'run' => $run]), 'label' => $label, 'color' => $color, 'run' => $run]+play_track_meta($run);
    if (has_demo($run) || ($pending && has_table('zs_climb_demos'))) {
        $track['worldDemo'] = demo_track($run, $label, $color)['url'];
        $track['pending'] = $pending;
    }
    return $track;
}

function run_row(int $run): ?array
{
    return row('SELECT p.*,'.run_views_sql().' FROM zs_climb_runs p WHERE server_id = ? AND run_id = ?', [server_id(), $run]);
}

// the run of the record of a map in a mode (0 = none)
function record_run(string $map, string $mode, string $route = ''): array
{
    $hasRoute = has_column('zs_climb_runs','route_id');
    $routeFields = ($hasRoute ? ', route_id' : '') . (has_column('zs_climb_runs','route_zones') ? ', route_zones' : '');
    $args = [server_id(), $map, $mode];
    $filter = '';
    if ($hasRoute && $route !== '' && $route !== 'mixed') {
        $filter = ' AND route_id=?';
        $args[] = $route;
    }
    $r = row("SELECT run_id AS best_run, ticks AS best_ticks, account_id, splits $routeFields FROM zs_climb_runs WHERE server_id = ? AND map_name = ? AND climb_mode = ? "
        . "AND ticks > 0 AND status = 'approved' $filter ORDER BY ticks, run_date, run_id LIMIT 1", $args);
    return $r ?? ['best_run' => 0, 'best_ticks' => 0, 'account_id' => 0, 'splits' => ''];
}

// the tabs of the modes over a list of times; nothing where there is only one
function mode_tabs(array $modes, string $on, array $params): string
{
    if (count($modes) < 2) return '';
    $out = '<div class="tabs">';
    foreach ($modes as $md) {
        $out .= '<a class="tab' . ($md === $on ? ' on' : '') . '" href="' . h(url($params + ['mode' => $md])) . '" title="' . h(t('mode_hint_' . $md)) . '">' . h(mode_name($md)) . '</a>';
    }
    return $out . '</div>';
}

// A COOP run belongs to every participant. Legacy mirrors store the squad in the run itself.
function run_member_filter(int $id, array &$args, ?int $sid = null): string
{
    $sid ??= server_id();
    if (run_members_current($sid)) {
        $args[] = $sid;
        $args[] = $id;
        return 'run_id IN (SELECT run_id FROM zs_climb_run_members WHERE server_id = ? AND account_id = ?)';
    }
    $args[] = $id;
    if (!has_column('zs_climb_runs', 'squad')) {
        return 'account_id = ?';
    }
    $args[] = json_encode(['id' => $id]);
    return "(account_id = ? OR (climb_mode = 'coop' AND JSON_CONTAINS(IF(JSON_VALID(squad), squad, '[]'), ?)))";
}

// Counts use surviving run IDs. The game's finish counters also include attempts without a saved run.
function player_run_counts(int $sid, array $ids, ?string $mode = null): array
{
    if (!$ids) return [];
    $params = [$sid];
    $filter = '';
    if ($mode !== null) { $filter = ' AND r.climb_mode=?'; $params[] = $mode; }
    $slots = implode(',',array_fill(0,count($ids),'?'));
    if (run_members_current($sid)) {
        $from = ' FROM zs_climb_run_members p JOIN zs_climb_runs r ON r.server_id=p.server_id AND r.run_id=p.run_id';
        $account = 'p.account_id';
    } else {
        $on = 'p.profile_id=r.account_id';
        if (has_column('zs_climb_runs','squad')) {
            $on .= " OR (r.climb_mode='coop' AND JSON_CONTAINS(IF(JSON_VALID(r.squad),r.squad,'[]'),JSON_OBJECT('id',p.profile_id)))";
        }
        $from = " FROM zs_players p JOIN zs_climb_runs r ON r.server_id=p.server_id AND ($on)";
        $account = 'p.profile_id';
    }
    return array_column(rows("SELECT $account id, COUNT(*) saved, SUM(r.status='approved') approved".$from
        ." WHERE p.server_id=?".$filter." AND $account IN ($slots) GROUP BY $account",array_merge($params,$ids)),null,'id');
}

// Fetch at most three rows per visible account, including its COOP finishes.
function recent_player_caps(int $sid, array $ids, ?string $mode = null): array
{
    $queries = $args = $caps = [];
    foreach (array_unique($ids) as $id) {
        $args[] = (int)$id;
        $args[] = $sid;
        $where = run_member_filter((int)$id, $args, $sid);
        if ($mode !== null) { $where .= ' AND climb_mode=?'; $args[] = $mode; }
        $queries[] = '(SELECT ? AS member_id,server_id,map_name,run_date,run_id,ms,status FROM zs_climb_runs
            WHERE server_id=? AND '.$where." AND ticks>0 AND status<>'rejected' ORDER BY run_date DESC, run_id DESC LIMIT 3)";
    }
    if (!$queries) return [];
    $sql = 'SELECT * FROM ('.implode(' UNION ALL ', $queries).') caps ORDER BY member_id,run_date DESC,run_id DESC';
    foreach (rows($sql,$args) as $run) $caps[(int)$run['member_id']][] = $run;
    return $caps;
}

function recent_caps_list(array $runs): string
{
    if (!$runs) return '<span class="dim">–</span>';
    $html = '<ol class="recent-caps">';
    foreach ($runs as $r) {
        $sid = (int)$r['server_id'];
        $map = url(['s'=>$sid,'p'=>'map','map'=>$r['map_name']]);
        $run = url(['s'=>$sid,'p'=>'run','run'=>(int)$r['run_id']]);
        $html .= '<li><a href="'.h($map).'">'.h($r['map_name']).'</a><a class="mono" href="'.h($run).'">'.h(fmt_ms($r['ms']))
            .'</a><small>'.h(fmt_date($r['run_date'])).($r['status']==='pending' ? ' '.status_badge('pending') : '').'</small></li>';
    }
    return $html.'</ol>';
}

// Keep the same account grouping and server selection as the combined rankings.
function combined_player_caps(array $players): ?array
{
    // every server with the climb (climb and mixed: SERVER_MODE_GROUPS), as the profile over the
    // servers counts them
    $servers = array_keys(array_filter(selected_servers(),static fn($s)=>in_array($s['mode'],SERVER_MODE_GROUPS['climb'],true)));
    if (!$servers || !has_table('zs_climb_runs')) return null;
    if (!$players) return [];
    $keys = array_column($players,'account_key');
    $slots = implode(',',array_fill(0,count($keys),'?'));
    $key = stats_account_key();
    $profiles = rows("SELECT $key AS account_key,p.server_id,p.profile_id FROM zs_players p
        WHERE p.server_id IN (".implode(',',array_map('intval',$servers)).") AND $key IN ($slots)",$keys);
    $byServer = $result = [];
    foreach ($profiles as $p) $byServer[$p['server_id']][$p['profile_id']] = $p['account_key'];
    foreach ($byServer as $sid=>$accounts) {
        foreach (recent_player_caps((int)$sid,array_keys($accounts)) as $id=>$runs) {
            foreach ($runs as $r) $result[$accounts[$id]][$sid.':'.$r['run_id']] = $r;
        }
    }
    foreach ($result as $key=>$runs) {
        usort($runs, static fn($a,$b)=>[$b['run_date'],(int)$b['server_id'],(int)$b['run_id']] <=> [$a['run_date'],(int)$a['server_id'],(int)$a['run_id']]);
        $result[$key] = array_slice($runs,0,3);
    }
    return $result;
}

const RUN_COLUMNS = ['date'=>'run_date', 'map'=>'map_name', 'player'=>'player_name', 'time'=>'ms',
    'gain'=>'CASE WHEN prev_ticks>0 THEN GREATEST(0, ((CAST(prev_ticks AS SIGNED)*1000+30) DIV 60) - CAST(ms AS SIGNED)) ELSE 0 END',
    'status'=>'status','views'=>'views'];

function runs_table(array $list, array $params = [], array $order = [], string $anchor = ''): void
{
    if (!$list) {
        echo '<p class="dim pad">' . h(t('none_yet')) . '</p>';
        return;
    }
    $network = all_servers_view();
    $servers = $network ? cfg('servers') : [];
    $ratings=run_list_scores($list);
    record_runs_load($list, $network ? null : server_id());
    echo '<div class="scroll"><table class="list stack-sm runs-list"><thead><tr>';
    if ($network) echo '<th>'.h(t('nav_server')).'</th>';
    foreach (['date'=>'date','map'=>'map','player'=>'player','time'=>'time','gain'=>'better_by','views'=>'run_views','rating'=>'stars_run','flags'=>'marks','status'=>'status'] as $key=>$label) {
        $class = in_array($key,['gain','time','views'],true) ? 'r' : '';
        echo $params && isset(RUN_COLUMNS[$key]) ? order_header($key,t($label),$order,$params,$class,$anchor)
            : '<th scope="col" class="'.$class.'">'.h(t($label)).'</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($list as $r) {
        $better = (int) $r['prev_ticks'] > 0 ? ticks_ms($r['prev_ticks']) - (int) $r['ms'] : 0;
        $link = run_link((int) $r['run_id'], fmt_ms($r['ms']));
        if ($network) {
            $origin = (int)$r['server_id'];
            $originLink = static fn(array $to,string $label) => '<a href="'.h(url(['s'=>$origin]+$to)).'">'.h($label).'</a>';
            $map = map_cell($r['map_name'],'xs',$origin,null,true,'<span class="mode">'.h(mode_name($r['climb_mode'])).'</span>');
            $player = $originLink(['p'=>'player','id'=>$r['account_id']],$r['player_name']);
            $link = $originLink(['p'=>'run','run'=>$r['run_id']],fmt_ms($r['ms']));
        } else {
            $map = map_cell($r['map_name'],'xs',null,null,true,'<span class="mode">'.h(mode_name($r['climb_mode'])).'</span>');
            $player = player_link((int)$r['account_id'],$r['player_name']);
        }
        echo '<tr>'.($network ? '<td>'.h($servers[$origin]).'</td>' : '').'<td class="dim nowrap">' . h(fmt_date($r['run_date'])) . '</td><td class="cell-main">' . $map
            . '</td><td>' . $player . '</td><td class="r mono">'
            . $link . '</td><td class="r mono dim">' . ($better > 0 ? '-' . h(number_format($better / 1000, 3)) : '') . '</td><td class="r">'.fmt_num($r['views']).'</td><td>'.run_list_stars($r,$ratings).'</td><td>'
            . flag_badges((int) $r['flag_bits'], $r['status'], run_record_now($network ? (int) $r['server_id'] : server_id(), $r)) . '</td><td>' . run_status_badge($r) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
