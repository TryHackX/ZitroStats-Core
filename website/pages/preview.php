<?php
declare(strict_types=1);

// GD's TGA decoder requires a seekable file. Only convert on the viewer's PNG
// retry and bound the decoded size before handing image data to GD.
function preview_png(string $data, string $ext): bool
{
    if ($ext === 'tga' && strlen($data) >= 18 && function_exists('imagecreatefromtga')) {
        $size = unpack('vwidth/vheight',$data,12);
        if ($size['width']*$size['height'] > 16777216) return false;
        $tmp = tmpfile();
        if (!$tmp) return false;
        try {
            if (fwrite($tmp,$data) !== strlen($data) || !fflush($tmp)) return false;
            $image = @imagecreatefromtga(stream_get_meta_data($tmp)['uri']);
        } finally { fclose($tmp); }
    } elseif ($ext === 'bmp' && function_exists('imagecreatefromstring')) {
        $size = @getimagesizefromstring($data);
        if (!$size || $size[0]*$size[1] > 16777216) return false;
        $image = @imagecreatefromstring($data);
    } else return false;
    if (!$image) return false;
    header('Content-Type: image/png');
    return $_SERVER['REQUEST_METHOD'] === 'HEAD' || imagepng($image);
}

// Only entries referenced by the selected map can be rendered. A staged package
// is private even when its map has the same name as a map in the public rotation.
function preview_asset(string $kind, string $map, array $members, array $hashes, ?string $archive, ?string $revision, bool $private): void
{
    $folders = ['pms'=>'maps','scenery'=>'scenery-gfx','texture'=>'textures','edge'=>'textures/edges'];
    $name = $kind === 'pms' ? $map.'.pms' : get_str('name',120);
    if (!isset($folders[$kind]) || !asset_name_ok($name)) { http_response_code(404); return; }
    $prefix = $folders[$kind].'/';
    $choices = $kind === 'pms' ? [$name] : [pathinfo($name,PATHINFO_FILENAME).'.png',$name];
    $known = array_change_key_case(array_combine($members,$members),CASE_LOWER);
    foreach (array_unique($choices) as $choice) {
        $entry = $known[strtolower($prefix.$choice)] ?? null;
        if ($entry === null) continue;
        $hash = $hashes[$entry]['sha256'] ?? null;
        if ($archive && is_file($archive) && (!$private || $hash !== null) && class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($archive,ZipArchive::RDONLY) === true) {
                try {
                    if ($revision !== null && $zip->getArchiveComment() !== $revision) { http_response_code(503); return; }
                    $stat = $zip->statName($entry);
                    $limit = $kind === 'pms' ? 8*1048576 : 16*1048576;
                    if ($stat && $stat['size'] > 0 && $stat['size'] <= $limit) {
                        $data = $zip->getFromIndex($stat['index'],$stat['size']);
                        if ($data !== false && strlen($data) === $stat['size'] && ($hash === null || hash_equals($hash,hash('sha256',$data)))) {
                            $ext = strtolower(pathinfo($entry,PATHINFO_EXTENSION));
                            if (get_str('png',1)==='1' && preview_png($data,$ext)) return;
                            $types = ['png'=>'image/png','bmp'=>'image/bmp','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif'];
                            header('Content-Type: '.($types[$ext] ?? 'application/octet-stream'));
                            header('Content-Length: '.strlen($data));
                            if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') echo $data;
                            return;
                        }
                    }
                } finally { $zip->close(); }
            }
        }
        if (!$private) continue; // An unrelated installation can have a map or texture of the same name.
        $installed = asset_find($kind,basename($entry));
        if ($installed && (!$hash || hash_equals($hash,hash_file('sha256',$installed)))) {
            asset_send($installed,get_str('png',1)==='1',$private);
            return;
        }
    }
    http_response_code(404);
}

function page_preview(): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true)) { header('Allow: GET, HEAD'); http_response_code(405); return; }
    $map = get_str('map',120);
    if (all_servers_view() || !asset_name_ok($map.'.pms')) { http_response_code(404); return; }
    $sid = server_id();
    $dir = rotation_dir($sid);
    $private = isset($_GET['review']);
    $params = ['p'=>'preview','s'=>$sid,'map'=>$map];
    $members = $hashes = [];
    $archive = $revision = $thumbnail = null;
    $sources = null;
    if ($private) {
        $id = get_str('review',32);
        if (!is_admin() || !$dir || !preg_match('/^[a-f0-9]{32}$/D',$id)) { http_response_code(404); return; }
        $review = json_decode((string)@file_get_contents($dir.'/reviews/'.$id.'.json'),true);
        $maps = array_column($review['maps'] ?? [],null,'name');
        if (!isset($maps[$map]) || ($review['id'] ?? '') !== $id) { http_response_code(404); return; }
        $params['review'] = $id;
        $hashes = $review['files'] ?? [];
        $filenames = array_change_key_case(array_combine(array_keys($hashes),array_keys($hashes)),CASE_LOWER);
        $pms = $filenames[strtolower('maps/'.$map.'.pms')] ?? null;
        if ($pms === null) { http_response_code(404); return; }
        $members = array_merge([$pms],$maps[$map]['assets']);
        $archive = $dir.'/inbox/'.$id.'.zip';
        $thumbnail = $maps[$map]['thumb'] ?? null;
    } elseif (get_str('rotation',1) === '1' || !asset_find('pms',$map.'.pms')) {
        $params['rotation'] = 1;
        $version = get_str('v',64);
        $cached = $_SESSION['preview_members'][$sid][$map] ?? [];
        if ($version !== '' && ($cached['v'] ?? '') === $version && get_str('kind',16) !== '') {
            $members = $cached['members'];
            $revision = $version;
        } else {
            $catalog = rotation_catalog($sid);
            foreach ($catalog['rows'] ?? [] as $row) {
                if ($row['name'] !== $map) continue;
                $members = $row['members'] ?? [];
                $thumbnail = $row['thumb'] ?? null;
                $revision = $catalog['archive_id'];
                break;
            }
            if ($version !== '' && $revision !== $version) { http_response_code(409); return; }
            if ($members && $revision && count($members) <= 1024) {
                $recent = $_SESSION['preview_members'][$sid] ?? [];
                $recent[$map] = ['v'=>$revision,'members'=>$members];
                $_SESSION['preview_members'][$sid] = array_slice($recent,-4,null,true);
            }
        }
        if ($members && $dir) {
            $archive = $dir.'/rotation.zip';
            $params['v'] = $revision;
        } elseif (!has_table('zs_climb_mapgeo') || !row('SELECT 1 FROM zs_climb_mapgeo WHERE server_id=? AND map_name=? LIMIT 1',[$sid,$map])) {
            http_response_code(404); return;
        }
    }
    session_write_close();
    header('Cache-Control: private, no-store');
    $kind = get_str('kind',16);
    if ($kind !== '') {
        preview_asset($kind,$map,$members,$hashes,$archive,$revision,$private);
        return;
    }
    if ($members) $sources = ['pms'=>url($params+['kind'=>'pms']),'assets'=>url($params)];
    $fallback = $thumbnail ? url(['p'=>'maplist','s'=>$sid,'image'=>$thumbnail]) : thumb_url($map,640,$sid);
    // The modal embeds this read-only document. All other pages keep frame-ancestors 'none'.
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'self'; form-action 'none'; base-uri 'none'");
    header('X-Frame-Options: SAMEORIGIN');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="'.h(lang()).'" data-theme="'.h(site_theme()).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<meta name="robots" content="noindex"><title>'.h($map).'</title><link rel="stylesheet" href="'.h(asset('style.css')).'">'
        .'<script defer src="'.h(asset('app.js')).'"></script></head><body class="preview-document"><main aria-label="'.h($map).'">';
    $archived = false;
    if ($private && !is_file($archive)) {
        $local = asset_find('pms',basename($pms));
        $archived = !$local || !hash_equals($hashes[$pms]['sha256'],hash_file('sha256',$local));
    }
    if (!$archived) echo replay_box($map,[],'',true,false,$sources);
    if ($fallback) {
        if (!$archived) echo '<noscript>';
        echo '<img class="preview-poster" src="'.h($fallback).'" alt="'.h($map).'">';
        if (!$archived) echo '</noscript>';
    }
    echo '</main></body></html>';
}
