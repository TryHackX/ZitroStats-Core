<?php
declare(strict_types=1);

// 7.6.0: the friends of a member, a tab of its account (p=account&tab=friends): its friends, the invitations waiting
// for its answer, the ones it sent and the players it blocks, with the search of players to invite. The forms go to
// p=talk (people_op, lib/people.php); assets/social.js sends them with fetch and takes a row away. While the admin
// turned the friends off (Admin -> Community) only the blocked players are left. And the card of the member's social
// choices on the Privacy tab.

const FR_VIEWS = ['friends', 'incoming', 'sent', 'blocked'];

function friends_url(array $p = []): string
{
    return url(['p'=>'account', 'tab'=>'friends'] + $p);
}

function friends_account_tab(array $viewer): void
{
    $me = people_me_id();
    $on = people_friends_on();
    $counts = people_counts($me);
    $view = get_str('view', 8);
    if (!$on) $view = 'blocked';
    elseif (!in_array($view, FR_VIEWS, true)) $view = $counts['incoming'] > 0 ? 'incoming' : 'friends';
    $filter = trim(get_str('ff', 40));
    echo '<h1>' . site_icon('friends') . h(t($on ? 'fr_tab' : 'fr_list_blocked')) . '</h1>';
    if (!$on) echo '<p class="note">' . h(t('fr_off_note')) . '</p>';
    if ($on) {
        echo '<nav class="tabs fr-tabs" aria-label="' . h(t('fr_tab')) . '">';
        foreach (FR_VIEWS as $v) {
            $n = $counts[$v];
            $cur = $v === $view;
            echo '<a class="tab' . ($cur ? ' on' : '') . '"' . ($cur ? ' aria-current="page"' : '') . ' href="' . h(friends_url(['view'=>$v])) . '" data-fr-tab="' . $v . '">'
                . site_icon(['friends'=>'friends', 'incoming'=>'friend_add', 'sent'=>'send', 'blocked'=>'block'][$v]) . '<span>' . h(t('fr_list_' . $v)) . '</span>'
                . '<span class="tab-count' . ($v === 'incoming' && $n > 0 ? ' warn' : '') . '" data-fr-count="' . $v . '"' . ($n > 0 ? '' : ' hidden') . '>' . fmt_num($n) . '</span></a>';
        }
        echo '</nav>';
        friends_find($me, $view);
    }
    friends_list($me, $view, $filter, $counts[$view]);
}

// "Find players": members by the name, then profiles of this server whose player has an account (people_search)
function friends_find(int $me, string $view): void
{
    $fq = trim(get_str('fq', 40));
    echo '<section class="card fr-find" id="fr-find" aria-labelledby="fr-find-title"><h2 id="fr-find-title">' . site_icon('search_people') . h(t('fr_find')) . '</h2>'
        . '<form method="get" class="fr-find-form" action="' . h(base_path() . 'index.php') . '" role="search">'
        . (server_scope_param() !== '' ? '<input type="hidden" name="s" value="' . h(server_scope_param()) . '">' : '')
        . '<input type="hidden" name="p" value="account"><input type="hidden" name="tab" value="friends"><input type="hidden" name="view" value="' . h($view) . '">'
        . '<label class="fr-find-q">' . site_icon('search') . '<input type="search" name="fq" value="' . h($fq) . '" minlength="2" maxlength="40" autocomplete="off" placeholder="'
        . h(t('fr_find_ph')) . '" aria-label="' . h(t('fr_find')) . '" data-fr-find></label><button type="submit">' . h(t('search')) . '</button></form>'
        . '<div class="fr-found" data-fr-found aria-live="polite">' . (mb_strlen($fq) >= 2 ? friends_found_html($me, $fq) : '') . '</div></section>';
}

function friends_found_html(int $me, string $q): string
{
    $found = people_search_cards(people_search($q, 8, $me));
    if (!$found) return '<p class="dim fr-none">' . h(t('fr_find_none')) . '</p>';
    $back = 'p=account&tab=friends&view=' . rawurlencode(get_str('view', 8) ?: 'friends') . '&fq=' . rawurlencode($q) . '#fr-find';
    $out = '<ul class="fr-rows">';
    foreach ($found as $r) {
        $c = $r['card'];
        $out .= '<li class="fr-row">' . people_avatar($c) . '<span class="fr-who">' . people_name_html($c, false) . '</span>'
            . people_buttons((int) $r['member'], 'find', (string) $r['profile'], $back) . '</li>';
    }
    return $out . '</ul>';
}

// One of the four lists, newest first; the filter by the name (the script filters as one types, without it the page)
function friends_list(int $me, string $view, string $filter, int $total): void
{
    $rows = $me > 0 ? people_list($me, $view) : [];
    $cards = people_cards(array_column($rows, 'other'));
    echo '<section class="card fr-list" id="fr-list" aria-labelledby="fr-list-title"><div class="fr-list-head"><h2 id="fr-list-title">' . h(t('fr_list_' . $view))
        . ' <span class="dim" data-fr-total>' . fmt_num($total) . '</span></h2>';
    if (count($rows) > 6) {
        echo '<form method="get" class="fr-filter" action="' . h(base_path() . 'index.php') . '" role="search">'
            . (server_scope_param() !== '' ? '<input type="hidden" name="s" value="' . h(server_scope_param()) . '">' : '')
            . '<input type="hidden" name="p" value="account"><input type="hidden" name="tab" value="friends"><input type="hidden" name="view" value="' . h($view) . '">'
            . '<label class="fr-find-q">' . site_icon('filters') . '<input type="search" name="ff" value="' . h($filter) . '" maxlength="40" placeholder="' . h(t('fr_filter'))
            . '" aria-label="' . h(t('fr_filter')) . '" data-fr-filter></label><noscript><button type="submit" class="small">' . h(t('search')) . '</button></noscript></form>';
    }
    echo '</div>';
    $back = 'p=account&tab=friends&view=' . $view . ($filter !== '' ? '&ff=' . rawurlencode($filter) : '') . '#fr-list';
    $shown = 0;
    $out = '';
    foreach ($rows as $r) {
        $c = $cards[$r['other']] ?? people_card($r['other']);
        if ($filter !== '' && mb_stripos($c['name'], $filter) === false) continue;
        $shown++;
        $out .= '<li class="fr-row" id="fr-' . (int) $c['id'] . '" data-fr-name="' . h(mb_strtolower($c['name'])) . '">' . people_avatar($c)
            . '<span class="fr-who">' . people_name_html($c, false) . '<span class="fr-since">' . h(t('fr_since_' . $view, community_date($r['at'], false))) . '</span></span>'
            . '<span class="fr-ops">' . friends_row_ops($view, $c, $back) . '</span></li>';
    }
    echo $out !== '' ? '<ul class="fr-rows" data-fr-rows="' . $view . '">' . $out . '</ul>' : '';
    // a list longer than one page draws its newest part (friends stop at the limit of the panel, at most that many)
    if ($total > count($rows)) echo '<p class="dim small fr-newest">' . h(t('fr_list_newest', fmt_num(count($rows)), fmt_num($total))) . '</p>';
    echo '<p class="dim fr-none" data-fr-empty data-fr-none="' . h(t('fr_none_' . $view)) . '" data-fr-filtered="' . h(t('fr_filter_none')) . '"' . ($shown > 0 ? ' hidden' : '') . '>'
        . h(t($filter !== '' && $rows ? 'fr_filter_none' : 'fr_none_' . $view)) . '</p>';
    echo '</section>';
}

function friends_row_ops(string $view, array $c, string $back): string
{
    $id = (int) $c['id'];
    $form = static function (string $op, string $icon, string $words, string $class = 'btn small', string $confirm = '') use ($id, $back): string {
        return '<form method="post" class="soc-op" action="' . h(url(['p'=>'talk'])) . '" data-fr-row' . ($confirm !== '' ? ' data-soc-confirm="' . h($confirm) . '"' : '') . '>'
            . csrf_field() . '<input type="hidden" name="op" value="' . $op . '"><input type="hidden" name="member" value="' . $id . '">'
            . '<input type="hidden" name="back" value="' . h($back) . '"><button type="submit" class="' . $class . '">' . site_icon($icon) . '<span>' . h($words) . '</span></button></form>';
    };
    return match ($view) {
        'friends' => (messages_on() ? '<a class="btn small" href="' . h(url(['p'=>'messages', 'with'=>$id])) . '">' . site_icon('messages') . '<span>' . h(t('pm_write')) . '</span></a>' : '')
            . $form('fr_remove', 'friend_remove', t('fr_remove'), 'btn small', t('fr_remove_q', $c['name'])),
        'incoming' => $form('fr_accept', 'check', t('fr_accept'), 'btn small primary') . $form('fr_decline', 'reject', t('fr_decline')),
        'sent' => $form('fr_cancel', 'reject', t('fr_cancel')),
        default => $form('blk_unblock', 'unlock', t('blk_unblock')),
    };
}

// ---------------- Account -> Privacy: the social choices ----------------

function social_privacy_card(array $viewer): void
{
    if (!talk_ready()) return;
    $m = $viewer['member'] ?? [];
    $pmOn = messages_on();
    $frOn = people_friends_on();
    $cmtOn = (bool) community_set('cmt_maps') || (bool) community_set('cmt_runs');
    $profiles = $viewer['profiles'] ?? [];
    $servers = registered_servers();
    echo '<section class="card soc-privacy" id="soc-privacy"><h2>' . site_icon('comments') . h(t('soc_privacy_title')) . '</h2><p>' . h(t('soc_privacy_help')) . '</p>'
        . '<form method="post" class="form privacy-form" action="' . h(url(['p'=>'talk'])) . '">' . csrf_field() . '<input type="hidden" name="op" value="soc_prefs">'
        . '<input type="hidden" name="back" value="p=account&amp;tab=privacy#soc-privacy"><div class="limit-grid">';
    if ($pmOn) {
        $own = (string) ($m['pm_who'] ?? '');
        $site = (string) community_set('pm_who');
        $site = $site === 'friends' && !$frOn ? 'all' : $site;
        echo '<label>' . h(t('soc_pm_who')) . '<select name="pm_who"><option value="">' . h(t('soc_default', t('soc_pm_' . $site))) . '</option>';
        foreach (['all', 'friends', 'nobody'] as $v) {
            if ($v === 'friends' && !$frOn) continue;
            echo '<option value="' . $v . '"' . ($own === $v ? ' selected' : '') . '>' . h(t('soc_pm_' . $v)) . '</option>';
        }
        echo '</select></label>';
    }
    if ($frOn) {
        $own = (string) ($m['fr_who'] ?? '');
        echo '<label>' . h(t('soc_fr_who')) . '<select name="fr_who"><option value="">' . h(t('soc_pm_all')) . '</option><option value="nobody"' . ($own === 'nobody' ? ' selected' : '')
            . '>' . h(t('soc_pm_nobody')) . '</option></select></label>';
    }
    if (count($profiles) > 1) {
        $cur = (int) ($m['social_pid'] ?? 0) > 0 ? (int) $m['social_sid'] . ':' . (int) $m['social_pid'] : (int) ($m['home_sid'] ?? 0) . ':' . (int) ($m['home_pid'] ?? 0);
        echo '<label>' . h(t('soc_profile')) . '<select name="profile">';
        foreach ($profiles as $p) {
            $key = (int) $p['server_id'] . ':' . (int) $p['profile_id'];
            $srv = (string) ($servers[(int) $p['server_id']]['name'] ?? '#' . $p['server_id']);
            echo '<option value="' . h($key) . '"' . ($key === $cur ? ' selected' : '') . '>' . h((string) $p['name'] . ' · ' . $srv) . '</option>';
        }
        echo '</select></label>';
    }
    echo '</div>';
    // 7.6.0: new messages told on the game server where the member plays (the library reads pm_game)
    if ($pmOn && has_column('zs_web_members', 'pm_game')) {
        echo '<input type="hidden" name="pg_form" value="1"><fieldset class="privacy-parts"><legend>' . h(t('soc_pg_title')) . '</legend>'
            . '<div class="privacy-part-grid"><label class="check"><input type="checkbox" name="pm_game" value="1"' . ((int) ($m['pm_game'] ?? 1) === 1 ? ' checked' : '')
            . '> <span><strong>' . h(t('soc_pg_label')) . '</strong><small>' . h(t('soc_pg_help')) . '</small></span></label></div></fieldset>';
    }
    // 7.8.0: the notifications of comments are rows of the card Notifications (lib/notify_prefs.php) once it is there
    if ($cmtOn && notifications_ready() && !notify_prefs_ready()) {
        $bits = $m['cmt_notify'] ?? null;
        $bits = $bits === null ? array_sum(CMT_BITS) : (int) $bits;
        echo '<input type="hidden" name="cn_form" value="1"><fieldset class="privacy-parts"><legend>' . h(t('soc_cn_title')) . '</legend><div class="privacy-part-grid">';
        foreach (CMT_BITS as $name => $bit) {
            echo '<label class="check"><input type="checkbox" name="cn_' . $name . '" value="1"' . (($bits & $bit) ? ' checked' : '') . '> <span><strong>'
                . h(t('soc_cn_' . $name)) . '</strong><small>' . h(t('soc_cn_' . $name . '_help')) . '</small></span></label>';
        }
        echo '</div></fieldset>';
    }
    echo '<button class="primary" type="submit">' . site_icon('save') . h(t('soc_save')) . '</button></form></section>';
}

// The form of "Delete all my comments" in the danger zone of Privacy (only while the member has some)
function social_purge_form(array $viewer): string
{
    $me = (int) ($viewer['member']['id'] ?? 0);
    if ($me <= 0 || !talk_ready() || !val("SELECT 1 FROM zs_web_comments WHERE author_id=? AND state<>'deleted' LIMIT 1", [$me])) return '';
    return '<form method="post" class="danger-form" action="' . h(url(['p'=>'talk'])) . '" data-confirm="' . h(t('cmt_purge_q')) . '">' . csrf_field()
        . '<input type="hidden" name="op" value="cmt_purge_mine"><input type="hidden" name="back" value="p=account&amp;tab=privacy">'
        . '<label class="check small"><input type="checkbox" name="confirm" value="1" required> ' . h(t('confirm_delete_tick')) . '</label>'
        . '<button type="submit" class="bad">' . site_icon('delete') . h(t('cmt_purge_all')) . '</button></form>';
}
