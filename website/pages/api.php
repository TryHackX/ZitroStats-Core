<?php
// The data of the replay viewer: ?p=api&f=replay&run=<n> (the frames of a run, smoothed as the library
// smooths them; &raw=1 the places the server had) and ?p=api&f=geo&map=<name> (the walls of a map).
declare(strict_types=1);

// $age: how long a browser keeps an answer with an ETag, in seconds
function api_json_headers(int $code, string $etag = '', int $age = 300): void
{
    header('Vary: Accept-Encoding');
    if ($etag !== '') {
        $etag = '"' . $etag . '"';
        header('ETag: ' . $etag);
        header('Cache-Control: public, max-age=' . $age);
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            exit;
        }
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    if (!ini_get('zlib.output_compression') && strpos((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false) {
        ob_start('ob_gzhandler', 32768);
    }
}

// 304 when the browser already has this answer: checked before the answer is read or parsed
function api_not_modified(string $etag, int $age = 300): void
{
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === '"' . $etag . '"') api_out(304, null, $etag, $age);
}

function api_out(int $code, $data, string $etag = '', int $age = 300): void
{
    api_json_headers($code, $etag, $age);
    echo is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

// The live row of a server with its age. With APCu one read per server and quarter second is shared by
// every viewer (the game publishes about that often), so many open live maps cost at most four queries a
// second instead of four per viewer.
function live_sample_row(int $sid): ?array
{
    if (!has_table('zs_server_live')) return null;
    $read = static function () use ($sid) {
        $row = row('SELECT data, sampled_at, TIMESTAMPDIFF(SECOND,sampled_at,UTC_TIMESTAMP()) AS age
        FROM zs_server_live WHERE server_id=?', [$sid]);
        if ($row) $row['revision'] = hash('sha256', $row['sampled_at'] . '|' . $row['data']);
        return $row;
    };
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return $read();
    $db = cfg('db', []);
    $key = 'zitrostats.live.' . hash('sha256', serialize([ZS_ROOT, $db['host'] ?? '', $db['port'] ?? 3306, $db['name'] ?? '', $sid]));
    $slot = (int) floor(microtime(true) * 4);
    $hit = apcu_fetch($key);
    if (is_array($hit) && ($hit['slot'] ?? 0) === $slot) return $hit['row'];
    $row = $read();
    apcu_store($key, ['slot' => $slot, 'row' => $row], 2);
    return $row;
}

function page_api(): void
{
    $f = get_str('f', 10);
    // the picture of a report code writes the code of an opened form into the session
    if ($f==='reportimg') { report_image(); return; }
    // API routes only read the signed-in identity. Let other tabs use the session during replay decoding.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    // the demos and replays are the large answers: at most 60 in 5 minutes from one network
    if (in_array($f, ['demo', 'replay'], true) && !client_rate_ok('api-' . $f, 60, 300)) client_rate_refuse(60, true);
    if ($f==='runview') { record_web_play(); return; }
    if ($f === 'live') {
        header('Cache-Control: no-store');
        $at = in_array(get_str('at', 8), ['server', 'several', 'head'], true) ? get_str('at', 8) : 'home';
        // the forms and links of the card come back to the page it stands on (community_here), not to this answer
        $_SERVER['QUERY_STRING'] = http_build_query(['s' => server_id()] + ($at === 'home' ? [] : ['p' => 'server']));
        api_out(200, ['html' => server_live_card(server_id(), $at)]);
    } elseif ($f === 'presence') {
        header('Cache-Control: no-store');
        $scope = get_str('scope', 512);
        $ids = $scope === '' ? [] : array_map('intval', explode(',', $scope));
        if ($scope !== '' && (!preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D',$scope)
            || array_diff($ids,array_keys(registered_servers())) || !in_array(server_id(),$ids,true)))
            api_out(400,['error'=>'invalid scope']);
        // 7.7.0 (audit WWW-21): a member who hides the activity is not told online here either (the profile draws no card)
        if (function_exists('community_profile_hidden') && isset(community_profile_hidden(server_id(),get_int('id'))[0]['activity'])) api_out(200, ['html'=>'']);
        api_out(200, ['html'=>player_presence(server_id(),get_int('id'),$ids)]);
    } elseif ($f === 'motion' || $f === 'mapframe') {
        if (server_mode() !== 'climb') api_out(404, ['error'=>'unavailable']);
        if ($f === 'mapframe') {
            $map = get_str('map',64);
            $src = thumb_source($map);
            if (!$src) api_out(404,['error'=>'no map']);
            api_not_modified('frame-'.$src[1]);
            api_out(200,['frame'=>thumb_frame(pms_read($src[0]),640,480),'image'=>thumb_url($map,640)],'frame-'.$src[1]);
        }
        header('Cache-Control: no-store');
        // Every open live map asks four times a second. One read of the row per server and second is
        // shared by all of them (APCu); the answer itself is cut from it.
        $r = live_sample_row(server_id());
        if (!$r || $r['age'] < 0 || $r['age'] >= 7) api_out(200,['live'=>false]);
        // 7.8.0: the messages written only for the website go with the game's chat (lib/webchat.php, kept in APCu); the
        // newest of them is a part of the revision, so such a message alone makes the answer new
        $web = webchat_recent(server_id());
        // a line taken off the website goes from the open maps too
        $hidden = live_chat_hidden(server_id());
        $revision = $r['revision'] . ($web ? '.' . $web[array_key_last($web)]['id'] : '') . ($hidden ? '.h' . substr(sha1(json_encode($hidden)), 0, 8) : '');
        if (get_str('since',100) === $revision) {
            api_out(200,['live'=>true,'unchanged'=>true,'remaining'=>7-(int)$r['age']]);
        }
        $sample = json_decode((string)$r['data'],true);
        if (($sample['motion'] ?? 0) !== 1 || !is_string($sample['map'] ?? null)) api_out(200,['live'=>false]);
        $people = [];
        foreach (array_slice(is_array($sample['players'] ?? null) ? $sample['players'] : [],0,32) as $p) {
            if (!is_array($p) || !is_int($p['id'] ?? null) || $p['id'] < 0 || !is_string($p['name'] ?? null) || $p['name']==='') continue;
            $person = ['id'=>$p['id'],'name'=>$p['name']];
            // Spectators and newly joined players can have a profile before they have a position.
            if (!$p['id'] || !is_int($p['x'] ?? null) || !is_int($p['y'] ?? null)) {
                $people[]=$person;
                continue;
            }
            $person += ['x'=>$p['x'],'y'=>$p['y']];
            $frames = $p['frames'] ?? '';
            if (is_string($frames) && strlen($frames)<=1520 && ($bin=base64_decode($frames,true))!==false && strlen($bin)%19===0) {
                $person['frames']=$frames;
                foreach (['weapons'=>[3,intdiv(strlen($bin),19)],'shots'=>[25,96]] as $field=>[$record,$max]) {
                    $encoded=$p[$field] ?? '';
                    if (!is_string($encoded) || $encoded==='' || strlen($encoded)>4*(int)ceil($record*$max/3)) continue;
                    $raw=base64_decode($encoded,true);
                    if ($raw!==false && strlen($raw)%$record===0 && strlen($raw)<=$record*$max &&
                        ($field!=='weapons' || strlen($raw)===$record*$max)) $person[$field]=$encoded;
                }
                if (is_string($p['colors'] ?? null) && preg_match('/^[0-9a-f]{18}$/iD',$p['colors'])) $person['colors']=$p['colors'];
            }
            $people[]=$person;
        }
        $objects = [];
        foreach (array_slice(is_array($sample['objects'] ?? null) ? $sample['objects'] : [],-10) as $frame) {
            if (!is_array($frame) || count($frame)!==2 || !is_int($frame[0] ?? null) || !is_string($frame[1] ?? null) || strlen($frame[1])>1200) continue;
            $raw=base64_decode($frame[1],true);
            if ($raw===false || strlen($raw)%10!==0) continue;
            $items=[];
            for ($at=0; $at<strlen($raw); $at+=10) {
                $v=unpack('Cid/Cstyle/gx/gy',$raw,$at);
                if ($v['id']<1 || $v['id']>90 || !in_array($v['style'],[1,2,3,15,16,17,18,19,20,21,22,23,27],true)
                    || !is_finite($v['x']) || !is_finite($v['y']) || max(abs($v['x']),abs($v['y']))>1000000) continue;
                $items[]=[$v['id'],$v['style'],round($v['x'],2),round($v['y'],2)];
            }
            $objects[]=[$frame[0],$items];
        }
        $out = ['live'=>true,'revision'=>$revision,'map'=>(string)$sample['map'],'players'=>$people,'objects'=>$objects,'remaining'=>7-(int)$r['age']];
        $chat = live_chat_lines($sample, server_id());
        if ($chat !== null) $out['chat'] = live_chat_merge($chat, $web);
        api_out(200,$out);
    } elseif ($f === 'replay') {
        api_replay();
    } elseif ($f === 'geo') {
        api_geo();
    } elseif ($f === 'teles') {
        api_teles();
    } elseif ($f === 'asset') {
        api_asset();
    } elseif ($f === 'demo') {
        api_demo();
    } elseif ($f === 'thumb') {
        api_thumb();
    } elseif ($f === 'heat') {
        api_heat();
    } elseif ($f === 'music') {
        // only a track that is switched on: a track switched off is gone for the visitors
        $id = get_str('id', 16);
        foreach (music_tracks() as $t) if ($t['id'] === $id) music_send($t);
        api_out(404, ['error' => 'no such track']);
    } elseif ($f === 'sound') {
        // 7.6.0: an uploaded sound of the notifications (lib/sounds.php)
        sound_send(get_str('id', 16));
    }
    api_out(404, ['error' => 'unknown']);
}

// a file of the game for the viewer: ?p=api&f=asset&kind=pms|texture|edge|scenery|gostek|anim|spark|object&name=<file>,
// or all its animations at once: &kind=anims
function api_asset(): void
{
    $kind = get_str('kind', 10);
    if ($kind === 'anims') {
        $files = replay_anims();
        $etag = 'anims' . substr(md5(serialize(array_map(static fn(string $f): array => [$f, filemtime($f), filesize($f)], $files))), 0, 16);
        api_not_modified($etag, GAME_FILES_AGE);
        // a damaged file must not spoil the answer
        api_out(200, json_encode((object) array_map('file_get_contents', $files), JSON_INVALID_UTF8_SUBSTITUTE), $etag, GAME_FILES_AGE);
    }
    $name = get_str('name', 140);
    if ($kind === 'pms' && pathinfo($name, PATHINFO_EXTENSION) === '') {
        $name .= '.pms';
    }
    // the server's and the game's demos: the admins only (they hold everybody's games and chat)
    if ($kind === 'demo' && (!is_admin() || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'sdm')) {
        api_out(403, ['error' => 'forbidden']);
    }
    $file = asset_find($kind, $name);
    if ($file === null) {
        api_out(404, ['error' => 'no such file']);
    }
    asset_send($file, get_str('png', 1) === '1', $kind === 'demo',
        in_array($kind, ['gostek', 'spark', 'weapon', 'item', 'object', 'anim'], true) ? GAME_FILES_AGE : 86400);
}

// the demo of a run (only the runner, cut out of the server's demo of the map by its script): to play here
// or, with &dl=1, to save and play in the game
function api_demo(): void
{
    $run = get_int('run');
    if (!has_table('zs_climb_demos')) {
        api_out(404, ['error' => 'no demos']);
    }
    $r = row('SELECT d.data, d.bytes, u.map_name, u.player_name, u.ticks FROM zs_climb_demos d '
        . 'JOIN zs_climb_runs u ON u.server_id = d.server_id AND u.run_id = d.run_id WHERE d.server_id = ? AND d.run_id = ?',
        [server_id(), $run]);
    if ($r === null || $r['data'] === null || (string) $r['data'] === '') {
        api_out(404, ['error' => 'no demo']);
    }
    $data = (string) $r['data'];
    if (!run_sdm_matches($data, $r['map_name'])) {
        api_out(404, ['error' => 'demo map mismatch']);
    }
    $etag = '"d' . server_id() . '-' . $run . '-' . hash('sha256', $data) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: public, no-cache');
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . strlen($data));
    if (get_str('dl', 1) === '1') {
        $ms = (int) round((int) $r['ticks'] * 1000 / 60);
        $name = $r['map_name'] . '_' . $r['player_name'] . '_' . sprintf('%d-%02d.%03d', intdiv($ms, 60000), intdiv($ms, 1000) % 60, $ms % 1000)
            . '_run' . $run;
        $name = trim(preg_replace('/[^A-Za-z0-9_.-]+/', '_', $name), '_') . '.sdm';
        header('Content-Disposition: attachment; filename="' . $name . '"');
    }
    echo $data;
    exit;
}

function api_replay(): void
{
    require_once __DIR__.'/../lib/replay_frames.php';
    $run = get_int('run');
    $raw = get_str('raw', 1) === '1';
    if (!has_table('zs_climb_replays')) {
        api_out(404, ['error' => 'no replays']);
    }
    $args = [server_id(), $run];
    // 7.13.0: the run's tele events (tick,kind,object,...;...), marks of the timeline
    $teles = has_column('zs_climb_runs', 'tele_events');
    $from = ', u.map_name, u.climb_mode, u.player_name, u.ticks, u.splits' . ($teles ? ', u.tele_events' : '') . ' FROM zs_climb_replays r '
        . 'JOIN zs_climb_runs u ON u.server_id = r.server_id AND u.run_id = r.run_id WHERE r.server_id = ? AND r.run_id = ?';
    $tag = static function (array $meta, string $digest) use ($args, $raw): string {
        return 'replay-v3-' . hash('sha256', serialize([$args, $raw, $digest, $meta['map_name'], $meta['climb_mode'],
            $meta['player_name'], (int) $meta['ticks'], $meta['splits'], (string) ($meta['tele_events'] ?? '')]));
    };
    if (!empty($_SERVER['HTTP_IF_NONE_MATCH'])) {
        $meta = row('SELECT SHA2(r.data, 256) digest' . $from, $args);
        if ($meta !== null && $meta['digest'] !== null) {
            $cached = $tag($meta, $meta['digest']);
            if (trim($_SERVER['HTTP_IF_NONE_MATCH']) === '"' . $cached . '"') api_out(304, null, $cached);
        }
    }
    $r = row('SELECT r.data' . $from, $args);
    if ($r === null || $r['data'] === null) {
        api_out(404, ['error' => 'no replay']);
    }
    $etag = $tag($r, hash('sha256', $r['data']));
    $z = zrep_read_frames((string) $r['data']);
    unset($r['data']);
    if ($z === null) {
        api_out(422, ['error' => 'bad replay']);
    }
    $t0 = $z['frames']->current()[0];
    $frames = $raw ? $z['frames'] : zrep_smoothed_frames($z['frames'], $z['count']);
    $meta = [
        'run' => $run, 'map' => $r['map_name'], 'mode' => $r['climb_mode'], 'player' => $r['player_name'], 'ticks' => (int) $r['ticks'],
        'splits' => array_values(array_filter(array_map('intval', explode(',', (string) $r['splits'])))),
        'smoothed' => !$raw, 'start_tick' => $t0,
    ];
    if ((string) ($r['tele_events'] ?? '') !== '') $meta['teles'] = (string) $r['tele_events'];
    $prefix = json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    api_json_headers(200, $etag);
    echo substr($prefix,0,-1), ',"frames":[';
    $separator = '';
    foreach ($frames as $fr) {
        $fr[0] -= $t0;
        $fr[1] = round($fr[1], 1);
        $fr[2] = round($fr[2], 1);
        echo $separator, json_encode($fr, JSON_PRESERVE_ZERO_FRACTION);
        $separator = ',';
    }
    echo ']}';
    exit;
}

function api_geo(): void
{
    $map = get_str('map', 64);
    if (!has_table('zs_climb_mapgeo')) {
        api_out(404, ['error' => 'no geometry']);
    }
    // the key first: a browser that has these walls gets 304 before they are read and checked
    $hash = val('SELECT geo_hash FROM zs_climb_mapgeo WHERE server_id = ? AND map_name = ? AND geometry IS NOT NULL', [server_id(), $map]);
    if ($hash === null) {
        api_out(404, ['error' => 'no geometry']);
    }
    $etag = 'g' . server_id() . '-' . preg_replace('/[^A-Za-z0-9]/', '', (string) $hash);
    api_not_modified($etag);
    $geometry = val('SELECT geometry FROM zs_climb_mapgeo WHERE server_id = ? AND map_name = ?', [server_id(), $map]);
    if ($geometry === null || json_decode((string) $geometry) === null) {
        api_out(404, ['error' => 'no geometry']);
    }
    api_out(200, (string) $geometry, $etag);
}

// 7.13.0: the published teleports and launch pads of a climb map (lib/tele.php): its JSON v2 with its id; the key is
// the version, so a browser asks again only after a publication
function api_teles(): void
{
    $p = tele_server_on(server_id()) ? tele_published(server_id(), get_str('map', 64)) : null;
    // a new version, or none, shows at once: the browser asks each time and its ETag gets a 304
    header('Cache-Control: public, no-cache');
    if ($p === null) {
        api_out(404, ['error' => 'no objects']);
    }
    $etag = '"tl' . server_id() . '-' . (int) $p['id'] . '"';
    header('ETag: ' . $etag);
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    $data = json_decode((string) $p['data'], true);
    if (!is_array($data)) {
        api_out(404, ['error' => 'no objects']);
    }
    api_out(200, ['id' => (int) $p['id'], 'published' => community_date((int) $p['published'])] + $data);
}

// the picture of a map (lib/thumb.php): ?p=api&f=thumb&map=<name>&w=96|160|320|640; with &v=<its key> (thumb_url
// puts it in) the browser keeps it for good: a new map file has a new key
function api_thumb(): void
{
    $map = get_str('map', 64);
    $src = thumb_source($map);
    if ($src === null) {
        api_out(404, ['error' => 'no such map']);
    }
    $w = thumb_width(get_int('w', 320));
    $etag = '"t' . $src[1] . '-' . $w . '"';
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        header('ETag: ' . $etag);
        http_response_code(304);
        exit;
    }
    $file = thumb_file($map, $w, $src, $busy);
    if ($file === null) {
        if ($busy) {
            // drawn by another request now: the page asks again in a moment (assets/app.js)
            header('Retry-After: 2');
            header('Cache-Control: no-store');
            api_out(503, ['error' => 'busy']);
        }
        api_out(404, ['error' => 'the map cannot be drawn']);
    }
    header('ETag: ' . $etag);
    header('Cache-Control: public, max-age=' . (get_str('v', 12) === $src[1] ? '31536000, immutable' : '3600'));
    header('Content-Type: ' . (substr($file, -5) === '.webp' ? 'image/webp' : 'image/png'));
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

// the heat of a map over its picture (lib/thumb.php, zs_maps.data of the library 5.8):
// ?p=api&f=heat&map=<name>&kind=kills|deaths; with &v=<its key> the browser keeps it for good
function api_heat(): void
{
    $map = get_str('map', 64);
    $kind = get_str('kind', 8) === 'deaths' ? 'deaths' : 'kills';
    $src = thumb_source($map);
    $j = $src !== null ? map_json($map) : [];
    $cells = is_array($j['heat']['cells'] ?? null) ? $j['heat']['cells'] : [];
    if ($src === null || !$cells) {
        api_out(404, ['error' => 'no heat of this map']);
    }
    $key = heat_key($src, $cells, $kind);
    $etag = '"h' . $key . '"';
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        header('ETag: ' . $etag);
        http_response_code(304);
        exit;
    }
    $file = heat_file($map, $cells, $kind, $src);
    if ($file === null) {
        api_out(404, ['error' => 'the heat cannot be drawn']);
    }
    header('ETag: ' . $etag);
    header('Cache-Control: public, max-age=' . (get_str('v', 12) === $key ? '31536000, immutable' : '3600'));
    header('Content-Type: ' . (substr($file, -5) === '.webp' ? 'image/webp' : 'image/png'));
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}
