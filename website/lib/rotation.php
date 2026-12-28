<?php
declare(strict_types=1);

function rot_label(string $en,string $pl): string { return lang()==='pl' ? $pl : $en; }

function rotation_dir(int $sid): ?string
{
    $root=(string)(cfg('rotation_dirs',[])[$sid] ?? '');
    if ($root==='' || !isset(registered_servers()[$sid])) return null;
    $dir=realpath($root);
    if (!$dir || !is_dir($dir.'/inbox')) return null;
    foreach ([ZS_ROOT,$_SERVER['DOCUMENT_ROOT'] ?? ''] as $web) {
        if ($web!=='' && ($base=realpath($web)) && ($dir===$base || str_starts_with($dir,$base.DIRECTORY_SEPARATOR))) return null;
    }
    return $dir;
}

function rotation_catalog(int $sid): array
{
    static $cache=[];
    if (!isset($cache[$sid])) {
        $dir=rotation_dir($sid);
        $cache[$sid]=$dir ? read_json_file($dir.'/catalog.json',[],32) : [];
    }
    return $cache[$sid];
}

// What most pages need of the rotation of $sid, without its catalog (megabytes, while robots open thousands of map pages
// a day): 'revision' and 'maps' [lower-case name => [name, the server has its files]]. Kept in APCu until the file changes.
function rotation_index(int $sid): array
{
    static $memo=[];
    if (isset($memo[$sid])) return $memo[$sid];
    $dir=rotation_dir($sid);
    $stat=$dir===null ? false : @stat($dir.'/catalog.json');
    if ($stat===false) return $memo[$sid]=['revision'=>'','maps'=>[]];
    $apcu=function_exists('apcu_enabled') && apcu_enabled();
    $key='zitrostats.rotation.'.hash('sha256',serialize([ZS_ROOT,$dir,$stat['mtime'],$stat['size'],$stat['ino']]));
    $hit=$apcu ? apcu_fetch($key) : false;
    if (is_array($hit)) return $memo[$sid]=$hit;
    $catalog=rotation_catalog($sid);
    $maps=[];
    foreach (is_array($catalog['rows'] ?? null) ? $catalog['rows'] : [] as $row)
        if (is_array($row) && is_string($row['name'] ?? null)) $maps[mb_strtolower($row['name'],'UTF-8')] ??= [$row['name'],!empty($row['members'])];
    $index=['revision'=>(string)($catalog['revision'] ?? ''),'maps'=>$maps];
    // no maps: a file that could not be read or was cut short is read again the next time
    if ($apcu && $maps) apcu_store($key,$index,3600);
    return $memo[$sid]=$index;
}

// the name of a map as the rotation writes it, null when it is not in the rotation
function rotation_map_name(int $sid,string $map): ?string
{
    return rotation_index($sid)['maps'][mb_strtolower($map,'UTF-8')][0] ?? null;
}

function rotation_link(): string
{
    return '<a class="btn small" href="'.h(url(['p'=>'maplist'])).'">'.site_icon('maps').' '.h(rot_label('Map rotation','Maplista')).'</a>';
}

function rotation_map_link(int $sid,string $map): string
{
    [$name,$files]=rotation_index($sid)['maps'][mb_strtolower($map,'UTF-8')] ?? ['',false];
    return $files ? rotation_zip_link($sid,$name) : '';
}

function rotation_zip_link(int $sid,string $map,bool $short=false): string
{
    return map_zip_html(url(['s'=>$sid,'p'=>'maplist','download'=>'map','map'=>$map]),$map,$short);
}

// the rotation's button of a map's page: an admin adds or removes, a moderator adds, a player asks (lib/requests.php)
function rotation_shortcut(int $sid,string $map): string
{
    return map_rotation_action($sid,$map);
}

// The download of a map for its page or its preview: the map of the rotation as the server has it (the
// rotation's ZIP), else the map file of "All maps" with its textures and sceneries when that tab allows it.
function map_download_link(int $sid,string $map): string
{
    $link=rotation_map_link($sid,$map);
    if ($link!=='' || !allmaps_downloads_allowed($sid)) return $link;
    $file=asset_name_ok($map.'.pms') ? asset_find('pms',$map.'.pms',$sid) : null;
    return $file===null ? '' : allmaps_zip_link($sid,pathinfo($file,PATHINFO_FILENAME));
}

// A removal reaches the game host only after ROTATION_UNDO_SECONDS: until then "Restore" cancels it
// (tools/map_rotation.py leaves a job alone before its not_before and claims it by renaming it).
const ROTATION_UNDO_SECONDS = 30;
// the log of the admins' changes of a rotation: trimmed to its newest ROTATION_LOG_KEEP lines past ROTATION_LOG_MAX bytes
const ROTATION_LOG_MAX = 1048576;
const ROTATION_LOG_KEEP = 4000;

function rotation_button(int $sid,string $name,string $revision,bool $in): string
{
    // a removal asks in a large dialog (assets/app.js) and can be undone for a while; without the script the
    // browser asks, and the admin page lists the removals that still wait (with their "Restore")
    $server=registered_servers()[$sid]['name'] ?? '';
    $ask=$in ? ' data-rotation-remove data-map="'.h($name).'" data-confirm="'.h(rotation_remove_question($sid,$name)).'"'
        : ' data-rotation-add data-map="'.h($name).'" data-title="'.h(t('rot_add_title')).'" data-question="'.h(t('rot_add_question',$name,$server)).'" data-ok="'.h(t('rot_add')).'"';
    return rotation_texts().'<form method="post" class="rotation-action"'.$ask.' action="'.h(url(['s'=>$sid,'p'=>'admin','a'=>'maplist'])).'">'.csrf_field()
        .'<input type="hidden" name="revision" value="'.h($revision).'"><input type="hidden" name="name" value="'.h($name).'">'
        .'<button class="btn small" name="action" value="'.($in?'remove':'add').'">'.site_icon($in?'delete':'add').' '
        .h($in?rot_label('Remove from rotation','Usuń z rotacji'):rot_label('Add to rotation','Dodaj do rotacji')).'</button></form>';
}

function rotation_remove_question(int $sid,string $name): string
{
    $server=registered_servers()[$sid]['name'] ?? '';
    return sprintf(rot_label('Remove %s from the rotation of %s? It leaves the list of maps and the votes after %d seconds, when the game host takes the change; until then "Restore" brings it back.',
        'Usunąć mapę %s z rotacji serwera %s? Zniknie z listy map i z głosowań po %d sekundach, gdy serwer gry przyjmie zmianę; do tego czasu „Przywróć” ją zostawi.'),
        $name,$server,ROTATION_UNDO_SECONDS);
}

// the words of the removal dialog and its countdown, once a page (read by assets/app.js)
function rotation_texts(): string
{
    static $done=false;
    if ($done) return '';
    $done=true;
    return '<span hidden id="rotation-texts" data-title="'.h(rot_label('Remove the map from the rotation?','Usunąć mapę z rotacji?')).'"'
        .' data-ok="'.h(rot_label('Remove from rotation','Usuń z rotacji')).'" data-cancel="'.h(rot_label('Cancel','Anuluj')).'"'
        .' data-undo="'.h(rot_label('Restore (%d s)','Przywróć (%d s)')).'" data-removed="'.h(rot_label('Removed','Usunięto')).'"'
        .' data-restored="'.h(rot_label('Restored: the map stays in the rotation.','Przywrócono: mapa zostaje w rotacji.')).'"'
        .' data-queued="'.h(rot_label('Queued','W kolejce')).'"'
        // 7.7.0 (audit WWW-25): after the undo window the removal waits for the answer of the game host
        .' data-pending="'.h(t('rot_wait_host')).'" data-unconfirmed="'.h(t('rot_unconfirmed')).'" data-refused="'.h(t('rot_refused')).'"'
        .' data-failed="'.h(rot_label('Not done: %s','Nie udało się: %s')).'"></span>';
}

// the removals still waiting in the inbox of the game host: [id => [name, until]] (until may be past: the
// game host has not taken it yet)
function rotation_pending_removals(string $dir): array
{
    $out=[];
    foreach ((array)glob($dir.'/inbox/*.json') as $file) {
        $id=basename((string)$file,'.json');
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || @filesize($file)>65536) continue;
        $job=json_decode((string)@file_get_contents($file),true);
        if (is_array($job) && ($job['action']??'')==='remove' && is_int($job['not_before']??null) && is_string($job['name']??null))
            $out[$id]=['name'=>$job['name'],'until'=>$job['not_before']];
    }
    uasort($out,static fn($a,$b)=>$a['until']<=>$b['until']);
    return $out;
}

// 7.7.0 (audit WWW-25): what became of job $id of the game host (tools/map_rotation.py), in the order a job lives:
// 'waiting' (in the inbox: its undo window, or the game host has not taken it yet), 'taken' (being done), 'ok' or
// 'error' (its result, with its words), 'gone' (cancelled: neither a job nor a result). Looked at twice before 'gone'
// (a job moving between two looks).
function rotation_job_state(string $dir,string $id): array
{
    if (!preg_match('/^[a-f0-9]{32}$/D',$id)) return ['status'=>'gone'];
    for ($pass=0; $pass<2; $pass++) {
        if (is_file($dir.'/inbox/'.$id.'.json')) return ['status'=>'waiting'];
        if (is_file($dir.'/inbox/'.$id.'.work')) return ['status'=>'taken'];
        $result=read_json_file($dir.'/jobs/'.$id.'.json',[],4);
        if (in_array($result['status']??'',['ok','error'],true)) return ['status'=>$result['status'],'message'=>mb_substr((string)($result['message']??''),0,240)];
        clearstatcache();
    }
    return ['status'=>'gone'];
}

// "Restore": the waiting removal $id is cancelled (its file renamed away, so the game host never takes it).
// Null when it is too late (the game host took it) or $id is no waiting removal.
function rotation_cancel(string $dir,string $id): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/D',$id)) return null;
    $file=$dir.'/inbox/'.$id.'.json';
    $job=is_file($file) && @filesize($file)<=65536 ? json_decode((string)@file_get_contents($file),true) : null;
    if (!is_array($job) || ($job['action']??'')!=='remove' || !isset($job['not_before'])) return null;
    $gone=$dir.'/inbox/'.$id.'.cancel';
    if (!@rename($file,$gone)) return null;
    @unlink($gone);
    return $job;
}

// One change of the rotation of $sid in its log (who, when, what): the admin page and the history show it.
function rotation_log(int $sid,array $entry): void
{
    $file=site_state_path('rotation-log-'.$sid.'.jsonl');
    try {
        // the entry may name its own actor (a moderator: "Name (mod)")
        $line=json_encode(array_merge(['t'=>time(),'who'=>admin_name()],$entry),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        $h=fopen($file,'c+b');
        if ($h===false) throw new RuntimeException('cannot open '.basename($file));
        try {
            if (!flock($h,LOCK_EX)) throw new RuntimeException('cannot lock '.basename($file));
            $size=(int)fstat($h)['size'];
            if ($size>ROTATION_LOG_MAX) {
                $lines=preg_split('/\n/',trim((string)stream_get_contents($h,-1,0)),-1,PREG_SPLIT_NO_EMPTY);
                $kept=implode("\n",array_slice($lines,-ROTATION_LOG_KEEP))."\n";
                ftruncate($h,0);
                rewind($h);
                fwrite($h,$kept);
            }
            fseek($h,0,SEEK_END);
            fwrite($h,$line);
            fflush($h);
        } finally {
            flock($h,LOCK_UN);
            fclose($h);
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: rotation log: '.$e->getMessage());
    }
}

// the log entry of a request to the game host: which maps it adds or removes (a saved list against the list now)
function rotation_log_entry(string $dir,array $catalog,array $job): array
{
    $action=$job['action'];
    if ($action==='add') return ['what'=>'add','map'=>$job['name']];
    if ($action==='remove') return ['what'=>'remove','map'=>$job['name'],'wait'=>ROTATION_UNDO_SECONDS];
    if ($action==='replace') {
        $old=array_column($catalog['rows']??[],'name');
        $added=array_values(array_udiff($job['names'],$old,'strcasecmp'));
        $removed=array_values(array_udiff($old,$job['names'],'strcasecmp'));
        return ['what'=>'replace','count'=>count($job['names']),'n_added'=>count($added),'added'=>array_slice($added,0,40),
            'n_removed'=>count($removed),'removed'=>array_slice($removed,0,40)];
    }
    $review=preg_match('/^[a-f0-9]{32}$/D',(string)($job['ref']??'')) ? read_json_file($dir.'/reviews/'.$job['ref'].'.json',[],16) : [];
    $maps=array_slice(array_values(array_filter(array_column((array)($review['maps']??[]),'name'),'is_string')),0,40);
    // 7.17.1: a package the check refused has the names of its maps apart (found) and is removed like a duplicate
    if (!$maps) $maps=array_slice(array_values(array_filter((array)($review['found']??[]),'is_string')),0,40);
    if ($action==='deduplicate' && ($review['status']??'')==='invalid') return ['what'=>$action,'ref'=>(string)$job['ref'],'maps'=>$maps,'refused'=>1];
    // an approval of 7.4.0 names what went where: the rotation, the files only, left out
    if ($action==='approve' && isset($job['maps']) && is_array($job['maps'])) {
        $choices=$job['maps'];
        return ['what'=>'approve','ref'=>(string)$job['ref'],'maps'=>array_slice(array_keys($choices,'rotation',true),0,40),
            'files'=>array_slice(array_keys($choices,'files',true),0,40),'skipped'=>array_slice(array_keys($choices,'skip',true),0,40)];
    }
    return ['what'=>$action,'ref'=>(string)($job['ref']??''),'maps'=>$maps];
}

// the log of $sid, newest first
function rotation_log_entries(int $sid): array
{
    $file=site_state_path('rotation-log-'.$sid.'.jsonl');
    $out=[];
    $data=is_file($file) ? (string)@file_get_contents($file,false,null,0,2*ROTATION_LOG_MAX) : '';
    foreach (preg_split('/\n/',$data,-1,PREG_SPLIT_NO_EMPTY) as $line) {
        $e=json_decode($line,true);
        if (is_array($e) && is_int($e['t']??null) && is_string($e['what']??null)) $out[]=$e;
    }
    return array_reverse($out);
}

// a log entry in words
function rotation_log_text(array $e): string
{
    $list=static fn(array $names,int $count)=>implode(', ',array_map('strval',$names)).($count>count($names)?' … (+'.($count-count($names)).')':'');
    $map=(string)($e['map']??'');
    switch ($e['what']) {
        case 'add': return sprintf(rot_label('added %s','dodano %s'),$map).(!empty($e['request'])
            ? ' · '.sprintf(rot_label('request #%d of %d players','zgłoszenie #%d, graczy: %d'),(int)$e['request'],max(1,(int)($e['votes']??1))) : '');
        case 'remove': return sprintf(rot_label('removed %s (%d s to undo)','usunięto %s (%d s na cofnięcie)'),$map,(int)($e['wait']??ROTATION_UNDO_SECONDS));
        case 'undo': return sprintf(rot_label('restored %s (the removal undone)','przywrócono %s (cofnięto usunięcie)'),$map);
        case 'replace':
            $parts=[];
            if (!empty($e['n_added'])) $parts[]=rot_label('added','dodano').': '.$list((array)($e['added']??[]),(int)$e['n_added']);
            if (!empty($e['n_removed'])) $parts[]=rot_label('removed','usunięto').': '.$list((array)($e['removed']??[]),(int)$e['n_removed']);
            if (!$parts) $parts[]=rot_label('changed the order','zmieniono kolejność');
            return sprintf(rot_label('saved the list (maps: %d): %s','zapisano listę (map: %d): %s'),(int)($e['count']??0),implode('; ',$parts));
        case 'approve':
            if (!isset($e['files'])) return sprintf(rot_label('approved a package: %s','zatwierdzono paczkę: %s'),$list((array)($e['maps']??[]),count((array)($e['maps']??[]))));
            $parts=[];
            foreach (['maps'=>rot_label('into the rotation','do maplisty'),'files'=>rot_label('files only','tylko pliki'),'skipped'=>rot_label('rejected','odrzucone')] as $key=>$label) {
                if (!empty($e[$key])) $parts[]=$label.': '.$list((array)$e[$key],count((array)$e[$key]));
            }
            $to=array_intersect_key(array_map(static fn(array $s): string => (string)$s['name'],registered_servers()),array_flip(array_map('intval',(array)($e['to']??[]))));
            return sprintf(rot_label('approved a package: %s','zatwierdzono paczkę: %s'),implode('; ',$parts))
                .($to ? ' · '.sprintf(rot_label('also sent to %s','wysłano także na: %s'),implode(', ',$to)) : '');
        case 'install':
            $from=registered_servers()[(int)($e['from']??0)]['name'] ?? '?';
            // what the game host answered (tools/map_rotation.py install_copy says what went in and what stayed out)
            $dir=rotation_dir((int)($e['server']??0));
            $ref=(string)($e['ref']??'');
            $result=$dir && preg_match('/^[a-f0-9]{32}$/D',$ref) ? read_json_file($dir.'/jobs/'.$ref.'.json',[],4) : [];
            $parts=[];
            foreach (['installed'=>rot_label('installed','zainstalowano'),'left'=>rot_label('left out (missing assets or conflicting files)','pominięto (brak zasobów lub konflikt plików)'),
                'kept'=>rot_label('left out (would replace an installed map)','pominięto (zastąpiłaby zainstalowaną mapę)')] as $key=>$label) {
                if (!empty($result[$key]) && is_array($result[$key])) $parts[]=$label.': '.implode(', ',array_map('strval',$result[$key]));
            }
            $outcome=match ($result['status'] ?? '') {
                'ok'=>$parts ? implode('; ',$parts) : rot_label('nothing new to install','nic nowego do instalacji'),
                'error'=>rot_label('not installed: ','nie zainstalowano: ').(string)($result['message'] ?? ''),
                default=>rot_label('waiting for the game host','czeka na serwer gry'),
            };
            return sprintf(rot_label('a package approved on %s, to install: %s','paczka zatwierdzona na serwerze %s, do instalacji: %s'),$from,
                $list((array)($e['maps']??[]),count((array)($e['maps']??[])))).' · '.$outcome;
        case 'reject': return sprintf(rot_label('rejected a package: %s','odrzucono paczkę: %s'),$list((array)($e['maps']??[]),count((array)($e['maps']??[]))));
        case 'deduplicate': return !empty($e['refused'])
            ? sprintf(rot_label('removed a package the check refused: %s','usunięto paczkę odrzuconą przez sprawdzenie: %s'),$list((array)($e['maps']??[]),count((array)($e['maps']??[]))))
            : rot_label('removed a duplicate submission','usunięto zdublowane zgłoszenie');
        case 'policy': return rot_label('changed the upload policy','zmieniono zasady wysyłania');
        // 7.5.2: the shared map files (lib/map_files.php)
        case 'files': return !empty($e['shared']) ? rot_label('made the map files shared','ustawiono wspólne pliki map') : rot_label('made the map files own','ustawiono własne pliki map');
        case 'share': return match ((string)($e['op']??'')) {
            'check'=>rot_label('started a check of the shared map files','uruchomiono sprawdzenie wspólnych plików map'),
            'link'=>rot_label('started the linking of the shared map files','uruchomiono łączenie wspólnych plików map'),
            default=>rot_label('stopped the work on the shared map files','zatrzymano pracę nad wspólnymi plikami map'),
        };
        case 'downloads': return rot_label('changed the download limits','zmieniono limity pobierania');
    }
    return (string)$e['what'];
}

// the log as a table: $limit entries from $skip
function rotation_log_table(array $entries,bool $server=false,array $names=[]): string
{
    if (!$entries) return '<p class="dim">'.h(rot_label('No changes yet.','Nie ma jeszcze zmian.')).'</p>';
    $html='<div class="table-scroll"><table class="list rotation-log stack-sm"><thead><tr><th>'.h(rot_label('When','Kiedy')).'</th>'
        .($server?'<th>'.h(rot_label('Server','Serwer')).'</th>':'').'<th>'.h(rot_label('Who','Kto')).'</th><th>'
        .h(rot_label('What','Co')).'</th></tr></thead><tbody>';
    foreach ($entries as $e) {
        $html.='<tr><td class="nowrap">'.h(date('Y-m-d H:i:s',$e['t'])).'</td>'.($server?'<td>'.h($names[$e['sid']??0]??'').'</td>':'')
            .'<td>'.h((string)($e['who']??'') ?: '—').'</td><td class="cell-wide">'.h(rotation_log_text($e)).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
}

// The reviews of a rotation as [id => [time, state]], newest first ('duplicate' for a package the game host held as
// one), counted again when the folder of the reviews changes: the game host replaces a review as a whole, which
// changes the folder's time (and after a minute at most, should two changes come within its second).
function rotation_review_index(string $dir): array
{
    static $memo=[];
    $folder=$dir.'/reviews';
    clearstatcache(true,$folder);
    $stamp=@filemtime($folder);
    if ($stamp===false) return [];
    $key='zs_reviews_'.md5($folder).'_'.$stamp;
    if (isset($memo[$key])) return $memo[$key];
    $hit=false;
    $cached=function_exists('apcu_fetch')?apcu_fetch($key,$hit):null;
    if ($hit && is_array($cached)) return $memo[$key]=$cached;
    $out=[];
    foreach (glob($folder.'/*.json')?:[] as $file) {
        $id=basename($file,'.json');
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) continue;
        $review=read_json_file($file,[],32);
        if (!$review) continue;  // a game host can remove a duplicate meanwhile
        $state=(string)($review['status']??'');
        if ($state==='pending' && in_array($review['blocked_reason']??'',['installed','pending'],true)) $state='duplicate';
        $out[$id]=[(int)@filemtime($file),$state];
    }
    uasort($out,static fn($a,$b)=>$b[0]<=>$a[0]);
    if (function_exists('apcu_store')) apcu_store($key,$out,60);
    return $memo[$key]=$out;
}

// how many packages of a rotation wait for a decision of an admin (or for the removal of a duplicate)
function rotation_submissions_waiting(string $dir): int
{
    return count(array_filter(rotation_review_index($dir),static fn($r)=>in_array($r[1],['pending','duplicate'],true)));
}

function rotation_policy(int $sid): array
{
    return read_json_file(site_state_path('map-uploads-'.$sid.'.json'),[],8)
        + ['group'=>'off','count'=>3,'period'=>1,'unit'=>'hours','size'=>12,'daily'=>32];
}

function rotation_can_upload(array $policy): bool
{
    return match ($policy['group']) {
        // everybody only with an outside captcha (the site's own code is easy for a robot); else as members
        'all'=>captcha_provider_ready() || player_rating_identity()!==null || is_admin(),
        'members'=>player_rating_identity()!==null || is_admin(), 'admins'=>is_admin(), default=>false
    };
}

// 7.5.1: the groups who may upload maps, as the panel names them (the rotation's page and the list of servers)
function rotation_upload_groups(): array
{
    return ['off'=>rot_label('Disabled','Wyłączone'),'admins'=>rot_label('Administrators','Administratorzy'),
        'members'=>rot_label('Signed-in players','Zalogowani gracze'),'all'=>rot_label('Everyone','Wszyscy')];
}

function rotation_download_policy(int $sid): array
{
    return read_json_file(site_state_path('map-downloads-'.$sid.'.json'),[],8)+['parallel'=>4,'daily'=>0];
}

// Keep the returned file handle alive through the transfer. OS locks also
// disappear if a PHP worker exits before it can clean up.
// one transfer at a time from one network (APCu, given back when the request ends); true without APCu.
// $alone: a kind of transfer with a lock of its own (the archives of All maps), held at most $ttl seconds
function rotation_client_transfer(int $sid,string $alone='',int $ttl=3600): bool
{
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return true;
    $key='zitrostats.transfer.'.($alone!=='' ? $alone.'.' : '').$sid.'.'.hash('sha256',ZS_ROOT.'|'.client_network());
    if ($alone!=='') {
        if (!apcu_add($key,1,$ttl)) return false;
        register_shutdown_function(static function () use ($key): void { apcu_delete($key); });
        return true;
    }
    apcu_add($key,0,$ttl);
    $n=apcu_inc($key);
    if ($n===false) return true;
    if ($n>1) { apcu_dec($key); return false; }
    register_shutdown_function(static function () use ($key): void { apcu_dec($key); });
    return true;
}

function rotation_download_slot(int $sid)
{
    $policy=rotation_download_policy($sid);
    return download_slot($sid,'map-transfer-'.$sid,$policy['parallel'],$policy['daily'],'download-'.$sid);
}

// One download slot of a kind ($prefix: the files of its locks and of its daily count): at most $parallel at
// once, $daily a day (0: no limit; one network takes a quarter, at least 3) and one transfer at a time from a
// network. The open lock (keep it until the transfer ends), or null after an answer 429.
// $counted: the download counts for the daily limit; $alone, $ttl: the network's lock (rotation_client_transfer)
function download_slot(int $sid,string $prefix,int $parallel,int $daily,string $rateKey,bool $counted=true,string $alone='',int $ttl=3600)
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    if (!rotation_client_transfer($sid,$alone,$ttl)) {
        header('Retry-After: 30');
        page_error(429,rot_label('Another download from your network is still running.','Inne pobieranie z Twojej sieci jeszcze trwa.'));
        return null;
    }
    $gate=fopen(site_state_path($prefix.'.lock'),'c');
    if (!$gate || !flock($gate,LOCK_EX)) throw new RuntimeException('Cannot lock download quota');
    try {
        $policy=['parallel'=>$parallel,'daily'=>$daily];
        $active=0;
        $slot=null;
        for ($i=0;$i<4;++$i) {
            $candidate=fopen(site_state_path($prefix.'-'.$i.'.lock'),'c');
            if (!$candidate) throw new RuntimeException('Cannot open download slot');
            if (!flock($candidate,LOCK_EX|LOCK_NB,$busy)) {
                if (!$busy) throw new RuntimeException('Cannot check download slot');
                ++$active;
            } elseif ($slot===null) {
                $slot=$candidate;
                continue;
            }
            fclose($candidate);
        }
        if ($active >= $policy['parallel'] || !$slot) {
            header('Retry-After: 5');
            page_error(429,rot_label('All download slots are busy. Try again shortly.','Wszystkie miejsca pobierania są zajęte. Spróbuj ponownie za chwilę.'));
            return null;
        }
        if (!$counted) return $slot;
        $file=$prefix.'-count.json';
        $path=site_state_path($file);
        $now=time();
        $day=gmdate('Y-m-d',$now);
        $row=read_json_file($path,[],8);
        $count=($row['day']??'')===$day ? (int)$row['count'] : 0;
        // one network may take a quarter of the daily limit (at least 3): a crawler does not use it up for all
        if ($policy['daily']>0 && ($count >= $policy['daily'] || !client_rate_ok($rateKey,max(3,intdiv($policy['daily'],4)),86400))) {
            header('Retry-After: '.(86400-$now%86400));
            page_error(429,rot_label('The daily download limit resets at 00:00 UTC.','Dzienny limit pobrań odnawia się o 00:00 UTC.'));
            return null;
        }
        write_site_file($file,json_encode(['day'=>$day,'count'=>$count+1],JSON_THROW_ON_ERROR));
        return $slot;
    } finally { fclose($gate); }
}

function rotation_input_error(string $text): void { throw new DomainException($text); }

// the reasons the game host's check of a package gives (tools/map_assets.py, English) in Polish; a reason that
// comes from one file of the package starts with its path ("Pack/maps/x.pms: Incomplete PMS")
const MAP_CHECK_ERRORS_PL = [
    'Invalid ZIP directory' => 'uszkodzony spis plików ZIP',
    'Missing ZIP directory' => 'brak spisu plików ZIP (plik nie jest całym ZIP-em)',
    'ZIP exceeds 64 MiB' => 'ZIP ma ponad 64 MiB',
    'Maximum 768 entries' => 'ZIP ma ponad 768 pozycji',
    'No maps/*.pms in this ZIP' => 'w paczce nie ma żadnej mapy (.pms)',
    'Invalid ZIP path' => 'nieprawidłowa ścieżka w ZIP',
    'Invalid file name' => 'niedozwolona nazwa pliku',
    'Links and encrypted entries are unsupported' => 'dowiązania i pliki zaszyfrowane nie są obsługiwane',
    'Unsupported ZIP compression' => 'nieobsługiwana metoda kompresji (spakuj zwykłym ZIP-em)',
    'Empty or oversized file' => 'pusty plik albo większy niż 16 MiB',
    'Expanded package exceeds 128 MiB' => 'po rozpakowaniu paczka ma ponad 128 MiB',
    'Invalid decompressed length' => 'uszkodzony plik w ZIP',
    'Maximum 16 maps per submission' => 'więcej niż 16 map w jednej paczce',
    'Expected a version 11 PMS' => 'to nie jest mapa Soldata 1.7 (wersja PMS inna niż 11)',
    'Invalid PMS length' => 'plik mapy ma złą długość',
    'Incomplete PMS' => 'plik mapy jest niepełny',
    'PMS section exceeds its limit' => 'część mapy przekracza limit gry',
    'Empty geometry' => 'mapa nie ma polygonów',
    'Invalid PMS string' => 'uszkodzony tekst w pliku mapy',
    'Invalid image reference in PMS' => 'mapa wskazuje obraz o niedozwolonej nazwie',
    'Scenery cleanup changed the map assets' => 'czyszczenie scenerii zmieniłoby zasoby mapy',
    'Invalid image format or dimensions' => 'obraz ma zły format albo wymiary',
    'Decoded images exceed the package limit' => 'obrazy paczki są za duże po rozpakowaniu',
    'The check was stopped twice' => 'sprawdzanie dwa razy przerwało się w połowie, więc paczka została odrzucona',
    'The worker was stopped twice while doing this' => 'zadanie dwa razy przerwało się w połowie i nie będzie powtarzane',
    // reasons kept with packages that an older check refused
    'Unexpected PMS trailer' => 'zbędne dane na końcu pliku mapy (od 7.17.1 są obcinane)',
    'Only maps and game images are accepted' => 'plik inny niż mapa i obraz gry (od 7.17.1 jest pomijany)',
    'Unexpected folder' => 'nieznany folder (od 7.17.1 jest pomijany)',
    'Duplicate or oversized entry' => 'powtórzony albo za duży plik',
    'Unsupported ZIP entry' => 'nieobsługiwana pozycja ZIP',
    'Invalid ZIP name' => 'niedozwolona nazwa w ZIP',
    // the answers of an approval the game host refused
    'Confirm installing maps with missing assets' => 'potwierdź instalację map bez brakujących plików',
    'Unresolved dependency or conflicting file' => 'plik paczki koliduje z zainstalowanym plikiem',
    'Choose at least one map to install' => 'wybierz co najmniej jedną mapę do instalacji',
];

function map_check_error_text(string $error): string
{
    $error = trim($error);
    if ($error === '' || lang() !== 'pl') return $error;
    foreach (MAP_CHECK_ERRORS_PL as $en => $pl) {
        if ($error === $en) return mb_strtoupper(mb_substr($pl, 0, 1)) . mb_substr($pl, 1);
        if (str_ends_with($error, ': ' . $en)) return substr($error, 0, -strlen($en) - 2) . ': ' . $pl;
    }
    if (preg_match('/^(.+): Another file of the package goes to (.+)$/sD', $error, $m)) return $m[1] . ': inny plik paczki trafia do ' . $m[2];
    if (preg_match('/^(.+): Invalid ([a-z ]+)$/sD', $error, $m)) return $m[1] . ': uszkodzona mapa (' . $m[2] . ')';
    return $error;
}

function rotation_write(string $path,array $value): void
{
    $tmp=tempnam(dirname($path),'.pending-');
    try {
        $data=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if (!$tmp || file_put_contents($tmp,$data)!==strlen($data) || !chmod($tmp,0660) || !rename($tmp,$path)) throw new RuntimeException('Cannot write rotation request');
    } finally { if ($tmp && is_file($tmp)) unlink($tmp); }
}

function rotation_queue(string $dir,array $job,?string $id=null): string
{
    $id??=bin2hex(random_bytes(16));
    rotation_write($dir.'/inbox/'.$id.'.json',['id'=>$id]+$job);
    return $id;
}

// Read bounded ZIP metadata before reserving disk space or scheduling the
// worker. Decompression and validation of game data belong to the game host.
function rotation_upload_archive(string $path,int $bytes): void
{
    $invalid=rot_label('Choose a valid map ZIP (up to 768 entries).','Wybierz prawidłowy ZIP z mapami (do 768 pozycji).');
    $file=fopen($path,'rb');
    if (!$file) throw new RuntimeException('Cannot read upload');
    try {
        if (fread($file,4)!=="PK\x03\x04" || fseek($file,max(0,$bytes-65557))!==0) rotation_input_error($invalid);
        $tail=stream_get_contents($file,65557);
    } finally { fclose($file); }
    $end=is_string($tail) ? strrpos($tail,"PK\x05\x06") : false;
    if ($end===false || strlen($tail)-$end<22) rotation_input_error($invalid);
    $entry=unpack('vdisk/vstart/vlocal/vtotal/Vsize/Voffset/vcomment',substr($tail,$end+4,18));
    if ($entry['disk'] || $entry['start'] || $entry['local']!==$entry['total'] || $entry['total']<1 || $entry['total']>768
        || $entry['size']>1048576 || $entry['comment']!==strlen($tail)-$end-22
        || $entry['size']+$entry['offset']!==$bytes-strlen($tail)+$end) rotation_input_error($invalid);
    if (!class_exists('ZipArchive')) return;
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::RDONLY)!==true) rotation_input_error($invalid);
    try {
        if ($zip->numFiles!==$entry['total']) rotation_input_error($invalid);
        // a map is any PMS file of the package, in any folder and letter case (Soldat_MapPack/Maps/X.PMS), as the
        // game host reads it (tools/map_assets.py package_path)
        $maps=0;
        for ($i=0;$i<$zip->numFiles;++$i) {
            $name=$zip->getNameIndex($i);
            if (is_string($name) && preg_match('~(?:^|[/\\\\])[^/\\\\]+\.pms$~iD',$name)) ++$maps;
            // stored or deflated, as map_assets.py COMPRESSION: the sender hears it now, not from the game host
            if (!in_array($zip->statIndex($i)['comp_method'] ?? 0,[0,8],true))
                rotation_input_error(rot_label('Unsupported compression: pack the files as an ordinary ZIP.','Nieobsługiwana metoda kompresji: spakuj pliki zwykłym ZIP-em.'));
        }
        if ($maps<1 || $maps>16) rotation_input_error(rot_label('Include between 1 and 16 map files (.pms).','Paczka musi zawierać od 1 do 16 plików map (.pms).'));
    } finally { $zip->close(); }
}

// $challenge: the server the page's own image code was made for (the first target of the page's servers), when
// the package goes to another one of its targets
function rotation_upload(string $dir,int $sid,array $policy,?int $challenge=null): string
{
    if (!rotation_can_upload($policy) || !csrf_ok()) rotation_input_error(t('form_expired'));
    if (captcha_for('upload')) { $valid=captcha_valid('upload'); }
    else {
        $nonce=post_str('nonce',24);
        $entry=$_SESSION['report_challenges'][$nonce] ?? [];
        unset($_SESSION['report_challenges'][$nonce]);
        $valid=($entry['until'] ?? 0)>=time() && ($entry['run'] ?? '')==='upload:'.($challenge ?? $sid) && hash_equals((string) ($entry['answer'] ?? ''),strtoupper(post_str('code',8)));
    }
    if (!$valid) rotation_input_error(t('captcha_failed'));
    $f=$_FILES['package'] ?? [];
    if (($f['error'] ?? -1)!==UPLOAD_ERR_OK || !is_string($f['tmp_name']??null) || !is_string($f['name']??null)
        || !is_uploaded_file($f['tmp_name']) || strtolower(pathinfo($f['name'],PATHINFO_EXTENSION))!=='zip')
        rotation_input_error(rot_label('Choose a ZIP within the upload limit.','Wybierz ZIP mieszczący się w limicie.'));
    $bytes=filesize($f['tmp_name']);
    if (!$bytes || $bytes>$policy['size']*1048576) rotation_input_error(rot_label('Package exceeds the size limit.','Paczka przekracza limit rozmiaru.'));
    rotation_upload_archive($f['tmp_name'],$bytes);
    $actor=player_rating_identity() ?? (is_admin()?'admin:'.admin_name():'');
    // the network: an IPv6 /64 counts as one sender
    $network=community_key('upload-network',client_network());
    $actor=$actor==='' ? $network : community_key('upload-account',$actor);
    $ledger=site_state_path('map-upload-quota-'.$sid.'.json');
    $lock=fopen($ledger.'.lock','c');
    if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Cannot lock upload quota');
    try {
        $now=time();
        $window=$policy['period']*['minutes'=>60,'hours'=>3600,'days'=>86400][$policy['unit']];
        $history=array_filter(read_json_file($ledger,[],16),static fn($r)=>is_array($r) && count($r)>=4);
        // Retain the longest configurable interval even if the operator changes the policy.
        $history=array_values(array_filter($history,static fn($r)=>$r[0]>$now-30*86400));
        $count=$daily=$global=0;
        foreach ($history as [$ts,$a,$net,$size]) {
            if ($ts>$now-86400) $global+=$size;
            if ($a!==$actor && $net!==$network) continue;
            if ($ts>$now-$window) ++$count;
            if ($ts>$now-86400) $daily+=$size;
        }
        $pending=0;
        foreach (new DirectoryIterator($dir.'/inbox') as $file)
            if ($file->isFile() && $file->getExtension()==='zip') $pending+=$file->getSize();
        if ($count>=$policy['count'] || $daily+$bytes>$policy['daily']*1048576 || $global+$bytes>1024*1048576 || $pending+$bytes>512*1048576 || count($history)>=50000)
            rotation_input_error(rot_label('Upload quota reached. Try later.','Osiągnięto limit wysyłania. Spróbuj później.'));
        $id=bin2hex(random_bytes(16));
        $path=$dir.'/inbox/'.$id.'.zip';
        if (!move_uploaded_file($f['tmp_name'],$path)) throw new RuntimeException('Cannot stage upload');
        try {
            if (!chmod($path,0660)) throw new RuntimeException('Cannot share upload with worker');
            $history[]=[$now,$actor,$network,$bytes];
            rotation_write($ledger,$history);
            try { return rotation_queue($dir,['action'=>'inspect'],$id); }
            catch (Throwable $e) { array_pop($history); rotation_write($ledger,$history); throw $e; }
        } catch (Throwable $e) { unlink($path); throw $e; }
    } finally { fclose($lock); }
}
