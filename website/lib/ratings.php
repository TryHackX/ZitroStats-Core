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
    return rating_list_widget('run',run_rating_key($r),$sid,$n,$mean,$mine,['p'=>'run','run'=>(int)$r['run_id']],
        ($r['map_name'] ?? '').(isset($r['player_name']) ? ' · '.$r['player_name'] : ''));
}

function rating_value(float $stars, int $places = 1): string
{
    return number_format($stars,$places,lang()==='pl' ? ',' : '.','');
}

// 7.5.2: a star of the ratings is a shape of its own (one <symbol> of the page, rating_star_defs), not the star of the
// icon font: the font's glyph is fitted to the pixels of each size apart (from 0.7 px above to 2.7 px below the middle of
// its box), so no shift kept it level with the number beside it; the shape always fills the middle of its box
function rating_stars(float $steps): string
{
    $stars = '';
    // width and height: the size of a star should the style sheet not load (the style sheet sets it in em)
    $glyph = '<svg class="star-shape" width="18" height="16" focusable="false"><use href="#zs-star"/></svg>';
    for ($i=1; $i<=5; $i++) {
        $fill=min(1,max(0,$steps/2 - ($i-1)));
        $stars.='<span class="score-star fill-'.(int)round(2*$fill).'" data-cut="'.(int)round(100*(1-$fill)).'">'.$glyph.$glyph.'</span>';
    }
    return '<span class="score-stars" aria-hidden="true">'.$stars.'</span>';
}

// the star of rating_stars, once at the top of every page (the star of Font Awesome Free, CC BY 4.0, as its font)
function rating_star_defs(): string
{
    return '<svg class="svg-defs" width="0" height="0" aria-hidden="true" focusable="false"><symbol id="zs-star" viewBox="0 0 576 512">'
        . '<path d="M316.9 18C311.6 7 300.4 0 288.1 0s-23.4 7-28.8 18L195 150.3 51.4 171.5c-12 1.8-22 10.2-25.7 21.7s-.7 24.2 7.9 32.7'
        . 'L137.8 329 113.2 474.7c-2 12 3 24.2 12.9 31.3s23 8 33.8 2.3l128.3-68.5 128.3 68.5c10.8 5.7 23.9 4.9 33.8-2.3s14.9-19.3 12.9-31.3'
        . 'L438.5 329 542.7 225.9c8.6-8.5 11.7-21.2 7.9-32.7s-13.7-19.9-25.7-21.7L381.2 150.3 316.9 18z"/></symbol></svg>';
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

function rating_widget(string $kind, string $target, array $page, string $box = '', string $title = ''): string
{
    if (!has_table('zs_web_ratings')) return '';
    // 7.5.0: a list's and a player's ratings are the members' ones alone (lib/social.php)
    if (!rating_shared($kind)) {
        if (!in_array($kind, RATING_KINDS, true) || !social_ready('kinds')) return '';
        if (!preg_match('/^[a-z][a-z0-9]{0,11}$/D', $box)) $box = '';
        $row = row("SELECT COUNT(*) AS n, AVG(score) AS mean FROM zs_web_member_ratings WHERE server_id=? AND kind=? AND target=? AND state='counted'",
            [server_id(), $kind, $target]);
        $own = community_own_rating($kind, $target);
        // a list or a profile of the member's own: its average, without the stars to click
        $viewer = community_viewer();
        $closed = !rating_kind_open($kind, server_id());
        $why = !$closed && $viewer !== null && rating_kind_own($viewer, $kind, server_id(), $target) ? t($kind === 'list' ? 'rate_own_list' : 'rate_own_player') : '';
        return rating_form_html($kind, (int) $row['n'], (float) $row['mean'], (int) ($own['score'] ?? 0), (string) ($own['state'] ?? ''),
            $closed || $why !== '', $viewer !== null, url($page), $box, $title, RATING_LEAST[$kind], $why);
    }
    // a second widget of the page (the preview's, a list's) has its own ids: $box is a short word, a letter first;
    // a list's ones start with an l and are the small stars of a row (rating_list_widget)
    if (!preg_match('/^[a-z][a-z0-9]{0,11}$/D', $box)) $box = '';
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
    return rating_form_html($kind,$n,$mean,$mine,$state,$closed,$identity!==null,url($page),$box,$title);
}

// The stars of a page or of a list's row ($box starting with an l: the small ones). A signed-in player rates by
// half stars; a click on the own score takes the rating back (not a held one: its score may change, but only the
// moderation's decision ends the hold). A guest's stars lead to signing in.
// 7.5.0: $least = the ratings the average needs to show (a list's 3, a player's 5: RATING_LEAST); $closedWhy = why
// the stars cannot be clicked, when it is not that the rating is off (one's own list or profile)
function rating_form_html(string $kind, int $n, float $mean, int $mine, string $state, bool $closed, bool $signedIn,
    string $action, string $box, string $title = '', int $least = 1, string $closedWhy = ''): string
{
    $sfx = $box === '' ? '' : '-' . $box;
    $compact = $box !== '' && $box[0] === 'l';
    $label=t(['run'=>'stars_run', 'list'=>'stars_list', 'player'=>'stars_player'][$kind] ?? 'stars_map');
    if ($n > 0 && $n < $least) $mean = 0.0;
    $average=$n > 0 && $n < $least ? t('stars_too_few', $least) : rating_average($n,$mean);
    $tipText=$state==='hidden' ? t('rate_hidden') : ($mine ? t('stars_yours',rating_value($mine/2)).($state==='held' ? ' · '.t('rate_held_short') : '')
        : ($closed && $closedWhy !== '' ? $closedWhy : t($closed ? 'rate_disabled' : (!$signedIn ? 'stars_signin'
            : ($kind === 'player' ? 'stars_player' : ($n ? 'stars_unset' : 'stars_first'))))));
    $tip=rating_tip($tipText,$mine,'own-rating'.$sfx);
    $visual=rating_stars($mean);
    // the stars show the bare number of the ratings beside them (7.4.0: every widget, as a list's did); its words
    // stay for a screen reader, the pointer's tip and the sheet of a phone
    $count='<small class="rating-count" title="'.h(t('stars_votes',$n)).'"><span class="rc-short" aria-hidden="true">'.fmt_count($n)
        .'</span><span class="rc-full">'.h(t('stars_votes',$n)).'</span></small>';
    if (!$signedIn) {
        $body='<a class="rating-signin" href="'.h(player_signin_url()).'" aria-label="'.h($label.'. '.$average.'. '.$tipText).'"
            aria-describedby="own-rating'.$sfx.'">'.$visual.$count.'</a>'.$tip;
    } elseif ($state==='hidden' || $closed) {
        $body='<div class="rating-strip">'.$visual.'</div><div class="rating-caption">'.$count
            .($state==='hidden' ? ' <span class="badge bad">'.h(t('state_hidden')).'</span>' : '').'</div>'.$tip;
    } else {
        $buttons='';
        for ($value=1;$value<=10;$value++) {
            $again=$value===$mine && $state!=='held';
            $words=$again ? t('stars_again',rating_value($value/2)) : t('stars_choice',rating_value($value/2));
            $buttons.='<button type="submit" name="'.($again ? 'op' : 'score').'" value="'.($again ? 'remove' : $value).'" data-step="'.$value.'"'
                .' aria-label="'.h($words).'"'.($again ? ' title="'.h($words).'"' : '').' aria-pressed="'.($value===$mine?'true':'false').'"></button>';
        }
        $body='<form class="score-form" method="post" data-error="'.h(t('failed')).'" action="'.h($action).'">'.csrf_field()
            .'<input type="hidden" name="rating_vote" value="1">'.($box !== '' ? '<input type="hidden" name="rating_box" value="'.$box.'">' : '')
            .'<div class="rating-strip">'.$visual
            .'<div class="rating-halves" role="group" aria-label="'.h($label.'. '.$average).'" aria-describedby="own-rating'.$sfx.'">'.$buttons.'</div></div>'
            .'<div class="rating-caption"><button type="button" class="rating-count" aria-expanded="false" aria-controls="own-rating'.$sfx.'">'.$count.'</button>'
            .($state==='held' ? '<span class="badge warn rating-held" title="'.h(t('rate_held')).'">'.h(t('state_held')).'</span>' : '')
            .'</div></form>'.$tip;
    }
    return '<div class="rating-wrap'.($compact ? ' compact' : '').'" id="rating'.$sfx.'" data-mean="'.h((string)$mean).'"'
        .($title !== '' ? ' data-title="'.h($title).'"' : '').'><div class="community-rating">'.$body
        .'</div><span class="rating-status" role="status"></span></div>';
}

// The small stars of a list's row: the page shows its rows' sums from one query (map_list_scores, run_list_scores)
// and the account's own scores (rating_map_votes); the form posts to the page of the map or the run, which answers
// with the same small stars (rating_post). A row of a list of several servers only shows the average.
function rating_list_widget(string $kind, string $target, int $sid, int $count, ?float $meanSteps, ?int $mine, array $page, string $title = ''): string
{
    static $rows = 0;
    if (!has_table('zs_web_ratings')) return '';
    if ($kind==='map') $target=mb_strtolower($target,'UTF-8');
    $closed=community_ready() && !community_set($kind==='run' ? 'rate_runs' : 'rate_maps');
    return rating_form_html($kind,$count,(float)($meanSteps ?? 0),(int)($mine ?? 0),'',$closed,player_rating_identity()!==null,
        url(['s'=>$sid]+$page),'l'.(++$rows),$title);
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
    // 7.5.0: a list's and a player's ratings belong to the members' accounts only
    elseif (!rating_shared($kind) && !community_ready()) { $status=503; $message=t('failed'); }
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
        $box = is_string($_POST['rating_box'] ?? null) && preg_match('/^[a-z][a-z0-9]{0,11}$/D', $_POST['rating_box']) ? $_POST['rating_box'] : '';
        echo json_encode(['message'=>$message,'notice'=>$notice,'ok'=>$status===200,
            'html'=>in_array($status,[200,401],true) ? rating_widget($kind,$target,$page,$box,$name) : null],JSON_THROW_ON_ERROR);
        exit;
    }
    flash($status===200 ? 'ok' : 'bad',$message);
    if ($notice!==null) flash('ok',$notice);
    redirect(url($page).'#rating');
}
