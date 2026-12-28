<?php
// The admin panel: the runs that wait, a run to decide, the maps (difficulty, kind, minimum time),
// the history of the decisions. Every decision is a row of zs_climb_decisions: the library applies
// it within a pass of the copy ([MySQL] MirrorIntervalSeconds) and writes its answer into the row.
declare(strict_types=1);

require_once __DIR__ . '/public.php';

// 7.10.0: the pages of AntiFake (pages/antifake.php, PLAN.md 7.1)
const AF_ADMIN_PAGES = ['af', 'afplayers', 'afaccount', 'afmulti', 'afactivity', 'afsettings', 'afsystem'];

function page_login(): void
{
    if (!player_private_transport()) {
        page_error(403,t('login_https_required'));
        return;
    }
    if (is_admin()) {
        redirect(url(['p' => 'admin']));
    }
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!csrf_ok()) {
            $err = t('form_expired');
        } else {
            $pass = $_POST['pass'] ?? '';
            $account = login_account_key('admin', post_str('name', 64));
            // an account with many wrong passwords asks a captcha (when a provider is set up)
            if (login_account_strained($account)) captcha_force('admin');
            $err = captcha_valid('admin') ? login(post_str('name', 64), is_string($pass) ? $pass : '') : t('captcha_failed');
            if ($err === '') {
                redirect(url(['p' => 'admin']));
            }
            login_captcha_mark('admin', $account);
        }
    }
    login_captcha_draw('admin');
    page_head(t('admin_login'));
    echo '<section class="card narrow auth-card"><h1>' . site_icon('admin') . h(t('admin_login')) . '</h1>';
    if (!cfg('admins', [])) {
        echo '<div class="note warn">' . h(t('no_admins')) . '</div>';
    }
    if ($err !== '') {
        echo '<div class="note bad">' . h($err) . '</div>';
    }
    echo '<form method="post" class="form auth-form" action="' . h(url(['p' => 'login'])) . '">' . csrf_field()
        . '<label>' . h(t('name')) . '<input name="name" autocomplete="username" required maxlength="64"></label>'
        . '<label>' . h(t('password')) . '<input name="pass" type="password" autocomplete="current-password" required></label>'
        . captcha_widget('admin').'<button type="submit" class="primary">' . site_icon('unlock') . h(t('log_in')) . '</button></form></section>';
    if ($challenge=captcha_for('admin')) echo '<script defer src="'.h(CAPTCHA_PROVIDERS[$challenge['provider']][3]).'"></script>';
    page_foot();
}

function page_logout(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && csrf_ok()) {
        // the button of the panel's menu logs the admin out alone (7.5.3); the one of the footer everything
        if (post_str('scope', 8) === 'admin') {
            admin_logout();
            flash('ok', t('adm_logged_out'));
        } else {
            logout();
        }
    }
    redirect(url());
}

function page_admin(): void
{
    if (get_str('a',12)==='replay') {
        $json=strpos($_SERVER['HTTP_ACCEPT'] ?? '','application/json')!==false;
        $id=filter_var($_POST['run'] ?? 0,FILTER_VALIDATE_INT) ?: 0;
        if (($_SERVER['REQUEST_METHOD'] ?? '')!=='POST') { header('Allow: POST'); $result=[405,t('adm_bad_action')]; }
        elseif (!is_admin() || !csrf_ok()) $result=[403,t('form_expired')];
        elseif (!admin_climb_enabled()) $result=[404,t('no_tables')];
        else $result=queue_run_decision($id,'approve','',true);
        [$code,$message]=$result;
        header('Cache-Control: private, no-store');
        if ($json) {
            http_response_code($code); header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['message'=>$message],JSON_UNESCAPED_UNICODE); return;
        }
        if ($code===403 && !is_admin()) redirect(url(['p'=>'login']));
        flash($code===202?'ok':'warn',$message);
        redirect(url(['p'=>'run','run'=>$id]));
    }
    require_admin();
    if (in_array(get_str('a', 12), AF_ADMIN_PAGES, true)) { require_once __DIR__ . '/antifake.php'; admin_antifake(get_str('a', 12)); return; }
    if (get_str('a',12)==='maplist') { require_once __DIR__.'/maplist.php'; rotation_admin(); return; }
    // 7.5.0: the map packages of the players on a page of their own (the same decisions as on the rotation's page)
    if (get_str('a',12)==='submissions') { require_once __DIR__.'/maplist.php'; rotation_admin(true); return; }
    if (get_str('a',12) === 'icons') { require_once __DIR__.'/appearance.php'; admin_icons(); return; }
    if (get_str('a',12) === 'music') { require_once __DIR__.'/music.php'; admin_music(); return; }
    if (get_str('a',12) === 'sounds') { require_once __DIR__.'/sounds.php'; admin_sounds(); return; }
    if (get_str('a',12) === 'settings') { require_once __DIR__.'/settings.php'; admin_settings(); return; }
    // 7.7.0: the e-mails of the website and of the game (pages/mail.php)
    if (get_str('a',12) === 'mail') { require_once __DIR__.'/mail.php'; admin_mail(); return; }
    // 7.14.0: the state of the parts of the system on one page (pages/system.php)
    if (get_str('a',12) === 'system') { require_once __DIR__.'/system.php'; admin_system(); return; }
    if (get_str('a',12) === 'community') { require_once __DIR__.'/community_admin.php'; admin_community(); return; }
    if (get_str('a',12)==='reports') { require_once __DIR__.'/reports.php'; admin_reports(); return; }
    if (get_str('a',12) === 'security') { admin_security(); return; }
    if (get_str('a',12) === 'mapreset') { admin_map_reset(); return; }
    // 7.5.0: Server data (resets, seasons, backups) and Game settings (lib/server_ops.php, lib/game_settings.php)
    if (get_str('a',12) === 'data') { admin_data(); return; }
    if (get_str('a',12) === 'serverop') { admin_server_op(); return; }
    if (get_str('a',12) === 'gamesettings') { admin_game_settings(); return; }
    // 7.5.0: the points of one map (from its page) or of many (Admin → Maps), lib/climb_points.php
    if (get_str('a',12) === 'ranked' || get_str('a',12) === 'rankedbulk') { admin_climb_ranked(get_str('a',12) === 'rankedbulk'); return; }
    if (get_str('a',12) === 'servers') {
        admin_servers();
        return;
    }
    if (!admin_climb_enabled()) { redirect(url(['p'=>'admin','a'=>'servers'])); }
    $a = get_str('a', 12);
    if ($a === 'rules') {
        require_once __DIR__.'/review_policy.php';
        admin_review_policy();
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!csrf_ok()) {
            flash('bad', t('form_expired'));
            redirect(url($a === 'maps' ? ['p' => 'admin', 'a' => 'maps'] : ['p' => 'admin']));
        }
        if ($a === 'decide') {
            admin_decide();
        } elseif ($a === 'maps') {
            admin_save_maps();
        }
        redirect(url(['p' => 'admin']));
    }
    if ($a === 'run') {
        admin_run();
    } elseif ($a === 'maps') {
        admin_maps();
    } elseif ($a === 'history') {
        admin_history();
    } else {
        admin_home();
    }
}

function admin_servers(): void
{
    $target=['p'=>'admin','a'=>'servers','s'=>server_id()];
    $registry = registered_servers();
    $edit = get_int('edit');
    $entry = $registry[$edit] ?? null;
    $showForm = $entry !== null || get_int('add') === 1;
    $idValue = $entry ? (string)$edit : '';
    $name = $entry['name'] ?? '';
    $mode = $entry['mode'] ?? 'climb';
    $address = $entry['address'] ?? '';
    $error = '';
    // the buttons of the card of the shared map files (lib/map_files.php), before the save of a server
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post_str('action',8), ['shcheck','shlink','shstop'], true)) {
        if (!csrf_ok()) {
            flash('bad', t('form_expired'));
        } else {
            try {
                map_files_post(post_str('action',8), $registry);
            } catch (Throwable $e) {
                error_log($e->getMessage());
                flash('bad', t('failed'));
            }
        }
        redirect(url($target).'#map-files');
    }
    // who may upload maps to a server, from its row (the limits stay: Admin → Map rotation of the server);
    // and whether its map files are shared, with one Save a row (only what changed is written and logged)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_str('action',8) === 'uploads') {
        $sid = (int) post_str('sid',10);
        $group = post_str('group',8);
        $files = post_str('files',8);
        $groups = rotation_upload_groups();
        if (!csrf_ok()) {
            flash('bad', t('form_expired'));
        } elseif (!isset($registry[$sid]) || rotation_dir($sid) === null || !isset($groups[$group]) || !in_array($files, ['', 'own', 'shared'], true)) {
            flash('bad', t('adm_bad_action'));
        } else {
            try {
                $done = [];
                $policy = rotation_policy($sid);
                if ((string) $policy['group'] !== $group) {
                    $policy = ['group'=>$group] + $policy;
                    write_site_file('map-uploads-'.$sid.'.json', json_encode($policy, JSON_THROW_ON_ERROR));
                    rotation_log($sid, ['what'=>'policy','detail'=>$policy]);
                    $done[] = t('srv_uploads').': '.$groups[$group];
                }
                if ($files !== '' && map_files_worker_ok($sid) && map_files_set($sid, $files === 'shared')) {
                    $done[] = t($files === 'shared' ? 'mf_saved_shared' : 'mf_saved_own');
                }
                flash('ok', $done ? t('srv_row_saved', $registry[$sid]['name'], implode(', ', $done)) : t('srv_row_same', $registry[$sid]['name']));
            } catch (Throwable $e) {
                error_log($e->getMessage());
                flash('bad', t('failed'));
            }
        }
        redirect(url($target).'#server-form');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $showForm = true;
        $idValue = post_str('server_id',10);
        $name = post_str('name',65);
        $mode = post_str('mode',12);
        $address = post_str('address',300);
        if (!csrf_ok()) {
            http_response_code(403);
            $error = t('form_expired');
        } else {
            try {
                $id=filter_var($idValue,FILTER_VALIDATE_INT);
                save_server_entry($id ?: 0,$name,$mode,$edit,$address);
                flash('ok', t('server_saved'));
                redirect(url($target));
            } catch (InvalidArgumentException $e) {
                http_response_code(422);
                $error = $e->getMessage();
            } catch (Throwable $e) {
                error_log($e->getMessage());
                http_response_code(500);
                $error = t('failed');
            }
        }
    }
    page_head(t('network_servers'),'admin');
    admin_tabs('servers');
    echo '<div class="registry-page">';
    echo '<header class="registry-heading"><h1>'.site_icon('server').h(t('network_servers')).' <small>'.count($registry).'</small></h1>';
    echo head_tools(!$showForm || $entry ? '<a class="btn registry-add" href="'.h(url($target+['add'=>1]).'#registry-editor').'">'.site_icon('add').h(t('server_add')).'</a>' : '');
    echo '</header><section class="card registry" id="server-form"><div class="scroll"><table class="list sortable" aria-label="'.h(t('registered_list')).'"><thead><tr><th scope="col">ID</th><th scope="col">'.h(t('name')).'</th><th scope="col" class="registry-mode-col">'.h(t('mode')).'</th>'
        .'<th scope="col" class="registry-uploads-col">'.h(t('srv_uploads')).'</th><th scope="col" class="registry-files-col" title="'.h(t('mf_col_help')).'">'.h(t('mf_col')).'</th></tr></thead><tbody>';
    $groups = rotation_upload_groups();
    foreach ($registry as $id=>$server) {
        $current = (int)$id === $edit;
        $label = t('registry_edit').' '.$server['name'];
        echo '<tr'.($current?' class="editing"':'').'><td>'.(int)$id.'</td><td><a class="registry-edit" href="'.h(url($target+['edit'=>$id]).'#registry-editor').'" aria-label="'.h($label).'"'.($current?' aria-current="true"':'').'>'
            .h($server['name']).site_icon('edit').'</a></td><td><span class="mode" title="'.h(server_mode_label($server['mode'])).'">'.h(strtoupper($server['mode'])).'</span></td>';
        // who may upload maps; a server without a folder of its rotation has no uploads
        if (rotation_dir((int)$id) === null) {
            echo '<td class="registry-uploads-cell" data-label="'.h(t('srv_uploads')).'" data-v="'.h(t('srv_uploads_none')).'"><span class="dim small">'.h(t('srv_uploads_none')).'</span></td>'
                .'<td class="registry-files-cell" data-label="'.h(t('mf_col')).'" data-v="-"><span class="dim small">-</span></td></tr>';
            continue;
        }
        $group = (string) rotation_policy((int)$id)['group'];
        $options = '';
        foreach ($groups as $k=>$glabel) $options .= '<option value="'.$k.'"'.($group===$k?' selected':'').'>'.h($glabel).'</option>';
        // the row's form and its Save at the end of the row; the select of the uploads belongs to it (form=)
        $form = 'srv-row-'.(int)$id;
        $save = t('srv_row_save', $server['name']);
        $files = map_files_cell((int)$id, (string)$server['name'], $form);
        $filesValue = map_files_worker_ok((int)$id) ? t(in_array((int)$id, map_files_shared(), true) ? 'mf_shared' : 'mf_own') : '-';
        // a shared server that is not the lead sends its packages to the lead, under the lead's policy
        $lead = map_files_upload_target((int)$id);
        echo '<td class="registry-uploads-cell" data-label="'.h(t('srv_uploads')).'" data-v="'.h($groups[$group] ?? $group).'"><div class="registry-uploads">'
            .'<select name="group" form="'.$form.'" aria-label="'.h(t('srv_uploads').': '.$server['name']).'">'.$options.'</select>'
            .'<a href="'.h(url(['p'=>'admin','a'=>'maplist','s'=>(int)$id]).'#upload-policy').'">'.h(t('srv_uploads_limits')).'</a></div>'
            .($lead !== (int)$id ? '<small class="dim registry-uploads-lead">'.site_icon('link').' '.h(t('srv_uploads_lead', (string)($registry[$lead]['name'] ?? '#'.$lead))).'</small>' : '').'</td>'
            .'<td class="registry-files-cell" data-label="'.h(t('mf_col')).'" data-v="'.h($filesValue).'"><form method="post" class="registry-uploads registry-row-form" id="'.$form.'" action="'.h(url($target)).'">'.csrf_field()
            .'<input type="hidden" name="action" value="uploads"><input type="hidden" name="sid" value="'.(int)$id.'">'.$files
            .'<button type="submit" class="small" title="'.h($save).'" aria-label="'.h($save).'">'.site_icon('save').'</button></form></td></tr>';
    }
    echo '</tbody></table></div>';
    if ($showForm) {
        echo '<section class="registry-editor" id="registry-editor" aria-labelledby="registry-editor-title"><h2 id="registry-editor-title">'.site_icon($entry ? 'edit' : 'add').h(t($entry ? 'server_edit' : 'server_add')).'</h2>';
        if ($error !== '') echo '<p role="alert" class="note bad">'.h($error).'</p>';
        echo '<form class="registry-form" method="post" action="'.h(url($target+($entry?['edit'=>$edit]:['add'=>1])).'#registry-editor').'">'.csrf_field()
            .'<label>ServerID <input required type="number" min="1" max="65535" aria-describedby="server-id-help" name="server_id" '.($entry?'readonly ':'').'value="'.h($entry ? (string)$edit : $idValue).'"></label>'
            .'<label>'.h(t('name')).' <input required maxlength="64" name="name" value="'.h($name).'"></label><label>'.h(t('mode')).' <select name="mode">';
        foreach (SERVER_MODE_GROUPS as $group => $modes) {
            echo '<optgroup label="'.h(t('server_modes_'.$group)).'">';
            foreach ($modes as $m) echo '<option value="'.$m.'"'.($mode===$m ? ' selected' : '').'>'.h(server_mode_label($m)).'</option>';
            echo '</optgroup>';
        }
        echo '</select></label><p class="registry-mode-help dim small">'.h(t('server_mode_help')).'</p>'
            .'<label class="registry-address">'.h(t('server_address')).' <input maxlength="259" name="address" placeholder="203.0.113.5:23073" spellcheck="false" autocomplete="off" aria-describedby="server-address-help" value="'.h($address).'"></label>'
            .'<p class="registry-mode-help dim small" id="server-address-help">'.h(t('server_address_help')).'</p><div class="registry-actions"><button class="primary">'.site_icon('save').h(t('save_server')).'</button>'
            .'<a class="btn" href="'.h(url($target)).'">'.h(t('registry_cancel')).'</a></div></form></section>';
    }
    echo '<div class="registry-help"><p class="server-id-note" id="server-id-help">'.h(t('server_find_id')).' <code>scripts/ZitroStats-Core/settings.ini</code> · <code>[MySQL] → ServerID</code></p>'
        .'<details><summary>'.h(t('server_config_help')).'</summary><p>'.h(t('server_id_example')).'</p><p>'.h(t('server_setup')).'</p></details></div></section>';
    // the shared map files, while two servers or more share them
    echo map_files_card($registry, $target).'</div>';
    page_foot();
}

function admin_climb_enabled(): bool
{
    return in_array(server_mode(),['climb','mixed'],true) && climb_ready() && has_table('zs_climb_decisions');
}

// The panel's menu (7.3.0): a column of groups at the left of every page of the panel (a list over the page on a
// narrow screen), the page beside it at one width for all. page_foot() closes the frame it opens.
function admin_tabs(string $on): void
{
    $moderate = admin_climb_enabled();
    $pending = $moderate ? (int) val("SELECT COUNT(*) FROM zs_climb_runs WHERE server_id = ? AND status = 'pending'", [server_id()]) : 0;
    $tabs = ['' => t('adm_pending'), 'rules' => t('review_rules'), 'reports' => t('report_queue'), 'history' => t('adm_history'),
        'maps' => t('adm_maps'), 'maplist' => rot_label('Map rotation', 'Maplista'), 'submissions' => rot_label('Map submissions', 'Nadesłane mapy'),
        'servers' => t('network_servers'), 'system' => t('sys_title'), 'data' => t('data_title'),
        'gamesettings' => t('gs_title'), 'security' => t('auth_title'),
        'icons' => t('icons_title'), 'music' => t('music_title'), 'sounds' => t('snd_admin_title'), 'community' => t('community_title'), 'mail' => t('mail_admin_title'), 'settings' => t('settings_title')];
    $icons = ['maplist' => 'maplist', 'submissions' => 'submissions', '' => 'pending', 'rules' => 'filters', 'maps' => 'maps', 'history' => 'history', 'reports' => 'flag',
        'servers' => 'server', 'system' => 'system', 'data' => 'database', 'gamesettings' => 'gamesettings', 'security' => 'admin', 'icons' => 'icons', 'music' => 'music',
        'sounds' => 'volume', 'community' => 'community', 'mail' => 'messages', 'settings' => 'settings'];
    // 7.10.0: AntiFake (PLAN.md 7.1): six pages, or only the card of its instructions while no connection file is set;
    // an account's page lights Players
    $antifake = (string) cfg('antifake_file', '') === '' ? ['af'] : ['af', 'afplayers', 'afmulti', 'afactivity', 'afsettings', 'afsystem'];
    $tabs += ['af' => t(count($antifake) === 1 ? 'af_menu_antifake' : 'af_menu_af'), 'afplayers' => t('af_menu_afplayers'), 'afmulti' => t('af_menu_afmulti'),
        'afactivity' => t('af_menu_afactivity'), 'afsettings' => t('af_menu_afsettings'), 'afsystem' => t('af_menu_afsystem')];
    $icons += ['af' => 'af_overview', 'afplayers' => 'af_players', 'afmulti' => 'af_multi', 'afactivity' => 'af_activity', 'afsettings' => 'filters', 'afsystem' => 'af_system'];
    if ($on === 'afaccount') $on = 'afplayers';
    // the reports of maps come on every server: without the climb module they sit among the maps (7.4.0)
    // the map packages of the players only where a rotation folder takes them (rotation_dirs)
    $subs = rotation_dir(server_id()) ? ['submissions'] : [];
    $groups = [t('adm_group_runs') => $moderate ? ['', 'rules', 'reports', 'history'] : [],
        t('adm_group_maps') => $moderate ? array_merge(['maps', 'maplist'], $subs) : array_merge(['maplist'], $subs, ['reports']),
        t('adm_group_server') => ['servers', 'system', 'data', 'gamesettings', 'security'], t('adm_group_antifake') => $antifake,
        t('adm_group_site') => ['icons', 'music', 'sounds', 'community', 'mail', 'settings']];
    // the pairs worth a look beside Multi-accounts: counted by the AntiFake pages (once a minute, APCu); elsewhere only
    // what APCu holds - no connection to AntiFake for a counter
    $watch = $GLOBALS['ZS_AF_WATCH'] ?? (function_exists('apcu_enabled') && apcu_enabled() ? apcu_fetch('zitrostats.af.watch.' . hash('sha256', ZS_ROOT)) : false);
    $GLOBALS['ZS_ADMIN_SHELL'] = true;
    // on a narrow screen the list folds under a button that names the open page (app.js)
    echo '<div class="admin-shell"><nav class="admin-side" aria-label="' . h(t('nav_admin')) . '">'
        . '<button type="button" class="admin-side-toggle" aria-expanded="false" aria-controls="admin-menu">' . site_icon($icons[$on] ?? 'admin')
        . '<span class="admin-side-text">' . h($tabs[$on] ?? t('nav_admin')) . '</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>'
        . '<div class="admin-side-list" id="admin-menu">';
    $reports = array_sum(open_report_counts());
    $waiting = $subs ? rotation_submissions_waiting((string) rotation_dir(server_id())) : 0;
    foreach ($groups as $label => $keys) {
        if (!$keys) continue;
        echo '<div class="admin-side-group"><span class="admin-side-label">' . h($label) . '</span>';
        foreach ($keys as $k) {
            $count = $k === '' && $pending > 0 ? '<span class="tab-count" title="' . h(t('adm_pending')) . '">' . $pending . '</span>'
                : ($k === 'reports' && $reports > 0 ? '<span class="tab-count warn" title="' . h(t('report_open')) . '">' . $reports . '</span>'
                : ($k === 'submissions' && $waiting > 0 ? '<span class="tab-count warn" title="' . h(rot_label('Awaiting a decision', 'Do decyzji')) . '">' . $waiting . '</span>'
                : ($k === 'afmulti' && is_int($watch) && $watch > 0 ? '<span class="tab-count warn" title="' . h(t('af_tab_watch')) . '">' . $watch . '</span>' : '')));
            echo '<a class="admin-side-link' . ($on === $k ? ' on' : '') . '"' . ($on === $k ? ' aria-current="page"' : '') . ' href="' . h(url(['p' => 'admin', 'a' => $k])) . '">'
                . site_icon($icons[$k]) . '<span class="admin-side-text">' . h($tabs[$k]) . '</span>' . $count . '</a>';
        }
        echo '</div>';
    }
    // 7.5.3: the way out of the panel, under its menu (the player signed in on this browser stays)
    echo '<form method="post" class="admin-logout" action="' . h(url(['p' => 'logout'])) . '">' . csrf_field()
        . '<input type="hidden" name="scope" value="admin"><button type="submit" class="admin-side-link">' . site_icon('signout')
        . '<span class="admin-side-text">' . h(t('adm_logout')) . '</span></button></form>';
    echo '</div></nav><div class="admin-body">';
}

function admin_security(): void
{
    $target=['p'=>'admin','a'=>'security'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) flash('bad',t('form_expired'));
        // 7.5.0: every change here asks the password again (and the captcha when one is asked): the protection
        // against guessing cannot be loosened, nor an address unblocked, from a computer left signed in
        elseif (($why = admin_reauth(true)) !== '') flash('bad',$why);
        else {
            try {
                if (post_str('action',10) === 'captcha') {
                    captcha_save();
                    flash('ok',t('policy_saved'));
                } elseif (post_str('action',10) === 'policy') {
                    $policy = parse_login_policy($_POST);
                    write_site_file('login-policy.json', json_encode($policy, JSON_THROW_ON_ERROR));
                    flash('ok',t('policy_saved'));
                } else {
                    login_moderate(login_address(post_str('ip',64)),post_str('action',10),admin_name());
                    flash('ok',t('auth_saved'));
                }
            } catch (InvalidArgumentException $e) { flash('bad',$e->getMessage()); }
            catch (Throwable $e) { error_log('ZitroStats website: '.$e->getMessage()); flash('bad',t('failed')); }
        }
        redirect(url($target));
    }
    page_head(t('auth_title'),'admin'); admin_tabs('security');
    $policy = login_policy();
    // the two forms side by side on a wide screen; the address form opens the list of the blocks it changes
    echo '<h1>'.site_icon('admin') . h(t('auth_title')).'</h1><p class="dim data-lead">'.h(t('auth_reauth_note', ADMIN_REAUTH_TRIES)).'</p><div class="admin-pair"><section class="card"><h2>'.site_icon('filters') . h(t('policy_title')).'</h2>'
        .'<form class="form site-settings" method="post">'.csrf_field()
        .'<div class="settings-pair"><label>'.h(t('policy_tries')).'<input required type="number" min="1" max="100" name="tries" value="'.$policy['tries'].'"></label>'
        .'<label>'.h(t('policy_window')).'<input required type="number" min="1" max="1440" name="window" value="'.intdiv($policy['window'],60).'"></label></div>'
        .'<label>'.h(t('policy_delays')).'<input required name="penalties" maxlength="150" aria-describedby="penalty-help" value="'.h(format_penalties($policy['penalties'])).'"></label>'
        .'<small id="penalty-help" class="dim">'.h(t('policy_help')).'</small>'.admin_reauth_guard().'<button class="primary" name="action" value="policy">'.site_icon('save') . h(t('policy_save')).'</button></form></section>';
    echo captcha_settings_form() . '</div>';
    $ipForm = '<form class="toolbar auth-ip" method="post">'.csrf_field()
        .'<label>IP <input name="ip" maxlength="64" required placeholder="203.0.113.7"></label>'.admin_reauth_guard().'<button name="action" value="ban">'.site_icon('ban') . h(t('auth_ban'))
        .'</button><button name="action" value="clear">'.site_icon('unlock') . h(t('auth_clear')).'</button></form>';
    $ruleCols=['ip'=>'ip','strikes'=>'strikes','until'=>'CASE WHEN permanent=1 THEN 9223372036854775807 ELSE until_at END'];
    $logCols=['date'=>'at_time','ip'=>'ip','action'=>'event','actor'=>'actor'];
    $ruleOrder=table_order($ruleCols,'blockorder');
    $logOrder=table_order($logCols,'logorder');
    $sorts=['blockorder'=>order_param($ruleOrder),'logorder'=>order_param($logOrder)];
    $ruleParams=$target+$sorts+['page'=>get_int('page',1)];
    $logParams=$target+$sorts+['blocks'=>get_int('blocks',1)];
    $count=(int)val('SELECT COUNT(*) FROM zs_web_login_limits WHERE permanent=1 OR strikes>0');
    [$off,$pages,$page,$per]=paging($count,get_int('blocks',1));
    $rules=rows('SELECT INET6_NTOA(ip) addr,permanent,strikes,until_at FROM zs_web_login_limits WHERE permanent=1 OR strikes>0
        ORDER BY '.table_order_sql($ruleOrder,$ruleCols,'permanent DESC,until_at DESC,ip').' LIMIT ?,?',[$off,$per]);
    echo '<section id="blocks" class="card"><h2>'.site_icon('ban').h(t('auth_limits')).'</h2>'.$ipForm;
    if ($rules) {
        echo '<div class="scroll"><table class="list"><thead><tr>';
        foreach (['ip'=>'IP','strikes'=>t('auth_strikes'),'until'=>t('auth_until')] as $key=>$label)
            echo order_header($key,$label,$ruleOrder,$ruleParams,'','blocks','blockorder');
        echo '</tr></thead><tbody>';
        foreach ($rules as $r) echo '<tr><td>'.h($r['addr']).'</td><td>'.(int)$r['strikes'].'</td><td>'.h($r['permanent'] ? t('auth_permanent') : date('Y-m-d H:i:s',(int)$r['until_at'])).'</td></tr>';
        echo '</tbody></table></div>'.pager($page,$pages,$ruleParams,'blocks','blocks');
    } else echo '<p>'.h(t('none_yet')).'</p>';
    echo '</section><section class="card" id="login-log"><h2>'.site_icon('history').h(t('auth_log')).'</h2>';
    $count=(int)val('SELECT COUNT(*) FROM zs_web_login_events');
    [$off,$pages,$page,$per]=paging($count,get_int('page',1));
    $logs=rows('SELECT INET6_NTOA(ip) addr,at_time,event,actor FROM zs_web_login_events ORDER BY '
        .table_order_sql($logOrder,$logCols,'id DESC').' LIMIT ?,?',[$off,$per]);
    if ($logs) {
        echo '<div class="scroll"><table class="list"><thead><tr>';
        foreach (['date'=>t('date'),'ip'=>'IP','action'=>t('action'),'actor'=>t('auth_actor')] as $key=>$label)
            echo order_header($key,$label,$logOrder,$logParams,'','login-log','logorder');
        echo '</tr></thead><tbody>';
        foreach ($logs as $e) echo '<tr><td>'.h(date('Y-m-d H:i:s',(int)$e['at_time'])).'</td><td>'.h($e['addr']).'</td><td>'.h(t('auth_event_'.$e['event'])).'</td><td>'.h($e['actor']).'</td></tr>';
        echo '</tbody></table></div>'.pager($page,$pages,$logParams,'login-log');
    } else echo '<p>'.h(t('none_yet')).'</p>';
    echo '</section>'; page_foot();
}

// the decisions the server has not answered yet, by run (and by map)
function waiting_decisions(): array
{
    $out = [];
    foreach (rows('SELECT * FROM zs_climb_decisions WHERE server_id = ? AND applied_at IS NULL ORDER BY id', [server_id()]) as $d) {
        // the operations of Server data (7.5.0) wait in their own list there
        if (in_array($d['action'], SERVER_OP_ACTIONS, true)) continue;
        $out[(int) $d['run_id'] > 0 ? 'run' . $d['run_id'] : 'map' . strtolower((string) ($d['map_name'] ?? ''))][] = $d;
    }
    return $out;
}

function admin_home(): void
{
    $sid = server_id();
    page_head(t('nav_admin'), 'admin');
    admin_tabs('');
    echo '<h1>' . site_icon('pending') . h(t('adm_pending')) . ' <span class="dim">' . h(server_name()) . '</span></h1>';
    $waiting = waiting_decisions();
    $columns=['id'=>'r.run_id','date'=>'r.run_date','map'=>'r.map_name','player'=>'r.player_name','time'=>'r.ms','step'=>'r.max_step_px'];
    $order=table_order($columns);
    $params=['p'=>'admin','order'=>order_param($order)];
    $total = (int) val("SELECT COUNT(*) FROM zs_climb_runs WHERE server_id = ? AND status = 'pending'", [$sid]);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $list = rows("SELECT r.*, wr.run_id wr_id, wr.ticks wr_ticks FROM zs_climb_runs r LEFT JOIN zs_climb_runs wr ON wr.server_id=r.server_id AND wr.run_id=(SELECT w.run_id FROM zs_climb_runs w WHERE w.server_id = r.server_id AND w.map_name = r.map_name "
        . "AND w.climb_mode = r.climb_mode AND w.status = 'approved' AND w.ticks > 0 ORDER BY w.ticks,w.run_date,w.run_id LIMIT 1) "
        . "WHERE r.server_id = ? AND r.status = 'pending' ORDER BY "
        . table_order_sql($order,$columns,'r.run_date, r.run_id').' LIMIT ?, ?',
        [$sid, $off, $per]);
    echo '<section class="card flush">';
    if (!$list) {
        echo '<p class="pad">' . h(t('adm_none_pending')) . '</p>';
    } else {
        echo '<div class="scroll"><table class="list"><thead><tr>';
        foreach (['id'=>'#','date'=>t('date'),'map'=>t('map'),'player'=>t('player'),'time'=>t('time')] as $key=>$label)
            echo order_header($key,$label,$order,$params,$key==='time'?'r':'');
        echo '<th class="r">'.h(t('record')).'</th>'.order_header('step',t('max_step'),$order,$params,'r')
            .'<th>'.h(t('marks')).'</th><th></th></tr></thead><tbody>';
        foreach ($list as $r) {
            $wrTicks = (int) $r['wr_ticks'];
            $gap = $wrTicks > 0 ? (int) $r['ms'] - ticks_ms($wrTicks) : 0;
            $busy = isset($waiting['run' . $r['run_id']]);
            echo '<tr><td>' . (int) $r['run_id'] . '</td><td class="dim nowrap">' . h(fmt_date($r['run_date'])) . '</td><td>'
                . map_cell($r['map_name'], 'xs', null, null, false, '<span class="mode">' . h(mode_name($r['climb_mode'])) . '</span>') . '</td><td>'
                . player_link((int) $r['account_id'], $r['player_name']) . '</td><td class="r mono">' . run_link((int)$r['run_id'],fmt_ms($r['ms'])) . '</td><td class="r mono">'
                . ($wrTicks > 0 ? run_link((int)$r['wr_id'],fmt_ticks($wrTicks)) . ' <span class="' . ($gap < 0 ? 'fast' : 'slow') . '">'
                . h(($gap < 0 ? '-' : '+') . number_format(abs($gap) / 1000, 3)) . '</span>' : '<span class="dim">-</span>')
                . '</td><td class="r">' . h(number_format((float) $r['max_step_px'], 1)) . '</td><td>' . flag_badges((int) $r['flag_bits'], $r['status'])
                . '</td><td class="r nowrap">' . ($busy ? '<span class="badge info">' . h(t('adm_sent')) . '</span> ' : '')
                . '<a class="btn small" href="' . h(url(['p' => 'admin', 'a' => 'run', 'run' => $r['run_id']])) . '">' . site_icon('review') . h(t('adm_review'))
                . '</a></td></tr>';
        }
        echo '</tbody></table></div>' . pager($page, $pages, $params);
    }
    echo '</section>';
    // the last answers of the server
    $last = rows('SELECT d.*, ' . server_op_ages_sql('d') . ', (SELECT p.ms FROM zs_climb_runs p WHERE p.server_id=d.server_id AND p.run_id=d.run_id AND p.run_date<=d.created_at) AS target_ms FROM zs_climb_decisions d WHERE server_id = ? ORDER BY id DESC LIMIT 8', [$sid]);
    if ($last) {
        echo '<section class="card flush"><h2 class="pad">' . site_icon('history') . h(t('adm_last_decisions')) . '</h2>';
        decisions_table($last);
        echo '</section>';
    }
    page_foot();
}

function admin_run(): void
{
    $r = run_row(get_int('run'));
    if ($r === null) {
        page_error(404, t('no_run'));
        return;
    }
    page_head(t('run') . ' #' . $r['run_id'], 'admin');
    admin_tabs('');
    run_view($r, true);
    $run = (int) $r['run_id'];
    $waiting = row('SELECT action, created_at FROM zs_climb_decisions WHERE server_id=? AND run_id=? AND applied_at IS NULL ORDER BY id LIMIT 1', [server_id(), $run]);
    $disabled = $waiting ? ' disabled' : '';
    $target = h(url(['p'=>'admin','a'=>'decide']));
    $fields = csrf_field() . '<input type="hidden" name="run" value="' . $run . '">';
    echo '<section id="run-decision" class="card run-decision" aria-labelledby="decision-title"><header class="decision-header">'
        . '<h2 id="decision-title">' . site_icon('review') . h(t('adm_decide')) . '</h2>'
        . run_status_badge($r, false) . '</header>';
    // 7.8.1: the replay without grenades, kits and flags (the server demo still on its way)
    echo run_demo_note($r, url(['p'=>'admin','a'=>'run','run'=>$run,'check'=>get_int('check') === 1 ? 0 : 1]) . '#run-decision');
    if ($waiting) {
        $actionLabel = decision_label($waiting['action']);
        // Change the query on each check so the browser fetches the status before scrolling to the panel.
        $refresh = url(['p'=>'admin','a'=>'run','run'=>$run,'check'=>get_int('check') === 1 ? 0 : 1]);
        echo '<div class="decision-pending"><div role="status">' . site_icon('pending') . '<div><strong>' . h(t('adm_waiting')) . '</strong>'
            . '<span>' . h($actionLabel) . ' · ' . h(fmt_date($waiting['created_at'])) . '</span></div></div>'
            . '<a class="btn" href="' . h($refresh) . '#run-decision">' . site_icon('reset')
            . h(t('adm_refresh_status')) . '</a></div>';
    }
    $explain = [];
    $bits = visible_run_flags((int) $r['flag_bits'], $r['status']);
    foreach ([CRF_TELEPORT => 'why_teleport', CRF_TOO_FAST => 'why_toofast', CRF_NO_REPLAY => 'why_noreplay', CRF_PAUSED => 'why_paused',
        CRF_REVIEW => 'why_review'] as $bit => $key) {
        if ($bits & $bit) {
            $explain[] = '<li>' . h(t($key)) . '</li>';
        }
    }
    echo '<div class="decision-body"><section class="decision-analysis"><h3>' . h(t('adm_route_flags')) . '</h3>';
    $tools = [($bits & CRF_TELEPORT ? 'tp_off' : 'tp_on')=>'checkpoint', ($bits & CRF_EXPLOITED ? 'wall_off' : 'wall_on')=>'flag', ($bits & CRF_EXTENDED ? 'vel_off' : 'vel_on')=>'timer'];
    if (!empty($r['replay'])) $tools['routecheck'] = 'reset';
    if (($bits & CRF_TELEPORT) && !empty($r['replay'])) $tools['spawncheck'] = 'checkpoint';
    echo '<form class="decision-tools" method="post" action="' . $target . '">' . $fields;
    foreach ($tools as $key=>$icon) {
        echo '<button type="submit" name="action" value="' . $key . '"' . $disabled . '>' . site_icon($icon) . h(t($key)) . '</button>';
    }
    echo '</form>';
    if ($r['status'] !== 'pending') echo '<p class="decision-hint">' . h(t('adm_flags_anytime')) . '</p>';
    echo '</section><section class="decision-verdict"><h3>' . h(t('adm_run_verdict')) . '</h3>';
    if ($explain) echo '<ul class="decision-reasons">' . implode('', $explain) . '</ul>';
    if ($r['status'] !== 'rejected') {
        echo '<label class="decision-reason">' . h(t('adm_reason')) . '<input type="text" name="reason" form="decision-reject" maxlength="200"' . $disabled . '></label>';
    }
    echo '<div class="decision-verdict-actions">';
    if ($r['status'] === 'approved' && empty($r['decided_at'])) {
        echo '<form method="post" action="' . $target . '">' . $fields . '<button name="action" value="recheck"' . $disabled . '>'
            . site_icon('review') . h(t('adm_recheck')) . '</button></form>';
    }
    if ($r['status'] !== 'approved') {
        echo '<form method="post" action="' . $target . '">' . $fields . '<button class="primary ok" name="action" value="approve"' . $disabled . '>'
            . site_icon('check') . h(t('adm_approve')) . '</button></form>';
    }
    if ($r['status'] !== 'rejected') {
        echo '<form id="decision-reject" method="post" action="' . $target . '">' . $fields . '<button class="decision-reject" name="action" value="reject"' . $disabled . '>'
            . site_icon('reject') . h(t('adm_reject')) . '</button></form>';
    }
    echo '</div></section></div><footer class="decision-footer"><div><span>' . h(t('adm_how')) . '</span> '
        . '<a href="' . h(url(['p'=>'admin','a'=>'history'])) . '">' . h(t('adm_decision_history')) . '</a></div>'
        . '<form method="post" action="' . $target . '" data-confirm="' . h(t('adm_delete_confirm')) . '">' . $fields
        . '<button class="ghost" name="action" value="delete"' . $disabled . '>' . site_icon('delete') . h(t('adm_delete')) . '</button></form></footer></section>';
    page_foot();
}

function admin_decide(): void
{
    $run = (int)($_POST['run'] ?? 0);
    $action = post_str('action',10);
    [$code,$message]=queue_run_decision($run,$action,post_str('reason',200));
    flash($code===202?'ok':'warn',$message);
    if (($code === 202 || $code === 409) && in_array($action, RUN_ROUTE_ACTIONS, true)) {
        redirect(url(['p'=>'admin','a'=>'run','run'=>$run]) . '#run-decision');
    }
}

// the words of a decision's action, the same in the waiting panel and the history
function decision_label(string $action): string
{
    if (in_array($action, RUN_ROUTE_ACTIONS, true)) return t($action);
    return match ($action) {
        'approve','reject','recheck','delete' => t('adm_' . $action),
        'tp_on','tp_off','wall_on','wall_off','vel_on','vel_off','routecheck','spawncheck' => t($action),
        'wallcheck' => t('adm_route_flags'),
        'tier' => t('difficulty'),
        'kind' => t('kind'),
        'mintime' => t('min_time'),
        'policy' => t('review_rules'),
        'mapreset' => t('adm_mapreset'),
        'mapsreset' => t('adm_mapsreset'),
        'ranked' => t('pts_col'),
        'rankedbulk' => t('pts_admin_title'),
        default => in_array($action, SERVER_OP_ACTIONS, true) ? t('op_name_' . $action) : $action
    };
}

function admin_maps(): void
{
    $sid = server_id();
    page_head(t('adm_maps'), 'admin');
    admin_tabs('maps');
    echo '<h1>' . site_icon('maps') . h(t('adm_maps')) . ' <span class="dim">' . h(server_name()) . '</span></h1>';
    if (!has_column('zs_climb_decisions', 'map_name')) {
        echo '<div class="note warn">' . h(t('adm_maps_old')) . '</div>';
        page_foot();
        return;
    }
    echo requests_admin_note($sid, 'coop');
    // 7.5.0: which maps give points, and the three ways to mark many at once
    echo climb_ranked_admin_card($sid);
    $points = climb_ranked_ready();
    $waiting = waiting_decisions();
    $find = get_str('q', 64);
    $where = 'server_id = ?';
    $args = [$sid];
    if ($find !== '') {
        $where .= ' AND map_name LIKE ?';
        $args[] = like($find);
    }
    $total = (int) val("SELECT COUNT(*) FROM zs_climb_maps WHERE $where", $args);
    $columns=['map'=>'map_name','tier'=>'tier','suggested'=>'tier_suggested','kind'=>'kind']+($points ? ['ranked'=>'ranked'] : [])
        +['min'=>'min_ticks','runs'=>'runs','finishers'=>'pure_finishers'];
    $order=table_order($columns);
    $params=['p'=>'admin','a'=>'maps','q'=>$find,'order'=>order_param($order)];
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $pct=has_column('zs_climb_maps','review_percent') ? 'review_percent' : 'NULL';
    require_once __DIR__.'/review_policy.php';
    $rules = review_policy_active($sid);
    if ($rules && $rules['mode'] !== 'legacy') $pct = 'NULL';
    $maps = rows("SELECT $pct review_percent,map_name, kind, tier, tier_used, tier_suggested, min_ticks, runs, pure_finishers"
        . ($points ? ', ranked, scores' : '') . " FROM zs_climb_maps WHERE $where "
        . 'ORDER BY '.table_order_sql($order,$columns,'map_name').' LIMIT ?, ?', array_merge($args, [$off, $per]));
    $refs=[];
    $asked = requests_open_for($sid, 'coop', array_column($maps, 'map_name'));
    // 7.5.0: the players' difficulty of these maps (lib/social.php)
    $tierVotes = tier_votes_on($sid) ? tier_votes_many($sid, array_column($maps, 'map_name')) : null;
    if ($maps && has_column('zs_climb_times','approved_ticks')) {
        $slots=implode(',',array_fill(0,count($maps),'?'));
        foreach (rows("SELECT map_name,climb_mode,MIN(approved_ticks) best FROM zs_climb_times
            WHERE server_id=? AND approved_ticks>0 AND map_name IN ($slots) GROUP BY map_name,climb_mode",
            array_merge([$sid],array_column($maps,'map_name'))) as $ref)
            $refs[mb_strtolower($ref['map_name'])][$ref['climb_mode']]=(int)$ref['best'];
    }
    // 7.14.0 (IDEA-05): the difficulty the game suggests, where enough players tried
    echo tier_hints_card($sid, $params);
    echo '<div class="toolbar">' . list_search('admin', $find, t('find_map'), ['a'=>'maps','order'=>order_param($order)]) . '</div>';
    // 7.5.0: "Set" of the players' difficulty is a form of its own (its buttons sit in the table, form="tier-now"): Enter in a
    // field of the table still saves the table
    if ($tierVotes !== null) echo '<form id="tier-now" method="post" action="' . h(url($params)) . '" hidden>' . csrf_field()
        . '<input type="hidden" name="q" value="' . h($find) . '"><input type="hidden" name="page" value="' . $page . '"></form>';
    echo '<section class="card flush"><form method="post" action="' . h(url($params)) . '">' . csrf_field()
        . '<input type="hidden" name="q" value="' . h($find) . '"><input type="hidden" name="page" value="' . $page . '">'
        . '<div class="scroll"><table class="list"><thead><tr>';
    foreach (['map'=>'map','tier'=>'difficulty','suggested'=>'suggested','kind'=>'kind']+($points ? ['ranked'=>'pts_col'] : [])
        +['min'=>'min_manual','runs'=>'runs','finishers'=>'finishers'] as $key=>$label) {
        echo order_header($key,t($label),$order,$params,in_array($key,['runs','finishers'],true)?'r':'');
        if ($key === 'suggested' && $tierVotes !== null) echo '<th>' . h(t('adm_tier_players')) . '</th>';
    }
    echo '<th></th></tr></thead><tbody>';
    foreach ($maps as $i => $m) {
        $reference='';
        foreach ($refs[mb_strtolower($m['map_name'])] ?? [] as $mode=>$best) {
            $reference.='<small class="map-time-reference">'.h(mode_name($mode).' · '.t('ref_wr').' '.fmt_ticks($best));
            if ($m['review_percent']!==null) {
                $pct=(int)$m['review_percent'];
                $threshold=max((int)$m['min_ticks'],$pct>0 ? intdiv($best*(100-$pct)+99,100) : 0);
                if ($threshold>0) $reference.=' · '.h(t('min_auto').' '.fmt_ticks($threshold));
            }
            $reference.='</small>';
        }
        $key = 'm' . $i;
        $busy = isset($waiting['map' . strtolower($m['map_name'])]);
        echo '<tr><td>' . map_cell($m['map_name'], 'xs', null, null, false) . '<input type="hidden" name="map[' . $key . ']" value="' . h($m['map_name']) . '">'
            . '<input type="hidden" name="old_tier[' . $key . ']" value="' . (int) $m['tier'] . '"><input type="hidden" name="old_kind[' . $key
            . ']" value="' . h($m['kind']) . '"><input type="hidden" name="old_min[' . $key . ']" value="' . (int) $m['min_ticks'] . '">'
            . ($points ? '<input type="hidden" name="old_ranked[' . $key . ']" value="' . (int) $m['ranked'] . '">' : '') . '</td>'
            . '<td><select aria-label="'.h(t('difficulty').' · '.$m['map_name']).'" name="tier[' . $key . ']">';
        for ($tier = 0; $tier <= 6; $tier++) {
            echo '<option value="' . $tier . '"' . ($tier === (int) $m['tier'] ? ' selected' : '') . '>' . $tier . ' ' . h(tier_name($tier))
                . '</option>';
        }
        echo '</select></td><td class="dim">' . ((int) $m['tier_suggested'] > 0 ? h((int) $m['tier_suggested'] . ' ' . tier_name((int) $m['tier_suggested']))
            : '-') . '</td>' . ($tierVotes !== null ? admin_tier_cell($m, $tierVotes, $busy) : '') . '<td><select aria-label="'.h(t('kind').' · '.$m['map_name']).'" name="kind[' . $key . ']">';
        // broken: not playable, the random map votes of the game skip it
        foreach (['normal', 'nade', 'coop', 'broken'] as $k) {
            echo '<option' . ($k === $m['kind'] ? ' selected' : '') . '>' . $k . '</option>';
        }
        echo '</select></td>';
        // 7.5.0: marked as a map that gives points (RankedMaps = marked); "gives none" when it gives none now
        if ($points) {
            echo '<td><select aria-label="' . h(t('pts_col') . ' · ' . $m['map_name']) . '" name="ranked[' . $key . ']">'
                . '<option value="1"' . ((int) $m['ranked'] === 1 ? ' selected' : '') . '>' . h(t('pts_marked')) . '</option>'
                . '<option value="0"' . ((int) $m['ranked'] !== 1 ? ' selected' : '') . '>' . h(t('pts_unmarked')) . '</option></select>'
                . ((int) $m['scores'] !== 1 ? ' <small class="dim">' . h(t('pts_no')) . '</small>' : '') . '</td>';
        }
        echo '<td><input class="num" aria-label="'.h(t('min_time').' · '.$m['map_name']).'" name="min[' . $key . ']" value="' . h(rtrim(rtrim(number_format((int) $m['min_ticks'] / 60, 2,
            '.', ''), '0'), '.')) . '" inputmode="decimal" maxlength="8"> s'.$reference.'</td><td class="r">' . fmt_num($m['runs']) . '</td><td class="r">'
            . (int) $m['pure_finishers'] . '</td><td>' . ($busy ? '<span class="badge info">' . h(t('adm_sent')) . '</span>' : '')
            . (isset($asked[mb_strtolower($m['map_name'], 'UTF-8')]) && $m['kind'] !== 'coop' ? ' <span class="badge warn" title="' . h(t('req_coop_asked_hint')) . '">'
                . site_icon('teams') . ' ' . h(t('req_coop_asked', $asked[mb_strtolower($m['map_name'], 'UTF-8')]['votes'])) . '</span>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div><div class="pad"><button class="primary" type="submit">' . site_icon('save') . h(t('adm_save_maps')) . '</button> <span class="dim small">'
        . h(t('adm_maps_how')) . '</span></div></form>' . pager($page, $pages, $params) . '</section>';
    // what the manual limit is for, in small print under the table
    echo '<p class="admin-footnote" id="min-note">' . site_icon('question') . '<span><strong>' . h(t('min_manual')) . '</strong> · ' . h(t('min_help'))
        . ' <a href="' . h(url(['p' => 'admin', 'a' => 'rules'])) . '">' . h(t('review_rules')) . '</a></span></p>';
    page_foot();
}

// 7.5.0: the players' difficulty of a map in Admin -> Maps: the median and the number of votes, "Set" when it
// differs from the one in force and no decision about the map waits for the game (the form tier-now: one decision;
// the voters hear of it once the game applied it)
function admin_tier_cell(array $m, array $votes, bool $busy): string
{
    $v = $votes[mb_strtolower((string) $m['map_name'], 'UTF-8')] ?? null;
    if ($v === null || $v['n'] < 1) return '<td class="dim">-</td>';
    $out = '<td class="tier-col"><span class="tier t' . $v['median'] . '">' . h(tier_name($v['median'])) . '</span> <small class="dim">'
        . h(fmt_num($v['n']) . ' ' . tier_votes_word($v['n'])) . '</small>';
    if ($v['median'] !== (int) $m['tier_used'] && !$busy) {
        // 7.7.0 (audit WWW-27): the median shown goes with the map ("<median>:<map>"; no map name has a colon)
        $out .= ' <button type="submit" form="tier-now" name="tier_now" value="' . h((int) $v['median'] . ':' . (string) $m['map_name']) . '" class="small" title="'
            . h(t('adm_tier_set_hint', tier_name($v['median']))) . '">' . h(t('adm_tier_set')) . '</button>';
    }
    return $out . '</td>';
}

// 7.14.0 (IDEA-05): the maps whose difficulty the game suggests otherwise (zs_climb_maps.tier_suggested, the library's
// ClimbSuggestTier from the attempts per finish of the accounts), once enough players tried them in PURE and the attempts
// are enough: the thresholds in the address (tp, ta: 5 and 30 by default). The ticked ones go as the decision 'tier'.
function tier_hints_limits(): array
{
    return [max(1, min(1000, get_int('tp', 5))), max(1, min(1000000, get_int('ta', 30)))];
}

function tier_hints_card(int $sid, array $params): string
{
    if (!has_column('zs_climb_maps', 'tier_suggested') || !has_table('zs_climb_times')) return '';
    [$players, $attempts] = tier_hints_limits();
    // the players who tried a map in PURE: their rows of zs_climb_times with attempts (as the library's Triers counts them)
    $maps = rows('SELECT m.map_name, m.tier, m.tier_suggested, m.runs, m.finishes, (SELECT COUNT(*) FROM zs_climb_times t WHERE t.server_id = m.server_id
        AND t.map_name = m.map_name AND t.climb_mode = 0 AND t.runs > 0) AS pure_tried FROM zs_climb_maps m WHERE m.server_id = ? AND m.tier_suggested > 0
        AND m.tier_suggested <> m.tier AND m.runs >= ? HAVING pure_tried >= ? ORDER BY m.runs DESC, m.map_name LIMIT 50', [$sid, $attempts, $players]);
    $waiting = array_flip(array_map('strtolower', array_column(rows("SELECT map_name FROM zs_climb_decisions WHERE server_id = ? AND run_id = 0
        AND action = 'tier' AND applied_at IS NULL", [$sid]), 'map_name')));
    $base = ['p' => 'admin', 'a' => 'maps'];
    $out = '<section class="card tier-hints" id="tier-hints"><h2>' . site_icon('difficulty') . h(t('th_title'))
        . ($maps ? ' <span class="badge info">' . count($maps) . '</span>' : '') . '</h2>'
        . '<form method="get" class="tier-hints-limits" action="' . h(url($base)) . '#tier-hints">';
    foreach ($base + ['s' => $sid] as $k => $v) $out .= '<input type="hidden" name="' . h($k) . '" value="' . h((string) $v) . '">';
    $out .= '<label>' . h(t('th_players')) . ' <input type="number" name="tp" min="1" max="1000" value="' . $players . '"></label>'
        . '<label>' . h(t('th_attempts')) . ' <input type="number" name="ta" min="1" max="1000000" value="' . $attempts . '"></label>'
        . '<button type="submit" class="btn small">' . site_icon('search') . h(t('th_show')) . '</button></form>';
    if (!$maps) return $out . '<p class="dim">' . h(t('th_none')) . '</p></section>';
    $out .= '<form method="post" action="' . h(url($base + ['tp' => $players, 'ta' => $attempts])) . '#tier-hints">' . csrf_field()
        . '<input type="hidden" name="hint_apply" value="1"><div class="scroll"><table class="list stack-sm tier-hints-table"><thead><tr><th></th><th>'
        . h(t('map')) . '</th><th>' . h(t('th_now')) . '</th><th>' . h(t('th_hint')) . '</th><th class="num">' . h(t('th_players_col'))
        . '</th><th class="num">' . h(t('th_attempts_col')) . '</th><th class="num">' . h(t('th_finished')) . '</th></tr></thead><tbody>';
    foreach ($maps as $m) {
        $name = (string) $m['map_name'];
        $busy = isset($waiting[strtolower($name)]);
        $share = (int) $m['runs'] > 0 ? fmt_num(100 * (int) $m['finishes'] / (int) $m['runs'], 1) . '%' : '-';
        $out .= '<tr><td>' . ($busy ? '<span class="badge info">' . h(t('th_waiting')) . '</span>'
                : '<input type="checkbox" name="hint[]" value="' . h($name) . '" aria-label="' . h(t('th_pick', $name)) . '">')
            . '</td><td data-label="' . h(t('map')) . '"><a href="' . h(url(['p' => 'map', 'map' => $name])) . '">' . h($name) . '</a></td>'
            . '<td data-label="' . h(t('th_now')) . '">' . (int) $m['tier'] . ' ' . h(tier_name((int) $m['tier'])) . '</td>'
            . '<td data-label="' . h(t('th_hint')) . '"><strong>' . (int) $m['tier_suggested'] . ' ' . h(tier_name((int) $m['tier_suggested'])) . '</strong></td>'
            . '<td class="num" data-label="' . h(t('th_players_col')) . '">' . fmt_num((int) $m['pure_tried']) . '</td>'
            . '<td class="num" data-label="' . h(t('th_attempts_col')) . '">' . fmt_num((int) $m['runs']) . '</td>'
            . '<td class="num" data-label="' . h(t('th_finished')) . '">' . h($share) . '</td></tr>';
    }
    return $out . '</tbody></table></div><div class="actions"><button type="submit" class="btn primary small">' . site_icon('check') . h(t('th_apply'))
        . '</button></div></form></section>';
}

// the ticked maps of the card: each at the difficulty the game suggests now (read again here, never from the form),
// unless a decision of its difficulty already waits
function tier_hints_apply(int $sid): void
{
    [$players, $attempts] = tier_hints_limits();
    $names = array_values(array_unique(array_filter((array) ($_POST['hint'] ?? []), static fn($m): bool => is_string($m) && $m !== '' && mb_strlen($m) <= 64)));
    $sent = 0;
    if ($names) {
        $marks = implode(',', array_fill(0, count($names), '?'));
        $waiting = array_flip(array_map('strtolower', array_column(rows("SELECT map_name FROM zs_climb_decisions WHERE server_id = ? AND run_id = 0
            AND action = 'tier' AND applied_at IS NULL", [$sid]), 'map_name')));
        foreach (rows("SELECT map_name, tier, tier_suggested FROM zs_climb_maps WHERE server_id = ? AND map_name IN ($marks) AND tier_suggested > 0
            AND tier_suggested <> tier", array_merge([$sid], $names)) as $m) {
            if (isset($waiting[strtolower((string) $m['map_name'])])) continue;
            insert_decision(0, 'tier', '', (string) $m['map_name'], (string) (int) $m['tier_suggested']);
            $sent++;
        }
    }
    flash($sent > 0 ? 'ok' : 'warn', t('th_applied', $sent));
    redirect(url(['p' => 'admin', 'a' => 'maps', 'tp' => $players, 'ta' => $attempts]) . '#tier-hints');
}

function admin_save_maps(): void
{
    // 7.14.0 (IDEA-05): "Apply selected" of the difficulty hints
    if (post_str('hint_apply', 1) === '1') tier_hints_apply(server_id());
    // 7.5.0: "Set" of the players' difficulty (the form tier-now): that one decision (lib/social.php)
    $tierNow = post_str('tier_now', 124);
    if ($tierNow !== '') {
        // 7.7.0 (audit WWW-27): "<median shown>:<map>" (a page of before sends the map alone)
        $shown = preg_match('/^([1-6]):(.+)$/sD', $tierNow, $tm) ? (int) $tm[1] : null;
        if ($shown !== null) $tierNow = $tm[2];
        try {
            flash('ok', tier_review_decide(server_id(), $tierNow, true, ['admin', null, admin_name()], $shown));
        } catch (CommunityRefusal $e) {
            flash('bad', $e->getMessage());
        }
        $page = (int) post_str('page', 9);
        redirect(url(['p' => 'admin', 'a' => 'maps', 'q' => post_str('q', 64), 'order'=>get_str('order',320),'page' => $page > 1 ? $page : '']));
    }
    $maps = $_POST['map'] ?? [];
    if (!is_array($maps) || !has_column('zs_climb_decisions', 'map_name')) {
        return;
    }
    $known = [];
    $names = array_values(array_unique(array_filter($maps,static fn($m)=>is_string($m) && $m!=='' && mb_strlen($m)<=64)));
    if (!$names) return;
    $marks = implode(',',array_fill(0,count($names),'?'));
    foreach (rows("SELECT map_name FROM zs_climb_maps WHERE server_id=? AND map_name IN ($marks)",array_merge([server_id()],$names)) as $r) {
        $known[strtolower($r['map_name'])] = $r['map_name'];
    }
    $sent = 0;
    foreach ($maps as $key => $map) {
        if (!is_string($map) || !isset($known[strtolower($map)])) {
            continue;
        }
        $map = $known[strtolower($map)];
        $tier = (int) ($_POST['tier'][$key] ?? -1);
        $kind = (string) ($_POST['kind'][$key] ?? '');
        $min = str_replace(',', '.', trim((string) ($_POST['min'][$key] ?? '')));
        if ($tier >= 0 && $tier <= 6 && $tier !== (int) ($_POST['old_tier'][$key] ?? -1)) {
            insert_decision(0, 'tier', '', $map, (string) $tier);
            $sent++;
        }
        if (in_array($kind, ['normal', 'nade', 'coop', 'broken'], true) && $kind !== (string) ($_POST['old_kind'][$key] ?? '')) {
            insert_decision(0, 'kind', '', $map, $kind);
            // the players who asked for coop hear of it (lib/requests.php)
            if ($kind === 'coop') requests_close_for(server_id(), 'coop', $map, request_actor(), 'd' . (int) db()->lastInsertId());
            $sent++;
        }
        if (preg_match('/^\d{1,5}(\.\d{1,3})?$/', $min) && (int) round((float) $min * 60) !== (int) ($_POST['old_min'][$key] ?? -1)) {
            insert_decision(0, 'mintime', '', $map, $min);
            $sent++;
        }
        // 7.5.0: the mark of a map that gives points
        $ranked = (string) ($_POST['ranked'][$key] ?? '');
        if (in_array($ranked, ['0', '1'], true) && isset($_POST['old_ranked'][$key]) && $ranked !== (string) (int) $_POST['old_ranked'][$key]) {
            insert_decision(0, 'ranked', '', $map, $ranked);
            $sent++;
        }
    }
    flash($sent > 0 ? 'ok' : 'info', $sent > 0 ? t('adm_maps_sent', $sent) : t('adm_maps_nothing'));
    $page = (int) post_str('page', 9);
    redirect(url(['p' => 'admin', 'a' => 'maps', 'q' => post_str('q', 64), 'order'=>get_str('order',320),'page' => $page > 1 ? $page : '']));
}

function admin_history(): void
{
    $sid = server_id();
    page_head(t('adm_history'), 'admin');
    admin_tabs('history');
    // the changes of the map rotation (who added or removed what, and when) have a history of their own: its link in the
    // title row (7.12.4)
    echo page_title('<h1>' . site_icon('history') . h(t('adm_history')) . ' <span class="dim">' . h(server_name()) . '</span></h1>',
        rotation_dir($sid) ? '<a class="btn small" href="'.h(url(['p'=>'admin','a'=>'maplist','s'=>$sid,'history'=>1])).'">'
        .site_icon('maps').' '.h(rot_label('Rotation history','Historia rotacji')).'</a>' : '');
    $total = (int) val('SELECT COUNT(*) FROM zs_climb_decisions WHERE server_id = ?', [$sid]);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $columns=['date'=>'created_at','admin'=>"CASE WHEN admin LIKE 'web:%' THEN SUBSTR(admin,5) ELSE admin END",'action'=>'action',
        'answer'=>"CASE WHEN applied_at IS NULL THEN 0 WHEN result LIKE 'ok%' THEN 1 ELSE 2 END"];
    $order=table_order($columns);
    $params=['p'=>'admin','a'=>'history','order'=>order_param($order)];
    $list = rows('SELECT d.*, ' . server_op_ages_sql('d') . ', (SELECT p.ms FROM zs_climb_runs p WHERE p.server_id=d.server_id AND p.run_id=d.run_id AND p.run_date<=d.created_at) AS target_ms FROM zs_climb_decisions d WHERE server_id = ? ORDER BY '.table_order_sql($order,$columns,'id DESC').' LIMIT ?, ?', [$sid, $off, $per]);
    echo '<section class="card flush">';
    decisions_table($list,$order);
    echo pager($page, $pages, $params) . '</section>';
    page_foot();
}

function decisions_table(array $list,array $order=[]): void
{
    if (!$list) {
        echo '<p class="pad dim">' . h(t('none_yet')) . '</p>';
        return;
    }
    echo '<div class="scroll"><table class="list stack-sm decisions"><thead><tr>';
    foreach (['date','admin','action','target','answer'] as $key)
        echo $key==='target' ? '<th>'.h(t($key)).'</th>' : order_header($key,t($key),$order,['p'=>'admin','a'=>'history']);
    echo '</tr></thead><tbody>';
    foreach ($list as $d) {
        $label=t('run').' #'.(int)$d['run_id'];
        if ($d['action'] === 'policy') {
            require_once __DIR__.'/review_policy.php';
            $target = '<a href="'.h(url(['p'=>'admin','a'=>'rules'])).'">'.h(review_policy_summary((string)$d['value'])).'</a>';
        } elseif ($d['action'] === 'mapsreset') {
            $target = h(t('maps_reset_target'));
        } elseif (in_array($d['action'], SERVER_OP_ACTIONS, true) && $d['action'] !== 'mapreset') {
            $target = h(server_op_target($d));
        } else {
            $target = (int)$d['run_id'] > 0 ? (isset($d['target_ms']) ? run_link((int)$d['run_id'],$label.' · '.fmt_ms($d['target_ms'])) : h($label)) : map_link((string) ($d['map_name'] ?? '')) . (isset($d['value']) && $d['value'] !== null ? ' = '
                . h($d['value']) : '');
        }
        if (in_array($d['action'], SERVER_OP_ACTIONS, true)) {
            // 7.5.0: the operations answer twice (accepted, then done or failed), lib/server_ops.php
            $a = admin_op_answer($d);
            $answer = admin_op_badge($a) . ($a['detail'] !== '' ? ' <span class="small dim">' . h($a['detail']) . '</span>' : '');
        } elseif ($d['applied_at'] === null) {
            $answer = '<span class="badge info">' . h(t('adm_sent')) . '</span>';
        } else {
            $res = (string) $d['result'];
            $detail=preg_replace('/^(ok|refused):\s*/', '', $res);
            if ($d['action']==='wallcheck' && preg_match('/^ok: run #\d+: route checked \[([^\]]*)\]$/D',$res,$match)) {
                $detail=str_contains($match[1],'exploited') ? t('flag_exploited') : t('flag_legit');
            }
            $answer = '<span class="badge ' . (strpos($res, 'ok') === 0 ? 'ok' : 'bad') . '">' . h(strpos($res, 'ok') === 0 ? 'ok' : t('refused'))
                . '</span> <span class="small">' . h($detail) . '</span>';
        }
        echo '<tr><td class="dim nowrap">' . h(fmt_date($d['created_at'])) . '</td><td>' . h(preg_replace('/^web:/', '', (string) $d['admin']))
            . '</td><td class="cell-wide">' . h(decision_label((string) $d['action'])) . ($d['reason'] ? ' <span class="dim small">' . h($d['reason']) . '</span>' : '') . '</td><td class="cell-main">' . $target
            . '</td><td class="cell-wide">' . $answer . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
