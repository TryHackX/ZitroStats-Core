<?php
// One button and one window for what can be changed about a map: "Suggest a change" for a player, "Map settings" for
// whoever decides some of it. The same wherever the map stands (its page, the window of the preview, the Map archive, the map
// rotation) and whether anybody played it or not: the rotation, the kind of a map of Climb (coop, nade, normal, broken), and
// the ways to its teleports and to a report. The choice of a player is a request (lib/requests.php); whoever may decide it does
// it at once. The window is a page of its own (pages/mapchange.php), which assets/app.js shows over the page it is opened from.
declare(strict_types=1);

// a player who can send requests
function map_change_member(): bool
{
    return requests_ready() && community_viewer() !== null;
}

// may this visitor change the rotation of $sid or ask for it?
function map_change_rotation_on(int $sid): bool
{
    if (!rotation_ready($sid)) return false;
    return rotation_can_add() || rotation_can_remove() || (map_change_member() && (community_set('req_rotation') || (community_set('req_unrotate') && social_ready('unrotate'))));
}

// may this visitor change the kind of a map of $sid or ask for it?
function map_change_kinds_on(int $sid): bool
{
    return climb_marks_on($sid) && (coop_can_decide() || (map_change_member() && community_set('req_coop')));
}

// is there anything in the window of a map of $sid for this visitor?
function map_change_on(int $sid): bool
{
    static $memo = [];
    return $memo[$sid] ??= (is_admin() || map_change_member()) && (map_change_rotation_on($sid) || map_change_kinds_on($sid));
}

// the name of the button and of the window: whoever decides something there sets the map up, the others suggest
function map_change_title(int $sid): string
{
    $decides = (rotation_ready($sid) && (rotation_can_add() || rotation_can_remove())) || (coop_can_decide() && climb_marks_on($sid));
    return t($decides ? 'mc_change' : 'mc_suggest');
}

function map_change_url(int $sid, string $name, array $more = []): string
{
    return url(['s' => $sid, 'p' => 'mapchange', 'map' => $name] + $more);
}

// The button of $name, '' for a visitor who can do nothing there. $asked: the open requests for the map (its entry of
// requests_open_for; null: look), counted on the button. $short: the icon alone, in the row of a table (a phone shows the words).
function map_change_button(int $sid, string $name, ?array $asked = null, bool $short = false): string
{
    if (!map_change_on($sid)) return '';
    $title = map_change_title($sid);
    $n = $short ? 0 : requests_votes($asked ?? requests_open_for($sid, [$name])[mb_strtolower($name, 'UTF-8')] ?? []);
    return '<a class="btn small map-change' . ($short ? ' short' : '') . '" href="' . h(map_change_url($sid, $name)) . '" data-map-change rel="nofollow" aria-haspopup="dialog"'
        . ' data-close="' . h(t('pr_close')) . '" data-loading="' . h(t('mc_loading')) . '"' . ($short ? ' title="' . h($title) . '" aria-label="' . h($title . ' · ' . $name) . '"' : '') . '>'
        . site_icon('edit') . '<span>' . h($title) . '</span>'
        . ($short ? '' : '<b class="mc-count" title="' . h(t('mc_count')) . '"' . ($n ? '' : ' hidden') . '>' . fmt_num($n) . '</b>') . '</a>';
}

// What is on its way to the game server about $name: 'rotation' the job that adds it or takes it out (rotation_waiting), 'kind'
// the kind it gets; null for nothing.
function map_change_waiting(int $sid, string $name): array
{
    $dir = rotation_dir($sid);
    $kind = climb_marks_on($sid) ? val("SELECT value FROM zs_climb_decisions WHERE server_id=? AND applied_at IS NULL AND action='kind' AND map_name=?
        ORDER BY id DESC LIMIT 1", [$sid, $name]) : null;
    return ['rotation' => $dir ? rotation_waiting($dir, $name) : null, 'kind' => is_string($kind) && in_array($kind, CLIMB_KINDS, true) ? $kind : null];
}

// The choices of the window for this visitor, in its order. do: what the form sends; way: 'now' (he decides it), 'ask' or
// 'admin' (a request, the moderation or an admin decides), 'support' (others asked already); votes: the players who asked;
// shut: why it cannot be chosen now ('' when it can), with the badge or the button that stands there instead.
function map_change_choices(int $sid, string $name, ?bool $in, ?string $kind, array $waiting): array
{
    $member = map_change_member();
    $asked = requests_open_for($sid, [$name])[mb_strtolower($name, 'UTF-8')] ?? [];
    $offer = [];
    if ($in !== null) {
        if ($in) $offer['unrotate'] = [rotation_can_remove(), $member && community_set('req_unrotate')];
        else $offer['rotation'] = [rotation_can_add(), $member && community_set('req_rotation')];
    }
    if ($kind !== null) {
        foreach (REQUEST_MARKS as $mark) if ($mark !== $kind) $offer[$mark] = [coop_can_decide(), $member && community_set('req_coop')];
        if ($kind !== 'broken') $offer['broken'] = [coop_can_decide(), false];
    }
    $kinds = $member ? request_kinds() : [];
    $refused = $member ? map_change_refused($sid, $name) : [];
    $out = [];
    foreach ($offer as $do => [$now, $ask]) {
        if (!$now && !($ask && in_array($do, $kinds, true))) continue;
        $r = $asked[$do] ?? null;
        $c = ['do' => $do, 'way' => $now ? 'now' : ($r !== null ? 'support' : ($do === 'unrotate' ? 'admin' : 'ask')), 'votes' => $r['votes'] ?? 0, 'shut' => '', 'mark' => ''];
        $job = $waiting['rotation'];
        if ($job !== null && $job['action'] === ($do === 'rotation' ? 'add' : ($do === 'unrotate' ? 'remove' : ''))) {
            $c['shut'] = t('rot_wait_host');
            $left = $job['until'] - time();
            // a removal can be taken back until the game server has it
            if ($now && $do === 'unrotate' && $left > 0) {
                $c['shut'] = t('mc_leaves');
                $c['mark'] = '<button type="submit" class="small" name="undo" value="' . h($job['id']) . '" formnovalidate data-mc-left="' . $left . '" data-text="' . h(t('mc_undo')) . '">'
                    . site_icon('undo') . '<span>' . h(sprintf(t('mc_undo'), $left)) . '</span></button>';
            }
        } elseif ($waiting['kind'] === $do) {
            $c['shut'] = t('rot_wait_host');
        } elseif (!$now && ($r['mine'] ?? false)) {
            $c['shut'] = t($do === 'unrotate' ? 'req_wait_hint_admin' : 'req_wait_hint');
            $c['mark'] = '<span class="badge info">' . h(request_badge_text($r['votes'], true)) . '</span>';
        } elseif (!$now && isset($refused[$do])) {
            [$at, $reason] = $refused[$do];
            $c['shut'] = t('mc_refused', community_date($at, false), community_date($at + REQUEST_COOLDOWN_DAYS * 86400, false)) . ($reason !== '' ? ' ' . t('blocked_reason', $reason) : '');
        } elseif ($do === 'rotation' && (!asset_name_ok($name . '.pms') || asset_find('pms', $name . '.pms', $sid) === null)) {
            $c['shut'] = t('mc_no_file');
        }
        $out[] = $c;
    }
    return $out;
}

// the requests for the map refused in the last days, which nobody can send again yet: [kind => [when, why]]
function map_change_refused(int $sid, string $name): array
{
    $out = [];
    foreach (rows("SELECT kind, decided_at, reason FROM zs_web_requests WHERE server_id=? AND target=? AND state='rejected' AND decided_at>? ORDER BY decided_at",
        [$sid, mb_strtolower($name, 'UTF-8'), time() - REQUEST_COOLDOWN_DAYS * 86400]) as $r) {
        $out[(string) $r['kind']] = [(int) $r['decided_at'], trim((string) $r['reason'])];
    }
    return $out;
}

// Does what the form of the window sent. [what to say, the number of the job or of the decision to follow ('' for a request)]
function map_change_do(int $sid, string $name, string $do, string $undo = ''): array
{
    if ($undo !== '') {
        if (!rotation_can_remove()) throw new CommunityRefusal(403, t('req_admin_only'));
        $dir = rotation_dir($sid);
        $job = $dir ? rotation_cancel($dir, $undo) : null;
        if ($job === null) throw new CommunityRefusal(409, t('mc_undo_late'));
        rotation_log($sid, ['what' => 'undo', 'map' => (string) ($job['name'] ?? '')]);
        return [t('mc_undone'), ''];
    }
    if (($do === 'rotation' && rotation_can_add()) || ($do === 'unrotate' && rotation_can_remove())) {
        $map = request_map($sid, $do, $name);
        try {
            return $do === 'rotation' ? [t('rot_added', $map), rotation_add_map($sid, $map, request_actor())]
                : [t('mc_removed', $map, ROTATION_UNDO_SECONDS), rotation_remove_map($sid, $map, request_actor())];
        } catch (DomainException $e) {
            throw new CommunityRefusal(409, $e->getMessage());
        } catch (CommunityRefusal $e) {
            throw $e;
        } catch (RuntimeException $e) {
            // the folder of the rotation could not take the job
            error_log('ZitroStats website: the rotation of server ' . $sid . ': ' . $e->getMessage());
            throw new CommunityRefusal(503, t('failed'));
        }
    }
    if (in_array($do, CLIMB_KINDS, true) && coop_can_decide()) {
        $map = request_map($sid, $do, $name);
        $actor = request_actor();
        $id = climb_mark_set($sid, $map, $do, $actor);
        // the log of the moderation: as an addition to the rotation without a request
        if (community_ready()) community_log($actor, 'map_kind', null, $sid, $do, mb_strtolower($map, 'UTF-8'), $map . ' · ' . climb_kind_word($do));
        return [t('req_approved_mark', $map, climb_kind_word($do)), 'd' . $id];
    }
    return [request_make($sid, $do, $name)['message'], ''];
}

// What the game server made of $job (the number map_change_do gave to whoever decides): [class of the note, words], null while it
// waits and for a number that is not of this map
function map_change_result(int $sid, string $name, string $job): ?array
{
    if (preg_match('/^[a-f0-9]{32}$/D', $job) && (rotation_can_add() || rotation_can_remove())) {
        $state = rotation_job_state((string) rotation_dir($sid), $job);
        return match ($state['status']) { 'ok' => ['ok', t('mc_done')], 'error' => ['bad', rotation_job_text($state)], default => null };
    }
    if (preg_match('/^d([1-9][0-9]{0,17})$/D', $job, $m) && coop_can_decide() && climb_marks_on($sid)) {
        $d = row("SELECT applied_at, result FROM zs_climb_decisions WHERE id=? AND server_id=? AND action='kind' AND map_name=?", [(int) $m[1], $sid, $name]);
        if ($d === null || $d['applied_at'] === null) return null;
        $result = (string) $d['result'];
        return str_starts_with($result, 'ok') ? ['ok', t('mc_done')] : ['bad', t('mc_not_done', preg_replace('/^refused:\s*/', '', $result))];
    }
    return null;
}

// The inside of the window: ['title', 'html', 'wait' => something is on its way to the game server (the script asks again), 'count'
// => the open requests for the button]. $say: [class, words] over the choices.
function map_change_view(int $sid, string $name, ?array $say = null, string $job = ''): array
{
    $in = map_change_rotation_on($sid) ? rotation_has($sid, $name) : null;
    $climb = map_change_kinds_on($sid) ? climb_map_mark($sid, $name) : null;
    $waiting = map_change_waiting($sid, $climb['name'] ?? $name);
    $choices = map_change_choices($sid, $climb['name'] ?? $name, $in, $climb['kind'] ?? null, $waiting);
    $server = (string) (registered_servers()[$sid]['name'] ?? '');
    $say ??= $job !== '' ? map_change_result($sid, $climb['name'] ?? $name, $job) : null;

    $state = '';
    if (rotation_ready($sid)) {
        $is = $in ?? rotation_has($sid, $name);
        $state .= '<span class="badge ' . ($is ? 'ok' : 'off') . '">' . h(t($is ? 'allmaps_rot_in' : 'mc_out')) . '</span>';
    }
    if ($climb !== null) {
        $state .= '<span class="badge ' . (['normal' => 'off', 'broken' => 'bad'][$climb['kind']] ?? 'warn') . '">' . site_icon(request_icon($climb['kind'])) . ' '
            . h(climb_kind_word($climb['kind'])) . '</span>';
    }
    $html = '<div class="mc-map">' . map_thumb($name, 'sm', $sid) . '<div><strong>' . h($name) . '</strong><span class="dim small">' . h($server) . '</span>'
        . '<span class="mc-state">' . $state . '</span></div></div>';
    if ($say !== null) $html .= '<p class="note ' . h($say[0]) . ' mc-say" role="' . ($say[0] === 'bad' ? 'alert' : 'status') . '">' . site_icon(['ok' => 'check', 'bad' => 'warning'][$say[0]] ?? 'pending')
        . '<span>' . h($say[1]) . '</span></p>';

    // nothing is chosen for the visitor, unless one request is all there is
    $open = array_values(array_filter($choices, static fn(array $c): bool => $c['shut'] === ''));
    $only = count($open) === 1 && $open[0]['way'] !== 'now' ? $open[0]['do'] : '';
    $html .= '<form method="post" class="mc-form" data-mc action="' . h(map_change_url($sid, $name)) . '">' . csrf_field();
    foreach (['mc_group_rotation' => ['rotation', 'unrotate'], 'mc_group_kind' => CLIMB_KINDS] as $legend => $kinds) {
        $cards = array_filter($choices, static fn(array $c): bool => in_array($c['do'], $kinds, true));
        if (!$cards) continue;
        $html .= '<fieldset><legend>' . h(t($legend)) . '</legend>';
        foreach ($cards as $c) $html .= map_change_card($c, $server, $c['do'] === $only);
        $html .= '</fieldset>';
    }
    if ($open) {
        // what follows and the word of the button go with the choice (app.js)
        $ways = [];
        foreach ($open as $c) {
            $way = $c['way'] === 'now' && $c['do'] === 'unrotate' ? 'out' : $c['way'];
            $ways[$c['do']] = [$way === 'out' ? t('mc_how_out', ROTATION_UNDO_SECONDS) : t('mc_how_' . $way),
                t(['ask' => 'req_send', 'admin' => 'req_send', 'support' => 'req_support_ok'][$way] ?? 'mc_apply')];
        }
        $html .= '<div class="mc-foot" data-ways="' . h(json_encode($ways, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) . '"><p class="dim small">'
            . h($only !== '' ? $ways[$only][0] : t('mc_how_choose')) . '</p><button type="submit" class="primary">' . h($ways[$open[0]['do']][1]) . '</button></div>';
    } elseif (!$choices) {
        $html .= '<p class="dim">' . h(t('mc_none')) . '</p>';
    }
    $html .= '</form>';

    // the rest of what a visitor can do about the map, on its page: the editor of the teleports, a report
    $more = '';
    $page = ['s' => $sid, 'p' => 'map', 'map' => $name];
    $tele = asset_name_ok($name . '.pms') && asset_find('pms', $name . '.pms', $sid) !== null ? tele_button_label($sid, $name) : '';
    if ($tele !== '') $more .= '<a href="' . h(url($page + ['tele' => 'edit'])) . '">' . site_icon('tele') . h($tele) . '</a>';
    if (map_reports_allowed()) $more .= '<a href="' . h(url($page) . '#report') . '">' . site_icon('flag') . h(t('mc_report')) . '</a>';
    if ($more !== '') $html .= '<p class="mc-more small">' . $more . '</p>';
    return ['title' => map_change_title($sid), 'html' => $html, 'wait' => $waiting['rotation'] !== null || $waiting['kind'] !== null,
        'count' => requests_votes(requests_open_for($sid, [$name])[mb_strtolower($name, 'UTF-8')] ?? [])];
}

function map_change_card(array $c, string $server, bool $checked): string
{
    $do = $c['do'];
    $words = '<span class="mc-words"><strong>' . h(t('mc_' . $do)) . '</strong><small>' . h(t('mc_' . $do . '_text', $server)) . '</small>'
        . ($c['shut'] !== '' ? '<small class="mc-why">' . h($c['shut']) . '</small>' : '')
        . ($c['shut'] === '' && $c['votes'] ? '<small class="mc-asked">' . site_icon('teams') . ' ' . h(t('mc_asked', $c['votes'])) . '</small>' : '') . '</span>';
    $icon = '<span class="mc-icon ' . $do . '">' . site_icon(request_icon($do)) . '</span>';
    if ($c['shut'] !== '') return '<div class="mc-card shut">' . $icon . $words . $c['mark'] . '</div>';
    return '<label class="mc-card">' . $icon . $words . '<input type="radio" name="do" value="' . $do . '" required' . ($checked ? ' checked' : '') . '></label>';
}
