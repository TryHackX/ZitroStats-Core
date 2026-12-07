<?php
declare(strict_types=1);

// Each installation keeps a private key. Hashes are scoped to one server and one
// subject, so the ratings table cannot link a visitor's opinions across pages.
function rating_key(): string
{
    static $cached;
    if ($cached !== null) return $cached;
    $file = site_state_path('rating-key.php');
    if (!is_file($file)) {
        $lock = fopen(site_state_path('rating-key.lock'), 'c');
        if (!$lock) throw new RuntimeException('Cannot open rating key lock');
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock rating key');
            clearstatcache(true, $file);
            if (!is_file($file)) write_site_file('rating-key.php', "<?php\nreturn '" . bin2hex(random_bytes(32)) . "';\n");
        } finally { fclose($lock); }
    }
    $key = require $file;
    if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) throw new RuntimeException('Invalid rating key');
    return $cached = hex2bin($key);
}

function rating_account_hash(string $identity, int $sid, string $kind, string $target): string
{
    // Keep legacy anonymous votes in aggregates. They have no verified account owner.
    return hash_hmac('sha256',"account-v1\0".$sid."\0".$kind."\0".$target."\0".$identity,rating_key());
}

function rating_map_votes(int $sid, array $mapNames): array
{
    return rating_map_votes_by_server([$sid=>$mapNames])[$sid] ?? [];
}

function rating_map_votes_by_server(array $mapsByServer): array
{
    $identity=player_rating_identity();
    if ($identity===null || !$mapsByServer || !has_table('zs_web_ratings') || !is_file(site_state_path('rating-key.php'))) return [];
    $keys=[];
    $args=[];
    foreach ($mapsByServer as $sid=>$mapNames) {
        $names=array_unique(array_map(static fn($name)=>mb_strtolower($name,'UTF-8'),$mapNames));
        foreach ($names as $name) {
            $keys[]="(?,'map',?,UNHEX(?))";
            array_push($args,$sid,$name,rating_account_hash($identity,$sid,'map',$name));
        }
    }
    if (!$keys) return [];
    $votes=[];
    $query='SELECT server_id,target,score FROM zs_web_ratings WHERE (server_id,kind,target,voter) IN ('.implode(',',$keys).')';
    foreach (rows($query,$args) as $r) $votes[(int)$r['server_id']][$r['target']]=(int)$r['score'];
    // the account's own ratings since 7.1.0, held ones too (zs_web_ratings has only the counted ones)
    if (community_ready()) {
        $targets=[];
        foreach ($mapsByServer as $sid=>$mapNames) $targets[$sid]=array_map(static fn($name)=>mb_strtolower($name,'UTF-8'),$mapNames);
        foreach (community_own_scores('map',$targets) as $sid=>$scores) foreach ($scores as $target=>$score) $votes[$sid][$target]=$score;
    }
    return $votes;
}

function run_rating_key(array $r): string
{
    // IDs can start over after a game database reset.
    return $r['run_id'].'@'.$r['run_date'];
}

function rating_tile(string $widget,string $label): string
{
    return $widget==='' ? '' : '<div class="tile map-rating-tile"><div class="tl">'.h(t($label)).'</div>'.$widget.'</div>';
}

// Query only the visible page, including the run timestamp to survive ID reuse.
function run_list_scores(array $list): array
{
    if (!$list || !has_table('zs_web_ratings')) return [];
    $groups=[]; $out=[];
    foreach ($list as $r) $groups[(int)($r['server_id'] ?? server_id())][run_rating_key($r)]=true;
    $identity=player_rating_identity();
    foreach ($groups as $sid=>$targets) {
        $targets=array_keys($targets);
        $args=[$sid,...$targets];
        $marks=implode(',',array_fill(0,count($targets),'?'));
        foreach (rows("SELECT target,COUNT(*) n,AVG(score) mean FROM zs_web_ratings
            WHERE server_id=? AND kind='run' AND target IN ($marks) GROUP BY target",$args) as $v)
            $out[$sid][$v['target']]=[(int)$v['n'],(float)$v['mean'],null];
        if ($identity===null || !isset($out[$sid])) continue;
        $pairs=[]; $args=[$sid];
        foreach (array_keys($out[$sid]) as $key) {
            $pairs[]='(?,UNHEX(?))';
            array_push($args,$key,rating_account_hash($identity,$sid,'run',$key));
        }
        foreach (rows("SELECT target,score FROM zs_web_ratings WHERE server_id=? AND kind='run'
            AND (target,voter) IN (".implode(',',$pairs).')',$args) as $v)
            $out[$sid][$v['target']][2]=(int)$v['score'];
    }
    if ($identity!==null && community_ready()) {
        foreach (community_own_scores('run',array_map('array_keys',$groups)) as $sid=>$scores) {
            foreach ($scores as $target=>$score) {
                $out[$sid][$target]=$out[$sid][$target] ?? [0,null,null];
                $out[$sid][$target][2]=$score;
            }
        }
    }
    return $out;
}

function run_list_stars(array $r,array $ratings): string
{
    $sid=(int)($r['server_id'] ?? server_id());
    [$n,$mean,$mine]=$ratings[$sid][run_rating_key($r)] ?? [0,null,null];
    return rating_table_stars($n,$mean,url(['s'=>$sid,'p'=>'run','run'=>$r['run_id']]).'#rating',$mine);
}

function rating_value(float $stars, int $places = 1): string
{
    return number_format($stars,$places,lang()==='pl' ? ',' : '.','');
}

function rating_stars(float $steps): string
{
    $stars = '';
    for ($i=1; $i<=5; $i++) {
        $fill=min(1,max(0,$steps/2 - ($i-1)));
        $glyph=site_icon('star');
        $stars.='<span class="score-star fill-'.(int)round(2*$fill).'" data-cut="'.(int)round(100*(1-$fill)).'">'.$glyph.$glyph.'</span>';
    }
    return '<span class="score-stars" aria-hidden="true">'.$stars.'</span>';
}

function rating_average(int $count, float $steps): string
{
    return $count ? t('stars_average',rating_value($steps/2,2)) : t('stars_empty');
}

function rating_tip(string $text, ?int $mine=null, string $id=''): string
{
    return '<span class="score-tip" role="tooltip"'.($id!==''?' id="'.h($id).'"':'').'>'.h($text)
        .($mine ? rating_stars($mine) : '').'</span>';
}

function rating_table_stars(int $count, ?float $meanSteps, string $mapUrl, ?int $mySteps=null): string
{
    $mean=$meanSteps ?? 0;
    $label=rating_average($count,$mean).' · '.t('stars_votes',$count);
    $tag=$mapUrl===''?'span':'a';
    $attr=$mapUrl===''?' tabindex="0"':' href="'.h($mapUrl).'"';
    $tip=$mySteps ? t('stars_yours',rating_value($mySteps/2)) : $label;
    return '<'.$tag.$attr.' class="table-score" aria-label="'.h($mySteps ? $label.'. '.$tip : $label).'">'.rating_stars($mean)
        .'<small>'.h(t('stars_votes',$count)).'</small>'
        .rating_tip($tip,$mySteps).'</'.$tag.'>';
}

function rating_widget(string $kind, string $target, array $page, string $box = ''): string
{
    if (!has_table('zs_web_ratings')) return '';
    // a second widget of the page (the preview's) has its own ids: $box is a short word of letters
    if (!preg_match('/^[a-z]{0,8}$/D', $box)) $box = '';
    $sfx = $box === '' ? '' : '-' . $box;
    if ($kind==='map') $target=mb_strtolower($target,'UTF-8');
    $identity=player_rating_identity();
    $voter=$identity!==null && is_file(site_state_path('rating-key.php')) ? rating_account_hash($identity,server_id(),$kind,$target) : null;
    $row=row('SELECT COUNT(*) AS n,AVG(score) AS mean,MAX(CASE WHEN voter=UNHEX(?) THEN score END) AS mine
        FROM zs_web_ratings WHERE server_id=? AND kind=? AND target=?',[$voter,server_id(),$kind,$target]);
    $n=(int)$row['n'];
    $mean=(float)$row['mean'];
    $mine=(int)$row['mine'];
    // since 7.1.0 the account's own row says the state (a held rating is not among the counted ones)
    $state='';
    $closed=community_ready() && !community_set($kind==='run' ? 'rate_runs' : 'rate_maps');
    if ($identity!==null && community_ready()) {
        $own=community_own_rating($kind,$target);
        if ($own!==null) { $mine=(int)$own['score']; $state=(string)$own['state']; }
    }
    $label=t($kind==='run' ? 'stars_run' : 'stars_map');
    $average=rating_average($n,$mean);
    $tipText=$state==='hidden' ? t('rate_hidden') : ($mine ? t('stars_yours',rating_value($mine/2)).($state==='held' ? ' · '.t('rate_held_short') : '')
        : t($closed ? 'rate_disabled' : ($identity===null ? 'stars_signin' : ($n ? 'stars_unset' : 'stars_first'))));
    $tip=rating_tip($tipText,$mine,'own-rating'.$sfx);
    $visual=rating_stars($mean);
    $count='<small class="rating-count">'.h(t('stars_votes',$n)).'</small>';
    if ($identity===null) {
        $body='<a class="rating-signin" href="'.h(player_signin_url()).'" aria-label="'.h($label.'. '.$average.'. '.$tipText).'"
            aria-describedby="own-rating'.$sfx.'">'.$visual.$count.'</a>'.$tip;
    } elseif ($state==='hidden' || $closed) {
        $body='<div class="rating-strip">'.$visual.'</div><div class="rating-caption">'.$count
            .($state==='hidden' ? ' <span class="badge bad">'.h(t('state_hidden')).'</span>' : '').'</div>'.$tip;
    } else {
        $buttons='';
        for ($value=1;$value<=10;$value++) {
            $buttons.='<button type="submit" name="score" value="'.$value.'" aria-label="'.h(t('stars_choice',rating_value($value/2))).'"
                aria-pressed="'.($value===$mine?'true':'false').'"></button>';
        }
        $body='<form class="score-form" method="post" data-error="'.h(t('failed')).'" action="'.h(url($page)).'">'.csrf_field()
            .'<input type="hidden" name="rating_vote" value="1">'.($box !== '' ? '<input type="hidden" name="rating_box" value="'.$box.'">' : '')
            .'<div class="rating-strip">'.$visual
            .'<div class="rating-halves" role="group" aria-label="'.h($label.'. '.$average).'" aria-describedby="own-rating'.$sfx.'">'.$buttons.'</div></div>'
            .'<div class="rating-caption"><button type="button" class="rating-count" aria-expanded="false" aria-controls="own-rating'.$sfx.'">'.$count.'</button>'
            // a held rating waits for the moderation: its score may change, but it cannot be withdrawn
            .($mine && $state!=='held' ? '<button type="submit" class="rating-remove" name="op" value="remove" title="'.h(t('stars_remove')).'" aria-label="'.h(t('stars_remove')).'">×</button>' : '')
            .($state==='held' ? '<span class="badge warn rating-held" title="'.h(t('rate_held')).'">'.h(t('state_held')).'</span>' : '')
            .'</div></form>'.$tip;
    }
    return '<div class="rating-wrap" id="rating'.$sfx.'" data-mean="'.h((string)$mean).'"><div class="community-rating">'.$body
        .'</div><span class="rating-status" role="status"></span></div>';
}

// The page resolves the actual public run or map before accepting its vote.
function rating_post(string $kind, string $target, array $page, string $name = '', string $map = ''): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['rating_vote'])) return;
    if ($name==='') $name=$target;
    if ($map==='' && $kind==='map') $map=$target;
    if ($kind==='map') $target=mb_strtolower($target,'UTF-8');
    $notice=null;
    $retry=0;
    $ajax = ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
    $status = 200;
    $op = $_POST['op'] ?? 'save';
    $score = $_POST['score'] ?? '';
    $identity=player_rating_identity();
    if ($identity===null) { $status=401; $message=t('stars_signin'); }
    elseif (!csrf_ok()) { $status=403; $message=t('form_expired'); }
    elseif (!has_table('zs_web_ratings')) { $status=503; $message=t('failed'); }
    elseif ($op!=='remove' && ($op!=='save' || !is_string($score) || !preg_match('/^(?:[1-9]|10)$/D',$score))) {
        $status=422; $message=t('stars_pick');
    } elseif (community_ready()) {
        // 7.1.0: the rating belongs to the account, with its limits, state and moderation (lib/community.php)
        try {
            $result=community_rate($kind,$target,$op==='remove' ? null : (int)$score,$name,$map);
            $message=$result['message'];
            $notice=$result['notice'];
        } catch (CommunityRefusal $e) {
            $status=$e->status;
            $message=$e->getMessage();
            $retry=$e->retry;
        }
    } else {
        $args = [server_id(),$kind,$target,rating_account_hash($identity,server_id(),$kind,$target)];
        if ($op==='remove') {
            q('DELETE FROM zs_web_ratings WHERE server_id=? AND kind=? AND target=? AND voter=UNHEX(?)',$args);
            $message=t('stars_removed');
        } else {
            $args[]=(int)$score;
            q('INSERT INTO zs_web_ratings (server_id,kind,target,voter,score) VALUES (?,?,?,UNHEX(?),?)
                ON DUPLICATE KEY UPDATE score=VALUES(score)',$args);
            $message=t('stars_saved');
        }
    }
    if ($retry>0) header('Retry-After: '.$retry);
    if ($ajax) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $box = is_string($_POST['rating_box'] ?? null) && preg_match('/^[a-z]{1,8}$/D', $_POST['rating_box']) ? $_POST['rating_box'] : '';
        echo json_encode(['message'=>$message,'notice'=>$notice,'html'=>in_array($status,[200,401],true) ? rating_widget($kind,$target,$page,$box) : null],JSON_THROW_ON_ERROR);
        exit;
    }
    flash($status===200 ? 'ok' : 'bad',$message);
    if ($notice!==null) flash('ok',$notice);
    redirect(url($page).'#rating');
}
