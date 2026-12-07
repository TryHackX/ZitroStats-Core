<?php
declare(strict_types=1);

// p=notifications: what a signed-in player should hear of (lib/requests.php): his requests decided, what the
// moderation did to his ratings and his account; and his own requests, open and decided (they stay when the
// admin turned the notifications off). A notification shown is seen (the menu's badge goes away); "Delete all"
// empties the list.

function notifications_url(array $params = []): string
{
    return url(['p' => 'notifications'] + $params);
}

function page_notifications(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $notify = notifications_ready();
    if (!$notify && !requests_ready()) {
        page_error(404, t('community_off'));
        return;
    }
    $viewer = community_viewer();
    if ($viewer === null) redirect(player_signin_url());
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') notifications_post($viewer);
    $owner = (string) $viewer['owner'];
    // a request of his that waits for the game host or for a decision made another way is looked at now
    if (requests_ready() && val("SELECT 1 FROM zs_web_requests r JOIN zs_web_request_votes v ON v.request_id=r.id AND v.owner=UNHEX(?)
        WHERE r.state='open' OR (r.state='approved' AND r.result='') LIMIT 1", [$owner]) !== null) {
        requests_sync();
    }
    $total = $notify ? (int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE owner=UNHEX(?)', [$owner]) : 0;
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), NOTIFY_PER_PAGE);
    $items = $total ? rows('SELECT * FROM zs_web_notifications WHERE owner=UNHEX(?) ORDER BY id DESC LIMIT ?, ?', [$owner, $off, $per]) : [];
    $unseen = array_map('intval', array_column(array_filter($items, static fn(array $n): bool => (int) $n['seen'] === 0), 'id'));
    if ($unseen) {
        q('UPDATE zs_web_notifications SET seen=? WHERE owner=UNHEX(?) AND seen=0 AND id IN (' . implode(',', $unseen) . ')', [time(), $owner]);
    }
    $title = t($notify ? 'nt_title' : 'req_mine');
    page_head($title, 'notifications');
    echo '<h1>' . site_icon('notifications') . h($title) . '</h1>';
    if ($notify) notifications_list($items, $total, $page, $pages);
    if (requests_ready()) notifications_requests($owner, $notify);
    page_foot();
}

// the notifications of one page, newest first
function notifications_list(array $items, int $total, int $page, int $pages): void
{
    echo '<section class="card notifications"><div class="card-head"><h2>' . h(t('nt_list')) . '</h2>';
    if ($total) {
        echo '<form method="post" action="' . h(notifications_url()) . '" data-confirm="' . h(t('nt_clear_question')) . '">' . csrf_field()
            . '<input type="hidden" name="op" value="clear"><button type="submit" class="small bad">' . site_icon('delete') . h(t('nt_clear')) . '</button></form>';
    }
    echo '</div>';
    if (!$items) {
        echo '<p class="dim">' . h(t('nt_empty')) . '</p>';
    } else {
        echo '<ul class="notify-list">';
        foreach ($items as $n) {
            [$icon, $text, $link] = notify_view($n);
            $kind = (string) $n['kind'];
            $tone = str_starts_with($kind, 'req_ok') || str_starts_with($kind, 'unblock') || $kind === 'mod_restore' || $kind === 'mod_approve' ? 'ok'
                : (str_starts_with($kind, 'req_failed') ? 'warn' : 'bad');
            echo '<li class="notify-item ' . $tone . ((int) $n['seen'] === 0 ? ' unread' : '') . '"><span class="notify-icon" aria-hidden="true">' . site_icon($icon) . '</span>'
                . '<div class="notify-body"><p>' . h($text) . '</p><small class="dim">' . h(community_date((int) $n['created']))
                . ((int) $n['seen'] === 0 ? ' · <strong class="notify-new">' . h(t('nt_new')) . '</strong>' : '') . '</small></div>'
                . ($link !== '' ? '<a class="btn small" href="' . h($link) . '">' . h(t('nt_open')) . '</a>' : '') . '</li>';
        }
        echo '</ul>' . pager($page, $pages, ['p' => 'notifications']);
    }
    echo '</section>';
}

function notifications_post(array $viewer): void
{
    try {
        if (!csrf_ok()) throw new CommunityRefusal(403, t('form_expired'));
        $owner = (string) $viewer['owner'];
        $op = post_str('op', 8);
        if ($op === 'clear' && notifications_ready()) {
            q('DELETE FROM zs_web_notifications WHERE owner=UNHEX(?)', [$owner]);
            flash('ok', t('nt_cleared'));
        } elseif ($op === 'withdraw' && requests_ready()) {
            $id = post_str('rid', 10);
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id)) throw new CommunityRefusal(404, t('req_gone'));
            // his support goes; a request nobody supports any more goes with it
            flash('ok', community_atomic(static function () use ($id, $owner) {
                $r = row('SELECT state, name FROM zs_web_requests WHERE id=? FOR UPDATE', [(int) $id]);
                if ($r === null || $r['state'] !== 'open') throw new CommunityRefusal(409, t('req_gone'));
                if (!q('DELETE FROM zs_web_request_votes WHERE request_id=? AND owner=UNHEX(?)', [(int) $id, $owner])->rowCount()) {
                    throw new CommunityRefusal(409, t('req_gone'));
                }
                if (!(int) val('SELECT COUNT(*) FROM zs_web_request_votes WHERE request_id=?', [(int) $id])) q('DELETE FROM zs_web_requests WHERE id=?', [(int) $id]);
                return t('req_withdrawn', (string) $r['name']);
            }));
        } else {
            throw new CommunityRefusal(400, t('failed'));
        }
    } catch (CommunityRefusal $e) {
        flash('bad', $e->getMessage());
    }
    redirect(notifications_url());
}

// His own requests: the open ones (he can withdraw his support) and the ones decided in the last weeks
// ($titled: under the notifications, with a title of their own; alone the page's title names them).
function notifications_requests(string $owner, bool $titled = true): void
{
    $items = rows("SELECT r.*, (SELECT COUNT(*) FROM zs_web_request_votes x WHERE x.request_id=r.id) AS votes FROM zs_web_requests r
        JOIN zs_web_request_votes v ON v.request_id=r.id AND v.owner=UNHEX(?) WHERE r.state='open' OR r.decided_at>?
        ORDER BY r.state='open' DESC, GREATEST(r.created, r.decided_at) DESC LIMIT 100", [$owner, time() - 60 * 86400]);
    echo '<section class="card my-requests">' . ($titled ? '<h2>' . h(t('req_mine')) . '</h2>' : '') . '<p class="dim small">' . h(t('req_mine_help')) . '</p>';
    if (!$items) {
        echo '<p class="dim">' . h(t('req_mine_empty')) . '</p></section>';
        return;
    }
    $servers = registered_servers();
    echo '<div class="scroll"><table class="list req-table"><thead><tr><th>' . h(t('req_map')) . '</th><th>' . h(t('req_kind')) . '</th><th>'
        . h(t('list_server')) . '</th><th class="r">' . h(t('req_votes')) . '</th><th>' . h(t('mod_state')) . '</th><th></th></tr></thead><tbody>';
    foreach ($items as $r) {
        $sid = (int) $r['server_id'];
        $state = (string) $r['state'];
        $k = (string) $r['kind'];
        $note = $state === 'rejected' ? (string) $r['reason'] : ($state === 'failed' ? t('req_failed_note')
            : ($state === 'approved' ? t((string) $r['result'] === '' ? 'req_waits_server' : 'req_result_ok') : t('req_wait_hint')));
        $action = '';
        if ($state === 'open') {
            $action = '<form method="post" action="' . h(notifications_url()) . '" data-confirm="' . h(t('req_withdraw_question', (string) $r['name'])) . '">' . csrf_field()
                . '<input type="hidden" name="op" value="withdraw"><input type="hidden" name="rid" value="' . (int) $r['id'] . '">'
                . '<button type="submit" class="small">' . site_icon('reject') . h(t('req_withdraw')) . '</button></form>';
        }
        echo '<tr><td><a href="' . h(url(['s' => $sid, 'p' => 'map', 'map' => (string) $r['name']])) . '">' . h((string) $r['name']) . '</a></td>'
            . '<td><span class="badge ' . ($k === 'coop' ? 'warn' : 'info') . '">' . site_icon($k === 'coop' ? 'teams' : 'upload') . ' ' . h(t('req_kind_' . $k)) . '</span></td>'
            . '<td>' . h((string) ($servers[$sid]['name'] ?? '#' . $sid)) . '</td><td class="r">' . fmt_num((int) $r['votes']) . '</td>'
            . '<td><span class="badge ' . (['open'=>'info', 'approved'=>'ok', 'rejected'=>'bad', 'failed'=>'warn'][$state] ?? 'info') . '">' . h(t('req_state_' . $state)) . '</span>'
            . ($note !== '' ? '<div class="dim small">' . h($note) . '</div>' : '') . '</td><td class="r">' . $action . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}
