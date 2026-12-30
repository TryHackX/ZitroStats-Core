<?php
declare(strict_types=1);

// the friends tab and the social choices of Privacy
require_once __DIR__ . '/friends.php';
// "My AntiFake data", off by default
require_once __DIR__ . '/account_antifake.php';

function page_account(): void
{
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    $title = t('nav_account');
    $error = '';
    $steamBase = player_steam_base_url();
    $secure = player_private_transport();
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
                // an account with many wrong passwords asks a captcha (when a provider is set up); the move of an account of
                // the game into the Steam account checks its password as a sign-in does (lib/profile_links.php)
                $tried = match ($action) {
                    'password' => player_login_key(0,post_str('account',128)),
                    'move' => player_login_key((int)post_str('link_sid',10),trim(post_str('link_profile',64))),
                    default => '',
                };
                if ($tried !== '' && login_account_strained($tried)) captcha_force('player');
                if ($action === 'move') $GLOBALS['ZS_LINK_OPEN'] = true;
                if ($action === 'logout') {
                    player_set_session(null);
                    redirect(player_signout_url());
                } elseif ($action === 'uploadhide') {
                    $viewer = community_viewer();
                    if ($viewer !== null && uploads_hide((string) $viewer['owner'], post_str('package', 32)) > 0) flash('ok', t('up_hidden'));
                    redirect(url(['p' => 'account', 'tab' => 'uploads']));
                } elseif ($action === 'newpass') {
                    $GLOBALS['ZS_PASS_OPEN'] = true;
                    $error = player_password_change();
                } elseif ($action === 'afdata') {
                    $error = afpub_own_ask(player_current(), community_viewer());
                    if ($error === '') redirect(url(['p' => 'account', 'tab' => 'afdata']));
                } elseif (in_array($action,['steam','password','move'],true) && !captcha_valid('player')) {
                    http_response_code(403);
                    $error=t('captcha_failed');
                } elseif (in_array($action,['move','unlink'],true)) {
                    $error = account_link_action($action);
                } elseif ($action === 'steam' && $steamBase !== null) {
                    redirect(player_steam_begin($steamBase));
                } elseif ($action === 'password') {
                    $status = player_password_login(0,post_str('account',128),is_string($_POST['password'] ?? null) ? $_POST['password'] : '',$blockedUntil);
                    if ($status === 'ok') redirect(player_return_url(player_destination()));
                    if ($status === 'locked' || $status === 'wait') http_response_code(429);
                    if ($status === 'busy') http_response_code(503);
                    if ($status === 'linked') http_response_code(409);
                    // the way over Steam does not go through the limit of the address
                    $error = match ($status) {
                        'locked' => login_blocked_text($blockedUntil).($steamBase !== null ? ' '.t('auth_steam_works') : ''),
                        'wait' => t('login_wait'), 'busy' => t('auth_unavailable'), 'linked' => t('acc_link_signin'),
                        default => t(player_name_shared(0, trim(post_str('account', 128))) ? 'login_name_shared' : 'player_login_help'),
                    };
                }
                if ($tried !== '') login_captcha_mark('player',$tried);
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
    login_captcha_draw('player');
    page_head($title,'account');
    // signed in: the account's card and menu at the left, the open part beside it (account_page)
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
        if ($steamBase !== null) echo '<a class="btn" href="'.h($steamBase.'/index.php?'.http_build_query(['s'=>server_scope_param(),'p'=>'account'] + player_destination())).'">'.
            h(t('login_https_link')).'</a>';
    } else {
        // One form for both ways in: the Steam button sends the captcha's answer too (when one is asked) and
        // skips the checks of the password fields (formnovalidate); its value of action comes last and wins.
        echo '<section class="card auth-card"><h2>'.site_icon('account').h(t('game_account')).'</h2><p class="auth-hint">'.
            h(t('game_password_hint')).'</p>'.
            '<form method="post" class="form auth-form" action="'.$actionUrl.'">'.$csrf.'<input type="hidden" name="action" value="password">';
        // after a refusal the name stays, only the password is asked for again
        $typed = post_str('action',16) === 'password' ? post_str('account',64) : '';
        echo '<label>'.h(t('game_login_name')).
            '<input required name="account" autocomplete="username" maxlength="64" value="'.h($typed).'"></label><label>'.h(t('password')).
            '<input required type="password" name="password" autocomplete="current-password" maxlength="128"'.($typed !== '' ? ' autofocus' : '').'></label>'.
            captcha_widget('player').'<button class="primary" type="submit">'.site_icon('unlock').h(t('log_in')).'</button>';
        if ($steamBase !== null) {
            echo '<p class="auth-or"><span>'.h(t('auth_or')).'</span></p>'.
                '<button formnovalidate name="action" value="steam">'.site_icon('signin').h(t('steam_sign_in')).'</button>'.
                '<p class="auth-note">'.h(t('steam_link_help')).'</p>';
        }
        echo '</form></section>';
        if (has_table('zs_web_account_reports')) echo '<p class="auth-lost"><a href="'.h(url(['p'=>'stolen'])).'">'.h(t('lost_link')).'</a></p>';
        if ($challenge=captcha_for('player')) echo '<script defer src="'.h(CAPTCHA_PROVIDERS[$challenge['provider']][3]).'"></script>';
    }
    echo '</div>';
    page_foot();
}

// Asks by e-mail to move an account of the game into the signed-in Steam account (a merge of the game), or unlinks an account
// linked to it (lib/profile_links.php). A move asked for goes back to the page with a note; a refusal comes back as the error
// of the page, its card open.
function account_link_action(string $action): string
{
    $me = player_current();
    if ($me === null) {
        http_response_code(403);
        return t('form_expired');
    }
    if ($action === 'unlink') {
        $sid = (int) post_str('sid', 10);
        $pid = (int) post_str('pid', 10);
        $name = '#' . $pid;
        foreach ($me['profiles'] as $p) if ((int) $p['server_id'] === $sid && (int) $p['profile_id'] === $pid) $name = (string) $p['name'];
        if (profile_link_remove($me, $sid, $pid)) flash('ok', t('acc_unlinked', $name));
        redirect(url(['p' => 'account']));
    }
    $info = null;
    $sid = (int) post_str('link_sid', 10);
    $status = profile_move($me, $sid, post_str('link_profile', 64), is_string($_POST['link_pass'] ?? null) ? $_POST['link_pass'] : '', $info, $blockedUntil);
    if ($status === 'ok') {
        unset($GLOBALS['ZS_LINK_OPEN']);
        // back to the top of the page: the note is there
        flash('ok', t('acc_move_mailed', $info['to'], $info['from_name'], $info['from'], $info['into_name'], $info['into'], MOVE_MAIL_MINUTES));
        redirect(url(['p' => 'account']));
    }
    http_response_code(match ($status) { 'locked', 'wait', 'mail_wait' => 429, 'busy' => 503, 'mine', 'op_busy', 'reported', 'no_mail', 'mail_off' => 409, 'steam_only' => 403, default => 422 });
    return match ($status) {
        'locked' => login_blocked_text($blockedUntil), 'wait' => t('login_wait'), 'busy' => t('auth_unavailable'), 'mine' => t('acc_move_mine'),
        'steam_only' => t('acc_move_steam_only'), 'none_here' => t('acc_move_none_here', registered_servers()[$sid]['name'] ?? '#' . $sid),
        'is_steam' => t('acc_move_is_steam'), 'op_busy' => t('acc_move_busy'), 'reported' => t('acc_move_reported'),
        'no_mail' => t('acc_move_no_mail'), 'mail_off' => t('acc_move_mail_off'), 'mail_wait' => t('acc_move_mail_wait'),
        default => t(player_name_shared($sid, trim(post_str('link_profile', 64))) ? 'login_name_shared' : 'acc_link_bad'),
    };
}

// The pages of the account with an address of their own; the others are its tabs (p=account&tab=).
const ACCOUNT_PAGES = ['messages', 'notifications', 'requests', 'moderate'];

function account_url(string $key): string
{
    if ($key === 'moderate') return url(['s'=>server_id(), 'p'=>'moderate']);
    return url(in_array($key, ACCOUNT_PAGES, true) ? ['p'=>$key] : ['p'=>'account', 'tab'=>$key]);
}

// The pages of a signed-in player's account, each once and in the order of the full menu: [key => [its name, its icon, how
// many it holds (null: nothing to count), its part of the short menu, its place there, how many wait for the member, those
// in words, and of the friends what each of their lists holds]].
function account_tab_list(?array $viewer): array
{
    $tabs = ['' => [t('account_profile'), 'account', null, 'profile', 1, 0, '']];
    if ($viewer === null) return $tabs;
    $owner = (string) $viewer['owner'];
    if (community_set('fav_enabled')) $tabs['favorites'] = [t('fav_title'), 'heart', (int) val('SELECT COUNT(*) FROM zs_web_favorites WHERE owner=UNHEX(?)', [$owner]), 'maps', 1, 0, ''];
    $tabs['ratings'] = [t('rated_title'), 'star', (int) val("SELECT COUNT(*) FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND state<>'hidden'", [$owner]), 'maps', 3, 0, ''];
    if (lists_on()) $tabs['lists'] = [t('ml_mine'), 'lists', (int) val('SELECT COUNT(*) FROM zs_web_lists WHERE owner=UNHEX(?)', [$owner]), 'maps', 2, 0, ''];
    if (uploads_ready()) $tabs['uploads'] = [t('up_title'), 'upload', uploads_count($owner), 'maps', 4, 0, ''];
    if (follows_on()) $tabs['follows'] = [t('fw_tab'), 'following', (int) val('SELECT COUNT(*) FROM zs_web_follows WHERE owner=UNHEX(?)', [$owner]), 'people', 2, 0, ''];
    // without friends the page stays while the member blocks somebody
    if (talk_ready()) {
        $fc = people_counts(people_me_id());
        if (people_friends_on()) $tabs['friends'] = [t('fr_tab'), 'friends', $fc['friends'], 'people', 1, $fc['incoming'], t('fr_waiting', $fc['incoming']), $fc];
        elseif ($fc['blocked'] > 0) $tabs['friends'] = [t('fr_list_blocked'), 'block', $fc['blocked'], 'people', 1, 0, ''];
    }
    if (sounds_on()) $tabs['sounds'] = [t('snd_title'), 'volume', null, 'settings', 3, 0, ''];
    $tabs['privacy'] = [t('privacy_title'), 'unlock', null, 'settings', 1, 0, ''];
    if (account_notify_on()) $tabs['notify'] = [t('ntp_tab'), 'settings', null, 'settings', 2, 0, ''];
    if (afpub_own_on()) $tabs['afdata'] = [t('af_own_title'), 'af_overview', null, 'settings', 4, 0, ''];
    // the blocks and mutes of the account and the warnings of the moderation, only while there is any
    [$active, $warns] = reports_standing($viewer['member'] ?? null);
    if ($active || $warns) $tabs['standing'] = [t('acst_title'), 'standing', null, 'profile', 2, count($active), t('acst_active_n', count($active))];
    if (messages_on()) {
        $unread = messages_unread_count();
        $tabs['messages'] = [t('pm_title'), 'messages', null, 'messages', 1, $unread, t('pm_unread', $unread)];
    }
    if (notifications_ready()) $tabs['notifications'] = [t('nt_title'), 'notifications', null, 'notifications', 1, notify_unread(), t('nt_unread', notify_unread())];
    // while the players may ask for maps, and afterwards while the member has a request
    if (requests_offered() || requests_mine_any($owner)) $tabs['requests'] = [t('req_mine'), 'send', null, 'maps', 5, 0, ''];
    if (community_can_moderate()) $tabs['moderate'] = [t('mod_title'), 'moderate', null, 'moderate', 1, 0, ''];
    return $tabs;
}

// The entries of the menu: every page in the full one, the parts of the account in the short one: [[its name, its icon, its
// pages]]. A part of one page has that page's name.
function account_menu(array $tabs): array
{
    if (!menu_short()) return array_map(static fn($k): array => [$tabs[$k][0], $tabs[$k][1], [(string) $k]], array_keys($tabs));
    $parts = array_fill_keys(['profile', 'messages', 'notifications', 'maps', 'people', 'settings', 'moderate'], []);
    uasort($tabs, static fn(array $a, array $b): int => $a[4] <=> $b[4]);
    foreach ($tabs as $k => $tab) $parts[$tab[3]][] = (string) $k;
    $names = ['maps' => ['acc_part_maps', 'maps'], 'people' => ['acc_part_people', 'friends'], 'settings' => ['acc_part_settings', 'settings']];
    $out = [];
    foreach (array_filter($parts) as $part => $keys) {
        $out[] = isset($names[$part]) && count($keys) > 1 ? [t($names[$part][0]), $names[$part][1], $keys] : [$tabs[$keys[0]][0], $tabs[$keys[0]][1], $keys];
    }
    return $out;
}

// The choice of the notifications and of the e-mails is there (tab=notify)
function account_notify_on(): bool
{
    return (notifications_ready() && notify_prefs_ready()) || (mail_ready() && mail_prefs_ready());
}

// A signed-in player's page: the card of the account (its name, how it signed in, its menu and the sign-out) at the
// left, the open part beside it with its own heading. On a narrow screen the card comes first, its menu in tiles.
function account_page(array $user, string $actionUrl, string $csrf): void
{
    $viewer = community_viewer();
    $tabs = account_tab_list($viewer);
    $tab = get_str('tab', 10);
    if (!isset($tabs[$tab]) || in_array($tab, ACCOUNT_PAGES, true)) $tab = '';
    $profiles = $user['profiles'];
    $numbers = account_numbers($profiles);
    account_shell_open($user, $tab, $actionUrl, $csrf, $tabs, $numbers);
    if ($tab === '') account_profiles($profiles, $numbers, $tabs, $viewer, $actionUrl, $csrf);
    else account_community($tab);
    account_shell_close();
}

// The frame of the account's pages: the card at the left (its name, how it signed in, its menu and the sign-out) and the
// open page beside it, in the short menu under the pages of its part. $active: a key of account_tab_list
function account_shell_open(array $user, string $active, string $actionUrl, string $csrf, ?array $tabs = null, ?array $numbers = null): void
{
    $viewer = community_viewer();
    // the profiles of the game of the member, for the game's notices of new messages (lib/member_profiles.php)
    if ($viewer !== null) member_profiles_note($viewer);
    $tabs ??= account_tab_list($viewer);
    $profiles = $user['profiles'];
    $numbers ??= account_numbers($profiles);
    $name = (string) ($viewer['member']['display'] ?? '') !== '' ? (string) $viewer['member']['display'] : (string) ($profiles[0]['name'] ?? '?');
    $steam = (($_SESSION['player']['type'] ?? '') === 'steam');
    $menu = account_menu($tabs);
    $open = current(array_filter($menu, static fn(array $e): bool => in_array($active, $e[2], true))) ?: $menu[0];
    // everywhere but on the profile the menu folds on a narrow screen into one button that names the open part (app.js)
    $fold = $active !== '';
    echo '<div class="account-shell"><aside class="account-side' . ($fold ? ' account-fold' : '') . '">'
        . '<div class="account-id"><span class="account-avatar" aria-hidden="true">' . h(mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8')) . '</span>'
        . '<div class="account-who"><strong>' . h($name) . '</strong><small>' . site_icon($steam ? 'signin' : 'unlock') . h(t($steam ? 'acc_via_steam' : 'acc_via_game')) . '</small>'
        . account_lines($profiles, $numbers) . '</div></div>'
        . ($fold ? '<button type="button" class="account-menu-toggle" aria-expanded="false" aria-controls="account-nav">' . site_icon($open[1])
            . '<span><span class="sr-only">' . h(t('soc_account_menu')) . ': </span>' . h($open[0]) . '</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>' : '')
        . '<nav class="account-nav" id="account-nav" aria-label="' . h(t('nav_account')) . '">';
    foreach ($menu as [$label, $icon, $keys]) {
        $on = in_array($active, $keys, true);
        // what waits for the member goes before how many there are
        $waiting = array_filter($keys, static fn(string $k): bool => $tabs[$k][5] > 0);
        $n = array_sum(array_map(static fn(string $k): int => $tabs[$k][5], $waiting));
        $held = count($keys) === 1 ? (int) $tabs[$keys[0]][2] : 0;
        echo '<a class="account-link' . ($on ? ' on' : '') . '"' . ($on ? ' aria-current="' . (count($keys) === 1 ? 'page' : 'true') . '"' : '') . ' href="' . h(account_url($keys[0])) . '">'
            . site_icon($icon) . '<span class="account-link-text">' . h($label) . '</span>'
            . ($n > 0 ? '<span class="tab-count warn" title="' . h(implode(' · ', array_map(static fn(string $k): string => $tabs[$k][6], $waiting))) . '">' . h(fmt_num($n)) . '</span>'
                : ($held ? '<span class="tab-count">' . h(fmt_num($held)) . '</span>' : '')) . '</a>';
    }
    echo '</nav><form method="post" class="account-out" action="' . $actionUrl . '">' . $csrf . '<button name="action" value="logout">' . site_icon('signout')
        . h(t('player_sign_out')) . '</button></form></aside><div class="account-body">';
    if (!menu_short() || count($open[2]) < 2) return;
    echo '<nav class="tabs account-tabs" aria-label="' . h($open[0]) . '">';
    foreach ($open[2] as $k) {
        if ($k === 'friends' && people_friends_on()) {
            // the lists of the friends page are tabs of the same row
            echo friends_view_tabs($active === 'friends' ? friends_view($tabs[$k][7]) : '', $tabs[$k][7]);
            continue;
        }
        [$label, $icon, $held, , , $n, $words] = $tabs[$k];
        echo '<a class="tab' . ($k === $active ? ' on' : '') . '"' . ($k === $active ? ' aria-current="page"' : '') . ' href="' . h(account_url($k)) . '">' . site_icon($icon) . h($label)
            . ($n > 0 ? ' <span class="tab-count warn" title="' . h($words) . '">' . h(fmt_num($n)) . '</span>' : ($held ? ' <span class="tab-count">' . h(fmt_num($held)) . '</span>' : '')) . '</a>';
    }
    echo '</nav>';
}

function account_shell_close(): void
{
    echo '</div></div>';
}

// The default part: every game profile of the account as a card with the numbers of its server's game; on a
// chosen server its profiles first (or a note how one comes) and the others apart. Then the account on the website.
function account_profiles(array $profiles, array $numbers, array $tabs, ?array $viewer, string $actionUrl = '', string $csrf = ''): void
{
    $servers = registered_servers();
    $here = all_servers_view() || !isset($servers[server_id()]) ? 0 : server_id();
    echo '<h1>' . site_icon('account') . h(t('player_linked_profiles')) . ' <span class="dim">' . count($profiles) . '</span></h1>';
    $open = !empty($GLOBALS['ZS_LINK_OPEN']);
    if ($here === 0) {
        account_profile_cards($profiles, $numbers, 0, $actionUrl, $csrf);
    } else {
        // the chosen server's profile first and marked, the others beside it; without one, how one comes (a
        // computer's account, played without Steam, is not the Steam account: its statistics are elsewhere)
        $mine = array_values(array_filter($profiles, static fn(array $p): bool => (int) $p['server_id'] === $here));
        $other = array_values(array_filter($profiles, static fn(array $p): bool => (int) $p['server_id'] !== $here));
        if (!$mine) echo '<p class="note account-none-here">' . site_icon('question') . '<span>' . h(t('acc_none_here', $servers[$here]['name']))
            . (($_SESSION['player']['type'] ?? '') === 'steam' ? ' ' . h(t('acc_none_here_steam')) : '')
            . (profile_links_ready() ? ' <a href="#link-profile">' . h(t('acc_none_here_link')) . '</a>' : '') . '</span></p>';
        account_profile_cards(array_merge($mine, $other), $numbers, $here, $actionUrl, $csrf);
        if (!$mine) $open = true;
    }
    // an account played without Steam moves into the Steam account with its password from the game and the button of an e-mail
    // (lib/profile_links.php); whoever signed in with that password can change it (lib/player_password.php)
    if ($actionUrl !== '' && ($me = player_current()) !== null) {
        profile_merge_followups();
        echo player_password_card($actionUrl, $csrf, !empty($GLOBALS['ZS_PASS_OPEN']));
        echo profile_move_form($me, $open, $actionUrl, $csrf);
    }
    if ($viewer === null) return;
    // the account on the website: its lists, who sees them and the notifications, each leading to its part
    $tiles = [];
    foreach (['favorites', 'ratings', 'lists'] as $k) if (isset($tabs[$k])) $tiles[] = [$tabs[$k][1], $tabs[$k][0], fmt_num((int) $tabs[$k][2]), url(['p'=>'account', 'tab'=>$k]), ''];
    $tiles[] = ['unlock', t('acc_who_sees'), community_visibility_label(community_visibility($viewer['member'], 'rated')), url(['p'=>'account', 'tab'=>'privacy']), ' text'];
    if (notifications_ready()) {
        $unread = notify_unread();
        $tiles[] = ['notifications', t('acc_unread'), fmt_num($unread), url(['p'=>'notifications']), $unread > 0 ? ' warn' : ''];
    }
    echo '<section class="card account-site" aria-labelledby="account-site"><h2 id="account-site">' . site_icon('community') . h(t('acc_on_site')) . '</h2><div class="link-tiles three">';
    foreach ($tiles as [$icon, $label, $value, $href, $class]) {
        echo '<a class="link-tile' . $class . '" href="' . h($href) . '">' . site_icon($icon) . '<strong>' . h($value) . '</strong><span>' . h($label) . '</span></a>';
    }
    echo '</div></section>';
}

// The numbers of every game profile of the account (the points and the place of Climb's PURE board on a climb
// server, the points and the rank elsewhere): [server:profile => [mode, stats, line]], the line being the short
// form under the account's name. In two queries: one pair of server and profile per profile.
function account_numbers(array $profiles): array
{
    $servers = registered_servers();
    $args = [];
    foreach ($profiles as $p) array_push($args, (int) $p['server_id'], (int) $p['profile_id']);
    $match = static fn(string $column): string => implode(' OR ', array_fill(0, count($profiles), "(server_id=? AND $column=?)"));
    $players = [];
    $climb = [];
    if ($profiles) {
        // the fights (K/D, accuracy) and, from the profile's JSON, the ratings by families of modes and the time climbed
        $json = has_column('zs_players', 'data') ? ", JSON_EXTRACT(IF(JSON_VALID(data), data, '{}'), '$.ratings') AS ratings,"
            . " JSON_EXTRACT(IF(JSON_VALID(data), data, '{}'), '$.climb_sec') AS climb_sec" : '';
        foreach (rows('SELECT server_id, profile_id, points, rank_pos, kills, deaths, shots, hits, playtime_sec, last_seen' . $json
            . ' FROM zs_players WHERE ' . $match('profile_id'), $args) as $r)
            $players[(int) $r['server_id'] . ':' . (int) $r['profile_id']] = $r;
        if (climb_ready()) {
            // RankedMaps = marked on a server: its maps without points count for no maps, records or place
            $marked = array_keys(climb_marked_servers(array_column($profiles, 'server_id')));
            $markedCond = climb_counted_cond('zs_climb_times', true);
            $on = $marked && $markedCond !== '' ? '(server_id NOT IN (' . implode(',', $marked) . ') OR ' . $markedCond . ')' : '1';
            // the maps finished, each once (a map finished in PURE and SAVE is one map, as on the profile); the
            // finish-line crossings and the attempts of every map and mode, for a card as full as the card of the fights
            foreach (rows("SELECT server_id, account_id, COUNT(DISTINCT CASE WHEN best_ticks>0 AND $on THEN map_name END) AS done,
                SUM(best_ticks>0 AND rank_pos=1 AND $on) AS wr, SUM(finishes) AS fin, SUM(runs) AS tries,
                SUM(CASE WHEN climb_mode='pure' AND best_ticks>0 THEN points ELSE 0 END) AS pts,
                SUM(climb_mode='pure' AND best_ticks>0 AND rank_pos=1 AND $on) AS pure_wr FROM zs_climb_times WHERE "
                . $match('account_id') . ' GROUP BY server_id, account_id', $args) as $r)
                $climb[(int) $r['server_id'] . ':' . (int) $r['account_id']] = $r;
            // the place on the PURE board of the climbers' page (its order: the points, the records, the number); the
            // profile's own sum is compared in SQL (a sum sent back from PHP loses digits and would count itself).
            // one query a server for all the profiles of the account there (the board summed
            // once, not once a profile)
            $bySid = [];
            foreach ($climb as $key => $r) if ((float) $r['pts'] > 0) $bySid[(int) $r['server_id']][(int) $r['account_id']] = $key;
            foreach ($bySid as $sid => $accounts) {
                $sum = "SELECT account_id, ROUND(SUM(points), 6) AS pts, SUM(rank_pos=1) AS recs FROM zs_climb_times
                    WHERE server_id=? AND climb_mode='pure' AND best_ticks>0"
                    . (in_array($sid, $marked, true) ? climb_counted_sql('zs_climb_times', true) : '');
                $ids = array_keys($accounts);
                foreach (rows("SELECT m.account_id, 1 + COUNT(t.account_id) AS place FROM ($sum AND account_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                    GROUP BY account_id) m LEFT JOIN ($sum GROUP BY account_id) t
                    ON t.pts>m.pts OR (t.pts=m.pts AND (t.recs>m.recs OR (t.recs=m.recs AND t.account_id<m.account_id))) GROUP BY m.account_id",
                    array_merge([$sid], $ids, [$sid])) as $p) {
                    if (isset($accounts[(int) $p['account_id']])) $climb[$accounts[(int) $p['account_id']]]['place'] = (int) $p['place'];
                }
            }
        }
    }
    $out = [];
    foreach ($profiles as $p) {
        $sid = (int) $p['server_id'];
        $key = $sid . ':' . (int) $p['profile_id'];
        $mode = $servers[$sid]['mode'] ?? 'mixed';
        $r = $players[$key] ?? [];
        $c = $climb[$key] ?? null;
        $stats = [];
        $played = (int) ($r['playtime_sec'] ?? 0);
        if ($mode === 'climb' || ($mode === 'mixed' && $c !== null)) {
            // the numbers of Climb: its points are not the points of the ranking of matches (those start at 1000)
            $stats[t('acc_climb_points')] = fmt_num((float) ($c['pts'] ?? 0), 1);
            $stats[t('acc_climb_place')] = isset($c['place']) ? '#' . fmt_num((int) $c['place']) : '–';
            $stats[t('acc_maps_done')] = fmt_num((int) ($c['done'] ?? 0));
            $stats[t('acc_records')] = fmt_num((int) ($c['wr'] ?? 0));
            if ($mode === 'mixed') {
                // a mixed server counts the fights too: its rating and K/D
                $fights = account_fight_numbers($r);
                $stats['Glicko'] = $fights['Glicko'];
                $stats[t('st_kd')] = $fights[t('st_kd')];
                $stats[t('play_time')] = $played > 0 ? fmt_hours($played) : '–';
            } else {
                // the finish-line crossings and the attempts (the card has four rows, as the card of the fights)
                $stats[t('acc_finishes')] = fmt_num((int) ($c['fin'] ?? 0));
                $stats[t('acc_attempts')] = fmt_num((int) ($c['tries'] ?? 0));
                $climbed = (int) json_decode((string) ($r['climb_sec'] ?? '0'));
                $stats[t('time_climbed')] = $climbed > 0 ? fmt_hours($climbed) : ($played > 0 ? fmt_hours($played) : '–');
            }
            $line = t('acc_pts', fmt_num((float) ($c['pts'] ?? 0), 1)) . (isset($c['place']) ? ' · #' . fmt_num((int) $c['place']) : '');
        } else {
            $stats[t('points')] = fmt_num((int) ($r['points'] ?? 0));
            $stats[t('rank')] = (int) ($r['rank_pos'] ?? 0) > 0 ? '#' . fmt_num((int) $r['rank_pos']) : '–';
            // the rating, K/D and accuracy of the fights (the profile has them all, by families of modes)
            $stats += account_fight_numbers($r);
            $stats[t('play_time')] = $played > 0 ? fmt_hours($played) : '–';
            $line = t('acc_pts', fmt_num((int) ($r['points'] ?? 0))) . ((int) ($r['rank_pos'] ?? 0) > 0 ? ' · #' . fmt_num((int) $r['rank_pos']) : '');
        }
        $stats[t('last_seen')] = !empty($r['last_seen']) ? fmt_date($r['last_seen'], false) : '–';
        $out[$key] = ['mode' => $mode, 'stats' => $stats, 'line' => $line];
    }
    return $out;
}

// the numbers of the fights of a profile for its card: Glicko and MMR of the family of modes it played most
// (the family in the title), K/D and accuracy. Each [value, title].
function account_fight_numbers(array $r): array
{
    $out = [];
    $best = null;
    $fam = json_decode((string) ($r['ratings'] ?? ''), true);
    foreach (is_array($fam) ? $fam : [] as $f => $x) {
        if (!is_array($x)) continue;
        $games = (int) ($x['glicko_games'] ?? 0) + (int) ($x['mmr_games'] ?? 0);
        if ($games > 0 && ($best === null || $games > $best[0])) $best = [$games, (string) $f, $x];
    }
    if ($best !== null) {
        [, $f, $x] = $best;
        $family = t('rf_' . $f);
        $out['Glicko'] = [(int) ($x['glicko_games'] ?? 0) > 0 ? fmt_num((float) ($x['glicko'] ?? 0)) . ' ±' . fmt_num((float) ($x['glicko_rd'] ?? 0)) : '–',
            $family . ': ' . count_label((int) ($x['glicko_games'] ?? 0), 'game', 'games', 'gra', 'gry', 'gier')];
        $out['MMR'] = [(int) ($x['mmr_games'] ?? 0) > 0 ? fmt_num((float) ($x['mmr'] ?? 0)) : '–', $family . ': ' . count_label((int) ($x['mmr_games'] ?? 0), 'game', 'games', 'gra', 'gry', 'gier')];
    } else {
        $out['Glicko'] = ['–', t('acc_no_rated')];
        $out['MMR'] = ['–', t('acc_no_rated')];
    }
    $kills = (int) ($r['kills'] ?? 0);
    $deaths = (int) ($r['deaths'] ?? 0);
    $out[t('st_kd')] = [$kills + $deaths > 0 ? fmt_num($kills / max(1, $deaths), 2) : '–', fmt_num($kills) . ' / ' . fmt_num($deaths)];
    $shots = (int) ($r['shots'] ?? 0);
    $out[t('st_acc')] = [$shots > 0 ? fmt_num(100 * (int) ($r['hits'] ?? 0) / $shots, 1) . '%' : '–', $shots > 0 ? fmt_num((int) $r['hits']) . ' / ' . fmt_num($shots) : ''];
    return $out;
}

// the cards of game profiles, each with its numbers (account_numbers()); those of $here (the chosen server) marked
function account_profile_cards(array $profiles, array $numbers, int $here = 0, string $actionUrl = '', string $csrf = ''): void
{
    if (!$profiles) return;
    $servers = registered_servers();
    echo '<ul class="account-profiles">';
    foreach ($profiles as $p) {
        $sid = (int) $p['server_id'];
        $mode = $numbers[$sid . ':' . (int) $p['profile_id']]['mode'] ?? ($servers[$sid]['mode'] ?? 'mixed');
        $stats = $numbers[$sid . ':' . (int) $p['profile_id']]['stats'] ?? [];
        echo '<li class="account-profile' . ($sid === $here ? ' here' : '') . '"><div class="account-profile-head"><a class="account-profile-name" href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>(int) $p['profile_id']])) . '">'
            . h((string) $p['name']) . '</a>' . (!empty($p['linked']) ? '<span class="account-linked" title="' . h(t('acc_linked_hint')) . '">' . site_icon('link')
            . h(t('acc_linked')) . '</span>' : '') . '<span class="mode" title="' . h(server_mode_label($mode)) . '">' . h(strtoupper($mode)) . '</span></div>'
            . '<div class="account-profile-meta">' . site_icon('server') . h($servers[$sid]['name'] ?? '#' . $sid) . ' · #' . (int) $p['profile_id']
            . ($sid === $here ? '<span class="account-here">' . h(t('acc_this_server')) . '</span>' : '') . '</div><dl class="account-profile-stats">';
        foreach ($stats as $label => $value) {
            // a value with its title (what a number is made of, the family of modes of a rating)
            [$text, $title] = is_array($value) ? $value : [$value, ''];
            echo '<div' . ($title !== '' ? ' title="' . h($title) . '"' : '') . '><dt>' . h($label) . '</dt><dd>' . h($text) . '</dd></div>';
        }
        echo '</dl><p class="account-profile-open"><a class="btn small" href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>(int) $p['profile_id']])) . '">' . site_icon('account')
            . h(t('acc_open_profile')) . '</a></p>';
        // a linked profile leaves the account with a button (its password links it again)
        if (!empty($p['linked']) && $actionUrl !== '') {
            echo '<form method="post" class="account-unlink" action="' . $actionUrl . '" data-title="' . h(t('acc_unlink')) . '" data-confirm="'
                . h((int) ($p['link_size'] ?? 1) > 1 ? t('acc_unlink_q_many', (string) $p['name'], (int) $p['link_size'] - 1)
                    : t('acc_unlink_q', (string) $p['name'])) . '" data-safe>' . $csrf . '<input type="hidden" name="action" value="unlink">'
                . '<input type="hidden" name="sid" value="' . $sid . '"><input type="hidden" name="pid" value="' . (int) $p['profile_id'] . '">'
                . '<button type="submit">' . site_icon('unlink') . h(t('acc_unlink')) . '</button></form>';
        }
        echo '</li>';
    }
    echo '</ul>';
}

// the main number of the account's game profiles under its name: on a chosen server its own line, on all
// servers one line after another (app.js; all of them at once without scripts or with reduced motion); a reader
// of the screen gets them all at once
function account_lines(array $profiles, array $numbers): string
{
    $servers = registered_servers();
    $here = all_servers_view() || !isset($servers[server_id()]) ? 0 : server_id();
    $lines = [];
    foreach ($profiles as $p) {
        $sid = (int) $p['server_id'];
        $line = $numbers[$sid . ':' . (int) $p['profile_id']]['line'] ?? '';
        if (($here > 0 && $sid !== $here) || $line === '') continue;
        $lines[] = [(string) ($servers[$sid]['name'] ?? '#' . $sid), $line];
    }
    if (!$lines) return '';
    $html = '<p class="account-lines' . (count($lines) > 1 ? ' turns' : '') . '" data-account-lines><span class="sr-only">'
        . h(implode('; ', array_map(static fn(array $l): string => $l[0] . ': ' . $l[1], $lines))) . '</span>';
    foreach ($lines as [$server, $line]) $html .= '<span class="account-line" aria-hidden="true"><b>' . h($server) . '</b> ' . h($line) . '</span>';
    return $html . '</p>';
}

function account_community(string $tab): void
{
    $viewer = community_viewer();
    if ($viewer === null) return;
    $member = $viewer['member'] ?? ['owner_hex'=>$viewer['owner'], 'fav_visibility'=>null, 'rated_visibility'=>null];
    if ($tab === 'privacy') {
        account_privacy($viewer['member'], $viewer['owner']);
        return;
    }
    if ($tab === 'notify') {
        // which notifications come (lib/notify_prefs.php), and which of them by e-mail
        require_once __DIR__ . '/mail.php';
        echo '<h1>' . site_icon('settings') . h(t('ntp_tab')) . '</h1>' . notify_prefs_card($viewer) . mail_privacy_card($viewer);
        return;
    }
    if ($tab === 'uploads') {
        account_uploads($viewer['owner']);
        return;
    }
    if ($tab === 'lists') {
        account_lists($viewer);
        return;
    }
    if ($tab === 'follows') {
        follows_account_tab($viewer);
        return;
    }
    if ($tab === 'friends') {
        friends_account_tab();
        return;
    }
    if ($tab === 'standing') {
        reports_standing_tab($viewer['member'] ?? null);
        return;
    }
    if ($tab === 'sounds') {
        require_once __DIR__ . '/sounds.php';
        account_sounds_tab($viewer);
        return;
    }
    if ($tab === 'afdata') {
        afpub_own_tab($viewer);
        return;
    }
    $list = $tab === 'favorites' ? 'fav' : 'rated';
    echo '<h1>'.site_icon($list === 'fav' ? 'heart' : 'star').h(t($list === 'fav' ? 'fav_title' : 'rated_title')).'</h1>'
        .'<section class="card account-list"><p class="dim small">'.h(t('list_seen_by',community_visibility_label(community_visibility($viewer['member'],$list)))).' <a href="'
        .h(url(['p'=>'account','tab'=>'privacy'])).'">'.h(t('privacy_change')).'</a></p>';
    community_list_view($list,$member,['p'=>'account','tab'=>$tab],true,true);
    echo '</section>';
}

// the maps of the packages the member sent, with what became of each
function account_uploads(string $owner): void
{
    [$packages, $counts, $more] = uploads_of($owner);
    $action = uploads_hidden_ready() ? url(['p' => 'account', 'tab' => 'uploads']) : '';
    $refused = $action === '' ? 0 : count(array_filter($packages, static fn(array $p): bool => upload_refused_maps($p[3]) > 0));
    $maps = $counts['rejected'] + $counts['failed'] + $counts['removed'];
    // the form is on the page of the map rotation: the one of this server, else of the first that takes packages
    require_once __DIR__ . '/map-packages.php';
    $at = array_key_first((!all_servers_view() ? rotation_upload_targets([server_id()]) : []) ?: rotation_upload_targets(array_keys(registered_servers())));
    echo page_title('<h1>' . site_icon('upload') . h(t('up_title')) . '</h1>', $at === null ? '' : '<a class="btn small" href="' . h(url(['s'=>$at, 'p'=>'maplist', 'upload'=>1]) . '#map-upload') . '">'
        . site_icon('plus') . h(rot_label('Submit a map package','Wyślij paczkę map')) . '</a>') . uploads_summary($counts);
    if ($more) echo '<p class="dim small">' . h(t('up_newest', fmt_num(count($packages)), fmt_num(uploads_count($owner)))) . '</p>';
    if ($refused > 1) echo '<p>' . upload_hide_form($action, 'all', t('up_hide_all', $maps), $maps) . '</p>';
    echo '<section class="card flush account-list">';
    if (!$packages) {
        echo '<p class="dim pad">' . h(t('up_none')) . '</p>';
    } else {
        echo uploads_table($packages, count(registered_servers()) > 1, $action);
    }
    echo '<p class="dim small pad">' . h(t('up_help')) . '</p></section>';
}

// the member's lists of maps on every server (a filter of the server), a new list, and the lists of the
// others the member pinned (one no longer public stays as an unavailable list, to unpin)
function account_lists(array $viewer): void
{
    $servers = registered_servers();
    $fs = isset($servers[get_int('fs')]) ? get_int('fs') : 0;
    $page = max(1, get_int('page', 1));
    $o = ['servers'=>$fs ? [$fs] : array_keys($servers), 'mine'=>$viewer['owner'], 'sort'=>'changed', 'page'=>$page, 'per'=>LISTS_PER_PAGE];
    [$list, $total] = lists_find($o);
    $pages = max(1, (int) ceil($total / LISTS_PER_PAGE));
    // a page past the end (a list was deleted in another tab): the last page, as the directory does (pages/lists.php)
    if ($page > $pages && $total > 0) {
        $o['page'] = $page = $pages;
        [$list] = lists_find($o);
    }
    $here = h(community_here());
    // the form of the directory (pages/lists.php): the server of the filter, else a choice that begins with the server in view
    require_once __DIR__ . '/lists.php';
    $at = $fs ? [$fs] : array_values(array_unique([all_servers_view() ? (int) array_key_first($servers) : server_id(), ...array_keys($servers)]));
    echo '<h1>' . site_icon('lists') . h(t('ml_mine')) . '</h1><section class="card account-list"><p class="dim small">' . lists_game_hint('ml_account_help', $fs ? [$fs] : array_keys($servers))
        . ' <a href="' . h(url(['p'=>'lists'])) . '">' . h(t('ml_directory')) . '</a></p>' . list_new_form($viewer, $at);
    if (count($servers) > 1) {
        echo '<div class="filters" role="group" aria-label="' . h(t('list_server')) . '"><a class="chip' . (!$fs ? ' on' : '') . '"' . (!$fs ? ' aria-current="true"' : '')
            . ' href="' . h(url(['p'=>'account', 'tab'=>'lists'])) . '">' . h(t('list_all_servers')) . '</a>';
        foreach ($servers as $sid => $srv) {
            echo '<a class="chip' . ($fs === $sid ? ' on' : '') . '"' . ($fs === $sid ? ' aria-current="true"' : '') . ' href="'
                . h(url(['p'=>'account', 'tab'=>'lists', 'fs'=>$sid])) . '">' . h((string) $srv['name']) . '</a>';
        }
        echo '</div>';
    }
    echo $list ? lists_cards($list, count($servers) > 1 && !$fs, true, false) . pager($page, $pages, ['p'=>'account', 'tab'=>'lists', 'fs'=>$fs ?: ''])
        : '<p class="dim">' . h(t('none_yet')) . '</p>';
    echo '</section>';
    $pins = lists_pinned_by($viewer['owner'], max(200, (int) (community_settings()['list_pins_max'] ?? 200)));
    if (!$pins) return;
    echo '<section class="card account-list"><h2>' . site_icon('heart') . h(t('ml_pinned_title')) . ' <span class="dim">' . fmt_num(count($pins)) . '</span></h2><ul class="ml-pins">';
    foreach ($pins as $r) {
        $sid = (int) $r['server_id'];
        [$author] = list_author($r);
        $what = list_public($r)
            ? '<a class="ml-pin-title" href="' . h(list_url($r)) . '">' . h((string) $r['title']) . '</a><span class="dim small">' . h($author)
                . (count($servers) > 1 ? ' · ' . h((string) ($servers[$sid]['name'] ?? '#' . $sid)) : '') . ' · ' . h(lists_count_text('maps', (int) $r['items'])) . '</span>'
            : '<span class="dim">' . h(t('ml_unavailable_list')) . '</span>';
        echo '<li class="ml-pin-row"><span class="ml-pin-what">' . $what . '</span><form method="post" class="inline" action="' . h(url(['s'=>$sid, 'p'=>'community'])) . '">'
            . csrf_field() . '<input type="hidden" name="op" value="listunpin"><input type="hidden" name="list" value="' . (int) $r['id'] . '"><input type="hidden" name="back" value="' . $here . '">'
            . '<button type="submit" class="btn small ml-heart-btn on">' . site_icon('heart') . h(t('ml_fav_remove')) . '</button></form></li>';
    }
    echo '</ul></section>';
}

// Who sees the two lists and the parts of the public profile, and deleting the lists.
function account_privacy(?array $member, string $owner = ''): void
{
    $s = community_settings();
    $options = $s['allow_public'] ? ['members','private','public'] : ['members','private'];
    $back = h(community_here());
    echo '<h1>'.site_icon('unlock').h(t('privacy_title')).'</h1>';
    // the e-mails sent before the notifications had a page of their own lead here
    if (account_notify_on()) echo '<p class="small" id="notify-prefs">'.h(t('ntp_moved')).' <a href="'.h(account_url('notify')).'">'.h(t('ntp_tab')).'</a></p>';
    echo '<section class="card"><h2>'.site_icon('review').h(t('privacy_who')).'</h2><p>'.h(t('privacy_help')).'</p>'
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
    echo '</div><p class="dim small">'.h(t('privacy_levels')).'</p>';
    // the parts of the public profile the others see (a ticked box: shown; all are shown by default)
    if (has_table('zs_web_member_privacy') && $owner !== '') {
        $hidden = community_hidden_parts($owner);
        echo '<input type="hidden" name="parts_form" value="1"><fieldset class="privacy-parts"><legend>'.h(t('privacy_parts')).'</legend>'
            .'<p class="dim small">'.h(t('privacy_parts_help')).'</p><div class="privacy-part-grid">';
        foreach (PROFILE_PARTS as $part) {
            echo '<label class="check"><input type="checkbox" name="show[]" value="'.h($part).'"'.(isset($hidden[$part]) ? '' : ' checked').'> '
                .'<span><strong>'.h(t('part_'.$part)).'</strong><small>'.h(t('part_'.$part.'_help')).'</small></span></label>';
        }
        echo '</div></fieldset>';
    }
    // the consent to the ratings of the own play (lib/social.php), while some server has them
    if (social_ready('members') && $s['player_rate_servers']) {
        $names = array_map(static fn(int $sid): string => (string) (registered_servers()[$sid]['name'] ?? '#' . $sid), $s['player_rate_servers']);
        $least = (int) $s['player_rate_minutes'];
        echo '<input type="hidden" name="social_form" value="1"><fieldset class="privacy-parts privacy-social"><legend>'.h(t('rate_me_title')).'</legend>'
            .'<label class="check switch"><input type="checkbox" name="rate_me" value="1"'.((int) ($member['rate_me'] ?? 0) === 1 ? ' checked' : '').'> <span><strong>'
            .h(t('rate_me_label')).'</strong><small>'.h(t('rate_me_help', implode(', ', $names), $least > 0 ? t('rate_me_minutes', $least) : '')).'</small></span></label></fieldset>';
    }
    // the consent to being followed (lib/follows.php)
    if (follows_on() && social_ready('members')) {
        echo '<input type="hidden" name="follow_form" value="1"><fieldset class="privacy-parts privacy-social"><legend>'.h(t('fw_me_title')).'</legend>'
            .'<label class="check switch"><input type="checkbox" name="follow_me" value="1"'.((int) ($member['follow_me'] ?? 1) === 1 ? ' checked' : '').'> <span><strong>'
            .h(t('fw_me_label')).'</strong><small>'.h(t('fw_me_help')).'</small></span></label></fieldset>';
    }
    // "My week" in the own AntiFake data
    if (afpub_own_on() && has_column('zs_web_members', 'af_week') && $member !== null) {
        $wk = (int) ($member['af_week'] ?? 1);
        echo '<input type="hidden" name="afweek_form" value="1"><fieldset class="privacy-parts privacy-social"><legend>'.h(t('afw_title')).'</legend><label>'.h(t('afw_pref'))
            .'<select name="af_week">';
        foreach ([1 => 'afw_last7', 2 => 'afw_this_week', 0 => 'afw_off'] as $v => $label) echo '<option value="'.$v.'"'.($wk === $v ? ' selected' : '').'>'.h(t($label)).'</option>';
        echo '</select></label><small class="dim">'.h(t('afw_pref_help')).'</small></fieldset>';
    }
    echo '<button class="primary" type="submit">'.site_icon('save').h(t('privacy_save')).'</button></form></section>';
    // who may write and invite, the notifications of comments, the profile at the member's texts (pages/friends.php)
    $viewer = community_viewer();
    if ($viewer !== null) social_privacy_card($viewer);
    echo '<section class="card danger-zone"><h2>'.site_icon('delete').h(t('privacy_delete')).'</h2><p class="dim">'.h(t('privacy_keeps',COMMUNITY_EVENT_DAYS)).'</p><div class="mod-actions-row">';
    foreach (['delete_favs'=>['fav_delete_all','fav_delete_confirm'],'delete_ratings'=>['rated_delete_all','rated_delete_confirm'],'listdelall'=>['ml_delete_all','ml_delete_all_q']] as $op => [$label,$confirm]) {
        if ($op === 'delete_favs' && !$s['fav_enabled']) continue;
        // the lists of maps (also while the admin turned them off: what is kept can always go)
        if ($op === 'listdelall' && (!lists_ready() || (!val('SELECT 1 FROM zs_web_lists WHERE owner=UNHEX(?) LIMIT 1', [$owner])
            && !val('SELECT 1 FROM zs_web_list_pins WHERE owner=UNHEX(?) LIMIT 1', [$owner])))) continue;
        // the box to tick asks without JavaScript too; the dialog of the page asks once more
        echo '<form method="post" class="danger-form" action="'.h(url(['p'=>'community'])).'" data-confirm="'.h(t($confirm)).'">'.csrf_field()
            .'<input type="hidden" name="op" value="'.$op.'"><input type="hidden" name="back" value="'.$back.'">'
            .'<label class="check small"><input type="checkbox" name="confirm" value="1" required> '.h(t('confirm_delete_tick')).'</label>'
            .'<button type="submit" class="bad">'.site_icon('delete').h(t($label)).'</button></form>';
    }
    // the member's comments (pages/friends.php)
    if ($viewer !== null) echo social_purge_form($viewer);
    echo '</div></section>';
}
