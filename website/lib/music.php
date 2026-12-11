<?php
declare(strict_types=1);

// Music under the run player. An admin uploads the tracks (?p=admin&a=music), a visitor picks one under
// a replay (none at first) and it plays while the replay plays (assets/app.js). The files live in
// data_dir/music under random names, out of the browser's reach, listed in data_dir/music.json; they
// come through ?p=api&f=music&id=<id> with byte ranges (seeking, and some browsers ask for nothing else).

// The admin's limits (?p=admin&a=music, data_dir/music-limits.json) with [default, smallest, largest]: the
// largest file and all the music together in MB, the number of tracks. An upload always leaves
// MUSIC_KEEP_FREE free on the disk of the data folder.
const MUSIC_LIMITS = ['max_mb'=>[25, 1, 4096], 'max_tracks'=>[50, 1, 500], 'total_mb'=>[1024, 1, 102400]];
const MUSIC_KEEP_FREE = 2 * 1024 * 1024 * 1024;
// A file is sent in pieces (assets/music-upload.js), each one request well below PHP's post_max_size, so
// neither PHP's limits nor a slow line limit the size of a track. Pieces wait in data_dir/music-uploads;
// an upload nobody continues is thrown away after MUSIC_UPLOAD_TTL seconds, at most MUSIC_UPLOADS at once.
const MUSIC_PIECE = 8 * 1024 * 1024;
const MUSIC_UPLOAD_TTL = 6 * 3600;
const MUSIC_UPLOADS = 3;
// the formats current browsers play in <audio>, told by their first bytes - never by the name of the
// file or the type the uploading browser claimed
const MUSIC_TYPES = ['mp3'=>'audio/mpeg', 'ogg'=>'audio/ogg', 'm4a'=>'audio/mp4', 'webm'=>'audio/webm',
    'wav'=>'audio/wav', 'flac'=>'audio/flac'];

function music_kind(string $head): ?string
{
    if (strncmp($head, 'ID3', 3) === 0) return 'mp3';
    // an MPEG audio frame: eleven set bits of sync, then a layer that is not the reserved 00
    if (strlen($head) >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0 && (ord($head[1]) & 0x06) !== 0) return 'mp3';
    if (strncmp($head, 'OggS', 4) === 0) return 'ogg';
    if (substr($head, 4, 4) === 'ftyp') return 'm4a';
    if (strncmp($head, "\x1A\x45\xDF\xA3", 4) === 0) return 'webm';
    if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WAVE') return 'wav';
    if (strncmp($head, 'fLaC', 4) === 0) return 'flac';
    return null;
}

// the tracks in their order; without $all only those switched on
function music_tracks(bool $all = false): array
{
    $file = site_state_path('music.json');
    $list = is_file($file) ? json_decode((string) file_get_contents($file), true, 8) : [];
    $out = [];
    foreach (is_array($list) ? $list : [] as $t) {
        if (!is_array($t) || !is_string($t['id'] ?? null) || !preg_match('/^[0-9a-f]{16}$/', $t['id'])
            || !is_string($t['kind'] ?? null) || !isset(MUSIC_TYPES[$t['kind']])) continue;
        $t = ['id'=>$t['id'], 'kind'=>$t['kind'], 'title'=>(string) ($t['title'] ?? ''), 'size'=>(int) ($t['size'] ?? 0),
            'on'=>($t['on'] ?? true) === true];
        if ($all || $t['on']) $out[] = $t;
    }
    return $out;
}

function music_save(array $list): void
{
    write_site_file('music.json', json_encode(array_values($list), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function music_file(array $t): string
{
    return site_state_path('music') . DIRECTORY_SEPARATOR . $t['id'] . '.' . $t['kind'];
}

// a title for the list: the name without its extension, without control characters, at most 80 letters
function music_title(string $s): string
{
    $s = (string) preg_replace('/\.(mp3|ogg|oga|opus|m4a|mp4|aac|webm|wav|flac)$/i', '', trim($s));
    $s = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s));
    return $s === '' ? 'Track' : mb_substr($s, 0, 80);
}

function music_size(int $bytes): string
{
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 1, '.', '') . ' GB';
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1, '.', '') . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
}

// the admin's limits, each kept within its range
function music_limits(): array
{
    $kept = read_json_file(site_state_path('music-limits.json'), [], 4);
    $out = [];
    foreach (MUSIC_LIMITS as $key => [$default, $low, $high]) {
        $v = $kept[$key] ?? $default;
        $out[$key] = is_int($v) ? max($low, min($high, $v)) : $default;
    }
    return $out;
}

function music_limits_save(array $values): void
{
    $out = [];
    foreach (MUSIC_LIMITS as $key => [, $low, $high]) {
        $v = filter_var($values[$key] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>$low, 'max_range'=>$high]]);
        if ($v === false) throw new InvalidArgumentException(t('music_limits_invalid'));
        $out[$key] = $v;
    }
    if ($out['total_mb'] < $out['max_mb']) throw new InvalidArgumentException(t('music_limits_invalid'));
    write_site_file('music-limits.json', json_encode($out, JSON_THROW_ON_ERROR));
}

function music_max_bytes(): int
{
    return music_limits()['max_mb'] * 1048576;
}

// a size of php.ini (8M, 1G, ...) in bytes; 0 for none
function music_ini_bytes(string $v): int
{
    $n = (int) $v;
    $unit = strtolower(substr(trim($v), -1));
    return $unit === 'g' ? $n << 30 : ($unit === 'm' ? $n << 20 : ($unit === 'k' ? $n << 10 : $n));
}

// the largest file the form takes without the script (one request): the smaller of PHP's two limits and ours
function music_upload_limit(): int
{
    $limit = music_max_bytes();
    foreach (['upload_max_filesize', 'post_max_size'] as $key) {
        $v = music_ini_bytes((string) ini_get($key));
        if ($v > 0) $limit = min($limit, $v);
    }
    return $limit;
}

// the bytes one piece of a file may carry: MUSIC_PIECE, or less where post_max_size is smaller
function music_piece_bytes(): int
{
    $post = music_ini_bytes((string) ini_get('post_max_size'));
    return $post > 0 ? max(65536, min(MUSIC_PIECE, $post - 65536)) : MUSIC_PIECE;
}

// The disk of the data folder: its free bytes, null when the system does not tell.
function music_disk_free(): ?float
{
    $dir = site_state_path('music');
    $free = @disk_free_space(is_dir($dir) ? $dir : dirname($dir));
    return $free === false ? null : (float) $free;
}

// Whether a file of $size bytes may join the list: its size, the number of tracks, all the music together
// (with $pending bytes of uploads still coming) and, for a file not on the disk yet, the free disk.
function music_room(int $size, array $list, int $pending = 0, bool $onDisk = false): void
{
    $lim = music_limits();
    if ($size <= 0) throw new InvalidArgumentException(t('music_invalid'));
    if ($size > $lim['max_mb'] * 1048576) throw new InvalidArgumentException(t('music_too_big_limit', music_size($lim['max_mb'] * 1048576)));
    if (count($list) >= $lim['max_tracks']) throw new InvalidArgumentException(t('music_full', $lim['max_tracks']));
    $used = array_sum(array_map(static fn($t) => (int) $t['size'], $list));
    if ($used + $pending + $size > $lim['total_mb'] * 1048576) {
        throw new InvalidArgumentException(t('music_total_full', music_size($lim['total_mb'] * 1048576)));
    }
    $free = $onDisk ? null : music_disk_free();
    if ($free !== null && $free - $pending - $size < MUSIC_KEEP_FREE) throw new InvalidArgumentException(t('music_disk_full'));
}

// The list changes one at a time (an upload that ends, a title, the order): read, change and write under
// one lock, so two at once lose nothing.
function music_locked(callable $change)
{
    $dir = dirname(site_state_path('music.json'));
    $h = fopen($dir . DIRECTORY_SEPARATOR . 'music.lock', 'c');
    if ($h === false) throw new RuntimeException('cannot lock the music list');
    try {
        if (!flock($h, LOCK_EX)) throw new RuntimeException('cannot lock the music list');
        return $change();
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

// a file in place (the upload's own or the pieces put together): checked, stored and added to the list
function music_store(string $path, int $size, string $title, bool $uploaded): array
{
    $kind = music_kind((string) file_get_contents($path, false, null, 0, 16));
    if ($kind === null) throw new InvalidArgumentException(t('music_invalid'));
    $dir = site_state_path('music');
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('cannot create ' . $dir);
    return music_locked(static function () use ($path, $size, $title, $kind, $uploaded): array {
        $list = music_tracks(true);
        music_orphans_sweep();
        music_room($size, $list, 0, true);
        $t = ['id'=>bin2hex(random_bytes(8)), 'kind'=>$kind, 'title'=>music_title($title), 'size'=>$size, 'on'=>true];
        $stored = $uploaded ? move_uploaded_file($path, music_file($t)) : rename($path, music_file($t));
        if (!$stored) throw new RuntimeException('cannot store the uploaded track');
        $list[] = $t;
        try {
            music_save($list);
        } catch (Throwable $e) {
            // 7.7.0 (audit WWW-16): a list that cannot be written keeps the old one (write_site_file), so the file goes
            // too: no track off the list and outside its limits
            @unlink(music_file($t));
            throw $e;
        }
        return $t;
    });
}

// 7.7.0 (audit WWW-16): the files of the music folder without their track in the list (a stop between the file and
// the list, or between a removal from the list and its file) go. Called under the lock of the list, where every
// change of the list is made: a file without its track is no upload under way. A file of the last ten minutes stays,
// and without a list that reads (none, or a broken one) nothing goes: the files may be all that is left.
function music_orphans_sweep(): int
{
    $dir = site_state_path('music');
    $raw = is_file(site_state_path('music.json')) ? json_decode((string) @file_get_contents(site_state_path('music.json')), true, 8) : null;
    if (!is_dir($dir) || !is_array($raw)) return 0;
    $known = [];
    foreach ($raw as $t) {
        if (is_array($t) && is_string($t['id'] ?? null) && is_string($t['kind'] ?? null)) $known[$t['id'] . '.' . $t['kind']] = true;
    }
    $gone = 0;
    foreach ((array) scandir($dir) as $name) {
        $name = (string) $name;
        if (isset($known[$name]) || !preg_match('/^[0-9a-f]{16}\.(?:' . implode('|', array_keys(MUSIC_TYPES)) . ')$/D', $name)) continue;
        $file = $dir . DIRECTORY_SEPARATOR . $name;
        if (time() - (int) @filemtime($file) >= 600 && @unlink($file)) $gone++;
    }
    return $gone;
}

// the form without the script: one file in one request (PHP's limits apply)
function music_upload(array $file, string $title): void
{
    $error = $file['error'] ?? null;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) throw new InvalidArgumentException(t('music_too_big'));
    if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException(t('music_invalid'));
    }
    music_store($file['tmp_name'], (int) $file['size'], $title !== '' ? $title : (string) ($file['name'] ?? ''), true);
}

function music_uploads_dir(): string
{
    return site_state_path('music-uploads');
}

// the uploads under way: [id => their size and title]; the ones nobody continued for MUSIC_UPLOAD_TTL go
function music_uploads(): array
{
    $dir = music_uploads_dir();
    $out = [];
    if (!is_dir($dir)) return $out;
    foreach ((array) scandir($dir) as $name) {
        if (!preg_match('/^([0-9a-f]{16})\.(json|part)$/D', (string) $name, $m)) continue;
        $id = $m[1];
        $meta = $dir . DIRECTORY_SEPARATOR . $id . '.json';
        $part = $dir . DIRECTORY_SEPARATOR . $id . '.part';
        $seen = max((int) @filemtime($meta), (int) @filemtime($part));
        $data = is_file($meta) ? read_json_file($meta, [], 4) : [];
        if (time() - $seen > MUSIC_UPLOAD_TTL || !is_int($data['size'] ?? null) || !is_file($part)) {
            if (time() - $seen > 60 || $data) { @unlink($part); @unlink($meta); }
            continue;
        }
        $out[$id] = ['size'=>$data['size'], 'title'=>(string) ($data['title'] ?? '')];
    }
    return $out;
}

// a new upload of $size bytes: its id
function music_upload_begin(int $size, string $name, string $title): string
{
    $uploads = music_uploads();
    if (count($uploads) >= MUSIC_UPLOADS) throw new InvalidArgumentException(t('music_busy'));
    music_room($size, music_tracks(true), array_sum(array_column($uploads, 'size')));
    $dir = music_uploads_dir();
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('cannot create ' . $dir);
    $id = bin2hex(random_bytes(8));
    $meta = json_encode(['size'=>$size, 'title'=>music_title($title !== '' ? $title : $name)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (file_put_contents($dir . DIRECTORY_SEPARATOR . $id . '.part', '') !== 0
        || file_put_contents($dir . DIRECTORY_SEPARATOR . $id . '.json', $meta) !== strlen($meta)) {
        throw new RuntimeException('cannot start the upload');
    }
    return $id;
}

// The piece at $offset from $in (the body of the request): the bytes the server holds afterwards. A piece
// that is not the next one (sent twice, or one went missing) changes nothing: the script goes on from there.
function music_upload_piece(string $id, int $offset, $in): int
{
    $meta = music_uploads()[$id] ?? null;
    if ($meta === null) throw new InvalidArgumentException(t('music_upload_gone'));
    $part = music_uploads_dir() . DIRECTORY_SEPARATOR . $id . '.part';
    $h = fopen($part, 'r+b');
    if ($h === false) throw new RuntimeException('cannot open the upload');
    try {
        if (!flock($h, LOCK_EX)) throw new RuntimeException('cannot lock the upload');
        $have = (int) fstat($h)['size'];
        if ($offset !== $have) return $have;
        $room = min(music_piece_bytes(), $meta['size'] - $have);
        fseek($h, $have);
        $copied = stream_copy_to_stream($in, $h, $room + 1);
        if ($copied === false || $copied > $room) {
            ftruncate($h, $have);
            throw new InvalidArgumentException(t('music_too_big'));
        }
        fflush($h);
        return $have + $copied;
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

// the last piece is in: the whole file joins the list (the upload's files go in any case)
function music_upload_finish(string $id): array
{
    $meta = music_uploads()[$id] ?? null;
    if ($meta === null) throw new InvalidArgumentException(t('music_upload_gone'));
    $part = music_uploads_dir() . DIRECTORY_SEPARATOR . $id . '.part';
    try {
        clearstatcache(true, $part);
        if ((int) @filesize($part) !== $meta['size']) throw new InvalidArgumentException(t('music_invalid'));
        return music_store($part, $meta['size'], $meta['title'], false);
    } finally {
        music_upload_cancel($id);
    }
}

function music_upload_cancel(string $id): void
{
    $dir = music_uploads_dir();
    @unlink($dir . DIRECTORY_SEPARATOR . $id . '.part');
    @unlink($dir . DIRECTORY_SEPARATOR . $id . '.json');
}

// the changes of the admin's list: a title, on or off, a step up or down, removal
function music_change(string $action, string $id, string $title = '', bool $on = true): void
{
    music_locked(static fn() => music_change_list($action, $id, $title, $on));
}

function music_change_list(string $action, string $id, string $title, bool $on): void
{
    $list = music_tracks(true);
    $k = null;
    foreach ($list as $i => $t) if ($t['id'] === $id) $k = $i;
    if ($k === null) throw new InvalidArgumentException(t('adm_bad_action'));
    if ($action === 'save') {
        $list[$k]['title'] = music_title($title);
        $list[$k]['on'] = $on;
    } elseif ($action === 'up' || $action === 'down') {
        $j = $action === 'up' ? $k - 1 : $k + 1;
        if (isset($list[$j])) [$list[$k], $list[$j]] = [$list[$j], $list[$k]];
    } elseif ($action === 'delete') {
        $file = music_file($list[$k]);
        array_splice($list, $k, 1);
        music_save($list);
        if (is_file($file)) @unlink($file);
        return;
    } else {
        throw new InvalidArgumentException(t('adm_bad_action'));
    }
    music_save($list);
}

// a track with byte ranges (one range; several or another unit get the whole file, as HTTP allows)
function music_send(array $t): void
{
    $file = music_file($t);
    $size = is_file($file) ? filesize($file) : false;
    if ($size === false) api_out(404, ['error'=>'no such track']);
    $etag = '"m' . $t['id'] . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: public, max-age=31536000, immutable');
    header('Accept-Ranges: bytes');
    header('Content-Type: ' . MUSIC_TYPES[$t['kind']]);
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    $from = 0;
    $to = $size - 1;
    if ($size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', trim((string) ($_SERVER['HTTP_RANGE'] ?? '')), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') {
            $from = max(0, $size - (int) $m[2]);
        } else {
            $from = (int) $m[1];
            if ($m[2] !== '') $to = min($to, (int) $m[2]);
        }
        if ($from > $to || $from >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $from . '-' . $to . '/' . $size);
    }
    header('Content-Length: ' . ($to - $from + 1));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
    $h = fopen($file, 'rb');
    if ($h === false) exit;
    fseek($h, $from);
    for ($left = $to - $from + 1; $left > 0 && !connection_aborted(); $left -= strlen($chunk)) {
        $chunk = fread($h, (int) min(65536, $left));
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        flush();
    }
    fclose($h);
    exit;
}

// the choice under a replay (in its card, where app.js finds the player): no music at first
function music_picker(): string
{
    $tracks = music_tracks();
    if (!$tracks) return '';
    $html = '<div class="replay-music"><label>' . site_icon('music') . '<span>' . h(t('music_pick')) . '</span><select data-music-pick>'
        . '<option value="">' . h(t('music_none')) . '</option>';
    foreach ($tracks as $t) {
        $html .= '<option value="' . h($t['id']) . '" data-src="' . h(url(['p'=>'api', 'f'=>'music', 'id'=>$t['id']])) . '">'
            . h($t['title']) . '</option>';
    }
    // the track's place (shown once one is picked) and the volume up to 150 % (above 100 % through Web Audio)
    return $html . '</select></label><div class="music-seek" hidden><span class="music-time" data-music-now>0:00</span>'
        . '<input type="range" min="0" max="1000" step="1" value="0" data-music-seek aria-label="' . h(t('music_seek')) . '">'
        . '<span class="music-time" data-music-length>0:00</span></div>'
        // 7.6.0: the icon is a button that mutes (inside the label a click on it went on to the slider and turned it down)
        . '<div class="music-volume"><button type="button" class="music-mute" data-music-mute aria-pressed="false" aria-label="' . h(t('music_mute')) . '" title="'
        . h(t('music_mute')) . '" data-label-mute="' . h(t('music_mute')) . '" data-label-unmute="' . h(t('music_unmute')) . '">' . site_icon('volume') . '</button>'
        . '<label><span>' . h(t('music_volume')) . '</span>'
        . '<input type="range" min="0" max="150" step="5" value="80" data-music-volume><output data-music-level>80%</output></label></div></div>';
}
