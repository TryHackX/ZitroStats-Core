<?php
// The maps as several pages read and show them: which ones the lists show, their records, their cards, the sums of the climb.
declare(strict_types=1);

// Resolve only records on this page. Historical ties use the earliest matching run.
function map_record_runs(array $maps): array
{
    $where=[]; $args=[server_id()]; $out=[];
    foreach ($maps as $m) foreach (['pure','save'] as $mode) {
        $ticks=(int)($m[$mode.'_wr_ticks'] ?? 0);
        $id=(int)($m[$mode.'_wr_id'] ?? 0);
        if ($ticks<=0 || $id<=0) continue;
        $where[]='(?,?,?,?)';
        array_push($args,$m['map_name'],$mode,$id,$ticks);
    }
    if (!$where) return [];
    $rows=rows("SELECT map_name,climb_mode,run_id FROM zs_climb_runs WHERE server_id=?
        AND status IN ('approved','pending') AND (map_name,climb_mode,account_id,ticks) IN ("
        .implode(',',$where).") ORDER BY (status='approved') DESC,run_date,run_id",$args);
    foreach ($rows as $r) $out[mb_strtolower($r['map_name'])][$r['climb_mode']] ??= (int)$r['run_id'];
    return $out;
}

function wr_cell(int $ticks, int $id, array $names, int $run): string
{
    if ($ticks <= 0) {
        return '<span class="dim">-</span>';
    }
    $time=fmt_ticks($ticks);
    // the time above, the player under it
    return '<span class="wr-cell"><span class="mono wr-time">'.($run ? run_link($run,$time) : h($time)).'</span>'
        .'<span class="wr-who">'.player_link($id,$names[$id] ?? null).'</span></span>';
}

// the cards of maps (the start, the search): the picture, the name, the difficulty, the record, the runs
function map_cards(array $maps): string
{
    $names = names_for(array_column($maps, 'pure_wr_id'));
    $records = map_record_runs($maps);
    $out = '<div class="mapcards">';
    foreach ($maps as $m) {
        $thumb = map_thumb_preview($m['map_name'], 'md');
        $tier = (int) $m['tier_used'];
        $out .= '<article class="mapcard">'
            . ($thumb ?: '<span class="thumb md none" title="' . h(t('allmaps_no_picture')) . '">' . site_icon('maps') . '</span>') . '<span class="mc-body"><span class="mc-name">'.map_link($m['map_name'])
            . '</span><span class="mc-tier t' . $tier . '">' . h(tier_name($tier)) . '</span><span class="mc-wr">'
            . ((int)$m['pure_wr_ticks'] ? wr_cell((int)$m['pure_wr_ticks'],(int)$m['pure_wr_id'],$names,$records[mb_strtolower($m['map_name'])]['pure'] ?? 0) : h(t('unbeaten')))
            . '</span><span class="mc-n dim">'.h(t('runs_n',(int)$m['runs'])).'</span></span></article>';
    }
    return $out . '</div>';
}

// the cards of maps the server ran (zs_maps)
function map_cards_all(array $maps): string
{
    $out = '<div class="mapcards">';
    foreach ($maps as $m) {
        $thumb = map_thumb_preview($m['name'], 'md');
        $out .= '<article class="mapcard">' . ($thumb ?: '<span class="thumb md none" title="' . h(t('allmaps_no_picture')) . '">' . site_icon('maps') . '</span>') . '<span class="mc-body"><span class="mc-name">' . map_link($m['name']) . '</span><span class="mc-wr">'
            . h(t('plays')) . ': ' . fmt_num($m['plays']) . ' &middot; ' . h(t('st_kills')) . ': ' . fmt_num($m['kills']) . '</span><span class="mc-n dim">'
            . h(fmt_hours($m['playtime_sec'])) . ' &middot; ' . h(fmt_date($m['last_played'], false)) . '</span></span></article>';
    }
    return $out . '</div>';
}

// the climb maps the lists show: a map shows itself once it has a capture the server's demo confirms (a run
// approved or waiting for a check that names the demo of the server it is in, [Climb] LinkServerDemos); until
// then it is only in the list of all the maps, if anybody climbed on it
function climb_map_visible_sql(): string
{
    return cfg('climb_maps_require_demo', true)
        ? "EXISTS (SELECT 1 FROM zs_climb_runs r WHERE r.server_id = m.server_id AND r.map_name = m.map_name "
            . "AND r.status IN ('approved', 'pending') AND COALESCE(r.demo, '') <> '')"
        : '(m.runs > 0 OR m.finishes > 0 OR m.seconds > 0)';
}

// The maps of climb servers that cannot be the first finish of anybody any more: with a time in any mode, or marked
// broken: [server id => [lower-case name => true]]; a server without any time is left out (nothing is known there).
function climb_taken_maps(array $sids): array
{
    $sids = array_values(array_unique(array_map('intval', $sids)));
    if (!$sids || !has_table('zs_climb_times')) return [];
    $slots = implode(',', array_fill(0, count($sids), '?'));
    $out = [];
    foreach (rows("SELECT DISTINCT server_id, map_name FROM zs_climb_times WHERE server_id IN ($slots) AND best_ticks>0", $sids) as $r) {
        $out[(int) $r['server_id']][mb_strtolower((string) $r['map_name'], 'UTF-8')] = true;
    }
    if ($out && has_table('zs_climb_maps')) {
        foreach (rows("SELECT server_id, map_name FROM zs_climb_maps WHERE server_id IN ($slots) AND kind='broken'", $sids) as $r) {
            if (isset($out[(int) $r['server_id']])) $out[(int) $r['server_id']][mb_strtolower((string) $r['map_name'], 'UTF-8')] = true;
        }
    }
    return $out;
}

// The sentence of a map nobody has finished in any mode, '' for the others
function map_free_note(int $sid, string $map): string
{
    $taken = climb_taken_maps([$sid])[$sid] ?? null;
    return $taken === null || isset($taken[mb_strtolower($map, 'UTF-8')]) ? '' : '<p class="note info map-free">' . site_icon('flag') . ' ' . h(t('map_free')) . '</p>';
}

function climb_maps_sql(): string
{
    // does the map give points (scores), did an admin mark it (ranked)
    $more = climb_scores_known() ? ', m.scores, m.ranked' : '';
    return '(SELECT m.server_id, m.map_name, m.kind, m.tier, m.tier_used, m.pure_wr_ticks, m.pure_wr_id, m.save_wr_ticks, m.save_wr_id, '
        . 'm.pure_finishers, m.save_finishers, m.runs, m.finishes, m.resets, m.seconds, m.first_date' . $more . ' FROM zs_climb_maps m WHERE ' . climb_map_visible_sql() . ')';
}

function climb_activity_totals(int $sid): array
{
    return public_totals('climb-activity-750',[$sid],static function() use ($sid) {
        // Only the map catalogue depends on the demo filter. Attempts and play time also exist on maps without a record.
        $totals = row('SELECT COUNT(CASE WHEN '.climb_map_visible_sql().' THEN 1 END) maps,
            SUM(m.runs) runs, SUM(m.finishes) fin, SUM(m.seconds) secs FROM zs_climb_maps m WHERE m.server_id=?',[$sid]);
        $totals['climbers'] = val('SELECT COUNT(DISTINCT account_id) FROM zs_climb_times WHERE server_id=? AND best_ticks>0',[$sid]);
        // the players with a finish of those with an attempt (PURE and SAVE), the maps somebody finished of those tried
        $players = row("SELECT COUNT(DISTINCT CASE WHEN best_ticks>0 THEN account_id END) done, COUNT(DISTINCT CASE WHEN runs>0 OR best_ticks>0 THEN account_id END) tried
            FROM zs_climb_times WHERE server_id=? AND climb_mode IN ('pure','save')",[$sid]);
        // a finished map as the list of climb maps counts it (a capture the demo confirms, when the site asks for one)
        // tried: a time of PURE or SAVE as well (a reset of the map's counters keeps the times), so done <= tried
        $maps = row('SELECT SUM((m.finishes>0 OR m.pure_finishers>0 OR m.save_finishers>0) AND '.climb_map_visible_sql().') done,
            SUM(m.runs>0 OR m.finishes>0 OR m.seconds>0 OR m.pure_finishers>0 OR m.save_finishers>0) tried FROM zs_climb_maps m WHERE m.server_id=?',[$sid]);
        $totals['players_done'] = (int) ($players['done'] ?? 0);
        $totals['players_tried'] = (int) ($players['tried'] ?? 0);
        $totals['maps_done'] = (int) ($maps['done'] ?? 0);
        $totals['maps_tried'] = (int) ($maps['tried'] ?? 0);
        $totals['saved'] = val('SELECT COUNT(*) FROM zs_climb_runs WHERE server_id=?',[$sid]);
        return $totals;
    });
}

// every map with something on it, each once, as one table (server_id, name, plays, kills, caps, playtime_sec,
// last_played): the maps the server ran with a match, a kill, a capture or play time (zs_maps), and the climb
// maps somebody climbed on (zs_climb_maps: a run, a finish or time climbed - a climb server counts no
// matches; the captures are its finishes, the time the time climbed, the last match its last run)
function all_maps_sql(): string
{
    $act = '(g.plays > 0 OR g.kills > 0 OR g.caps > 0 OR g.playtime_sec > 0)';
    $base = "SELECT g.server_id, g.name, g.plays, g.kills, g.caps, g.playtime_sec, g.last_played FROM zs_maps g WHERE $act";
    if (!climb_ready()) {
        return "($base)";
    }
    return "($base UNION ALL SELECT c.server_id, c.map_name, 0, 0, c.finishes, c.seconds, (SELECT MAX(r.run_date) FROM zs_climb_runs r "
        . 'WHERE r.server_id = c.server_id AND r.map_name = c.map_name) FROM zs_climb_maps c WHERE (c.runs > 0 OR c.finishes > 0 OR c.seconds > 0) '
        . "AND NOT EXISTS (SELECT 1 FROM zs_maps g WHERE g.server_id = c.server_id AND g.name = c.map_name AND $act))";
}
