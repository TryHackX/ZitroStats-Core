<?php
declare(strict_types=1);

function rotation_size(int $bytes): string
{
    return $bytes<1048576 ? number_format($bytes/1024,1).' KiB' : number_format($bytes/1048576,1).' MiB';
}

function rotation_upload_form(int $sid,array $policy): void
{
    if (!rotation_can_upload($policy)) return;
    $provider=captcha_for('upload');
    if (!$provider && !function_exists('imagepng')) return;
    echo '<details class="card"><summary>'.site_icon('upload').' '.h(rot_label('Submit a map package','Zgłoś paczkę map')).'</summary>'
        .'<form class="form site-settings" method="post" enctype="multipart/form-data">'.csrf_field()
        .'<label>ZIP · '.(int)$policy['size'].' MiB<input name="package" type="file" accept=".zip" required></label>'
        .'<small>maps/*.pms · scenery-gfx/ · textures/ · textures/edges/</small>';
    if ($provider) echo captcha_widget('upload').'<script defer src="'.h(CAPTCHA_PROVIDERS[$provider['provider']][3]).'"></script>';
    else {
        $nonce=local_challenge('upload:'.$sid);
        echo '<input type="hidden" name="nonce" value="'.h($nonce).'"><label>'.h(t('report_code'))
            .'<img width="166" height="48" alt="'.h(t('report_code')).'" src="'.h(url(['s'=>$sid,'p'=>'api','f'=>'reportimg','nonce'=>$nonce])).'">'
            .'<input name="code" minlength="6" maxlength="6" autocomplete="off" required></label>';
    }
    echo '<button class="primary">'.h(rot_label('Submit for review','Wyślij do sprawdzenia')).'</button></form></details>';
}

// Copy compressed members from the worker's immutable ZIP. The response needs
// memory for one compressed image and the central directory, even on a large map.
function download_rotation_map(int $sid,string $dir,string $map): void
{
    $catalog=rotation_catalog($sid);
    $row=null;
    foreach ($catalog['rows'] ?? [] as $candidate) {
        if ($candidate['name']===$map) { $row=$candidate; break; }
    }
    if (!$row || empty($row['members'])) { page_error(404,t('not_found')); return; }
    if (!class_exists('ZipArchive')) { page_error(503,rot_label('The PHP ZIP extension is required.','Pobranie mapy wymaga rozszerzenia PHP ZIP.')); return; }
    $zip=new ZipArchive();
    if ($zip->open($dir.'/rotation.zip',ZipArchive::RDONLY)!==true) { page_error(503,t('not_found')); return; }
    try {
        if (!$catalog['archive_id'] || $zip->getArchiveComment()!==$catalog['archive_id']) {
            page_error(503,rot_label('Rotation is being updated. Please retry.','Maplista jest aktualizowana. Spróbuj ponownie.')); return;
        }
        $entries=[]; $offset=0; $directory='';
        foreach (array_unique($row['members']) as $path) {
            $s=$zip->statName($path);
            if (!$s || !in_array($s['comp_method'],[0,8],true)) { page_error(503,t('not_found')); return; }
            $entries[]=[$path,$s['index'],$s['comp_method'],$s['crc'],$s['comp_size'],$s['size']];
        }
        $warning=implode("\n",$row['missing'] ?? []);
        if ($warning!=='') $entries[]=['missing-assets.txt',null,0,crc32($warning),strlen($warning),strlen($warning)];
        $headers=[];
        foreach ($entries as [$path,$index,$method,$crc,$packed,$size]) {
            // DOS epoch date (1980-01-01) and UTF-8 filenames.
            $fields=pack('vvvvvVVVv',20,0x800,$method,0,33,$crc,$packed,$size,strlen($path));
            $header="PK\x03\x04".$fields.pack('v',0).$path;
            $directory.="PK\x01\x02".pack('v',20).$fields.pack('vvvvVV',0,0,0,0,0,$offset).$path;
            $offset+=strlen($header)+$packed;
            if ($offset>=0xffffffff || $size>=0xffffffff) { page_error(413,t('not_found')); return; }
            $headers[]=$header;
        }
        $count=count($entries);
        $footer="PK\x05\x06".pack('vvvvVVv',0,0,$count,$count,strlen($directory),$offset,0);
        $head=$_SERVER['REQUEST_METHOD']==='HEAD';
        if (!$head && !($slot=rotation_download_slot($sid))) return;
        session_write_close();
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/zip');
        header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($map.'.zip'));
        header('Content-Length: '.($offset+strlen($directory)+strlen($footer)));
        header('Cache-Control: private, no-store');
        if ($head) return;
        foreach ($entries as $i=>[, $index,,,$packed]) {
            $bytes=$index===null ? $warning : $zip->getFromIndex($index,$packed,ZipArchive::FL_COMPRESSED);
            if ($bytes===false || strlen($bytes)!==$packed) return;
            echo $headers[$i],$bytes;
            unset($bytes);
        }
        echo $directory,$footer;
    } finally { $zip->close(); }
}

function page_maplist(): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD','POST'],true)) {
        header('Allow: GET, HEAD, POST'); page_error(405,t('not_found')); return;
    }
    $multi=all_servers_view();
    $sid=server_id();
    $servers=$multi?selected_servers():[$sid=>registered_servers()[$sid]];
    $dir=$multi?null:rotation_dir($sid);
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!$dir) { page_error(403,t('not_found')); return; }
        try {
            $id=rotation_upload($dir,$sid,rotation_policy($sid));
            flash('ok',rot_label('Package submitted','Paczka w kolejce').' · '.substr($id,0,8));
        } catch (DomainException $e) { flash('bad',$e->getMessage()); }
        redirect(url(['p'=>'maplist','s'=>$sid]));
    }
    $thumb=get_str('image',64);
    if ($thumb!=='') {
        if (!$dir || !preg_match('/^[a-f0-9]{64}$/D',$thumb) || !is_file($dir.'/thumbs/'.$thumb.'.png') || (!is_admin() && !in_array($thumb,array_column(rotation_catalog($sid)['rows'] ?? [],'thumb'),true))) { page_error(404,t('not_found')); return; }
        session_write_close();
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: image/png'); header('Cache-Control: private, max-age=86400');
        readfile($dir.'/thumbs/'.$thumb.'.png'); return;
    }
    $download=get_str('download',4);
    if ($download==='map' || $download==='txt') {
        if (!$dir || !($catalog=rotation_catalog($sid))) { page_error(404,t('not_found')); return; }
        if ($download==='map') { download_rotation_map($sid,$dir,get_str('map',120)); return; }
        $head=$_SERVER['REQUEST_METHOD']==='HEAD';
        if (!$head && !($slot=rotation_download_slot($sid))) return;
        session_write_close();
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="mapslist.txt"');
        header('Cache-Control: private, no-store');
        if ($head) return;
        echo implode("\r\n",array_column($catalog['rows'],'name'))."\r\n";
        return;
    }
    if ($download==='zip') {
        if (!$dir || !is_file($dir.'/rotation.zip') || !($f=fopen($dir.'/rotation.zip','rb'))) { page_error(404,t('not_found')); return; }
        $head=$_SERVER['REQUEST_METHOD']==='HEAD';
        if (!$head && !($slot=rotation_download_slot($sid))) { fclose($f); return; }
        session_write_close();
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="soldat-rotation-'.$sid.'.zip"');
        header('Content-Length: '.fstat($f)['size']);
        header('Cache-Control: private, no-store');
        if (!$head) fpassthru($f);
        fclose($f); return;
    }
    $title=rot_label('Map rotation','Maplista');
    // Creating the one-use challenge requires the open session. page_head releases it.
    ob_start();
    if ($dir) rotation_upload_form($sid,rotation_policy($sid));
    $uploadForm=ob_get_clean();
    page_head($title,'maplist');
    echo '<h1>'.site_icon('maps').' '.h($title).'</h1>';
    echo $uploadForm;
    $q=get_str('q',100);
    echo '<form method="get" class="filters"><input type="hidden" name="p" value="maplist"><input type="hidden" name="s" value="'.h(server_scope_param()).'">'
        .'<input type="search" name="q" value="'.h($q).'" aria-label="'.h(t('find_map')).'" placeholder="'.h(t('find_map')).'"><button>'.h(t('search')).'</button></form>';
    $matched=0;
    foreach ($servers as $id=>$server) {
        $catalog=rotation_catalog((int)$id);
        echo '<section class="card"><h2><a href="'.h(url(['p'=>'maplist','s'=>$id])).'">'.h($server['name']).'</a></h2>';
        if (!$catalog) { echo '<p class="dim">'.h(rot_label('Rotation has not been indexed.','Maplista czeka na indeksowanie.')).'</p></section>'; continue; }
        echo '<div class="filters"><span>'.count($catalog['rows']).' '.h(t('maps')).'</span><a class="action" href="'.h(url(['p'=>'maplist','s'=>$id,'download'=>'zip'])).'">'
            .site_icon('download').' '.h(rot_label('Download entire rotation','Pobierz całą rotację')).' · ZIP · '.h(rotation_size($catalog['zip_bytes'])).'</a>'
            .'<a class="action" href="'.h(url(['p'=>'maplist','s'=>$id,'download'=>'txt'])).'">'.site_icon('download').' '.h(rot_label('Download map list (TXT)','Pobierz pełną listę (TXT)')).'</a>';
        if (is_admin()) echo '<a href="'.h(url(['s'=>$id,'p'=>'admin','a'=>'maplist'])).'">'.h(rot_label('Manage rotation','Zarządzaj rotacją')).'</a>';
        echo '</div>';
        if ($catalog['issues']) echo '<small>'.h(rot_label('Package warnings','Uwagi do paczki')).' · '.(int)$catalog['issues'].' (missing-assets.txt)</small>';
        echo '</section>';
        if ($q==='') {
            $matched+=count($catalog['rows']);
        } else {
            foreach ($catalog['rows'] as $r) if (mb_stripos($r['name'],$q)!==false) ++$matched;
        }
    }
    [$off,$pages,$page,$per]=paging($matched,get_int('page',1),30);
    echo '<section class="card flush"><div class="scroll"><table class="list"><thead><tr><th>#</th>'.($multi?'<th>'.h(t('nav_server')).'</th>':'')
        .'<th>'.h(t('map')).'</th><th>PMS</th><th>'.h(rot_label('Dimensions','Wymiary')).'</th><th>'.h(rot_label('Polygons','Polygony')).'</th><th>'.h(rot_label('Assets','Zasoby')).'</th>'
        .'<th>'.h(rot_label('Download','Pobierz')).'</th>'.(is_admin()?'<th></th>':'').'</tr></thead><tbody>';
    $visible = iterator_to_array(rotation_page_rows($servers,$q,$off,$per), false);
    $byServer = $registered = [];
    foreach ($visible as [$id,,$r]) $byServer[$id][] = $r['name'];
    foreach ($byServer as $id=>$names) $registered[$id] = registered_map_names($id,$names);
    foreach ($visible as [$id,$rank,$r,$rev]) {
        $name = $registered[$id][mb_strtolower($r['name'])] ?? null;
        $caption = rotation_image($r,$id).'<strong>'.h($r['name']).'</strong>';
        $cell = $name === null ? '<span class="mapname">'.$caption.'</span>'
            : '<a class="mapname" href="'.h(url(['s'=>$id,'p'=>'map','map'=>$name])).'">'.$caption.'</a>';
        echo '<tr><td>'.$rank.'</td>'.($multi?'<td>'.h($servers[$id]['name']).'</td>':'').'<td>'.$cell;
        if (!empty($r['missing']) || isset($r['error'])) echo '<details><summary>'.h(rot_label('Missing or unreadable resources','Brakujące lub nieczytelne zasoby')).'</summary>'.h(implode(', ',$r['missing'] ?? [$r['error']])).'</details>';
        echo '</td><td>'.h(rotation_size($r['bytes'])).'</td><td>'.(isset($r['width'])?(int)$r['width'].' × '.(int)$r['height']:'—').'</td><td>'.(int)($r['polygons']??0).'</td>'
            .'<td>'.(int)$r['assets'].' · '.h(rotation_size($r['asset_bytes']??0)).'</td><td>'.(!empty($r['members'])?rotation_zip_link($id,$r['name']):'—').'</td>'.(is_admin()?'<td>'.rotation_button($id,$r['name'],$rev,true).'</td>':'').'</tr>';
    }
    echo '</tbody></table></div>'.pager($page,$pages,['p'=>'maplist','q'=>$q]).'</section>';
    if (!$matched) echo '<p class="dim">'.h(t('none_yet')).'</p>';
    page_foot();
}

// Keep rotation positions per server; materialize only the requested page.
function rotation_page_rows(array $servers,string $query,int $skip,int $limit): Generator
{
    foreach (array_keys($servers) as $id) {
        $catalog=rotation_catalog((int)$id);
        $rows=$catalog['rows'] ?? [];
        if ($query==='' && $skip>=count($rows)) {
            $skip-=count($rows);
            continue;
        }
        foreach ($rows as $i=>$row) {
            if ($query!=='' && mb_stripos($row['name'],$query)===false) continue;
            if ($skip>0) { --$skip; continue; }
            yield [$id,$i+1,$row,$catalog['revision']];
            if (--$limit===0) return;
        }
    }
}

function rotation_image(array $row,int $id): string
{
    $full=map_thumb($row['name'],'xs',$id);
    if ($full!=='' || empty($row['thumb'])) return $full;
    return '<img class="thumb xs" loading="lazy" decoding="async" width="160" height="120" alt="" src="'.h(url(['s'=>$id,'p'=>'maplist','image'=>$row['thumb']])).'">';
}

function rotation_admin(): void
{
    require_admin();
    $sid=server_id(); $dir=rotation_dir($sid);
    $target=['p'=>'admin','a'=>'maplist','s'=>$sid];
    $catalog=rotation_catalog($sid);
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $id=null;
        try {
            if (!$dir || !csrf_ok()) rotation_input_error(t('form_expired'));
            $action=post_str('action',12);
            if ($action==='policy') {
                $policy=['group'=>post_str('group',8),'unit'=>post_str('unit',8)];
                if (!in_array($policy['group'],['off','admins','members','all'],true) || !in_array($policy['unit'],['minutes','hours','days'],true)) rotation_input_error(t('invalid_server'));
                foreach (['count'=>100,'period'=>30,'size'=>64,'daily'=>1024] as $field=>$max) {
                    $v=filter_var($_POST[$field]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>$max]]);
                    if ($v===false) rotation_input_error(t('invalid_server'));
                    $policy[$field]=$v;
                }
                write_site_file('map-uploads-'.$sid.'.json',json_encode($policy,JSON_THROW_ON_ERROR));
                flash('ok',rot_label('Upload policy saved.','Zapisano zasady wysyłania.'));
            } elseif ($action==='downloads') {
                $policy=[];
                foreach (['parallel'=>[1,4],'daily'=>[0,1000000]] as $key=>[$min,$max]) {
                    $value=filter_var($_POST[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
                    if ($value===false) rotation_input_error(t('adm_bad_action'));
                    $policy[$key]=$value;
                }
                write_site_file('map-downloads-'.$sid.'.json',json_encode($policy,JSON_THROW_ON_ERROR));
                flash('ok',rot_label('Download limits saved.','Zapisano limity pobierania.'));
            } else {
                if (!in_array($action,['replace','add','remove','approve','reject'],true) || !$catalog) rotation_input_error(t('adm_bad_action'));
                $rev=post_str('revision',64);
                if (($action!=='reject') && !hash_equals($catalog['revision'],$rev)) rotation_input_error(rot_label('The rotation changed. Refresh first.','Rotacja zmieniła się. Odśwież stronę.'));
                $job=['action'=>$action,'revision'=>$rev];
                if ($action==='replace') {
                    $text=$_POST['names']??'';
                    if (!is_string($text) || strlen($text)>1048576) rotation_input_error(t('adm_bad_action'));
                    $job['names']=preg_split('/\R/u',trim($text),-1,PREG_SPLIT_NO_EMPTY);
                    if (!$job['names'] || count($job['names'])>20000) rotation_input_error(t('adm_bad_action'));
                } elseif ($action==='add' || $action==='remove') $job['name']=post_str('name',120);
                else {
                    $job['ref']=post_str('ref',32);
                    if (!preg_match('/^[a-f0-9]{32}$/D',$job['ref'])) rotation_input_error(t('adm_bad_action'));
                    $job['append']=isset($_POST['append']);
                }
                $id=rotation_queue($dir,$job);
                flash('ok',rot_label('Queued for the game host.','Wysłano do obsługi na serwerze gry.'));
            }
        } catch (DomainException $e) { flash('bad',$e->getMessage()); }
        redirect(url($target+($id?['job'=>$id]:[])));
    }
    $title=rot_label('Map rotation','Maplista');
    page_head($title,'admin'); admin_tabs('maplist');
    echo '<header class="rotation-heading"><h1>'.site_icon('maps').' '.h($title).' · '.h(server_name()).'</h1>'.rotation_link().'</header>';
    if (!$dir || !$catalog) {
        echo '<p class="note">'.h(rot_label('Configure rotation_dirs and start tools/map_rotation.py on the game host. See INSTALL-EN.md.','Ustaw rotation_dirs i uruchom tools/map_rotation.py na serwerze gry. Instrukcja jest w INSTALL-EN.md.')).'</p>'; page_foot(); return;
    }
    $job=get_str('job',32);
    if (preg_match('/^[a-f0-9]{32}$/D',$job)) {
        $p=$dir.'/jobs/'.$job.'.json';
        $result=is_file($p)?json_decode(file_get_contents($p),true):[];
        echo '<p class="note">'.h($result['message']??($result?rot_label('Processed','Przetworzono'):rot_label('Queued','W kolejce'))).'</p>';
    }
    $reload=is_file($dir.'/reload.json')?json_decode(file_get_contents($dir.'/reload.json'),true):[];
    if ($reload) {
        $labels=['pending'=>rot_label('Saved · awaiting confirmation from the game','Zapisano · oczekiwanie na potwierdzenie gry'),'loaded'=>rot_label('Loaded by the game','Gra potwierdziła wczytanie'),'conflict'=>rot_label('The list changed on disk','Lista zmieniła się na dysku')];
        echo '<p class="note">'.h($labels[$reload['status']]??'').'</p>';
    }
    $fields=csrf_field().'<input type="hidden" name="revision" value="'.h($catalog['revision']).'">';
    echo '<div class="rotation-admin"><div class="rotation-column"><section class="card"><h2>'.site_icon('maps').h(rot_label('Rotation order','Kolejność map')).' <small class="dim">'.count($catalog['rows']).'</small></h2><form class="rotation-editor" method="post">'.$fields
        .'<label>'.h(rot_label('One installed map per line','Jedna zainstalowana mapa na wiersz')).'<textarea rows="11" name="names" spellcheck="false" required>'.h(implode("\n",array_column($catalog['rows'],'name'))).'</textarea></label>'
        .'<button class="primary" name="action" value="replace">'.site_icon('save').h(rot_label('Save and reload','Zapisz i wczytaj')).'</button></form>'
        .'<form method="post" class="rotation-add">'.$fields.'<label>'.h(rot_label('Installed map','Zainstalowana mapa')).'<input required name="name" maxlength="120" placeholder="'.h(t('find_map')).'" list="installed-maps"></label><datalist id="installed-maps">';
    echo '</datalist><template id="rotation-names">'.h(implode("\n",$catalog['installed'])).'</template><button name="action" value="add">'.site_icon('add').h(rot_label('Add to rotation','Dodaj do rotacji')).'</button></form></section>';
    rotation_admin_reviews($dir,$fields);
    $limits=rotation_download_policy($sid);
    echo '</div><div class="rotation-column"><section class="card"><h2>'.site_icon('download').h(rot_label('Download limits','Limity pobierania')).'</h2>'
        .'<form method="post" class="rotation-policy">'.csrf_field()
        .'<label>'.h(rot_label('Concurrent downloads','Jednoczesne pobrania')).'<input type="number" name="parallel" min="1" max="4" required value="'.(int)$limits['parallel'].'"></label>'
        .'<label>'.h(rot_label('Downloads per day','Pobrania dziennie')).'<input type="number" name="daily" min="0" max="1000000" required value="'.(int)$limits['daily'].'"></label>'
        .'<small class="dim">'.h(rot_label('Shared by all visitors to this rotation. The daily count resets at 00:00 UTC. Set 0 for unlimited downloads per day.','Wspólne dla wszystkich pobierających z tej rotacji. Licznik odnawia się o 00:00 UTC. Ustaw 0, aby wyłączyć limit dzienny.')).'</small>'
        .'<button name="action" value="downloads">'.site_icon('save').h(rot_label('Save limits','Zapisz limity')).'</button></form></section>';
    $policy=rotation_policy($sid);
    echo '<section class="card"><h2>'.site_icon('upload').h(rot_label('Upload policy','Zasady wysyłania')).'</h2><form method="post" class="rotation-policy">'.csrf_field()
        .'<label>'.h(rot_label('Who may submit','Kto może wysyłać')).'<select name="group">';
    foreach (['off'=>rot_label('Disabled','Wyłączone'),'admins'=>rot_label('Administrators','Administratorzy'),'members'=>rot_label('Signed-in players','Zalogowani gracze'),'all'=>rot_label('Everyone','Wszyscy')] as $k=>$label)
        echo '<option value="'.$k.'"'.($k===$policy['group']?' selected':'').'>'.h($label).'</option>';
    echo '</select></label>';
    foreach (['count'=>[rot_label('Package limit','Limit paczek'),100],'period'=>[rot_label('Window length','Długość okresu'),30],'size'=>[rot_label('Maximum ZIP (MiB)','Maks. ZIP (MiB)'),64],'daily'=>[rot_label('MiB per 24 hours','MiB na 24 godziny'),1024]] as $key=>[$label,$max])
        echo '<label>'.h($label).'<input type="number" min="1" max="'.$max.'" name="'.$key.'" required value="'.(int)$policy[$key].'"></label>';
    echo '<label>'.h(rot_label('Window unit','Jednostka okresu')).'<select name="unit">';
    foreach (['minutes'=>'minuty','hours'=>'godziny','days'=>'dni'] as $u=>$pl)
        echo '<option value="'.$u.'"'.($policy['unit']===$u?' selected':'').'>'.h(rot_label($u,$pl)).'</option>';
    echo '</select></label><button name="action" value="policy">'.site_icon('save').h(rot_label('Save upload policy','Zapisz zasady wysyłania')).'</button></form></section></div></div>';
    page_foot();
}

function rotation_admin_reviews(string $dir,string $fields): void
{
    echo '<section class="card"><h2>'.h(rot_label('Map submissions','Zgłoszone paczki map')).'</h2>';
    $files=glob($dir.'/reviews/*.json')?:[];
    usort($files,static fn($a,$b)=>filemtime($b)<=>filemtime($a));
    [$off,$pages,$page,$per]=paging(count($files),get_int('reviewpage',1),12);
    if (!$files) echo '<p class="dim">'.h(t('none_yet')).'</p>';
    foreach (array_slice($files,$off,$per) as $file) {
        $r=json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
        echo '<details class="card"><summary>'.h(implode(', ',array_column($r['maps'],'name')) ?: substr($r['id'],0,8)).' · '.h($r['status']).' · '.h(rotation_size($r['bytes'])).'</summary>';
        if (!empty($r['error'])) echo '<p>'.h($r['error']).'</p>';
        foreach ($r['maps'] as $map) {
            echo '<p><img class="thumb xs" loading="lazy" alt="" src="'.h(url(['p'=>'maplist','s'=>server_id(),'image'=>$map['thumb']])).'"> <strong>'.h($map['name']).'</strong> · '.(int)$map['width'].' × '.(int)$map['height'].' · '.(int)$map['polygons'].' '.h(rot_label('polygons','polygonów')).' · '.count($map['assets']).' '.h(rot_label('assets','zasobów')).'</p>';
            if ($map['missing']) echo '<p>'.h(rot_label('Missing','Braki')).' · '.h(implode(', ',$map['missing'])).'</p>';
        }
        if ($r['conflicts']) echo '<p>'.h(rot_label('Conflicting files','Konflikty plików')).' · '.h(implode(', ',$r['conflicts'])).'</p>';
        echo '<ul>';
        foreach ($r['files'] as $name=>$item) echo '<li>'.h($name).' · '.h(rotation_size($item['bytes'])).'</li>';
        echo '</ul>';
        if ($r['status']==='pending') echo '<form method="post" class="filters">'.$fields.'<input type="hidden" name="ref" value="'.h($r['id']).'">'
            .'<label><input type="checkbox" name="append"> '.h(rot_label('Also add to rotation','Dopisz do rotacji')).'</label><button name="action" value="approve">'.h(rot_label('Approve and install','Zatwierdź i zainstaluj')).'</button><button name="action" value="reject">'.h(rot_label('Reject','Odrzuć')).'</button></form>';
        echo '</details>';
    }
    echo pager($page,$pages,['p'=>'admin','a'=>'maplist'],'','reviewpage').'</section>';
}
