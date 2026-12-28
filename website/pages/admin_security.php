<?php
// The panel's page of the sign-ins (a=security): the captcha, the limits of the tries, the blocked addresses, the log. Loaded by
// pages/admin.php.
declare(strict_types=1);

function admin_security(): void
{
    $target=['p'=>'admin','a'=>'security'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) flash('bad',t('form_expired'));
        // every change here asks the password again (and the captcha when one is asked): the protection
        // against guessing cannot be loosened, nor an address unblocked, from a computer left signed in
        elseif (($why = admin_reauth(true)) !== '') flash('bad',$why);
        else {
            try {
                if (post_str('action',10) === 'captcha') {
                    captcha_save();
                    flash('ok',t('captcha_saved'));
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
