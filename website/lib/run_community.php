<?php
declare(strict_types=1);

require_once __DIR__.'/ratings.php';

function run_views_sql(): string
{
    // All callers alias the run as p. Include its timestamp because IDs can be reused after a reset.
    $game=has_column('zs_climb_runs','game_views') ? 'p.game_views' : '0';
    if (!has_table('zs_web_run_totals')) return $game.' AS views';
    return $game.' + COALESCE((SELECT v.plays FROM zs_web_run_totals v
        WHERE v.server_id=p.server_id AND v.run_id=p.run_id AND v.run_date=p.run_date),0) AS views';
}

// [title, description] of the page of a run, as a pasted link shows them: the time and the map, not the run's number
function run_head(array $r): array
{
    return [t(run_record_now(server_id(),$r) ? 'run_head_record' : 'run_head',fmt_ms($r['ms']),$r['map_name']),
        $r['player_name'].' · '.mode_name($r['climb_mode']).' · '.server_name().' · '.fmt_date($r['run_date'],false)];
}

function community_key(string $scope, string $value): string
{
    return hash_hmac('sha256',$scope.chr(0).$value,rating_key());
}

// The request comes from a page of this website, by what the browser says itself. For what a guest may do without a
// session (and so without the code of a form); a browser without Sec-Fetch-Site names the page's address in Origin.
function same_origin_request(): bool
{
    $site=(string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    if ($site!=='') return $site==='same-origin';
    $origin=preg_replace('~^https?://~i','',(string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    return $origin!=='' && strcasecmp($origin,(string)($_SERVER['HTTP_HOST'] ?? ''))===0;
}

function record_web_play(): void
{
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !same_origin_request()) api_out(403,[]);
    if (!client_rate_ok('runview',60,60)) api_out(429,[]);
    $id=filter_var($_POST['run'] ?? '',FILTER_VALIDATE_INT);
    $date=post_str('date',20);
    if (!$id || $id<1 || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$date) || !has_table('zs_web_run_totals')) api_out(404,[]);
    $actor=player_rating_identity() ?? 'ip:'.client_network();
    $key=community_key('play:'.server_id().':'.$id.':'.$date,$actor);
    $sources=[];
    foreach (['zs_climb_replays','zs_climb_demos'] as $table)
        if (has_table($table)) $sources[]="EXISTS(SELECT 1 FROM $table clip WHERE clip.server_id=p.server_id AND clip.run_id=p.run_id AND clip.bytes>0)";
    if (!$sources) api_out(404,[]);
    $available=implode(' OR ',$sources);
    db()->beginTransaction();
    try {
        $seen=q('INSERT INTO zs_web_run_plays(server_id,run_id,run_date,visitor,last_play)
            SELECT server_id,run_id,run_date,UNHEX(?),UTC_TIMESTAMP() FROM zs_climb_runs p
            WHERE server_id=? AND run_id=? AND run_date=? AND ('.$available.')
            ON DUPLICATE KEY UPDATE last_play=IF(last_play<=UTC_TIMESTAMP()-INTERVAL 30 MINUTE,UTC_TIMESTAMP(),last_play)',
            [$key,server_id(),$id,$date]);
        // PDO uses changed-row counts. A paused or recently replayed run leaves the timestamp unchanged.
        if ($seen->rowCount()>0) q('INSERT INTO zs_web_run_totals(server_id,run_id,run_date,plays)
            VALUES(?,?,?,1) ON DUPLICATE KEY UPDATE plays=plays+1',[server_id(),$id,$date]);
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
    if (random_int(1,64)===1) q('DELETE FROM zs_web_run_plays WHERE last_play < UTC_TIMESTAMP()-INTERVAL 1 DAY ORDER BY last_play LIMIT 256');
    api_out(200,['ok'=>true]);
}

// the mode the admin chose: off, members (signed-in players) or all
function report_mode_chosen(): string
{
    $file=site_state_path('reports.txt');
    $mode=is_file($file) ? trim((string)file_get_contents($file)) : 'members';
    return in_array($mode,['members','all'],true) ? $mode : 'off';
}

// the mode in force: 'all' needs an outside captcha (a robot reads the picture of the site's own code), so
// without one only signed-in players report
function report_mode(): string
{
    $mode=report_mode_chosen();
    return $mode==='all' && !captcha_provider_ready() ? 'members' : $mode;
}

function reports_allowed(): bool
{
    $mode=report_mode();
    return ($mode==='all' || ($mode==='members' && player_rating_identity()!==null)) && has_table('zs_web_run_reports');
}

function local_challenge(string $subject, string $nonce = ''): string
{
    session_need();
    if ($nonce === '') $nonce=bin2hex(random_bytes(12));
    $letters='23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $answer='';
    for ($i=0;$i<6;$i++) $answer.=$letters[random_int(0,strlen($letters)-1)];
    $entries=array_filter($_SESSION['report_challenges'] ?? [],static fn($r)=>$r['until']>=time());
    $entries=array_slice($entries,-15,null,true);
    // half an hour: the code is there from the start of the writing
    $entries[$nonce]=['run'=>$subject,'until'=>time()+1800,'answer'=>$answer];
    $_SESSION['report_challenges']=$entries;
    return $nonce;
}

function report_image(): void
{
    $nonce=get_str('nonce',24);
    $entry=$_SESSION['report_challenges'][$nonce] ?? null;
    $run=get_int('run');
    $map=get_str('map',64);
    if ($entry===null && $run>0 && preg_match('/^[0-9a-f]{24}$/D',$nonce) && reports_allowed() && !captcha_for('report')) {
        $row=row('SELECT run_id, run_date FROM zs_climb_runs WHERE server_id=? AND run_id=?',[server_id(),$run]);
        if ($row!==null) {
            local_challenge(server_id().'@'.run_rating_key($row),$nonce);
            $entry=$_SESSION['report_challenges'][$nonce] ?? null;
        }
    } elseif ($entry===null && $map!=='' && preg_match('/^[0-9a-f]{24}$/D',$nonce) && map_reports_allowed() && !captcha_for('report')) {
        // a map's report (lib/map_reports.php): the code belongs to the name the form was opened with
        local_challenge(map_report_subject($map),$nonce);
        $entry=$_SESSION['report_challenges'][$nonce] ?? null;
    }
    header('Cache-Control: private, no-store');
    if (!$entry || $entry['until']<time() || !function_exists('imagepng')) { http_response_code(404); return; }
    $im=imagecreatetruecolor(166,48);
    imagefill($im,0,0,imagecolorallocate($im,238,241,247));
    $line=imagecolorallocate($im,150,166,181);
    for ($i=0;$i<7;$i++) imageline($im,random_int(0,165),random_int(1,46),random_int(0,165),random_int(1,46),$line);
    $ink=imagecolorallocate($im,25,40,59);
    foreach (str_split($entry['answer']) as $i=>$c) {
        $x=8+$i*25; $y=random_int(7,22);
        imagechar($im,5,$x,$y,$c,$ink);
        imagechar($im,5,$x+1,$y,$c,$ink);
    }
    header('Content-Type: image/png'); imagepng($im);
}

// The words of a report that did not go (a wrong or an old code, the limit, too short) wait in the session: the form of
// the same run or map shows them once more, open ($subject: which one)
function report_keep(string $subject,string $reason,string $kind=''): void
{
    if (session_need()) $_SESSION['report_draft']=['subject'=>$subject,'reason'=>mb_substr($reason,0,1700),'kind'=>$kind,'until'=>time()+1800];
}

function report_kept(string $subject): array
{
    $kept=$_SESSION['report_draft'] ?? null;
    if (!is_array($kept) || ($kept['subject'] ?? '')!==$subject) return ['reason'=>'','kind'=>''];
    if (session_need()) unset($_SESSION['report_draft']);
    return $kept['until']>=time() ? $kept : ['reason'=>'','kind'=>''];
}

// a line break counts for one character, as the field in the browser counts it (it sends two)
function report_reason(): string
{
    return trim(str_replace(["\r\n","\r"],"\n",post_str('reason',1700)));
}

function report_form(array $run,string $nonce): void
{
    if (!reports_allowed()) {
        if (report_mode()==='members' && player_rating_identity()===null)
            echo '<p class="small"><a href="'.h(player_signin_url()).'">'.h(t('report_signin')).'</a></p>';
        return;
    }
    $provider=captcha_for('report');
    if (!$provider && !$nonce) return;
    $kept=report_kept(server_id().'@'.run_rating_key($run));
    // folded under the run: the reason, then at the bottom the limit, the verification and the button (a verification
    // stays valid for minutes only: it comes after the words)
    echo '<details class="card fold-card report-run" id="report"'.($kept['reason']!==''?' open':'').'><summary>'.site_icon('flag').'<strong>'.h(t('report_run')).'</strong>'
        .'<span>'.h(t('report_hint')).'</span></summary><form method="post" class="report-form">'
        .csrf_field().'<input type="hidden" name="report_date" value="'.h($run['run_date']).'">'
        .'<label class="report-reason"><span>'.h(t('report_reason')).'</span><textarea required minlength="5" maxlength="800" rows="4" name="reason"'
        .' placeholder="'.h(t('report_placeholder')).'">'.h($kept['reason']).'</textarea></label>'
        .'<div class="report-foot"><small class="dim">'.site_icon('clock').' '.h(t('report_limit')).'</small><div class="report-verify">';
    if ($provider) echo captcha_widget('report',true);
    else echo '<input type="hidden" name="nonce" value="'.h($nonce).'"><label class="package-code">'.h(t('report_code'))
        .'<span><img width="166" height="48" loading="lazy" alt="'.h(t('report_code')).'" src="'
        .h(url(['p'=>'api','f'=>'reportimg','nonce'=>$nonce,'run'=>(int)$run['run_id']])).'">'
        .'<input required minlength="6" maxlength="6" size="7" autocomplete="off" autocapitalize="characters" spellcheck="false" name="code"></span></label>';
    echo '</div><button class="primary" name="report" value="1">'.site_icon('flag').h(t('report_send')).'</button></div></form></details>';
}

function submit_run_report(array $run): void
{
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !isset($_POST['report'])) return;
    $reason=report_reason();
    $subject=run_rating_key($run);
    $ok=reports_allowed() && csrf_ok() && post_str('report_date',20)===$run['run_date'];
    $message='report_invalid';
    if ($ok && (mb_strlen($reason)<5 || mb_strlen($reason)>800)) {
        $ok=false;
        $message='report_length';
    }
    $verify=$ok;
    if ($ok && captcha_for('report')) $ok=captcha_valid('report');
    elseif ($ok) {
        $nonce=post_str('nonce',24);
        $entry=$_SESSION['report_challenges'][$nonce] ?? [];
        unset($_SESSION['report_challenges'][$nonce]);
        $ok=($entry['until'] ?? 0)>=time() && $entry['run']===server_id().'@'.$subject
            && hash_equals($entry['answer'],strtoupper(post_str('code',8)));
    }
    if ($verify && !$ok) $message='report_code_bad';
    if ($ok) {
        // the network: an IPv6 /64 counts as one sender
        $network=community_key('report-net',client_network());
        $identity=player_rating_identity();
        $actor=$identity===null ? $network : community_key('report-account',$identity);
        $keys=array_unique([$actor,$network]); sort($keys,SORT_STRING);
        db()->beginTransaction();
        try {
            $blocked=false;
            foreach ($keys as $key) {
                q('INSERT INTO zs_web_report_senders(sender) VALUES(UNHEX(?)) ON DUPLICATE KEY UPDATE sender=VALUES(sender)',[$key]);
                $blocked=(bool)val('SELECT banned FROM zs_web_report_senders WHERE sender=UNHEX(?) FOR UPDATE',[$key]) || $blocked;
            }
            // the reports of runs and of maps together, as the form of a map counts them
            $count=report_senders_recent($actor,$network);
            if ($blocked) $message='report_blocked';
            elseif ($count>=3) $message='report_limit';
            elseif (val('SELECT 1 FROM zs_web_run_reports WHERE server_id=? AND run_id=? AND run_date=? AND actor=UNHEX(?)',[server_id(),$run['run_id'],$run['run_date'],$actor])) $message='report_duplicate';
            else {
                $saved=q('INSERT INTO zs_web_run_reports(server_id,run_id,run_date,actor,network,reason,created)
                    SELECT server_id,run_id,run_date,UNHEX(?),UNHEX(?),?,UTC_TIMESTAMP() FROM zs_climb_runs WHERE server_id=? AND run_id=? AND run_date=?',
                    [$actor,$network,$reason,server_id(),$run['run_id'],$run['run_date']]);
                $message=$saved->rowCount() ? 'report_saved' : 'report_invalid';
            }
            db()->commit();
        } catch (Throwable $e) { db()->rollBack(); throw $e; }
    }
    flash($message==='report_saved'?'ok':'warn',t($message,5,800));
    $sent=in_array($message,['report_saved','report_duplicate'],true);
    if (!$sent && $reason!=='') report_keep(server_id().'@'.$subject,$reason);
    redirect(url(['p'=>'run','run'=>$run['run_id']]).($sent?'':'#report'));
}
