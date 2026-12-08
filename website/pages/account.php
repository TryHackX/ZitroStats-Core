<?php
declare(strict_types=1);

function page_account(): void
{
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    $title = t('nav_account');
    $error = '';
    $steamBase = player_steam_base_url();
    $secure = player_private_transport();
    $sid = server_id();
    try {
        if (!$secure && (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' || get_str('steam',10) === 'return')) {
            http_response_code(403);
        } elseif (get_str('steam',10) === 'return') {
            $login = player_steam_return(get_str('state',128),$_SERVER['QUERY_STRING'] ?? '','player_steam_provider_confirms');
            if ($login === null) {
                http_response_code(403);
                $error = t('steam_unconfirmed');
            } elseif (!player_steam_profiles($login['id'])) {
                $error = t('steam_missing');
            } else {
                player_set_session(['type'=>'steam','steam'=>$login['id']]);
                redirect(player_return_url($login['dest']));
            }
        } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            if (!csrf_ok()) {
                http_response_code(403);
                $error = t('form_expired');
            } else {
                $action = post_str('action',16);
                // an account with many wrong passwords asks a captcha (when a provider is set up)
                if ($action === 'password' && login_account_strained(login_account_key('player','0|'.post_str('account',128)))) captcha_force('player');
                if ($action === 'logout') {
                    player_set_session(null);
                    redirect(player_return_url(player_destination()));
                } elseif (in_array($action,['steam','password'],true) && !captcha_valid('player')) {
                    http_response_code(403);
                    $error=t('captcha_failed');
                } elseif ($action === 'steam' && $steamBase !== null) {
                    redirect(player_steam_begin($steamBase));
                } elseif ($action === 'password') {
                    $status = player_password_login(0,post_str('account',128),is_string($_POST['password'] ?? null) ? $_POST['password'] : '');
                    if ($status === 'ok') redirect(player_return_url(player_destination()));
                    if ($status === 'locked' || $status === 'wait') http_response_code(429);
                    if ($status === 'busy') http_response_code(503);
                    $error = $status === 'locked' ? t('auth_blocked') : ($status === 'wait' ? t('login_wait') :
                        ($status === 'busy' ? t('auth_unavailable') : t('player_login_help')));
                }
            }
        }
    } catch (Throwable $e) {
        error_log('ZitroStats: player authentication unavailable ('.get_class($e).')');
        http_response_code(503);
        $error = t('auth_unavailable');
    }
    $user = player_current();
    $csrf = csrf_field();
    $actionUrl = h(player_signin_url());
    page_head($title,'account');
    // signed in (7.3.0): the account's card and menu at the left, the open part beside it (account_page)
    if ($secure && $user !== null) {
        if ($error !== '') echo '<div role="alert" class="note bad">'.h($error).'</div>';
        account_page($user,$actionUrl,$csrf);
        page_foot();
        return;
    }
    // signed out: the sign-in is one narrow column in the middle (the heading over the card)
    echo '<div class="player-account'.($user === null ? ' auth-page' : '').'"><h1>'.site_icon('players').h($title).'</h1>';
    if ($error !== '') echo '<div role="alert" class="note bad">'.h($error).'</div>';
    if (!$secure) {
        echo '<p class="note">'.h(t('login_https_required')).'</p>';
        if ($steamBase !== null) echo '<a class="btn" href="'.h($steamBase.'/index.php?'.http_build_query(['s'=>$sid,'p'=>'account'] + player_destination())).'">'.
            h(t('login_https_link')).'</a>';
    } else {
        // One form for both ways in: the Steam button sends the captcha's answer too (when one is asked) and
        // skips the checks of the password fields (formnovalidate); its value of action comes last and wins.
        echo '<section class="card auth-card"><h2>'.site_icon('account').h(t('game_account')).'</h2><p class="auth-hint">'.
            h(t('game_password_hint')).'</p>'.
            '<form method="post" class="form auth-form" action="'.$actionUrl.'">'.$csrf.'<input type="hidden" name="action" value="password">';
        echo '<label>'.h(t('game_login_name')).
            '<input required name="account" autocomplete="username" maxlength="64"></label><label>'.h(t('password')).
            '<input required type="password" name="password" autocomplete="current-password" maxlength="128"></label>'.
            captcha_widget('player').'<button class="primary" type="submit">'.site_icon('unlock').h(t('log_in')).'</button>';
        if ($steamBase !== null) {
            echo '<p class="auth-or"><span>'.h(t('auth_or')).'</span></p>'.
                '<button formnovalidate name="action" value="steam">'.site_icon('signin').h(t('steam_sign_in')).'</button>'.
                '<p class="auth-note">'.h(t('steam_link_help')).'</p>';
        }
        echo '</form></section>';
        if ($challenge=captcha_for('player')) echo '<script defer src="'.h(CAPTCHA_PROVIDERS[$challenge['provider']][3]).'"></script>';
    }
    echo '</div>';
    page_foot();
}

// The parts of a signed-in player's account (the profile, the lists and their privacy; lib/community.php):
// [key => [label, icon, count or null]].
function account_tab_list(?array $viewer): array
{
    $tabs = ['' => [t('account_profile'), 'account', null]];
    if ($viewer !== null) {
        $owner = (string) $viewer['owner'];
        if (community_set('fav_enabled')) $tabs['favorites'] = [t('fav_title'), 'heart', (int) val('SELECT COUNT(*) FROM zs_web_favorites WHERE owner=UNHEX(?)', [$owner])];
        $tabs['ratings'] = [t('rated_title'), 'star', (int) val("SELECT COUNT(*) FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND state<>'hidden'", [$owner])];
        $tabs['privacy'] = [t('privacy_title'), 'unlock', null];
    }
    return $tabs;
}

// A signed-in player's page: the card of the account (its name, how it signed in, its menu and the sign-out) at the
// left, the open part beside it with its own heading. On a narrow screen the card comes first, its menu in tiles.
function account_page(array $user, string $actionUrl, string $csrf): void
{
    $viewer = community_viewer();
    $tabs = account_tab_list($viewer);
    $tab = get_str('tab', 10);
    if (!isset($tabs[$tab])) $tab = '';
    $profiles = $user['profiles'];
    $name = (string) ($viewer['member']['display'] ?? '') !== '' ? (string) $viewer['member']['display'] : (string) ($profiles[0]['name'] ?? '?');
    $steam = (($_SESSION['player']['type'] ?? '') === 'steam');
    echo '<div class="account-shell"><aside class="account-side">'
        . '<div class="account-id"><span class="account-avatar" aria-hidden="true">' . h(mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8')) . '</span>'
        . '<div class="account-who"><strong>' . h($name) . '</strong><small>' . site_icon($steam ? 'signin' : 'unlock') . h(t($steam ? 'acc_via_steam' : 'acc_via_game')) . '</small></div></div>'
        . '<nav class="account-nav" aria-label="' . h(t('nav_account')) . '">';
    foreach ($tabs as $k => [$label, $icon, $count]) {
        echo '<a class="account-link' . ($k === $tab ? ' on' : '') . '"' . ($k === $tab ? ' aria-current="page"' : '') . ' href="' . h(url(['p'=>'account', 'tab'=>$k])) . '">'
            . site_icon($icon) . '<span class="account-link-text">' . h($label) . '</span>' . ($count ? '<span class="tab-count">' . h(fmt_num($count)) . '</span>' : '') . '</a>';
    }
    // the other pages of a player: the notifications and, for a moderator, the moderation
    if (notifications_ready()) {
        $unread = notify_unread();
        echo '<a class="account-link" href="' . h(url(['p'=>'notifications'])) . '">' . site_icon('notifications') . '<span class="account-link-text">' . h(t('nt_title')) . '</span>'
            . ($unread ? '<span class="tab-count warn">' . $unread . '</span>' : '') . '</a>';
    }
    if (community_can_moderate()) echo '<a class="account-link" href="' . h(url(['s'=>server_id(), 'p'=>'moderate'])) . '">' . site_icon('moderate')
        . '<span class="account-link-text">' . h(t('mod_title')) . '</span></a>';
    echo '</nav><form method="post" class="account-out" action="' . $actionUrl . '">' . $csrf . '<button name="action" value="logout">' . site_icon('signout')
        . h(t('player_sign_out')) . '</button></form></aside><div class="account-body">';
    if ($tab === '') account_profiles($profiles, $tabs, $viewer);
    else account_community($tab);
    echo '</div></div>';
}

// The default part: every game profile of the account as a card with its numbers, then the account on the website.
function account_profiles(array $profiles, array $tabs, ?array $viewer): void
{
    $servers = registered_servers();
    echo '<h1>' . site_icon('account') . h(t('player_linked_profiles')) . ' <span class="dim">' . count($profiles) . '</span></h1>';
    // the numbers of all the profiles in two queries: one pair of server and profile per profile
    $args = [];
    foreach ($profiles as $p) array_push($args, (int) $p['server_id'], (int) $p['profile_id']);
    $match = static fn(string $column): string => implode(' OR ', array_fill(0, count($profiles), "(server_id=? AND $column=?)"));
    $players = [];
    $climb = [];
    if ($profiles) {
        foreach (rows('SELECT server_id, profile_id, points, rank_pos, playtime_sec, last_seen FROM zs_players WHERE ' . $match('profile_id'), $args) as $r)
            $players[(int) $r['server_id'] . ':' . (int) $r['profile_id']] = $r;
        if (climb_ready()) {
            foreach (rows('SELECT server_id, account_id, SUM(best_ticks>0) AS done, SUM(best_ticks>0 AND rank_pos=1) AS wr FROM zs_climb_times WHERE '
                . $match('account_id') . ' GROUP BY server_id, account_id', $args) as $r)
                $climb[(int) $r['server_id'] . ':' . (int) $r['account_id']] = $r;
        }
    }
    echo '<ul class="account-profiles">';
    foreach ($profiles as $p) {
        $sid = (int) $p['server_id'];
        $key = $sid . ':' . (int) $p['profile_id'];
        $mode = $servers[$sid]['mode'] ?? 'mixed';
        $r = $players[$key] ?? [];
        $c = $climb[$key] ?? null;
        $stats = [];
        if ($c !== null || $mode === 'climb') {
            $stats[t('acc_maps_done')] = fmt_num((int) ($c['done'] ?? 0));
            $stats[t('records')] = fmt_num((int) ($c['wr'] ?? 0));
        }
        if ($mode !== 'climb') {
            $stats[t('points')] = fmt_num((int) ($r['points'] ?? 0));
            if ((int) ($r['rank_pos'] ?? 0) > 0 && count($stats) < 3) $stats[t('rank')] = '#' . fmt_num((int) $r['rank_pos']);
        }
        if ((int) ($r['playtime_sec'] ?? 0) > 0 && count($stats) < 3) $stats[t('play_time')] = fmt_hours((int) $r['playtime_sec']);
        $stats = array_slice($stats, 0, 3, true);
        $stats[t('last_seen')] = !empty($r['last_seen']) ? fmt_date($r['last_seen'], false) : '–';
        echo '<li class="account-profile"><div class="account-profile-head"><a class="account-profile-name" href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>(int) $p['profile_id']])) . '">'
            . h((string) $p['name']) . '</a><span class="mode" title="' . h(server_mode_label($mode)) . '">' . h(strtoupper($mode)) . '</span></div>'
            . '<div class="account-profile-meta">' . site_icon('server') . h($servers[$sid]['name'] ?? '#' . $sid) . ' · #' . (int) $p['profile_id'] . '</div><dl class="account-profile-stats">';
        foreach ($stats as $label => $value) echo '<div><dt>' . h($label) . '</dt><dd>' . h($value) . '</dd></div>';
        echo '</dl></li>';
    }
    echo '</ul>';
    if ($viewer === null) return;
    // the account on the website: its lists, who sees them and the notifications, each leading to its part
    $tiles = [];
    foreach (['favorites', 'ratings'] as $k) if (isset($tabs[$k])) $tiles[] = [$tabs[$k][1], $tabs[$k][0], fmt_num((int) $tabs[$k][2]), url(['p'=>'account', 'tab'=>$k]), ''];
    $tiles[] = ['unlock', t('acc_who_sees'), community_visibility_label(community_visibility($viewer['member'], 'rated')), url(['p'=>'account', 'tab'=>'privacy']), ' text'];
    if (notifications_ready()) {
        $unread = notify_unread();
        $tiles[] = ['notifications', t('acc_unread'), fmt_num($unread), url(['p'=>'notifications']), $unread > 0 ? ' warn' : ''];
    }
    echo '<section class="card account-site" aria-labelledby="account-site"><h2 id="account-site">' . site_icon('community') . h(t('acc_on_site')) . '</h2><div class="link-tiles">';
    foreach ($tiles as [$icon, $label, $value, $href, $class]) {
        echo '<a class="link-tile' . $class . '" href="' . h($href) . '">' . site_icon($icon) . '<strong>' . h($value) . '</strong><span>' . h($label) . '</span></a>';
    }
    echo '</div></section>';
}

function account_community(string $tab): void
{
    $viewer = community_viewer();
    if ($viewer === null) return;
    $member = $viewer['member'] ?? ['owner_hex'=>$viewer['owner'], 'fav_visibility'=>null, 'rated_visibility'=>null];
    if ($tab === 'privacy') {
        account_privacy($viewer['member']);
        return;
    }
    $list = $tab === 'favorites' ? 'fav' : 'rated';
    echo '<h1>'.site_icon($list === 'fav' ? 'heart' : 'star').h(t($list === 'fav' ? 'fav_title' : 'rated_title')).'</h1>'
        .'<section class="card account-list"><p class="dim small">'.h(t('list_seen_by',community_visibility_label(community_visibility($viewer['member'],$list)))).' <a href="'
        .h(url(['p'=>'account','tab'=>'privacy'])).'">'.h(t('privacy_change')).'</a></p>';
    community_list_view($list,$member,['p'=>'account','tab'=>$tab],true,true);
    echo '</section>';
}

// Who sees the two lists, and deleting them.
function account_privacy(?array $member): void
{
    $s = community_settings();
    $options = $s['allow_public'] ? ['members','private','public'] : ['members','private'];
    $back = h(community_here());
    echo '<h1>'.site_icon('unlock').h(t('privacy_title')).'</h1><section class="card"><h2>'.site_icon('review').h(t('acc_who_sees')).'</h2><p>'.h(t('privacy_help')).'</p>'
        .'<form method="post" class="form privacy-form" action="'.h(url(['p'=>'community'])).'">'.csrf_field()
        .'<input type="hidden" name="op" value="privacy"><input type="hidden" name="back" value="'.$back.'"><div class="limit-grid">';
    foreach (['fav'=>'privacy_fav','rated'=>'privacy_rated'] as $list => $label) {
        if ($list === 'fav' && !$s['fav_enabled']) continue;
        $current = $member[$list.'_visibility'] ?? null;
        echo '<label>'.h(t($label)).'<select name="'.$list.'_visibility"><option value="">'
            .h(t('vis_default',community_visibility_label(community_visibility(null,$list)))).'</option>';
        foreach ($options as $v) echo '<option value="'.$v.'"'.($current === $v ? ' selected' : '').'>'.h(community_visibility_label($v)).'</option>';
        echo '</select></label>';
    }
    echo '</div><p class="dim small">'.h(t('privacy_levels')).'</p><button class="primary" type="submit">'.site_icon('save').h(t('privacy_save')).'</button></form></section>';
    echo '<section class="card danger-zone"><h2>'.site_icon('delete').h(t('privacy_delete')).'</h2><p class="dim">'.h(t('privacy_keeps',COMMUNITY_EVENT_DAYS)).'</p><div class="mod-actions-row">';
    foreach (['delete_favs'=>['fav_delete_all','fav_delete_confirm'],'delete_ratings'=>['rated_delete_all','rated_delete_confirm']] as $op => [$label,$confirm]) {
        if ($op === 'delete_favs' && !$s['fav_enabled']) continue;
        // the box to tick asks without JavaScript too; the dialog of the page asks once more
        echo '<form method="post" class="danger-form" action="'.h(url(['p'=>'community'])).'" data-confirm="'.h(t($confirm)).'">'.csrf_field()
            .'<input type="hidden" name="op" value="'.$op.'"><input type="hidden" name="back" value="'.$back.'">'
            .'<label class="check small"><input type="checkbox" name="confirm" value="1" required> '.h(t('confirm_delete_tick')).'</label>'
            .'<button type="submit" class="bad">'.site_icon('delete').h(t($label)).'</button></form>';
    }
    echo '</div></section>';
}
