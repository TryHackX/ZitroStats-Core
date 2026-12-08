<?php
declare(strict_types=1);

// p=moderate: held ratings, recent ratings, flagged accounts, blocks, the log and one account (lib/community.php).
// For moderators and the panel's admins. Every change is a POST with CSRF; a moderator never acts on himself
// or on another moderator, and never shortens an admin's block.

const MODERATE_PER_PAGE = 50;

function moderate_url(array $params = []): string
{
    return url(['s'=>server_id(), 'p'=>'moderate'] + $params);
}

function page_moderate(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    if (!community_ready()) {
        page_error(404, t('community_off'));
        return;
    }
    if (!community_can_moderate()) {
        if (community_viewer() === null && !is_admin()) redirect(player_signin_url());
        page_error(403, t('mod_denied'));
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') moderate_post();
    $actor = community_actor();
    $now = time();
    $counts = row("SELECT (SELECT COUNT(*) FROM zs_web_member_ratings WHERE state='held') AS held,
        (SELECT COUNT(*) FROM zs_web_members WHERE flagged_at>0) AS flagged,
        (SELECT COUNT(*) FROM zs_web_members WHERE rate_until>? OR fav_until>? OR hold_until>?) AS blocked", [$now, $now, $now]);
    if (requests_ready()) requests_sync();
    // 7.3.0: ratings count at once, so the page opens on the latest ones; only a suspicious series waits for a decision
    // (its tab comes first while it holds anything)
    $tabs = ['recent'=>[t('mod_tab_recent'), null], 'held'=>[t('mod_tab_held'), (int) $counts['held']]]
        + (requests_ready() ? ['requests'=>[t('mod_tab_requests'), requests_open_count()]] : [])
        + ['flagged'=>[t('mod_tab_flagged'), (int) $counts['flagged']], 'blocks'=>[t('mod_tab_blocks'), (int) $counts['blocked']], 'log'=>[t('mod_tab_log'), null]];
    $icons = ['recent'=>'star', 'held'=>'warning', 'requests'=>'flag', 'flagged'=>'flagged', 'blocks'=>'ban', 'log'=>'history'];
    $tab = get_str('t', 8);
    if ($tab !== 'member' && !isset($tabs[$tab])) $tab = (int) $counts['held'] > 0 ? 'held' : 'recent';
    page_head(t('mod_title'), 'moderate');
    echo '<h1>' . site_icon('moderate') . h(t('mod_title')) . '</h1>';
    echo '<p class="dim small">' . h($actor[0] === 'admin' ? t('mod_as_admin', $actor[2]) : t('mod_as_mod', $actor[2]));
    if ($actor[0] === 'admin') echo ' · <a href="' . h(url(['s'=>server_id(), 'p'=>'admin', 'a'=>'community'])) . '">' . h(t('community_title')) . '</a>';
    echo '</p>' . moderate_free_note() . '<div class="tabs">';
    foreach ($tabs as $k => [$label, $count]) {
        echo '<a class="tab' . ($k === $tab ? ' on' : '') . '"' . ($k === $tab ? ' aria-current="page"' : '') . ' href="'
            . h(moderate_url(['t'=>$k])) . '">' . site_icon($icons[$k]) . h($label)
            . ($count !== null ? '<span class="tab-count' . ($count > 0 && in_array($k, ['held', 'requests'], true) ? ' warn' : '') . '">' . $count . '</span>' : '') . '</a>';
    }
    echo '</div>';
    if ($tab === 'held') moderate_held($actor);
    elseif ($tab === 'requests') moderate_requests($actor);
    elseif ($tab === 'recent') moderate_recent($actor);
    elseif ($tab === 'flagged') moderate_accounts('flagged');
    elseif ($tab === 'blocks') moderate_accounts('blocks');
    elseif ($tab === 'log') moderate_log($actor);
    else moderate_member($actor);
    page_foot();
}

// How the ratings work, over the tabs: they count at once; what the detection holds (or only marks) and when.
function moderate_free_note(): string
{
    $s = community_settings();
    if (!$s['detect']) $text = t('mod_free_off');
    else $text = t($s['detect_action'] === 'hold' ? 'mod_free_hold' : 'mod_free_flag', $s['detect_short_count'], $s['detect_short_min'],
        $s['detect_long_count'], $s['detect_long_hours'], $s['detect_share']);
    return '<p class="note info mod-free">' . site_icon('question') . '<span>' . h($text) . '</span></p>';
}

// ---------------- changes ----------------

function moderate_post(): void
{
    $back = community_back(post_str('back', 600));
    try {
        if (!csrf_ok()) throw new CommunityRefusal(403, t('form_expired'));
        $actor = community_actor();
        $op = post_str('op', 16);
        if ($op === 'req_approve' || $op === 'req_reject') {
            // a request is decided in its own transaction (request_decide)
            if (!requests_ready()) throw new CommunityRefusal(404, t('community_off'));
            $id = post_str('rid', 10);
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id)) throw new CommunityRefusal(404, t('req_gone'));
            flash('ok', request_decide((int) $id, $op === 'req_approve', post_str('reason', 200), $actor));
        } else {
            flash('ok', community_atomic(static fn() => moderate_apply($actor)));
        }
    } catch (CommunityRefusal $e) {
        flash('bad', $e->getMessage());
    } catch (RuntimeException $e) {
        // the rotation's folder could not take the job
        error_log('ZitroStats website: moderation: ' . $e->getMessage());
        flash('bad', t('failed'));
    }
    redirect($back);
}

function moderate_subject(string $id): array
{
    if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id)) throw new CommunityRefusal(404, t('mod_no_member'));
    $m = row('SELECT *, HEX(owner) AS owner_hex FROM zs_web_members WHERE id=? FOR UPDATE', [(int) $id]);
    if ($m === null) throw new CommunityRefusal(404, t('mod_no_member'));
    return $m;
}

// One rating ("one" = op:key) or the selected ones (op + items[]); key = member|server|kind|hex(target).
function moderate_apply(array $actor): string
{
    $op = post_str('op', 16);
    $one = post_str('one', 720);
    if ($one !== '') {
        [$op, $key] = array_pad(explode(':', $one, 2), 2, '');
        $items = [$key];
    } else {
        $items = is_array($_POST['items'] ?? null) ? $_POST['items'] : [];
    }
    $moves = ['approve'=>[['held'], 'counted'], 'hide'=>[['counted', 'held'], 'hidden'], 'restore'=>[['hidden'], 'counted']];
    if (isset($moves[$op])) {
        [$from, $to] = $moves[$op];
        $parsed = [];
        foreach (array_slice(array_values(array_unique(array_filter($items, 'is_string'))), 0, 200) as $item) {
            if (preg_match('/^([1-9][0-9]{0,9})\|([0-9]{1,9})\|(map|run)\|((?:[0-9a-f]{2}){1,320})$/D', $item, $x)) $parsed[] = $x;
        }
        // the accounts are locked in the order of their ids: two moderators never wait for each other in a circle
        $ids = array_values(array_unique(array_map(static fn($x) => (int) $x[1], $parsed)));
        sort($ids);
        $subjects = [];
        foreach ($ids as $mid) {
            $subjects[$mid] = moderate_subject((string) $mid);
            community_may_moderate($actor, $subjects[$mid]);
        }
        $done = 0;
        $touched = $first = $count = [];
        $refused = null;
        foreach ($parsed as $x) {
            $subject = $subjects[(int) $x[1]];
            $target = (string) hex2bin($x[4]);
            try {
                if (!community_rating_state($subject, (int) $x[2], $x[3], $target, $from, $to, $actor)) continue;
            } catch (CommunityRefusal $e) {
                $refused = $e;
                continue;
            }
            $done++;
            $touched[(int) $subject['id']] = $subject;
            $first[(int) $subject['id']] ??= [(int) $x[2], $x[3], $target];
            $count[(int) $subject['id']] = ($count[(int) $subject['id']] ?? 0) + 1;
            community_log($actor, $op, $subject, (int) $x[2], $x[3], $target);
        }
        if (!$done) throw $refused ?? new CommunityRefusal(409, t('mod_nothing'));
        if ($op !== 'hide') {
            foreach ($touched as $subject) community_reviewed($subject);
        }
        moderate_notify($op, $touched, $first, $count);
        return t('mod_done', $done) . ($refused !== null ? ' ' . $refused->getMessage() : '');
    }
    $subject = moderate_subject(post_str('m', 10));
    community_may_moderate($actor, $subject);
    $id = (int) $subject['id'];
    switch ($op) {
        case 'hide_recent':
        case 'hide_all':
            // asked by a box to tick, not only by a dialog of the page: without JavaScript one click is not enough
            if (post_str('confirm', 1) !== '1') throw new CommunityRefusal(422, t('confirm_needed'));
            $n = community_bulk($subject, 'hide', $actor, $op === 'hide_recent' ? time() - 86400 : 0);
            community_log($actor, $op, $subject, 0, '', '', (string) $n);
            if ($n > 0) notify([(string) $subject['owner_hex']], 'mod_hide', 0, '', (string) $n);
            return t('mod_done', $n);
        case 'approve_held':
            $n = community_bulk($subject, 'approve', $actor);
            community_reviewed($subject);
            community_log($actor, $op, $subject, 0, '', '', (string) $n);
            if ($n > 0) notify([(string) $subject['owner_hex']], 'mod_approve', 0, '', (string) $n);
            return t('mod_done', $n);
        case 'clear_hold':
            q('UPDATE zs_web_members SET hold_until=0 WHERE id=?', [$id]);
            community_reviewed($subject);
            community_log($actor, $op, $subject);
            return t('mod_saved');
        case 'unflag':
            q('UPDATE zs_web_members SET flagged_at=0 WHERE id=?', [$id]);
            community_reviewed($subject);
            community_log($actor, $op, $subject);
            return t('mod_saved');
        case 'block':
            $what = post_str('what', 4);
            if (!in_array($what, ['rate', 'fav', 'both'], true)) throw new CommunityRefusal(422, t('failed'));
            $forever = post_str('forever', 1) === '1';
            $days = post_str('days', 4);
            if (!$forever && !preg_match('/^[1-9][0-9]{0,3}$/D', $days)) throw new CommunityRefusal(422, t('mod_days_bad'));
            foreach ($what === 'both' ? ['rate', 'fav'] : [$what] as $w) {
                community_block($actor, $subject, $w, $forever ? 0 : (int) $days, post_str('reason', 200));
            }
            return t('mod_saved');
        case 'unblock':
            $what = post_str('what', 4);
            if (!in_array($what, ['rate', 'fav'], true)) throw new CommunityRefusal(422, t('failed'));
            community_block($actor, $subject, $what, -1, '');
            return t('mod_saved');
    }
    throw new CommunityRefusal(400, t('failed'));
}

// The players hear what the moderation did to their ratings: one rating by its name, several by their number.
function moderate_notify(string $op, array $touched, array $first, array $count): void
{
    foreach ($touched as $mid => $subject) {
        $n = (int) ($count[$mid] ?? 0);
        if ($n < 1) continue;
        $sid = 0;
        $name = '';
        if ($n === 1) {
            [$sid, $kind, $target] = $first[$mid];
            $name = (string) val('SELECT name FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=?',
                [(string) $subject['owner_hex'], $sid, $kind, $target]);
        }
        notify([(string) $subject['owner_hex']], 'mod_' . $op, $sid, $name, (string) $n);
    }
}

// ---------------- views ----------------

// The players' requests (lib/requests.php): the open ones to decide, the decided ones to look back at.
function moderate_requests(array $actor): void
{
    $servers = registered_servers();
    $fs = isset($servers[get_int('fs')]) ? get_int('fs') : 0;
    $kind = in_array(get_str('kind', 8), REQUEST_KINDS, true) ? get_str('kind', 8) : '';
    $done = get_str('st', 4) === 'done';
    $where = $done ? "r.state<>'open'" : "r.state='open'";
    $args = [];
    if ($fs) { $where .= ' AND r.server_id=?'; $args[] = $fs; }
    if ($kind !== '') { $where .= ' AND r.kind=?'; $args[] = $kind; }
    $total = (int) val("SELECT COUNT(*) FROM zs_web_requests r WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
    $items = $total ? rows("SELECT r.*, (SELECT COUNT(*) FROM zs_web_request_votes v WHERE v.request_id=r.id) AS votes FROM zs_web_requests r
        WHERE $where ORDER BY " . ($done ? 'r.decided_at DESC' : 'votes DESC, r.created') . ', r.id DESC LIMIT ?, ?', array_merge($args, [$off, $per])) : [];
    $cannot = array_map(static fn($k) => t('req_kind_' . $k), array_values(array_filter(REQUEST_KINDS, static fn($k) => !request_can_decide($k))));
    echo '<section class="card"><h2>' . h(t('mod_tab_requests')) . '</h2><p class="dim">' . h(t('req_mod_help', REQUEST_COOLDOWN_DAYS)) . '</p>';
    if ($cannot) echo '<p class="note small">' . h(t('req_mod_cannot', implode(', ', $cannot))) . '</p>';
    echo '<form class="toolbar community-filters" method="get" action="' . h(base_path() . 'index.php') . '">'
        . '<input type="hidden" name="s" value="' . server_id() . '"><input type="hidden" name="p" value="moderate"><input type="hidden" name="t" value="requests">'
        . '<select name="st" aria-label="' . h(t('mod_state')) . '"><option value="">' . h(t('req_open_ones')) . '</option><option value="done"' . ($done ? ' selected' : '') . '>'
        . h(t('req_decided_ones')) . '</option></select><select name="kind" aria-label="' . h(t('req_kind')) . '"><option value="">' . h(t('mod_any_kind')) . '</option>';
    foreach (REQUEST_KINDS as $k) echo '<option value="' . $k . '"' . ($k === $kind ? ' selected' : '') . '>' . h(t('req_kind_' . $k)) . '</option>';
    echo '</select><select name="fs" aria-label="' . h(t('list_server')) . '"><option value="">' . h(t('list_all_servers')) . '</option>';
    foreach ($servers as $id => $srv) echo '<option value="' . (int) $id . '"' . ($id === $fs ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
    echo '</select><button type="submit">' . site_icon('search') . h(t('list_search_btn')) . '</button></form>';
    echo '<p class="dim small">' . h(t('community_count', fmt_num($total))) . '</p>';
    if (!$items) {
        echo '<p class="dim">' . h(t($done ? 'req_empty_done' : 'req_empty_open')) . '</p></section>';
        return;
    }
    $here = h(community_here());
    echo '<div class="scroll"><table class="list mod-table req-table"><thead><tr><th>' . h(t('req_map')) . '</th><th>' . h(t('req_kind')) . '</th><th>'
        . h(t('list_server')) . '</th><th class="r">' . h(t('req_votes')) . '</th><th class="r">' . h(t('req_created')) . '</th>'
        . ($done ? '<th>' . h(t('mod_state')) . '</th><th>' . h(t('mod_detail')) . '</th>' : '<th>' . h(t('mod_actions')) . '</th>') . '</tr></thead><tbody>';
    foreach ($items as $r) {
        $sid = (int) $r['server_id'];
        $name = (string) $r['name'];
        $server = (string) ($servers[$sid]['name'] ?? '#' . $sid);
        $k = (string) $r['kind'];
        echo '<tr><td>' . map_cell($name, 'xs', $sid, null, false) . '</td><td><span class="badge ' . ($k === 'coop' ? 'warn' : 'info') . '">'
            . site_icon($k === 'coop' ? 'teams' : 'upload') . ' ' . h(t('req_kind_' . $k)) . '</span></td><td>' . h($server) . '</td>'
            . '<td class="r">' . fmt_num((int) $r['votes']) . '</td><td class="r dim">' . h(community_date((int) $r['created'])) . '</td>';
        if ($done) {
            $state = (string) $r['state'];
            $by = $r['decided_type'] === 'system' || $r['decided_type'] === null ? t('by_system') : t('by_' . $r['decided_type']) . ': ' . $r['decided_by'];
            $detail = $state === 'rejected' ? (string) $r['reason'] : ($state === 'failed' ? (string) $r['result']
                : ((string) $r['result'] === '' ? t('req_waits_server') : t('req_result_ok')));
            echo '<td><span class="badge ' . (['approved'=>'ok', 'rejected'=>'bad', 'failed'=>'warn'][$state] ?? 'info') . '">' . h(t('req_state_' . $state)) . '</span>'
                . '<div class="dim small">' . h($by) . ' · ' . h(community_date((int) $r['decided_at'])) . '</div></td><td class="dim">' . h($detail) . '</td></tr>';
            continue;
        }
        if (!request_can_decide($k)) {
            echo '<td><span class="dim small">' . h(t('req_admin_only')) . '</span></td></tr>';
            continue;
        }
        $hidden = csrf_field() . '<input type="hidden" name="back" value="' . $here . '"><input type="hidden" name="rid" value="' . (int) $r['id'] . '">';
        echo '<td class="mod-actions req-actions"><form method="post" action="' . h(moderate_url()) . '" data-safe data-title="' . h(t('req_approve_title')) . '" data-confirm="'
            . h(t($k === 'coop' ? 'req_confirm_coop' : 'req_confirm_rotation', $name, $server)) . '">' . $hidden . '<input type="hidden" name="op" value="req_approve">'
            . '<button type="submit" class="small">' . site_icon('check') . h(t('req_approve')) . '</button></form>'
            . '<form method="post" class="req-reject" action="' . h(moderate_url()) . '" data-title="' . h(t('req_reject_title')) . '" data-confirm="' . h(t('req_confirm_reject', $name)) . '">'
            . $hidden . '<input type="hidden" name="op" value="req_reject"><input name="reason" maxlength="200" placeholder="' . h(t('req_reason')) . '" aria-label="'
            . h(t('req_reason')) . '"><button type="submit" class="small bad">' . site_icon('ban') . h(t('req_reject')) . '</button></form></td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'requests', 'st'=>$done ? 'done' : '', 'kind'=>$kind, 'fs'=>$fs ?: '']) . '</section>';
}

function moderate_can(array $actor, array $r): bool
{
    return $actor[0] === 'admin' || ($r['role'] !== 'moderator' && !hash_equals(strtolower((string) $actor[1]), strtolower((string) $r['oh'])));
}

function moderate_account_link(array $r): string
{
    return '<a href="' . h(moderate_url(['t'=>'member', 'm'=>(int) $r['mid']])) . '">' . h((string) $r['display'] !== '' ? $r['display'] : '#' . $r['mid']) . '</a>'
        . ($r['role'] === 'moderator' ? ' <span class="badge info">' . h(t('role_moderator')) . '</span>' : '');
}

// The ratings of a query with their checkboxes and buttons (the rows a moderator may not touch have none).
function moderate_ratings(array $items, array $actor, bool $account, string $empty): void
{
    if (!$items) {
        echo '<p class="dim">' . h(t($empty)) . '</p>';
        return;
    }
    $servers = registered_servers();
    echo '<form method="post" class="mod-form" action="' . h(moderate_url()) . '">' . csrf_field()
        . '<input type="hidden" name="back" value="' . h(community_here()) . '"><div class="scroll"><table class="list mod-table"><thead><tr>'
        . '<th><input type="checkbox" data-check-all aria-label="' . h(t('mod_select_all')) . '"></th>'
        . ($account ? '<th>' . h(t('mod_account')) . '</th>' : '') . '<th>' . h(t('mod_item')) . '</th><th>' . h(t('list_server')) . '</th>'
        . '<th>' . h(t('rated_score')) . '</th><th>' . h(t('mod_state')) . '</th><th class="r">' . h(t('rated_at')) . '</th><th>' . h(t('mod_actions')) . '</th></tr></thead><tbody>';
    foreach ($items as $r) {
        $key = (int) $r['mid'] . '|' . (int) $r['server_id'] . '|' . $r['kind'] . '|' . strtolower((string) $r['th']);
        $can = moderate_can($actor, $r);
        $buttons = '';
        if ($can) {
            foreach (['held'=>['approve', 'hide'], 'counted'=>['hide'], 'hidden'=>['restore']][$r['state']] ?? [] as $op) {
                // what an admin hid stays hidden for the moderators
                if ($op === 'restore' && $actor[0] !== 'admin' && ($r['hidden_by'] ?? null) === 'admin') continue;
                $buttons .= '<button type="submit" class="small' . ($op === 'hide' ? ' bad' : '') . '" name="one" value="' . h($op . ':' . $key) . '"'
                    . ($op === 'hide' ? ' data-confirm="' . h(t('mod_confirm_hide_one')) . '"' : '') . '>'
                    . site_icon($op === 'hide' ? 'ban' : 'check') . h(t('mod_' . $op)) . '</button>';
            }
        }
        echo '<tr><td>' . ($can ? '<input type="checkbox" name="items[]" value="' . h($key) . '" aria-label="' . h(t('mod_select')) . '">' : '') . '</td>'
            . ($account ? '<td>' . moderate_account_link($r) . '</td>' : '')
            . '<td><a href="' . h(community_item_url($r)) . '">' . h((string) $r['name']) . '</a>' . ($r['kind'] === 'run' ? ' <span class="dim small">' . h(t('run')) . '</span>' : '') . '</td>'
            . '<td>' . h($servers[(int) $r['server_id']]['name'] ?? '#' . $r['server_id']) . '</td>'
            . '<td class="map-score"><span class="table-score">' . rating_stars((float) $r['score']) . '<small>' . h(rating_value((int) $r['score'] / 2)) . '</small></span></td>'
            . '<td><span class="badge ' . ['counted'=>'ok', 'held'=>'warn', 'hidden'=>'bad'][$r['state']] . '"'
            . ($r['state'] === 'hidden' && in_array($r['hidden_by'] ?? null, ['system', 'mod', 'admin'], true) ? ' title="' . h(t('by_' . $r['hidden_by'])) . '"' : '') . '>'
            . h(t('state_' . $r['state'])) . '</span></td>'
            . '<td class="r dim">' . h(community_date((int) $r['updated'])) . '</td><td class="mod-actions">' . $buttons . '</td></tr>';
    }
    echo '</tbody></table></div><div class="mod-bulk"><span class="dim">' . h(t('mod_selected')) . '</span>'
        . '<button type="submit" name="op" value="approve">' . site_icon('check') . h(t('mod_approve')) . '</button>'
        . '<button type="submit" name="op" value="restore">' . site_icon('reset') . h(t('mod_restore')) . '</button>'
        . '<button type="submit" class="bad" name="op" value="hide" data-confirm="' . h(t('mod_confirm_hide_selected')) . '">' . site_icon('ban') . h(t('mod_hide')) . '</button></div></form>';
}

function moderate_rating_rows(string $where, array $args, int $page): array
{
    $from = 'FROM zs_web_member_ratings r JOIN zs_web_members m ON m.owner=r.owner WHERE ' . $where;
    $total = (int) val("SELECT COUNT(*) $from", $args);
    [$off, $pages, $page, $per] = paging($total, $page, MODERATE_PER_PAGE);
    $items = $total ? rows("SELECT r.server_id, r.kind, r.target, HEX(r.target) AS th, r.name, r.map, r.score, r.state, r.hidden_by, r.updated,
        m.id AS mid, m.display, m.role, HEX(m.owner) AS oh $from ORDER BY r.updated DESC, r.target LIMIT ?, ?", array_merge($args, [$off, $per])) : [];
    return [$items, $total, $pages, $page];
}

function moderate_held(array $actor): void
{
    echo '<section class="card"><h2>' . h(t('mod_tab_held')) . '</h2><p class="dim">' . h(t('mod_held_help')) . '</p>';
    [$items, , $pages, $page] = moderate_rating_rows("r.state='held'", [], get_int('page', 1));
    moderate_ratings($items, $actor, true, 'mod_empty_held');
    echo pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'held']) . '</section>';
}

function moderate_recent(array $actor): void
{
    $servers = registered_servers();
    $fs = isset($servers[get_int('fs')]) ? get_int('fs') : 0;
    $kind = in_array(get_str('kind', 4), ['map', 'run'], true) ? get_str('kind', 4) : '';
    $state = in_array(get_str('st', 8), ['counted', 'held', 'hidden'], true) ? get_str('st', 8) : '';
    $score = get_int('score', 0);
    if ($score < 1 || $score > 10) $score = 0;
    $q = get_str('q', 64);
    $where = '1=1';
    $args = [];
    foreach (['r.server_id=?'=>$fs ?: null, 'r.kind=?'=>$kind ?: null, 'r.state=?'=>$state ?: null, 'r.score=?'=>$score ?: null] as $sql => $v) {
        if ($v !== null) { $where .= ' AND ' . $sql; $args[] = $v; }
    }
    if ($q !== '') { $where .= ' AND (r.name LIKE ? OR m.display LIKE ?)'; array_push($args, community_like($q), community_like($q)); }
    echo '<section class="card"><form class="toolbar community-filters" method="get" action="' . h(base_path() . 'index.php') . '">'
        . '<input type="hidden" name="s" value="' . server_id() . '"><input type="hidden" name="p" value="moderate"><input type="hidden" name="t" value="recent">'
        . '<input type="search" name="q" value="' . h($q) . '" maxlength="64" placeholder="' . h(t('mod_find')) . '" aria-label="' . h(t('mod_find')) . '">';
    echo '<select name="fs" aria-label="' . h(t('list_server')) . '"><option value="">' . h(t('list_all_servers')) . '</option>';
    foreach ($servers as $id => $srv) echo '<option value="' . (int) $id . '"' . ($id === $fs ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
    echo '</select><select name="kind" aria-label="' . h(t('rated_kinds')) . '"><option value="">' . h(t('mod_any_kind')) . '</option>'
        . '<option value="map"' . ($kind === 'map' ? ' selected' : '') . '>' . h(t('rated_maps')) . '</option><option value="run"' . ($kind === 'run' ? ' selected' : '') . '>'
        . h(t('rated_runs')) . '</option></select><select name="st" aria-label="' . h(t('mod_state')) . '"><option value="">' . h(t('mod_any_state')) . '</option>';
    foreach (['counted', 'held', 'hidden'] as $st) echo '<option value="' . $st . '"' . ($st === $state ? ' selected' : '') . '>' . h(t('state_' . $st)) . '</option>';
    echo '</select><select name="score" aria-label="' . h(t('rated_score')) . '"><option value="">' . h(t('mod_any_score')) . '</option>';
    for ($v = 1; $v <= 10; $v++) echo '<option value="' . $v . '"' . ($v === $score ? ' selected' : '') . '>' . h(rating_value($v / 2)) . '</option>';
    echo '</select><button type="submit">' . site_icon('search') . h(t('list_search_btn')) . '</button></form>';
    [$items, $total, $pages, $page] = moderate_rating_rows($where, $args, get_int('page', 1));
    echo '<p class="dim small">' . h(t('community_count', fmt_num($total))) . '</p>';
    moderate_ratings($items, $actor, true, 'search_none');
    echo pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'recent', 'fs'=>$fs ?: '', 'kind'=>$kind, 'st'=>$state, 'score'=>$score ?: '', 'q'=>$q]) . '</section>';
}

// Flagged accounts or the ones with a block or a hold.
function moderate_accounts(string $which): void
{
    $now = time();
    $where = $which === 'flagged' ? 'm.flagged_at>0' : 'm.rate_until>? OR m.fav_until>? OR m.hold_until>?';
    $args = $which === 'flagged' ? [] : [$now, $now, $now];
    $total = (int) val("SELECT COUNT(*) FROM zs_web_members m WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
    $items = $total ? rows("SELECT m.id AS mid, m.display, m.role, m.flagged_at, m.hold_until, m.rate_until, m.rate_by, m.fav_until, m.fav_by,
        (SELECT COUNT(*) FROM zs_web_member_ratings r WHERE r.owner=m.owner AND r.state='counted') AS counted,
        (SELECT COUNT(*) FROM zs_web_member_ratings r WHERE r.owner=m.owner AND r.state='held') AS held,
        (SELECT COUNT(*) FROM zs_web_member_ratings r WHERE r.owner=m.owner AND r.state='hidden') AS hidden
        FROM zs_web_members m WHERE $where ORDER BY " . ($which === 'flagged' ? 'm.flagged_at' : 'GREATEST(m.rate_until, m.fav_until, m.hold_until)') . ' DESC LIMIT ?, ?',
        array_merge($args, [$off, $per])) : [];
    echo '<section class="card"><h2>' . h(t($which === 'flagged' ? 'mod_tab_flagged' : 'mod_tab_blocks')) . '</h2>';
    if (!$items) {
        echo '<p class="dim">' . h(t($which === 'flagged' ? 'mod_empty_flagged' : 'mod_empty_blocks')) . '</p></section>';
        return;
    }
    echo '<div class="scroll"><table class="list"><thead><tr><th>' . h(t('mod_account')) . '</th><th>' . h(t('mod_status')) . '</th><th class="r">'
        . h(t('state_counted')) . '</th><th class="r">' . h(t('state_held')) . '</th><th class="r">' . h(t('state_hidden')) . '</th></tr></thead><tbody>';
    foreach ($items as $r) {
        echo '<tr><td>' . moderate_account_link($r) . '</td><td>' . moderate_status($r) . '</td><td class="r">' . fmt_num($r['counted'])
            . '</td><td class="r">' . fmt_num($r['held']) . '</td><td class="r">' . fmt_num($r['hidden']) . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>$which]) . '</section>';
}

// The badges of an account: flag, hold and the two blocks with who set them.
function moderate_status(array $r): string
{
    $now = time();
    $out = [];
    if ((int) $r['flagged_at'] > 0) $out[] = '<span class="badge warn">' . h(t('mod_flagged_at', community_date((int) $r['flagged_at']))) . '</span>';
    if ((int) $r['hold_until'] > $now) $out[] = '<span class="badge warn">' . h(t('mod_hold_until', community_date((int) $r['hold_until']))) . '</span>';
    foreach (['rate', 'fav'] as $w) {
        $until = (int) $r[$w . '_until'];
        if ($until <= $now) continue;
        $out[] = '<span class="badge bad">' . h(t('mod_blocked_' . $w, $until >= COMMUNITY_FOREVER ? t('block_forever') : community_date($until))
            . ' · ' . t('by_' . ($r[$w . '_by'] ?: 'system'))) . '</span>';
    }
    return $out ? implode(' ', $out) : '<span class="dim">' . h(t('mod_clean')) . '</span>';
}

function moderate_log(array $actor): void
{
    $where = '1=1';
    $args = [];
    if ($actor[0] === 'mod') {
        $where = "(l.actor_type='system' OR l.actor_owner=UNHEX(?))";
        $args[] = $actor[1];
    }
    $total = (int) val("SELECT COUNT(*) FROM zs_web_moderation_log l WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
    $items = $total ? rows("SELECT l.* FROM zs_web_moderation_log l WHERE $where ORDER BY l.id DESC LIMIT ?, ?", array_merge($args, [$off, $per])) : [];
    echo '<section class="card"><h2>' . h(t('mod_tab_log')) . '</h2>' . ($actor[0] === 'mod' ? '<p class="dim small">' . h(t('mod_log_own')) . '</p>' : '');
    if (!$items) {
        echo '<p class="dim">' . h(t('mod_empty_log')) . '</p></section>';
        return;
    }
    $servers = registered_servers();
    echo '<div class="scroll"><table class="list"><thead><tr><th>' . h(t('rated_at')) . '</th><th>' . h(t('mod_who')) . '</th><th>' . h(t('mod_what')) . '</th><th>'
        . h(t('mod_account')) . '</th><th>' . h(t('mod_item')) . '</th><th>' . h(t('mod_detail')) . '</th></tr></thead><tbody>';
    foreach ($items as $r) {
        $who = $r['actor_type'] === 'system' ? t('by_system') : t('by_' . $r['actor_type']) . ': ' . $r['actor_name'];
        $item = (string) $r['target'] === '' ? '' : ((int) $r['server_id'] && isset($servers[(int) $r['server_id']]) ? $servers[(int) $r['server_id']]['name'] . ' · ' : '')
            . ($r['kind'] === 'run' ? t('run') . ' ' : '') . $r['target'];
        echo '<tr><td class="dim">' . h(community_date((int) $r['at_time'])) . '</td><td>' . h($who) . '</td><td>' . h(t('log_' . $r['action'])) . '</td><td>'
            . ((int) $r['subject_id'] ? '<a href="' . h(moderate_url(['t'=>'member', 'm'=>(int) $r['subject_id']])) . '">' . h((string) $r['subject_name'] !== '' ? $r['subject_name'] : '#' . $r['subject_id']) . '</a>' : '')
            . '</td><td>' . h($item) . '</td><td class="dim">' . h((string) $r['detail']) . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'log']) . '</section>';
}

// One account: its state, the actions on it and all its ratings.
function moderate_member(array $actor): void
{
    $m = get_int('m', 0) > 0 ? community_member_by_id(get_int('m', 0)) : null;
    if ($m === null) {
        echo '<section class="card"><p class="dim">' . h(t('mod_no_member')) . '</p></section>';
        return;
    }
    $row = $m + ['mid'=>(int) $m['id'], 'oh'=>$m['owner_hex']];
    $can = moderate_can($actor, $row);
    $here = h(community_here());
    $form = static function (string $op, string $label, string $icon, string $confirm = '', string $extra = '', string $class = '') use ($m, $here): string {
        return '<form method="post" action="' . h(moderate_url()) . '"' . ($confirm !== '' ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . csrf_field()
            . '<input type="hidden" name="back" value="' . $here . '"><input type="hidden" name="m" value="' . (int) $m['id'] . '">' . $extra
            . '<button type="submit" name="op" value="' . h($op) . '"' . ($class !== '' ? ' class="' . $class . '"' : '') . '>' . site_icon($icon) . h($label) . '</button></form>';
    };
    echo '<section class="card mod-member"><h2>' . h((string) $m['display'] !== '' ? $m['display'] : '#' . $m['id'])
        . ($m['role'] === 'moderator' ? ' <span class="badge info">' . h(t('role_moderator')) . '</span>' : '') . '</h2>';
    if ((int) $m['home_sid'] && (int) $m['home_pid']) {
        echo '<p><a href="' . h(url(['s'=>(int) $m['home_sid'], 'p'=>'player', 'id'=>(int) $m['home_pid']])) . '">' . site_icon('account') . h(t('mod_profile')) . '</a>'
            . ' · <span class="dim">' . h(t('mod_since', community_date((int) $m['created'], false))) . '</span></p>';
    }
    echo '<p>' . moderate_status($m) . '</p>';
    if (!$can) {
        echo '<p class="note">' . h(t('mod_cannot')) . '</p>';
    } else {
        // a box to tick before hiding many ratings: a confirmation without JavaScript too
        $tick = static fn(string $what): string => '<label class="check small"><input type="checkbox" name="confirm" value="1" required> ' . h(t($what)) . '</label>';
        echo '<div class="mod-actions-row">'
            . $form('approve_held', t('mod_approve_held'), 'check')
            . $form('hide_recent', t('mod_hide_recent'), 'ban', t('mod_confirm_hide_recent'), $tick('mod_tick'), 'bad')
            . $form('hide_all', t('mod_hide_all'), 'ban', t('mod_confirm_hide_all'), $tick('mod_tick'), 'bad');
        if ((int) $m['hold_until'] > time()) echo $form('clear_hold', t('mod_clear_hold'), 'unlock');
        if ((int) $m['flagged_at'] > 0) echo $form('unflag', t('mod_unflag'), 'flag');
        foreach (['rate', 'fav'] as $w) {
            if ((int) $m[$w . '_until'] > time() && ($actor[0] === 'admin' || $m[$w . '_by'] !== 'admin')) {
                echo $form('unblock', t('mod_unblock_' . $w), 'unlock', '', '<input type="hidden" name="what" value="' . $w . '">');
            }
        }
        echo '</div>';
        $s = community_settings();
        if ($actor[0] === 'admin' || $s['mod_block']) {
            $max = $actor[0] === 'admin' ? 3650 : $s['mod_max_days'];
            echo '<form method="post" class="form mod-block" action="' . h(moderate_url()) . '" data-confirm="' . h(t('mod_confirm_block')) . '">' . csrf_field()
                . '<input type="hidden" name="back" value="' . $here . '"><input type="hidden" name="m" value="' . (int) $m['id'] . '">'
                . '<fieldset><legend>' . h(t('mod_block')) . '</legend><div class="limit-grid"><label>' . h(t('mod_block_what')) . '<select name="what">'
                . '<option value="rate">' . h(t('mod_block_rate')) . '</option><option value="fav">' . h(t('mod_block_fav')) . '</option><option value="both">'
                . h(t('mod_block_both')) . '</option></select></label><label>' . h(t('mod_days', $max)) . '<input type="number" name="days" min="1" max="' . $max . '" value="'
                . min(7, $max) . '"></label>' . ($actor[0] === 'admin' ? '<label class="check"><input type="checkbox" name="forever" value="1"> ' . h(t('block_forever')) . '</label>' : '')
                . '<label class="wide">' . h(t('mod_reason')) . '<input name="reason" maxlength="200"></label></div>'
                . '<button type="submit" name="op" value="block" class="bad">' . site_icon('ban') . h(t('mod_block_button')) . '</button></fieldset></form>';
        }
    }
    echo '</section><section class="card"><h2>' . h(t('rated_title')) . '</h2>';
    [$items, $total, $pages, $page] = moderate_rating_rows('r.owner=UNHEX(?)', [$m['owner_hex']], get_int('page', 1));
    echo '<p class="dim small">' . h(t('community_count', fmt_num($total))) . ' · ' . h(t('fav_title')) . ': '
        . fmt_num((int) val('SELECT COUNT(*) FROM zs_web_favorites WHERE owner=UNHEX(?)', [$m['owner_hex']])) . '</p>';
    moderate_ratings($items, $actor, false, 'rated_empty');
    echo pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'member', 'm'=>(int) $m['id']]) . '</section>';
}
