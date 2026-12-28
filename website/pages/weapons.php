<?php
// The weapons of a server (?p=weapons).
declare(strict_types=1);

// ?p=weapons: the weapons of the server (as !topweapons), the best players with each, the duels of the weapons
function page_weapons(): void
{
    $sid = server_id();
    page_head(t('nav_weapons'), 'weapons');
    echo '<h1>' . site_icon('weapons') . h(t('nav_weapons')) . '</h1>';
    $snapshot = has_column('zs_server', 'data') ? row(
        "SELECT updated_at, JSON_EXTRACT(data, '$.weapons') weapons, JSON_EXTRACT(data, '$.matchups') matchups
         FROM zs_server WHERE server_id = ? AND JSON_VALID(data)", [$sid]) : null;
    $published = json_decode($snapshot['weapons'] ?? 'null', true);
    $weapons = is_array($published) ? array_values(array_filter($published, 'is_array')) : [];
    if (!$weapons) {
        echo '<section class="card"><h2>' . h(t(is_array($published) ? 'weapons_unused' : 'weapons_unpublished')) . '</h2>';
        if (is_array($published) && !empty($snapshot['updated_at'])) {
            echo '<p class="dim">' . h(t('live_updated')) . ' · ' . h(fmt_date($snapshot['updated_at'])) . '</p>';
        } elseif (!is_array($published) && is_admin()) {
            echo '<p class="dim">' . h(t('weapons_sync_help')) . '</p>';
        }
        echo '</section>';
        page_foot();
        return;
    }
    usort($weapons, function ($a, $b) {
        return ((int) ($b['kills'] ?? 0) <=> (int) ($a['kills'] ?? 0)) ?: ((int) ($b['shots'] ?? 0) <=> (int) ($a['shots'] ?? 0));
    });
    $cols = [['kills', 'st_kills', 'n'], ['deaths', 'st_deaths', 'n'], ['shots', 'st_shots', 'n'], ['hits', 'st_hits', 'n'],
        ['accuracy_pct', 'st_acc', 'pct'], ['headshots', 'st_headshots', 'n'], ['headshot_pct', 'st_hs', 'pct'], ['damage', 'damage', 'n'],
        ['damage_per_min', 'w_dmg_min', 'd1'], ['hits_per_kill', 'w_hits_kill', 'd2'], ['longest_kill_m', 'w_longest_kill', 'm'],
        ['avg_kill_dist_m', 'w_avg_kill', 'm'], ['avg_ttk_sec', 'st_avg_ttk_sec', 's'], ['time_sec', 'w_time', 'dur'], ['picks', 'picks', 'n'],
        ['picks_alpha', 'picks_alpha', 'n'], ['picks_bravo', 'picks_bravo', 'n'], ['vest_kills', 'w_vest', 'n']];
    $fmt = function ($v, string $f): string {
        $v = (float) $v;
        switch ($f) {
            case 'pct':
                return number_format($v, 1) . '%';
            case 'd1':
                return $v > 0 ? number_format($v, 1) : '-';
            case 'd2':
                return $v > 0 ? number_format($v, 2) : '-';
            case 'm':
                return $v > 0 ? number_format($v, 1) . ' m' : '-';
            case 's':
                return $v > 0 ? number_format($v, 2) . ' s' : '-';
            case 'dur':
                return $v > 0 ? fmt_hours($v) : '-';
            default:
                return fmt_num($v);
        }
    };
    echo '<section class="card flush"><div class="scroll"><table class="list sortable weapons wide"><thead><tr><th>' . h(t('weapon')) . '</th>';
    foreach ($cols as [, $label]) {
        echo '<th class="r">' . h(t($label)) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($weapons as $w) {
        $key = (string) ($w['key'] ?? '');
        echo '<tr><td class="nowrap">' . (isset(WEAPON_NAMES[$key]) ? '<a href="' . h(url(['p' => 'weapons', 'w' => $key])) . '#best">'
            . h(WEAPON_NAMES[$key]) . '</a>' : h((string) ($w['name'] ?? ''))) . '</td>';
        foreach ($cols as [$k, , $f]) {
            $v = $w[$k] ?? null;
            if (($k === 'accuracy_pct' && empty($w['shots'])) || ($k === 'headshot_pct' && empty($w['hits']))) $v = null;
            echo '<td class="r" data-v="' . h($v === null ? '' : (string)(float)$v) . '">' . ($v === null ? '–' : h($fmt($v, $f))) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div></section>';

    // Only rank players from the selected server.
    $keys = array_values(array_filter(array_map(function ($w) {
        return (string) ($w['key'] ?? '');
    }, $weapons), function ($k) {
        return isset(WEAPON_NAMES[$k]);
    }));
    $sel = get_str('w', 12);
    if (!in_array($sel, $keys, true)) {
        $sel = $keys[0] ?? '';
    }
    if ($sel !== '' && preg_match('/^[a-z0-9]+$/', $sel) && has_column('zs_players', 'data')) {
        $columns=['player'=>'name','kills'=>'k','deaths'=>'d','shots'=>'s','hits'=>'hi','accuracy'=>'(s IS NULL OR s=0), hi/NULLIF(s,0)',
            'headshots'=>'hs','time'=>'ts','distance'=>'lh'];
        $order=table_order($columns);
        $find=get_str('q',64);
        $params=['p'=>'weapons','w'=>$sel,'q'=>$find,'order'=>order_param($order)];
        echo '<section class="card flush" id="best"><h2 class="pad">' . site_icon('medal') . h(t('w_best', WEAPON_NAMES[$sel])) . '</h2><div class="filters pad-x">';
        foreach ($keys as $k) {
            echo '<a class="chip' . ($k === $sel ? ' on' : '') . '" href="' . h(url(['w'=>$k]+$params)) . '#best">' . h(WEAPON_NAMES[$k]) . '</a>';
        }
        echo '</div><div class="pad-x">'.list_search('weapons',$find,t('find_player'),['w'=>$sel,'order'=>order_param($order)],'best').'</div>';
        $path = '$.weapons.' . $sel;
        $where=" FROM zs_players WHERE server_id=? AND JSON_EXTRACT(data,'$path') IS NOT NULL";
        $args=[$sid];
        if ($find!=='') { $where.=' AND name LIKE ?'; $args[]=like($find); }
        $source="SELECT profile_id, name, CAST(JSON_EXTRACT(data, '$path.kills') AS SIGNED) k, CAST(JSON_EXTRACT(data, '$path.deaths') AS SIGNED) d, "
            . "CAST(JSON_EXTRACT(data, '$path.shots') AS SIGNED) s, CAST(JSON_EXTRACT(data, '$path.hits') AS SIGNED) hi, "
            . "CAST(JSON_EXTRACT(data, '$path.headshots') AS SIGNED) hs, CAST(JSON_EXTRACT(data, '$path.time_sec') AS SIGNED) ts, "
            . "CAST(JSON_EXTRACT(data, '$path.longest_hit_m') AS DECIMAL(10,1)) lh".$where;
        $by=table_order_sql($order,$columns,'k DESC, hi DESC, profile_id');
        $requested=get_int('page',1);
        // the JSON of every player is read once per update of the game's data (the key holds the time of the
        // mirror), not on every view and sort of the board
        [$off,$pages,$page,$per,$list]=public_totals('weapon-board.'.hash('sha256',serialize([$path,$find,$by,$requested])),[$sid],
            static function () use ($where,$args,$source,$by,$requested): array {
                [$off,$pages,$page,$per]=paging((int)val('SELECT COUNT(*)'.$where,$args),$requested,25);
                $list=rows("SELECT * FROM ($source) usage_stats ORDER BY $by LIMIT ?,?",array_merge($args,[$off,$per]));
                return [$off,$pages,$page,$per,$list];
            });
        echo '<div class="scroll"><table class="list"><thead><tr><th>#</th>';
        foreach (['player'=>'player','kills'=>'st_kills','deaths'=>'st_deaths','shots'=>'st_shots','hits'=>'st_hits','accuracy'=>'st_acc',
            'headshots'=>'st_headshots','time'=>'w_time','distance'=>'st_longest_hit_m'] as $key=>$label)
            echo order_header($key,t($label),$order,$params,$key==='player'?'':'r','best');
        echo '</tr></thead><tbody>';
        $first = array_key_first($order) ?? 'kills';
        $places = list_has_places($find, $first, $order[$first] ?? 'desc');
        foreach ($list as $i => $r) {
            echo '<tr>' . place_cell($places ? $off + $i + 1 : 0) . '<td>' . player_link((int) $r['profile_id'], $r['name']) . '</td><td class="r">'
                . fmt_num($r['k']) . '</td><td class="r">' . fmt_num($r['d']) . '</td><td class="r">' . fmt_num($r['s']) . '</td><td class="r">'
                . fmt_num($r['hi']) . '</td><td class="r">' . ((int) $r['s'] > 0 ? number_format(100 * (int) $r['hi'] / (int) $r['s'], 1) . '%' : '-')
                . '</td><td class="r">' . fmt_num($r['hs']) . '</td><td class="r">' . ((int) $r['ts'] > 0 ? h(fmt_hours($r['ts'])) : '-')
                . '</td><td class="r">' . ((float) $r['lh'] > 0 ? h(number_format((float) $r['lh'], 1)) . ' m' : '-') . '</td></tr>';
        }
        if (!$list) {
            echo '<tr><td colspan="10" class="dim">' . h(t('none_yet')) . '</td></tr>';
        }
        echo '</tbody></table></div>'.pager($page,$pages,$params,'best').'</section>';
    }

    // the duels: the weapon of the killer (rows) against the weapon of the victim (columns)
    $matchups = json_decode($snapshot['matchups'] ?? 'null', true);
    $duels = is_array($matchups) ? array_filter($matchups, 'is_array') : [];
    if ($duels) {
        $sum = [];
        $cell = [];
        $max = 0;
        foreach ($duels as $d) {
            $a = (string) ($d[0] ?? '');
            $b = (string) ($d[1] ?? '');
            $v = (int) ($d[2] ?? 0);
            $cell[$a][$b] = $v;
            $sum[$a] = ($sum[$a] ?? 0) + $v;
            $sum[$b] = ($sum[$b] ?? 0) + $v;
            $max = max($max, $v);
        }
        arsort($sum);
        $top = array_slice(array_keys($sum), 0, 12);
        echo '<section class="card flush"><h2 class="pad">' . site_icon('teams') . h(t('w_duels')) . '</h2><div class="scroll"><table class="heatgrid duels"><thead><tr><th></th>';
        foreach ($top as $b) {
            echo '<th class="vert"><span>' . h(WEAPON_NAMES[$b] ?? $b) . '</span></th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($top as $a) {
            echo '<tr><th class="nowrap">' . h(WEAPON_NAMES[$a] ?? $a) . '</th>';
            foreach ($top as $b) {
                $v = (int) ($cell[$a][$b] ?? 0);
                echo '<td class="' . heat_class($v, $max) . '" title="' . h((WEAPON_NAMES[$a] ?? $a) . ' > ' . (WEAPON_NAMES[$b] ?? $b) . ': ' . $v) . '">'
                    . ($v > 0 ? fmt_num($v) : '') . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div></section>';
    }
    page_foot();
}
