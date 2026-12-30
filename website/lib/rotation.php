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

// The game host refreshes the catalog every 5 minutes, but not while it links shared map files. A list older than this
// (seconds): something keeps it from that (a full disk, files it may not read), or its program stopped.
const ROTATION_STALE = 1200;

function rotation_stale_note(int $sid,array $catalog): string
{
    $at=(int)($catalog['updated']??0);
    $task=map_files_status($sid)['task']??[];
    if (time()-$at<=ROTATION_STALE || (($task['status']??'')==='running' && ($task['op']??'')==='link')) return '';
    return '<p class="note warn">'.site_icon('flag').' '.h(sprintf(rot_label('The game host last refreshed this list and its ZIP at %s: they may be out of date. The reason is in the log of the service that runs tools/map_rotation.py, or the service has stopped.',
        'Serwer gry ostatnio odświeżył tę listę i jej ZIP %s: mogą być nieaktualne. Przyczyna jest w dzienniku usługi, która uruchamia tools/map_rotation.py, albo ta usługa nie działa.'),date('Y-m-d H:i',$at))).'</p>';
}

// What most pages need of the rotation of $sid, without its catalog (megabytes, while robots open thousands of map pages
// a day): 'revision', 'files' (another value when the list or one of its files changed), 'count' (the lines of the list: a
// map may stand in it twice) and 'maps' [lower-case name => [name, the server has its files]]. Kept in APCu until the file
// changes.
function rotation_index(int $sid): array
{
    static $memo=[];
    if (isset($memo[$sid])) return $memo[$sid];
    $dir=rotation_dir($sid);
    $stat=$dir===null ? false : @stat($dir.'/catalog.json');
    if ($stat===false) return $memo[$sid]=['revision'=>'','files'=>'','count'=>0,'maps'=>[]];
    $apcu=function_exists('apcu_enabled') && apcu_enabled();
    $key='zitrostats.rotationindex.'.hash('sha256',serialize([ZS_ROOT,$dir,$stat['mtime'],$stat['size'],$stat['ino']]));
    $hit=$apcu ? apcu_fetch($key) : false;
    if (is_array($hit)) return $memo[$sid]=$hit;
    $catalog=rotation_catalog($sid);
    $maps=[];
    $rows=is_array($catalog['rows'] ?? null) ? $catalog['rows'] : [];
    foreach ($rows as $row)
        if (is_array($row) && is_string($row['name'] ?? null)) $maps[mb_strtolower($row['name'],'UTF-8')] ??= [$row['name'],!empty($row['members'])];
    $index=['revision'=>(string)($catalog['revision'] ?? ''),'files'=>(string)($catalog['archive_id'] ?? ''),'count'=>count($rows),'maps'=>$maps];
    // no maps: a file that could not be read or was cut short is read again the next time
    if ($apcu && $maps) apcu_store($key,$index,3600);
    return $memo[$sid]=$index;
}

// The order the game goes through the rotation of $sid when it drew one of its own ([MapVote] ShuffleMapList): 'at' when it was
// drawn, 'next' when the next one is due (0: not by the clock), 'places' [lower-case name => its places in it]. [] while the game
// goes by the list as it stands, or when its host does not tell (a game or tools/map_rotation.py before 7.29.0).
function rotation_game_order(int $sid): array
{
    static $memo=[];
    if (isset($memo[$sid])) return $memo[$sid];
    $dir=rotation_dir($sid);
    $mode=game_setting_value($sid,'MapVote.ShuffleMapList');
    if ($dir===null || $mode===null || $mode==='off' || !has_column('zs_server','data')) return $memo[$sid]=[];
    $at=(int)val("SELECT JSON_EXTRACT(IF(JSON_VALID(data),data,'{}'),'$.maplist_random_at') FROM zs_server WHERE server_id=?",[$sid]);
    $names=$at>0 ? (read_json_file($dir.'/order.json',[],4)['names'] ?? null) : null;
    if (!is_array($names) || !$names) return $memo[$sid]=[];
    $places=[];
    foreach (array_values($names) as $i=>$name) if (is_string($name)) $places[mb_strtolower($name,'UTF-8')][]=$i+1;
    $hours=$mode==='hours' ? (int)game_setting_value($sid,'MapVote.ShuffleHours') : 0;
    return $memo[$sid]=['at'=>$at,'next'=>$hours>0 ? $at+$hours*3600 : 0,'places'=>$places];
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

// The admin's quick removal of a map of the rotation, in the rows of the list and at a report (everything else about a map:
// lib/map_change.php). It asks in a large dialog (assets/app.js) and can be undone for a while; without the script the
// browser asks, and the admin page lists the removals that still wait (with their "Restore")
function rotation_button(int $sid,string $name): string
{
    return rotation_texts().'<form method="post" class="rotation-action" data-rotation-remove data-confirm="'.h(rotation_remove_question($sid,$name)).'"'
        .' action="'.h(url(['s'=>$sid,'p'=>'admin','a'=>'maplist'])).'">'.csrf_field()
        .'<input type="hidden" name="revision" value="'.h(rotation_index($sid)['revision']).'"><input type="hidden" name="name" value="'.h($name).'">'
        .'<button class="btn small" name="action" value="remove">'.site_icon('delete').' '.h(rot_label('Remove from rotation','Usuń z rotacji')).'</button></form>';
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
        // after the undo window the removal waits for the answer of the game host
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

// the newest job of the inbox that adds $map to the rotation or takes it out: 'id', 'action' (add, remove) and 'until', the end
// of the undo of a removal (0: none, or the game host has taken it); null without one
function rotation_waiting(string $dir,string $map): ?array
{
    $found=null;
    $newest=0;
    $lower=mb_strtolower($map,'UTF-8');
    foreach (array_merge((array)glob($dir.'/inbox/*.json'),(array)glob($dir.'/inbox/*.work')) as $file) {
        if (!preg_match('~([a-f0-9]{32})\.(json|work)$~D',(string)$file,$m) || @filesize($file)>65536) continue;
        $job=json_decode((string)@file_get_contents($file),true);
        if (!is_array($job) || !in_array($job['action']??'',['add','remove'],true) || !is_string($job['name']??null)
            || mb_strtolower($job['name'],'UTF-8')!==$lower) continue;
        $at=(int)@filemtime($file);
        if ($at<$newest) continue;
        $newest=$at;
        $found=['id'=>$m[1],'action'=>$job['action'],'until'=>$m[2]==='json' ? (int)($job['not_before']??0) : 0];
    }
    return $found;
}

// what became of job $id of the game host (tools/map_rotation.py), in the order a job lives:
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

// $state (rotation_job_state) in words, '' for a job that was cancelled or that this server does not know
function rotation_job_text(array $state): string
{
    return match ($state['status']) {
        'waiting','taken'=>t('rot_wait_host'),
        'ok'=>rot_label('Done by the game host','Serwer gry wykonał zmianę'),
        'error'=>sprintf(rot_label('The game host refused: %s','Odmowa serwera gry: %s'),map_check_error_text((string)$state['message'])),
        default=>'',
    };
}

// The note over a page of the admin about the request it has just sent; while the answer is out, assets/panel.js asks for
// it with the link.
function rotation_job_note(array $state,string $href): string
{
    $text=rotation_job_text($state);
    if ($text==='') return '';
    $open=in_array($state['status'],['waiting','taken'],true);
    return '<p class="note'.($state['status']==='error' ? ' bad' : '').'" role="status">'.h($text)
        .($open ? ' <a data-rotation-job href="'.h($href).'">'.h(rot_label('Refresh','Odśwież')).'</a>' : '').'</p>';
}

// One change of the rotation of $sid in its log (who, when, what): the admin page and the history show it.
// who changes the rotation or decides about a package now: an admin by the name, a moderator as "Name (mod)"
function rotation_who(): string
{
    return is_admin() || !community_ready() || community_role()!=='moderator' ? admin_name() : community_actor()[2].' (mod)';
}

function rotation_log(int $sid,array $entry): void
{
    $file=site_state_path('rotation-log-'.$sid.'.jsonl');
    try {
        // the entry may name its own actor
        $line=json_encode(array_merge(['t'=>time(),'who'=>rotation_who()],$entry),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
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
    if ($action==='remove') return ['what'=>'remove','map'=>$job['name']];
    if ($action==='replace') {
        $old=array_column($catalog['rows']??[],'name');
        $added=array_values(array_udiff($job['names'],$old,'strcasecmp'));
        $removed=array_values(array_udiff($old,$job['names'],'strcasecmp'));
        return ['what'=>'replace','count'=>count($job['names']),'n_added'=>count($added),'added'=>array_slice($added,0,40),
            'n_removed'=>count($removed),'removed'=>array_slice($removed,0,40)];
    }
    $review=preg_match('/^[a-f0-9]{32}$/D',(string)($job['ref']??'')) ? read_json_file($dir.'/reviews/'.$job['ref'].'.json',[],16) : [];
    $maps=array_slice(array_values(array_filter(array_column((array)($review['maps']??[]),'name'),'is_string')),0,40);
    // a package the check refused has the names of its maps apart (found) and is removed like a duplicate
    if (!$maps) $maps=array_slice(array_values(array_filter((array)($review['found']??[]),'is_string')),0,40);
    if ($action==='deduplicate' && ($review['status']??'')==='invalid') return ['what'=>$action,'ref'=>(string)$job['ref'],'maps'=>$maps,'refused'=>1];
    // what went where: the rotation, the files only, left out (an approval of before 7.4.0 does not say)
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
        if (is_array($e) && is_int($e['t']??null) && is_string($e['what']??null)) $out[]=$e+['server'=>$sid];
    }
    return array_reverse($out);
}

// a log entry in words, with what the game host answered
function rotation_log_text(array $e): string
{
    $answer=rotation_log_answer($e);
    return rotation_log_words($e,$answer==='').($answer!=='' ? ' · '.$answer : '');
}

// what the game host answered to the job of a log entry; '' when it did as asked, or for an entry without a job
function rotation_log_answer(array $e): string
{
    $copy=$e['what']==='install';      // the job of a copy has the name of its package
    $id=(string)($e[$copy ? 'ref' : 'job']??'');
    $dir=$id!=='' ? rotation_dir((int)($e['server']??0)) : null;
    if (!$dir) return '';
    $state=rotation_job_state($dir,$id);
    if (in_array($state['status'],['waiting','taken'],true)) return rot_label('waiting for the game host','czeka na serwer gry');
    if ($state['status']==='error') {
        return ($copy ? rot_label('not installed: ','nie zainstalowano: ') : rot_label('refused: ','odmowa: ')).map_check_error_text($state['message']);
    }
    // only a removal and a copy can be taken back
    if ($state['status']==='gone') return $copy || $e['what']==='remove' ? rot_label('undone','cofnięto') : '';
    // tools/map_rotation.py install_copy says what went in and what stayed out, uninstall what went, came back and stayed
    $said=match ($e['what']) {
        'install'=>['installed'=>rot_label('installed','zainstalowano'),'left'=>rot_label('left out (missing assets or conflicting files)','pominięto (brak zasobów lub konflikt plików)'),
            'kept'=>rot_label('left out (would replace an installed map)','pominięto (zastąpiłaby zainstalowaną mapę)')],
        'uninstall'=>['removed'=>rot_label('removed','usunięto'),'back'=>rot_label('back to the earlier version','wróciła wcześniejsza wersja'),
            'kept'=>rot_label('stayed on the server','zostały na serwerze')],
        default=>[],
    };
    if (!$said) return '';
    $result=read_json_file($dir.'/jobs/'.$id.'.json',[],4);
    $parts=[];
    foreach ($said as $key=>$label) {
        if (!empty($result[$key]) && is_array($result[$key])) $parts[]=$label.': '.implode(', ',array_map('strval',$result[$key]));
    }
    if ($parts) return implode('; ',$parts);
    return $copy ? rot_label('nothing new to install','nic nowego do instalacji') : '';
}

// what a log entry says was done, or only asked for while the game host has not done it ($done: false)
function rotation_log_words(array $e,bool $done): string
{
    $list=static fn(array $names,int $count)=>implode(', ',array_map('strval',$names)).($count>count($names)?' … (+'.($count-count($names)).')':'');
    $map=(string)($e['map']??'');
    switch ($e['what']) {
        case 'add': return sprintf($done ? rot_label('added %s','dodano %s') : rot_label('asked to add %s','zlecono dodanie %s'),$map).(!empty($e['request'])
            ? ' · '.sprintf(rot_label('request #%d of %d players','zgłoszenie #%d, graczy: %d'),(int)$e['request'],max(1,(int)($e['votes']??1))) : '');
        case 'remove': return sprintf($done ? rot_label('removed %s','usunięto %s') : rot_label('asked to remove %s','zlecono usunięcie %s'),$map);
        case 'undo': return sprintf(rot_label('restored %s (the removal undone)','przywrócono %s (cofnięto usunięcie)'),$map);
        case 'replace':
            $parts=[];
            if (!empty($e['n_added'])) $parts[]=rot_label('added','dodano').': '.$list((array)($e['added']??[]),(int)$e['n_added']);
            if (!empty($e['n_removed'])) $parts[]=rot_label('removed','usunięto').': '.$list((array)($e['removed']??[]),(int)$e['n_removed']);
            if (!$parts) $parts[]=rot_label('changed the order','zmieniono kolejność');
            return sprintf($done ? rot_label('saved the list (maps: %d): %s','zapisano listę (map: %d): %s')
                : rot_label('asked to save the list (maps: %d): %s','zlecono zapis listy (map: %d): %s'),(int)($e['count']??0),implode('; ',$parts));
        case 'approve':
            $approved=$done ? rot_label('approved a package: %s','zatwierdzono paczkę: %s') : rot_label('asked to install a package: %s','zlecono instalację paczki: %s');
            if (!isset($e['files'])) return sprintf($approved,$list((array)($e['maps']??[]),count((array)($e['maps']??[]))));
            $parts=[];
            foreach (['maps'=>rot_label('into the rotation','do maplisty'),'files'=>rot_label('files only','tylko pliki'),'skipped'=>rot_label('rejected','odrzucone')] as $key=>$label) {
                if (!empty($e[$key])) $parts[]=$label.': '.$list((array)$e[$key],count((array)$e[$key]));
            }
            $to=array_intersect_key(array_map(static fn(array $s): string => (string)$s['name'],registered_servers()),array_flip(array_map('intval',(array)($e['to']??[]))));
            return sprintf($approved,implode('; ',$parts))
                .($to ? ' · '.sprintf(rot_label('also sent to %s','wysłano także na: %s'),implode(', ',$to)) : '');
        case 'install':
            $from=registered_servers()[(int)($e['from']??0)]['name'] ?? '?';
            return sprintf(rot_label('a package approved on %s, to install: %s','paczka zatwierdzona na serwerze %s, do instalacji: %s'),$from,
                $list((array)($e['maps']??[]),count((array)($e['maps']??[]))));
        case 'uninstall':
            $names=static fn(array $ids): string => implode(', ',array_map(static fn($id): string => (string)(registered_servers()[(int)$id]['name'] ?? '#'.$id),$ids));
            return sprintf(!empty($e['one']) ? rot_label('the removal of the map %s of a package','usunięcie mapy %s z paczki') : rot_label('the removal of a package with its maps: %s','usunięcie paczki razem z mapami: %s'),
                    $list((array)($e['maps']??[]),count((array)($e['maps']??[]))))
                .(!empty($e['to']) ? ' · '.sprintf(rot_label('also from %s','także z serwera %s'),$names((array)$e['to'])) : '')
                .(!empty($e['from']) ? ' · '.sprintf(rot_label('asked for on %s','zlecone na serwerze %s'),$names([$e['from']])) : '');
        case 'reject': return sprintf(rot_label('rejected a package: %s','odrzucono paczkę: %s'),$list((array)($e['maps']??[]),count((array)($e['maps']??[]))));
        case 'deduplicate': return !empty($e['refused'])
            ? sprintf(rot_label('removed a package the check refused: %s','usunięto paczkę odrzuconą przez sprawdzenie: %s'),$list((array)($e['maps']??[]),count((array)($e['maps']??[]))))
            : rot_label('removed a duplicate submission','usunięto zdublowane zgłoszenie');
        case 'policy': return rot_label('changed the upload policy','zmieniono zasady wysyłania');
        // the shared map files (lib/map_files.php)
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

// the log as a table
function rotation_log_table(array $entries): string
{
    if (!$entries) return '<p class="dim">'.h(rot_label('No changes yet.','Nie ma jeszcze zmian.')).'</p>';
    $html='<div class="scroll"><table class="list rotation-log stack-sm"><thead><tr><th>'.h(rot_label('When','Kiedy')).'</th><th>'
        .h(rot_label('Who','Kto')).'</th><th>'.h(rot_label('What','Co')).'</th></tr></thead><tbody>';
    foreach ($entries as $e) {
        $html.='<tr><td class="nowrap">'.h(date('Y-m-d H:i:s',$e['t'])).'</td><td>'.h((string)($e['who']??'') ?: '—').'</td><td class="cell-wide">'.h(rotation_log_text($e)).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
}

// Why nobody can decide about a package that is not refused: 'installed' (its maps are on the server already) or
// 'pending' (the same package was sent earlier; it may have been decided since); '' for any other package.
function rotation_duplicate(array $review): string
{
    $why=match ($review['status']??'') {
        'duplicate'=>(string)($review['reason']??'installed'),
        'pending'=>(string)($review['blocked_reason']??''),
        default=>'',
    };
    return in_array($why,['installed','pending'],true) ? $why : '';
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
        if (rotation_duplicate($review)!=='') $state='duplicate';
        $out[$id]=[(int)@filemtime($file),$state];
    }
    uasort($out,static fn($a,$b)=>$b[0]<=>$a[0]);
    if (function_exists('apcu_store')) apcu_store($key,$out,60);
    return $memo[$key]=$out;
}

// The decided packages an admin took off the list of Admin -> Map submissions: [number => when]. Their maps stay as decided
function rotation_shelf(int $sid): array
{
    return read_json_file(site_state_path('map-packages-shelf-'.$sid.'.json'),[],2);
}

// Takes the package $ref off the list of $sid, or puts it back. A package whose review is gone is forgotten here too.
function rotation_shelve(int $sid,array $index,string $ref,bool $away): void
{
    $shelf=array_intersect_key(rotation_shelf($sid),$index);
    if ($away) $shelf[$ref]=time();
    else unset($shelf[$ref]);
    write_site_file('map-packages-shelf-'.$sid.'.json',json_encode((object)$shelf,JSON_THROW_ON_ERROR));
}

// the packages the game host is removing with their maps now: [number => number of its job]
function rotation_uninstalls(string $dir): array
{
    $out=[];
    foreach (['json','work'] as $end) foreach ((array)glob($dir.'/inbox/*.'.$end) as $file) {
        if (@filesize((string)$file)>65536) continue;
        $job=json_decode((string)@file_get_contents((string)$file),true);
        if (is_array($job) && ($job['action']??'')==='uninstall' && is_string($job['ref']??null)) $out[$job['ref']]=basename((string)$file,'.'.$end);
    }
    return $out;
}

// how many packages of a rotation wait for a decision of an admin
function rotation_submissions_waiting(string $dir): int
{
    return count(array_filter(rotation_review_index($dir),static fn($r)=>$r[1]==='pending'));
}

// Who may send maps to $sid and how much. Servers with shared map files have one rule: the packages of all of them go to their
// lead (map_files_upload_target), so its rule is the one that counts, is shown and is changed.
function rotation_policy(int $sid): array
{
    return read_json_file(site_state_path('map-uploads-'.map_files_upload_target($sid).'.json'),[],8)
        + ['group'=>'off','count'=>3,'period'=>1,'unit'=>'hours','size'=>12,'daily'=>32];
}

function rotation_policy_save(int $sid,array $policy): void
{
    $to=map_files_upload_target($sid);
    write_site_file('map-uploads-'.$to.'.json',json_encode($policy,JSON_THROW_ON_ERROR));
    rotation_log($to,['what'=>'policy','detail'=>$policy]);
}

function rotation_can_upload(array $policy): bool
{
    return match ($policy['group']) {
        // everybody only with an outside captcha (the site's own code is easy for a robot); else as members
        'all'=>captcha_provider_ready() || player_rating_identity()!==null || is_admin(),
        'members'=>player_rating_identity()!==null || is_admin(), 'admins'=>is_admin(), default=>false
    };
}

// the groups who may upload maps, as the panel names them (the rotation's page and the list of servers)
function rotation_upload_groups(): array
{
    return ['off'=>rot_label('Disabled','Wyłączone'),'admins'=>rot_label('Administrators','Administratorzy'),
        'members'=>rot_label('Signed-in players','Zalogowani gracze'),'all'=>rot_label('Everyone','Wszyscy')];
}

// ---------------- the files of the rotation ----------------

// The website reads them in the game folder, as "All maps" does. Where it does not see that folder (a website on another
// computer) it takes them out of the archive of the game host: rotation.zip in the exchange folder, which
// tools/map_rotation.py writes unless it runs with --no-archive. Null without one.
function rotation_archive(int $sid): ?string
{
    $dir=rotation_dir($sid);
    return $dir!==null && is_file($dir.'/rotation.zip') ? $dir.'/rotation.zip' : null;
}

// the website can show the map $map: its file is in the game folder or in the archive of the game host
function map_file_here(int $sid,string $map): bool
{
    return asset_name_ok($map.'.pms') && (asset_find('pms',$map.'.pms',$sid)!==null
        || (rotation_archive($sid)!==null && !empty(rotation_index($sid)['maps'][mb_strtolower($map,'UTF-8')][1])));
}

// the file of $member, its name in a ZIP (maps/x.pms, textures/edges/y.png), in the game folder
function rotation_member_file(int $sid,string $member): ?string
{
    $cut=(int)strrpos($member,'/');
    $kind=array_search(substr($member,0,$cut),ASSET_KINDS,true);
    return $kind===false ? null : asset_exact($kind,substr($member,$cut+1),$sid);
}

// The map file of $row of the catalog in the game folder. Another file than the one the game host listed counts only where
// there is no archive of the game host: the folder may be another installation, with a map of the same name.
function rotation_map_file(int $sid,array $row): ?string
{
    $file=asset_exact('pms',$row['name'].'.pms',$sid);
    if ($file===null || rotation_archive($sid)===null) return $file;
    return @filesize($file)===$row['bytes'] && file_sha256($file)===($row['thumb'] ?? '') ? $file : null;
}

// The files of the map $row for its ZIP: [[name in the ZIP => file], [names that are not there]]; null when the archive of
// the game host has them instead, or nobody.
function rotation_map_files(int $sid,array $row): ?array
{
    if (rotation_map_file($sid,$row)===null) return null;
    $files=$missing=[];
    foreach ($row['members'] as $member) {
        $file=rotation_member_file($sid,$member);
        if ($file===null) $missing[]=$member;
        else $files[$member]=$file;
    }
    return $missing && rotation_archive($sid)!==null ? null : [$files,$missing];
}

// the maps of the catalog in the order of the rotation, one a line, as the game reads its list
function rotation_list_text(array $catalog): string
{
    return implode("\r\n",array_column($catalog['rows'] ?? [],'name'))."\r\n";
}

// What the archive of the whole rotation is made of (pack_build): the list of the maps under a name that does not replace
// the list of whoever unpacks it into a game folder, every file of the maps once, and what the maps lack. Empty when the
// website does not see the game folder, or sees files of other sizes while the game host has an archive.
function rotation_pack_files(int $sid): array
{
    $catalog=rotation_catalog($sid);
    $archive=rotation_archive($sid)!==null;
    $files=$lacking=[];
    $time=0;
    foreach ($catalog['rows'] ?? [] as $row) {
        $missing=isset($row['error']) ? [$row['error']] : ($row['missing'] ?? []);
        foreach ($row['members'] ?? [] as $i=>$member) {
            if (!isset($files[$member])) {
                $file=rotation_member_file($sid,$member);
                $st=$file===null ? false : @stat($file);
                if ($st!==false) $files[$member]=['name'=>$member,'file'=>$file,'size'=>(int)$st['size'],'mtime'=>(int)$st['mtime']];
            }
            $f=$files[$member] ?? null;
            if ($archive && ($f===null || ($i===0 && $f['size']!==$row['bytes']))) return [];
            if ($f===null) $missing[]=$member;
            else $time=max($time,$f['mtime']);
        }
        foreach ($missing as $what) $lacking[]=$row['name'].': '.$what;
    }
    if (!$files) return [];
    ksort($files,SORT_STRING);
    // the texts have the time of the newest file: the same rotation gives the same archive, with the same ETag
    $text=static fn(string $name,string $data): array => ['name'=>$name,'data'=>$data,'size'=>strlen($data),'mtime'=>$time];
    return array_merge([$text('mapslist_rotation.txt',rotation_list_text($catalog))],array_values($files),
        $lacking ? [$text('missing-assets.txt',implode("\r\n",$lacking)."\r\n")] : []);
}

// what that archive depends on: the list and its files as the game host saw them, the folders of the website, and whether
// the game host has an archive
function rotation_pack_sig(int $sid): string
{
    return hash('sha256',serialize([rotation_index($sid)['files'],asset_dirs('pms',$sid),asset_dirs('texture',$sid),rotation_archive($sid)!==null]));
}

function rotation_pack_state(int $sid): array
{
    return pack_state('rotation',$sid,rotation_pack_sig($sid));
}

function rotation_pack_build(int $sid,?int $seconds=null): bool
{
    return pack_build('rotation',$sid,static function () use ($sid): array {
        $sig=rotation_pack_sig($sid);
        $files=rotation_pack_files($sid);
        return [$sig,$files ? ['rotation'=>$files] : []];
    },$seconds);
}

// The layout of the whole rotation for a download: a new list (the game may shuffle it at every start) is laid out at once.
// Null when the website does not see the game folder, or for as long as its files are read for the first time.
function rotation_pack_layout(int $sid): ?array
{
    // without a background (pack_build_later) the downloads do that reading, each for longer
    $seconds=function_exists('fastcgi_finish_request') ? 3 : 20;
    for ($try=0;$try<8;++$try) {
        $state=rotation_pack_state($sid);
        if ($state['fresh'] || ($try>0 && ($state['status'] ?? '')==='building')) break;
        // false also while another visitor's download lays the same list out
        if (!rotation_pack_build($sid,$seconds)) usleep(250000);
    }
    return pack_layout('rotation',$sid,'rotation',$state);
}

function rotation_pack_refresh_later(int $sid): void
{
    static $asked=[];
    if (isset($asked[$sid]) || !function_exists('fastcgi_finish_request')) return;
    $asked[$sid]=true;
    pack_build_later(static fn() => rotation_pack_build($sid,1800));
}

// The way to the whole rotation as a ZIP, with its size ($short: without its name, on the card of the directory of lists);
// while the files of a rotation are read for the first time, how far that is; '' when the website has no way to the files.
function rotation_zip_button(int $sid,bool $short=false): string
{
    $state=rotation_pack_state($sid);
    if (!$state['fresh']) rotation_pack_refresh_later($sid);
    $bytes=$state['variants']['rotation']['bytes'] ?? null;
    if ($bytes===null && ($archive=rotation_archive($sid))!==null) $bytes=(int)filesize($archive);
    if ($bytes===null && $state['fresh']) return '';
    if ($bytes===null && function_exists('fastcgi_finish_request')) {
        $total=(int)($state['total'] ?? 0);
        return '<span class="dim small">'.site_icon('pending').' '.h($total>0 ? t('allmaps_pack_building',(int)floor(100*$state['done']/$total)) : t('allmaps_pack_wait')).'</span>';
    }
    $name=rot_label('Entire rotation','Cała rotacja');
    $words='ZIP'.($bytes!==null ? ' · '.allmaps_size_text($bytes) : '');
    return '<a class="btn small" rel="nofollow" href="'.h(url(['p'=>'maplist','s'=>$sid,'download'=>'zip'])).'"'
        .($short ? ' title="'.h($name).'" aria-label="'.h($name.' · '.$words).'"' : '').'>'.site_icon('zip').' '.h($short ? $words : $name.' · '.$words).'</a>';
}

function rotation_download_policy(int $sid): array
{
    return read_json_file(site_state_path('map-downloads-'.$sid.'.json'),[],8)+['parallel'=>4,'daily'=>0];
}

// one transfer at a time from one network (APCu, given back when the request ends, after $ttl seconds at the latest: PHP
// may have been killed); true without APCu. $alone: a kind of transfer with a lock of its own (the archives of All maps)
function rotation_client_transfer(int $sid,string $alone='',int $ttl=3600): bool
{
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return true;
    $key='zitrostats.transfer.'.($alone!=='' ? $alone.'.' : '').$sid.'.'.hash('sha256',ZS_ROOT.'|'.client_network());
    if (!apcu_add($key,1,$ttl)) return false;
    register_shutdown_function(static function () use ($key): void { apcu_delete($key); });
    return true;
}

// Keep the returned file handle alive through the transfer. OS locks also
// disappear if a PHP worker exits before it can clean up.
function rotation_download_slot(int $sid,int $ttl=3600)
{
    $policy=rotation_download_policy($sid);
    return download_slot($sid,'map-transfer-'.$sid,$policy['parallel'],$policy['daily'],'download-'.$sid,true,'',$ttl);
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

// what the workers of the game host refuse with (tools/map_assets.py, map_rotation.py, map_share.py; English) in Polish; a
// reason that comes from one file of a package starts with its path ("Pack/maps/x.pms: Incomplete PMS"), a %s stands for
// a name, a number or a path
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
    'Unreadable image' => 'nie da się odczytać obrazu (zapisz go ponownie)',
    'Unreadable PMS' => 'nie da się odczytać pliku mapy',
    'Missing PMS' => 'brak pliku mapy',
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
    'Confirm replacement of the listed map files' => 'potwierdź zastąpienie wymienionych map',
    'Installed files changed since review; submit again' => 'zainstalowane pliki zmieniły się po sprawdzeniu paczki, trzeba ją wysłać ponownie',
    'Submitted contents changed' => 'zawartość paczki zmieniła się po sprawdzeniu',
    'Destination changed' => 'plik na serwerze gry zmienił się podczas instalacji, spróbuj ponownie',
    'File contents changed' => 'plik paczki zmienił się podczas instalacji, spróbuj ponownie',
    'Unsafe installation directory' => 'folder gry jest dowiązaniem do innego miejsca',
    'Unsafe submission' => 'plik paczki jest dowiązaniem',
    'Unsafe submitted file' => 'plik paczki jest dowiązaniem',
    'Already reviewed' => 'o tej paczce już zdecydowano',
    'The game is loading the list with these maps' => 'gra właśnie wczytuje listę z tymi mapami: spróbuj za chwilę',
    'Submission cannot be installed' => 'tej paczki nie można zainstalować',
    'Unknown submission' => 'tej paczki już nie ma',
    'Unknown review' => 'tej paczki już nie ma',
    'Only duplicate or refused submissions can be removed' => 'usunąć można tylko duplikat albo odrzuconą paczkę',
    'Only an approved package can be removed' => 'razem z mapami można usunąć tylko przyjętą paczkę',
    'This package has no maps to remove' => 'ta paczka nie wniosła żadnych map',
    'No file was removed, this one cannot be read: %s' => 'nie usunięto żadnego pliku, bo tego nie da się odczytać: %s',
    'Wait for the other servers of this package' => 'pozostałe serwery tej paczki jeszcze jej nie usunęły (czy działają ich procesy map?)',
    'All submitted files are already installed.' => 'wszystkie pliki tej paczki są już zainstalowane',
    'The same changes are already awaiting review.' => 'taka sama paczka czeka już na decyzję',
    'A submitted file conflicts with an installed file.' => 'plik paczki koliduje z zainstalowanym plikiem',
    'Required map assets are missing.' => 'brakuje plików potrzebnych mapom',
    'None of the chosen maps can be installed here: %s' => 'żadnej z wybranych map nie można tu zainstalować: %s',
    // the list of the maps
    'Wait for the game to acknowledge the preceding edit' => 'serwer gry nie potwierdził jeszcze poprzedniej zmiany maplisty (czy działa?)',
    'Wait for confirmation of the preceding rotation' => 'serwer gry nie potwierdził jeszcze poprzedniej zmiany maplisty (czy działa?)',
    'Rotation changed. Refresh and retry.' => 'maplista zmieniła się w międzyczasie, spróbuj ponownie',
    'Unknown map: %s' => 'na serwerze nie ma mapy %s',
    'Rotation must contain 1 to 20000 maps' => 'maplista musi mieć od 1 do 20000 map',
    'Rotation exceeds 1 MiB' => 'maplista ma ponad 1 MiB',
    'Rotation encoding changed' => 'zmieniło się kodowanie pliku mapslist.txt',
    // the shared map files
    'The map files of this server are not shared' => 'ten serwer nie ma wspólnych plików map',
    'This worker has another lead server than the website shows: save the setting of the map files again' => 'proces map zna inny serwer główny niż strona: zapisz ustawienie plików map jeszcze raz',
    'A check or a linking of the map files runs already' => 'sprawdzanie albo łączenie plików map już trwa',
    'Waiting for the pause between two tasks' => 'trwa przerwa między dwoma zadaniami, spróbuj ponownie za chwilę',
    'No other shared server can be read yet' => 'nie można jeszcze odczytać żadnego innego serwera ze wspólnymi plikami',
    'Stopped from the panel' => 'zatrzymano w panelu',
    'The setting changed' => 'zmieniono ustawienie',
    'Files cannot be linked here: %s' => 'plików nie da się tu połączyć: %s',
    'Server %s has no exchange directory beside this one' => 'serwer %s nie ma folderu wymiany obok tego serwera',
    'The rotation worker of server %s has not started yet (no worker.json)' => 'proces map serwera %s jeszcze nie ruszył (brak worker.json)',
    'The rotation worker of server %s needs version 7.5.2' => 'proces map serwera %s jest za stary (potrzebna wersja 7.5.2)',
    'The game of server %s was not found' => 'nie znaleziono gry serwera %s',
    'The game of server %s is on another file system' => 'gra serwera %s leży na innym dysku',
    'The game of server %s belongs to another user' => 'gra serwera %s należy do innego użytkownika systemu',
];

function map_check_error_text(string $error): string
{
    $error = trim($error);
    if ($error === '' || lang() !== 'pl') return $error;
    foreach (MAP_CHECK_ERRORS_PL as $en => $pl) {
        $same = $error === $en;
        if (str_contains($en, '%s') && preg_match('~^' . str_replace('%s', '(.+)', preg_quote($en, '~')) . '$~sD', $error, $m)) {
            [$same, $pl] = [true, sprintf($pl, $m[1])];
        }
        if ($same) return mb_strtoupper(mb_substr($pl, 0, 1)) . mb_substr($pl, 1);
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

// what one package may hold, as the game host checks it too (tools/map_assets.py inspect_zip)
const PACKAGE_MAPS_MAX = 16;
const PACKAGE_FILES_MAX = 768;

// Read bounded ZIP metadata before reserving disk space or scheduling the
// worker. Decompression and validation of game data belong to the game host.
function rotation_upload_archive(string $path,int $bytes): void
{
    $invalid=sprintf(rot_label('Choose a valid map ZIP (up to %d files).','Wybierz prawidłowy ZIP z mapami (do %d plików).'),PACKAGE_FILES_MAX);
    $file=fopen($path,'rb');
    if (!$file) throw new RuntimeException('Cannot read upload');
    try {
        if (fread($file,4)!=="PK\x03\x04" || fseek($file,max(0,$bytes-65557))!==0) rotation_input_error($invalid);
        $tail=stream_get_contents($file,65557);
    } finally { fclose($file); }
    $end=is_string($tail) ? strrpos($tail,"PK\x05\x06") : false;
    if ($end===false || strlen($tail)-$end<22) rotation_input_error($invalid);
    $entry=unpack('vdisk/vstart/vlocal/vtotal/Vsize/Voffset/vcomment',substr($tail,$end+4,18));
    if ($entry['disk'] || $entry['start'] || $entry['local']!==$entry['total'] || $entry['total']<1 || $entry['total']>PACKAGE_FILES_MAX
        || $entry['size']>1048576 || $entry['comment']!==strlen($tail)-$end-22
        || $entry['size']+$entry['offset']!==$bytes-strlen($tail)+$end) rotation_input_error($invalid);
    if (!class_exists('ZipArchive')) return;
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::RDONLY)!==true) rotation_input_error($invalid);
    try {
        if ($zip->numFiles!==$entry['total']) rotation_input_error($invalid);
        // a map is any PMS file of the package, in any folder and letter case (Soldat_MapPack/Maps/X.PMS), as the
        // game host reads it (tools/map_assets.py package_path: what macOS adds is none)
        $maps=0;
        for ($i=0;$i<$zip->numFiles;++$i) {
            $name=$zip->getNameIndex($i);
            if (is_string($name) && preg_match('~(?:^|[/\\\\])(?!\._)[^/\\\\]+\.pms$~iD',$name) && !preg_match('~(?:^|[/\\\\])__MACOSX[/\\\\]~i',$name)) ++$maps;
            // stored or deflated, as map_assets.py COMPRESSION: the sender hears it now, not from the game host
            if (!in_array($zip->statIndex($i)['comp_method'] ?? 0,[0,8],true))
                rotation_input_error(rot_label('Unsupported compression: pack the files as an ordinary ZIP.','Nieobsługiwana metoda kompresji: spakuj pliki zwykłym ZIP-em.'));
        }
        if ($maps<1 || $maps>PACKAGE_MAPS_MAX) rotation_input_error(sprintf(rot_label('Include between 1 and %d map files (.pms).','Paczka musi zawierać od 1 do %d plików map (.pms).'),PACKAGE_MAPS_MAX));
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
