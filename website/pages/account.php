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
    // signed out: the sign-in is one narrow column in the middle (the heading over the card)
    echo '<div class="player-account'.($user === null ? ' auth-page' : '').'"><h1>'.site_icon('players').h($title).'</h1>';
    if ($error !== '') echo '<div role="alert" class="note bad">'.h($error).'</div>';
    if (!$secure) {
        echo '<p class="note">'.h(t('login_https_required')).'</p>';
        if ($steamBase !== null) echo '<a class="btn" href="'.h($steamBase.'/index.php?'.http_build_query(['s'=>$sid,'p'=>'account'] + player_destination())).'">'.
            h(t('login_https_link')).'</a>';
    } elseif ($user !== null && ($tab = account_tabs()) !== '') {
        account_community($tab);
    } elseif ($user !== null) {
        echo '<section class="card"><h2>'.h(t('player_linked_profiles')).'</h2><ul>';
        foreach ($user['profiles'] as $p) {
            $server = registered_servers()[(int)$p['server_id']]['name'];
            echo '<li><a href="'.h(url(['s'=>(int)$p['server_id'],'p'=>'player','id'=>(int)$p['profile_id']])).'">'.
                h($p['name']).'</a> · '.h($server).' · #'.(int)$p['profile_id'].'</li>';
        }
        echo '</ul><form method="post" action="'.$actionUrl.'">'.$csrf.
            '<button name="action" value="logout">'.h(t('player_sign_out')).'</button></form></section>';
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

// The tabs of a signed-in player (the profile, the lists and their privacy; lib/community.php): printed here,
// the current one returned ('' = the profile).
function account_tabs(): string
{
    $tabs = ['' => [t('account_profile'), 'account']];
    if (community_ready()) {
        if (community_set('fav_enabled')) $tabs['favorites'] = [t('fav_title'), 'heart'];
        $tabs['ratings'] = [t('rated_title'), 'star'];
        $tabs['privacy'] = [t('privacy_title'), 'unlock'];
    }
    $tab = get_str('tab', 10);
    if (!isset($tabs[$tab])) $tab = '';
    if (count($tabs) > 1) {
        echo '<div class="tabs account-tabs">';
        foreach ($tabs as $k => [$label, $icon]) {
            echo '<a class="tab'.($k === $tab ? ' on' : '').'"'.($k === $tab ? ' aria-current="page"' : '').' href="'.h(url(['p'=>'account','tab'=>$k])).'">'
                .site_icon($icon).' '.h($label).'</a>';
        }
        if (community_can_moderate()) echo '<a class="tab" href="'.h(url(['s'=>server_id(),'p'=>'moderate'])).'">'.site_icon('moderate').' '.h(t('mod_title')).'</a>';
        echo '</div>';
    }
    return $tab;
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
    echo '<section class="card"><h2>'.site_icon($list === 'fav' ? 'heart' : 'star').h(t($list === 'fav' ? 'fav_title' : 'rated_title')).'</h2>'
        .'<p class="dim small">'.h(t('list_seen_by',community_visibility_label(community_visibility($viewer['member'],$list)))).' <a href="'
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
    echo '<section class="card"><h2>'.site_icon('unlock').h(t('privacy_title')).'</h2><p>'.h(t('privacy_help')).'</p>'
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
