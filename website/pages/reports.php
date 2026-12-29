<?php
declare(strict_types=1);

// The reports of runs and of maps (lib/map_reports.php): who may send them, a switch between runs
// and maps with their open reports, the open and answered ones, and the blocks of a sender's account or network.
function admin_reports(): void
{
    require_admin();
    // a server without the climb module has no runs to report: only its maps
    $climb=admin_climb_enabled();
    $kind=get_str('kind',4)==='maps' || !$climb ? 'maps' : 'runs';
    $table=$kind==='maps' ? 'zs_web_map_reports' : 'zs_web_run_reports';
    $page=['p'=>'admin','a'=>'reports','kind'=>$kind==='maps' ? 'maps' : ''];
    $ready=has_table($table);
    $states=['open','resolved','dismissed'];
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $action=post_str('action',12);
        if (!csrf_ok()) flash('bad',t('form_expired'));
        elseif ($action==='mode' && in_array($mode=post_str('mode',8),['members','all','off'],true)) {
            write_site_file('reports.txt',$mode);
            flash('ok',t('report_settings_saved'));
        } elseif (!$ready) flash('bad',t('report_schema'));
        else {
            $id=filter_var($_POST['id'] ?? '',FILTER_VALIDATE_INT);
            $report=row("SELECT id,HEX(actor) actor, HEX(network) network FROM $table WHERE id=? AND server_id=?",[(int)$id,server_id()]);
            if ($report && in_array($action,$states,true)) {
                if ($action==='open') q("UPDATE $table SET status=?,handled_by=NULL,handled_at=NULL WHERE id=? AND server_id=?",
                    [$action,$id,server_id()]);
                else q("UPDATE $table SET status=?,handled_by=?,handled_at=UTC_TIMESTAMP() WHERE id=? AND server_id=?",
                    [$action,admin_name(),$id,server_id()]);
                flash('ok','#'.(int)$id.' · '.t('report_'.$action));
            } elseif ($report && in_array($action,['ban','unban'],true)) {
                $subject=post_str('subject',8);
                if (in_array($subject,['actor','network'],true)) {
                    q('UPDATE zs_web_report_senders SET banned=? WHERE sender=UNHEX(?)',[(int)($action==='ban'),$report[$subject]]);
                    flash('ok',t('report_'.$action.'ned_'.$subject));
                }
            } elseif (!$report) flash('bad',t('report_gone'));
        }
        redirect(url($page+['state'=>get_str('state',12),'page'=>get_int('page',1)]));
    }
    page_head(t('report_queue_title'),'admin'); admin_tabs('reports');
    echo '<h1>'.site_icon('flag').h(t('report_queue_title')).'</h1>';
    echo '<section class="card"><form class="filters" method="post">'.csrf_field().'<label>'.h(t('report_who')).' <select name="mode">';
    $mode=report_mode_chosen();
    foreach (['off','members','all'] as $v) echo '<option value="'.$v.'"'.($mode===$v?' selected':'').'>'.h(t('report_'.$v)).'</option>';
    echo '</select></label><button class="primary" name="action" value="mode">'.site_icon('save').h(t('report_save')).'</button></form>';
    if ($mode==='all' && !captcha_provider_ready()) echo '<p class="note warn">'.h(t('report_all_needs_captcha')).'</p>';
    echo '</section>';
    // runs or maps, each with its open reports
    $open=['runs'=>panel_queues()['run_reports'][server_id()] ?? 0, 'maps'=>panel_queues()['map_reports'][server_id()] ?? 0];
    echo '<nav class="tabs" aria-label="'.h(t('report_queue')).'">';
    foreach (($climb ? ['runs'=>'recent','maps'=>'maps'] : ['maps'=>'maps']) as $k=>$icon) {
        $on=$kind===$k;
        echo '<a class="tab'.($on?' on':'').'"'.($on?' aria-current="page"':'').' href="'.h(url(['p'=>'admin','a'=>'reports','kind'=>$k==='maps' ? 'maps' : ''])).'">'
            .site_icon($icon).h(t('report_kind_'.$k)).'<span class="tab-count'.($open[$k]>0?' warn':'').'">'.fmt_num($open[$k]).'</span></a>';
    }
    echo '</nav>';
    if (!$ready) { echo '<p class="note">'.h(t('report_schema')).'</p>'; page_foot(); return; }
    $state=get_str('state',12);
    if (!in_array($state,$states,true)) $state='open';
    echo '<div class="filters">';
    foreach ($states as $v) echo '<a class="chip'.($state===$v?' on':'').'" href="'.h(url($page+['state'=>$v])).'">'.h(t('report_'.$v)).'</a>';
    echo '</div>';
    $args=[server_id(),$state];
    $total=(int)val("SELECT COUNT(*) FROM $table WHERE server_id=? AND status=?",$args);
    [$off,$pages,$n,$per]=paging($total,get_int('page',1),20);
    $reports=$kind==='maps'
        ? rows('SELECT r.*,a.banned actor_ban,b.banned net_ban
            FROM zs_web_map_reports r JOIN zs_web_report_senders a ON a.sender=r.actor JOIN zs_web_report_senders b ON b.sender=r.network
            WHERE r.server_id=? AND r.status=? ORDER BY r.id DESC LIMIT ?,?',array_merge($args,[$off,$per]))
        : rows('SELECT r.*,p.player_name,p.map_name,a.banned actor_ban,b.banned net_ban
            FROM zs_web_run_reports r JOIN zs_web_report_senders a ON a.sender=r.actor JOIN zs_web_report_senders b ON b.sender=r.network
            LEFT JOIN zs_climb_runs p ON p.server_id=r.server_id AND p.run_id=r.run_id AND p.run_date=r.run_date
            WHERE r.server_id=? AND r.status=? ORDER BY r.id DESC LIMIT ?,?',array_merge($args,[$off,$per]));
    // the open reports of the listed maps, so a map reported many times shows it
    $mapOpen=[];
    if ($kind==='maps' && $reports) {
        $names=array_values(array_unique(array_column($reports,'map_name')));
        foreach (rows("SELECT map_name,COUNT(*) n FROM zs_web_map_reports WHERE server_id=? AND status='open' AND map_name IN ("
            .implode(',',array_fill(0,count($names),'?')).') GROUP BY map_name',array_merge([server_id()],$names)) as $c) {
            $mapOpen[mb_strtolower($c['map_name'])]=(int)$c['n'];
        }
    }
    if (!$reports) echo '<p class="dim">'.h(t('none_yet')).'</p>';
    foreach ($reports as $r) {
        if ($kind==='maps') {
            $title='<a href="'.h(url(['p'=>'map','map'=>$r['map_name']])).'">#'.(int)$r['id'].' · '.h($r['map_name']).'</a>';
            $badge='<span class="badge warn">'.h(map_report_kind_label($r['kind'])).'</span>';
            $others=$mapOpen[mb_strtolower($r['map_name'])] ?? 0;
            $more=$others>1 ? '<span class="dim">'.h(t('map_report_others',fmt_num($others))).'</span>' : '';
            // a map reported for leaving the rotation: an admin takes it out from here while it is still in it
            // (a form of its own among the actions, not in the paragraph of the details)
            $act=$r['kind']==='rotation' && $r['status']==='open' && is_admin() && rotation_has(server_id(),(string)$r['map_name'])
                ? map_rotation_action(server_id(),(string)$r['map_name'],true) : '';
        } else {
            $label='#'.(int)$r['id'].' · Run #'.(int)$r['run_id'];
            $title=$r['player_name']!==null ? '<a href="'.h(url(['p'=>'run','run'=>$r['run_id']])).'">'.h($label.' · '.$r['player_name'].' · '.$r['map_name']).'</a>' : h($label);
            $badge=''; $more=''; $act='';
        }
        echo '<article class="card report-card"><header class="report-card-head"><h2>'.$title.'</h2>'.$badge.'</header>'
            .'<p class="report-meta"><span>'.site_icon('clock').' '.h(fmt_date($r['created'].' UTC')).'</span>'.$more.'</p>'
            .'<p class="report-text">'.nl2br(h($r['reason'])).'</p>';
        if ($r['handled_at']) echo '<p class="report-meta dim">'.h($r['handled_by'].' · '.fmt_date($r['handled_at'].' UTC')).'</p>';
        $fields=csrf_field().'<input type="hidden" name="id" value="'.(int)$r['id'].'">';
        echo '<div class="report-actions">'.$act.'<form method="post">'.$fields;
        foreach ($states as $v) if ($v!==$state) echo '<button name="action" value="'.$v.'"'.($v==='resolved'?' class="primary"':'').'>'
            .site_icon($v==='open'?'reset':($v==='resolved'?'check':'reject')).h(t('report_action_'.$v)).'</button>';
        echo '</form>';
        foreach (['actor'=>'actor_ban','network'=>'net_ban'] as $who=>$field) {
            if ($who==='network' && $r['actor']===$r['network']) continue;
            $action=$r[$field]?'unban':'ban';
            $label=$who==='actor' && $r['actor']===$r['network']?'network':$who;
            echo '<form method="post">'.$fields.'<input type="hidden" name="subject" value="'.$who.'">'
                .'<button class="ghost" name="action" value="'.$action.'">'.site_icon($action==='ban'?'ban':'unlock').h(t('report_'.$action.'_'.$label)).'</button></form>';
        }
        echo '</div></article>';
    }
    echo pager($n,$pages,$page+['state'=>$state]); page_foot();
}
