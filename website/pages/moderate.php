<?php
declare(strict_types=1);

// p=moderate: held ratings, recent ratings, flagged accounts (lib/ratings_members.php), blocks, the log and one account
// (lib/community.php).
// For moderators and the panel's admins. Every change is a POST with CSRF; a moderator never acts on himself
// or on another moderator, and never shortens an admin's block.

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
    // the packages of the players' maps: the page of the panel in the frame of the moderation
    if (get_str('t', 8) === 'packages' && !is_admin() && mod_may('mod_packs')) {
        require_once __DIR__ . '/maplist.php';
        rotation_admin(true);
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') moderate_post();
    $tabs = moderate_tabs();
    $tab = get_str('t', 8);
    if ($tab !== 'member' && !isset($tabs[$tab])) $tab = $tabs['held'][1] > 0 ? 'held' : 'recent';
    $actor = moderate_open($tabs, $tab);
    if ($tab === 'recent' || $tab === 'held') echo moderate_free_note();
    if ($tab === 'held') moderate_held($actor);
    elseif ($tab === 'requests') moderate_requests();
    elseif ($tab === 'creports') reports_moderate_tab($actor);
    elseif ($tab === 'comments') reports_comments_tab();
    elseif ($tab === 'recent') moderate_recent($actor);
    elseif ($tab === 'lists') moderate_lists($actor);
    elseif ($tab === 'runs') moderate_runs();
    elseif ($tab === 'chat') moderate_chat($actor);
    elseif ($tab === 'flagged') moderate_accounts('flagged');
    elseif ($tab === 'blocks') moderate_accounts('blocks');
    elseif ($tab === 'log') moderate_log($actor);
    else moderate_member($actor);
    page_foot();
}

// The tabs the visitor may open: [tab => [its words, how many wait there (null: not counted)]]
function moderate_tabs(): array
{
    $now = time();
    [$blockedSql, $blockedArgs] = moderate_blocked_sql('');
    $counts = row("SELECT (SELECT COUNT(*) FROM zs_web_member_ratings WHERE state='held') AS held,
        (SELECT COUNT(*) FROM zs_web_members WHERE flagged_at>0) AS flagged,
        (SELECT COUNT(*) FROM zs_web_members WHERE $blockedSql) AS blocked", $blockedArgs);
    if (requests_ready()) requests_sync();
    // ratings count at once, so the page opens on the latest ones; only a suspicious series waits for a decision
    // (its tab comes first while it holds anything)
    return ['recent'=>[t('mod_tab_recent'), null], 'held'=>[t('mod_tab_held'), (int) $counts['held']]]
        + (requests_ready() ? ['requests'=>[t('mod_tab_requests'), requests_open_count()]] : [])
        // an admin has them in the panel
        + (!is_admin() && mod_may('mod_packs') ? ['packages'=>[t('mod_tab_packages'), array_sum(packages_waiting())]] : [])
        + (reports_kinds_seen() ? ['creports'=>[t('mod_tab_creports'), reports_open_count()]] : [])
        + (lists_ready() && mod_may('mod_lists') ? ['lists'=>[t('mod_tab_lists'), null]] : [])
        + (run_mod_on() ? ['runs'=>[t('mod_tab_runs'), run_mod_count()]] : [])
        + (comments_moderator() && (comments_on('map') || comments_on('run') || val('SELECT 1 FROM zs_web_comments LIMIT 1'))
            ? ['comments'=>[t('mod_tab_comments'), reports_comments_count()]] : [])
        + (webchat_moderated() && mod_may('mod_chat') ? ['chat'=>[t('mod_tab_chat'), (int) val('SELECT COUNT(*) FROM zs_web_members WHERE chat_until>?', [$now])]] : [])
        + ['flagged'=>[t('mod_tab_flagged'), (int) $counts['flagged']], 'blocks'=>[t('mod_tab_blocks'), (int) $counts['blocked']], 'log'=>[t('mod_tab_log'), null]];
}

// The head of the page with the menu, and who acts here (returned as community_actor has it)
function moderate_open(array $tabs, string $tab): array
{
    $actor = community_actor();
    // one icon a tab in the menu
    $icons = ['recent'=>'star', 'held'=>'warning', 'requests'=>'inbox', 'packages'=>'upload', 'creports'=>'report', 'lists'=>'lists', 'runs'=>'recent', 'comments'=>'comment', 'chat'=>'chat',
        'flagged'=>'flagged', 'blocks'=>'ban', 'log'=>'history'];
    page_head(t('mod_title'), 'moderate');
    moderate_menu($tabs, $icons, $tab);
    echo '<h1>' . site_icon('moderate') . h(t('mod_title')) . '</h1>';
    echo '<p class="dim small">' . h($actor[0] === 'admin' ? t('mod_as_admin', $actor[2]) : t('mod_as_mod', $actor[2]));
    if ($actor[0] === 'admin') echo ' · <a href="' . h(url(['s'=>server_id(), 'p'=>'admin', 'a'=>'community'])) . '">' . h(t('community_title')) . '</a>';
    echo '</p>';
    return $actor;
}

// the tabs as the panel's menu (lib/menu.php admin_tabs): a column of groups at the left of the page, a list
// under a button that names the open tab on a narrow screen (panel.js); page_foot() closes the frame. A count shows
// while it is above 0; the one of a queue waiting for a decision in the colour of a warning.
function moderate_menu(array $tabs, array $icons, string $on): void
{
    $GLOBALS['ZS_ADMIN_SHELL'] = true;
    echo '<div class="admin-shell"><nav class="admin-side" aria-label="' . h(t('mod_title')) . '">'
        . '<button type="button" class="admin-side-toggle" aria-expanded="false" aria-controls="mod-menu">' . site_icon($icons[$on] ?? 'moderate')
        . '<span class="admin-side-text">' . h($tabs[$on][0] ?? t('mod_title')) . '</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>'
        . '<div class="admin-side-list" id="mod-menu">';
    // in the short menu the moderation is a page of the panel
    if (menu_short() && is_admin()) echo '<a class="admin-side-link admin-side-back" href="' . h(url(['s'=>server_id(), 'p'=>'admin', 'a'=>panel_home()])) . '">' . site_icon('back')
        . '<span class="admin-side-text">' . h(t('nav_admin')) . '</span></a>';
    foreach (moderation_groups($tabs) as $group => $keys) {
        echo '<div class="admin-side-group"><span class="admin-side-label">' . h(t('mod_group_' . $group)) . '</span>';
        foreach ($keys as $k) {
            [$label, $count] = $tabs[$k];
            $warn = in_array($k, ['held', 'requests', 'packages', 'runs', 'creports', 'comments'], true);
            echo '<a class="admin-side-link' . ($k === $on ? ' on' : '') . '"' . ($k === $on ? ' aria-current="page"' : '') . ' href="' . h(moderate_url(['t'=>$k])) . '">'
                . site_icon($icons[$k]) . '<span class="admin-side-text">' . h($label) . '</span>'
                . ($count !== null && $count > 0 ? '<span class="tab-count' . ($warn ? ' warn' : '') . '">' . $count . '</span>' : '') . '</a>';
        }
        echo '</div>';
    }
    echo '</div></nav><div class="admin-body">';
}

// How the ratings work, over the tabs of the ratings: they count at once; what the detection holds (or only marks) and when.
function moderate_free_note(): string
{
    $s = community_settings();
    if (!$s['detect']) $text = t('mod_free_off');
    else $text = t($s['detect_action'] === 'hold' ? 'mod_free_hold' : 'mod_free_flag', $s['detect_short_count'], $s['detect_short_min'],
        $s['detect_long_count'], $s['detect_long_hours'], $s['detect_share']);
    // an admin sets these in Admin -> Community (the group of the detection); a moderator only reads them
    $edit = is_admin() ? ' <a href="' . h(url(['s' => server_id(), 'p' => 'admin', 'a' => 'community']) . '#cm-detect') . '">' . h(t('mod_free_edit')) . '</a>' : '';
    return '<p class="note info mod-free">' . site_icon('question') . '<span>' . h($text) . $edit . '</span></p>';
}

// ---------------- changes ----------------

// The accounts blocked or muted now: [SQL condition, its arguments] (also from comments, messages and the chat)
function moderate_blocked_sql(string $alias): array
{
    $now = time();
    $cols = array_merge(['rate_until', 'fav_until', 'hold_until'], talk_ready() ? ['comment_until', 'pm_until'] : [], webchat_moderated() ? ['chat_until'] : []);
    return ['(' . implode(' OR ', array_map(static fn(string $c): string => $alias . $c . '>?', $cols)) . ')', array_fill(0, count($cols), $now)];
}

function moderate_post(): void
{
    // the way back keeps the anchor of a card of the reports or of the comments
    [$bq, $anchor] = array_pad(explode('#', post_str('back', 600), 2), 2, '');
    $back = community_back($bq) . (preg_match('/^(?:crep|cm)-[0-9]{1,20}$/D', $anchor) ? '#' . $anchor : '');
    try {
        if (!csrf_ok()) throw new CommunityRefusal(403, t('form_expired'));
        $actor = community_actor();
        $op = post_str('op', 16);
        if (str_starts_with($op, 'crep_')) {
            // the reports of comments and messages (lib/content_reports.php), each in its own transaction
            if (!talk_ready()) throw new CommunityRefusal(404, t('community_off'));
            flash('ok', reports_moderate_post($op));
        } elseif (in_array($op, ['cmt_approve', 'cmt_remove', 'cmt_restore', 'cmt_linkok'], true)) {
            // the tab Comments (lib/comments.php), and the look at the links of one
            if (!talk_ready()) throw new CommunityRefusal(404, t('community_off'));
            flash('ok', comments_moderate($op, (int) post_str('id', 20), post_str('reason', 255))['message']);
        } elseif ($op === 'req_approve' || $op === 'req_reject') {
            // a request is decided in its own transaction (request_decide)
            if (!requests_ready()) throw new CommunityRefusal(404, t('community_off'));
            $id = post_str('rid', 10);
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id)) throw new CommunityRefusal(404, t('req_gone'));
            flash('ok', request_decide((int) $id, $op === 'req_approve', post_str('reason', 200), $actor));
        } elseif ($op === 'tier_set' || $op === 'tier_skip') {
            // the difficulty of a map from the players' votes (lib/tiers.php), in its own transaction
            if (!tier_view_on()) throw new CommunityRefusal(404, t('community_off'));
            $sid = post_str('sid', 10);
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $sid)) throw new CommunityRefusal(404, t('req_gone'));
            // the median the page showed
            $shown = post_str('median', 1);
            flash('ok', tier_review_decide((int) $sid, post_str('map', 120), $op === 'tier_set', $actor, ctype_digit($shown) ? (int) $shown : null));
        } elseif ($op === 'run_approve' || $op === 'run_reject') {
            // a moderator of runs decides a waiting run of this server (lib/run_review.php); the game applies it
            $run = post_str('run', 10);
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $run)) throw new CommunityRefusal(404, t('no_run'));
            $reason = mb_substr(trim(preg_replace('/[[:cntrl:]]+/u', ' ', post_str('reason', 200)) ?? ''), 0, 200);
            [$code, $message] = queue_run_decision((int) $run, $op === 'run_approve' ? 'approve' : 'reject', $reason, true, true);
            if ($code !== 202) throw new CommunityRefusal($code, $message);
            $r = row('SELECT map_name, player_name, ms FROM zs_climb_runs WHERE server_id=? AND run_id=?', [server_id(), (int) $run]);
            community_log($actor, $op === 'run_approve' ? 'run_ok' : 'run_no', null, server_id(), 'run', $run,
                ($r ? $r['map_name'] . ' · ' . $r['player_name'] . ' · ' . fmt_ms((int) $r['ms']) : '#' . $run) . ($reason !== '' ? ' · ' . $reason : ''));
            flash('ok', $message);
        } elseif ($op === 'chat_hide') {
            flash('ok', community_atomic(static fn() => moderate_chat_line($actor)));
        } elseif ($op === 'listhide' || $op === 'listshow') {
            flash('ok', community_atomic(static fn() => moderate_list($actor, $op === 'listhide')));
        } elseif ($op === 'listofficial' || $op === 'listplayer') {
            flash('ok', community_atomic(static fn() => moderate_list_official($actor, $op === 'listofficial')));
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
    // the button at a line of the live chat (assets/app.js) stays on its page
    if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
        $said = take_flash();
        [$kind, $message] = end($said);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $kind === 'ok', 'message' => $message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        exit;
    }
    redirect($back);
}

// A message written only for the website leaves the live chat
function moderate_chat_remove(array $actor, array $subject, int $id): string
{
    if (!webchat_web_ready()) throw new CommunityRefusal(404, t('community_off'));
    $line = row('SELECT id, server_id, text FROM zs_web_chat_lines WHERE id=? AND owner=UNHEX(?) AND game=0', [$id, (string) $subject['owner_hex']]);
    if ($line === null) throw new CommunityRefusal(404, t('chat_remove_gone'));
    q('DELETE FROM zs_web_chat_lines WHERE id=?', [(int) $line['id']]);
    webchat_recent_forget((int) $line['server_id']);
    community_log($actor, 'chat_remove', $subject, (int) $line['server_id'], '', '', mb_substr((string) $line['text'], 0, 200));
    return t('mod_saved');
}

// The button at a line of the live chat: "w" and the number of a message written only for the website, or "g", the number and
// the time of a line of the game, which stays in the game and is only left out of the website from now on (live_chat_hide)
function moderate_chat_line(array $actor): string
{
    if (!mod_may('mod_chat')) throw new CommunityRefusal(403, t('mod_denied'));
    $line = post_str('line', 40);
    if (preg_match('/^w([1-9][0-9]{0,17})$/D', $line, $m)) {
        $author = webchat_web_ready() ? val('SELECT m.id FROM zs_web_chat_lines l JOIN zs_web_members m ON m.owner=l.owner WHERE l.id=? AND l.game=0', [(int) $m[1]]) : null;
        if ($author === null) throw new CommunityRefusal(404, t('chat_remove_gone'));
        $subject = moderate_subject((string) $author);
        community_may_moderate($actor, $subject);
        return moderate_chat_remove($actor, $subject, (int) $m[1]);
    }
    $sample = json_decode((string) val('SELECT data FROM zs_server_live WHERE server_id=?', [server_id()]), true);
    foreach (live_chat_lines($sample, server_id()) ?? [] as $l) {
        if ('g' . $l['n'] . '.' . $l['t'] !== $line) continue;
        community_log($actor, 'chat_remove', null, server_id(), '', '', $l['name'] . ': ' . $l['text']);
        live_chat_hide(server_id(), $l['n'], $l['t']);
        return t('mod_saved');
    }
    throw new CommunityRefusal(404, t('chat_remove_gone'));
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
            if (preg_match('/^([1-9][0-9]{0,9})\|([0-9]{1,9})\|(map|run|list|player)\|((?:[0-9a-f]{2}){1,320})$/D', $item, $x)) $parsed[] = $x;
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
            $what = post_str('what', 8);
            // the mutes of comments and of messages
            if (!in_array($what, array_merge(['rate', 'fav', 'both'], talk_ready() ? ['comment', 'pm'] : []), true)) throw new CommunityRefusal(422, t('failed'));
            $forever = post_str('forever', 1) === '1';
            $days = post_str('days', 4);
            if (!$forever && !preg_match('/^[1-9][0-9]{0,3}$/D', $days)) throw new CommunityRefusal(422, t('mod_days_bad'));
            foreach ($what === 'both' ? ['rate', 'fav'] : [$what] as $w) {
                community_block($actor, $subject, $w, $forever ? 0 : (int) $days, post_str('reason', 200));
            }
            return t('mod_saved');
        case 'unblock':
            $what = post_str('what', 8);
            if (!in_array($what, array_merge(['rate', 'fav'], talk_ready() ? ['comment', 'pm'] : []), true)) throw new CommunityRefusal(422, t('failed'));
            community_block($actor, $subject, $what, -1, '');
            return t('mod_saved');
        // the chat of the website (lib/webchat.php)
        case 'chat_mute':
            if (!webchat_moderated()) throw new CommunityRefusal(404, t('community_off'));
            $len = post_str('len', 8);
            if (!array_key_exists($len, WEBCHAT_MUTES)) throw new CommunityRefusal(422, t('failed'));
            webchat_mute($actor, $subject, WEBCHAT_MUTES[$len], post_str('reason', 200));
            return t('mod_saved');
        case 'chat_unmute':
            if (!webchat_moderated()) throw new CommunityRefusal(404, t('community_off'));
            webchat_mute($actor, $subject, -1, '');
            return t('mod_saved');
        case 'chat_remove':
            return moderate_chat_remove($actor, $subject, (int) post_str('line', 20));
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

// a public list of maps hidden (with a reason) or restored (lib/lists.php). A hidden list is private for
// everybody but its owner, who cannot publish it again; what an admin hid only an admin restores. The owner's row
// is locked before the list, as lib/lists.php does.
function moderate_list(array $actor, bool $hide): string
{
    if (!lists_ready()) throw new CommunityRefusal(404, t('community_off'));
    $raw = post_str('list', 10);
    $id = preg_match('/^[1-9][0-9]{0,9}$/D', $raw) ? (int) $raw : 0;
    $owner = (string) val('SELECT HEX(owner) FROM zs_web_lists WHERE id=?', [$id]);
    if ($owner === '') throw new CommunityRefusal(404, t('ml_gone'));
    $subject = row('SELECT *, HEX(owner) AS owner_hex FROM zs_web_members WHERE owner=UNHEX(?) FOR UPDATE', [$owner]);
    $l = list_row($id, true);
    if ($subject === null || $l === null || $l['visibility'] !== 'public') throw new CommunityRefusal(404, t('ml_gone'));
    community_may_moderate($actor, $subject);
    if ($actor[0] !== 'admin' && list_official($l)) throw new CommunityRefusal(403, t('mod_denied'));
    $reason = '';
    if ($hide) {
        if ($l['state'] === 'hidden') throw new CommunityRefusal(409, t('mod_nothing'));
        $reason = list_clean(post_str('reason', 400), 200, false);
        q("UPDATE zs_web_lists SET state='hidden', hidden_by=?, hidden_reason=? WHERE id=?", [$actor[0] === 'admin' ? 'admin' : 'mod', $reason, $id]);
    } else {
        if ($l['state'] !== 'hidden') throw new CommunityRefusal(409, t('mod_nothing'));
        if ($l['hidden_by'] === 'admin' && $actor[0] !== 'admin') throw new CommunityRefusal(403, t('ml_admin_hidden'));
        q("UPDATE zs_web_lists SET state='ok', hidden_by=NULL, hidden_reason='' WHERE id=?", [$id]);
    }
    $title = (string) $l['title'];
    community_log($actor, $hide ? 'list_hide' : 'list_show', $subject, (int) $l['server_id'], 'list', (string) $id,
        mb_substr($title . ($reason !== '' ? ' · ' . $reason : ''), 0, 400));
    notify([$owner], $hide ? 'list_hide' : 'list_show', (int) $l['server_id'], $title, $id . '|' . $reason);
    return t($hide ? 'ml_mod_hidden' : 'ml_mod_shown', $title);
}

// An admin makes a public list one of the server's (lib/lists.php list_official), or a player's again.
function moderate_list_official(array $actor, bool $on): string
{
    if ($actor[0] !== 'admin') throw new CommunityRefusal(403, t('mod_denied'));
    if (!lists_ready() || !has_column('zs_web_lists', 'official')) throw new CommunityRefusal(503, t('community_off'));
    $l = list_row((int) post_str('list', 10), true);
    if ($l === null || $l['visibility'] !== 'public') throw new CommunityRefusal(404, t('ml_gone'));
    if ((bool) $l['official'] === $on) throw new CommunityRefusal(409, t('mod_nothing'));
    q('UPDATE zs_web_lists SET official=? WHERE id=?', [(int) $on, (int) $l['id']]);
    community_log($actor, $on ? 'list_official' : 'list_player', community_member_by_owner((string) $l['owner_hex']), (int) $l['server_id'], 'list', (string) $l['id'], (string) $l['title']);
    return t($on ? 'ml_official_made' : 'ml_official_ended', (string) $l['title']);
}

// ---------------- views ----------------

// The players' requests (lib/requests.php): the open ones to decide, the decided ones to look back at.
function moderate_requests(): void
{
    $servers = registered_servers();
    $fs = isset($servers[get_int('fs')]) ? get_int('fs') : 0;
    // the kinds of a map (coop, nade, normal) are one choice of the filter
    $views = array_merge(array_values(array_diff(request_kinds(), REQUEST_MARKS)), ['marks']);
    $kind = request_is_mark(get_str('kind', 8)) ? 'marks' : (in_array(get_str('kind', 8), $views, true) ? get_str('kind', 8) : '');
    $done = get_str('st', 4) === 'done';
    // the difficulty of maps from the players' votes: a view of its own in this tab (lib/tiers.php)
    if (get_str('kind', 8) === 'tier' && tier_view_on()) {
        moderate_tiers($fs, $done);
        return;
    }
    $where = $done ? "r.state<>'open'" : "r.state='open'";
    $args = [];
    if ($fs) { $where .= ' AND r.server_id=?'; $args[] = $fs; }
    if ($kind === 'marks') $where .= " AND r.kind IN ('" . implode("','", array_intersect(REQUEST_MARKS, request_kinds())) . "')";
    elseif ($kind !== '') { $where .= ' AND r.kind=?'; $args[] = $kind; }
    $total = (int) val("SELECT COUNT(*) FROM zs_web_requests r WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
    $items = $total ? rows("SELECT r.*, (SELECT COUNT(*) FROM zs_web_request_votes v WHERE v.request_id=r.id) AS votes FROM zs_web_requests r
        WHERE $where ORDER BY " . ($done ? 'r.decided_at DESC' : 'votes DESC, r.created') . ', r.id DESC LIMIT ?, ?', array_merge($args, [$off, $per])) : [];
    $cannot = array_map(static fn($k) => t('req_kind_' . $k), array_values(array_filter($views, static fn($k) => !request_can_decide($k === 'marks' ? 'coop' : $k))));
    echo '<section class="card"><h2>' . h(t('mod_tab_requests')) . '</h2>' . moderate_request_views(false) . '<p class="dim">' . h(t('req_mod_help', REQUEST_COOLDOWN_DAYS, ROTATION_UNDO_SECONDS)) . '</p>';
    if ($cannot) echo '<p class="note small">' . h(t('req_mod_cannot', implode(', ', $cannot))) . '</p>';
    echo '<form class="toolbar community-filters" method="get" action="' . h(base_path() . 'index.php') . '">'
        . '<input type="hidden" name="s" value="' . server_id() . '"><input type="hidden" name="p" value="moderate"><input type="hidden" name="t" value="requests">'
        . '<select name="st" aria-label="' . h(t('mod_state')) . '"><option value="">' . h(t('req_open_ones')) . '</option><option value="done"' . ($done ? ' selected' : '') . '>'
        . h(t('req_decided_ones')) . '</option></select><select name="kind" aria-label="' . h(t('req_kind')) . '"><option value="">' . h(t('mod_any_kind')) . '</option>';
    foreach ($views as $k) echo '<option value="' . $k . '"' . ($k === $kind ? ' selected' : '') . '>' . h(t('req_kind_' . $k)) . '</option>';
    echo '</select><select name="fs" aria-label="' . h(t('list_server')) . '"><option value="">' . h(t('list_all_servers')) . '</option>';
    foreach ($servers as $id => $srv) echo '<option value="' . (int) $id . '"' . ($id === $fs ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
    echo '</select><button type="submit">' . site_icon('search') . h(t('list_search_btn')) . '</button></form>';
    echo '<p class="dim small">' . h(t('community_count', fmt_num($total))) . '</p>';
    if (!$items) {
        echo '<p class="dim">' . h(t($done ? 'req_empty_done' : 'req_empty_open')) . '</p></section>';
        return;
    }
    $here = h(community_here());
    // the kind these maps have now, beside the one that is asked for
    $kinds = [];
    if (!$done) foreach ($items as $r) if (request_is_mark((string) $r['kind'])) $kinds[(int) $r['server_id']][] = (string) $r['name'];
    foreach ($kinds as $sid => $names) $kinds[$sid] = climb_map_kinds($sid, $names);
    echo '<div class="scroll"><table class="list mod-table req-table stack-sm"><thead><tr><th>' . h(t('req_map')) . '</th><th>' . h(t('req_kind')) . '</th><th>'
        . h(t('list_server')) . '</th><th class="r">' . h(t('req_votes')) . '</th><th class="r">' . h(t('req_created')) . '</th>'
        . ($done ? '<th>' . h(t('mod_state')) . '</th><th>' . h(t('mod_detail')) . '</th>' : '<th>' . h(t('mod_actions')) . '</th>') . '</tr></thead><tbody>';
    foreach ($items as $r) {
        $sid = (int) $r['server_id'];
        $name = (string) $r['name'];
        $server = (string) ($servers[$sid]['name'] ?? '#' . $sid);
        $k = (string) $r['kind'];
        $now = !$done && request_is_mark($k) ? '<div class="dim small">' . h(t('req_now', climb_kind_word($kinds[$sid][mb_strtolower($name, 'UTF-8')] ?? 'normal'))) . '</div>' : '';
        echo '<tr><td class="cell-main">' . map_cell($name, 'xs', $sid, null, false) . '</td><td>' . request_kind_badge($k) . $now . '</td><td>' . h($server) . '</td>'
            . '<td class="r">' . fmt_num((int) $r['votes']) . '</td><td class="r dim">' . h(community_date((int) $r['created'])) . '</td>';
        if ($done) {
            $state = (string) $r['state'];
            $by = $r['decided_type'] === 'system' || $r['decided_type'] === null ? t('by_system') : moderate_by((string) $r['decided_type'], (string) $r['decided_by']);
            $detail = $state === 'rejected' ? (string) $r['reason'] : ($state === 'failed' ? (string) $r['result']
                : ((string) $r['result'] === '' ? t('req_waits_server') : t('req_result_ok')));
            echo '<td><span class="badge ' . (['approved'=>'ok', 'rejected'=>'bad', 'failed'=>'warn'][$state] ?? 'info') . '">' . h(t('req_state_' . $state)) . '</span>'
                . '<div class="dim small">' . h($by) . ' · ' . h(community_date((int) $r['decided_at'])) . '</div></td><td class="dim">' . h($detail) . '</td></tr>';
            continue;
        }
        if (!request_can_decide($k)) {
            echo '<td class="row-actions"><span class="dim small">' . h(t('req_admin_only')) . '</span></td></tr>';
            continue;
        }
        $hidden = csrf_field() . '<input type="hidden" name="back" value="' . $here . '"><input type="hidden" name="rid" value="' . (int) $r['id'] . '">';
        // teleports are decided in the editor of the map, with the proposals of the request (lib/tele.php)
        $tele = $k === 'tele' || $k === 'telefix';
        echo '<td class="mod-actions req-actions row-actions">' . ($tele ? '<a class="btn small" href="' . h(url(['s' => $sid, 'p' => 'map', 'map' => $name, 'tele' => (int) $r['id']]))
            . '">' . site_icon('tele') . h(t('tl_open_editor')) . '</a>' : '<form method="post" action="' . h(moderate_url()) . '" data-safe data-title="' . h(t('req_approve_title')) . '" data-confirm="'
            . h(request_text('confirm', $k, $name, $server, ROTATION_UNDO_SECONDS)) . '">' . $hidden . '<input type="hidden" name="op" value="req_approve">'
            . '<button type="submit" class="small">' . site_icon('check') . h(t('req_approve')) . '</button></form>')
            // the reason is asked in the dialog of the rejection (not a field in the row)
            . '<form method="post" class="req-reject" action="' . h(moderate_url()) . '" data-title="' . h(t('req_reject_title')) . '" data-confirm="' . h(t('req_confirm_reject', $name)) . '"'
            . ' data-reason="' . h(t('req_reason')) . '">' . $hidden . '<input type="hidden" name="op" value="req_reject"><input type="hidden" name="reason" value="" data-max="200">'
            // without JavaScript the reason is a field of the row (with it, the dialog asks)
            . '<noscript><input name="reason" maxlength="200" placeholder="' . h(t('req_reason')) . '" aria-label="' . h(t('req_reason')) . '"></noscript>'
            . '<button type="submit" class="small bad">' . site_icon('ban') . h(t('req_reject')) . '</button></form></td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'requests', 'st'=>$done ? 'done' : '', 'kind'=>$kind, 'fs'=>$fs ?: '']) . '</section>';
}

function moderate_can(array $actor, array $r): bool
{
    return $actor[0] === 'admin' || ($r['role'] !== 'moderator' && !hash_equals(strtolower((string) $actor[1]), strtolower((string) $r['oh'])));
}

// the chat of the website - the mutes that hold, then the lines of the last days on this server, each with a mute
// for its writer (none for a moderator, for oneself, or while the admin keeps the mutes to the admins)
function moderate_chat(array $actor): void
{
    $now = time();
    $s = community_settings();
    $canMute = $actor[0] === 'admin' || $s['mod_block'];
    $limit = $actor[0] === 'admin' ? PHP_INT_MAX : (int) $s['mod_max_days'] * 86400;
    $here = community_here();
    $may = static function (array $m) use ($actor, $canMute): bool {
        if (!isset($m['mid']) || $m['mid'] === null) return false;
        if ($actor[0] === 'admin') return true;
        return $canMute && $m['role'] !== 'moderator' && !hash_equals(strtolower((string) $actor[1]), strtolower((string) $m['owner_hex']));
    };
    $mutes = rows('SELECT id AS mid, display, role, chat_until, chat_by, chat_reason, HEX(owner) AS owner_hex FROM zs_web_members
        WHERE chat_until>? ORDER BY chat_until DESC LIMIT 200', [$now]);
    echo '<section class="card"><h2>' . site_icon('ban') . h(t('chat_mutes_title')) . '</h2>';
    moderate_names($mutes);
    if (!$mutes) echo '<p class="dim">' . h(t('chat_mutes_none')) . '</p>';
    else {
        echo '<div class="scroll"><table class="list stack-sm"><thead><tr><th>' . h(t('mod_account')) . '</th><th>' . h(t('chat_until_col')) . '</th><th>'
            . h(t('chat_by_col')) . '</th><th>' . h(t('chat_reason_col')) . '</th><th></th></tr></thead><tbody>';
        foreach ($mutes as $m) {
            $until = (int) $m['chat_until'];
            $why = (string) $m['chat_reason'] !== '' ? (string) $m['chat_reason'] : ($m['chat_by'] === 'system' ? t('chat_flood_why') : '');
            $lift = $may($m) && ($actor[0] === 'admin' || $m['chat_by'] !== 'admin');
            echo '<tr><td class="cell-main">' . moderate_account_link($m) . '</td><td>' . h($until >= COMMUNITY_FOREVER ? t('block_forever') : community_date($until))
                . '</td><td>' . h(t('by_' . ($m['chat_by'] ?: 'system'))) . '</td><td class="cell-wide">' . h($why) . '</td><td class="row-actions">'
                . ($lift ? '<form method="post" action="' . h(moderate_url()) . '">' . csrf_field() . '<input type="hidden" name="m" value="' . (int) $m['mid'] . '">'
                    . '<input type="hidden" name="back" value="' . h($here) . '"><button type="submit" name="op" value="chat_unmute">' . site_icon('unlock')
                    . h(t('chat_unmute')) . '</button></form>' : '') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
    // only the days the help promises, also before the clean-up removed the older lines
    $from = webchat_keep_from();
    $total = (int) val('SELECT COUNT(*) FROM zs_web_chat_lines WHERE server_id=? AND at>=?', [server_id(), $from]);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
    // a message only for the website (game 0) has its mark
    $lines = $total ? rows('SELECT l.id AS line_id, l.at, l.name, l.text, ' . (webchat_web_ready() ? 'l.game' : '1 AS game') . ', ' . (webcmd_public_ready() ? 'l.answer IS NOT NULL' : '0')
        . ' AS command, m.id AS mid, m.display, m.role, m.chat_until, m.chat_by, HEX(l.owner) AS owner_hex
        FROM zs_web_chat_lines l LEFT JOIN zs_web_members m ON m.owner=l.owner WHERE l.server_id=? AND l.at>=? ORDER BY l.at DESC, l.id DESC LIMIT ?, ?',
        [server_id(), $from, $off, $per]) : [];
    echo '<section class="card"><h2>' . site_icon('chat') . h(t('chat_lines_title')) . '</h2><p class="dim small">' . h(t('chat_lines_help_sent', WEBCHAT_KEEP_DAYS)) . '</p>';
    if (!$lines) {
        echo '<p class="dim">' . h(t('chat_lines_none')) . '</p></section>';
        return;
    }
    moderate_names($lines);
    $options = '';
    foreach (WEBCHAT_MUTES as $key => $seconds) {
        if (($seconds === 0 && $actor[0] !== 'admin') || $seconds > $limit) continue;
        $options .= '<option value="' . $key . '"' . ($key === '30m' ? ' selected' : '') . '>' . h(webchat_mute_label($seconds)) . '</option>';
    }
    echo '<div class="scroll"><table class="list chat-lines stack-sm"><thead><tr><th>' . h(t('chat_when_col')) . '</th><th>' . h(t('mod_account')) . '</th><th>'
        . h(t('chat_text_col')) . '</th><th></th></tr></thead><tbody>';
    foreach ($lines as $l) {
        $muted = (int) ($l['chat_until'] ?? 0) > $now;
        $who = $l['mid'] !== null ? moderate_account_link($l) : h((string) $l['name']);
        echo '<tr><td class="dim">' . h(community_date((int) $l['at'])) . '</td><td class="cell-main">' . $who
            . ((string) $l['name'] !== '' && (string) $l['name'] !== (string) ($l['display'] ?? '') ? ' <span class="dim small">(' . h((string) $l['name']) . ')</span>' : '')
            . ($muted ? ' <span class="badge bad">' . h(t('chat_muted_badge')) . '</span>' : '')
            . ((int) $l['command'] === 1 ? ' <span class="badge">' . h(t('cmd_badge')) . '</span>' : ((int) $l['game'] === 0 ? ' <span class="badge">' . h(t('chat_web_only_badge')) . '</span>' : ''))
            . '</td><td class="chat-text cell-wide">' . h((string) $l['text']) . '</td><td class="row-actions">';
        if (!$muted && $options !== '' && $may($l)) {
            echo '<form method="post" class="chat-mute-form" action="' . h(moderate_url()) . '" data-confirm="' . h(t('chat_mute_q', (string) ($l['display'] ?: $l['name']))) . '">'
                . csrf_field() . '<input type="hidden" name="m" value="' . (int) $l['mid'] . '"><input type="hidden" name="back" value="' . h($here) . '">'
                . '<label class="sr-only" for="mute-len-' . (int) $l['mid'] . '-' . (int) $l['at'] . '">' . h(t('chat_mute_len')) . '</label>'
                . '<select name="len" id="mute-len-' . (int) $l['mid'] . '-' . (int) $l['at'] . '">' . $options . '</select>'
                . '<input name="reason" maxlength="200" placeholder="' . h(t('chat_mute_reason')) . '" aria-label="' . h(t('chat_mute_reason')) . '">'
                . '<button type="submit" name="op" value="chat_mute" class="bad">' . site_icon('ban') . h(t('chat_mute')) . '</button></form>';
        }
        // a message only for the website can leave the live chat (an admin's, a member's for a moderator)
        if ((int) $l['game'] === 0 && $l['mid'] !== null && ($actor[0] === 'admin' || ($l['role'] !== 'moderator'
                && !hash_equals(strtolower((string) $actor[1]), strtolower((string) $l['owner_hex']))))) {
            echo '<form method="post" class="chat-remove-form" action="' . h(moderate_url()) . '" data-confirm="' . h(t('chat_remove_q')) . '">'
                . csrf_field() . '<input type="hidden" name="m" value="' . (int) $l['mid'] . '"><input type="hidden" name="line" value="' . (int) $l['line_id'] . '">'
                . '<input type="hidden" name="back" value="' . h($here) . '"><button type="submit" name="op" value="chat_remove">' . site_icon('delete')
                . h(t('chat_remove')) . '</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'chat']) . '</section>';
}

// Reads the names of the accounts of a list at once (people_cards keeps them for moderate_account_link)
function moderate_names(array $items): void
{
    if (talk_ready()) people_cards(array_column($items, 'mid'));
}

// An account by the name its cards show (without the tables of the messages: the one it had at its last action)
function moderate_account_link(array $r): string
{
    $name = talk_ready() ? people_card((int) $r['mid'])['name'] : ((string) $r['display'] !== '' ? (string) $r['display'] : '#' . $r['mid']);
    return '<a href="' . h(moderate_url(['t'=>'member', 'm'=>(int) $r['mid']])) . '">' . h($name) . '</a>'
        . ($r['role'] === 'moderator' ? ' <span class="badge info">' . h(t('role_moderator')) . '</span>' : '');
}

// The ratings of a query with their checkboxes and buttons (the rows a moderator may not touch have none).
function moderate_ratings(array $items, array $actor, bool $account, string $empty): void
{
    if (!$items) {
        echo '<p class="dim">' . h(t($empty)) . '</p>';
        return;
    }
    if ($account) moderate_names($items);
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
            . '<td><a href="' . h(rating_item_url($r)) . '">' . h((string) $r['name']) . '</a>'
            . ($r['kind'] !== 'map' ? ' <span class="dim small">' . h(t(['run'=>'run', 'list'=>'rated_col_list', 'player'=>'rated_col_player'][$r['kind']] ?? 'run')) . '</span>' : '') . '</td>'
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
    // the ratings of lists and players too, once the database has them
    $kinds = ['map'=>t('rated_maps'), 'run'=>t('rated_runs')] + (social_ready('kinds') ? ['list'=>t('rated_lists'), 'player'=>t('rated_players')] : []);
    $kind = isset($kinds[get_str('kind', 6)]) ? get_str('kind', 6) : '';
    $state = in_array(get_str('st', 8), ['counted', 'held', 'hidden'], true) ? get_str('st', 8) : '';
    $score = get_int('score', 0);
    if ($score < 1 || $score > 10) $score = 0;
    $q = get_str('q', 64);
    $where = '1=1';
    $args = [];
    foreach (['r.server_id=?'=>$fs ?: null, 'r.kind=?'=>$kind ?: null, 'r.state=?'=>$state ?: null, 'r.score=?'=>$score ?: null] as $sql => $v) {
        if ($v !== null) { $where .= ' AND ' . $sql; $args[] = $v; }
    }
    if ($q !== '') {
        [$named, $nargs] = people_named_sql('m.id', $q);
        $where .= " AND (r.name LIKE ? OR $named)";
        array_push($args, like($q), ...$nargs);
    }
    echo '<section class="card"><form class="toolbar community-filters" method="get" action="' . h(base_path() . 'index.php') . '">'
        . '<input type="hidden" name="s" value="' . server_id() . '"><input type="hidden" name="p" value="moderate"><input type="hidden" name="t" value="recent">'
        . '<input type="search" name="q" value="' . h($q) . '" maxlength="64" placeholder="' . h(t('mod_find')) . '" aria-label="' . h(t('mod_find')) . '">';
    echo '<select name="fs" aria-label="' . h(t('list_server')) . '"><option value="">' . h(t('list_all_servers')) . '</option>';
    foreach ($servers as $id => $srv) echo '<option value="' . (int) $id . '"' . ($id === $fs ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
    echo '</select><select name="kind" aria-label="' . h(t('rated_kinds')) . '"><option value="">' . h(t('mod_any_kind')) . '</option>';
    foreach ($kinds as $k => $label) echo '<option value="' . $k . '"' . ($kind === $k ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><select name="st" aria-label="' . h(t('mod_state')) . '"><option value="">' . h(t('mod_any_state')) . '</option>';
    foreach (['counted', 'held', 'hidden'] as $st) echo '<option value="' . $st . '"' . ($st === $state ? ' selected' : '') . '>' . h(t('state_' . $st)) . '</option>';
    echo '</select><select name="score" aria-label="' . h(t('rated_score')) . '"><option value="">' . h(t('mod_any_score')) . '</option>';
    for ($v = 1; $v <= 10; $v++) echo '<option value="' . $v . '"' . ($v === $score ? ' selected' : '') . '>' . h(rating_value($v / 2)) . '</option>';
    echo '</select><button type="submit">' . site_icon('search') . h(t('list_search_btn')) . '</button></form>';
    [$items, $total, $pages, $page] = moderate_rating_rows($where, $args, get_int('page', 1));
    echo '<p class="dim small">' . h(t('community_count', fmt_num($total))) . '</p>';
    moderate_ratings($items, $actor, true, 'search_none');
    echo pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'recent', 'fs'=>$fs ?: '', 'kind'=>$kind, 'st'=>$state, 'score'=>$score ?: '', 'q'=>$q]) . '</section>';
}

// the public lists of maps, the latest changed first: a search, the server, shown or hidden; hide (with a
// reason) or restore each one.
function moderate_lists(array $actor): void
{
    $servers = registered_servers();
    $fs = isset($servers[get_int('fs')]) ? get_int('fs') : 0;
    $state = in_array(get_str('st', 8), ['ok', 'hidden'], true) ? get_str('st', 8) : '';
    $q = get_str('q', 64);
    $where = "l.visibility='public'";
    $args = [];
    if ($fs) { $where .= ' AND l.server_id=?'; $args[] = $fs; }
    if ($state !== '') { $where .= ' AND l.state=?'; $args[] = $state; }
    if ($q !== '') {
        [$named, $nargs] = people_named_sql('m.id', $q);
        $where .= " AND (l.title LIKE ? OR $named)";
        array_push($args, like($q), ...$nargs);
    }
    $from = " FROM zs_web_lists l LEFT JOIN zs_web_members m ON m.owner=l.owner WHERE $where";
    $total = (int) val('SELECT COUNT(*)' . $from, $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
    $items = $total ? rows('SELECT l.id, l.server_id, l.title, l.note, l.visibility, l.state, l.hidden_by, l.hidden_reason, l.items, l.pins, l.updated, ' . list_official_column() . ',
        HEX(l.owner) AS oh, m.id AS mid, m.display, m.role' . $from . ' ORDER BY l.updated DESC, l.id DESC LIMIT ?, ?', array_merge($args, [$off, $per])) : [];
    echo '<section class="card"><p class="dim small">' . h(t('ml_mod_help')) . '</p><form class="toolbar community-filters" method="get" action="' . h(base_path() . 'index.php') . '">'
        . '<input type="hidden" name="s" value="' . server_id() . '"><input type="hidden" name="p" value="moderate"><input type="hidden" name="t" value="lists">'
        . '<input type="search" name="q" value="' . h($q) . '" maxlength="64" placeholder="' . h(t('ml_search_all')) . '" aria-label="' . h(t('ml_search_all')) . '">';
    echo '<select name="fs" aria-label="' . h(t('list_server')) . '"><option value="">' . h(t('list_all_servers')) . '</option>';
    foreach ($servers as $id => $srv) echo '<option value="' . (int) $id . '"' . ($id === $fs ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
    echo '</select><select name="st" aria-label="' . h(t('mod_state')) . '"><option value="">' . h(t('mod_any_state')) . '</option>'
        . '<option value="ok"' . ($state === 'ok' ? ' selected' : '') . '>' . h(t('ml_public')) . '</option>'
        . '<option value="hidden"' . ($state === 'hidden' ? ' selected' : '') . '>' . h(t('ml_hidden')) . '</option></select>'
        . '<button type="submit">' . site_icon('search') . h(t('list_search_btn')) . '</button></form>';
    echo '<p class="dim small">' . h(t('ml_found', fmt_num($total))) . '</p>';
    if (!$items) {
        echo '<p class="dim">' . h(t('ml_mod_none')) . '</p></section>';
        return;
    }
    moderate_names($items);
    $here = h(community_here());
    echo '<div class="scroll"><table class="list stack-sm ml-mod-table"><thead><tr><th scope="col">' . h(t('ml_title_label')) . '</th><th scope="col">' . h(t('mod_account'))
        . '</th>' . (count($servers) > 1 ? '<th scope="col">' . h(t('list_server')) . '</th>' : '') . '<th scope="col" class="r">' . h(t('nav_maps')) . '</th><th scope="col" class="r">'
        . h(t('ml_filter_pinned')) . '</th><th scope="col">' . h(t('mod_state')) . '</th><th scope="col"><span class="sr-only">' . h(t('mod_what')) . '</span></th></tr></thead><tbody>';
    foreach ($items as $r) {
        $id = (int) $r['id'];
        $hidden = $r['state'] === 'hidden';
        $badge = $hidden ? '<span class="badge bad">' . h(t('ml_hidden') . ' · ' . t('by_' . ($r['hidden_by'] ?: 'mod'))) . '</span>'
            . ((string) $r['hidden_reason'] !== '' ? '<br><span class="dim small">' . h((string) $r['hidden_reason']) . '</span>' : '')
            : '<span class="badge info">' . h(t('ml_public')) . '</span>';
        $official = list_official($r);
        if ($official) $badge .= ' ' . list_official_badge();
        $keep = csrf_field() . '<input type="hidden" name="back" value="' . $here . '"><input type="hidden" name="list" value="' . $id . '">';
        $action = '';
        if ($r['mid'] !== null && moderate_can($actor, $r) && (!$official || $actor[0] === 'admin')) {
            if (!$hidden) {
                $action = '<form method="post" action="' . h(moderate_url(['t'=>'lists'])) . '" class="ml-mod-form">' . $keep . '<input type="hidden" name="op" value="listhide">'
                    . '<input name="reason" maxlength="200" placeholder="' . h(t('ml_reason')) . '" aria-label="' . h(t('ml_reason') . ': ' . $r['title']) . '">'
                    . '<button type="submit" class="btn small bad">' . site_icon('hidden') . h(t('ml_hide')) . '</button></form>';
            } elseif ($r['hidden_by'] !== 'admin' || $actor[0] === 'admin') {
                $action = '<form method="post" action="' . h(moderate_url(['t'=>'lists'])) . '" class="inline">' . $keep . '<input type="hidden" name="op" value="listshow">'
                    . '<button type="submit" class="btn small">' . site_icon('review') . h(t('ml_show')) . '</button></form>';
            } else {
                $action = '<span class="dim small">' . h(t('ml_admin_hidden')) . '</span>';
            }
        }
        echo '<tr><td class="cell-main"><a href="' . h(url(['s'=>(int) $r['server_id'], 'p'=>'list', 'id'=>$id])) . '">' . h((string) $r['title']) . '</a>'
            . ((string) $r['note'] !== '' ? '<br><span class="dim small">' . h(mb_strimwidth((string) $r['note'], 0, 120, '…', 'UTF-8')) . '</span>' : '') . '</td>'
            . '<td>' . ($r['mid'] !== null ? moderate_account_link($r) : '<span class="dim">' . h(t('ml_someone')) . '</span>') . '</td>'
            . (count($servers) > 1 ? '<td>' . h((string) ($servers[(int) $r['server_id']]['name'] ?? '#' . $r['server_id'])) . '</td>' : '')
            . '<td class="r">' . fmt_num((int) $r['items']) . '</td><td class="r">' . fmt_num((int) $r['pins']) . '</td><td>' . $badge . '</td><td>' . $action . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'lists', 'fs'=>$fs ?: '', 'st'=>$state, 'q'=>$q]) . '</section>';
}

// Flagged accounts or the ones with a block or a hold.
function moderate_accounts(string $which): void
{
    [$where, $args] = $which === 'flagged' ? ['m.flagged_at>0', []] : moderate_blocked_sql('m.');
    $talk = talk_ready();
    $chat = webchat_moderated();
    $total = (int) val("SELECT COUNT(*) FROM zs_web_members m WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
    $items = $total ? rows("SELECT m.id AS mid, m.display, m.role, m.flagged_at, m.hold_until, m.rate_until, m.rate_by, m.fav_until, m.fav_by,
        " . ($talk ? 'm.comment_until, m.comment_by, m.pm_until, m.pm_by,' : '') . ($chat ? 'm.chat_until, m.chat_by,' : '') . "
        (SELECT COUNT(*) FROM zs_web_member_ratings r WHERE r.owner=m.owner AND r.state='counted') AS counted,
        (SELECT COUNT(*) FROM zs_web_member_ratings r WHERE r.owner=m.owner AND r.state='held') AS held,
        (SELECT COUNT(*) FROM zs_web_member_ratings r WHERE r.owner=m.owner AND r.state='hidden') AS hidden
        FROM zs_web_members m WHERE $where ORDER BY " . ($which === 'flagged' ? 'm.flagged_at'
            : 'GREATEST(m.rate_until, m.fav_until, m.hold_until' . ($talk ? ', m.comment_until, m.pm_until' : '') . ($chat ? ', m.chat_until' : '') . ')') . ' DESC LIMIT ?, ?',
        array_merge($args, [$off, $per])) : [];
    echo '<section class="card"><h2>' . h(t($which === 'flagged' ? 'mod_tab_flagged' : 'mod_tab_blocks')) . '</h2>';
    if (!$items) {
        echo '<p class="dim">' . h(t($which === 'flagged' ? 'mod_empty_flagged' : 'mod_empty_blocks')) . '</p></section>';
        return;
    }
    moderate_names($items);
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
    foreach (['rate', 'fav', 'chat', 'comment', 'pm'] as $w) {
        $until = (int) ($r[$w . '_until'] ?? 0);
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
        $who = $r['actor_type'] === 'system' ? t('by_system') : moderate_by((string) $r['actor_type'], (string) $r['actor_name']);
        $item = (string) $r['target'] === '' ? '' : ((int) $r['server_id'] && isset($servers[(int) $r['server_id']]) ? $servers[(int) $r['server_id']]['name'] . ' · ' : '')
            . ($r['kind'] === 'run' ? t('run') . ' ' : ($r['kind'] === 'list' ? t('ml_list') . ' #' : (in_array($r['kind'], ['comment', 'message'], true) ? t('crep_kind_' . $r['kind']) . ' #' : ''))) . $r['target'];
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
            . ' · <span class="dim">' . h(t('mod_since', community_date((int) $m['created'], false))) . '</span> ' . panel_antifake_button((int) $m['home_sid'], (int) $m['home_pid']) . '</p>';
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
        foreach (array_merge(['rate', 'fav'], talk_ready() ? ['comment', 'pm'] : []) as $w) {
            if ((int) $m[$w . '_until'] > time() && ($actor[0] === 'admin' || $m[$w . '_by'] !== 'admin')) {
                echo $form('unblock', t('mod_unblock_' . $w), 'unlock', '', '<input type="hidden" name="what" value="' . $w . '">');
            }
        }
        // a mute of the chat has rules of its own (webchat_mute): moderators lift it while they may block, never an admin's
        if (webchat_moderated() && (int) ($m['chat_until'] ?? 0) > time()
            && ($actor[0] === 'admin' || (community_set('mod_block') && ($m['chat_by'] ?? '') !== 'admin'))) echo $form('chat_unmute', t('mod_unblock_chat'), 'unlock');
        echo '</div>';
        $s = community_settings();
        if ($actor[0] === 'admin' || $s['mod_block']) {
            $max = $actor[0] === 'admin' ? 3650 : $s['mod_max_days'];
            echo '<form method="post" class="form mod-block" action="' . h(moderate_url()) . '" data-confirm="' . h(t('mod_confirm_block')) . '">' . csrf_field()
                . '<input type="hidden" name="back" value="' . $here . '"><input type="hidden" name="m" value="' . (int) $m['id'] . '">'
                . '<fieldset><legend>' . h(t('mod_block')) . '</legend><div class="limit-grid"><label>' . h(t('mod_block_what')) . '<select name="what">'
                . '<option value="rate">' . h(t('mod_block_rate')) . '</option><option value="fav">' . h(t('mod_block_fav')) . '</option><option value="both">'
                . h(t('mod_block_both')) . '</option>'
                . (talk_ready() ? '<option value="comment">' . h(t('mod_block_comment')) . '</option><option value="pm">' . h(t('mod_block_pm')) . '</option>' : '')
                . '</select></label><label>' . h(t('mod_days', $max)) . '<input type="number" name="days" min="1" max="' . $max . '" value="'
                . min(7, $max) . '"></label>' . ($actor[0] === 'admin' ? '<label class="check"><input type="checkbox" name="forever" value="1"> ' . h(t('block_forever')) . '</label>' : '')
                . '<label class="wide">' . h(t('mod_reason')) . '<input name="reason" maxlength="200"></label></div>'
                . '<button type="submit" name="op" value="block" class="bad">' . site_icon('ban') . h(t('mod_block_button')) . '</button></fieldset></form>';
        }
    }
    echo '</section>';
    // its comments, the reports of its contents and its warnings (lib/content_reports.php)
    if (talk_ready()) echo reports_member_section($m);
    echo '<section class="card"><h2>' . h(t('rated_title')) . '</h2>';
    [$items, $total, $pages, $page] = moderate_rating_rows('r.owner=UNHEX(?)', [$m['owner_hex']], get_int('page', 1));
    echo '<p class="dim small">' . h(t('community_count', fmt_num($total))) . ' · ' . h(t('fav_title')) . ': '
        . fmt_num((int) val('SELECT COUNT(*) FROM zs_web_favorites WHERE owner=UNHEX(?)', [$m['owner_hex']])) . '</p>';
    moderate_ratings($items, $actor, false, 'rated_empty');
    echo pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'member', 'm'=>(int) $m['id']]) . '</section>';
}

// what the requests of this tab are about: maps (rotation, coop) or the difficulty from the players' votes
function moderate_request_views(bool $tier): string
{
    if (!tier_view_on()) return '';
    $maps = requests_maps_open_count();
    $tiers = tier_reviews_count();
    $chip = static fn(bool $on, array $q, string $icon, string $label, int $n): string => '<a class="chip' . ($on ? ' on' : '') . '"'
        . ($on ? ' aria-current="page"' : '') . ' href="' . h(moderate_url($q)) . '">' . site_icon($icon) . ' ' . h($label)
        . ($n > 0 ? ' <span class="tab-count warn">' . $n . '</span>' : '') . '</a>';
    return '<nav class="filters req-views" aria-label="' . h(t('req_views')) . '">' . $chip(!$tier, ['t'=>'requests'], 'flag', t('req_view_maps'), $maps)
        . $chip($tier, ['t'=>'requests', 'kind'=>'tier'], 'difficulty', t('req_view_tier'), $tiers) . '</nav>';
}

// the maps whose players' difficulty differs from the one in force (lib/tiers.php tier_reviews): set the
// median (a decision of the game, as Admin -> Maps sends it) or skip the map; the decided ones with their answers
function moderate_tiers(int $fs, bool $done): void
{
    $servers = registered_servers();
    echo '<section class="card"><h2>' . h(t('mod_tab_requests')) . '</h2>' . moderate_request_views(true)
        . '<p class="dim">' . h(t('tier_rev_help', fmt_num(max(1, (int) community_set('tier_min_votes'))), TIER_REVIEW_AGAIN)) . '</p>';
    if (!is_admin()) echo '<p class="note small">' . h(t(tier_can_decide(0) ? 'tier_rev_mod_note' : 'tier_rev_admin_only')) . '</p>';
    echo '<form class="toolbar community-filters" method="get" action="' . h(base_path() . 'index.php') . '">'
        . '<input type="hidden" name="s" value="' . server_id() . '"><input type="hidden" name="p" value="moderate"><input type="hidden" name="t" value="requests">'
        . '<input type="hidden" name="kind" value="tier"><select name="st" aria-label="' . h(t('mod_state')) . '"><option value="">' . h(t('req_open_ones'))
        . '</option><option value="done"' . ($done ? ' selected' : '') . '>' . h(t('req_decided_ones')) . '</option></select>'
        . '<select name="fs" aria-label="' . h(t('list_server')) . '"><option value="">' . h(t('list_all_servers')) . '</option>';
    foreach ($servers as $id => $srv) {
        if (coop_requests_on((int) $id)) echo '<option value="' . (int) $id . '"' . ((int) $id === $fs ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
    }
    echo '</select><button type="submit">' . site_icon('search') . h(t('list_search_btn')) . '</button></form>';
    $source = static fn(array $r): string => t((int) $r['tier'] > 0 ? 'tier_src_admin' : ((int) $r['data'] > 0 ? 'tier_src_runs' : 'tier_src_default'));
    if ($done) {
        $where = $fs ? ' WHERE r.server_id=?' : '';
        $args = $fs ? [$fs] : [];
        $total = (int) val('SELECT COUNT(*) FROM zs_web_tier_reviews r' . $where, $args);
        [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
        $items = $total ? rows('SELECT r.* FROM zs_web_tier_reviews r' . $where
            . ' ORDER BY r.decided_at DESC LIMIT ?, ?', array_merge($args, [$off, $per])) : [];
        echo '<p class="dim small">' . h(t('community_count', fmt_num($total))) . '</p>';
        if (!$items) {
            echo '<p class="dim">' . h(t('tier_rev_empty_done')) . '</p></section>';
            return;
        }
        echo '<div class="scroll"><table class="list mod-table req-table stack-sm"><thead><tr><th>' . h(t('req_map')) . '</th><th>' . h(t('list_server')) . '</th><th>'
            . h(t('mod_state')) . '</th><th class="r">' . h(t('tier_rev_votes')) . '</th><th>' . h(t('mod_detail')) . '</th></tr></thead><tbody>';
        foreach ($items as $r) {
            $sid = (int) $r['server_id'];
            $set = $r['state'] === 'set';
            [$type, $who] = array_pad(explode(':', (string) $r['decided_by'], 2), 2, '');
            $by = in_array($type, ['admin', 'mod'], true) ? moderate_by($type, $who) : (string) $r['decided_by'];
            $detail = !$set ? '–' : ($r['job'] === null ? t('tier_rev_applied') : t('req_waits_server'));
            echo '<tr><td class="cell-main">' . map_cell((string) $r['name'], 'xs', $sid, null, false) . '</td><td>' . h((string) ($servers[$sid]['name'] ?? '#' . $sid)) . '</td>'
                . '<td><span class="badge ' . ($set ? 'ok' : 'info') . '">' . h(t($set ? 'tier_rev_state_set' : 'tier_rev_state_dismissed', tier_name((int) $r['median'])))
                . '</span><div class="dim small">' . h($by) . ' · ' . h(community_date((int) $r['decided_at'])) . '</div></td>'
                . '<td class="r">' . fmt_num((int) $r['votes']) . '</td><td class="dim">' . h($detail) . '</td></tr>';
        }
        echo '</tbody></table></div>' . pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'requests', 'kind'=>'tier', 'st'=>'done', 'fs'=>$fs ?: '']) . '</section>';
        return;
    }
    $all = tier_reviews($fs);
    $total = count($all);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
    $items = array_slice($all, $off, $per);
    echo '<p class="dim small">' . h(t('community_count', fmt_num($total))) . '</p>';
    if (!$items) {
        echo '<p class="dim">' . h(t('tier_rev_empty')) . '</p></section>';
        return;
    }
    $here = h(community_here());
    echo '<div class="scroll"><table class="list mod-table req-table stack-sm"><thead><tr><th>' . h(t('req_map')) . '</th><th>' . h(t('list_server')) . '</th><th>'
        . h(t('tier_rev_in_force')) . '</th><th>' . h(t('tier_rev_players')) . '</th><th class="r">' . h(t('tier_rev_votes')) . '</th><th>' . h(t('mod_actions'))
        . '</th></tr></thead><tbody>';
    foreach ($items as $r) {
        $sid = $r['sid'];
        $server = (string) ($servers[$sid]['name'] ?? '#' . $sid);
        $spread = implode(' · ', array_map(static fn($t) => tier_name($t) . ' ' . $r['counts'][$t], array_keys(array_filter($r['counts']))));
        echo '<tr><td class="cell-main">' . map_cell($r['name'], 'xs', $sid, null, false) . '</td><td>' . h($server) . '</td>'
            . '<td><span class="tier t' . $r['used'] . '">' . h(tier_name($r['used'])) . '</span><div class="dim small">' . h($source($r)) . '</div></td>'
            . '<td><span class="tier t' . $r['median'] . '">' . h(tier_name($r['median'])) . '</span><div class="dim small">' . h($spread) . '</div></td>'
            . '<td class="r">' . fmt_num($r['n']) . '</td>';
        if (!tier_can_decide($r['tier'])) {
            echo '<td class="row-actions"><span class="dim small">' . h(t('req_admin_only')) . '</span></td></tr>';
            continue;
        }
        $hidden = csrf_field() . '<input type="hidden" name="back" value="' . $here . '"><input type="hidden" name="sid" value="' . $sid . '">'
            . '<input type="hidden" name="map" value="' . h($r['name']) . '"><input type="hidden" name="median" value="' . (int) $r['median'] . '">';
        echo '<td class="mod-actions req-actions row-actions"><form method="post" action="' . h(moderate_url()) . '" data-safe data-title="' . h(t('tier_rev_set_title'))
            . '" data-confirm="' . h(t('tier_rev_confirm_set', $r['name'], tier_name($r['median']), $server)) . '">' . $hidden . '<input type="hidden" name="op" value="tier_set">'
            . '<button type="submit" class="small">' . site_icon('check') . h(t('tier_rev_set', tier_name($r['median']))) . '</button></form>'
            . '<form method="post" action="' . h(moderate_url()) . '" data-safe data-title="' . h(t('tier_rev_skip_title')) . '" data-confirm="'
            . h(t('tier_rev_confirm_skip', $r['name'], TIER_REVIEW_AGAIN)) . '">' . $hidden . '<input type="hidden" name="op" value="tier_skip">'
            . '<button type="submit" class="small">' . site_icon('hidden') . h(t('tier_rev_skip')) . '</button></form></td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'requests', 'kind'=>'tier', 'fs'=>$fs ?: '']) . '</section>';
}

// the runs waiting for a decision, for the moderators of runs (mod_runs): each opens the run's page, where
// they decide (lib/run_review.php run_mod_card); an admin sees the same list
function moderate_runs(): void
{
    $servers = registered_servers();
    $fs = get_int('fs');
    $climb = run_mod_servers();
    echo '<section class="card"><h2>' . h(t('mod_tab_runs')) . '</h2><p class="dim">' . h(t('run_mod_tab_help')) . '</p>';
    if (!$climb) {
        echo '<p class="dim">' . h(t('run_mod_tab_empty')) . '</p></section>';
        return;
    }
    if (count($climb) > 1) {
        echo '<form class="toolbar community-filters" method="get" action="' . h(base_path() . 'index.php') . '">'
            . '<input type="hidden" name="s" value="' . server_id() . '"><input type="hidden" name="p" value="moderate"><input type="hidden" name="t" value="runs">'
            . '<select name="fs" aria-label="' . h(t('list_server')) . '"><option value="">' . h(t('list_all_servers')) . '</option>';
        foreach ($climb as $id) echo '<option value="' . $id . '"' . ($id === $fs ? ' selected' : '') . '>' . h($servers[$id]['name']) . '</option>';
        echo '</select><button type="submit">' . site_icon('search') . h(t('list_search_btn')) . '</button></form>';
    }
    $in = in_array($fs, $climb, true) ? [$fs] : $climb;
    $where = "r.status='pending' AND r.server_id IN (" . implode(',', $in) . ')';
    $total = (int) val('SELECT COUNT(*) FROM zs_climb_runs r WHERE ' . $where);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
    $items = $total ? rows('SELECT r.server_id, r.run_id, r.map_name, r.climb_mode, r.player_name, r.ms, r.run_date, r.flag_bits, r.status,
        EXISTS(SELECT 1 FROM zs_climb_decisions d WHERE d.server_id=r.server_id AND d.run_id=r.run_id AND d.applied_at IS NULL) AS waiting
        FROM zs_climb_runs r WHERE ' . $where . ' ORDER BY r.run_date, r.run_id LIMIT ?, ?', [$off, $per]) : [];
    echo '<p class="dim small">' . h(t('community_count', fmt_num($total))) . '</p>';
    if (!$items) {
        echo '<p class="dim">' . h(t('run_mod_tab_empty')) . '</p></section>';
        return;
    }
    echo '<div class="scroll"><table class="list mod-table run-mod-table"><thead><tr><th>' . h(t('run')) . '</th><th>' . h(t('req_map')) . '</th><th>' . h(t('player'))
        . '</th>' . (count($climb) > 1 ? '<th>' . h(t('list_server')) . '</th>' : '') . '<th>' . h(t('marks')) . '</th><th>' . h(t('mod_state')) . '</th><th></th></tr></thead><tbody>';
    foreach ($items as $r) {
        $sid = (int) $r['server_id'];
        $link = url(['s'=>$sid, 'p'=>'run', 'run'=>(int) $r['run_id']]);
        echo '<tr><td class="nowrap"><a class="mono" href="' . h($link) . '">' . h(fmt_ms((int) $r['ms'])) . '</a><div class="dim small">#' . (int) $r['run_id'] . ' · '
            . h(fmt_date((string) $r['run_date'], false)) . '</div></td><td>' . map_cell((string) $r['map_name'], 'xs', $sid, null, false) . '</td><td>' . h((string) $r['player_name']) . '</td>'
            . (count($climb) > 1 ? '<td>' . h((string) ($servers[$sid]['name'] ?? '#' . $sid)) . '</td>' : '')
            . '<td>' . flag_badges((int) $r['flag_bits'], 'pending') . '</td><td class="dim small">' . h(t((int) $r['waiting'] ? 'run_mod_state_game' : 'run_mod_state_wait')) . '</td>'
            . '<td class="r"><a class="btn small" href="' . h($link . '#run-decision') . '">' . site_icon('review') . h(t('run_mod_open')) . '</a></td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'runs', 'fs'=>$fs ?: '']) . '</section>';
}
