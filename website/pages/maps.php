<?php
// The lists of maps (?p=maps): the climb maps with their records, every map with something on it, the activity of the climb.
declare(strict_types=1);

function page_maps(): void
{
    $sid = server_id();
    page_head(t('nav_maps'), 'maps');
    [$nClimb,$nAll] = public_totals('map-counts',[$sid],static function() use ($sid) {
        return [climb_ready() ? (int)val('SELECT COUNT(*) FROM '.climb_maps_sql().' cm WHERE server_id=?',[$sid]) : 0,
            has_table('zs_maps') ? (int)val('SELECT COUNT(*) FROM '.all_maps_sql().' am WHERE server_id=?',[$sid]) : 0];
    });
    $tab = get_str('t', 8);
    // the maps of Climb (with a finish), every map anything happened on (not the archive of All maps) and the climb's activity
    $climbServer = in_array(server_mode(), ['climb', 'mixed'], true);
    $tabs = ($climbServer || $nClimb ? ['climb'=>[t('maps_tab_climb'),$nClimb]] : []) + ['all'=>[t('maps_tab_all'),$nAll]];
    if (climb_ready() && (server_mode() === 'climb' || $nClimb || $tab === 'activity')) {
        $tabs['activity'] = [t('maps_tab_activity'),null];
    }
    if (!isset($tabs[$tab])) {
        $tab = server_mode()==='climb' || (server_mode()==='mixed' && $nClimb>0) ? 'climb' : 'all';
    }
    echo page_title('<h1>' . h(t('nav_maps')) . ' <span class="dim">' . h(server_name()) . '</span></h1>', maps_ranks_link());
    map_list_tabs($tabs, $tab, t('maps_tab_' . $tab . '_help'));
    if ($tab === 'activity') {
        maps_activity_list();
    } elseif ($tab === 'climb') {
        maps_climb_list($nClimb);
    } else {
        maps_all_list($nAll);
    }
    page_foot();
}

function maps_ranks_link(): string
{
    return '<a class="btn small" href="' . h(url(['p' => 'mapranks'])) . '">' . site_icon('ranks') . ' ' . h(t('mr_title')) . '</a>';
}

function map_list_tabs(array $tabs, string $active, string $help = ''): void
{
    echo '<div class="tabs page-tabs'.($help !== '' ? ' has-help' : '').'">';
    foreach ($tabs as $tab => [$label, $count]) {
        $current = $tab === $active;
        echo '<a class="tab'.($current ? ' on' : '').'"'.($current ? ' aria-current="page"' : '').' href="'
            .h(url(['p'=>'maps','t'=>$tab])).'">'.h($label)
            .($count !== null ? ' <span class="tab-count">'.fmt_num($count).'</span>' : '').'</a>';
    }
    echo '</div>'.($help !== '' ? '<p class="tab-help">'.h($help).'</p>' : '');
}

// These counters include activity on maps for which no timed run was saved.
function maps_activity_list(): void
{
    $multi = all_servers_view();
    $servers = selected_servers();
    $columns = ['name'=>'p.map_name', 'runs'=>'p.runs', 'finishes'=>'p.finishes', 'time'=>'p.seconds'];
    $order = table_order($columns);
    $find = get_str('q', 64);
    $params = ['p'=>'maps','t'=>'activity','q'=>$find,'order'=>order_param($order)];
    $where = stats_scope($multi).' AND (p.runs>0 OR p.finishes>0 OR p.seconds>0)';
    $args = $multi ? [] : [server_id()];
    if ($find !== '') {
        $where .= ' AND p.map_name LIKE ?';
        $args[] = like($find);
    }
    $from = ' FROM zs_climb_maps p WHERE '.$where;
    $total = (int)val('SELECT COUNT(*)'.$from,$args);
    [$off,$pages,$page,$per] = paging($total,get_int('page',1));
    echo '<div class="toolbar">'.list_search('maps',$find,t('find_map'),['t'=>'activity','order'=>$params['order']]).'</div>';
    if (!$total) {
        echo '<section class="card"><p class="dim">'.h(t($find !== '' ? 'search_none' : 'none_yet')).'</p></section>';
        return;
    }
    $by = table_order_sql($order,$columns,'p.map_name, p.server_id');
    $maps = rows('SELECT p.server_id,p.map_name,p.runs,p.finishes,p.seconds'.$from." ORDER BY $by LIMIT ?,?",array_merge($args,[$off,$per]));
    echo '<section class="card flush"><div class="scroll"><table class="list"><thead><tr>'
        .order_header('name',t('map'),$order,$params)
        .($multi ? '<th>'.h(t('nav_server')).'</th>' : '')
        .order_header('runs',t('runs'),$order,$params,'r').order_header('finishes',t('finishes'),$order,$params,'r')
        .order_header('time',t('time_climbed'),$order,$params,'r').'</tr></thead><tbody>';
    foreach ($maps as $map) {
        $sid = (int)$map['server_id'];
        echo '<tr><td>'.map_cell($map['map_name'],'xs',$sid).'</td>'
            .($multi ? '<td>'.h($servers[$sid]['name']).'</td>' : '')
            .'<td class="r">'.fmt_num($map['runs']).'</td><td class="r">'.fmt_num($map['finishes']).'</td>'
            .'<td class="r">'.h(fmt_hours($map['seconds'])).'</td></tr>';
    }
    echo '</tbody></table></div>'.pager($page,$pages,$params).'</section>';
}

// the climb maps (zs_climb_maps): the records, finishers, runs, the first finish; sorting, filters by kind and
// difficulty, a search, pages
function maps_climb_list(int $all): void
{
    $sid = server_id();
    if (!climb_ready()) {
        echo no_climb_note();
        return;
    }
    // the date of the map's last record (record_at) is a column and the first order: the newest records first
    [$sorts, $columns] = maps_climb_orders();
    $sort = get_str('sort', 12);
    if (!isset($sorts[$sort])) {
        $sort = 'record';
    }
    $rated = has_table('zs_web_ratings');
    if ($rated) $columns['rating']='(rating_steps IS NULL), rating_steps';
    $order = table_order($columns);
    $by = table_order_sql($order,$columns,$sorts[$sort].', map_name');
    $sorting = ['sort'=>$sort,'order'=>order_param($order)];
    $kind = get_str('kind', 8);
    if (!in_array($kind, ['normal', 'nade', 'coop'], true)) {
        $kind = '';
    }
    $tier = get_int('tier');
    if ($tier < 1 || $tier > 6) $tier = 0;
    $find = get_str('q', 64);
    // RankedMaps = marked: only the maps that give points
    $ptsFilter = climb_ranked_marked() && climb_scores_known();
    $pts = $ptsFilter && get_str('pts', 1) === '1' ? '1' : '';
    // only the maps with published teleports or launch pads (lib/tele.php)
    $teleOn = tele_server_on($sid);
    $tele = $teleOn && get_str('tele', 1) === '1' ? '1' : '';
    $where = 'server_id = ?';
    $args = [$sid];
    if ($kind !== '') {
        $where .= ' AND kind = ?';
        $args[] = $kind;
    }
    if ($tier > 0) {
        $where .= ' AND tier_used = ?';
        $args[] = $tier;
    }
    if ($pts !== '') {
        $where .= ' AND scores = 1';
    }
    if ($tele !== '') {
        $where .= ' AND ' . tele_exists_sql('cm.map_name', 'cm.server_id');
    }
    if ($find !== '') {
        $where .= ' AND map_name LIKE ?';
        $args[] = like($find);
    }
    $cm = climb_maps_sql();
    $total = $where === 'server_id = ?' ? $all : (int) val("SELECT COUNT(*) FROM $cm cm WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $join = isset($order['rating']) ? map_rating_sort_join('cm','map_name',[$sid]) : '';
    $ratingField = $join ? ', score_sum / vote_count AS rating_steps' : '';
    // the record of the column (PURE, else SAVE; the newer one; SAVE, else PURE) is the admins' choice
    $recordMode = last_record_mode();
    $save = in_array('save', modes_used($sid), true);
    $maps = rows("SELECT cm.*$ratingField, " . climb_record_at_sql('cm', $recordMode) . ' AS record_at, ' . climb_record_at_sql('cm', $recordMode, 'kind')
        . ' AS record_kind, ' . climb_last_finish_sql('cm') . " AS last_finish FROM $cm cm $join WHERE $where ORDER BY $by LIMIT ?, ?", array_merge($args, [$off, $per]));
    $names = names_for(array_merge(array_column($maps, 'pure_wr_id'), array_column($maps, 'save_wr_id')));
    $records = map_record_runs($maps);
    $keep = ['t' => 'climb', 'kind' => $kind, 'tier' => $tier ?: '', 'pts' => $pts, 'tele' => $tele] + $sorting;
    $params = ['p' => 'maps', 'q' => $find] + $keep;
    echo '<div class="toolbar ml-toolbar">' . list_search('maps', $find, t('find_map'), $keep) . '<div class="filters">';
    foreach (['' => t('all'), 'normal' => climb_kind_word('normal'), 'nade' => climb_kind_word('nade'), 'coop' => climb_kind_word('coop')] as $k => $label) {
        echo '<a class="chip' . ($kind === $k ? ' on' : '') . '" href="' . h(url(['kind' => $k] + $params)) . '">' . h($label) . '</a>';
    }
    if ($ptsFilter) {
        echo '<a class="chip' . ($pts !== '' ? ' on' : '') . '" href="' . h(url(['pts' => $pts !== '' ? '' : '1'] + $params)) . '" aria-pressed="' . ($pts !== '' ? 'true' : 'false')
            . '" title="' . h(t('pts_filter_hint')) . '">' . site_icon('star') . ' ' . h(t('pts_filter')) . '</a>';
    }
    if ($teleOn) echo tele_filter_chip(['tele' => $tele !== '' ? '' : '1'] + $params, $tele !== '');
    echo '</div>' . maps_tier_form($tier, $params) . '<div class="filters" role="group" aria-label="' . h(t('ml_order')) . '">';
    // on a phone the headings that order the table are not there; a chosen heading would win over these words
    foreach (['record' => 'maps_last_record', 'easy' => 'order_easy', 'runs' => 'order_played'] as $k => $label) {
        echo '<a class="chip' . (!$order && $sort === $k ? ' on' : '') . '" href="' . h(url(['sort' => $k, 'order' => ''] + $params)) . '">' . h(t($label)) . '</a>';
    }
    echo '</div>' . ($total !== $all ? '<span class="count">' . h(t('shown_of', $total, $all)) . '</span>' : '') . '</div>';
    if (!$maps) {
        echo '<section class="card"><p class="dim">' . h(t($find !== '' || $kind !== '' || $tier > 0 || $pts !== '' || $tele !== '' ? 'search_none' : 'none_yet')) . '</p></section>';
        return;
    }
    $teles = $teleOn ? tele_published_for($sid, array_column($maps, 'map_name')) : [];
    echo '<p class="dim small">* '.h(t('auto_tier')).'</p>';
    $scores=$rated ? map_list_scores($maps,'map_name',[$sid]) : [];
    $mine=$rated ? rating_map_votes($sid,array_column($maps,'map_name')) : [];
    $favs=community_heart_mode()==='toggle' ? community_fav_marks($sid,array_column($maps,'map_name')) : [];
    $head = static fn($key,$label,$cls='') => order_header($key,$label,$order,$params,$cls);
    echo '<section class="card flush"><div class="scroll"><table class="list maps stack-sm"><thead><tr><th class="thumbcell"></th>' . $head('name', t('map'))
        . ($rated ? $head('rating',t('stars_map')) : '')
        . $head('kind',t('kind')) . $head('tier', t('difficulty')) . $head('wr', t('record') . ' PURE', 'r')
        . ($save ? $head('save', t('record') . ' SAVE','r') : '') . maps_record_head($head('record', t('maps_last_record'), 'r wrap'), $recordMode)
        . maps_last_finish_head($head('last', t('maps_last_finish'), 'r wrap')) . $head('finishers', t('finishers'), 'r') . $head('runs', t('runs'), 'r') . $head('first',
        t('first_finish'), 'r wrap') . '</tr></thead><tbody>';
    foreach ($maps as $m) {
        $tier = (int) $m['tier_used'];
        echo '<tr><td class="thumbcell">' . map_thumb_preview($m['map_name'], 'sm', $sid)
            . '</td><td class="mapname-cell cell-main">' . map_link($m['map_name']) . climb_points_badge($m['scores'] ?? null, true)
            . tele_badge($teles[mb_strtolower($m['map_name'], 'UTF-8')] ?? null)
            . '<span class="cell-acts">' . community_list_heart($sid,$m['map_name'],$favs) . list_add_button($sid,$m['map_name']) . '</span></td>'
            . ($rated ? '<td class="map-score">'.map_list_stars($scores,$m['map_name'],[$sid],$mine).'</td>' : '')
            . '<td>' . climb_kind_label((string) $m['kind'], true) . '</td><td><span class="tier t' . $tier . '">'
            . h(tier_name($tier)) . '</span>' . ((int) $m['tier'] === 0 && $tier > 0 ? ' <span class="dim" title="' . h(t('auto_tier'))
            . '">*</span>' : '') . '</td><td class="r">' . wr_cell((int) $m['pure_wr_ticks'], (int) $m['pure_wr_id'], $names,$records[mb_strtolower($m['map_name'])]['pure'] ?? 0)
            . '</td>' . ($save ? '<td class="r">' . wr_cell((int) $m['save_wr_ticks'], (int) $m['save_wr_id'], $names,$records[mb_strtolower($m['map_name'])]['save'] ?? 0) . '</td>' : '')
            . '<td class="r map-record-at">' . maps_record_cell($m['record_at'], $m['record_kind']) . '</td>'
            . '<td class="r map-last-finish">' . ($m['last_finish'] === null ? '<span class="dim">-</span>' : maps_date_text($m['last_finish'])) . '</td><td class="r">'
            . (int) $m['pure_finishers'] . ((int) $m['save_finishers'] > 0 ? ' <span class="dim">+' . (int) $m['save_finishers']
            . '</span>' : '') . '</td><td class="r">' . fmt_num($m['runs']) . '</td><td class="r dim">' . h(fmt_date($m['first_date'],
            false)) . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, $params) . '</section>';
}

// the difficulty of the list of climb maps: a list that sends itself (a button without JavaScript)
function maps_tier_form(int $tier, array $params): string
{
    $out = '<form class="ml-sort-more" method="get" action="' . h(base_path() . 'index.php') . '">';
    if (all_servers_view() || count(cfg('servers', [])) > 1) $out .= '<input type="hidden" name="s" value="' . h(server_scope_param()) . '">';
    foreach ($params as $k => $v) {
        if ($k !== 'tier' && (string) $v !== '') $out .= '<input type="hidden" name="' . h((string) $k) . '" value="' . h((string) $v) . '">';
    }
    $out .= '<select name="tier" data-autosubmit data-apply="' . h(t('ml_apply')) . '" aria-label="' . h(t('difficulty')) . '"><option value="">' . h(t('any_tier')) . '</option>';
    for ($i = 1; $i <= 6; $i++) $out .= '<option value="' . $i . '"' . ($i === $tier ? ' selected' : '') . '>' . h(tier_name($i)) . '</option>';
    return $out . '</select><noscript><button type="submit" class="btn small">' . h(t('ml_apply')) . '</button></noscript></form>';
}

// every map with something on it (all_maps_sql): matches, kills, caps, the time, the last match; sorting, a search, pages
function maps_all_list(int $all): void
{
    $sid = server_id();
    if (!has_table('zs_maps')) {
        echo '<section class="card"><p>' . public_note('no_tables', 'no_tables_admin') . '</p></section>';
        return;
    }
    $sorts = ['name' => ['name ASC', 'name'], 'plays' => ['plays DESC', 'plays'], 'kills' => ['kills DESC', 'kills'],
        'caps' => ['caps DESC', 'caps'], 'time' => ['playtime_sec DESC', 'map_time'], 'last' => ['last_played DESC', 'last_played']];
    $columns = ['name'=>'name','plays'=>'plays','kills'=>'kills','caps'=>'caps','time'=>'playtime_sec','last'=>'last_played'];
    // a climb server counts neither matches nor kills
    $fights = server_mode() !== 'climb';
    if (!$fights) unset($sorts['plays'], $sorts['kills'], $columns['plays'], $columns['kills']);
    $sort = get_str('sort', 8);
    if (!isset($sorts[$sort])) {
        $sort = $fights ? 'plays' : 'time';
    }
    $rated = has_table('zs_web_ratings');
    if ($rated) $columns['rating']='(rating_steps IS NULL), rating_steps';
    $order = table_order($columns);
    $by = table_order_sql($order,$columns,$sorts[$sort][0].', name');
    $sorting = ['sort'=>$sort,'order'=>order_param($order)];
    $find = get_str('q', 64);
    $where = 'server_id = ?';
    $args = [$sid];
    if ($find !== '') {
        $where .= ' AND name LIKE ?';
        $args[] = like($find);
    }
    $am = all_maps_sql();
    $total = $where === 'server_id = ?' ? $all : (int) val("SELECT COUNT(*) FROM $am am WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $join = isset($order['rating']) ? map_rating_sort_join('am','name',[$sid]) : '';
    $ratingField = $join ? ', score_sum / vote_count AS rating_steps' : '';
    $maps = rows("SELECT name, plays, kills, caps, playtime_sec, last_played$ratingField FROM $am am $join WHERE $where ORDER BY $by LIMIT ?, ?", array_merge($args, [$off, $per]));
    echo '<div class="toolbar">' . list_search('maps', $find, t('find_map'), ['t' => 'all'] + $sorting)
        . ($total !== $all ? '<span class="count">' . h(t('shown_of', $total, $all)) . '</span>' : '') . '</div>';
    if (!$maps) {
        echo '<section class="card"><p class="dim">' . h(t($find !== '' ? 'search_none' : 'none_yet')) . '</p></section>';
        return;
    }
    $params = ['p' => 'maps', 't' => 'all', 'q' => $find] + $sorting;
    $scores=$rated ? map_list_scores($maps,'name',[$sid]) : [];
    $mine=$rated ? rating_map_votes($sid,array_column($maps,'name')) : [];
    $favs=community_heart_mode()==='toggle' ? community_fav_marks($sid,array_column($maps,'name')) : [];
    echo '<section class="card flush"><div class="scroll"><table class="list maps"><thead><tr><th class="thumbcell"></th>';
    foreach ($sorts as $key => [, $label]) {
        $title = $key === 'name' ? 'map' : (in_array($key,['kills','caps'],true) ? 'st_'.$key : $label);
        echo order_header($key,t($title),$order,$params,$key === 'name' ? '' : 'r');
        if ($key==='name' && $rated) echo order_header('rating',t('stars_map'),$order,$params);
    }
    echo '</tr></thead><tbody>';
    foreach ($maps as $m) {
        echo '<tr><td class="thumbcell">' . map_thumb_preview($m['name'], 'sm', $sid) . '</td><td class="mapname-cell">'.map_link($m['name'])
            . '<span class="cell-acts">'.community_list_heart($sid,$m['name'],$favs).list_add_button($sid,$m['name']).'</span></td>'
            . ($rated ? '<td class="map-score">'.map_list_stars($scores,$m['name'],[$sid],$mine).'</td>' : '')
            . ($fights ? '<td class="r">' . fmt_num($m['plays']) . '</td><td class="r">' . fmt_num($m['kills']) . '</td>' : '')
            . '<td class="r">' . fmt_num($m['caps']) . '</td><td class="r">' . h(fmt_hours($m['playtime_sec'])) . '</td><td class="r dim">'
            . h(fmt_date($m['last_played'], false)) . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, $params + ['sort' => $sort]) . '</section>';
}

// The orders of the list of climb maps: [the sort= words of the older links => ORDER BY, the sortable headings =>
// their expression]. 'record', the date of the map's last record (record_at, climb_record_at_sql), first: the
// newest records first, maps without a record last (in both directions of its heading). 'easy' for somebody new: the
// difficulty is often the automatic one, so among equally easy maps the ones most players finished, then the shortest.
function maps_climb_orders(): array
{
    $sorts = ['record' => '(record_at IS NULL), record_at DESC', 'name' => 'map_name ASC', 'tier' => 'tier_used DESC, map_name ASC', 'runs' => 'runs DESC',
        'easy' => 'tier_used = 0, tier_used, pure_finishers DESC, pure_wr_ticks = 0, pure_wr_ticks',
        'finishers' => 'pure_finishers DESC, map_name ASC', 'wr' => 'pure_wr_ticks = 0, pure_wr_ticks ASC', 'first' => 'first_date DESC',
        'last' => '(last_finish IS NULL), last_finish DESC'];
    $columns = ['name'=>'map_name','kind'=>'kind','tier'=>'tier_used','runs'=>'runs','finishers'=>'pure_finishers',
        'wr'=>'(pure_wr_ticks=0), pure_wr_ticks','save'=>'(save_wr_ticks=0), save_wr_ticks','record'=>'(record_at IS NULL), record_at','first'=>'first_date',
        'last'=>'(last_finish IS NULL), last_finish'];
    return [$sorts, $columns];
}

// when anyone last finished the map. Every finish of a logged-in player is a run (a slower one too); a run that
// waited for review counts, so does one a faster run of the same player replaced while it waited (superseded); a
// rejected one does not. PURE, SAVE and coop.
function climb_last_finish_sql(string $m): string
{
    return "(SELECT MAX(r.run_date) FROM zs_climb_runs r WHERE r.server_id = $m.server_id AND r.map_name = $m.map_name AND r.status <> 'rejected')";
}

// the heading of the column of the last finish with what it means in its tooltip (before how to sort)
function maps_last_finish_head(string $th): string
{
    return (string) preg_replace_callback('/ title="([^"]*)"/', static fn(array $x): string => ' title="' . h(t('maps_last_finish_tip')) . ' · ' . $x[1] . '"', $th, 1);
}

// when the map's last record was set: the date of the best time of the holder of its PURE or SAVE record
// (zs_climb_times.best_date of pure_wr_id / save_wr_id, only while the record exists). Which of the two, by the
// admins' choice ($mode, lib/site_settings.php last_record_mode): 'pure' - PURE, SAVE when the map has no PURE record;
// 'pure_only' / 'save_only' - that record only; 'save' - SAVE, PURE when the map has no SAVE record; 'newer' - the newer
// one, PURE on the same second; 'better' - the one with the lower time of the map's records (pure_wr_ticks,
// save_wr_ticks: server ticks from the first move to the capture in both modes), PURE on equal times. Only 'better'
// compares the times. $what 'date': the date; 'kind': the climb_mode of that record ('pure', 'save'); both NULL without
// a record. $m: the alias of zs_climb_maps or climb_maps_sql; one or two lookups of the key of zs_climb_times a map.
function climb_record_at_sql(string $m, string $mode, string $what = 'date'): string
{
    $pure = "(t.climb_mode = 'pure' AND t.account_id = $m.pure_wr_id AND $m.pure_wr_ticks > 0)";
    $save = "(t.climb_mode = 'save' AND t.account_id = $m.save_wr_id AND $m.save_wr_ticks > 0)";
    [$which, $first] = ['pure' => ["$pure OR $save", "(t.climb_mode = 'pure') DESC"], 'save' => ["$pure OR $save", "(t.climb_mode = 'save') DESC"],
        'pure_only' => [$pure, ''], 'save_only' => [$save, ''],
        // the record times compared in WHERE (an ORDER BY of a subquery may not see the outer row everywhere): one record
        'better' => ["($pure AND ($m.save_wr_ticks <= 0 OR $m.pure_wr_ticks <= $m.save_wr_ticks)) OR ($save AND ($m.pure_wr_ticks <= 0 OR $m.save_wr_ticks < $m.pure_wr_ticks))", '']][$mode]
        ?? ["$pure OR $save", "t.best_date DESC, (t.climb_mode = 'pure') DESC"];
    return '(SELECT ' . ($what === 'kind' ? 't.climb_mode' : 't.best_date') . " FROM zs_climb_times t WHERE t.server_id = $m.server_id AND t.map_name = $m.map_name"
        . " AND t.best_date IS NOT NULL AND ($which)" . ($first !== '' ? " ORDER BY $first" : '') . ' LIMIT 1)';
}

// the heading of the column of the last record with what it means in its tooltip (before how to sort):
// the meaning of the admins' choice
function maps_record_head(string $th, string $mode): string
{
    $tip = t(in_array($mode, ['pure', 'pure_only', 'save_only', 'save', 'better'], true) ? 'maps_last_record_tip_' . $mode : 'maps_last_record_tip');
    return (string) preg_replace_callback('/ title="([^"]*)"/', static fn(array $x): string => ' title="' . h($tip) . ' · ' . $x[1] . '"', $th, 1);
}

// the date of the last record with the record it comes from (PURE or SAVE) in a small mark beside it
function maps_record_cell(?string $at, ?string $kind): string
{
    if ($at === null) return '<span class="dim">-</span>';
    $mode = strtoupper((string) $kind);
    return maps_date_text($at, in_array($mode, ['PURE', 'SAVE'], true) ? ' <span class="mode" title="' . h(t('maps_record_of', $mode)) . '">' . $mode . '</span>' : '');
}

// a date and time of the Climb maps list that may break between the day and the time (with what follows the
// time: the mark of a record), so the list keeps all its columns in a narrower window without scrolling
function maps_date_text(string $at, string $after = ''): string
{
    $text = fmt_date($at);
    $cut = strrpos($text, ' ');
    if ($cut === false) return '<span class="nowrap">' . h($text) . $after . '</span>';
    return '<span class="nowrap">' . h(substr($text, 0, $cut)) . '</span> <span class="nowrap">' . h(substr($text, $cut + 1)) . $after . '</span>';
}
