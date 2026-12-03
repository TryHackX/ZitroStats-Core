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
        $cache[$sid]=$dir && is_file($dir.'/catalog.json') ? json_decode(file_get_contents($dir.'/catalog.json'),true,32,JSON_THROW_ON_ERROR) : [];
    }
    return $cache[$sid];
}

function rotation_link(): string
{
    return '<a class="btn small" href="'.h(url(['p'=>'maplist'])).'">'.site_icon('maps').' '.h(rot_label('Map rotation','Maplista')).'</a>';
}

function rotation_map_link(int $sid,string $map): string
{
    foreach (rotation_catalog($sid)['rows'] ?? [] as $row)
        if (strcasecmp($row['name'],$map)===0 && !empty($row['members']))
            return rotation_zip_link($sid,$row['name']);
    return '';
}

function rotation_zip_link(int $sid,string $map): string
{
    return '<a class="btn small" href="'.h(url(['s'=>$sid,'p'=>'maplist','download'=>'map','map'=>$map])).'">'
        .site_icon('download').' '.h(rot_label('Download map (ZIP)','Pobierz mapę (ZIP)')).'</a>';
}

function rotation_shortcut(int $sid,string $map): string
{
    if (!is_admin() || !($catalog=rotation_catalog($sid))) return '';
    $names=array_column($catalog['rows'],'name');
    $in=in_array(mb_strtolower($map),array_map('mb_strtolower',$names),true);
    return rotation_button($sid,$map,$catalog['revision'],$in);
}

function rotation_button(int $sid,string $name,string $revision,bool $in): string
{
    return '<form method="post" class="rotation-action" action="'.h(url(['s'=>$sid,'p'=>'admin','a'=>'maplist'])).'">'.csrf_field()
        .'<input type="hidden" name="revision" value="'.h($revision).'"><input type="hidden" name="name" value="'.h($name).'">'
        .'<button class="btn small" name="action" value="'.($in?'remove':'add').'">'.site_icon($in?'delete':'add').' '
        .h($in?rot_label('Remove from rotation','Usuń z rotacji'):rot_label('Add to rotation','Dodaj do rotacji')).'</button></form>';
}

function rotation_policy(int $sid): array
{
    $p=site_state_path('map-uploads-'.$sid.'.json');
    return (is_file($p)?json_decode(file_get_contents($p),true,8,JSON_THROW_ON_ERROR):[])
        + ['group'=>'off','count'=>3,'period'=>1,'unit'=>'hours','size'=>12,'daily'=>32];
}

function rotation_can_upload(array $policy): bool
{
    return match ($policy['group']) {
        'all'=>true, 'members'=>player_rating_identity()!==null || is_admin(), 'admins'=>is_admin(), default=>false
    };
}

function rotation_download_policy(int $sid): array
{
    $path=site_state_path('map-downloads-'.$sid.'.json');
    return is_file($path) ? json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR)
                          : ['parallel'=>4,'daily'=>0];
}

// Keep the returned file handle alive through the transfer. OS locks also
// disappear if a PHP worker exits before it can clean up.
function rotation_download_slot(int $sid)
{
    header('Cache-Control: private, no-store');
    $prefix='map-transfer-'.$sid;
    $gate=fopen(site_state_path($prefix.'.lock'),'c');
    if (!$gate || !flock($gate,LOCK_EX)) throw new RuntimeException('Cannot lock download quota');
    try {
        $policy=rotation_download_policy($sid);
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
        $file=$prefix.'-count.json';
        $path=site_state_path($file);
        $now=time();
        $day=gmdate('Y-m-d',$now);
        $row=is_file($path)?json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR):[];
        $count=($row['day']??'')===$day ? (int)$row['count'] : 0;
        if ($policy['daily']>0 && $count >= $policy['daily']) {
            header('Retry-After: '.(86400-$now%86400));
            page_error(429,rot_label('The daily download limit resets at 00:00 UTC.','Dzienny limit pobrań odnawia się o 00:00 UTC.'));
            return null;
        }
        write_site_file($file,json_encode(['day'=>$day,'count'=>$count+1],JSON_THROW_ON_ERROR));
        return $slot;
    } finally { fclose($gate); }
}

function rotation_input_error(string $text): void { throw new DomainException($text); }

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
        $maps=0;
        for ($i=0;$i<$zip->numFiles;++$i) {
            $name=$zip->getNameIndex($i);
            if (is_string($name) && preg_match('~^maps/[^/\\\\]+\.[pP][mM][sS]$~D',$name)) ++$maps;
        }
        if ($maps<1 || $maps>16) rotation_input_error(rot_label('Include between 1 and 16 PMS files in maps/.','Umieść od 1 do 16 plików PMS w katalogu maps/.'));
    } finally { $zip->close(); }
}

function rotation_upload(string $dir,int $sid,array $policy): string
{
    if (!rotation_can_upload($policy) || !csrf_ok()) rotation_input_error(t('form_expired'));
    if (captcha_for('upload')) { $valid=captcha_valid('upload'); }
    else {
        $nonce=post_str('nonce',24);
        $entry=$_SESSION['report_challenges'][$nonce] ?? [];
        unset($_SESSION['report_challenges'][$nonce]);
        $valid=($entry['until'] ?? 0)>=time() && $entry['run']==='upload:'.$sid && hash_equals($entry['answer'],strtoupper(post_str('code',8)));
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
    $network=community_key('upload-network',login_address($_SERVER['REMOTE_ADDR'] ?? ''));
    $actor=$actor==='' ? $network : community_key('upload-account',$actor);
    $ledger=site_state_path('map-upload-quota-'.$sid.'.json');
    $lock=fopen($ledger.'.lock','c');
    if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Cannot lock upload quota');
    try {
        $now=time();
        $window=$policy['period']*['minutes'=>60,'hours'=>3600,'days'=>86400][$policy['unit']];
        $history=is_file($ledger)?json_decode(file_get_contents($ledger),true,16,JSON_THROW_ON_ERROR):[];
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
