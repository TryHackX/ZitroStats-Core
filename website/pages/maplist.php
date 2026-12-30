<?php
declare(strict_types=1);
require_once __DIR__.'/map-packages.php';

// One map of the rotation from the game folder. Where the website does not see that folder its members are copied, still
// compressed, out of the archive of the game host (rotation_archive): the response needs memory for one of them and the
// central directory, even on a large map.
function download_rotation_map(int $sid,string $map): void
{
    $catalog=rotation_catalog($sid);
    $row=null;
    foreach ($catalog['rows'] ?? [] as $candidate) {
        if ($candidate['name']===$map) { $row=$candidate; break; }
    }
    if (!$row || empty($row['members'])) { page_error(404,t('not_found')); return; }
    if ($files=rotation_map_files($sid,$row)) { map_zip_send($sid,$map,$files[0],array_merge($row['missing'] ?? [],$files[1])); return; }
    if (!($archive=rotation_archive($sid))) { page_error(404,t('not_found')); return; }
    if (!class_exists('ZipArchive')) { page_error(503,rot_label('The PHP ZIP extension is required.','Pobranie mapy wymaga rozszerzenia PHP ZIP.')); return; }
    $zip=new ZipArchive();
    if ($zip->open($archive,ZipArchive::RDONLY)!==true) { page_error(503,t('not_found')); return; }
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
        header('X-Robots-Tag: noindex, nofollow');
        if ($head) return;
        // at most ten minutes of sending: a client that reads too slowly gives the slot back
        $until=time()+600;
        foreach ($entries as $i=>[, $index,,,$packed]) {
            if (time()>=$until || connection_aborted()) return;
            $bytes=$index===null ? $warning : $zip->getFromIndex($index,$packed,ZipArchive::FL_COMPRESSED);
            if ($bytes===false || strlen($bytes)!==$packed) return;
            echo $headers[$i],$bytes;
            flush();
            unset($bytes);
        }
        echo $directory,$footer;
    } finally { $zip->close(); }
}

// The whole rotation as one ZIP, made of the files of the game folder while it is sent (lib/rotation.php
// rotation_pack_files); where the website does not see them, the archive of the game host.
function download_rotation(int $sid): void
{
    $layout=rotation_pack_layout($sid);
    $archive=$layout===null ? rotation_archive($sid) : null;
    if ($layout===null && $archive===null) {
        if (rotation_pack_state($sid)['fresh']) { page_error(404,t('not_found')); return; }
        rotation_pack_refresh_later($sid);
        header('Retry-After: 120');
        page_error(503,t('allmaps_pack_wait'));
        return;
    }
    // the archive server sends it (tools/pack_server.py, by the same limits); PHP does while that server is down
    if ($layout!==null && allmaps_pack_server()!=='' && allmaps_pack_server_up()) {
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('Location: '.allmaps_pack_link($sid,'rotation'),true,303);
        rotation_hit($sid,'download');
        return;
    }
    $f=$archive!==null ? fopen($archive,'rb') : null;
    if ($f===false) { page_error(404,t('not_found')); return; }
    $stat=$f ? fstat($f) : null;
    $size=$f ? (int)$stat['size'] : $layout['size'];
    $etag='"'.($f ? 'z'.$size.'-'.(int)$stat['mtime'] : $layout['etag']).'"';
    // a download that broke off goes on (Range, checked with If-Range against the archive's ETag)
    $part=download_range($size,$etag);
    if ($part===null) { header('Content-Range: bytes */'.$size); http_response_code(416); return; }
    $head=$_SERVER['REQUEST_METHOD']==='HEAD';
    if (!$head && !($slot=rotation_download_slot($sid,ALLMAPS_PACK_SECONDS+300))) return;
    // a download from its first byte (not a resumed one) counts once a day for a visitor
    if (!$head && $part[0]===0) rotation_hit($sid,'download');
    zip_download_headers('attachment; filename="soldat-rotation-'.$sid.'.zip"',$etag,$size,$part);
    if ($head) return;
    // hundreds of megabytes: as long as the archives of All maps may take, but a client too slow for that is let go
    if ($f) send_file_part($f,$part[0],$part[1]-$part[0]+1,ALLMAPS_PACK_SECONDS,ALLMAPS_PACK_MIN_RATE);
    elseif (zip_stored_send($layout,$part[0],$part[1],ALLMAPS_PACK_SECONDS,ALLMAPS_PACK_MIN_RATE)==='changed') pack_forget('rotation',$sid);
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
        // a package goes to the server that takes the packages of the page's servers (map_files_upload_targets):
        // the lead of shared map files from the page of every shared server, and from the view of several servers ("to":
        // the target chosen in the form, needed only when there are several)
        $targets=map_files_upload_targets(array_keys($servers));
        $to=(int)post_str('to',10);
        // (a ZIP above post_max_size leaves $_POST empty: its error comes from the first)
        if (!isset($targets[$to])) $to=!isset($_POST['to']) && (count($targets)===1 || !$_POST) ? (int)array_key_first($targets) : 0;
        $toDir=$to>0 ? rotation_dir($to) : null;
        if (!$toDir) { page_error(403,t('not_found')); return; }
        // none open to this visitor: the first of all, for the refusal
        rotation_submit_package($toDir,$to,(int)array_key_first(rotation_upload_targets(array_keys($servers)) ?: $targets));
        return;
    }
    $receipt=get_str('receipt',64);
    // the receipt of a package this browser sent from a page of these servers (held by their target)
    $receiptSid=$receipt!=='' ? rotation_receipt_server(array_keys($servers),$receipt) : null;
    $receiptDir=$receiptSid!==null ? rotation_dir($receiptSid) : null;
    if ($receipt!=='' && !$receiptDir) { page_error(404,t('not_found')); return; }
    if ($receipt!=='' && rotation_wants_json()) { rotation_json(rotation_receipt_status($receiptDir,$receipt)); return; }
    $thumb=get_str('image',64);
    if ($thumb!=='') {
        if (!$dir || !preg_match('/^[a-f0-9]{64}$/D',$thumb) || !is_file($dir.'/thumbs/'.$thumb.'.png')) { page_error(404,t('not_found')); return; }
        if (!is_admin() && !hash_equals(rotation_image_signature($sid,$thumb),get_str('sig',64))
            && !in_array($thumb,array_column(rotation_catalog($sid)['rows'] ?? [],'thumb'),true)) { page_error(404,t('not_found')); return; }
        session_write_close();
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: image/png'); header('Cache-Control: private, max-age=86400');
        readfile($dir.'/thumbs/'.$thumb.'.png'); return;
    }
    $download=get_str('download',4);
    if ($download==='map' || $download==='txt') {
        if (!$dir || !($catalog=rotation_catalog($sid))) { page_error(404,t('not_found')); return; }
        if ($download==='map') { download_rotation_map($sid,get_str('map',120)); return; }
        // the list is a few kilobytes: outside the slots and the daily limit of the map files
        $head=$_SERVER['REQUEST_METHOD']==='HEAD';
        session_write_close();
        while (ob_get_level()) ob_end_clean();
        header('X-Robots-Tag: noindex, nofollow');
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="mapslist.txt"');
        header('Cache-Control: private, no-store');
        if ($head) return;
        rotation_hit($sid,'download');
        echo rotation_list_text($catalog);
        return;
    }
    if ($download==='zip') {
        if ($dir) download_rotation($sid);
        else page_error(404,t('not_found'));
        return;
    }
    // a random order to look around in: its draw stands in the address (lib/util.php draw_or_new)
    $draw=get_str('order',320)==='random' ? draw_or_new() : 0;
    $title=rot_label('Map rotation','Maplista');
    // Creating the one-use challenge requires the open session. page_head releases it.
    ob_start();
    // on the view of several servers too, and on the page of a server whose packages go to its lead
    rotation_upload_form(array_keys($servers));
    $uploadForm=ob_get_clean();
    if ($uploadForm!=='' || $receipt!=='') header('Cache-Control: private, no-store');
    foreach (array_keys($servers) as $id) if (rotation_index((int)$id)['count']) rotation_hit((int)$id,'view');
    page_head($title,'maplist');
    echo page_title('<h1>'.site_icon('maplist').h($title).'</h1>');
    if ($receipt!=='') rotation_receipt_card($receiptDir,$receiptSid,$receipt);
    echo $uploadForm;
    if ($uploadForm!=='' || $receipt!=='') echo '<script defer src="'.h(asset('map-packages.js')).'"></script>';
    $q=get_str('q',100);
    // the headers sort the table (several at once, as the lists of maps): the place in the rotation, the
    // name, the rating, the file's size, the dimensions (by the area, width times height), the polygons, the assets
    $rated = has_table('zs_web_ratings');
    $columns = ['pos'=>'pos','name'=>'name','pms'=>'bytes','size'=>'area','polygons'=>'polygons','assets'=>'assets'];
    if ($rated) $columns['rating'] = 'rating';
    $order = table_order($columns);
    // only the maps with published teleports or launch pads (lib/tele.php)
    $teleOn = tele_ready();
    $tele = $teleOn && get_str('tele',1)==='1' ? '1' : '';
    // only the maps nobody has finished yet, on the climb servers shown
    $taken = climb_taken_maps(array_keys($servers));
    $free = $taken && get_str('free',1)==='1' ? '1' : '';
    $params = ['p'=>'maplist','q'=>$q,'order'=>$draw ? 'random' : order_param($order),'tele'=>$tele,'free'=>$free];
    $orders = [''=>t('order_server'),'name'=>t('allmaps_sort_az'),'-name'=>t('allmaps_sort_za')]+($rated ? ['-rating'=>t('allmaps_sort_rated')] : [])
        +['-size'=>t('allmaps_sort_area'),'size'=>t('allmaps_sort_areaup'),'-polygons'=>t('allmaps_sort_polys'),'polygons'=>t('allmaps_sort_polysup'),'random'=>t('allmaps_sort_random')];
    $chips = ($taken ? '<a class="chip'.($free!==''?' on':'').'" href="'.h(url(array_replace($params,['free'=>$free===''?'1':'']))).'" aria-pressed="'.($free!==''?'true':'false')
            .'" title="'.h(t('maps_free_hint')).'">'.site_icon('flag').' '.h(t('maps_free')).'</a>' : '')
        .($teleOn ? tele_filter_chip(array_replace($params,['tele'=>$tele===''?'1':'']),$tele!=='') : '');
    // the search of the other lists (lib/list_search.php), not a narrower one of its own
    echo '<div class="toolbar">'.list_search('maplist',$q,t('find_map'),['order'=>$params['order'],'tele'=>$tele,'free'=>$free])
        .order_field($params,$orders).($chips!=='' ? '<div class="filters">'.$chips.'</div>' : '').'</div>';
    $hits=rotation_hits(array_keys($servers));
    $now=[];
    foreach ($servers as $id=>$server) {
        $catalog=rotation_catalog((int)$id);
        // the server's rotation: its size and the downloads of all of it, and the admin's way to its management
        echo '<section class="card rotation-bar"><div class="rotation-bar-head"><h2>'.site_icon('server').'<a href="'.h(url(['p'=>'maplist','s'=>$id])).'">'.h($server['name']).'</a></h2>';
        if (!$catalog) { echo '<span class="dim">'.h(rot_label('Rotation has not been indexed.','Maplista czeka na indeksowanie.')).'</span></div></section>'; continue; }
        echo '<span class="rotation-bar-count">'.h(t('maps')).': <strong>'.fmt_num(count($catalog['rows'])).'</strong></span>'
            .(($stats=list_stats($hits[(int)$id]))!=='' ? '<span class="ml-card-stats small rotation-bar-stats">'.$stats.'</span>' : '').'</div><div class="rotation-bar-actions">'
            .rotation_zip_button((int)$id)
            .'<a class="btn small" rel="nofollow" href="'.h(url(['p'=>'maplist','s'=>$id,'download'=>'txt'])).'">'.site_icon('file').' '.h(rot_label('Map list (TXT)','Lista map (TXT)')).'</a>';
        if (is_admin()) echo '<a class="btn small" href="'.h(url(['s'=>$id,'p'=>'admin','a'=>'maplist'])).'">'.site_icon('settings').' '.h(rot_label('Manage rotation','Zarządzaj rotacją')).'</a>';
        echo '</div>';
        if ($catalog['issues']) echo '<small class="dim rotation-bar-note">'.site_icon('flag').' '.h(rot_label('Package warnings','Uwagi do paczki')).' · '.(int)$catalog['issues'].' (missing-assets.txt)</small>';
        // the map being played and the next one stand out in the list
        $now[(int)$id]=array_map(static fn(string $m): string => mb_strtolower($m,'UTF-8'),server_live_maps((int)$id));
        echo rotation_order_words((int)$id,$now[(int)$id],!$multi && $q==='' && !$order && !$draw && $tele==='' && $free==='').'</section>';
    }
    $records = array_values(ordered_records(rotation_rows($servers,$q,isset($order['rating'])),$order,$columns));
    if ($draw) $records = draw_order($records,$draw,static fn(array $v): string => $v['id'].':'.$v['pos'].':'.$v['name']);
    if ($free!=='') $records = array_values(array_filter($records,static fn($v)=>isset($taken[$v['id']]) && !isset($taken[$v['id']][mb_strtolower($v['name'],'UTF-8')])));
    $teleMaps = [];
    if ($teleOn) {
        $all = [];
        foreach ($records as $v) $all[$v['id']][] = $v['name'];
        foreach ($all as $id=>$names) $teleMaps[$id] = tele_published_for((int)$id,$names);
        if ($tele!=='') $records = array_values(array_filter($records,static fn($v)=>isset($teleMaps[$v['id']][mb_strtolower($v['name'],'UTF-8')])));
    }
    $matched = count($records);
    [$off,$pages,$page,$per]=paging($matched,get_int('page',1),30);
    $visible = array_slice($records,$off,$per);
    $head = static fn(string $key,string $label,string $class='') => order_header($key,$label,$order,$params,$class);
    // a phone shows a card a map (table.stack-sm: app.js gives every cell the words of its column)
    echo '<section class="card flush"><div class="scroll"><table class="list stack-sm"><thead><tr>'.$head('pos','#','cell-rank').($multi?'<th>'.h(t('nav_server')).'</th>':'')
        .$head('name',t('map')).($rated?$head('rating',t('stars_map')):'').$head('pms','PMS').$head('size',rot_label('Dimensions','Wymiary'))
        .$head('polygons',rot_label('Polygons','Polygony')).$head('assets',rot_label('Assets','Zasoby'))
        .'<th class="row-actions">'.h(array_filter(array_keys($servers),'map_change_on') ? t('col_actions') : rot_label('Download','Pobierz')).'</th></tr></thead><tbody>';
    $byServer = $registered = [];
    foreach ($visible as $v) $byServer[$v['id']][] = $v['name'];
    $kinds = [];
    foreach ($byServer as $id=>$names) {
        $registered[$id] = registered_map_names($id,$names);
        $kinds[$id] = climb_map_kinds((int)$id,$names);
    }
    // the hearts (a guest gets the link to the sign-in) and the ratings of the page: one query a server
    $favs = $scores = $mine = [];
    if (community_heart_mode() === 'toggle') foreach ($byServer as $id=>$names) $favs[$id] = community_fav_marks($id,$names);
    if ($rated) foreach ($byServer as $id=>$names) {
        $scores[$id] = map_list_scores(array_map(static fn($n)=>['name'=>$n],$names),'name',[(int)$id]);
        $mine[$id] = rating_map_votes((int)$id,$names);
    }
    foreach ($visible as ['id'=>$id,'pos'=>$rank,'row'=>$r]) {
        $name = $registered[$id][mb_strtolower($r['name'])] ?? null;
        $caption = '<strong>'.h($r['name']).'</strong>';
        // every map of the rotation links to its page (one without statistics opens its file's page)
        $caption = '<a href="'.h(url(['s'=>$id,'p'=>'map','map'=>$name ?? $r['name']])).'">'.$caption.'</a>';
        $playing = array_search(mb_strtolower($r['name'],'UTF-8'),$now[$id] ?? [],true);
        if ($playing!==false) $caption .= ' <span class="badge '.($playing==='map' ? 'ok' : 'info').'">'.h(t($playing==='map' ? 'rot_now' : 'rot_next')).'</span>';
        $cell = '<span class="mapname">'.map_preview_link($r['name'],$id,rotation_image($r,$id),null,true).$caption
            .climb_kind_label($kinds[$id][mb_strtolower($r['name'],'UTF-8')] ?? null).tele_badge($teleMaps[$id][mb_strtolower($r['name'],'UTF-8')] ?? null)
            .map_acts(community_list_heart((int)$id,$r['name'],$favs[$id] ?? []),list_add_button((int)$id,$r['name'])).'</span>';
        echo '<tr'.($multi ? '' : ' id="rot-'.$rank.'"').'><td class="cell-rank">'.$rank.'</td>'.($multi?'<td>'.h($servers[$id]['name']).'</td>':'').'<td class="cell-main">'.$cell;
        if (!empty($r['missing']) || isset($r['error'])) echo '<details><summary>'.h(rot_label('Missing or unreadable resources','Brakujące lub nieczytelne zasoby')).'</summary>'.h(implode(', ',$r['missing'] ?? [map_check_error_text((string)$r['error'])])).'</details>';
        echo '</td>'.($rated?'<td class="map-score">'.map_list_stars($scores[$id] ?? [],$r['name'],[(int)$id],$mine[$id] ?? []).'</td>':'').'<td>'.h(rotation_size($r['bytes'])).'</td><td>'.(isset($r['width'])?(int)$r['width'].' × '.(int)$r['height']:'—').'</td><td>'.(int)($r['polygons']??0).'</td>'
            .'<td>'.(int)$r['assets'].' · '.h(rotation_size($r['asset_bytes']??0)).'</td><td class="row-actions"><div class="row-buttons">'
            .(!empty($r['members'])?rotation_zip_link($id,$r['name'],true):'<span class="dim">—</span>').(is_admin()?rotation_button((int)$id,$r['name']):'').map_change_button((int)$id,$r['name'],null,true).'</div></td></tr>';
    }
    echo '</tbody></table></div>'.pager($page,$pages,$params+['draw'=>$draw ?: '']).'</section>';
    if (!$matched) echo '<p class="dim">'.h(t('none_yet')).'</p>';
    page_foot();
}

// The rows of the rotations of $servers that match $query, in the rotations' order, with the keys the table sorts
// by: the area of a map for its dimensions, its assets with their bytes, and its mean rating ($ratings: one query
// a server for the sums of all its maps; null without a vote, last in either direction)
function rotation_rows(array $servers,string $query,bool $ratings): array
{
    $out=[];
    foreach (array_keys($servers) as $id) {
        $catalog=rotation_catalog((int)$id);
        $means=[];
        if ($ratings) foreach (rows(map_rating_totals_sql([(int)$id])) as $v) {
            $means[(string)$v['rating_target']]=(int)$v['score_sum']/max(1,(int)$v['vote_count']);
        }
        // the places of the order the game drew; a map that is not in it yet stands after all of them
        $places=rotation_game_order((int)$id)['places'] ?? [];
        $list=[];
        foreach ($catalog['rows'] ?? [] as $i=>$row) {
            $lower=mb_strtolower((string)$row['name'],'UTF-8');
            $pos=!$places ? $i+1 : (empty($places[$lower]) ? 1000000+$i : array_shift($places[$lower]));
            $list[$pos]=[$pos>=1000000 ? null : $pos,$row];
        }
        if ($places) ksort($list,SORT_NUMERIC);
        $n=0;
        foreach ($list as [$pos,$row]) {
            $n=$pos ?? $n+1;
            if ($query!=='' && mb_stripos($row['name'],$query)===false) continue;
            $out[]=['id'=>(int)$id,'pos'=>$n,'row'=>$row,'name'=>(string)$row['name'],
                'bytes'=>(int)($row['bytes'] ?? 0),'area'=>isset($row['width'],$row['height']) ? (int)$row['width']*(int)$row['height'] : null,
                'polygons'=>isset($row['polygons']) ? (int)$row['polygons'] : null,
                'assets'=>[(int)($row['assets'] ?? 0),(int)($row['asset_bytes'] ?? 0)],
                'rating'=>$means[mb_strtolower((string)$row['name'],'UTF-8')] ?? null];
        }
    }
    return $out;
}

// The line of the rotation's bar about its order: the game's own random one with the time it was drawn, or the order of the list;
// $now: the map being played and the next one (lower case); $links: they lead to their places in the list below.
function rotation_order_words(int $sid,array $now,bool $links): string
{
    $order=rotation_game_order($sid);
    $mode=game_setting_value($sid,'MapVote.ShuffleMapList');
    if (!$order && $mode===null) return '';
    $words=$order ? t('rot_order_random',date('Y-m-d H:i',$order['at'])).($order['next']>time() ? ' '.t('rot_order_next',date('Y-m-d H:i',$order['next'])) : ($order['next'] ? ' '.t('rot_order_due') : ''))
        : t($mode==='off' ? 'rot_order_list' : 'rot_order_unknown');
    $out='';
    if ($links && isset($now['map'])) {
        $places=$order['places'] ?? [];
        if (!$places) foreach (array_keys(rotation_index($sid)['maps']) as $i=>$name) $places[$name]=[$i+1];
        foreach ($now as $which=>$name) {
            if (!isset($places[$name])) continue;
            $place=(int)$places[$name][0];
            $out.=' · '.h(t($which==='map' ? 'rot_now' : 'rot_next')).': <a href="'.h(url(['p'=>'maplist','page'=>(int)ceil($place/30)]).'#rot-'.$place).'">'
                .h(rotation_map_name($sid,$name) ?? $name).' (#'.fmt_num($place).')</a>';
        }
    }
    return '<small class="dim rotation-bar-note rotation-bar-order">'.site_icon('maplist').' '.h($words).$out.'</small>';
}

function rotation_image(array $row,int $id): string
{
    if (empty($row['thumb'])) return map_thumb($row['name'],'xs',$id);
    $src=thumb_source($row['name'],$id);
    if ($src && filesize($src[0]) === $row['bytes'] && file_sha256($src[0]) === $row['thumb']) {
        return map_thumb($row['name'],'xs',$id);
    }
    return '<img class="thumb xs" loading="lazy" decoding="async" width="160" height="120" alt="" src="'.h(url([
        's'=>$id,'p'=>'maplist','image'=>$row['thumb'],'sig'=>rotation_image_signature($id,$row['thumb'])
    ])).'">';
}

// A public rotation row authorizes its own thumbnail. Do not decode a large catalog
// for every image on a page. Older links fall back to the current membership check.
function rotation_image_signature(int $sid,string $thumb): string
{
    $catalog = rotation_dir($sid).'/catalog.json';
    return community_key('rotation-thumbnail',(string)$sid.'|'.(int)@filemtime($catalog).'|'.$thumb);
}

// $submissions: the page of the players' map packages (Admin -> Map submissions); its decisions are the
// rotation's actions below and come back to it
function rotation_admin(bool $submissions=false): void
{
    // a moderator decides about the packages as far as the admins let the moderators (pages/moderate.php, lib/rights.php)
    $mod=$submissions && !is_admin() && mod_may('mod_packs');
    if (!$mod) require_admin();
    $sid=server_id(); $dir=rotation_dir($sid);
    $target=$submissions ? packages_page($sid) : ['p'=>'admin','a'=>'maplist','s'=>$sid];
    $job=get_str('job',32);
    if ($submissions && get_str('removed',32)!=='') { rotation_removed_send($dir,get_str('removed',32)); return; }
    // what became of the request just sent: asked again and again by the page itself (assets/panel.js)
    $state=$dir && $job!=='' ? rotation_job_state($dir,$job) : ['status'=>'gone'];
    if ($job!=='' && $_SERVER['REQUEST_METHOD']==='GET' && rotation_wants_json()) {
        rotation_json(['status'=>$state['status'],'message'=>map_check_error_text((string)($state['message']??'')),'text'=>rotation_job_text($state)]);
        return;
    }
    // the place in the queue of the packages, for the page after a decision
    $view=in_array(get_str('all',1),['1','2'],true) ? (int)get_str('all',1) : 0;
    $keep=$submissions ? ['all'=>$view ?: null,'reviewpage'=>get_int('reviewpage',1)>1 ? get_int('reviewpage',1) : null] : [];
    $catalog=rotation_catalog($sid);
    $typed=null;    // the list of the editor when it could not be sent: it stays in the field
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $id=null;
        try {
            if (!$dir || !csrf_ok()) rotation_input_error(t('form_expired'));
            $action=post_str('action',12);
            if ($mod && !mod_may(PACKAGE_RIGHTS[$action] ?? '')) rotation_input_error(t('mod_denied'));
            if ($action==='policy') {
                $policy=['group'=>post_str('group',8),'unit'=>post_str('unit',8)];
                if (!in_array($policy['group'],['off','admins','members','all'],true) || !in_array($policy['unit'],['minutes','hours','days'],true)) rotation_input_error(t('invalid_server'));
                foreach (['count'=>100,'period'=>30,'size'=>64,'daily'=>1024] as $field=>$max) {
                    $v=filter_var($_POST[$field]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>$max]]);
                    if ($v===false) rotation_input_error(t('invalid_server'));
                    $policy[$field]=$v;
                }
                rotation_policy_save($sid,$policy);
                flash('ok',rot_label('Upload policy saved.','Zapisano zasady wysyłania.'));
            } elseif ($action==='undo') {
                // "Restore": the removal has not reached the game host yet and never will
                $undone=rotation_cancel($dir,post_str('job',32));
                if ($undone===null) rotation_input_error(rot_label('Too late: the game host has taken the removal already.','Za późno: serwer gry przyjął już usunięcie.'));
                rotation_log($sid,['what'=>'undo','map'=>(string)($undone['name']??'')]);
                $message=rot_label('Restored: the map stays in the rotation.','Przywrócono: mapa zostaje w rotacji.');
                if (rotation_wants_json()) { rotation_json(['ok'=>true,'message'=>$message]); return; }
                flash('ok',$message);
            } elseif ($action==='downloads') {
                $policy=[];
                foreach (['parallel'=>[1,4],'daily'=>[0,1000000]] as $key=>[$min,$max]) {
                    $value=filter_var($_POST[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
                    if ($value===false) rotation_input_error(t('adm_bad_action'));
                    $policy[$key]=$value;
                }
                write_site_file('map-downloads-'.$sid.'.json',json_encode($policy,JSON_THROW_ON_ERROR));
                rotation_log($sid,['what'=>'downloads','detail'=>$policy]);
                flash('ok',rot_label('Download limits saved.','Zapisano limity pobierania.'));
            } elseif ($action==='shelve' || $action==='unshelve') {
                $index=rotation_review_index($dir);
                $ref=post_str('ref',32);
                if (!in_array($index[$ref][1]??'',['approved','rejected'],true)) rotation_input_error(rot_label('The submission changed. Refresh first.','Paczka zmieniła się. Odśwież stronę.'));
                rotation_shelve($sid,$index,$ref,$action==='shelve');
                if ($mod) package_mod_log($sid,$dir,$action,$ref);
                flash('ok',$action==='shelve' ? rot_label('Taken off the list. Its maps stay as they are; the package is under "Off the list".','Usunięto z listy. Mapy zostają bez zmian, a paczka jest w karcie „Usunięte”.')
                    : rot_label('The package is on the list again.','Paczka wróciła na listę.'));
            } elseif ($action==='uninstall') {
                // (a moderator has no password of the panel: the question of the button, and 30 days to take the maps back)
                if (!$mod && ($why=admin_reauth())!=='') rotation_input_error($why);
                $id=rotation_package_uninstall($dir,$sid,post_str('ref',32),post_str('map',120));
                if ($mod) package_mod_log($sid,$dir,$action,post_str('ref',32),post_str('map',120));
                flash('ok',rot_label('Queued for the game host.','Wysłano do obsługi na serwerze gry.'));
            } else {
                if (!in_array($action,['replace','add','remove','approve','reject','deduplicate'],true) || !$catalog) rotation_input_error(t('adm_bad_action'));
                $rev=post_str('revision',64);
                $job=['action'=>$action,'revision'=>$rev];
                if ($action==='replace') {
                    $text=$_POST['names']??'';
                    if (!is_string($text) || strlen($text)>1048576) rotation_input_error(t('adm_bad_action'));
                    $job['names']=rotation_typed_names($text);
                    if (!$job['names'] || count($job['names'])>20000) rotation_input_error(t('adm_bad_action'));
                    // only a whole list needs the list the admin saw: the others change some names of it as it is then
                    $problem=rotation_typed_problem($catalog,$job['names'],$rev,rotation_typed_names($_POST['was']??''));
                    if ($problem!=='') {
                        $typed=$text;
                        rotation_input_error($problem);
                    }
                } elseif ($action==='add') {
                    $name=post_str('name',120);
                    if ($name==='') rotation_input_error(t('adm_bad_action'));
                    $id=rotation_add_map($sid,$name,request_actor());
                    if (rotation_wants_json()) {
                        rotation_json(['job'=>$id,'message'=>sprintf(rot_label('%s waits for the game host: it joins the rotation in a moment.','%s czeka na serwer gry: za chwilę dołączy do rotacji.'),$name)]);
                        return;
                    }
                    flash('ok',rot_label('Queued for the game host.','Wysłano do obsługi na serwerze gry.'));
                    redirect(url($target+['job'=>$id]));
                } elseif ($action==='remove') {
                    $job['name']=post_str('name',120);
                    if ($job['name']==='') rotation_input_error(t('adm_bad_action'));
                    // a removal waits ROTATION_UNDO_SECONDS in the inbox: "Restore" cancels it until then
                    $job['not_before']=time()+ROTATION_UNDO_SECONDS;
                } else {
                    $job['ref']=post_str('ref',32);
                    if (!preg_match('/^[a-f0-9]{32}$/D',$job['ref'])) rotation_input_error(t('adm_bad_action'));
                    $job['confirm_updates']=isset($_POST['confirm_updates']);
                    // the maps chosen with missing files go in without them (rotation_package_choices checks both)
                    $job['confirm_missing']=isset($_POST['confirm_missing']);
                    if ($action==='approve') {
                        // a choice for each map, and the other servers that get the chosen maps too
                        $job['maps']=rotation_package_choices($dir,$job['ref']);
                        $job['append']=in_array('rotation',$job['maps'],true);
                        $copies=rotation_package_copies($dir,$sid,$job['ref'],$job['maps']);
                    }
                }
                try {
                    $id=rotation_queue($dir,$job);
                } catch (Throwable $e) {
                    // the approval here did not go through: its copies for the other servers go back
                    if (!empty($copies)) rotation_package_copies_undo($copies);
                    throw $e;
                }
                rotation_log($sid,rotation_log_entry($dir,$catalog,$job)+['job'=>$id]+(!empty($copies) ? ['to'=>array_keys($copies)] : []));
                if ($mod) package_mod_log($sid,$dir,$action,$job['ref']);
                // the sender hears why the package goes, unless that was told before (lib/notify_events.php; never fails the action)
                if ($action==='deduplicate') {
                    try {
                        $why=upload_refusal(read_json_file($dir.'/reviews/'.$job['ref'].'.json',[],16));
                        if ($why) upload_removed_tell($sid,$job['ref'],...$why);
                    } catch (Throwable $e) {
                        error_log('ZitroStats website: the notice of a removed package: '.$e->getMessage());
                    }
                }
                if (!empty($copies)) {
                    $names=array_intersect_key(rotation_other_servers($sid),$copies);
                    flash('ok',sprintf(rot_label('The chosen maps also go to: %s. Each game host checks and installs them on its own.',
                        'Wybrane mapy trafią także na: %s. Każdy serwer gry sprawdzi je i zainstaluje samodzielnie.'),implode(', ',$names)));
                }
                if ($action==='remove' && rotation_wants_json()) {
                    rotation_json(['job'=>$id,'until'=>$job['not_before'],'seconds'=>ROTATION_UNDO_SECONDS]);
                    return;
                }
                flash('ok',$action==='remove'
                    ? sprintf(rot_label('%s leaves the rotation after %d seconds, when the game host takes the change. Restore it below until then.','%s zniknie z rotacji po %d sekundach, gdy serwer gry przyjmie zmianę. Do tego czasu możesz to cofnąć niżej.'),$job['name'],ROTATION_UNDO_SECONDS)
                    : rot_label('Queued for the game host.','Wysłano do obsługi na serwerze gry.'));
            }
        } catch (DomainException $e) {
            if (rotation_wants_json()) { rotation_json(['error'=>$e->getMessage()],409); return; }
            flash('bad',$e->getMessage());
        } catch (Throwable $e) {
            error_log('ZitroStats website: '.$e->getMessage());
            if (rotation_wants_json()) { rotation_json(['error'=>t('failed')],500); return; }
            flash('bad',t('failed'));
        }
        if ($typed===null) redirect(url($target+['job'=>$id]+$keep).($id && $action==='deduplicate' ? '#package-reviews' : ''));
    }
    $title=rot_label('Map rotation','Maplista');
    if (get_str('history',1)==='1') {
        // the whole log of the changes (who, when, what), newest first
        $entries=rotation_log_entries($sid);
        [$off,$pages,$page,$per]=paging(count($entries),get_int('page',1));
        page_head(rot_label('Rotation history','Historia rotacji'),'admin'); admin_tabs('maplist');
        echo '<header class="rotation-heading"><h1>'.site_icon('history').h(rot_label('Rotation history','Historia rotacji')).' <span class="dim">'.h(server_name()).'</span></h1>'
            .head_tools('<a class="btn small" href="'.h(url($target)).'">'.site_icon('maps').' '.h($title).'</a>').'</header>'
            // without changes the note has the card's padding (a flush card has none: its table reaches the edges)
            .'<section class="card'.($entries ? ' flush' : '').'">'.rotation_log_table(array_slice($entries,$off,$per)).pager($page,$pages,$target+['history'=>1]).'</section>';
        page_foot();
        return;
    }
    $note=rotation_job_note($state,url($target+['job'=>$job]+$keep));
    if ($submissions) {
        rotation_submissions($sid,$dir,$catalog,$target,$note,$view);
        return;
    }
    page_head($title,'admin'); admin_tabs('maplist');
    echo '<header class="rotation-heading"><h1>'.site_icon('maplist').h($title).' <span class="dim">'.h(server_name()).'</span></h1>'.head_tools(rotation_link()).'</header>';
    echo requests_admin_note($sid,'rotation').requests_admin_note($sid,'unrotate');
    // the packages of the players have a page of their own; here only how many wait
    $subs=$dir?rotation_submissions_waiting($dir):0;
    if ($subs) echo '<div class="note info request-note">'.site_icon('submissions').' '.h(sprintf(rot_label('Map submissions awaiting a decision: %d.','Nadesłane mapy czekające na decyzję: %d.'),$subs))
        .' <a href="'.h(url(['p'=>'admin','a'=>'submissions','s'=>$sid])).'">'.h(t('req_admin_open')).'</a></div>';
    if (!$dir || !$catalog) {
        echo '<p class="note">'.h(rot_label('Configure rotation_dirs and start tools/map_rotation.py on the game host. See INSTALL.md.','Ustaw rotation_dirs i uruchom tools/map_rotation.py na serwerze gry. Instrukcja jest w INSTALL-PL.md.')).'</p>'; page_foot(); return;
    }
    echo $note.rotation_stale_note($sid,$catalog);
    $reload=is_file($dir.'/reload.json')?json_decode(file_get_contents($dir.'/reload.json'),true):[];
    if ($reload) {
        $labels=['pending'=>rot_label('Saved · awaiting confirmation from the game','Zapisano · oczekiwanie na potwierdzenie gry'),'loaded'=>rot_label('Loaded by the game','Gra potwierdziła wczytanie'),'conflict'=>rot_label('The list changed on disk','Lista zmieniła się na dysku')];
        echo '<p class="note">'.h($labels[$reload['status']]??'').'</p>';
    }
    $fields=csrf_field().'<input type="hidden" name="revision" value="'.h($catalog['revision']).'">';
    echo '<div class="rotation-admin"><div class="rotation-column"><section class="card"><h2>'.site_icon('maps').h(rot_label('Rotation order','Kolejność map')).' <small class="dim">'.count($catalog['rows']).'</small></h2>'
        .rotation_order_note($sid).'<form class="rotation-editor" method="post">'.$fields
        .'<label>'.h(rot_label('One installed map per line','Jedna zainstalowana mapa na wiersz')).'<textarea rows="11" name="names" spellcheck="false" required>'.h($typed ?? implode("\n",array_column($catalog['rows'],'name'))).'</textarea></label>'
        .'<input type="hidden" name="was" value="'.h(implode("\n",array_column($catalog['rows'],'name'))).'"><button class="primary" name="action" value="replace">'.site_icon('save').h(rot_label('Save and reload','Zapisz i wczytaj')).'</button></form>'
        .'<form method="post" class="rotation-add">'.$fields.'<label>'.h(rot_label('Installed map','Zainstalowana mapa')).'<input required name="name" maxlength="120" placeholder="'.h(t('find_map')).'" list="installed-maps"></label><datalist id="installed-maps">';
    echo '</datalist><template id="rotation-names">'.h(implode("\n",$catalog['installed'])).'</template><button name="action" value="add">'.site_icon('add').h(rot_label('Add to rotation','Dodaj do rotacji')).'</button></form></section>';
    // the removals that still wait for their undo window (and the game host): each one can be restored
    $waiting=rotation_pending_removals($dir);
    // the removals asked for by the players (an approved request): Restore gives the request back to the moderation
    $asked=$waiting && requests_ready() && social_ready('unrotate')
        ? array_column(rows("SELECT r.job, COUNT(v.owner) AS n FROM zs_web_requests r LEFT JOIN zs_web_request_votes v ON v.request_id=r.id
            WHERE r.server_id=? AND r.kind='unrotate' AND r.state='approved' AND r.result='' AND r.job<>'' GROUP BY r.id, r.job",[$sid]),'n','job') : [];
    if ($waiting) {
        echo '<section class="card rotation-waiting"><h2>'.site_icon('pending').h(rot_label('Waiting removals','Oczekujące usunięcia')).'</h2><ul class="rotation-pending">';
        foreach ($waiting as $jobId=>$w) {
            $left=$w['until']-time();
            echo '<li><strong>'.h($w['name']).'</strong> <span class="dim" data-left="'.max(0,$left).'" data-wait="'.h(rot_label('waiting for the game host','czeka na serwer gry')).'">'
                .h($left>0 ? sprintf(rot_label('in %d s','za %d s'),$left) : rot_label('waiting for the game host','czeka na serwer gry')).'</span>'
                .(isset($asked[$jobId]) ? ' <span class="badge info" title="'.h(t('rot_asked_hint')).'">'.site_icon('teams').' '.h(t('rot_asked',(int)$asked[$jobId])).'</span>' : '')
                .'<form method="post" class="rotation-undo">'.csrf_field().'<input type="hidden" name="job" value="'.h($jobId).'">'
                .'<button class="btn small" name="action" value="undo">'.site_icon('reset').' '.h(rot_label('Restore','Przywróć')).'</button></form></li>';
        }
        echo '</ul></section>';
    }
    echo '<section class="card"><h2>'.site_icon('history').h(rot_label('Recent changes','Ostatnie zmiany')).'</h2>'
        .rotation_log_table(array_slice(rotation_log_entries($sid),0,10))
        .'<p><a class="btn small" href="'.h(url($target+['history'=>1])).'">'.site_icon('history').' '.h(rot_label('Whole history','Cała historia')).'</a></p></section>';
    $limits=rotation_download_policy($sid);
    echo '</div><div class="rotation-column"><section class="card"><h2>'.site_icon('download').h(rot_label('Download limits','Limity pobierania')).'</h2>'
        .'<form method="post" class="rotation-policy">'.csrf_field()
        .'<label>'.h(rot_label('Concurrent downloads','Jednoczesne pobrania')).'<input type="number" name="parallel" min="1" max="4" required value="'.(int)$limits['parallel'].'"></label>'
        .'<label>'.h(rot_label('Downloads per day','Pobrania dziennie')).'<input type="number" name="daily" min="0" max="1000000" required value="'.(int)$limits['daily'].'"></label>'
        .'<small class="dim">'.h(rot_label('Shared by all visitors to this rotation. The daily count resets at 00:00 UTC. Set 0 for unlimited downloads per day.','Wspólne dla wszystkich pobierających z tej rotacji. Licznik odnawia się o 00:00 UTC. Ustaw 0, aby wyłączyć limit dzienny.')).'</small>'
        .'<button class="primary" name="action" value="downloads">'.site_icon('save').h(rot_label('Save limits','Zapisz limity')).'</button></form></section>';
    $policy=rotation_policy($sid);
    echo '<section class="card" id="upload-policy"><h2>'.site_icon('upload').h(rot_label('Upload policy','Zasady wysyłania')).'</h2>'.rotation_lead_note($sid,'maplist','#upload-policy')
        .'<form method="post" class="rotation-policy">'.csrf_field()
        .'<label>'.h(rot_label('Who may submit','Kto może wysyłać')).'<select name="group">';
    foreach (rotation_upload_groups() as $k=>$label)
        echo '<option value="'.$k.'"'.($k===$policy['group']?' selected':'').'>'.h($label).'</option>';
    echo '</select></label>';
    foreach (['count'=>[rot_label('Package limit','Limit paczek'),100],'period'=>[rot_label('Window length','Długość okresu'),30],'size'=>[rot_label('Maximum ZIP (MiB)','Maks. ZIP (MiB)'),64],'daily'=>[rot_label('MiB per 24 hours','MiB na 24 godziny'),1024]] as $key=>[$label,$max])
        echo '<label>'.h($label).'<input type="number" min="1" max="'.$max.'" name="'.$key.'" required value="'.(int)$policy[$key].'"></label>';
    echo '<label>'.h(rot_label('Window unit','Jednostka okresu')).'<select name="unit">';
    foreach (['minutes'=>'minuty','hours'=>'godziny','days'=>'dni'] as $u=>$pl)
        echo '<option value="'.$u.'"'.($policy['unit']===$u?' selected':'').'>'.h(rot_label($u,$pl)).'</option>';
    $provider = captcha_for('upload');
    $verification = $provider ? CAPTCHA_PROVIDERS[$provider['provider']][0] : (function_exists('imagepng')
        ? rot_label('Local image challenge','Lokalny kod z obrazka')
        : rot_label('Unavailable. Configure a provider to enable submissions.','Niedostępna. Skonfiguruj dostawcę, aby przyjmować paczki.'));
    echo '</select></label>';
    $effective = rotation_upload_byte_limit($policy);
    if ($effective < $policy['size']*1048576) echo '<small class="dim">'.h(rot_label('PHP currently limits each upload to ','PHP ogranicza obecnie rozmiar przesyłanej paczki do ')).h(rotation_size($effective)).' (upload_max_filesize, post_max_size).</small>';
    echo '<small class="dim">CAPTCHA · '.h($verification).' · <a href="'.h(url(['s'=>$sid,'p'=>'admin','a'=>'security'])).'">'
        .h(rot_label('Configure verification','Ustawienia weryfikacji')).'</a></small><button class="primary" name="action" value="policy">'.site_icon('save').h(rot_label('Save upload policy','Zapisz zasady wysyłania')).'</button></form></section></div></div>';
    page_foot();
}

// How the game goes through this list ([MapVote] ShuffleMapList of its settings.ini), with the way to the setting;
// '' for a game that did not send it (a library before 7.24.0).
function rotation_order_note(int $sid): string
{
    $hours=(int)game_setting_value($sid,'MapVote.ShuffleHours');
    $words=[
        'off'=>rot_label('The game plays the maps in this order.','Gra puszcza mapy w tej kolejności.'),
        'start'=>rot_label('The game plays the maps in a random order: a new one at every start of the server.','Gra puszcza mapy w losowej kolejności, nowej przy każdym starcie serwera.'),
        'hours'=>sprintf(rot_label('The game plays the maps in a random order: a new one at every start of the server and every %d h.','Gra puszcza mapy w losowej kolejności, nowej przy każdym starcie serwera i co %d godz.'),$hours),
        'round'=>rot_label('The game plays the maps in a random order: a new one at every start of the server and after every round of the list.','Gra puszcza mapy w losowej kolejności, nowej przy każdym starcie serwera i po każdej całej rundzie listy.'),
    ][(string)game_setting_value($sid,'MapVote.ShuffleMapList')]??'';
    return $words==='' ? '' : '<p class="small dim rotation-order">'.h($words).' <a href="'.h(url(['p'=>'admin','a'=>'gamesettings','s'=>$sid]).'#gs-mapvote-shufflemaplist').'">'
        .h(rot_label('Change','Zmień')).'</a></p>';
}

// the names of a list typed by hand, one a line
function rotation_typed_names(mixed $text): array
{
    return is_string($text) ? array_values(array_filter(array_map('trim',preg_split('/\R/u',$text) ?: []),static fn(string $n): bool => $n!=='')) : [];
}

// Why a typed list cannot go to the game host yet ('' when it can): the list changed after the page was opened with the
// names $was, or some of its names are no map here (the game host would refuse the whole list for one of them).
function rotation_typed_problem(array $catalog,array $names,string $revision,array $was): string
{
    $now=array_column($catalog['rows'],'name');
    $list=static fn(array $maps): string => implode(', ',array_slice($maps,0,20)).(count($maps)>20 ? ' … (+'.(count($maps)-20).')' : '');
    $said=[];
    if (!hash_equals((string)$catalog['revision'],$revision)) {
        $text=rot_label('The list changed after you opened this page.','Maplista zmieniła się po otwarciu tej strony.');
        if ($more=array_udiff($now,$was,'strcasecmp')) $text.=' '.sprintf(rot_label('Added: %s.','Dodano: %s.'),$list($more));
        if ($less=array_udiff($was,$now,'strcasecmp')) $text.=' '.sprintf(rot_label('Removed: %s.','Usunięto: %s.'),$list($less));
        $said[]=$text.' '.rot_label('Your list is still in the field: saving it now replaces that change too.','Twoja lista została w polu: jej zapisanie zastąpi także tę zmianę.');
    }
    $known=array_flip($now)+array_flip(array_map('mb_strtolower',$catalog['installed']));
    $unknown=array_values(array_unique(array_filter($names,static fn(string $n): bool => !isset($known[$n]) && !isset($known[mb_strtolower($n)]))));
    if ($unknown) $said[]=sprintf(rot_label('This server has no map: %s. Correct the names in the field; a map copied to the server just now is known within 5 minutes.',
        'Na serwerze nie ma map: %s. Popraw nazwy w polu; mapa wgrana przed chwilą będzie znana po najwyżej 5 minutach.'),$list($unknown));
    return implode(' ',$said);
}

// Admin -> Map submissions: what the page is for, what became of the last decision ($note), and the packages, those
// awaiting a decision first ($view, rotation_admin_reviews)
function rotation_submissions(int $sid,?string $dir,?array $catalog,array $target,string $note,int $view): void
{
    $title=rot_label('Map submissions','Nadesłane mapy');
    // the senders of the maps just approved show on the map pages at once (lib/uploads.php)
    try { uploads_credit_sync(); } catch (Throwable $e) { error_log('ZitroStats website: upload credits: '.$e->getMessage()); }
    $admin=is_admin();
    if ($admin) { page_head($title,'admin'); admin_tabs('submissions'); }
    else moderate_open(moderate_tabs(),'packages');
    $heading=$admin ? 'h1' : 'h2';
    echo '<header class="rotation-heading"><'.$heading.'>'.site_icon('submissions').h($title).' <span class="dim">'.h(server_name()).'</span></'.$heading.'>'
        .($admin ? head_tools('<a class="btn small" href="'.h(url(['p'=>'admin','a'=>'maplist','s'=>$sid])).'">'.site_icon('maplist').' '.h(rot_label('Map rotation','Maplista')).'</a>') : '').'</header>';
    echo '<p class="dim data-lead">'.h(rot_label('Map packages the players sent with "Submit a map package" (Map rotation, Map archive). The game host checks each package first; '
        .'then choose for each of its maps: Rotation, Files only or Reject, and approve the choices. A map that replaces an installed one needs a confirmation, '
        .'and the chosen maps can go to other servers too. An accepted package can later be taken off the list, or its maps removed from the server, all of them or one.',
        'Paczki map wysłane przez graczy przyciskiem „Wyślij paczkę map” (Maplista, Archiwum map). Serwer gry najpierw sprawdza każdą paczkę; '
        .'potem wybierasz dla każdej jej mapy: Do maplisty, Tylko pliki albo Odrzuć, i zatwierdzasz wybór. Mapę, która zastąpi zainstalowaną, trzeba potwierdzić, '
        .'a wybrane mapy mogą trafić też na inne serwery. Przyjętą paczkę można później usunąć z listy, a jej mapy z serwera: wszystkie albo jedną.'))
        .($admin ? ' <a href="'.h(url(['p'=>'admin','a'=>'maplist','s'=>$sid]).'#upload-policy').'">'.h(rot_label('Upload policy','Zasady wysyłania')).'</a>' : '').'</p>';
    echo rotation_lead_note($sid,'submissions');
    if (!$dir || !$catalog) {
        echo '<p class="note">'.h(rot_label('Configure rotation_dirs and start tools/map_rotation.py on the game host. See INSTALL.md.','Ustaw rotation_dirs i uruchom tools/map_rotation.py na serwerze gry. Instrukcja jest w INSTALL-PL.md.')).'</p>';
        page_foot();
        return;
    }
    echo $note;
    $fields=csrf_field().'<input type="hidden" name="revision" value="'.h($catalog['revision']).'">';
    rotation_admin_reviews($dir,$fields,$view,$target,rotation_policy($sid)['group']==='off');
    page_foot();
}

// The packages of this server: those awaiting a decision ($view 0), every one on the list (1), or those an admin took off it
// and those removed with their maps (2); $off: nobody may send packages now (the empty list says so)
function rotation_admin_reviews(string $dir,string $fields,int $view,array $target,bool $off): void
{
    $index=rotation_review_index($dir);
    $shelf=rotation_shelf(server_id());
    $away=array_filter($index,static fn($r,$id)=>$r[1]==='removed' || (isset($shelf[$id]) && in_array($r[1],['approved','rejected'],true)),ARRAY_FILTER_USE_BOTH);
    $lists=[array_filter($index,static fn($r)=>$r[1]==='pending'),array_diff_key($index,$away),$away];
    $list=$lists[$view];
    $leaving=rotation_uninstalls($dir);
    echo '<div class="tabs">';
    foreach ([['pending',rot_label('Awaiting a decision','Do decyzji')],['history',rot_label('All packages','Wszystkie paczki')],['delete',rot_label('Off the list','Usunięte')]] as $k=>[$icon,$label]) {
        $n=count($lists[$k]);
        if ($k===2 && $n===0 && $view!==2) continue;
        echo '<a class="tab'.($k===$view?' on':'').'"'.($k===$view?' aria-current="page"':'').' href="'.h(url($target+($k?['all'=>$k]:[]))).'">'.site_icon($icon).h($label)
            .'<span class="tab-count'.(!$k && $n>0?' warn':'').'">'.$n.'</span></a>';
    }
    echo '</div><section class="card package-queue" id="package-reviews">';
    [$offset,$pages,$page,$per]=paging(count($list),get_int('reviewpage',1),12);
    if (!$list) {
        echo '<p class="dim">'.h([rot_label('Nothing awaits a decision. New packages from the players show up here.','Nic nie czeka na decyzję. Nowe paczki od graczy pojawią się tutaj.'),
            $away ? rot_label('There is no package on the list.','Na liście nie ma żadnej paczki.') : rot_label('The players have not sent any package yet.','Gracze nie wysłali jeszcze żadnej paczki.'),
            rot_label('No package was taken off the list.','Żadnej paczki nie usunięto z listy.')][$view]);
        if ($off && is_admin()) echo ' '.h(rot_label('Sending packages is off: turn it on in the upload policy of Map rotation.','Wysyłanie paczek jest wyłączone: włączysz je w zasadach wysyłania w Mapliście.'));
        echo '</p>';
    }
    $reviews=$names=[];
    foreach (array_slice(array_keys($list),$offset,$per) as $id) {
        $review=read_json_file($dir.'/reviews/'.$id.'.json',[],32);
        if (!$review || !isset($review['id'],$review['maps'],$review['status'])) continue;  // removed meanwhile
        $reviews[]=$review;
        foreach ($review['maps'] as $map) $names[]=$map['name'];
    }
    $registered=registered_map_names(server_id(),$names);
    $others=rotation_other_servers(server_id());
    $senders=uploads_senders(array_column($reviews,'id'));
    foreach ($reviews as $review) rotation_review_card($review,$fields,$registered,$others,$senders[$review['id']]??null,$index[$review['id']][0]??0,isset($away[$review['id']]),isset($leaving[$review['id']]));
    echo pager($page,$pages,$target+($view?['all'=>$view]:[]),'','reviewpage').'</section>';
}
