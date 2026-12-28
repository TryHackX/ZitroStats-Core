<?php
declare(strict_types=1);

// 7.5.2: the page is drawn in the frame of the account's pages (its card and menu at the left, pages/account.php)
require_once __DIR__ . '/account.php';
// 7.12.2: the member's requests have a page of their own (p=requests)
require_once __DIR__ . '/my-requests.php';

// p=notifications: what a signed-in player should hear of (lib/requests.php): his requests decided, what the
// moderation did to his ratings and his account. A notification shown is seen (the menu's badge goes away); each can
// be deleted (7.12.1), "Delete all" empties the list. 7.12.2: only notifications; his requests, open and decided, are
// on "My requests" (pages/my-requests.php), which a decision's notification leads to.

function notifications_url(array $params = []): string
{
    return url(['p' => 'notifications'] + $params);
}

// 7.12.2: the marks of 7.12.1's "Remove from the list" (rows of kind req_hide) are never listed or counted; the first
// clean-up after the upgrade removes them (lib/requests.php requests_gc), "Delete all" with the rest
const NOTIFY_SKIP = " AND kind<>'req_hide'";

function page_notifications(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $notify = notifications_ready();
    if (!$notify) {
        // 7.12.2: without notifications the page of his requests stands alone
        if (requests_ready()) redirect(my_requests_url());
        page_error(404, t('community_off'));
        return;
    }
    $viewer = community_viewer();
    if ($viewer === null) redirect(player_signin_url());
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') notifications_post($viewer);
    $owner = (string) $viewer['owner'];
    // a decision of a request of his made since is told now
    requests_look_mine($owner);
    // 7.5.0: a filter of the list while players can be followed: what they did, or the rest (lib/follows.php);
    // 7.6.0: comments and friends too
    $filter = get_str('f', 8);
    if (!in_array($filter, array_merge([''], array_keys(notifications_filters())), true)) $filter = '';
    $where = NOTIFY_SKIP . notifications_where($filter);
    // "Delete all" of this page takes nothing that comes after it
    $drawn = time();
    $total = (int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE owner=UNHEX(?)' . $where, [$owner]);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), NOTIFY_PER_PAGE);
    // newest first by the time: a grouped notification that came up again (notify_count) is at the top of the first page
    $items = $total ? rows('SELECT * FROM zs_web_notifications WHERE owner=UNHEX(?)' . $where . ' ORDER BY created DESC, id DESC LIMIT ?, ?', [$owner, $off, $per]) : [];
    // seen: only the version of a row this page shows (its time and detail) - one grouped meanwhile stays unread
    $unseen = array_filter($items, static fn(array $n): bool => (int) $n['seen'] === 0);
    if ($unseen) {
        $cond = [];
        $args = [time(), $owner];
        foreach ($unseen as $n) {
            $cond[] = '(id=? AND created=? AND detail=?)';
            array_push($args, (int) $n['id'], (int) $n['created'], (string) $n['detail']);
        }
        q('UPDATE zs_web_notifications SET seen=? WHERE owner=UNHEX(?) AND seen=0 AND (' . implode(' OR ', $cond) . ')', $args);
    }
    $title = t('nt_title');
    page_head($title, 'notifications');
    // 7.5.2: a part of the account: its menu at the left, the notifications beside it (as its other tabs)
    $user = player_private_transport() ? player_current() : null;
    if ($user !== null) account_shell_open($user, 'notifications', h(player_signin_url()), csrf_field());
    echo '<h1>' . site_icon('notifications') . h($title) . '</h1>';
    echo notifications_links($user !== null);
    notifications_list($items, $total, $page, $pages, $filter, $drawn);
    if ($user !== null) account_shell_close();
    page_foot();
}

// The links above the list: the settings and the sounds of the notifications (in the frame of the account) and "My requests"
function notifications_links(bool $framed): string
{
    $links = [];
    if ($framed && notify_prefs_ready()) {
        $links[] = '<a href="' . h(url(['p'=>'account', 'tab'=>'notify'])) . '#notify-prefs">' . site_icon('settings') . h(t('ntp_settings_link')) . '</a>';
        if (sounds_on()) $links[] = '<a href="' . h(url(['p'=>'account', 'tab'=>'sounds'])) . '">' . site_icon('volume') . h(t('ntp_sounds_link')) . '</a>';
    }
    if (requests_ready()) $links[] = '<a href="' . h(my_requests_url()) . '">' . site_icon('send') . h(t('req_mine')) . '</a>';
    return $links ? '<p class="small notify-prefs-links">' . implode(' · ', $links) . '</p>' : '';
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

// the notifications of one page, newest first ($filter: the chips above them; $drawn: when they were read)
function notifications_list(array $items, int $total, int $page, int $pages, string $filter = '', int $drawn = 0): void
{
    echo '<section class="card notifications"><div class="card-head"><h2>' . h(t('nt_list')) . '</h2>';
    if ($total) {
        echo '<form method="post" action="' . h(notifications_url()) . '" data-confirm="' . h(t($filter !== '' ? 'nt_clear_question_f' : 'nt_clear_question')) . '">' . csrf_field()
            . '<input type="hidden" name="op" value="clear"><input type="hidden" name="f" value="' . h($filter) . '"><input type="hidden" name="until" value="' . $drawn . '">'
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
    $to = null;
    try {
        if (!csrf_ok()) throw new CommunityRefusal(403, t('form_expired'));
        $owner = (string) $viewer['owner'];
        $op = post_str('op', 8);
        if ($op === 'clear' && notifications_ready()) {
            // what the page showed: its filter, and nothing that came (or came up again) after it was drawn
            $filter = post_str('f', 8);
            $where = notifications_clear_where($filter);
            if ($where === null) throw new CommunityRefusal(400, t('failed'));
            if (isset(notifications_filters()[$filter])) $back = ['f' => $filter];
            $until = post_str('until', 11);
            $until = preg_match('/^[1-9][0-9]{0,10}$/D', $until) ? (int) $until : time();
            q('DELETE FROM zs_web_notifications WHERE owner=UNHEX(?)' . $where . ' AND created<=?', [$owner, $until]);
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
        } elseif ($op === 'withdraw' && requests_ready()) {
            // 7.12.2: a page of 7.12.1 still open in a browser: the request is withdrawn on "My requests"
            $to = my_requests_url();
            flash('ok', request_withdraw_mine($owner, post_str('rid', 10)));
        } else {
            throw new CommunityRefusal(400, t('failed'));
        }
    } catch (CommunityRefusal $e) {
        flash('bad', $e->getMessage());
    }
    redirect($to ?? notifications_url($back));
}
