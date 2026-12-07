<?php
declare(strict_types=1);

function admin_reports(): void
{
    require_admin();
    $page=['p'=>'admin','a'=>'reports'];
    $ready=has_table('zs_web_run_reports');
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $action=post_str('action',12);
        if (!$ready) flash('bad',t('report_schema'));
        elseif (!csrf_ok()) flash('bad',t('form_expired'));
        elseif ($action==='mode' && in_array($mode=post_str('mode',8),['members','all','off'],true)) {
            write_site_file('reports.txt',$mode);
            flash('ok',t('report_settings_saved'));
        } else {
            $id=filter_var($_POST['id'] ?? '',FILTER_VALIDATE_INT);
            $report=row('SELECT id,HEX(actor) actor, HEX(network) network FROM zs_web_run_reports WHERE id=? AND server_id=?',[(int)$id,server_id()]);
            if ($report && in_array($action,['resolved','dismissed','open'],true)) {
                if ($action==='open') q('UPDATE zs_web_run_reports SET status=?,handled_by=NULL,handled_at=NULL WHERE id=? AND server_id=?',
                    [$action,$id,server_id()]);
                else q('UPDATE zs_web_run_reports SET status=?,handled_by=?,handled_at=UTC_TIMESTAMP() WHERE id=? AND server_id=?',
                    [$action,admin_name(),$id,server_id()]);
                flash('ok','#'.(int)$id.' · '.t('report_'.$action));
            } elseif ($report && in_array($action,['ban','unban'],true)) {
                $subject=post_str('subject',8);
                if (in_array($subject,['actor','network'],true))
                    q('UPDATE zs_web_report_senders SET banned=? WHERE sender=UNHEX(?)',[(int)($action==='ban'),$report[$subject]]);
            }
        }
        redirect(url($page+['state'=>get_str('state',12),'page'=>get_int('page',1)]));
    }
    page_head(t('report_queue'),'admin'); admin_tabs('reports');
    echo '<h1>'.site_icon('flag').h(t('report_queue')).'</h1>';
    if (!$ready) { echo '<p class="note">'.h(t('report_schema')).'</p>'; page_foot(); return; }
    echo '<section class="card"><form class="filters" method="post">'.csrf_field().'<label>'.h(t('report_who')).' <select name="mode">';
    $mode=report_mode_chosen();
    foreach (['off','members','all'] as $v) echo '<option value="'.$v.'"'.($mode===$v?' selected':'').'>'.h(t('report_'.$v)).'</option>';
    echo '</select></label><button name="action" value="mode">'.site_icon('save').h(t('report_save')).'</button></form>';
    if ($mode==='all' && !captcha_provider_ready()) echo '<p class="note warn">'.h(t('report_all_needs_captcha')).'</p>';
    echo '</section>';
    $states=['open','resolved','dismissed']; $state=get_str('state',12);
    if (!in_array($state,$states,true)) $state='open';
    echo '<div class="filters">';
    foreach ($states as $v) echo '<a class="chip'.($state===$v?' on':'').'" href="'.h(url($page+['state'=>$v])).'">'.h(t('report_'.$v)).'</a>';
    echo '</div>';
    $args=[server_id(),$state];
    $total=(int)val('SELECT COUNT(*) FROM zs_web_run_reports WHERE server_id=? AND status=?',$args);
    [$off,$pages,$n,$per]=paging($total,get_int('page',1),20);
    $reports=rows('SELECT r.*,p.player_name,p.map_name,a.banned actor_ban,b.banned net_ban
        FROM zs_web_run_reports r JOIN zs_web_report_senders a ON a.sender=r.actor JOIN zs_web_report_senders b ON b.sender=r.network
        LEFT JOIN zs_climb_runs p ON p.server_id=r.server_id AND p.run_id=r.run_id AND p.run_date=r.run_date
        WHERE r.server_id=? AND r.status=? ORDER BY r.id DESC LIMIT ?,?',array_merge($args,[$off,$per]));
    if (!$reports) echo '<p class="dim">'.h(t('none_yet')).'</p>';
    foreach ($reports as $r) {
        $title='#'.(int)$r['id'].' · Run #'.(int)$r['run_id'];
        echo '<article class="card"><h2>'.($r['player_name']!==null ? '<a href="'.h(url(['p'=>'run','run'=>$r['run_id']])).'">'.h($title.' · '.$r['player_name'].' · '.$r['map_name']).'</a>' : h($title)).'</h2>'
            .'<small>'.h(fmt_date($r['created'].' UTC')).'</small><p class="report-reason">'.nl2br(h($r['reason'])).'</p>';
        if ($r['handled_at']) echo '<p class="dim">'.h($r['handled_by'].' · '.fmt_date($r['handled_at'].' UTC')).'</p>';
        $fields=csrf_field().'<input type="hidden" name="id" value="'.(int)$r['id'].'">';
        echo '<form method="post" class="filters">'.$fields;
        foreach ($states as $v) if ($v!==$state) echo '<button name="action" value="'.$v.'">'.h(t('report_action_'.$v)).'</button>';
        echo '</form>';
        foreach (['actor'=>'actor_ban','network'=>'net_ban'] as $kind=>$field) {
            if ($kind==='network' && $r['actor']===$r['network']) continue;
            $action=$r[$field]?'unban':'ban';
            $label=$kind==='actor' && $r['actor']===$r['network']?'network':$kind;
            echo '<form method="post" class="filters">'.$fields.'<input type="hidden" name="subject" value="'.$kind.'">'
                .'<button name="action" value="'.$action.'">'.site_icon($action==='ban'?'ban':'unlock').h(t('report_'.$action.'_'.$label)).'</button></form>';
        }
        echo '</article>';
    }
    echo pager($n,$pages,$page+['state'=>$state]); page_foot();
}
