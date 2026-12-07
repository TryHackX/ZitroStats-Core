<?php
declare(strict_types=1);

const RUN_ROUTE_ACTIONS = ['tp_on','tp_off','wall_on','wall_off','vel_on','vel_off','spawncheck','routecheck'];

// The first track is the run being reviewed. Other tracks may be comparisons from the same map.
function replay_approval(array $tracks): string
{
    $id=(int)($tracks[0]['run'] ?? 0);
    if (!$id || !is_admin() || !has_table('zs_climb_decisions')) return '';
    $r=row('SELECT status,player_name FROM zs_climb_runs WHERE server_id=? AND run_id=?',[server_id(),$id]);
    if (!$r || $r['status']!=='pending') return '';
    $wait=val('SELECT 1 FROM zs_climb_decisions WHERE server_id=? AND run_id=? AND applied_at IS NULL LIMIT 1',[server_id(),$id]);
    if ($wait) return '<div class="rp-review" role="status">'.h(t('adm_already_sent')).'</div>';
    return '<form class="rp-review" data-replay-review data-error="'.h(t('failed')).'" method="post" action="'
        .h(url(['p'=>'admin','a'=>'replay'])).'">'.csrf_field().'<input type="hidden" name="run" value="'.$id.'">'
        .'<button class="primary ok" type="submit">'.h(t('adm_approve').' #'.$id.' · '.$r['player_name']).'</button>'
        .'<span role="status" aria-live="polite"></span></form>';
}

// A single run can be open in several viewers and in the review panel at once.
function queue_run_decision(int $id,string $action,string $reason,bool $onlyPending=false): array
{
    if (!is_admin()) return [403,t('form_expired')];
    if ($id<1 || !in_array($action,array_merge(['approve','reject','delete','recheck'],RUN_ROUTE_ACTIONS),true)) return [400,t('adm_bad_action')];
    $sid=server_id();
    $lock='zs-review-'.substr(hash('sha256',cfg('db')['name'].'/'.$sid.'/'.$id),0,48);
    if ((int)val('SELECT GET_LOCK(?,2)',[$lock])!==1) return [503,t('failed')];
    try {
        $run=row('SELECT status,decided_at FROM zs_climb_runs WHERE server_id=? AND run_id=?',[$sid,$id]);
        if (!$run) return [404,t('no_run')];
        $status=$run['status'];
        if ($action==='recheck' && ($status!=='approved' || !empty($run['decided_at']))) return [409,t('review_changed')];
        if (($onlyPending && $status!=='pending') || ($action==='approve' && $status==='approved') || ($action==='reject' && $status==='rejected'))
            return [409,t('review_changed')];
        if (val('SELECT 1 FROM zs_climb_decisions WHERE server_id=? AND run_id=? AND applied_at IS NULL LIMIT 1',[$sid,$id]))
            return [409,t('adm_already_sent')];
        insert_decision($id,$action,$reason,null,null);
        return [202,t(in_array($action,RUN_ROUTE_ACTIONS,true) ? 'sent_route_label' : 'adm_sent_'.$action,$id)];
    } finally { val('SELECT RELEASE_LOCK(?)',[$lock]); }
}
