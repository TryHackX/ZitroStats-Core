<?php
// One run of climb (?p=run) with its replay, and the same view for the decision of the panel (pages/admin.php).
declare(strict_types=1);

function page_run(): void
{
    if (!climb_ready()) {
        page_head(t('run'), 'recent');
        echo no_climb_note();
        page_foot();
        return;
    }
    $r = run_row(get_int('run'));
    if ($r === null) {
        page_error(404, t('no_run'));
        return;
    }
    submit_run_report($r);
    // only the name of the run's code: the code itself is made when its picture is fetched (report_image), so only an
    // opened form makes one and many open runs do not push each other's codes out
    $challenge=reports_allowed() && !captcha_for('report') && function_exists('imagepng') ? bin2hex(random_bytes(12)) : '';
    rating_post('run',run_rating_key($r),['p'=>'run','run'=>(int)$r['run_id']],$r['map_name'].' · '.$r['player_name'].' · '.fmt_ms($r['ms']),$r['map_name']);
    [$title, $description] = run_head($r);
    page_head($title, 'recent', $description, ['p'=>'run', 'run'=>(int) $r['run_id']], $r['map_name']);
    run_view($r, false);
    // a moderator of runs decides a waiting run here
    echo run_mod_card($r);
    // the comments of the run, over its report (lib/comments.php)
    if (talk_ready()) echo comments_section(comments_place_run(server_id(), $r));
    report_form($r,$challenge);
    page_foot();
}

// the run with its marks, splits, squad and replay (the admin's view adds the decision)
function run_view(array $r, bool $admin): void
{
    $run = (int) $r['run_id'];
    $map = $r['map_name'];
    $mode = $r['climb_mode'];
    $route = (string) ($r['route_id'] ?? '');
    $wr = record_run($map, $mode, $route);
    $sameRecordRoute = $route !== '' && $route !== 'mixed' && $route === ($wr['route_id'] ?? '');
    // the map's heart beside its name; its rating is the map page's (the tile below rates the run)
    $mapTools = $admin ? '' : community_list_heart(server_id(), $map, null, 'map-title-fav', false) . list_add_button(server_id(), $map, 'map-title-list');
    // an admin reaches the run's decision and route marks from here, whatever its status
    $manage = !$admin && is_admin() ? '<a class="btn small run-manage" href="' . h(url(['p'=>'admin','a'=>'run','run'=>$run]) . '#run-decision') . '">'
        . site_icon('review') . h(t('adm_manage_run')) . '</a>' : '';
    echo '<div class="map-name run-title"><h1>' . h(fmt_ms($r['ms'])) . ' <span class="dim">' . h(t('on')) . '</span> ' . map_link($map) . ' <span class="mode">'
        . h(mode_name($mode)) . '</span> ' . run_status_badge($r, false) . '</h1>'
        . ($mapTools !== '' ? '<span class="run-map-tools">' . $mapTools . '</span>' : '') . head_tools($manage) . '</div>';
    if ($r['status'] === 'superseded') echo '<p class="dim">' . h(t('superseded_help')) . '</p>';
    echo '<p class="sub">' . player_link((int) $r['account_id'], $r['player_name']) . ' &middot; ' . h(fmt_date($r['run_date'])) . ' &middot; '
        . h(t('run')) . ' #' . $run . ' ' . flag_badges((int) $r['flag_bits'], $r['status'], run_record_now(server_id(), $r))
        . (array_key_exists('tele_set', $r) && tele_server_on(server_id()) ? (tele_other_marks(server_id(), $map, [$run => (int) $r['tele_set']])[$run] ?? '') : '')
        . '</p>' . run_decided_line($r);
    if (!$admin) echo play_map_html(server_id(), $map);
    $rating=rating_widget('run',run_rating_key($r),['p'=>'run','run'=>$run]);
    $tiles = [t('time') => fmt_ms($r['ms']),t('run_views')=>fmt_num($r['views'])];
    if ((int) $r['prev_ticks'] > 0) {
        $delta = ((int)$r['ms'] - ticks_ms($r['prev_ticks'])) / 1000;
        $tiles[t('prev_best')] = fmt_ticks($r['prev_ticks']).' ('.sprintf('%+.3f',$delta).' s)';
    }
    if ((int) $wr['best_ticks'] > 0) {
        $gap = (int) $r['ms'] - ticks_ms($wr['best_ticks']);
        $tiles[t($sameRecordRoute ? 'route_wr' : 'record')] = fmt_ticks($wr['best_ticks']) . ($sameRecordRoute && $gap > 0 ? ' (' . fmt_gap($gap) . ')' : '');
    }
    if ($mode === 'save') {
        $tiles[t('saves_loads')] = (int) $r['saves'] . ' / ' . (int) $r['loads'];
    }
    $tiles[t('max_step')] = number_format((float) $r['max_step_px'], 1) . ' px';
    // the official teleports and launch pads of the run (lib/tele.php)
    if ((int) ($r['teles'] ?? 0) + (int) ($r['pads'] ?? 0) > 0) {
        $tiles[t('tl_tile')] = ['value' => t('tl_tile_v', (int) $r['teles'], (int) $r['pads']), 'title' => t('tl_run_hint', (int) ($r['tele_set'] ?? 0))];
    }
    echo stat_tiles($tiles, rating_tile($rating,'stars_run'));

    $other = $sameRecordRoute ? (int) $wr['best_run'] : 0;
    $otherLabel = 'WR ' . fmt_ticks($wr['best_ticks']);
    $compare = $admin ? 0 : get_int('compare');
    if (!$admin) {
        echo '<form class="filters" method="get" action="' . h(base_path() . 'index.php') . '"><input type="hidden" name="p" value="run">'
            . '<input type="hidden" name="s" value="' . server_id() . '"><input type="hidden" name="run" value="' . $run . '">'
            . '<label>' . h(t('compare_run')) . ' <input type="number" name="compare" min="1" max="999999999" value="'
            . ($compare > 0 ? $compare : '') . '"></label><button type="submit">' . h(t('compare')) . '</button></form>';
    }
    if ($compare > 0) {
        $other = 0;
        $candidate = run_row($compare);
        $candidateRoute = (string) ($candidate['route_id'] ?? '');
        if (!$candidate || $compare === $run || $candidate['map_name'] !== $map || $candidate['climb_mode'] !== $mode) {
            echo '<p class="note">' . h(t('compare_incompatible')) . '</p>';
        } elseif ($route === 'mixed' || $candidateRoute === 'mixed' || ($route !== '' && $candidateRoute !== '' && $route !== $candidateRoute)) {
            echo '<p class="note">' . h(t('compare_route_changed')) . '</p>';
        } elseif (!(has_demo($run) && has_demo($compare)) && !(has_replay($run) && has_replay($compare))) {
            echo '<p class="note">' . h(t('compare_missing')) . '</p>';
        } else {
            if ($route === '' || $candidateRoute === '') echo '<p class="note">' . h(t('compare_route_unknown')) . '</p>';
            $other = $compare;
            $otherLabel = '#' . $compare . ' ' . $candidate['player_name'] . ' ' . fmt_ms($candidate['ms']);
        }
    }
    $cps = (string) ($r['route_zones'] ?? '');
    $demo = has_demo($run);
    $tape = has_replay($run);
    if ($tape || $demo) {
        $pair = $other > 0 && $other !== $run;
        $pairTape = $pair && $tape && has_replay($other);
        $pairDemo = $pair && $demo && has_demo($other);
        $canSwitch = $tape && $demo && (!$pair || ($pairTape && $pairDemo));
        $useTape = $tape && !($pair && $pairDemo && !$pairTape) && !($canSwitch && get_str('view', 4) === 'sdm');
        $label = $r['player_name'] . ' ' . fmt_ms($r['ms']);
        $tracks = [$useTape ? replay_track($run, $label, '#4cc9f0', $r['status'] === 'pending') : demo_track($run, $label, '#4cc9f0')];
        if ($useTape && $pairTape) $tracks[] = replay_track($other, $otherLabel, '#ffb703');
        if (!$useTape && $pairDemo) $tracks[] = demo_track($other, $otherLabel, '#ffb703');
        $switch = '';
        if ($canSwitch) {
            $params = $admin ? ['p'=>'admin','a'=>'run','run'=>$run] : ['p'=>'run','run'=>$run];
            if ($compare > 0) $params['compare'] = $compare;
            if ($useTape) $params['view'] = 'sdm';
            $switch = '<a class="btn small" href="' . h(url($params)) . '">' . h(t($useTape ? 'watch_sdm' : 'watch_timed')) . '</a>';
        }
        echo '<section class="card" id="run-replay"><h2>' . site_icon('demo') . h(t('replay')) . ': ' . map_link($map) . ' &middot; '
            . run_link($run, fmt_ms($r['ms'])) . ' &middot; ' . player_link((int) $r['account_id'], $r['player_name']) . '</h2>'
            . ($useTape ? replay_box($map, $tracks, $cps) : demo_runs_box($map, $tracks, $cps))
            . ($demo || $switch ? '<div class="replay-actions">'.$switch.($demo ? demo_link($run) : '').'</div>' : '')
            . music_picker() . '</section>';
    } else {
        echo '<div class="note">' . public_note('no_replay', 'no_replay_admin') . '</div>';
    }

    echo '<div class="grid2">';
    run_split_chart($r, $wr, $sameRecordRoute);
    // what this best gained on the one before, part by part
    run_progress_card($r);
    // the squad of a coop run
    $squad = json_decode((string) ($r['squad'] ?? ''), true);
    if (is_array($squad) && $squad) {
        echo '<section class="card"><h2>' . site_icon('teams') . h(t('squad')) . '</h2><table class="list"><thead><tr><th>' . h(t('player')) . '</th><th class="r">'
            . h(t('share')) . '</th><th class="r">' . h(t('carried')) . '</th><th class="r">' . h(t('passes')) . '</th></tr></thead><tbody>';
        foreach ($squad as $q) {
            echo '<tr><td>' . player_link((int) ($q['id'] ?? 0), (string) ($q['name'] ?? '')) . (!empty($q['capped']) ? ' <span class="badge ok">'
                . h(t('capped')) . '</span>' : '') . '</td><td class="r">' . number_format(((int) ($q['share_permille'] ?? 0)) / 10, 1)
                . '%</td><td class="r">' . (int) ($q['carried_px'] ?? 0) . ' px</td><td class="r">' . (int) ($q['passes'] ?? 0) . '</td></tr>';
        }
        echo '</tbody></table></section>';
    }
    // the decision and the demo
    $info = [];
    if ($admin && is_admin() && !empty($r['decided_by'])) {
        $info[] = '<b>' . h(t('decided_by')) . ':</b> ' . h(run_decided_text($r, true))
            . (!empty($r['reason']) ? ' &ndash; ' . h($r['reason']) : '');
    }
    if ($admin && is_admin() && !empty($r['demo'])) {
        $demoUrl = (string) cfg('demo_url', '');
        $label = h($r['demo']) . ((int) $r['demo_at'] > 0 ? ' @ ' . h(gmdate('H:i:s', (int) $r['demo_at'])) : '');
        $info[] = '<b>' . h(t('demo')) . ':</b> ' . ($demoUrl !== '' ? '<a href="' . h($demoUrl . rawurlencode($r['demo'])) . '">' . $label . '</a>'
            : $label);
    }
    if ($info) {
        echo '<section class="card"><h2>' . site_icon('file') . h(t('details')) . '</h2><p>' . implode('<br>', $info) . '</p></section>';
    }
    echo '</div>';
}
