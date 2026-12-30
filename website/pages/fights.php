<?php
// the pages of the fight log - ?p=fights (the server's list) and ?p=fight&id=N (one
// fight: what !lastfight showed in the game, in the third person, so the same page serves the victim and the
// killer) - and its two cards: "Fights" of a profile (pages/player.php) and "Last fights" of the server page
// (pages/server.php). The data and the rules of privacy are in lib/fightlog.php. Never indexed by search engines,
// at most FL_RATE requests a minute of one network; the lists come from a cache of 30 seconds.
declare(strict_types=1);

// The start of both pages: noindex, the limit of requests, a log to show; false when the answer is given already
function fl_page_open(int $sid): bool
{
    header('X-Robots-Tag: noindex, nofollow');
    if (!client_rate_ok('fights', FL_RATE, 60)) client_rate_refuse(60);
    if (!fl_on($sid)) {
        page_error(404, t('fl_off'));
        return false;
    }
    return true;
}

// a weapon chosen in a filter: one of Soldat's numbers the log knows, -1 for every weapon
function fl_weapon_arg(string $key): int
{
    $w = get_int($key, -1);
    return $w >= 0 && isset(FL_WEAPONS[$w]) ? $w : -1;
}

// the name of a weapon in a list of choices (the thrown knife apart from the knife)
function fl_weapon_choice(int $w): string
{
    return $w === 53 ? t('fl_weapon_thrown', fl_weapon_name($w)) : fl_weapon_name($w);
}

function fl_signed(int $n): string
{
    return $n > 0 ? '+' . fmt_num($n) : ($n < 0 ? "\u{2212}" . fmt_num(-$n) : '0');
}

// The rows of a list. $mode: 'list' (the server's: when, victim, killer, weapon, zone, distance, map), 'mini' (the
// card of the server page), 'deaths' or 'kills' (the card of a profile: the other side and the points)
function fl_rows_table(array $rows, string $mode): string
{
    $card = $mode === 'deaths' || $mode === 'kills';
    $head = '<th>' . h(t('fl_col_when')) . '</th>';
    if ($card) {
        $head .= '<th>' . h(t($mode === 'kills' ? 'fl_col_victim' : 'fl_col_killer')) . '</th>';
    } else {
        $head .= '<th>' . h(t('fl_col_victim')) . '</th><th>' . h(t('fl_col_killer')) . '</th>';
    }
    $head .= '<th>' . h(t('fl_col_weapon')) . '</th>';
    if ($mode !== 'mini') $head .= '<th>' . h(t('fl_col_zone')) . '</th><th class="r">' . h(t('fl_col_dist')) . '</th><th>' . h(t('fl_col_map')) . '</th>';
    if ($card) $head .= '<th class="r">' . h(t('fl_col_points')) . '</th>';
    $out = '<div class="scroll"><table class="list stack-sm fl-list"><thead><tr>' . $head . '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $when = '<a href="' . h(url(['p' => 'fight', 'id' => $r['id']])) . '" title="' . h(t('fl_fight_no', fmt_num($r['id']))) . '">' . h(fmt_date($r['at'])) . '</a>';
        $marks = ($r['kind'] === FLK_TEAM ? ' <span class="badge warn">' . h(t('fl_team_short')) . '</span>' : '')
            . (($r['flags'] & FLF_COUNTED) === 0 ? ' <span class="badge info" title="' . h(t('fl_not_counted')) . '">' . h(t('fl_uncounted_short')) . '</span>' : '');
        $out .= '<tr><td class="cell-main">' . $when . $marks . '</td>';
        if ($card) {
            $out .= '<td>' . fl_who($mode === 'kills' ? $r['victim'] : $r['killer']) . '</td>';
        } else {
            $out .= '<td>' . fl_who($r['victim']) . '</td><td>' . fl_who($r['killer']) . ($r['kind'] === FLK_LEFT ? ' <span class="dim small">' . h(t('fl_left_short')) . '</span>' : '') . '</td>';
        }
        $out .= '<td>' . h(fl_weapon_name($r['weapon'])) . '</td>';
        if ($mode !== 'mini') {
            $out .= '<td>' . h(fl_zone($r['zone'], ($r['flags'] & FLF_ZONE_EST) !== 0)) . '</td><td class="r">' . h(fl_meters($r['dist'], ($r['flags'] & FLF_DIST_EST) !== 0))
                . '</td><td>' . h($r['map']) . '</td>';
        }
        if ($card) $out .= '<td class="r">' . h(fl_signed($mode === 'kills' ? $r['gained'] : -$r['lost'])) . '</td>';
        $out .= '</tr>';
    }
    return $out . '</tbody></table></div>';
}

// ?p=fights: the newest fights of the server, 30 a page, by the number of the fight ("Older" goes on below the last)
function page_fights(): void
{
    $sid = server_id();
    if (!fl_page_open($sid)) return;
    $weapon = fl_weapon_arg('w');
    $team = get_str('team', 1) === '1';
    $before = max(0, get_int('before'));
    [$rows, $next] = fl_list($sid, $weapon, $team, $before);
    $title = t('fl_list_title');
    page_head($title, 'fights', t('fl_list_lead'));
    echo '<h1>' . site_icon('fights') . h($title) . ' <span class="dim">' . h(server_name()) . '</span></h1><p class="dim data-lead">' . h(t('fl_list_lead')) . '</p>';
    // the weapon goes at once (assets/app.js data-autosubmit); the kills by teammates are a chip, as the filters of the maps
    echo '<div class="toolbar"><form class="order-field" method="get" action="' . h(base_path() . 'index.php') . '"><input type="hidden" name="s" value="' . $sid
        . '"><input type="hidden" name="p" value="fights">' . ($team ? '<input type="hidden" name="team" value="1">' : '') . '<label><span>' . h(t('fl_col_weapon'))
        . '</span><select name="w" data-autosubmit data-apply="' . h(t('fl_filter')) . '"><option value="-1">' . h(t('fl_all_weapons')) . '</option>';
    foreach (array_keys(FL_WEAPONS) as $w) {
        if ($w === 52) continue;   // the bomblets of a cluster: chosen with the cluster grenade
        echo '<option value="' . $w . '"' . ($w === $weapon ? ' selected' : '') . '>' . h(fl_weapon_choice($w)) . '</option>';
    }
    echo '</select></label><noscript><button type="submit">' . h(t('fl_filter')) . '</button></noscript></form><div class="filters"><a class="chip' . ($team ? ' on' : '') . '" href="'
        . h(url(['p' => 'fights', 'w' => $weapon >= 0 ? $weapon : null, 'team' => $team ? null : '1'])) . '" aria-pressed="' . ($team ? 'true' : 'false') . '">' . site_icon('teams') . ' '
        . h(t('fl_with_team')) . '</a></div></div>';
    echo '<section class="card flush">';
    // nothing to show: an empty log, a part of it with older fights below, or filters (by default the kills by
    // teammates are left out) that fit none of the fights - then with a link that shows them all
    if ($rows) {
        echo fl_rows_table($rows, 'list');
    } elseif ($next > 0) {
        echo '<p class="dim pad">' . h(t('fl_none_range')) . '</p>';
    } elseif ((int) (fl_state($sid)['fights'] ?? 0) > 0 && ($weapon >= 0 || !$team)) {
        echo '<p class="dim pad">' . h(t('fl_none_filter')) . ' <a href="' . h(url(['p' => 'fights', 'team' => 1])) . '">' . h(t('fl_show_all')) . '</a></p>';
    } else {
        echo '<p class="dim pad">' . h(t('fl_none')) . '</p>';
    }
    $nav = [];
    if ($before > 0) $nav[] = '<a href="' . h(url(['p' => 'fights', 'w' => $weapon >= 0 ? $weapon : null, 'team' => $team ? 1 : null])) . '">' . site_icon('prev') . h(t('fl_newest')) . '</a>';
    if ($next > 0) $nav[] = '<a rel="next" href="' . h(url(['p' => 'fights', 'w' => $weapon >= 0 ? $weapon : null, 'team' => $team ? 1 : null, 'before' => $next])) . '">'
        . h(t('fl_older')) . site_icon('next') . '</a>';
    if ($nav) echo '<nav class="pad fl-more" aria-label="' . h(t('pages_label')) . '">' . implode(' ', $nav) . '</nav>';
    echo '</section><p class="dim small">' . h(t('fl_list_note')) . ' <a href="' . h(url(['p' => 'privacy'])) . '">' . h(t('af_privacy_title')) . '</a></p>';
    page_foot();
}

// a person of an event: the one at index $who of the detail (254 another player, 255 nobody)
function fl_event_person(array $people, int $who): ?array
{
    if ($who === FL_WHO_OTHER) return ['name' => t('fl_other_player'), 'id' => 0, 'kind' => 'none'];
    return $people[$who] ?? null;
}

// a note of the HUD with a name in it - "Dominating X", "Shut down X's spree", "X is dominating you", "+N pts (selfkill
// of X)" (zs_engine_combat.inc): a name that is not one of the players shown becomes "another player", so a hidden or a
// removed player is never named there. The game keeps FL_NOTE_CHARS characters of a note, so a long name cuts the end
// of such a note off: the start of one counts as one too, and it keeps its text only when a player shown gives exactly
// that start
function fl_note_text(string $text, array $visible): string
{
    $forms = [['Dominating ', ''], ['Shut down ', "'s spree"], ['', ' is dominating you']];
    if (preg_match('/^\+\d+ pts \(selfkill of /', $text, $m)) $forms = [[$m[0], ')']];
    $len = mb_strlen($text, 'UTF-8');
    foreach ($forms as [$pre, $suf]) {
        if (!fl_note_form($text, $pre, $suf)) continue;
        foreach ($visible as $name) {
            $full = $pre . $name . $suf;
            if ($name !== '' && ($full === $text || ($len >= FL_NOTE_CHARS && mb_substr($full, 0, $len, 'UTF-8') === $text))) return $text;
        }
        return $pre . t('fl_other_player') . $suf;
    }
    return $text;
}

// the note is $pre NAME $suf, or the start of it the game kept
function fl_note_form(string $text, string $pre, string $suf): bool
{
    if ($pre !== '') return str_starts_with($text, $pre) && strlen($text) > strlen($pre);
    // the name first (at most 24 characters): a cut note still ends with the start of the rest, " is " at least
    for ($n = strlen($suf); $n >= 4; $n--) {
        if (strlen($text) > $n && str_ends_with($text, substr($suf, 0, $n))) return true;
    }
    return false;
}

// The players who hit the victim (taken) or whom the victim hit and killed (dealt), most damage first (LfFoes)
function fl_foes(array $events, bool $dealt): array
{
    $foes = [];
    foreach ($events as $e) {
        $k = (int) $e['kind'];
        if ($k === FLE_NOTE || ($dealt ? $k === FLE_TAKEN : $k !== FLE_TAKEN)) continue;
        $who = (int) $e['who'];
        $f = $foes[$who] ?? ['who' => $who, 'hits' => 0, 'damage' => 0, 'zones' => [0, 0, 0, 0], 'est' => false, 'first' => (int) $e['dt'],
            'last' => (int) $e['dt'] + (int) $e['span'], 'weapons' => [], 'flags' => 0, 'killed' => false, 'kill_dt' => 0, 'kill_flags' => 0];
        $f['flags'] |= (int) $e['flags'] & (FLV_BOT | FLV_MATE | FLV_SELF);
        if ($k === FLE_KILL) {
            $f['killed'] = true;
            $f['kill_dt'] = (int) $e['dt'];
            $f['kill_flags'] = (int) $e['flags'];
            $foes[$who] = $f;
            continue;
        }
        $f['hits'] += (int) $e['count'];
        $f['damage'] += (int) $e['damage'];
        foreach ([0, 1, 2, 3] as $z) $f['zones'][$z] += (int) $e['zones'][$z];
        if (((int) $e['flags'] & FLV_ZONE_EST) !== 0) $f['est'] = true;
        $f['first'] = min($f['first'], (int) $e['dt']);
        $f['last'] = max($f['last'], (int) $e['dt'] + (int) $e['span']);
        if (!in_array((int) $e['weapon'], $f['weapons'], true)) $f['weapons'][] = (int) $e['weapon'];
        $foes[$who] = $f;
    }
    usort($foes, static fn(array $a, array $b): int => $b['damage'] <=> $a['damage']);
    return $foes;
}

function fl_weapons_text(array $weapons): string
{
    $names = array_map('fl_weapon_name', array_slice($weapons, 0, 3));
    return implode(', ', $names) . (count($weapons) > 3 ? ' +' . (count($weapons) - 3) : '');
}

// "−2.41 s", or "−5.1 … −0.4 s" when the hits of a player took longer
function fl_when(int $first, int $last): string
{
    return $last - $first < 6 ? fl_secs($first) : fl_secs($first, 1) . " \u{2026} " . fl_secs($last, 1);
}

// ?p=fight&id=N: one fight
function page_fight(): void
{
    $sid = server_id();
    if (!fl_page_open($sid)) return;
    $f = fl_fight($sid, get_int('id'));
    if ($f === null) {
        page_error(404, t('fl_no_fight'));
        return;
    }
    $r = $f['row'];
    $id = (int) $r['fight_id'];
    $flags = (int) $r['flags'];
    $kind = (int) $r['kind'];
    $victim = $f['victim'];
    $killer = $f['killer'];
    $title = t('fl_fight_no', fmt_num($id));
    page_head($title, 'fights', t('fl_fight_lead'));
    echo '<header class="fl-head"><h1>' . site_icon('fights') . h($title) . ' <span class="dim">' . h(server_name()) . '</span></h1>' . head_tools('<a class="btn" href="'
        . h(url(['p' => 'fights'])) . '">' . site_icon('prev') . h(t('fl_back')) . '</a>') . '</header>';
    // the summary of the columns: who, with what, where, the hit that killed
    $facts = [t('fl_victim') => fl_who($victim), t('fl_killer') => fl_who($killer) . ($kind === FLK_LEFT ? ' <span class="dim small">' . h(t('fl_left_short')) . '</span>' : '')
        . ($kind === FLK_TEAM ? ' <span class="badge warn">' . h(t('fl_team_short')) . '</span>' : ''),
        t('fl_col_weapon') => h(fl_weapon_name((int) $r['weapon']))];
    if (fl_zone((int) $r['zone'], ($flags & FLF_ZONE_EST) !== 0) !== '') $facts[t('fl_col_zone')] = h(fl_zone((int) $r['zone'], ($flags & FLF_ZONE_EST) !== 0));
    if (fl_meters((int) $r['dist_px'], ($flags & FLF_DIST_EST) !== 0) !== '') $facts[t('fl_col_dist')] = h(fl_meters((int) $r['dist_px'], ($flags & FLF_DIST_EST) !== 0));
    if (fl_flight((int) $r['flight_ms'], ($flags & FLF_DIST_EST) !== 0) !== '') $facts[t('fl_col_flight')] = h(fl_flight((int) $r['flight_ms'], ($flags & FLF_DIST_EST) !== 0));
    if (fl_dodge((int) $r['dodge']) !== '') $facts[t('fl_col_dodge')] = h(fl_dodge((int) $r['dodge']));
    $facts[t('fl_col_map')] = h((string) $r['map_name']);
    $facts[t('fl_col_when')] = h(fmt_date($r['at_time']));
    if (fl_life((int) $r['life_ms']) !== '') $facts[t('fl_life')] = h(fl_life((int) $r['life_ms']));
    $facts[t('fl_counted')] = h(t(($flags & FLF_COUNTED) !== 0 ? 'fl_yes' : 'fl_no'));
    $points = h(fl_name($victim)) . ' ' . h(fl_signed(-(int) $r['lost'])) . ' · ' . h(fl_name($killer)) . ' ' . h(fl_signed((int) $r['gained']));
    $facts[t('fl_col_points')] = $points;
    $detail = $f['detail'];
    $people = $f['people'];
    if ($detail !== null) {
        $assists = [];
        foreach ($detail['players'] as $i => $p) {
            if (((int) $p['flags'] & FLP_ASSIST) !== 0 && isset($people[$i])) $assists[] = fl_who($people[$i]);
        }
        if ($assists) $facts[t('fl_assists')] = implode(', ', $assists);
    }
    echo '<section class="card fl-facts"><dl class="fl-dl">';
    foreach ($facts as $k => $v) echo '<div><dt>' . h($k) . '</dt><dd>' . $v . '</dd></div>';
    echo '</dl>';
    $notes = [];
    if (($flags & FLF_AFTER) !== 0) $notes[] = t('fl_flag_after');
    if (($flags & FLF_VEST) !== 0) $notes[] = t('fl_flag_vest');
    if (($flags & FLF_BOTS) !== 0) $notes[] = t('fl_flag_bots');
    if ($kind === FLK_TEAM) $notes[] = t('fl_kind_team');
    if ($kind === FLK_LEFT) $notes[] = t('fl_kind_left');
    if (($flags & FLF_COUNTED) === 0) $notes[] = t('fl_not_counted');
    if ($notes) echo '<p class="dim small fl-notes">' . h(implode(' · ', $notes)) . '</p>';
    echo '</section>';
    if ($f['result'] === 2) {
        echo '<p class="note warn">' . site_icon('warning') . ' ' . h(t('fl_newer')) . '</p>';
        page_foot();
        return;
    }
    if ($detail === null) {
        echo '<p class="note warn">' . site_icon('warning') . ' ' . h(t('fl_broken')) . '</p>';
        page_foot();
        return;
    }
    fl_fight_detail($detail, $people, $victim, (int) $r['missed']);
    page_foot();
}

// the timeline, the two tables and the legend of a fight
function fl_fight_detail(array $d, array $people, array $victim, int $missed): void
{
    $hl = get_str('hl', 1);
    if (!in_array($hl, ['v', 'k'], true)) $hl = '';
    $v = $people[0] ?? $victim;
    $visible = [];
    foreach ($people as $p) {
        if (!fl_masked($p)) $visible[] = (string) $p['name'];
    }
    $events = $d['events'];
    echo '<nav class="filters fl-hl-nav" aria-label="' . h(t('fl_highlight')) . '"><span class="dim">' . h(t('fl_highlight')) . '</span>';
    foreach (['' => 'fl_hl_none', 'v' => 'fl_victim', 'k' => 'fl_killer'] as $key => $label) {
        $args = ['p' => 'fight', 'id' => get_int('id'), 'hl' => $key === '' ? null : $key];
        echo '<a class="chip' . ($hl === $key ? ' on' : '') . '"' . ($hl === $key ? ' aria-current="true"' : '') . ' href="' . h(url($args)) . '#timeline">' . h(t($label)) . '</a>';
    }
    echo '</nav>';
    // the timeline: every event of the record, oldest first
    $window = t('fl_window', fl_secs((int) $d['from_dt']), fl_secs((int) $d['end_dt']));
    echo '<section class="card flush" id="timeline" tabindex="-1"><h2 class="pad">' . site_icon('history') . h(t('fl_timeline', fmt_num(count($events)), fmt_num($missed)))
        . ' <span class="dim small">' . h($window) . '</span></h2>';
    if ((int) $d['flags'] & 1) echo '<p class="dim small pad-x">' . h(t('fl_more_players')) . '</p>';
    if (!$events) {
        echo '<p class="dim pad">' . h(t('fl_no_events')) . '</p>';
    } else {
        echo '<div class="scroll"><table class="list stack-sm fl-timeline"><thead><tr><th class="r">' . h(t('fl_col_time')) . '</th><th>' . h(t('fl_col_event')) . '</th><th>'
            . h(t('fl_col_weapon')) . '</th><th>' . h(t('fl_col_hits')) . '</th><th class="r">' . h(t('fl_col_damage')) . '</th><th class="r">' . h(t('fl_col_health'))
            . '</th><th class="r">' . h(t('fl_col_dist')) . '</th><th class="r">' . h(t('fl_col_flight')) . '</th><th class="r">' . h(t('fl_col_speed')) . '</th><th>'
            . h(t('fl_col_dodge')) . '</th></tr></thead><tbody>';
        foreach ($events as $e) {
            $k = (int) $e['kind'];
            $dt = (int) $e['dt'];
            $cls = $dt > 0 ? ['fl-after'] : [];
            if ($k === FLE_NOTE) {
                $text = fl_note_text(fl_text((string) $e['text']), $visible);
                $label = (int) $e['points'] !== 0 ? 'fl_ev_points' : ($text === 'Assist' ? 'fl_ev_assist' : 'fl_ev_feat');
                echo '<tr class="fl-note' . ($cls ? ' fl-after' : '') . '"><td class="r cell-main">' . h(fl_secs($dt)) . '</td><td class="cell-wide" colspan="9"><span class="dim">' . h(t($label))
                    . '</span> ' . h($text) . ((int) $e['points'] !== 0 && !preg_match('/pts/', $text) ? ' (' . h(fl_signed((int) $e['points'])) . ')' : '') . '</td></tr>';
                continue;
            }
            $flags = (int) $e['flags'];
            $other = fl_event_person($people, (int) $e['who']);
            $otherHtml = $other !== null ? fl_who($other) : '?';
            if ($k === FLE_TAKEN && ($flags & FLV_SELF) !== 0) {
                $what = fl_who($v) . ' <span class="dim">' . h(t('fl_ev_self')) . '</span>';
            } elseif ($k === FLE_TAKEN) {
                $what = $otherHtml . ' → ' . fl_who($v);
            } else {
                $what = fl_who($v) . ' → ' . $otherHtml;
            }
            $tag = $k === FLE_KILL ? 'fl_ev_kill' : (($flags & FLV_LETHAL) !== 0 ? 'fl_ev_lethal' : 'fl_ev_hit');
            $what .= ' <span class="badge ' . ($k === FLE_KILL ? 'ok' : (($flags & FLV_LETHAL) !== 0 ? 'bad' : 'info')) . '">' . h(t($tag)) . '</span>';
            if (($flags & FLV_MATE) !== 0) $what .= ' <span class="dim small">' . h(t('fl_mate')) . '</span>';
            if (($flags & FLV_AFTER) !== 0) $what .= ' <span class="dim small">' . h(t('fl_after_death')) . '</span>';
            if (($flags & FLV_BOT) !== 0 && ($other['kind'] ?? '') !== 'bot') $what .= ' <span class="dim small">' . h(t('fl_bot')) . '</span>';
            if (($flags & FLV_LETHAL) !== 0 && $k === FLE_TAKEN) $cls[] = 'fl-lethal';
            $who = (int) $e['who'];
            if (($hl === 'v' && $k !== FLE_TAKEN) || ($hl === 'k' && $who === 1)) $cls[] = 'fl-hl';
            $est = ($flags & FLV_DIST_EST) !== 0;
            $zoneEst = ($flags & FLV_ZONE_EST) !== 0;
            if ($k === FLE_KILL) {
                $hits = h(fl_zone((int) $e['last_zone'] === FL_ZONE_NONE ? -1 : (int) $e['last_zone'], $zoneEst));
                $dmg = $hp = '';
                $dodge = ($flags & FLV_AFTER) !== 0 ? t('fl_after_death') : '';
            } else {
                $zones = fl_zones($e['zones'], $zoneEst);
                $hits = h(fmt_num((int) $e['count'])) . ($zones !== '' ? ' · ' . h($zones) : '');
                $dmg = fmt_num(round((int) $e['damage'] / 10));
                $hp = (int) $e['health'] > 0 ? fmt_num(round(min((int) $e['health'] / 10, 999))) : '';
                $dodge = fl_dodge((int) $e['dodge']);
                if (($flags & FLV_VEST) !== 0) $hits .= ' <span class="dim small">' . h(t('fl_vest')) . '</span>';
            }
            echo '<tr' . ($cls ? ' class="' . implode(' ', $cls) . '"' : '') . '><td class="r cell-main">' . h(fl_secs($dt)) . '</td><td class="cell-wide">' . $what . '</td><td>'
                . h(fl_weapon_name((int) $e['weapon'] === FL_WEAPON_NONE ? -1 : (int) $e['weapon'])) . '</td><td>' . $hits . '</td><td class="r">' . h($dmg) . '</td><td class="r">' . h($hp)
                . '</td><td class="r">' . h(fl_meters((int) $e['dist'], $est)) . '</td><td class="r">' . h(fl_flight((int) $e['flight'], $est)) . '</td><td class="r">'
                . h(fl_speed((int) $e['speed'])) . '</td><td>' . h($dodge) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
    // who hit the victim, and whom the victim hit and killed
    foreach ([false, true] as $dealt) {
        $foes = fl_foes($events, $dealt);
        $total = array_sum(array_column($foes, 'damage'));
        echo '<section class="card flush fl-foes"><h2 class="pad">' . site_icon($dealt ? 'target' : 'weapons') . h(t($dealt ? 'fl_dealt_title' : 'fl_taken_title', fl_name($v))) . '</h2>';
        if (!$foes) {
            echo '<p class="dim pad">' . h(t($dealt ? 'fl_dealt_none' : 'fl_taken_none')) . '</p></section>';
            continue;
        }
        echo '<div class="scroll"><table class="list stack-sm"><thead><tr><th>' . h(t('fl_col_player')) . '</th>' . ($dealt ? '' : '<th>' . h(t('fl_col_role')) . '</th>')
            . '<th>' . h(t('fl_col_weapon')) . '</th><th class="r">' . h(t('fl_col_hits')) . '</th><th class="r">' . h(t('fl_col_damage')) . '</th>'
            . ($dealt ? '' : '<th class="r">' . h(t('fl_col_share')) . '</th>') . '<th>' . h(t('fl_col_zones')) . '</th><th>' . h(t($dealt ? 'fl_col_result' : 'fl_col_when')) . '</th></tr></thead><tbody>';
        foreach ($foes as $x) {
            $p = fl_event_person($people, $x['who']);
            $flags = $x['flags'];
            $pf = isset($people[$x['who']]) ? (int) ($d['players'][$x['who']]['flags'] ?? 0) : 0;
            $role = ($flags & FLV_SELF) !== 0 ? t('fl_role_self') : ((($pf & FLP_KILLER) !== 0) ? t('fl_role_killer') : ((($pf & FLP_ASSIST) !== 0) ? t('fl_role_assist')
                : ((($flags & FLV_MATE) !== 0) ? t('fl_role_mate') : ((($flags & FLV_BOT) !== 0 || ($pf & FLP_BOT) !== 0) ? t('fl_role_bot') : ''))));
            $name = ($flags & FLV_SELF) !== 0 ? fl_who($v) : ($p !== null ? fl_who($p) : '?');
            $result = '';
            if ($dealt && $x['killed']) {
                $result = (($x['kill_flags'] & FLV_AFTER) !== 0 && $x['kill_dt'] >= 0) ? t('fl_killed_after', fl_secs($x['kill_dt'])) : t('fl_killed_at', fl_secs($x['kill_dt']));
                if (($x['kill_flags'] & FLV_MATE) !== 0) $result .= ', ' . t('fl_mate');
            }
            echo '<tr><td class="cell-main">' . $name . '</td>' . ($dealt ? '' : '<td>' . h($role) . '</td>') . '<td>' . h(fl_weapons_text($x['weapons'])) . '</td><td class="r">'
                . h(fmt_num($x['hits'])) . '</td><td class="r">' . h(fmt_num(round($x['damage'] / 10))) . '</td>'
                . ($dealt ? '' : '<td class="r">' . h($total > 0 ? fmt_num(round($x['damage'] * 100 / $total)) . '%' : '') . '</td>')
                . '<td>' . h(fl_zones($x['zones'], $x['est'])) . '</td><td>' . h($dealt ? $result : ($x['hits'] > 0 ? fl_when($x['first'], $x['last']) : '')) . '</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }
    echo more_text(t('fl_legend'), t('fl_legend_h'));
}

// The card "Fights" of a profile (pages/player.php), for the player himself, the admins and - while he hides neither
// his statistics nor his activity - everybody; the caller decides that. Deaths or kills, the other side and the
// weapon as filters, 20 rows, "Older" by the number of the fight.
function fl_profile_card(int $sid, int $id): void
{
    try {
        if (!fl_on($sid)) return;
        $tab = get_str('ft', 6) === 'kills' ? 'kills' : 'deaths';
        $opp = max(0, get_int('fo'));
        $weapon = fl_weapon_arg('fw');
        $before = max(0, get_int('fb'));
        [$opps, $weapons] = fl_card_choices($sid, $id, $tab);
        // the filter of the other side finds only a player shown with his name (never a hidden one)
        $rows = [];
        $next = 0;
        if ($opp === 0 || (fl_account_states($sid, [$opp])[$opp] ?? '') === 'link') [$rows, $next] = fl_card($sid, $id, $tab, $opp, $weapon, $before);
    } catch (Throwable $e) {
        error_log('ZitroStats website: fights of a profile: ' . get_class($e));
        return;
    }
    $base = ['p' => 'player', 'id' => $id];
    echo '<section class="card flush fl-card" id="fights" tabindex="-1"><h2 class="pad">' . site_icon('target') . h(t('fl_card_title')) . '</h2><nav class="tabs fl-tabs pad-x" aria-label="'
        . h(t('fl_card_title')) . '">';
    foreach (['deaths' => 'fl_tab_deaths', 'kills' => 'fl_tab_kills'] as $key => $label) {
        echo '<a class="tab' . ($tab === $key ? ' on' : '') . '"' . ($tab === $key ? ' aria-current="page"' : '') . ' href="' . h(url($base + ['ft' => $key === 'deaths' ? null : $key]) . '#fights') . '">'
            . h(t($label)) . '</a>';
    }
    echo '</nav><form class="filters fl-filters pad-x" method="get" action="' . h(base_path() . 'index.php') . '#fights"><input type="hidden" name="s" value="' . $sid
        . '"><input type="hidden" name="p" value="player"><input type="hidden" name="id" value="' . $id . '">' . ($tab === 'kills' ? '<input type="hidden" name="ft" value="kills">' : '')
        . '<label>' . h(t($tab === 'kills' ? 'fl_col_victim' : 'fl_col_killer')) . ' <select name="fo"><option value="0">' . h(t('fl_all_players')) . '</option>';
    foreach ($opps as $o => $name) echo '<option value="' . (int) $o . '"' . ($o === $opp ? ' selected' : '') . '>' . h($name) . '</option>';
    echo '</select></label><label>' . h(t('fl_col_weapon')) . ' <select name="fw"><option value="-1">' . h(t('fl_all_weapons')) . '</option>';
    foreach ($weapons as $w) echo '<option value="' . (int) $w . '"' . ($w === $weapon ? ' selected' : '') . '>' . h(fl_weapon_choice((int) $w)) . '</option>';
    echo '</select></label><button type="submit">' . site_icon('filters') . h(t('fl_filter')) . '</button></form>';
    echo $rows ? fl_rows_table($rows, $tab) : '<p class="dim pad">' . h(t($before > 0 || $opp > 0 || $weapon >= 0 ? 'fl_none_range' : ($tab === 'kills' ? 'fl_card_no_kills' : 'fl_card_no_deaths'))) . '</p>';
    $keep = $base + ['ft' => $tab === 'kills' ? 'kills' : null, 'fo' => $opp > 0 ? $opp : null, 'fw' => $weapon >= 0 ? $weapon : null];
    $nav = [];
    if ($before > 0) $nav[] = '<a href="' . h(url($keep) . '#fights') . '">' . site_icon('prev') . h(t('fl_newest')) . '</a>';
    if ($next > 0) $nav[] = '<a rel="next" href="' . h(url($keep + ['fb' => $next]) . '#fights') . '">' . h(t('fl_older')) . site_icon('next') . '</a>';
    if ($nav) echo '<nav class="pad fl-more" aria-label="' . h(t('pages_label')) . '">' . implode(' ', $nav) . '</nav>';
    echo '</section>';
}

// The card "Last fights" of the server page: the newest 5 and the way to the whole list; '' without a log
function fl_server_card(int $sid): string
{
    if (!fl_on($sid)) return '';
    [$rows] = fl_list($sid, -1, false, 0, FL_SERVER_CARD_ROWS);
    return '<section class="card flush fl-server-card"><h2 class="pad">' . site_icon('target') . h(t('fl_server_title')) . '</h2>'
        . ($rows ? fl_rows_table($rows, 'mini') : '<p class="dim pad">' . h(t('fl_none')) . '</p>')
        . '<p class="pad small"><a href="' . h(url(['p' => 'fights'])) . '">' . h(t('fl_all')) . '</a></p></section>';
}
