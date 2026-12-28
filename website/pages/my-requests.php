<?php
declare(strict_types=1);

// 7.12.2: p=requests, "My requests" (the owner's review of 7.12.1): every request of a map the member's account sent or
// supports (lib/requests.php), the newest first (the later of its sending and its decision), in every state, 20 a page,
// with a filter of the state. An open one can be withdrawn; a decided one is history, kept as long as the requests are
// (a year, requests_gc). The page of notifications shows only notifications now (pages/notifications.php); a decision
// is still a notification, and it leads here. Drawn in the frame of the account's pages (pages/account.php).
require_once __DIR__ . '/account.php';

const MY_REQUESTS_PER_PAGE = 20;
const MY_REQUESTS_STATES = ['open', 'approved', 'rejected', 'failed'];

function my_requests_url(array $params = []): string
{
    return url(['p' => 'requests'] + $params);
}

function page_requests(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    if (!requests_ready()) {
        page_error(404, t('community_off'));
        return;
    }
    $viewer = community_viewer();
    if ($viewer === null) redirect(player_signin_url());
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') my_requests_post($viewer);
    $owner = (string) $viewer['owner'];
    requests_look_mine($owner);
    $state = get_str('state', 8);
    if (!in_array($state, MY_REQUESTS_STATES, true)) $state = '';
    page_head(t('req_mine'), notifications_ready() ? 'account' : 'notifications');
    $user = player_private_transport() ? player_current() : null;
    if ($user !== null) account_shell_open($user, 'requests', h(player_signin_url()), csrf_field());
    echo '<h1>' . site_icon('send') . h(t('req_mine')) . '</h1>';
    my_requests_list($owner, $state, get_int('page', 1));
    if ($user !== null) account_shell_close();
    page_foot();
}

function my_requests_post(array $viewer): void
{
    $back = [];
    $state = get_str('state', 8);
    if (in_array($state, MY_REQUESTS_STATES, true)) $back['state'] = $state;
    if (get_int('page', 1) > 1) $back['page'] = get_int('page', 1);
    try {
        if (!csrf_ok()) throw new CommunityRefusal(403, t('form_expired'));
        if (post_str('op', 8) !== 'withdraw') throw new CommunityRefusal(400, t('failed'));
        flash('ok', request_withdraw_mine((string) $viewer['owner'], post_str('rid', 10)));
    } catch (CommunityRefusal $e) {
        flash('bad', $e->getMessage());
    }
    redirect(my_requests_url($back));
}

// His support of an open request goes; a request nobody supports any more goes with it. The words of the result.
function request_withdraw_mine(string $owner, string $id): string
{
    if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id)) throw new CommunityRefusal(404, t('req_gone'));
    return community_atomic(static function () use ($id, $owner) {
        $r = row('SELECT state, name, kind FROM zs_web_requests WHERE id=? FOR UPDATE', [(int) $id]);
        if ($r === null || $r['state'] !== 'open') throw new CommunityRefusal(409, t('req_gone'));
        if (!q('DELETE FROM zs_web_request_votes WHERE request_id=? AND owner=UNHEX(?)', [(int) $id, $owner])->rowCount()) {
            throw new CommunityRefusal(409, t('req_gone'));
        }
        $last = !(int) val('SELECT COUNT(*) FROM zs_web_request_votes WHERE request_id=?', [(int) $id]);
        if ($r['kind'] === 'tele' || $r['kind'] === 'telefix') tele_request_closed((int) $id, 'superseded', $last ? null : $owner);
        if ($last) q('DELETE FROM zs_web_requests WHERE id=?', [(int) $id]);
        return t('req_withdrawn', (string) $r['name']);
    });
}

// One page of his requests ($state: one state, '' every one) under the filter of the states (those he has requests in,
// counted)
function my_requests_list(string $owner, string $state, int $page): void
{
    $counts = [];
    foreach (rows('SELECT r.state, COUNT(*) AS n FROM zs_web_requests r JOIN zs_web_request_votes v ON v.request_id=r.id WHERE v.owner=UNHEX(?) GROUP BY r.state', [$owner]) as $c) {
        $counts[(string) $c['state']] = (int) $c['n'];
    }
    $total = $state !== '' ? ($counts[$state] ?? 0) : array_sum($counts);
    [$off, $pages, $page, $per] = paging($total, $page, MY_REQUESTS_PER_PAGE);
    $where = 'v.owner=UNHEX(?)' . ($state !== '' ? ' AND r.state=?' : '');
    $args = $state !== '' ? [$owner, $state] : [$owner];
    // the date of the member's own request or support (v.created), not of the request a first player opened
    $items = $total ? rows("SELECT r.*, v.created AS mine_at, (SELECT COUNT(*) FROM zs_web_request_votes x WHERE x.request_id=r.id) AS votes FROM zs_web_requests r
        JOIN zs_web_request_votes v ON v.request_id=r.id WHERE $where ORDER BY GREATEST(v.created, r.decided_at) DESC, r.id DESC LIMIT ?, ?", array_merge($args, [$off, $per])) : [];
    echo '<section class="card my-requests"><p class="dim small">' . h(t('req_mine_help')) . '</p>';
    if ($counts) {
        echo '<div class="filters req-filters" role="group" aria-label="' . h(t('mod_state')) . '">';
        foreach (array_merge([''], MY_REQUESTS_STATES) as $k) {
            $n = $k === '' ? array_sum($counts) : ($counts[$k] ?? 0);
            if ($n === 0 && $k !== $state) continue;
            $on = $k === $state;
            echo '<a class="chip' . ($on ? ' on' : '') . '"' . ($on ? ' aria-current="true"' : '') . ' href="' . h(my_requests_url($k !== '' ? ['state' => $k] : [])) . '">'
                . h(t($k === '' ? 'req_my_all' : 'req_state_' . $k)) . ' <span class="dim">' . h(fmt_num($n)) . '</span></a>';
        }
        echo '</div>';
    }
    if (!$items) {
        echo '<p class="dim">' . h(t($state !== '' && $counts ? 'req_my_none_state' : 'req_mine_empty')) . '</p></section>';
        return;
    }
    $servers = registered_servers();
    $back = my_requests_url(($state !== '' ? ['state' => $state] : []) + ($page > 1 ? ['page' => $page] : []));
    echo '<div class="scroll"><table class="list stack-sm req-table"><thead><tr><th>' . h(t('req_map')) . '</th><th>' . h(t('req_kind')) . '</th><th>'
        . h(t('list_server')) . '</th><th class="r">' . h(t('req_votes')) . '</th><th>' . h(t('mod_state')) . '</th><th>' . h(t('req_my_when')) . '</th><th></th></tr></thead><tbody>';
    foreach ($items as $r) {
        $sid = (int) $r['server_id'];
        $st = (string) $r['state'];
        $k = (string) $r['kind'];
        $note = $st === 'rejected' ? (string) $r['reason'] : ($st === 'failed' ? t('req_failed_note')
            : ($st === 'approved' ? t((string) $r['result'] === '' ? 'req_waits_server' : 'req_result_ok')
            : t(in_array($k, ['unrotate', 'tele', 'telefix'], true) ? 'req_wait_hint_admin' : 'req_wait_hint')));
        $decided = $st !== 'open' && (int) $r['decided_at'] > 0;
        $when = t('req_my_sent', community_date((int) $r['mine_at'])) . ($decided ? ' · ' . t('req_my_decided', community_date((int) $r['decided_at'])) : '');
        // an open one can be withdrawn; a decided one is history (no delete, no hide)
        $action = $st === 'open' ? '<form method="post" action="' . h($back) . '" data-confirm="' . h(t('req_withdraw_question', (string) $r['name'])) . '">' . csrf_field()
            . '<input type="hidden" name="op" value="withdraw"><input type="hidden" name="rid" value="' . (int) $r['id'] . '">'
            . '<button type="submit" class="small">' . site_icon('reject') . h(t('req_withdraw')) . '</button></form>' : '';
        echo '<tr id="req-' . (int) $r['id'] . '"><td class="cell-main"><a href="' . h(url(['s' => $sid, 'p' => 'map', 'map' => (string) $r['name']])) . '">' . h((string) $r['name']) . '</a></td>'
            . '<td>' . request_kind_badge($k) . '</td>'
            . '<td>' . h((string) ($servers[$sid]['name'] ?? '#' . $sid)) . '</td><td class="r">' . fmt_num((int) $r['votes']) . '</td>'
            . '<td><span class="badge ' . (['open'=>'info', 'approved'=>'ok', 'rejected'=>'bad', 'failed'=>'warn'][$st] ?? 'info') . '">' . h(t('req_state_' . $st)) . '</span>'
            . ($note !== '' ? '<div class="dim small">' . h($note) . '</div>' : '') . '</td>'
            . '<td class="nowrap" title="' . h($when) . '">' . h(community_date((int) ($decided ? $r['decided_at'] : $r['mine_at']))) . '</td>'
            . '<td class="r' . ($action !== '' ? ' row-actions' : '') . '">' . $action . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['p' => 'requests'] + ($state !== '' ? ['state' => $state] : [])) . '</section>';
}
