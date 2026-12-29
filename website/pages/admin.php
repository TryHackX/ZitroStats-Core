<?php
// The admin panel: the sign-in, which page opens (page_admin), the runs that wait, a run to decide, the history of the
// decisions; the other pages have files of their own. Every decision is a row of zs_climb_decisions: the library applies
// it within a pass of the copy ([MySQL] MirrorIntervalSeconds) and writes its answer into the row.
declare(strict_types=1);

require_once __DIR__ . '/run.php';
require_once __DIR__ . '/admin_maps.php';
require_once __DIR__ . '/admin_servers.php';
require_once __DIR__ . '/admin_security.php';

// the pages of AntiFake (pages/antifake.php)
const AF_ADMIN_PAGES = ['af', 'afplayers', 'afaccount', 'afpair', 'afmulti', 'afactivity', 'afsettings', 'afsystem'];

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
    // after a refusal the name stays, only the password is asked for again
    $typed = post_str('name', 64);
    echo '<form method="post" class="form auth-form" action="' . h(url(['p' => 'login'])) . '">' . csrf_field()
        . '<label>' . h(t('name')) . '<input name="name" autocomplete="username" required maxlength="64" value="' . h($typed) . '"></label>'
        . '<label>' . h(t('password')) . '<input name="pass" type="password" autocomplete="current-password" required' . ($typed !== '' ? ' autofocus' : '') . '></label>'
        . captcha_widget('admin').'<button type="submit" class="primary">' . site_icon('unlock') . h(t('log_in')) . '</button></form></section>';
    if ($challenge=captcha_for('admin')) echo '<script defer src="'.h(CAPTCHA_PROVIDERS[$challenge['provider']][3]).'"></script>';
    page_foot();
}

function page_logout(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && csrf_ok()) {
        // the button of the panel's menu logs the admin out alone; the one of the footer everything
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
    // the map packages of the players on a page of their own (the same decisions as on the rotation's page)
    if (get_str('a',12)==='submissions') { require_once __DIR__.'/maplist.php'; rotation_admin(true); return; }
    if (get_str('a',12) === 'icons') { require_once __DIR__.'/appearance.php'; admin_icons(); return; }
    if (get_str('a',12) === 'music') { require_once __DIR__.'/music.php'; admin_music(); return; }
    if (get_str('a',12) === 'sounds') { require_once __DIR__.'/sounds.php'; admin_sounds(); return; }
    if (get_str('a',12) === 'settings') { require_once __DIR__.'/settings.php'; admin_settings(); return; }
    // the e-mails of the website and of the game (pages/mail.php)
    if (get_str('a',12) === 'mail') { require_once __DIR__.'/mail.php'; admin_mail(); return; }
    // the state of the parts of the system on one page (pages/system.php)
    if (get_str('a',12) === 'system') { require_once __DIR__.'/system.php'; admin_system(); return; }
    if (get_str('a',12) === 'community') { require_once __DIR__.'/community_admin.php'; admin_community(); return; }
    if (get_str('a',12)==='reports') { require_once __DIR__.'/reports.php'; admin_reports(); return; }
    // the accounts of the game somebody took over or cannot open (/stolen)
    if (get_str('a',12)==='lost') { require_once __DIR__.'/account_reports.php'; admin_account_reports(); return; }
    if (get_str('a',12) === 'security') { admin_security(); return; }
    if (get_str('a',12) === 'mapreset') { admin_map_reset(); return; }
    // Server data (resets, seasons, backups) and Game settings (lib/server_ops.php, lib/game_settings.php)
    if (get_str('a',12) === 'data') { admin_data(); return; }
    if (get_str('a',12) === 'serverop') { admin_server_op(); return; }
    if (get_str('a',12) === 'gamesettings') { admin_game_settings(); return; }
    // the points of one map (from its page) or of many (Admin → Maps), lib/climb_points.php
    if (get_str('a',12) === 'ranked' || get_str('a',12) === 'rankedbulk') { admin_climb_ranked(get_str('a',12) === 'rankedbulk'); return; }
    if (get_str('a',12) === 'servers') {
        admin_servers();
        return;
    }
    if (!admin_climb_enabled()) { redirect(url(['p'=>'admin','a'=>panel_home()])); }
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

// the decisions the server has not answered yet, by run (and by map)
function waiting_decisions(): array
{
    $out = [];
    foreach (rows('SELECT * FROM zs_climb_decisions WHERE server_id = ? AND applied_at IS NULL ORDER BY id', [server_id()]) as $d) {
        // the operations of Server data wait in their own list there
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
    // the replay without grenades, kits and flags (the server demo still on its way)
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
    $bits = visible_run_flags((int) $r['flag_bits'], $r['status']);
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
    echo run_review_reasons($bits);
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
    // the marks of the route belong to the look at the run; after a verdict the admin chose where to go (a=rules)
    if (($code === 202 || $code === 409) && (in_array($action, RUN_ROUTE_ACTIONS, true) || review_after() === 'run')) {
        redirect(url(['p'=>'admin','a'=>'run','run'=>$run]) . '#run-decision');
    }
}

// the words of a decision's action, the same in the waiting panel and the history
function decision_label(string $action): string
{
    if (in_array($action, RUN_ROUTE_ACTIONS, true)) return t($action);
    return match ($action) {
        'approve','reject','recheck','delete' => t('adm_' . $action),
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

function admin_history(): void
{
    $sid = server_id();
    page_head(t('adm_history'), 'admin');
    admin_tabs('history');
    // the changes of the map rotation (who added or removed what, and when) have a history of their own: its link in the
    // title row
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
            // the operations answer twice (accepted, then done or failed), lib/server_ops.php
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
