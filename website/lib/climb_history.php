<?php
declare(strict_types=1);

// One number per finish route of a map, the same in the record history and in the finish times: 1 for
// the route run first, then in the order the routes appeared, so a route keeps its number while runs
// come in. Runs without a route ID (legacy, mixed) get no number. $extra: routes only the finish times
// know, with the time of their first finish.
function route_numbers(string $map, string $mode, array $extra = []): array
{
    static $known = [];
    $key = $map . "\0" . $mode;
    if (!isset($known[$key])) {
        $known[$key] = has_column('zs_climb_runs', 'route_id') ? array_column(rows("SELECT route_id route, MIN(run_date) since FROM zs_climb_runs"
            . " WHERE server_id=? AND map_name=? AND climb_mode=? AND route_id<>'' AND route_id<>'mixed' GROUP BY route_id",
            [server_id(), $map, $mode]), 'since', 'route') : [];
    }
    $since = $known[$key];
    foreach ($extra as $route => $first) {
        if (!isset($since[$route]) && $route !== 'legacy' && $route !== 'mixed') $since[$route] = (string) $first;
    }
    asort($since, SORT_STRING);
    $numbers = [];
    foreach (array_keys($since) as $i => $route) $numbers[(string) $route] = $i + 1;
    return $numbers;
}

// The records of a route in the order they were set: each run faster than every run before it ($where: " FROM
// zs_climb_runs WHERE ..."). 7.7.0 (audit WWW-03): the database picks them with a window over the runs in their order,
// so a page of the history no longer brings every approved run of the route to PHP, only its records.
function climb_record_ids(string $where, array $args): array
{
    $runs = q('SELECT run_id FROM (SELECT run_id, ticks, run_date, MIN(ticks) OVER (ORDER BY run_date, run_id'
        . ' ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) best_before' . $where . ') h'
        . ' WHERE best_before IS NULL OR ticks < best_before ORDER BY run_date, run_id', $args);
    $records = [];
    while ($r = $runs->fetch()) $records[] = (int) $r['run_id'];
    return $records;
}

function map_climb_history(string $map, string $mode): void
{
    $args = [server_id(), $map, $mode];
    $where = " FROM zs_climb_runs WHERE server_id=? AND map_name=? AND climb_mode=? AND status='approved' AND ticks>0";
    $routes = [];
    if (has_column('zs_climb_runs','route_id')) {
        $ranges = rows("SELECT COALESCE(NULLIF(route_id,''),'legacy') route, MIN(run_date) since, MAX(run_date) last_run"
            .$where.' GROUP BY route ORDER BY last_run DESC, route', $args);
        $routes = array_column($ranges,null,'route');
    }
    $requested = get_str('wrroute',32);
    $versioned = array_diff_key($routes,['legacy'=>true,'mixed'=>true]);
    $route = isset($routes[$requested]) ? $requested : (array_key_first($versioned) ?? array_key_first($routes));
    $runArgs = $args;
    if ($route === 'legacy') $where .= " AND (route_id IS NULL OR route_id='')";
    elseif ($route !== null) { $where .= ' AND route_id=?'; $runArgs[] = $route; }
    // Only the record IDs come back; names and dates are needed for one page.
    $records = climb_record_ids($where, $runArgs);
    [$off,$pages,$page,$per] = paging(count($records),get_int('wrpage',1),20);
    $end = count($records)-$off;
    $ids = array_slice($records,max(0,$end-$per),min($per,$end));
    $changes = $ids ? rows('SELECT run_id,ticks,account_id,player_name,run_date FROM zs_climb_runs WHERE server_id=? AND run_id IN ('
        .implode(',',array_fill(0,count($ids),'?')).') ORDER BY run_date,run_id',array_merge([server_id()],$ids)) : [];
    echo '<section class="card" id="history"><h2>' . h(t('wr_history', mode_name($mode))) . '</h2>';
    if (count($routes)>1) {
        echo '<form class="filters" method="get" action="'.h(base_path().'index.php#history').'">';
        foreach (['s'=>server_id(),'p'=>'map','map'=>$map,'mode'=>$mode,'history'=>1,'route'=>get_str('route',32)] as $key=>$value) {
            if ($value!=='') echo '<input type="hidden" name="'.$key.'" value="'.h($value).'">';
        }
        echo '<label>'.h(t('finish_route')).' <select name="wrroute">';
        $numbers=route_numbers($map,$mode,array_column($routes,'since','route'));
        foreach ($routes as $id=>$range) {
            $label = $id==='legacy' ? t('wr_legacy') : ($id==='mixed' ? t('wr_mixed') :
                t('finish_route_option',$numbers[(string)$id] ?? 0,fmt_date($range['since'],false),fmt_date($range['last_run'],false)));
            echo '<option value="'.h($id).'"'.($id===$route?' selected':'').'>'.h($label).'</option>';
        }
        echo '</select></label><button>'.h(t('finish_show')).'</button></form>';
    }
    if (!$changes) {
        echo '<p>' . h(t('none_yet')) . '</p>';
    } else {
        if ($route === null || $route === 'legacy' || $route === 'mixed') {
            echo '<p class="dim">'.h(t('wr_unverified')).'</p>';
        } else {
            echo wr_trend_chart($changes);
        }
        echo '<ol>';
        foreach (array_reverse($changes) as $r) {
            $runner = (int)$r['account_id'] > 0 ? player_link((int)$r['account_id'],$r['player_name']) : h($r['player_name']);
            echo '<li>' . run_link((int) $r['run_id'], fmt_ticks($r['ticks'])) . ' · ' . $runner . ' · ' . h(fmt_date($r['run_date'])) . '</li>';
        }
        echo '</ol>'.pager($page,$pages,['p'=>'map','map'=>$map,'mode'=>$mode,'history'=>1,
            'wrroute'=>$route,'route'=>get_str('route',32)],'history','wrpage');
    }
    if ($mode !== 'coop') {
        // One approved PB per account, including the earlier approved PB behind a pending result.
        $where = ' FROM zs_climb_times WHERE server_id = ? AND map_name = ? AND climb_mode = ? AND approved_ticks > 0';
        $range = row('SELECT COUNT(*) n, MIN(approved_ticks) lo, MAX(approved_ticks) hi' . $where, $args);
        if ((int) $range['n'] > 0) {
            $lo = (int) $range['lo'];
            $hi = (int) $range['hi'];
            $width = max(1, (int) ceil(($hi - $lo + 1) / 8));
            $bins = rows('SELECT FLOOR((approved_ticks - ?) / ?) bucket, COUNT(*) n' . $where . ' GROUP BY bucket ORDER BY bucket', array_merge([$lo, $width], $args));
            echo '<h3>' . h(t('pb_histogram', (int) $range['n'])) . '</h3><div class="bars">';
            $peak = (int) max(array_column($bins, 'n'));
            foreach ($bins as $bin) {
                $start = $lo + $width * (int) $bin['bucket'];
                $end = min($hi, $start + $width - 1);
                echo '<div class="bar-row pb-bin"><span>' . h(fmt_ticks($start) . ($end > $start ? ' – '.fmt_ticks($end) : '')) . '</span>'
                    . bar_svg((int) $bin['n'], $peak) . '<span>' . (int) $bin['n'] . '</span></div>';
            }
            echo '</div>';
        }
    }
    echo '</section>';
}

// Horizontal spacing represents successive records. The accessible list below links to each run.
function wr_trend_chart(array $changes): string
{
    $count = count($changes);
    if ($count < 2) return '';
    $first = (int)$changes[0]['ticks'];
    $last = (int)$changes[$count-1]['ticks'];
    $points = $dots = [];
    foreach ($changes as $i=>$run) {
        $x = 8 + (int)round(464*$i/($count-1));
        $y = 8 + (int)round(90*($first-$run['ticks'])/max(1,$first-$last));
        $points[] = "$x,$y";
        $dots[] = '<circle cx="'.$x.'" cy="'.$y.'" r="3"><title>'.h('#'.$run['run_id'].' · '.fmt_ticks($run['ticks']).' · '.$run['player_name']).'</title></circle>';
    }
    return '<figure class="wr-trend"><figcaption>'.h(t('wr_trend')).'</figcaption><div class="wr-plot">'
        .'<div class="wr-scale"><span>'.h(fmt_ticks($first)).'</span><span>'.h(fmt_ticks($last)).'</span></div>'
        .'<svg viewBox="0 0 480 106" preserveAspectRatio="none" role="img" aria-label="'.h(t('wr_points',$count)).'">'
        .'<path class="guide" d="M8 8H472 M8 98H472"/><polyline points="'.implode(' ',$points).'"/>'.implode('',$dots).'</svg></div>'
        .'<div class="wr-dates"><span>'.h(fmt_date($changes[0]['run_date'],false)).'</span><span>'.h(fmt_date($changes[$count-1]['run_date'],false)).'</span></div></figure>';
}

function run_split_chart(array $run, array $record, bool $sameRoute): void
{
    $splits = array_map('intval', explode(',', (string)$run['splits']));
    if (!array_filter($splits, static fn($ticks) => $ticks > 0)) return;
    $compare = $sameRoute && (int)$record['best_run'] > 0 && (int)$record['best_run'] !== (int)$run['run_id'];
    $ref = array_map('intval', explode(',', (string)$record['splits']));
    $lines = [];
    foreach ($splits as $i=>$ticks) {
        // Missing checkpoints retain their original indices in both recordings.
        if ($ticks > 0) $lines[] = [(string)($i+1), $ticks, $compare && ($ref[$i] ?? 0)>0 ? $ticks-$ref[$i] : null];
    }
    if ($compare && $run['ticks'] > 0) $lines[] = [t('split_finish'), (int)$run['ticks'], $run['ticks']-$record['best_ticks']];
    $peak = 1;
    foreach ($lines as [,,$gap]) if ($gap !== null) $peak = max($peak,abs($gap));
    echo '<section class="card run-splits"><h2>'.h(t('splits')).'</h2>';
    if ($compare) {
        echo '<p>'.h(t('split_chart')).' · '.run_link((int)$record['best_run'],'WR #'.$record['best_run']).'</p>'
            .'<p class="dim">'.h(t('split_legend')).'</p>';
    } elseif (!$sameRoute && (int)$record['best_run'] !== (int)$run['run_id']) {
        echo '<p class="dim">'.h(t('split_route_gap')).'</p>';
    }
    echo '<table class="list"><thead><tr><th>'.h(t('checkpoint')).'</th><th class="r">'.h(t('time')).'</th>';
    if ($compare) echo '<th class="r" colspan="2">'.h(t('vs_record')).' (s)</th>';
    echo '</tr></thead><tbody>';
    foreach ($lines as [$label,$ticks,$gap]) {
        echo '<tr><td>'.h($label).'</td><td class="r mono">'.h(fmt_ticks($ticks)).'</td>';
        if ($compare) {
            $width = $gap ? max(1,(int)round(49*abs($gap)/$peak)) : 0;
            $style = $gap < 0 ? 'fast' : ($gap > 0 ? 'slow' : '');
            $value = $gap === null ? '–' : (($gap < 0 ? '−' : ($gap > 0 ? '+' : '')).number_format(ticks_ms(abs($gap))/1000,3,'.',''));
            echo '<td class="gap-plot">';
            if ($gap !== null) echo '<svg viewBox="0 0 100 12" preserveAspectRatio="none" aria-hidden="true"><path d="M50 0V12"/>'
                .'<rect class="'.$style.'" x="'.($gap < 0 ? 50-$width : 50).'" y="3" width="'.$width.'" height="6"/></svg>';
            echo '</td><td class="r mono '.$style.'">'.h($value).'</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></section>';
}

function map_finish_histogram(string $map, string $mode, ?string $json): void
{
    $data = json_decode($json ?? '', true);
    $edges = $data['upper_ticks'] ?? [];
    $series = [];
    $modeId = ['pure' => 0, 'save' => 1, 'coop' => 2][$mode] ?? -1;
    $previous = 0;
    foreach (is_array($edges) ? $edges : [] as $edge) {
        if (!is_int($edge) || $edge <= $previous) {
            $edges = [];
            break;
        }
        $previous = $edge;
    }
    if (is_array($edges) && $edges && is_array($data['series'] ?? null)) {
        foreach ($data['series'] as $r) {
            if (($r['mode'] ?? null) !== $modeId || !is_string($r['route'] ?? null)
                || !preg_match('/^[A-F0-9]{16}-[A-F0-9]{8}$/D', $r['route'])
                || !is_array($r['bins'] ?? null) || count($r['bins']) !== count($edges) + 1
                || !is_string($r['since'] ?? null) || !is_string($r['last'] ?? null)) continue;
            foreach ($r['bins'] as $count) {
                if (!is_int($count) || $count < 0) continue 2;
            }
            $r['total'] = array_sum($r['bins']);
            if ($r['total'] > 0) $series[$r['route']] = $r;
        }
    }

    echo '<section class="card" id="finish-times"><h2>' . h(t('finish_dist', mode_name($mode))) . '</h2>';
    if (!$series) {
        echo '<p>' . h(t($json === null ? 'finish_dist_unavailable' : 'finish_dist_empty')) . '</p></section>';
        return;
    }
    uasort($series, static function ($a, $b) { return strcmp($b['last'], $a['last']); });
    $route = get_str('route', 32);
    $current = $series[$route] ?? reset($series);
    if (count($series) > 1) {
        echo '<form class="filters" method="get" action="' . h(base_path() . 'index.php#finish-times') . '">';
        foreach (['p' => 'map', 's' => server_id(), 'map' => $map, 'mode' => $mode, 'history' => 1] as $k => $v) {
            echo '<input type="hidden" name="' . $k . '" value="' . h((string) $v) . '">';
        }
        if (get_str('wrroute',32)!=='') echo '<input type="hidden" name="wrroute" value="'.h(get_str('wrroute',32)).'">';
        echo '<label>' . h(t('finish_route')) . ' <select name="route">';
        $numbers = route_numbers($map, $mode, array_column($series, 'since', 'route'));
        foreach ($series as $key => $r) {
            echo '<option value="' . h($key) . '"' . ($key === $current['route'] ? ' selected' : '') . '>'
                . h(t('finish_route_option', $numbers[(string) $key] ?? 0, fmt_date($r['since'], false), fmt_date($r['last'], false))) . '</option>';
        }
        echo '</select></label> <button type="submit">' . h(t('finish_show')) . '</button></form>';
    }
    echo '<p>' . h(t('finish_sample', $current['total'], fmt_date($current['since'], false))) . '</p>';
    if (empty($current['known'])) echo '<p class="muted">' . h(t('finish_unknown_route')) . '</p>';
    echo '<div class="bars">';
    $peak = max($current['bins']);
    foreach ($current['bins'] as $i => $count) {
        if ($count === 0) continue;
        $lo = $i > 0 ? fmt_ticks($edges[$i - 1]) : '';
        $label = isset($edges[$i]) ? ($lo === '' ? '< ' : $lo . ' – < ') . fmt_ticks($edges[$i]) : '≥ ' . $lo;
        echo '<div class="bar-row pb-bin"><span>' . h($label) . '</span>' . bar_svg($count, $peak)
            . '<span>' . h(fmt_num($count)) . '</span></div>';
    }
    echo '</div></section>';
}

// The saved runs of the signed-in player (player account) on a map in a mode, the fastest first, like
// !topmeall in the game; '' for a visitor or a player without a profile on this server.
function my_map_times(string $map, string $mode): string
{
    $user = player_current();
    if ($user === null) return '';
    $sid = server_id();
    $ids = [];
    foreach ($user['profiles'] as $p) if ((int) $p['server_id'] === $sid) $ids[] = (int) $p['profile_id'];
    if (!$ids) return '';
    $args = [$sid, $map, $mode];
    $members = [];
    foreach (array_unique($ids) as $id) $members[] = run_member_filter($id, $args, $sid);
    $from = ' FROM zs_climb_runs WHERE server_id = ? AND map_name = ? AND climb_mode = ? '
        . "AND status <> 'rejected' AND ticks > 0 AND (" . implode(' OR ', $members) . ')';
    $summary = row('SELECT COUNT(*) AS total, MIN(ms) AS best' . $from, $args);
    $html = '<section class="card my-times" id="my-times"><h2>' . site_icon('account') . h(t('my_times')) . ' <span class="mode">' . h(mode_name($mode)) . '</span></h2>';
    if (!$summary['total']) return $html . '<p class="dim">' . h(t('my_times_none')) . '</p></section>';
    [$off, $pages, $page, $per] = paging((int) $summary['total'], get_int('mypg', 1));
    $runs = rows('SELECT run_id, ms, run_date, status, flag_bits' . $from . " ORDER BY ticks, run_id LIMIT $per OFFSET $off", $args);
    $best = (int) $summary['best'];
    $html .= '<div class="scroll"><table class="list compact"><thead><tr><th>#</th><th class="r">' . h(t('time')) . '</th><th class="r">' . h(t('gap'))
        . '</th><th>' . h(t('marks')) . '</th><th class="r">' . h(t('date')) . '</th></tr></thead><tbody>';
    foreach ($runs as $i => $r) {
        $html .= '<tr' . ($off + $i === 0 ? ' class="best"' : '') . '><td class="pos">' . ($off + $i + 1) . '</td><td class="r mono">' . run_link((int) $r['run_id'], fmt_ms($r['ms']))
            . '</td><td class="r mono dim">' . h(fmt_gap((int) $r['ms'] - $best)) . '</td><td>'
            . flag_badges((int) $r['flag_bits'], $r['status'], run_record_now($sid, $r + ['map_name' => $map, 'climb_mode' => $mode]))
            . '</td><td class="r dim nowrap">' . h(fmt_date($r['run_date'])) . '</td></tr>';
    }
    $params = ['p'=>'map', 'map'=>$map, 'mode'=>$mode, 'history'=>get_int('history') ?: null,
        'q'=>get_str('q',40), 'order'=>get_str('order',320), 'page'=>get_int('page',1)];
    return $html . '</tbody></table></div>' . pager($page, $pages, $params, 'my-times', 'mypg') . '</section>';
}
