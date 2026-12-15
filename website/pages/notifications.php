<?php
declare(strict_types=1);

// 7.5.2: the page is drawn in the frame of the account's pages (its card and menu at the left, pages/account.php)
require_once __DIR__ . '/account.php';

// p=notifications: what a signed-in player should hear of (lib/requests.php): his requests decided, what the
// moderation did to his ratings and his account; and his own requests, open and decided (they stay when the
// admin turned the notifications off). A notification shown is seen (the menu's badge goes away); "Delete all"
// empties the list.

function notifications_url(array $params = []): string
{
    return url(['p' => 'notifications'] + $params);
}

// 7.12.1: a decided request a member took off his list ("Remove from the list" in Your requests) is a row of
// zs_web_notifications of this kind (detail: the request's id, seen at once): the website may only add and delete
// votes, and his vote stays (its count, the notice of the game host's answer). The rows of this kind are never shown,
// counted or deleted as notifications; community_gc removes them 90 days after (the list shows 60 days).
const NOTIFY_HIDE_KIND = 'req_hide';
const NOTIFY_SKIP = " AND kind<>'req_hide'";

function notifications_hide_ready(): bool
{
    return requests_ready() && has_table('zs_web_notifications');
}

// the IDs of the requests the member took off his list, as " AND r.id NOT IN (...)" ('' for none): integers read first,
// so no text column is compared with a number turned into text (whose collation is the connection's, not the table's)
function notifications_hidden_sql(string $owner): string
{
    $ids = [];
    foreach (rows('SELECT detail FROM zs_web_notifications WHERE owner=UNHEX(?) AND kind=?', [$owner, NOTIFY_HIDE_KIND]) as $r) {
        if (preg_match('/^[1-9][0-9]{0,18}$/D', (string) $r['detail'])) $ids[(int) $r['detail']] = true;
    }
    return $ids ? ' AND r.id NOT IN (' . implode(',', array_keys($ids)) . ')' : '';
}

// takes the decided requests $ids the member supports off his list ([] = every decided one he still sees); the number
function notifications_hide_requests(string $owner, array $ids = []): int
{
    $where = "v.owner=UNHEX(?) AND r.state<>'open' AND r.decided_at>?" . notifications_hidden_sql($owner);
    $args = [$owner, time() - 60 * 86400];
    if ($ids) {
        $where .= ' AND r.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $args = array_merge($args, array_map('intval', $ids));
    }
    $found = array_map('intval', array_column(rows("SELECT r.id FROM zs_web_requests r JOIN zs_web_request_votes v ON v.request_id=r.id WHERE $where LIMIT 200", $args), 'id'));
    $now = time();
    foreach ($found as $id) {
        q('INSERT INTO zs_web_notifications (owner, created, seen, kind, server_id, target, detail) VALUES (UNHEX(?), ?, ?, ?, 0, ?, ?)',
            [$owner, $now, $now, NOTIFY_HIDE_KIND, '', (string) $id]);
    }
    return count($found);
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
    // 7.5.0: a filter of the list while players can be followed: what they did, or the rest (lib/follows.php);
    // 7.6.0: comments and friends too
    $filter = get_str('f', 8);
    if (!in_array($filter, array_merge([''], array_keys(notifications_filters())), true)) $filter = '';
    $where = NOTIFY_SKIP . notifications_where($filter);
    $total = $notify ? (int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE owner=UNHEX(?)' . $where, [$owner]) : 0;
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), NOTIFY_PER_PAGE);
    $items = $total ? rows('SELECT * FROM zs_web_notifications WHERE owner=UNHEX(?)' . $where . ' ORDER BY id DESC LIMIT ?, ?', [$owner, $off, $per]) : [];
    $unseen = array_map('intval', array_column(array_filter($items, static fn(array $n): bool => (int) $n['seen'] === 0), 'id'));
    if ($unseen) {
        q('UPDATE zs_web_notifications SET seen=? WHERE owner=UNHEX(?) AND seen=0 AND id IN (' . implode(',', $unseen) . ')', [time(), $owner]);
    }
    $title = t($notify ? 'nt_title' : 'req_mine');
    page_head($title, 'notifications');
    // 7.5.2: a part of the account: its menu at the left, the notifications beside it (as its other tabs)
    $user = player_private_transport() ? player_current() : null;
    if ($user !== null) account_shell_open($user, 'notifications', h(player_signin_url()), csrf_field());
    echo '<h1>' . site_icon('notifications') . h($title) . '</h1>';
    // 7.8.0: which notifications come and how they sound (Account -> Privacy, Account -> Sounds)
    if ($notify && $user !== null && notify_prefs_ready()) {
        echo '<p class="small notify-prefs-links"><a href="' . h(url(['p'=>'account', 'tab'=>'privacy'])) . '#notify-prefs">' . site_icon('settings') . h(t('ntp_settings_link')) . '</a>'
            . (sounds_on() ? ' · <a href="' . h(url(['p'=>'account', 'tab'=>'sounds'])) . '">' . site_icon('volume') . h(t('ntp_sounds_link')) . '</a>' : '') . '</p>';
    }
    if ($notify) notifications_list($items, $total, $page, $pages, $filter);
    if (requests_ready()) notifications_requests($owner, $notify);
    if ($user !== null) account_shell_close();
    page_foot();
}

// The filters of the list beside "All": [filter => its words] (none while there is only one kind of news)
function notifications_filters(): array
{
    $f = [];
    if (talk_ready()) {
        $f['cmt'] = 'nt_f_cmt';
        if (people_friends_on()) $f['fr'] = 'nt_f_fr';
    }
    if (follows_on()) $f['follows'] = 'nt_f_follows';
    return $f ? $f + ['me'=>'nt_f_me'] : [];
}

// 7.5.0: the filter of the list: what the followed players did (fw_*), the rest (about the member); 7.6.0: comments
// (cmt_*) and friends (fr_*), out of "About me". $strict (7.7.0): "About me" leaves out the kinds of all the other
// filters, offered now or not (the clearing of a filter switched off since the page was drawn)
function notifications_where(string $filter, bool $strict = false): string
{
    if ($filter === 'cmt') return " AND LEFT(kind, 4)='cmt_'";
    if ($filter === 'fr') return " AND LEFT(kind, 3)='fr_'";
    if ($filter === 'follows') return " AND LEFT(kind, 3)='fw_'";
    $other = ['cmt'=>"LEFT(kind, 4)<>'cmt_'", 'fr'=>"LEFT(kind, 3)<>'fr_'", 'follows'=>"LEFT(kind, 3)<>'fw_'"];
    if (!$strict) $other = array_intersect_key($other, notifications_filters());
    return $filter === 'me' && $other ? ' AND ' . implode(' AND ', $other) : '';
}

// 7.7.0 (audit WWW-24): the condition of a clearing of the list. Only "All" (no filter) clears everything; a filter the
// page offered and the site has switched off since clears its own kind still (it fell back to everything before), and
// an unknown one clears nothing.
function notifications_clear_where(string $filter): ?string
{
    if ($filter === '') return '';
    if (!in_array($filter, ['cmt', 'fr', 'follows', 'me'], true)) return null;
    return notifications_where($filter, !isset(notifications_filters()[$filter]));
}

// 7.5.0: the runs or the maps of a notification of a followed player, behind a summary
function notify_more(array $view): string
{
    $items = $view[3] ?? [];
    if (!$items) return '';
    $rest = (int) ($view[4] ?? 0);
    $html = '<details class="notify-more"><summary>' . h(t('fw_show', fmt_num(count($items) + $rest))) . '</summary><ul class="notify-runs">';
    foreach ($items as [$what, $words, $href]) {
        $html .= '<li>' . ($href !== '' ? '<a href="' . h($href) . '">' . h($what) . '</a>' : h($what)) . ' <span class="dim">' . h($words) . '</span></li>';
    }
    return $html . ($rest > 0 ? '<li class="dim">' . h(t('fw_more', fmt_num($rest))) . '</li>' : '') . '</ul></details>';
}

// the notifications of one page, newest first ($filter: the chips above them, 7.5.0)
function notifications_list(array $items, int $total, int $page, int $pages, string $filter = ''): void
{
    echo '<section class="card notifications"><div class="card-head"><h2>' . h(t('nt_list')) . '</h2>';
    if ($total) {
        echo '<form method="post" action="' . h(notifications_url()) . '" data-confirm="' . h(t($filter !== '' ? 'nt_clear_question_f' : 'nt_clear_question')) . '">' . csrf_field()
            . '<input type="hidden" name="op" value="clear"><input type="hidden" name="f" value="' . h($filter) . '">'
            . '<button type="submit" class="small bad">' . site_icon('delete') . h(t('nt_clear')) . '</button></form>';
    }
    echo '</div>';
    $filters = notifications_filters();
    if ($filters) {
        echo '<div class="filters notify-filters" role="group" aria-label="' . h(t('nt_filter')) . '">';
        foreach (['' => 'nt_f_all'] + $filters as $k => $label) {
            $on = (string) $k === $filter;
            echo '<a class="chip' . ($on ? ' on' : '') . '"' . ($on ? ' aria-current="true"' : '') . ' href="' . h(notifications_url((string) $k !== '' ? ['f'=>$k] : [])) . '">'
                . h(t($label)) . '</a>';
        }
        echo '</div>';
    }
    if (!$items) {
        echo '<p class="dim">' . h(t(['follows'=>'nt_empty_follows', 'cmt'=>'nt_empty_cmt', 'fr'=>'nt_empty_fr'][$filter] ?? 'nt_empty')) . '</p>';
    } else {
        // 7.6.0: the names and the quoted words of a whole page in one query each (not one a notification)
        if (function_exists('social_notify_prefetch')) social_notify_prefetch($items);
        echo '<ul class="notify-list">';
        foreach ($items as $n) {
            $view = notify_view($n);
            [$icon, $text, $link] = $view;
            $tone = notify_tone((string) $n['kind']);
            echo '<li class="notify-item ' . $tone . ((int) $n['seen'] === 0 ? ' unread' : '') . '"><span class="notify-icon" aria-hidden="true">' . site_icon($icon) . '</span>'
                . '<div class="notify-body"><p>' . h($text) . '</p>' . notify_more($view) . '<small class="dim">' . h(community_date((int) $n['created']))
                . ((int) $n['seen'] === 0 ? ' · <strong class="notify-new">' . h(t('nt_new')) . '</strong>' : '') . '</small></div>'
                . ($link !== '' ? '<a class="btn small" href="' . h($link) . '">' . h(t('nt_open')) . '</a>' : '')
                // 7.12.1: every notification can go on its own (before, only "Delete all" of the list)
                . '<form method="post" class="notify-del" action="' . h(notifications_url(($filter !== '' ? ['f' => $filter] : []) + ($page > 1 ? ['page' => $page] : []))) . '">'
                . csrf_field() . '<input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="' . (int) $n['id'] . '">'
                . '<button type="submit" class="small" title="' . h(t('nt_delete_one')) . '" aria-label="' . h(t('nt_delete_one')) . '">' . site_icon('reject') . '</button></form></li>';
        }
        echo '</ul>' . pager($page, $pages, ['p' => 'notifications'] + ($filter !== '' ? ['f' => $filter] : []));
    }
    echo '</section>';
}

function notifications_post(array $viewer): void
{
    $back = [];
    try {
        if (!csrf_ok()) throw new CommunityRefusal(403, t('form_expired'));
        $owner = (string) $viewer['owner'];
        $op = post_str('op', 8);
        if ($op === 'clear' && notifications_ready()) {
            // 7.5.0: what the filter showed (7.7.0: never more, notifications_clear_where)
            $filter = post_str('f', 8);
            $where = notifications_clear_where($filter);
            if ($where === null) throw new CommunityRefusal(400, t('failed'));
            if (isset(notifications_filters()[$filter])) $back = ['f' => $filter];
            q('DELETE FROM zs_web_notifications WHERE owner=UNHEX(?)' . NOTIFY_SKIP . $where, [$owner]);
            flash('ok', t('nt_cleared'));
        } elseif ($op === 'delete' && notifications_ready()) {
            // 7.12.1: one notification of his, of any kind; the list goes back to the filter and the page it was on
            $id = post_str('id', 20);
            $filter = get_str('f', 8);
            if (isset(notifications_filters()[$filter])) $back['f'] = $filter;
            if (get_int('page', 1) > 1) $back['page'] = get_int('page', 1);
            if (!preg_match('/^[1-9][0-9]{0,19}$/D', $id)
                || !q('DELETE FROM zs_web_notifications WHERE id=? AND owner=UNHEX(?)' . NOTIFY_SKIP, [$id, $owner])->rowCount()) {
                throw new CommunityRefusal(404, t('nt_gone'));
            }
            flash('ok', t('nt_deleted'));
        } elseif (($op === 'reqhide' || $op === 'reqall') && notifications_hide_ready()) {
            // 7.12.1: a decided request off his list (his vote and its count stay), or every decided one he sees
            $id = post_str('rid', 10);
            if ($op === 'reqhide' && !preg_match('/^[1-9][0-9]{0,9}$/D', $id)) throw new CommunityRefusal(404, t('req_gone'));
            $n = notifications_hide_requests($owner, $op === 'reqhide' ? [(int) $id] : []);
            if ($op === 'reqhide' && $n === 0) throw new CommunityRefusal(409, t('req_gone'));
            flash('ok', $op === 'reqhide' ? t('req_hidden') : t('req_hidden_all', $n));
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
    redirect(notifications_url($back));
}

// His own requests: the open ones (he can withdraw his support) and the ones decided in the last weeks
// ($titled: under the notifications, with a title of their own; alone the page's title names them).
function notifications_requests(string $owner, bool $titled = true): void
{
    // 7.12.1: without the decided ones he took off his list (NOTIFY_HIDE_KIND)
    $hide = notifications_hide_ready();
    $items = rows("SELECT r.*, (SELECT COUNT(*) FROM zs_web_request_votes x WHERE x.request_id=r.id) AS votes FROM zs_web_requests r
        JOIN zs_web_request_votes v ON v.request_id=r.id AND v.owner=UNHEX(?) WHERE (r.state='open' OR r.decided_at>?)"
        . ($hide ? notifications_hidden_sql($owner) : '')
        . " ORDER BY r.state='open' DESC, GREATEST(r.created, r.decided_at) DESC LIMIT 100", [$owner, time() - 60 * 86400]);
    $decided = $hide ? count(array_filter($items, static fn(array $r): bool => (string) $r['state'] !== 'open')) : 0;
    $all = $decided > 1 ? '<form method="post" action="' . h(notifications_url()) . '" data-confirm="' . h(t('req_hide_all_q')) . '">' . csrf_field()
        . '<input type="hidden" name="op" value="reqall"><button type="submit" class="small">' . site_icon('delete') . h(t('req_hide_all')) . '</button></form>' : '';
    echo '<section class="card my-requests">' . ($titled || $all !== '' ? '<div class="card-head">' . ($titled ? '<h2>' . h(t('req_mine')) . '</h2>' : '<span></span>') . $all . '</div>' : '')
        . '<p class="dim small">' . h(t($hide ? 'req_mine_help_hide' : 'req_mine_help')) . '</p>';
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
            : ($state === 'approved' ? t((string) $r['result'] === '' ? 'req_waits_server' : 'req_result_ok') : t($k === 'unrotate' ? 'req_wait_hint_admin' : 'req_wait_hint')));
        $action = '';
        if ($state === 'open') {
            $action = '<form method="post" action="' . h(notifications_url()) . '" data-confirm="' . h(t('req_withdraw_question', (string) $r['name'])) . '">' . csrf_field()
                . '<input type="hidden" name="op" value="withdraw"><input type="hidden" name="rid" value="' . (int) $r['id'] . '">'
                . '<button type="submit" class="small">' . site_icon('reject') . h(t('req_withdraw')) . '</button></form>';
        } elseif ($hide) {
            // 7.12.1: a decided request off his list
            $action = '<form method="post" action="' . h(notifications_url()) . '">' . csrf_field()
                . '<input type="hidden" name="op" value="reqhide"><input type="hidden" name="rid" value="' . (int) $r['id'] . '">'
                . '<button type="submit" class="small" title="' . h(t('req_hide_title', (string) $r['name'])) . '" aria-label="' . h(t('req_hide_title', (string) $r['name'])) . '">'
                . site_icon('delete') . h(t('req_hide')) . '</button></form>';
        }
        echo '<tr><td><a href="' . h(url(['s' => $sid, 'p' => 'map', 'map' => (string) $r['name']])) . '">' . h((string) $r['name']) . '</a></td>'
            . '<td>' . request_kind_badge($k) . '</td>'
            . '<td>' . h((string) ($servers[$sid]['name'] ?? '#' . $sid)) . '</td><td class="r">' . fmt_num((int) $r['votes']) . '</td>'
            . '<td><span class="badge ' . (['open'=>'info', 'approved'=>'ok', 'rejected'=>'bad', 'failed'=>'warn'][$state] ?? 'info') . '">' . h(t('req_state_' . $state)) . '</span>'
            . ($note !== '' ? '<div class="dim small">' . h($note) . '</div>' : '') . '</td><td class="r">' . $action . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}
