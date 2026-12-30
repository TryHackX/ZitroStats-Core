<?php
// The panel's page of the climb maps (a=maps): their difficulty, kind and minimum time, the hints of the difficulty, and the
// saving: every change is a decision for the game (zs_climb_decisions). Loaded by pages/admin.php.
declare(strict_types=1);

function admin_maps(): void
{
    $sid = server_id();
    page_head(t('adm_maps'), 'admin');
    admin_tabs('maps');
    // the name of the server follows: "Maps Climb", not "Climb maps Climb"
    echo '<h1>' . site_icon('maps') . h(t('nav_maps')) . ' <span class="dim">' . h(server_name()) . '</span></h1>';
    if (!has_column('zs_climb_decisions', 'map_name')) {
        echo '<div class="note warn">' . h(t('adm_maps_old')) . '</div>';
        page_foot();
        return;
    }
    echo requests_admin_note($sid, 'marks');
    // which maps give points, and the three ways to mark many at once
    echo climb_ranked_admin_card($sid);
    $points = climb_ranked_ready();
    $waiting = waiting_decisions();
    $find = get_str('q', 64);
    $where = 'server_id = ?';
    $args = [$sid];
    if ($find !== '') {
        $where .= ' AND map_name LIKE ?';
        $args[] = like($find);
    }
    $total = (int) val("SELECT COUNT(*) FROM zs_climb_maps WHERE $where", $args);
    $columns=['map'=>'map_name','tier'=>'tier','suggested'=>'tier_suggested','kind'=>'kind']+($points ? ['ranked'=>'ranked'] : [])
        +['min'=>'min_ticks','runs'=>'runs','finishers'=>'pure_finishers'];
    $order=table_order($columns);
    $params=['p'=>'admin','a'=>'maps','q'=>$find,'order'=>order_param($order)];
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $pct=has_column('zs_climb_maps','review_percent') ? 'review_percent' : 'NULL';
    $rules = review_policy_active($sid);
    if ($rules && $rules['mode'] !== 'legacy') $pct = 'NULL';
    $maps = rows("SELECT $pct review_percent,map_name, kind, tier, tier_used, tier_suggested, min_ticks, runs, pure_finishers"
        . ($points ? ', ranked, scores' : '') . " FROM zs_climb_maps WHERE $where "
        . 'ORDER BY '.table_order_sql($order,$columns,'map_name').' LIMIT ?, ?', array_merge($args, [$off, $per]));
    $refs=[];
    $asked = requests_open_for($sid, array_column($maps, 'map_name'));
    // the players' difficulty of these maps (lib/tiers.php)
    $tierVotes = tier_votes_on($sid) ? tier_votes_many($sid, array_column($maps, 'map_name')) : null;
    if ($maps && has_column('zs_climb_times','approved_ticks')) {
        $slots=implode(',',array_fill(0,count($maps),'?'));
        foreach (rows("SELECT map_name,climb_mode,MIN(approved_ticks) best FROM zs_climb_times
            WHERE server_id=? AND approved_ticks>0 AND map_name IN ($slots) GROUP BY map_name,climb_mode",
            array_merge([$sid],array_column($maps,'map_name'))) as $ref)
            $refs[mb_strtolower($ref['map_name'])][$ref['climb_mode']]=(int)$ref['best'];
    }
    // the difficulty the game suggests, where enough players tried
    echo tier_hints_card($sid);
    echo '<div class="toolbar">' . list_search('admin', $find, t('find_map'), ['a'=>'maps','order'=>order_param($order)]) . '</div>';
    // "Set" of the players' difficulty is a form of its own (its buttons sit in the table, form="tier-now"): Enter in a
    // field of the table still saves the table
    if ($tierVotes !== null) echo '<form id="tier-now" method="post" action="' . h(url($params)) . '" hidden>' . csrf_field()
        . '<input type="hidden" name="q" value="' . h($find) . '"><input type="hidden" name="page" value="' . $page . '"></form>';
    echo '<section class="card flush"><form method="post" action="' . h(url($params)) . '">' . csrf_field()
        . '<input type="hidden" name="q" value="' . h($find) . '"><input type="hidden" name="page" value="' . $page . '">'
        . '<div class="scroll"><table class="list"><thead><tr>';
    foreach (['map'=>'map','tier'=>'difficulty','suggested'=>'suggested','kind'=>'kind']+($points ? ['ranked'=>'pts_col'] : [])
        +['min'=>'min_manual','runs'=>'runs','finishers'=>'finishers'] as $key=>$label) {
        echo order_header($key,t($label),$order,$params,in_array($key,['runs','finishers'],true)?'r':'');
        if ($key === 'suggested' && $tierVotes !== null) echo '<th>' . h(t('adm_tier_players')) . '</th>';
    }
    echo '<th></th></tr></thead><tbody>';
    foreach ($maps as $i => $m) {
        $reference='';
        foreach ($refs[mb_strtolower($m['map_name'])] ?? [] as $mode=>$best) {
            $reference.='<small class="map-time-reference">'.h(mode_name($mode).' · '.t('ref_wr').' '.fmt_ticks($best));
            if ($m['review_percent']!==null) {
                $pct=(int)$m['review_percent'];
                $threshold=max((int)$m['min_ticks'],$pct>0 ? intdiv($best*(100-$pct)+99,100) : 0);
                if ($threshold>0) $reference.=' · '.h(t('min_auto').' '.fmt_ticks($threshold));
            }
            $reference.='</small>';
        }
        $key = 'm' . $i;
        $busy = isset($waiting['map' . strtolower($m['map_name'])]);
        echo '<tr><td>' . map_cell($m['map_name'], 'xs', null, null, false) . '<input type="hidden" name="map[' . $key . ']" value="' . h($m['map_name']) . '">'
            . '<input type="hidden" name="old_tier[' . $key . ']" value="' . (int) $m['tier'] . '"><input type="hidden" name="old_kind[' . $key
            . ']" value="' . h($m['kind']) . '"><input type="hidden" name="old_min[' . $key . ']" value="' . (int) $m['min_ticks'] . '">'
            . ($points ? '<input type="hidden" name="old_ranked[' . $key . ']" value="' . (int) $m['ranked'] . '">' : '') . '</td>'
            . '<td><select aria-label="'.h(t('difficulty').' · '.$m['map_name']).'" name="tier[' . $key . ']">';
        for ($tier = 0; $tier <= 6; $tier++) {
            echo '<option value="' . $tier . '"' . ($tier === (int) $m['tier'] ? ' selected' : '') . '>' . $tier . ' ' . h(tier_name($tier))
                . '</option>';
        }
        echo '</select></td><td class="dim">' . ((int) $m['tier_suggested'] > 0 ? h((int) $m['tier_suggested'] . ' ' . tier_name((int) $m['tier_suggested']))
            : '-') . '</td>' . ($tierVotes !== null ? admin_tier_cell($m, $tierVotes, $busy) : '') . '<td><select aria-label="'.h(t('kind').' · '.$m['map_name']).'" name="kind[' . $key . ']">';
        // broken: not playable, the random map votes of the game skip it
        foreach (CLIMB_KINDS as $k) {
            echo '<option value="' . $k . '"' . ($k === $m['kind'] ? ' selected' : '') . '>' . h(climb_kind_word($k)) . '</option>';
        }
        echo '</select>';
        // the kinds the players ask for
        foreach (array_intersect_key($asked[mb_strtolower($m['map_name'], 'UTF-8')] ?? [], array_flip(REQUEST_MARKS)) as $k => $r) {
            if ($k !== $m['kind']) echo '<div class="kind-asked"><span class="badge warn" title="' . h(t('req_mark_asked_hint')) . '">' . site_icon(request_icon($k)) . ' '
                . h(t('req_mark_asked', climb_kind_word($k), $r['votes'])) . '</span></div>';
        }
        echo '</td>';
        // marked as a map that gives points (RankedMaps = marked); "gives none" when it gives none now
        if ($points) {
            echo '<td><select aria-label="' . h(t('pts_col') . ' · ' . $m['map_name']) . '" name="ranked[' . $key . ']">'
                . '<option value="1"' . ((int) $m['ranked'] === 1 ? ' selected' : '') . '>' . h(t('pts_marked')) . '</option>'
                . '<option value="0"' . ((int) $m['ranked'] !== 1 ? ' selected' : '') . '>' . h(t('pts_unmarked')) . '</option></select>'
                . ((int) $m['scores'] !== 1 ? ' <small class="dim">' . h(t('pts_no')) . '</small>' : '') . '</td>';
        }
        echo '<td><input class="num" aria-label="'.h(t('min_time').' · '.$m['map_name']).'" name="min[' . $key . ']" value="' . h(rtrim(rtrim(number_format((int) $m['min_ticks'] / 60, 2,
            '.', ''), '0'), '.')) . '" inputmode="decimal" maxlength="8"> s'.$reference.'</td><td class="r">' . fmt_num($m['runs']) . '</td><td class="r">'
            . (int) $m['pure_finishers'] . '</td><td>' . ($busy ? '<span class="badge info">' . h(t('adm_sent')) . '</span>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div><div class="pad"><button class="primary" type="submit">' . site_icon('save') . h(t('adm_save_maps')) . '</button> <span class="dim small">'
        . h(t('adm_maps_how')) . '</span></div></form>' . pager($page, $pages, $params) . '</section>';
    // what the manual limit is for, in small print under the table
    echo '<p class="admin-footnote" id="min-note">' . site_icon('question') . '<span><strong>' . h(t('min_manual')) . '</strong> · ' . h(t('min_help'))
        . ' <a href="' . h(url(['p' => 'admin', 'a' => 'rules'])) . '">' . h(t('review_rules')) . '</a></span></p>';
    page_foot();
}

// the players' difficulty of a map in Admin -> Maps: the median and the number of votes, "Set" when it
// differs from the one in force and no decision about the map waits for the game (the form tier-now: one decision;
// the voters hear of it once the game applied it)
function admin_tier_cell(array $m, array $votes, bool $busy): string
{
    $v = $votes[mb_strtolower((string) $m['map_name'], 'UTF-8')] ?? null;
    if ($v === null || $v['n'] < 1) return '<td class="dim">-</td>';
    $out = '<td class="tier-col"><span class="tier t' . $v['median'] . '">' . h(tier_name($v['median'])) . '</span> <small class="dim">'
        . h(fmt_num($v['n']) . ' ' . tier_votes_word($v['n'])) . '</small>';
    if ($v['median'] !== (int) $m['tier_used'] && !$busy) {
        // the median shown goes with the map ("<median>:<map>"; no map name has a colon)
        $out .= ' <button type="submit" form="tier-now" name="tier_now" value="' . h((int) $v['median'] . ':' . (string) $m['map_name']) . '" class="small" title="'
            . h(t('adm_tier_set_hint', tier_name($v['median']))) . '">' . h(t('adm_tier_set')) . '</button>';
    }
    return $out . '</td>';
}

// the maps whose difficulty the game suggests otherwise (zs_climb_maps.tier_suggested, the library's
// ClimbSuggestTier from the attempts per finish of the accounts), once enough players tried them in PURE and the attempts
// are enough: the thresholds in the address (tp, ta: 5 and 30 by default). The ticked ones go as the decision 'tier'.
function tier_hints_limits(): array
{
    return [max(1, min(1000, get_int('tp', 5))), max(1, min(1000000, get_int('ta', 30)))];
}

function tier_hints_card(int $sid): string
{
    if (!has_column('zs_climb_maps', 'tier_suggested') || !has_table('zs_climb_times')) return '';
    [$players, $attempts] = tier_hints_limits();
    // the players who tried a map in PURE: their rows of zs_climb_times with attempts (as the library's Triers counts them)
    $maps = rows('SELECT m.map_name, m.tier, m.tier_suggested, m.runs, m.finishes, (SELECT COUNT(*) FROM zs_climb_times t WHERE t.server_id = m.server_id
        AND t.map_name = m.map_name AND t.climb_mode = 0 AND t.runs > 0) AS pure_tried FROM zs_climb_maps m WHERE m.server_id = ? AND m.tier_suggested > 0
        AND m.tier_suggested <> m.tier AND m.runs >= ? HAVING pure_tried >= ? ORDER BY m.runs DESC, m.map_name LIMIT 50', [$sid, $attempts, $players]);
    $waiting = array_flip(array_map('strtolower', array_column(rows("SELECT map_name FROM zs_climb_decisions WHERE server_id = ? AND run_id = 0
        AND action = 'tier' AND applied_at IS NULL", [$sid]), 'map_name')));
    $base = ['p' => 'admin', 'a' => 'maps'];
    $out = '<section class="card tier-hints" id="tier-hints"><h2>' . site_icon('difficulty') . h(t('th_title'))
        . ($maps ? ' <span class="badge info">' . count($maps) . '</span>' : '') . '</h2>'
        . '<form method="get" class="tier-hints-limits" action="' . h(url($base)) . '#tier-hints">';
    foreach ($base + ['s' => $sid] as $k => $v) $out .= '<input type="hidden" name="' . h($k) . '" value="' . h((string) $v) . '">';
    $out .= '<label>' . h(t('th_players')) . ' <input type="number" name="tp" min="1" max="1000" value="' . $players . '"></label>'
        . '<label>' . h(t('th_attempts')) . ' <input type="number" name="ta" min="1" max="1000000" value="' . $attempts . '"></label>'
        . '<button type="submit" class="btn small">' . site_icon('search') . h(t('th_show')) . '</button></form>';
    if (!$maps) return $out . '<p class="dim">' . h(t('th_none')) . '</p></section>';
    $out .= '<form method="post" action="' . h(url($base + ['tp' => $players, 'ta' => $attempts])) . '#tier-hints">' . csrf_field()
        . '<input type="hidden" name="hint_apply" value="1"><div class="scroll"><table class="list stack-sm tier-hints-table"><thead><tr><th></th><th>'
        . h(t('map')) . '</th><th>' . h(t('th_now')) . '</th><th>' . h(t('th_hint')) . '</th><th class="num">' . h(t('th_players_col'))
        . '</th><th class="num">' . h(t('th_attempts_col')) . '</th><th class="num">' . h(t('th_finished')) . '</th></tr></thead><tbody>';
    foreach ($maps as $m) {
        $name = (string) $m['map_name'];
        $busy = isset($waiting[strtolower($name)]);
        $share = (int) $m['runs'] > 0 ? fmt_num(100 * (int) $m['finishes'] / (int) $m['runs'], 1) . '%' : '-';
        $out .= '<tr><td>' . ($busy ? '<span class="badge info">' . h(t('th_waiting')) . '</span>'
                : '<input type="checkbox" name="hint[]" value="' . h($name) . '" aria-label="' . h(t('th_pick', $name)) . '">')
            . '</td><td data-label="' . h(t('map')) . '"><a href="' . h(url(['p' => 'map', 'map' => $name])) . '">' . h($name) . '</a></td>'
            . '<td data-label="' . h(t('th_now')) . '">' . (int) $m['tier'] . ' ' . h(tier_name((int) $m['tier'])) . '</td>'
            . '<td data-label="' . h(t('th_hint')) . '"><strong>' . (int) $m['tier_suggested'] . ' ' . h(tier_name((int) $m['tier_suggested'])) . '</strong></td>'
            . '<td class="num" data-label="' . h(t('th_players_col')) . '">' . fmt_num((int) $m['pure_tried']) . '</td>'
            . '<td class="num" data-label="' . h(t('th_attempts_col')) . '">' . fmt_num((int) $m['runs']) . '</td>'
            . '<td class="num" data-label="' . h(t('th_finished')) . '">' . h($share) . '</td></tr>';
    }
    return $out . '</tbody></table></div><div class="actions"><button type="submit" class="btn primary small">' . site_icon('check') . h(t('th_apply'))
        . '</button></div></form></section>';
}

// the ticked maps of the card: each at the difficulty the game suggests now (read again here, never from the form),
// unless a decision of its difficulty already waits
function tier_hints_apply(int $sid): void
{
    [$players, $attempts] = tier_hints_limits();
    $names = array_values(array_unique(array_filter((array) ($_POST['hint'] ?? []), static fn($m): bool => is_string($m) && $m !== '' && mb_strlen($m) <= 64)));
    $sent = 0;
    if ($names) {
        $marks = implode(',', array_fill(0, count($names), '?'));
        $waiting = array_flip(array_map('strtolower', array_column(rows("SELECT map_name FROM zs_climb_decisions WHERE server_id = ? AND run_id = 0
            AND action = 'tier' AND applied_at IS NULL", [$sid]), 'map_name')));
        foreach (rows("SELECT map_name, tier, tier_suggested FROM zs_climb_maps WHERE server_id = ? AND map_name IN ($marks) AND tier_suggested > 0
            AND tier_suggested <> tier", array_merge([$sid], $names)) as $m) {
            if (isset($waiting[strtolower((string) $m['map_name'])])) continue;
            insert_decision(0, 'tier', '', (string) $m['map_name'], (string) (int) $m['tier_suggested']);
            $sent++;
        }
    }
    flash($sent > 0 ? 'ok' : 'warn', t('th_applied', $sent));
    redirect(url(['p' => 'admin', 'a' => 'maps', 'tp' => $players, 'ta' => $attempts]) . '#tier-hints');
}

function admin_save_maps(): void
{
    // "Apply selected" of the difficulty hints
    if (post_str('hint_apply', 1) === '1') tier_hints_apply(server_id());
    // "Set" of the players' difficulty (the form tier-now): that one decision (lib/tiers.php)
    $tierNow = post_str('tier_now', 124);
    if ($tierNow !== '') {
        // "<median shown>:<map>" (a page of before sends the map alone)
        $shown = preg_match('/^([1-6]):(.+)$/sD', $tierNow, $tm) ? (int) $tm[1] : null;
        if ($shown !== null) $tierNow = $tm[2];
        try {
            flash('ok', tier_review_decide(server_id(), $tierNow, true, ['admin', null, admin_name()], $shown));
        } catch (CommunityRefusal $e) {
            flash('bad', $e->getMessage());
        }
        $page = (int) post_str('page', 9);
        redirect(url(['p' => 'admin', 'a' => 'maps', 'q' => post_str('q', 64), 'order'=>get_str('order',320),'page' => $page > 1 ? $page : '']));
    }
    $maps = $_POST['map'] ?? [];
    if (!is_array($maps) || !has_column('zs_climb_decisions', 'map_name')) {
        return;
    }
    $known = [];
    $names = array_values(array_unique(array_filter($maps,static fn($m)=>is_string($m) && $m!=='' && mb_strlen($m)<=64)));
    if (!$names) return;
    $marks = implode(',',array_fill(0,count($names),'?'));
    foreach (rows("SELECT map_name FROM zs_climb_maps WHERE server_id=? AND map_name IN ($marks)",array_merge([server_id()],$names)) as $r) {
        $known[strtolower($r['map_name'])] = $r['map_name'];
    }
    $sent = 0;
    foreach ($maps as $key => $map) {
        if (!is_string($map) || !isset($known[strtolower($map)])) {
            continue;
        }
        $map = $known[strtolower($map)];
        $tier = (int) ($_POST['tier'][$key] ?? -1);
        $kind = (string) ($_POST['kind'][$key] ?? '');
        $min = str_replace(',', '.', trim((string) ($_POST['min'][$key] ?? '')));
        if ($tier >= 0 && $tier <= 6 && $tier !== (int) ($_POST['old_tier'][$key] ?? -1)) {
            insert_decision(0, 'tier', '', $map, (string) $tier);
            $sent++;
        }
        if (in_array($kind, CLIMB_KINDS, true) && $kind !== (string) ($_POST['old_kind'][$key] ?? '')) {
            insert_decision(0, 'kind', '', $map, $kind);
            // the players who asked for this kind hear of it (lib/requests.php)
            if (request_is_mark($kind)) requests_close_for(server_id(), $kind, $map, request_actor(), 'd' . (int) db()->lastInsertId());
            $sent++;
        }
        if (preg_match('/^\d{1,5}(\.\d{1,3})?$/', $min) && (int) round((float) $min * 60) !== (int) ($_POST['old_min'][$key] ?? -1)) {
            insert_decision(0, 'mintime', '', $map, $min);
            $sent++;
        }
        // the mark of a map that gives points
        $ranked = (string) ($_POST['ranked'][$key] ?? '');
        if (in_array($ranked, ['0', '1'], true) && isset($_POST['old_ranked'][$key]) && $ranked !== (string) (int) $_POST['old_ranked'][$key]) {
            insert_decision(0, 'ranked', '', $map, $ranked);
            $sent++;
        }
    }
    flash($sent > 0 ? 'ok' : 'info', $sent > 0 ? t('adm_maps_sent', $sent) : t('adm_maps_nothing'));
    $page = (int) post_str('page', 9);
    redirect(url(['p' => 'admin', 'a' => 'maps', 'q' => post_str('q', 64), 'order'=>get_str('order',320),'page' => $page > 1 ? $page : '']));
}
