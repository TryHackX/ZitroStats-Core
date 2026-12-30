<?php
declare(strict_types=1);

// GD's TGA decoder requires a seekable file. Only convert on the viewer's PNG
// retry and bound the decoded size before handing image data to GD: the system's
// libgd allocates outside PHP's memory_limit, so a forged header must not reach it.
// A game texture is far smaller than 2048 x 2048.
const PREVIEW_MAX_PIXELS = 4194304;
// A texture is converted once: the PNG stays beside the map pictures (thumb_dir) for every later visitor, and at
// most two conversions run at once (a busy server sends the file as it is).
function preview_png(string $data, string $ext): bool
{
    if (!in_array($ext, ['tga', 'bmp'], true)) return false;
    $dir = thumb_dir();
    $cache = $dir !== '' ? $dir . '/conv-' . hash('sha256', $data) . '.png' : '';
    if ($cache !== '' && is_file($cache)) return preview_send_png($cache);
    // a new conversion: at most 60 in 5 minutes from one network, two at once on the server
    if (!client_rate_ok('convert', 60, 300)) return false;
    $slot = $dir !== '' ? work_slot($dir, 'convert', 2, 5.0) : null;
    if ($dir !== '' && $slot === null) return false;
    try {
        if ($ext === 'tga' && strlen($data) >= 18 && function_exists('imagecreatefromtga')) {
            $size = unpack('vwidth/vheight',$data,12);
            if ($size['width'] > 4096 || $size['height'] > 4096 || $size['width']*$size['height'] > PREVIEW_MAX_PIXELS
                || !in_array(ord($data[16]),[8,16,24,32],true)) return false;
            $tmp = tmpfile();
            if (!$tmp) return false;
            try {
                if (fwrite($tmp,$data) !== strlen($data) || !fflush($tmp)) return false;
                $image = @imagecreatefromtga(stream_get_meta_data($tmp)['uri']);
            } finally { fclose($tmp); }
        } elseif ($ext === 'bmp' && function_exists('imagecreatefromstring')) {
            $size = @getimagesizefromstring($data);
            if (!$size || $size[0] > 4096 || $size[1] > 4096 || $size[0]*$size[1] > PREVIEW_MAX_PIXELS) return false;
            $image = @imagecreatefromstring($data);
        } else return false;
        if (!$image) return false;
        if ($cache !== '') {
            $part = $cache . '.' . getmypid() . '.tmp';
            if (imagepng($image, $part) && @rename($part, $cache)) return preview_send_png($cache);
            @unlink($part);
        }
        header('Content-Type: image/png');
        return $_SERVER['REQUEST_METHOD'] === 'HEAD' || imagepng($image);
    } finally {
        if ($slot) fclose($slot);
    }
}

function preview_send_png(string $file): bool
{
    header('Content-Type: image/png');
    header('Content-Length: ' . (int) filesize($file));
    return $_SERVER['REQUEST_METHOD'] === 'HEAD' || readfile($file) !== false;
}

// the list of the files of a map of the rotation: kept a while in APCu (not in the visitor's session) by the
// version of the archive
function preview_members_key(int $sid, string $map, string $revision): string
{
    return 'zitrostats.previewfiles.' . hash('sha256', serialize([ZS_ROOT, $sid, $map, $revision]));
}

// Only entries referenced by the selected map can be rendered. A staged package
// is private even when its map has the same name as a map in the public rotation.
// $installed: the files of the public map are the ones in the game folder, not in $archive.
function preview_asset(string $kind, string $map, array $members, array $hashes, ?string $archive, ?string $revision, bool $private, bool $installed): void
{
    $folders = ['pms'=>'maps','scenery'=>'scenery-gfx','texture'=>'textures','edge'=>'textures/edges'];
    $name = $kind === 'pms' ? $map.'.pms' : get_str('name',120);
    if (!isset($folders[$kind]) || !asset_name_ok($name)) { preview_missing(404); return; }
    $prefix = $folders[$kind].'/';
    $choices = $kind === 'pms' ? [$name] : [pathinfo($name,PATHINFO_FILENAME).'.png',$name];
    $known = array_change_key_case(array_combine($members,$members),CASE_LOWER);
    foreach (array_unique($choices) as $choice) {
        $entry = $known[strtolower($prefix.$choice)] ?? null;
        if ($entry === null) continue;
        $hash = $hashes[$entry]['sha256'] ?? null;
        $limit = $kind === 'pms' ? 8*1048576 : 16*1048576;
        $data = false;
        if ($installed) {
            $file = rotation_member_file(server_id(),$entry);
            if ($file !== null && @filesize($file) <= $limit) $data = @file_get_contents($file);
        } elseif ($archive && is_file($archive) && (!$private || $hash !== null) && class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($archive,ZipArchive::RDONLY) === true) {
                try {
                    if ($revision !== null && $zip->getArchiveComment() !== $revision) { preview_missing(503); return; }
                    // a file of a package under review is read from its own place in the ZIP (its review keeps it
                    // as 'zip' when the game host installs it elsewhere: tools/map_assets.py package_path)
                    $stat = $zip->statName(is_string($hashes[$entry]['zip'] ?? null) ? $hashes[$entry]['zip'] : $entry);
                    if ($stat && $stat['size'] > 0 && $stat['size'] <= $limit) {
                        $data = $zip->getFromIndex($stat['index'],$stat['size']);
                        if ($data !== false && (strlen($data) !== $stat['size'] || ($hash !== null && !hash_equals($hash,hash('sha256',$data))))) $data = false;
                    }
                } finally { $zip->close(); }
            }
        }
        if ($data !== false && $data !== '') {
            $ext = strtolower(pathinfo($entry,PATHINFO_EXTENSION));
            if (get_str('png',1)==='1') {
                if (preview_png($data,$ext)) return;
                // the file as it is, for now: the browser must not keep it as the picture of this address
                header_remove('ETag');
                header('Cache-Control: no-store');
            }
            $types = ['png'=>'image/png','bmp'=>'image/bmp','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif'];
            header('Content-Type: '.($types[$ext] ?? 'application/octet-stream'));
            header('Content-Length: '.strlen($data));
            if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') echo $data;
            return;
        }
        if (!$private) continue; // An unrelated installation can have a map or texture of the same name.
        $file = asset_find($kind,basename($entry));
        if ($file && (!$hash || hash_equals($hash,hash_file('sha256',$file)))) {
            asset_send($file,get_str('png',1)==='1',$private);
            return;
        }
    }
    // the default texture and edge of the game, which the viewer shows in place of a missing one
    // (assets/replay.js), come from the server: the game's own files, the same for every map
    if (in_array($kind,['texture','edge'],true) && strcasecmp($name,'default.bmp') === 0) {
        $file = asset_find($kind,'default.bmp');
        if ($file !== null) {
            asset_send($file,get_str('png',1)==='1',$private);
            return;
        }
    }
    preview_missing(404);
}

// no file: an answer the browser does not keep (a public file's answer is kept for good otherwise)
function preview_missing(int $code): void
{
    header('Cache-Control: no-store');
    http_response_code($code);
}

function page_preview(): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true)) { header('Allow: GET, HEAD'); http_response_code(405); return; }
    $map = get_str('map',120);
    if (all_servers_view() || !asset_name_ok($map.'.pms')) { http_response_code(404); return; }
    $sid = server_id();
    $dir = rotation_dir($sid);
    $private = isset($_GET['review']);
    $installed = false;
    $params = ['p'=>'preview','s'=>$sid,'map'=>$map];
    $members = $hashes = [];
    $archive = $revision = $thumbnail = null;
    $sources = null;
    if ($private) {
        $id = get_str('review',32);
        if (!mod_may('mod_packs') || !$dir || !preg_match('/^[a-f0-9]{32}$/D',$id)) { http_response_code(404); return; }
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
        $apcu = function_exists('apcu_enabled') && apcu_enabled();
        $cached = $apcu && $version !== '' ? apcu_fetch(preview_members_key($sid, $map, $version)) : false;
        if (is_array($cached) && get_str('kind',16) !== '') {
            [$members,$installed] = $cached;
            $revision = $version;
        } else {
            $catalog = rotation_catalog($sid);
            foreach ($catalog['rows'] ?? [] as $row) {
                if ($row['name'] !== $map) continue;
                $members = $row['members'] ?? [];
                $thumbnail = $row['thumb'] ?? null;
                $revision = $catalog['archive_id'];
                $installed = rotation_map_file($sid,$row) !== null;
                break;
            }
            if ($version !== '' && $revision !== $version) { http_response_code(409); return; }
            if ($apcu && $members && $revision && count($members) <= 1024) {
                apcu_store(preview_members_key($sid, $map, (string) $revision), [$members,$installed], 600);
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
    $kind = get_str('kind',16);
    // The kits, flags, the bow and the guns of the "Objects" menu are the server's own artwork (or the
    // pictures the site ships), the same for every map: never taken from a map package.
    if (in_array($kind, ['item', 'weapon', 'gostek'], true)) {
        $file = asset_find($kind, get_str('name',120));
        if ($file === null) { preview_missing(404); return; }
        asset_send($file, get_str('png',1) === '1', false);
        return;
    }
    if ($kind !== '' && !$private && $revision !== null && get_str('v',64) === $revision) {
        // a file of a public map in a given archive never changes: the browser keeps it and asks nothing
        $etag = '"' . (get_str('png',1) === '1' ? 'q' : 'p')
            . substr(hash('sha256', serialize([$sid, $revision, $map, $kind, get_str('name',120), get_str('png',1)])), 0, 32) . '"';
        header('ETag: ' . $etag);
        header('Cache-Control: public, max-age=31536000, immutable');
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); return; }
    } else {
        header('Cache-Control: private, no-store');
    }
    if ($kind !== '') {
        preview_asset($kind,$map,$members,$hashes,$archive,$revision,$private,$installed);
        return;
    }
    if ($members) $sources = ['pms'=>url($params+['kind'=>'pms']),'assets'=>url($params)];
    $fallback = $thumbnail ? url(['p'=>'maplist','s'=>$sid,'image'=>$thumbnail]) : thumb_url($map,640,$sid);
    // The modal embeds this read-only document. All other pages keep frame-ancestors 'none'.
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'self'; form-action 'none'; base-uri 'none'");
    header('X-Frame-Options: SAMEORIGIN');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="'.h(lang()).'" data-theme="'.h(site_theme()).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<meta name="robots" content="noindex"><title>'.h($map).'</title>';
    site_stylesheets();
    echo '<script defer src="'.h(asset('app.js')).'"></script></head><body class="preview-document"><main aria-label="'.h($map).'">';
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
    echo preview_tech($sid,$map,$private,isset($params['rotation']),$members,$archive,
        $private ? (is_string($hashes[$pms]['zip'] ?? null) ? $hashes[$pms]['zip'] : $pms) : null);
    echo '</main></body></html>';
}

// The technical details of the map under its picture, folded (lib/pms.php): read from the installed file, the
// rotation's archive or the package under review ('' when there is no file to read).
function preview_tech(int $sid, string $map, bool $private, bool $rotation, array $members, ?string $archive, ?string $pms): string
{
    $file = null;
    $bytes = null;
    try {
        if ($private) {
            if ($archive !== null && $pms !== null && is_file($archive) && class_exists('ZipArchive')) {
                $zip = new ZipArchive();
                if ($zip->open($archive, ZipArchive::RDONLY) === true) {
                    try {
                        $stat = $zip->statName($pms);
                        if ($stat && $stat['size'] > 0 && $stat['size'] <= PMS_MAX_BYTES) $bytes = $zip->getFromIndex($stat['index'], $stat['size']);
                    } finally { $zip->close(); }
                }
            }
        } elseif ($rotation) {
            foreach (rotation_catalog($sid)['rows'] ?? [] as $row) {
                if (is_array($row) && ($row['name'] ?? null) === $map) { $bytes = pms_rotation_bytes($sid, $row); break; }
            }
        } else {
            $file = asset_find('pms', $map.'.pms', $sid);
        }
        if ($file !== null) {
            $d = pms_file_details($file);
            $has = pms_has_installed($sid);
        } elseif (is_string($bytes) && $bytes !== '') {
            $d = pms_details($bytes);
            $has = pms_has_members($members);
        } else {
            return '';
        }
    } catch (Throwable $e) {
        return '';
    }
    if ($d === null) return '';
    return map_tech_details($d, $has, ['name'=>$file !== null ? basename($file) : $map.'.pms', 'date'=>$file !== null ? (int) @filemtime($file) : 0]);
}
