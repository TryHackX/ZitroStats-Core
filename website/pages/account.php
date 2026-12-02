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
                    if ($status === 'locked') http_response_code(429);
                    $error = $status === 'locked' ? t('auth_blocked') :
                        t('player_login_help');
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
    echo '<div class="player-account"><h1>'.site_icon('players').h($title).'</h1>';
    if ($error !== '') echo '<div role="alert" class="note bad">'.h($error).'</div>';
    if (!$secure) {
        echo '<p class="note">'.h(t('login_https_required')).'</p>';
        if ($steamBase !== null) echo '<a class="btn" href="'.h($steamBase.'/index.php?'.http_build_query(['s'=>$sid,'p'=>'account'] + player_destination())).'">'.
            h(t('login_https_link')).'</a>';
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
        echo '<div class="player-auth-options">';
        if ($steamBase !== null && !captcha_for('player')) {
            echo '<section class="card"><h2>Steam</h2><p>'.h(t('steam_link_help')).'</p>'.
                '<form method="post" action="'.$actionUrl.'">'.$csrf.'<button class="primary" name="action" value="steam">'.
                h(t('steam_sign_in')).'</button></form></section>';
        }
        echo '<section class="card"><h2>'.h(t('game_account')).'</h2><p>'.
            h(t('game_password_hint')).'</p>'.
            '<form method="post" class="form" action="'.$actionUrl.'">'.$csrf.'<input type="hidden" name="action" value="password">';
        echo '<label>'.h(t('game_login_name')).
            '<input required name="account" autocomplete="username" maxlength="64"></label><label>'.h(t('password')).
            '<input required type="password" name="password" autocomplete="current-password" maxlength="128"></label>'.
            captcha_widget('player').'<button class="primary" type="submit">'.site_icon('unlock').h(t('log_in')).'</button>'.
            ($steamBase!==null && captcha_for('player') ? '<button formnovalidate name="action" value="steam">'.h(t('steam_sign_in')).'</button>' : '').
            '</form></section></div>';
        if ($challenge=captcha_for('player')) echo '<script defer src="'.h(CAPTCHA_PROVIDERS[$challenge['provider']][3]).'"></script>';
    }
    echo '</div>';
    page_foot();
}
