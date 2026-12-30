<?php
// the points of climb maps and the shares of finishes.
// [Climb] RankedMaps of the library: all = every map but a broken one gives points, marked = only the maps an
// admin marked (zs_climb_maps.ranked = 1; scores = 1 when the map gives points now). The rules of the points
// come with the server's data (climb_points). An admin marks one map on its page (decision 'ranked', 1 or 0)
// or many in Admin → Maps (decision 'rankedbulk': rotation, tiered or clear); the library answers in the row.
// The shares of finishes count players, not attempts, so nobody lowers them by pressing R again and again:
// a map - players with a finish / players with an attempt, a profile - maps finished / maps tried, a server -
// players with a finish / players with an attempt (PURE and SAVE; COOP shows its finishes only).
declare(strict_types=1);

const CLIMB_RANKED_BULK = ['rotation', 'tiered', 'clear'];
// the bases of the difficulties and the bonuses of the places when the server does not send its own (the
// defaults of the library)
const CLIMB_POINTS_DEFAULT = ['tier_base' => [10, 25, 50, 90, 150, 250], 'time_exp' => 2, 'rank_bonus' => [50, 30, 20, 10],
    'bonus_min' => 5, 'save_pct' => 30, 'ranked_maps' => 'all', 'ranked_count' => 0, 'auto_tier' => false];

// The rules of the points as the server sends them (zs_server.data: climb_points), [] when it sends none. Nearly every
// page of a climb server asks for them: this part alone is read, and a change shows within a minute.
function climb_points_info(): array
{
    static $memo = [];
    $sid = server_id();
    if (isset($memo[$sid])) return $memo[$sid];
    if (!has_table('zs_server') || !has_column('zs_server', 'data')) return $memo[$sid] = [];
    try {
        $memo[$sid] = cached_for('climb-points.' . $sid, 60, static function () use ($sid): array {
            $rules = val("SELECT CASE WHEN JSON_VALID(data) THEN JSON_EXTRACT(data, '$.climb_points') END FROM zs_server WHERE server_id = ?", [$sid]);
            $rules = is_string($rules) ? json_decode($rules, true) : null;
            return is_array($rules) ? $rules : [];
        });
    } catch (PDOException $e) {
        $memo[$sid] = [];
    }
    return $memo[$sid];
}

function climb_ranked_marked(): bool
{
    return (climb_points_info()['ranked_maps'] ?? 'all') === 'marked';
}

// the library writes zs_climb_maps.scores and ranked (since 7.5.0)
function climb_scores_known(): bool
{
    return climb_ready() && has_column('zs_climb_maps', 'scores') && has_column('zs_climb_maps', 'ranked');
}

// RankedMaps = marked: a time of zs_climb_times ($table) on a map that gives points - a map without points
// counts for no maps, records or places of an account, as in the game; '' when every map counts (RankedMaps = all,
// a broken map as well). $marked: the rule of another server than the one of the page (the account page).
function climb_counted_cond(string $table = 'zs_climb_times', ?bool $marked = null): string
{
    if (!($marked ?? climb_ranked_marked()) || !climb_scores_known()) return '';
    return "EXISTS (SELECT 1 FROM zs_climb_maps sm WHERE sm.server_id = $table.server_id AND sm.map_name = $table.map_name AND sm.scores = 1)";
}

function climb_counted_sql(string $table = 'zs_climb_times', ?bool $marked = null): string
{
    $cond = climb_counted_cond($table, $marked);
    return $cond === '' ? '' : ' AND ' . $cond;
}

// the servers of $sids whose climb points go by RankedMaps = marked (from the data each one sends)
function climb_marked_servers(array $sids): array
{
    $sids = array_values(array_unique(array_filter(array_map('intval', $sids), static fn(int $s): bool => $s > 0)));
    if (!$sids || !climb_scores_known() || !has_table('zs_server') || !has_column('zs_server', 'data')) return [];
    $marked = [];
    try {
        foreach (rows("SELECT server_id, CASE WHEN JSON_VALID(data) THEN JSON_UNQUOTE(JSON_EXTRACT(data, '$.climb_points.ranked_maps')) END AS rule
            FROM zs_server WHERE server_id IN (" . implode(',', $sids) . ')') as $r) {
            if ($r['rule'] === 'marked') $marked[(int) $r['server_id']] = true;
        }
    } catch (PDOException $e) {
        return [];
    }
    return $marked;
}

// the hint of "Attempts completed": when a run is an attempt on this server, and that older numbers had every start
function climb_attempt_hint(): string
{
    $cp = climb_points_info();
    if (!isset($cp['attempt_seconds'])) return t('att_hint_old');
    $secs = (int) $cp['attempt_seconds'];
    $px = (int) $cp['attempt_px'];
    $limit = (int) ($cp['attempts_minute'] ?? 0);
    if ($secs <= 0 && $px <= 0 && $limit <= 0) return t('att_hint_every');
    $after = array_merge($secs > 0 ? [t('att_secs', $secs)] : [], $px > 0 ? [t('att_px', $px)] : []);
    $text = $after ? t('att_hint', implode(t('att_or'), $after), $limit > 0 ? t('att_limit', $limit) : '') : t('att_hint_start', $limit > 0 ? t('att_limit', $limit) : '');
    return $text;
}

// the share of attempts with a finish as a tile, with the rule above as its hint
function climb_share_hint_tile($finishes, $started): array
{
    return ['value' => climb_finish_share($finishes, $started), 'title' => climb_attempt_hint()];
}

// the badge of a map: "Points" (RankedMaps = marked, a marked map) or "No points" (a map that gives none);
// nothing for a map that gives points while every map does. A list shows only what differs from the rule of the
// server ($exceptions): the maps that give points under marked, the ones that give none under all.
function climb_points_badge($scores, bool $exceptions = false): string
{
    if ($scores === null || !climb_scores_known()) return '';
    $marked = climb_ranked_marked();
    if ((int) $scores === 1) {
        return $marked ? '<span class="badge ok pts-badge" title="' . h(t('pts_yes_hint')) . '">' . site_icon('star') . ' ' . h(t('pts_yes')) . '</span>' : '';
    }
    if ($exceptions && $marked) return '';
    return '<span class="badge pts-badge pts-none" title="' . h(t($marked ? 'pts_no_hint_marked' : 'pts_no_hint_broken')) . '">'
        . h(t('pts_no')) . '</span>';
}

// the base of the points of a difficulty (1-6) on this server
function climb_tier_base(int $tier): int
{
    $base = climb_points_info()['tier_base'] ?? null;
    if (!is_array($base) || count($base) !== 6) $base = CLIMB_POINTS_DEFAULT['tier_base'];
    return $tier >= 1 && $tier <= 6 ? (int) $base[$tier - 1] : (int) $base[0];
}

// the tile of a map's page: does it give points, its difficulty and the base of it
function climb_points_tile(array $m): ?array
{
    if (!climb_scores_known() || !array_key_exists('scores', $m)) return null;
    $tier = (int) $m['tier_used'];
    $yes = (int) $m['scores'] === 1;
    return ['value' => t($yes ? 'pts_tile_yes' : 'pts_tile_no'),
        'detail' => $yes ? t('pts_tile_detail', tier_name(max(1, $tier)), fmt_num(climb_tier_base(max(1, $tier)))) : t(climb_ranked_marked() ? 'pts_no_hint_marked' : 'pts_no_hint_broken')];
}

// the card with the rules of the points (the page of the climbers): closed, the numbers of this server
function climb_points_rules_card(): string
{
    $cp = climb_points_info();
    $sent = $cp !== [];
    $cp += CLIMB_POINTS_DEFAULT;
    $base = is_array($cp['tier_base']) && count($cp['tier_base']) === 6 ? array_map('intval', $cp['tier_base']) : CLIMB_POINTS_DEFAULT['tier_base'];
    $bonus = is_array($cp['rank_bonus']) && count($cp['rank_bonus']) === 4 ? array_map('intval', $cp['rank_bonus']) : CLIMB_POINTS_DEFAULT['rank_bonus'];
    $marked = $cp['ranked_maps'] === 'marked';
    $seasons = url(['p' => 'seasons'] + (server_mode() === 'climb' ? [] : ['kind' => 'climb']));
    $html = '<details class="card fold-card points-rules" id="points-rules"><summary>' . site_icon('question') . '<strong>' . h(t('pts_rules_title'))
        . '</strong><span>' . h(t($marked ? 'pts_rules_sum_marked' : 'pts_rules_sum_all')) . '</span></summary><div class="points-rules-body">';
    if (!$sent) $html .= '<p class="note info">' . h(t('pts_rules_defaults')) . '</p>';
    // the exponent as the settings write it: 2, 1.5 (the site's numbers have a point, in Polish too)
    $exp = rtrim(rtrim(number_format((float) $cp['time_exp'], 2, '.', ''), '0'), '.');
    $html .= '<p>' . h(implode(' ', array_map(static fn(string $m): string => t('mode_hint_' . $m), MODES))) . '</p><p>' . h(t('pts_rules_formula', $exp))
        . '</p><div class="pts-bases" role="list">';
    for ($tier = 1; $tier <= 6; $tier++) {
        $html .= '<div class="pts-base" role="listitem"><span class="tier t' . $tier . '">' . h(tier_name($tier)) . '</span><strong class="mono">'
            . fmt_num($base[$tier - 1]) . '</strong></div>';
    }
    $html .= '</div><ul class="pts-rules-list">'
        . '<li>' . h(t('pts_rules_bonus', $bonus[0], $bonus[1], $bonus[2], $bonus[3], (int) $cp['bonus_min'])) . '</li>'
        . '<li>' . h(t('pts_rules_best')) . '</li>'
        . '<li>' . h(t('pts_rules_modes', (int) $cp['save_pct'])) . '</li>'
        . '<li>' . h($marked ? t('pts_rules_marked', (int) $cp['ranked_count']) : t('pts_rules_all')) . '</li>'
        . '<li>' . h(t(!empty($cp['auto_tier']) ? 'pts_rules_auto' : 'pts_rules_tier1')) . '</li>'
        . '<li>' . h(t('pts_rules_alltime')) . ' <a href="' . h($seasons) . '">' . h(t('seasons_title')) . '</a></li>'
        . '<li>' . h(t('pts_rules_game')) . '</li></ul></div></details>';
    return $html;
}

// the switch above the table of the climbers: the points of all time here, the season's on the page of seasons
function climb_points_switch(): string
{
    $seasons = url(['p' => 'seasons'] + (server_mode() === 'climb' ? [] : ['kind' => 'climb']));
    return '<nav class="chips pts-switch" aria-label="' . h(t('pts_switch')) . '"><span class="chip on" aria-current="page">' . h(t('pts_alltime'))
        . '</span><a class="chip" href="' . h($seasons) . '">' . site_icon('seasons') . ' ' . h(t('pts_season')) . '</a></nav>';
}

// players with a finish of the map in a mode and players with an attempt there (each once)
function climb_map_players(int $sid, string $map, string $mode): array
{
    $r = row('SELECT SUM(best_ticks > 0) fin, SUM(runs > 0 OR best_ticks > 0) tried FROM zs_climb_times WHERE server_id = ? AND map_name = ? AND climb_mode = ?',
        [$sid, $map, $mode]);
    return [(int) ($r['fin'] ?? 0), (int) ($r['tried'] ?? 0)];
}

// a share as a tile: "X / Y" and the percent below it ('–' without players)
function climb_share_tile(int $done, int $of, string $detail): array
{
    return ['value' => $of > 0 ? fmt_num($done) . ' / ' . fmt_num($of) : '–', 'detail' => $of > 0 ? climb_finish_share($done, $of) . ' · ' . $detail : $detail];
}

// ---------------- the decisions of an admin ----------------

function climb_ranked_ready(): bool
{
    return climb_scores_known() && has_table('zs_climb_decisions') && has_column('zs_climb_decisions', 'map_name')
        && has_column('zs_climb_decisions', 'value');
}

// the website may change maps of this server ([Climb] ReviewSource both or web); with game only /climb_ranked does
function climb_web_edits(int $sid): bool
{
    if (!has_column('zs_server', 'climb_review_web')) return true;
    $v = val('SELECT climb_review_web FROM zs_server WHERE server_id = ?', [$sid]);
    return $v === null || (int) $v !== 0;
}

// the newest decision about the points of the map, or the newest bulk one when $map is ''
function climb_ranked_last(int $sid, string $map = ''): ?array
{
    static $seen = [];
    $key = $sid . "\n" . mb_strtolower($map, 'UTF-8');
    if (array_key_exists($key, $seen)) return $seen[$key];
    $sql = 'SELECT id, action, map_name, value, created_at, applied_at, result, ' . server_op_ages_sql() . ' FROM zs_climb_decisions WHERE server_id = ? AND run_id = 0 AND ';
    return $seen[$key] = $map === '' ? row($sql . "action = 'rankedbulk' ORDER BY id DESC LIMIT 1", [$sid])
        : row($sql . "action = 'ranked' AND map_name = ? ORDER BY id DESC LIMIT 1", [$sid, $map]);
}

// the server's answer in the words of the page: [badge class, text]
function climb_ranked_answer(array $d): array
{
    if ($d['applied_at'] === null) {
        $late = server_op_since($d, 'created_at') > SERVER_OP_LATE;
        return ['info', t($late ? 'pts_late' : 'map_reset_waiting', fmt_date($d['created_at']))];
    }
    $res = (string) $d['result'];
    $when = fmt_date($d['applied_at']);
    if (str_starts_with($res, 'ok')) {
        if ($d['action'] === 'ranked') return ['ok', t((string) $d['value'] === '1' ? 'pts_done_on' : 'pts_done_off', $when)];
        $n = preg_match('/(\d+)/', $res, $m) ? (int) $m[1] : 0;
        return ['ok', t('pts_bulk_done_' . (in_array($d['value'], CLIMB_RANKED_BULK, true) ? $d['value'] : 'clear'), $when, $n)];
    }
    $detail = (string) preg_replace('/^refused:\s*/', '', $res);
    $why = match (true) {
        str_contains($detail, 'ReviewSource') => t('pts_game_only'),
        str_contains($detail, '[Climb] is off') => t('pts_climb_off'),
        str_contains($detail, 'the action is'), str_contains($detail, 'ranked is') => t('pts_old'),
        str_contains($detail, 'maps list is not known') => t('pts_list_unknown'),
        default => $detail,
    };
    return ['bad', t('map_reset_refused', $when, $why)];
}

// the admin's switch in the header of a map's page: give points / take them away (or a badge while it waits). Only on a server
// where the marked maps alone give points ([Climb] RankedMaps = marked): elsewhere every map gives them and it would do nothing
function map_ranked_action(int $sid, array $m): string
{
    if (!is_admin() || all_servers_view() || !climb_ranked_ready() || !array_key_exists('ranked', $m) || !climb_ranked_marked()) return '';
    $map = (string) $m['map_name'];
    $last = climb_ranked_last($sid, $map);
    if ($last !== null && $last['applied_at'] === null) {
        return '<span class="badge info map-reset-badge" title="' . h(climb_ranked_answer($last)[1]) . '">' . site_icon('pending') . ' '
            . h(t('pts_queued')) . '</span>';
    }
    $on = (int) $m['ranked'] === 1;
    if (!climb_web_edits($sid)) {
        return '<span class="badge map-reset-badge" title="' . h(t('pts_game_only_hint', $map)) . '">' . site_icon('star') . ' ' . h(t($on ? 'pts_marked' : 'pts_unmarked')) . '</span>';
    }
    $server = registered_servers()[$sid]['name'] ?? server_name();
    $question = t($on ? 'pts_off_question' : 'pts_on_question', $map, $server);
    return '<form method="post" class="rotation-action map-ranked" action="' . h(url(['s' => $sid, 'p' => 'admin', 'a' => 'ranked'])) . '"'
        . ' data-title="' . h(t($on ? 'pts_off_title' : 'pts_on_title', $map)) . '" data-confirm="' . h($question) . '"' . ($on ? '' : ' data-safe') . '>' . csrf_field()
        . '<input type="hidden" name="map" value="' . h($map) . '"><input type="hidden" name="value" value="' . ($on ? '0' : '1') . '">'
        . '<button class="btn small" type="submit">' . site_icon('star') . ' ' . h(t($on ? 'pts_off_btn' : 'pts_on_btn')) . '</button></form>';
}

// what the server answered lately, for the admins under the map's header (a day, a refusal a week)
function map_ranked_note(int $sid, string $map): string
{
    if (!is_admin() || all_servers_view() || !climb_ranked_ready()) return '';
    $last = climb_ranked_last($sid, $map);
    if ($last === null || $last['applied_at'] === null) return '';
    [$class, $text] = climb_ranked_answer($last);
    if (server_op_since($last, 'applied_at') > ($class === 'ok' ? 86400 : 7 * 86400)) return '';
    return '<p class="note ' . ($class === 'ok' ? 'ok' : 'warn') . ' map-reset-note" role="status">' . site_icon($class === 'ok' ? 'check' : 'warning')
        . ' ' . h($text) . '</p>';
}

// how many maps each bulk action would mark: the maps of the rotation the website keeps (null when it keeps none),
// the maps with a difficulty from an admin, the maps marked now
function climb_ranked_counts(int $sid): array
{
    $r = row("SELECT SUM(tier BETWEEN 1 AND 6 AND ranked = 0) tiered, SUM(ranked = 1) marked, SUM(scores = 1) scoring FROM zs_climb_maps WHERE server_id = ?", [$sid]);
    $rotation = null;
    if (rotation_ready($sid)) {
        $names = [];
        foreach (rotation_catalog($sid)['rows'] ?? [] as $row) {
            if (is_array($row) && is_string($row['name'] ?? null)) $names[mb_strtolower($row['name'], 'UTF-8')] = true;
        }
        $rotation = count($names);
        if ($names) {
            // the maps of the rotation the copy knows as broken or as marked already stay out
            foreach (rows("SELECT map_name, kind, ranked FROM zs_climb_maps WHERE server_id = ? AND (kind = 'broken' OR ranked = 1)", [$sid]) as $m) {
                if (isset($names[mb_strtolower((string) $m['map_name'], 'UTF-8')])) $rotation--;
            }
        }
    }
    return ['rotation' => $rotation, 'tiered' => (int) ($r['tiered'] ?? 0), 'marked' => (int) ($r['marked'] ?? 0), 'scoring' => (int) ($r['scoring'] ?? 0)];
}

// Admin → Maps: the mode of the server, the maps that give points, and the three bulk actions with their counts
function climb_ranked_admin_card(int $sid): string
{
    if (!climb_ranked_ready()) return '';
    $c = climb_ranked_counts($sid);
    $marked = climb_ranked_marked();
    $html = '<section class="card ranked-card" id="ranked-maps"><h2>' . site_icon('star') . ' ' . h(t('pts_admin_title')) . '</h2>'
        . '<p>' . h(t($marked ? 'pts_admin_marked' : 'pts_admin_all', $c['scoring'], $c['marked'])) . ' <span class="dim">' . h(t('pts_admin_switch')) . '</span>'
        // the key in Admin → Game settings, where it changes
        . (game_settings_ready() ? ' <a href="' . h(url(['p' => 'admin', 'a' => 'gamesettings'])) . '#gs-climb-rankedmaps">' . h(t('pts_admin_switch_link')) . '</a>' : '') . '</p>';
    if ($marked && $c['marked'] === 0) $html .= '<p class="note warn">' . site_icon('warning') . ' ' . h(t('pts_admin_none')) . '</p>';
    $last = climb_ranked_last($sid);
    if ($last !== null) {
        [$class, $text] = climb_ranked_answer($last);
        $html .= '<p class="small"><span class="badge ' . $class . '">' . h(t($class === 'ok' ? 'maps_reset_state_ok' : ($class === 'info' ? 'pts_queued' : 'refused')))
            . '</span> ' . h($text) . '</p>';
    }
    if (!climb_web_edits($sid)) return $html . '<p class="note info">' . h(t('pts_game_only_admin')) . '</p></section>';
    $waiting = $last !== null && $last['applied_at'] === null;
    $html .= '<div class="ranked-bulk">';
    foreach (CLIMB_RANKED_BULK as $what) {
        $n = $c[$what === 'clear' ? 'marked' : $what];
        $count = $n === null ? t('pts_bulk_count_unknown') : t($what === 'clear' ? 'pts_bulk_count_clear' : 'pts_bulk_count', $n);
        $empty = $n === 0;
        $html .= '<form method="post" class="ranked-bulk-form" action="' . h(url(['s' => $sid, 'p' => 'admin', 'a' => 'rankedbulk'])) . '"'
            . ' data-title="' . h(t('pts_bulk_' . $what)) . '" data-confirm="' . h(t('pts_bulk_q_' . $what, $count)) . '"' . ($what === 'clear' ? '' : ' data-safe') . '>' . csrf_field()
            . '<input type="hidden" name="value" value="' . $what . '"><button class="btn' . ($what === 'clear' ? ' bad' : '') . '" type="submit"'
            . ($waiting || $empty ? ' disabled' : '') . '>' . site_icon($what === 'clear' ? 'wipe' : 'star') . ' ' . h(t('pts_bulk_' . $what)) . '</button>'
            . '<small class="dim">' . h(t('pts_bulk_help_' . $what)) . ' · ' . h($count) . '</small></form>';
    }
    return $html . '</div></section>';
}

// POST p=admin&a=ranked (map, value 1|0) and p=admin&a=rankedbulk (value rotation|tiered|clear)
function admin_climb_ranked(bool $bulk): void
{
    $sid = server_id();
    $map = $bulk ? '' : post_str('map', 64);
    $back = $bulk ? url(['p' => 'admin', 'a' => 'maps']) . '#ranked-maps' : url(['s' => $sid, 'p' => 'map', 'map' => $map]);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        page_error(405, t('adm_bad_action'));
        return;
    }
    if (!csrf_ok()) {
        flash('bad', t('form_expired'));
        redirect($back);
    }
    $value = post_str('value', 10);
    if (!climb_ranked_ready() || ($bulk ? !in_array($value, CLIMB_RANKED_BULK, true) : !in_array($value, ['0', '1'], true))) {
        flash('bad', t('adm_bad_action'));
        redirect($back);
    }
    if (!climb_web_edits($sid)) {
        flash('warn', t($bulk ? 'pts_game_only_admin' : 'pts_game_only_hint', $map));
        redirect($back);
    }
    if (!$bulk) {
        // the name as the copy has it: the page links the same way
        $name = val('SELECT map_name FROM zs_climb_maps WHERE server_id = ? AND map_name = ?', [$sid, $map]);
        if (!is_string($name) || $name === '') {
            flash('bad', t('no_map_any'));
            redirect(url(['p' => 'admin', 'a' => 'maps']));
        }
        $map = $name;
    }
    $last = climb_ranked_last($sid, $map);
    if ($last !== null && $last['applied_at'] === null) {
        flash('info', t('pts_already'));
        redirect($back);
    }
    try {
        climb_decision_add($sid, $bulk ? 'rankedbulk' : 'ranked', $map, $value, admin_name());
        flash('ok', $bulk ? t('pts_bulk_sent', t('pts_bulk_' . $value)) : t($value === '1' ? 'pts_on_sent' : 'pts_off_sent', $map));
    } catch (Throwable $e) {
        error_log('ZitroStats website: climb points: ' . $e->getMessage());
        flash('bad', t('failed'));
    }
    redirect($back);
}
