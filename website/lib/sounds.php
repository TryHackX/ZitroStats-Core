<?php
declare(strict_types=1);

// 7.6.0: the sounds of the notifications, after the tracker's (its includes/sounds.php): a short sound when a message
// or a notification comes, for the members who turned it on.
//
// The LIBRARY is what can be played: the files shipped in assets/sounds (ids b:<name>) and what the admin uploads in
// Admin -> Sounds (ids c:<16 hex>), kept in data_dir/sounds under random names and listed in data_dir/sounds.json with
// the site's switch and the default sound of every event (as the music: lib/music.php). An upload is told by its BYTES
// (MP3 frames, an Ogg page, a RIFF/WAVE header), measured, capped and served under the type this code chose, never the
// one the uploading browser claimed; its name is display text, unique in the whole library (the shipped clips too:
// two lines "Ding" in a list are a guess).
//
// The PREFERENCES are one JSON a member (zs_web_members.sound_prefs, NULL: never set): on (OFF until the member turns
// it on: a page that starts making noise uninvited is a page people mute for good), the volume, the pre-roll (an
// amplifier at the end of an HDMI link wakes when a stream starts and eats its first second: so much silence before
// the sound; 7.6.1: silence only, the quiet hum of 7.6.0 was audible) and the sound of every event: null follows the
// site's default, '' is silence, an id is that sound. The browser plays (assets/social.js): the pulse of the badges
// says how many of each event wait, a rise plays one sound, the most important event's.

const SOUNDS_MIN_BYTES = 256;
// 7.6.1: the admin's limits of an upload (Admin -> Sounds, kept in sounds.json): [default, lowest, highest]. The largest
// file in KB, the longest sound in seconds, the sounds of the admin's own and all of them together in MB.
const SOUNDS_LIMITS = ['max_kb'=>[512, 16, 2048], 'max_s'=>[15, 1, 30], 'max_count'=>[40, 1, 200], 'total_mb'=>[20, 1, 1024]];
const SOUNDS_PREROLL_MAX_MS = 3000;
const SOUNDS_NAME_MIN = 2;
const SOUNDS_NAME_MAX = 60;
// the events, in the order one pulse picks its one sound by. 7.8.0: an event for every type of notification
// (lib/notify_prefs.php NOTIFY_DEFAULTS has the same keys; the seven of 7.6.0 keep their names)
const SOUND_EVENTS = ['message_friend', 'message', 'sanction', 'comment_reply', 'comment_mention', 'friend', 'run_no', 'run_ok',
    'my_beaten', 'cmt_run', 'cmt_map', 'comment', 'req_ok', 'req_no', 'req_failed', 'up_done', 'up_removed', 'rot_added', 'rot_removed',
    'rate_map', 'rate_run', 'rate_list', 'rate_player', 'fav_map', 'list_add', 'tier_set', 'fw_climb', 'fw_upload', 'fw_rank', 'fw_ach', 'moderation', 'reports',
    'rot_new', 'notification'];
// the site's defaults as shipped (the admin changes them): good news, bad news and the rest each sound alike
const SOUND_DEFAULTS = ['message_friend'=>'b:incoming-message', 'message'=>'b:message-ping', 'sanction'=>'b:notification-alert',
    'comment_reply'=>'b:notification-good', 'comment_mention'=>'b:notification-alert', 'friend'=>'b:multi-pop',
    'run_no'=>'b:notification-beep', 'run_ok'=>'b:notification-good', 'my_beaten'=>'b:notification-effect', 'cmt_run'=>'b:notification-center',
    'cmt_map'=>'b:notification-center', 'comment'=>'b:notification-center', 'req_ok'=>'b:notification-good', 'req_no'=>'b:notification-beep',
    'req_failed'=>'b:notification-beep', 'up_done'=>'b:notification-good', 'up_removed'=>'b:notification-beep', 'rot_added'=>'b:notification-good',
    'rot_removed'=>'b:notification-beep', 'rate_map'=>'b:ding', 'rate_run'=>'b:ding', 'rate_list'=>'b:ding', 'rate_player'=>'b:ding', 'fav_map'=>'b:ding', 'list_add'=>'b:ding',
    'tier_set'=>'b:notification-7', 'fw_climb'=>'b:notify-8', 'fw_upload'=>'b:notify-8', 'fw_rank'=>'b:notify-8', 'fw_ach'=>'b:notify-8',
    'moderation'=>'b:notification-7', 'reports'=>'b:notification-7', 'rot_new'=>'b:new-notification-12', 'notification'=>'b:notification-7'];
const SOUND_TYPES = ['mp3'=>'audio/mpeg', 'ogg'=>'audio/ogg', 'wav'=>'audio/wav'];

// ---------------- the library ----------------

// The switch, the defaults and the uploads (data_dir/sounds.json), checked; once a request unless $fresh
function sounds_state(bool $fresh = false): array
{
    static $memo = null;
    if ($memo !== null && !$fresh) return $memo;
    $file = site_state_path('sounds.json');
    $raw = is_file($file) ? json_decode((string) file_get_contents($file), true, 8) : null;
    $raw = is_array($raw) ? $raw : [];
    $list = [];
    foreach (is_array($raw['list'] ?? null) ? $raw['list'] : [] as $s) {
        if (!is_array($s) || !is_string($s['id'] ?? null) || !preg_match('/^[0-9a-f]{16}$/D', $s['id'])
            || !is_string($s['kind'] ?? null) || !isset(SOUND_TYPES[$s['kind']]) || !is_string($s['sha1'] ?? null)
            || !preg_match('/^[0-9a-f]{40}$/D', $s['sha1'])) continue;
        $list[] = ['id'=>$s['id'], 'kind'=>$s['kind'], 'name'=>sound_clean_name((string) ($s['name'] ?? '')), 'size'=>(int) ($s['size'] ?? 0),
            'ms'=>isset($s['ms']) && is_int($s['ms']) ? $s['ms'] : null, 'sha1'=>$s['sha1'], 'at'=>(int) ($s['at'] ?? 0)];
    }
    $defaults = SOUND_DEFAULTS;
    if (is_array($raw['defaults'] ?? null)) {
        foreach (SOUND_EVENTS as $k) if (array_key_exists($k, $raw['defaults']) && is_string($raw['defaults'][$k])) $defaults[$k] = $raw['defaults'][$k];
    }
    // 7.6.1: the limits, each within its range (a file of 7.6.0 has none: the defaults)
    $limits = [];
    foreach (SOUNDS_LIMITS as $k => [$default, $low, $high]) {
        $v = $raw['limits'][$k] ?? $default;
        $limits[$k] = is_int($v) ? max($low, min($high, $v)) : $default;
    }
    return $memo = ['on'=>($raw['on'] ?? true) === true, 'defaults'=>$defaults, 'list'=>$list, 'limits'=>$limits];
}

function sounds_save_state(array $s): void
{
    write_site_file('sounds.json', json_encode(['on'=>(bool) $s['on'], 'defaults'=>$s['defaults'], 'list'=>array_values($s['list']),
        'limits'=>$s['limits']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    sounds_state(true);
}

// ---------------- 7.6.1: the limits of an upload ----------------

function sounds_limits(): array
{
    return sounds_state()['limits'];
}

// a size of php.ini (8M, 1G, ...) in bytes; 0 for none
function sound_ini_bytes(string $v): int
{
    $n = (int) $v;
    $unit = strtolower(substr(trim($v), -1));
    return $unit === 'g' ? $n << 30 : ($unit === 'm' ? $n << 20 : ($unit === 'k' ? $n << 10 : $n));
}

// What PHP takes in one upload, 0 when it says no limit: the smaller of upload_max_filesize and post_max_size, less
// what the other fields of the form need
function sounds_php_cap(): int
{
    $cap = 0;
    $file = sound_ini_bytes((string) ini_get('upload_max_filesize'));
    $post = sound_ini_bytes((string) ini_get('post_max_size'));
    if ($file > 0) $cap = $file;
    if ($post > 0) $cap = $cap > 0 ? min($cap, max(1, $post - 16384)) : max(1, $post - 16384);
    return $cap;
}

// The largest file an upload takes now: the admin's limit, or PHP's where it is smaller
function sounds_max_bytes(): int
{
    $max = sounds_limits()['max_kb'] * 1024;
    $cap = sounds_php_cap();
    return $cap > 0 ? min($max, $cap) : $max;
}

// The admin's limits from the form, each a whole number within its range; all together at least the largest file
function sounds_limits_save(array $values): void
{
    $out = [];
    foreach (SOUNDS_LIMITS as $k => [, $low, $high]) {
        $v = filter_var($values[$k] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>$low, 'max_range'=>$high]]);
        if ($v === false) throw new InvalidArgumentException(t('snd_limits_invalid'));
        $out[$k] = $v;
    }
    if ($out['total_mb'] * 1024 < $out['max_kb']) throw new InvalidArgumentException(t('snd_limits_invalid'));
    sounds_locked(static function (array $st) use ($out): void {
        $st['limits'] = $out;
        sounds_save_state($st);
    });
}

// The bytes of the sounds of the admin's own
function sounds_used_bytes(array $st): int
{
    return array_sum(array_map(static fn(array $s): int => (int) $s['size'], $st['list']));
}

// "512 KB", "1.5 MB"
function sound_size(int $bytes): string
{
    return $bytes >= 1048576 ? rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.') . ' MB' : sound_kb($bytes);
}

// "notify-8.mp3" -> "Notify 8": the name of an upload that came without one
function sound_name_from_file(string $file): string
{
    $base = (string) preg_replace('/\.[A-Za-z0-9]{1,5}$/D', '', basename(str_replace('\\', '/', $file)));
    return sound_clean_name(sound_pretty_name($base));
}

// one change of the list at a time (two admins, two tabs)
function sounds_locked(callable $change)
{
    $dir = dirname(site_state_path('sounds.json'));
    $h = fopen($dir . DIRECTORY_SEPARATOR . 'sounds.lock', 'c');
    if ($h === false) throw new RuntimeException('cannot lock the sounds');
    try {
        if (!flock($h, LOCK_EX)) throw new RuntimeException('cannot lock the sounds');
        return $change(sounds_state(true));
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

// The sounds can be on: the community's tables, the column of the preferences, and the admin's switch
function sounds_ready(): bool
{
    static $ok = null;
    return $ok ??= talk_ready() && has_column('zs_web_members', 'sound_prefs');
}

function sounds_on(): bool
{
    return sounds_ready() && sounds_state()['on'];
}

// "notification-center" -> "Notification center"
function sound_pretty_name(string $base): string
{
    return ucfirst(trim((string) preg_replace('/[-_]+/', ' ', $base)));
}

// The shipped files by id, scanned once a request; a file whose name is no plain slug is left out
function sounds_builtins(): array
{
    static $out = null;
    if ($out !== null) return $out;
    $out = [];
    $dir = ZS_ROOT . '/assets/sounds';
    foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f) {
        if (!preg_match('/^([a-z0-9][a-z0-9-]{0,48})\.(mp3|ogg|wav)$/D', $f, $m)) continue;
        // file: the path on the disk, for the library of Admin -> Sounds (never sent to a browser)
        $out['b:' . $m[1]] = ['id'=>'b:' . $m[1], 'name'=>sound_pretty_name($m[1]), 'url'=>asset('sounds/' . $f), 'ms'=>null, 'custom'=>false,
            'file'=>$dir . '/' . $f];
    }
    ksort($out);
    return $out;
}

function sound_file(array $s): string
{
    return site_state_path('sounds') . DIRECTORY_SEPARATOR . $s['id'] . '.' . $s['kind'];
}

// One address in every view, without a server (url() would add s=all in the view of all servers, which answers no
// call of the api): an upload belongs to the site, and one address is one copy in the browser's cache
function sound_url(array $s): string
{
    return base_path() . 'index.php?' . http_build_query(['p'=>'api', 'f'=>'sound', 'id'=>$s['id'], 'v'=>substr($s['sha1'], 0, 8)]);
}

// Everything that can be played, by id: the shipped files, then the uploads
function sounds_library(): array
{
    $lib = sounds_builtins();
    foreach (sounds_state()['list'] as $s) {
        $lib['c:' . $s['id']] = ['id'=>'c:' . $s['id'], 'name'=>$s['name'], 'url'=>sound_url($s), 'ms'=>$s['ms'], 'custom'=>true, 'size'=>$s['size'],
            'kind'=>$s['kind'], 'num'=>$s['id']];
    }
    return $lib;
}

// The default of every event, each a sound of the library or '' (none)
function sounds_defaults(?array $lib = null): array
{
    $lib ??= sounds_library();
    $out = [];
    foreach (SOUND_EVENTS as $k) {
        $id = (string) (sounds_state()['defaults'][$k] ?? '');
        $out[$k] = isset($lib[$id]) ? $id : '';
    }
    return $out;
}

// ---------------- what an upload is ----------------

// MPEG audio frames: their count and the length in ms, or null when the bytes are no run of frames (a file that merely
// holds 0xFF bytes is most files). A frame out of step counts when the next frame follows it; bytes between frames are
// skipped as a player skips them, so all the sound a player would play is measured (four frames, other bytes, then a
// minute of sound is a minute). Only the first 64 KB after the tag may be something else before the first frame.
function sound_mp3_scan(string $b): ?array
{
    $n = strlen($b);
    $i = 0;
    if (substr($b, 0, 3) === 'ID3' && $n > 10) {
        $size = ((ord($b[6]) & 0x7f) << 21) | ((ord($b[7]) & 0x7f) << 14) | ((ord($b[8]) & 0x7f) << 7) | (ord($b[9]) & 0x7f);
        $i = 10 + $size + ((ord($b[5]) & 0x10) ? 10 : 0);
    }
    $bitrates = [1=>[0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320], 2=>[0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160]];
    $rates = [1=>[44100, 48000, 32000], 2=>[22050, 24000, 16000], 25=>[11025, 12000, 8000]];
    // the Layer III frame at $at: [its bytes, its samples, the rate], or null
    $frame = static function (int $at) use ($b, $n, $bitrates, $rates): ?array {
        if ($at < 0 || $at + 4 > $n) return null;
        $h = (ord($b[$at]) << 24) | (ord($b[$at + 1]) << 16) | (ord($b[$at + 2]) << 8) | ord($b[$at + 3]);
        $version = [3=>1, 2=>2, 0=>25][($h >> 19) & 3] ?? null;
        $layer = 4 - (($h >> 17) & 3);
        $br = ($h >> 12) & 15;
        $sr = ($h >> 10) & 3;
        if (($h >> 21) !== 0x7ff || $version === null || $layer !== 3 || $br === 0 || $br === 15 || $sr === 3) return null;
        $rate = $rates[$version][$sr];
        $samples = $version === 1 ? 1152 : 576;
        $len = intdiv(intdiv($samples, 8) * $bitrates[$version === 1 ? 1 : 2][$br] * 1000, $rate) + (($h >> 9) & 1);
        return $len < 24 || $at + $len > $n ? null : [$len, $samples, $rate];
    };
    $frames = 0;
    $ms = 0.0;
    $inStep = false;
    $from = $i;
    while ($i + 4 <= $n) {
        $f = $frame($i);
        if ($f !== null && ($inStep || $frame($i + $f[0]) !== null)) {
            $inStep = true;
            $frames++;
            $ms += $f[1] * 1000 / $f[2];
            $i += $f[0];
            continue;
        }
        $inStep = false;
        if ($frames === 0 && $i - $from > 65536) return null;
        $next = strpos($b, "\xff", $i + 1);
        if ($next === false) break;
        $i = $next;
    }
    return $frames < 4 ? null : ['frames'=>$frames, 'ms'=>(int) round($ms)];
}

// RIFF/WAVE: the fmt and data chunks, for the length; null when it is no WAVE or one of a coding browsers do not play
// (PCM, float and extensible only)
function sound_wav_scan(string $b): ?array
{
    if (strlen($b) < 44 || substr($b, 0, 4) !== 'RIFF' || substr($b, 8, 4) !== 'WAVE') return null;
    $i = 12;
    $n = strlen($b);
    $rate = $ch = $bits = $data = $format = 0;
    while ($i + 8 <= $n) {
        $id = substr($b, $i, 4);
        $size = unpack('V', substr($b, $i + 4, 4))[1];
        // 2 GB or more, which a 32-bit PHP reads as below zero (the walk would go back for ever): no upload is that
        if ($size < 0) return null;
        if ($id === 'fmt ' && $i + 24 <= $n) {
            $f = unpack('vformat/vch/Vrate/Vbps/vblock/vbits', substr($b, $i + 8, 16));
            $format = (int) $f['format'];
            $ch = (int) $f['ch'];
            $rate = (int) $f['rate'];
            $bits = (int) $f['bits'];
        } elseif ($id === 'data') {
            $data = min($size, $n - $i - 8);
        }
        $i += 8 + $size + ($size & 1);
    }
    if ($rate <= 0 || $ch <= 0 || !in_array($format, [1, 3, 0xfffe], true)) return null;
    $perSecond = $rate * $ch * intdiv(max(8, $bits), 8);
    return ['ms'=>$perSecond > 0 ? (int) round($data * 1000 / $perSecond) : null];
}

// Ogg (Vorbis or Opus): the rate from the identification header of the first page (Opus counts at 48 kHz, less its
// pre-skip), the samples from the highest granule position of its pages; null when either is missing or the file is
// more than pages (a length that cannot be measured cannot be capped)
function sound_ogg_scan(string $b): ?array
{
    $n = strlen($b);
    if ($n < 58 || substr($b, 0, 4) !== 'OggS') return null;
    $off = 27 + ord($b[26]);
    if ($off + 20 > $n) return null;
    $preskip = 0;
    if (substr($b, $off, 8) === 'OpusHead') {
        $rate = 48000;
        $preskip = unpack('v', substr($b, $off + 10, 2))[1];
    } elseif (substr($b, $off, 7) === "\x01vorbis") {
        $rate = unpack('V', substr($b, $off + 12, 4))[1];
    } else {
        return null;
    }
    if ($rate <= 0) return null;
    // every page, one after the other to the end of the file (bytes that are no page could hold more sound than the
    // granules tell); the highest granule of the pages of the first stream
    $serial = substr($b, 14, 4);
    $top = -1;
    $i = 0;
    while ($i < $n) {
        if ($i + 27 > $n || substr($b, $i, 4) !== 'OggS' || ord($b[$i + 4]) !== 0) return null;
        $segs = ord($b[$i + 26]);
        if ($i + 27 + $segs > $n) return null;
        $body = $segs > 0 ? array_sum(unpack('C*', substr($b, $i + 27, $segs))) : 0;
        if (substr($b, $i + 14, 4) === $serial) {
            $granule = unpack('P', substr($b, $i + 6, 8))[1];
            if (is_int($granule) && $granule > $top) $top = $granule;
        }
        $i += 27 + $segs + $body;
    }
    if ($i !== $n || $top < 0) return null;
    return ['ms'=>(int) round(max(0, $top - $preskip) * 1000 / $rate)];
}

// What the bytes are: ['kind'=>mp3|ogg|wav, 'ms'=>int|null], or null for anything else
function sound_sniff(string $b): ?array
{
    if (substr($b, 0, 4) === 'OggS') {
        $ogg = sound_ogg_scan($b);
        return $ogg === null ? null : ['kind'=>'ogg', 'ms'=>$ogg['ms']];
    }
    $wav = sound_wav_scan($b);
    if ($wav !== null) return ['kind'=>'wav', 'ms'=>$wav['ms']];
    $mp3 = sound_mp3_scan($b);
    return $mp3 === null ? null : ['kind'=>'mp3', 'ms'=>$mp3['ms']];
}

// ---------------- the names ----------------

function sound_clean_name(string $name): string
{
    $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $name)));
    return mb_substr($name, 0, SOUNDS_NAME_MAX);
}

function sound_name_key(string $name): string
{
    return mb_strtolower(sound_clean_name($name), 'UTF-8');
}

// The rule of a name, the same for an upload and a renaming: something left after cleaning, long enough, no other sound
// of the library (a shipped one too) answering to it. A key of the words, or null.
function sound_name_problem(string $name, string $except = ''): ?string
{
    $name = sound_clean_name($name);
    if ($name === '') return 'snd_name_required';
    if (mb_strlen($name, 'UTF-8') < SOUNDS_NAME_MIN) return 'snd_name_short';
    $key = sound_name_key($name);
    foreach (sounds_builtins() as $b) if (sound_name_key($b['name']) === $key) return 'snd_name_taken';
    foreach (sounds_state()['list'] as $s) if ($s['id'] !== $except && sound_name_key($s['name']) === $key) return 'snd_name_taken';
    return null;
}

// ---------------- the admin's changes ----------------

// An uploaded file kept: the name first (the cheapest check), then the bytes, within the admin's limits (7.6.1; they
// are read again under the lock, an admin may change them meanwhile). Refused with InvalidArgumentException.
function sounds_store(string $name, string $path, int $size): array
{
    $max = sounds_limits()['max_kb'] * 1024;
    if ($size < SOUNDS_MIN_BYTES) throw new InvalidArgumentException(t('snd_too_small'));
    if ($size > $max) throw new InvalidArgumentException(t('snd_too_big', sound_size($max)));
    $bytes = (string) file_get_contents($path, false, null, 0, $max + 1);
    if (strlen($bytes) !== $size) throw new InvalidArgumentException(t('snd_not_audio'));
    $dir = site_state_path('sounds');
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('cannot create ' . $dir);
    return sounds_locked(static function (array $st) use ($name, $bytes, $size): array {
        $lim = $st['limits'];
        $name = sound_clean_name($name);
        if (($bad = sound_name_problem($name)) !== null) throw new InvalidArgumentException(t($bad));
        if ($size > $lim['max_kb'] * 1024) throw new InvalidArgumentException(t('snd_too_big', sound_size($lim['max_kb'] * 1024)));
        if (count($st['list']) >= $lim['max_count']) throw new InvalidArgumentException(t('snd_too_many', $lim['max_count']));
        if (sounds_used_bytes($st) + $size > $lim['total_mb'] * 1048576) throw new InvalidArgumentException(t('snd_total_full', sound_size($lim['total_mb'] * 1048576)));
        $kind = sound_sniff($bytes);
        if ($kind === null || ($kind['ms'] !== null && $kind['ms'] < 50)) throw new InvalidArgumentException(t('snd_not_audio'));
        if ($kind['ms'] !== null && $kind['ms'] > $lim['max_s'] * 1000) throw new InvalidArgumentException(t('snd_too_long', $lim['max_s']));
        $sha = sha1($bytes);
        foreach ($st['list'] as $s) if ($s['sha1'] === $sha) throw new InvalidArgumentException(t('snd_duplicate', $s['name']));
        $s = ['id'=>bin2hex(random_bytes(8)), 'kind'=>$kind['kind'], 'name'=>$name, 'size'=>$size, 'ms'=>$kind['ms'], 'sha1'=>$sha, 'at'=>time()];
        sounds_orphans_sweep();
        $file = sound_file($s);
        if (file_put_contents($file, $bytes) !== $size) {
            @unlink($file);
            throw new RuntimeException('cannot store the sound');
        }
        $st['list'][] = $s;
        try {
            sounds_save_state($st);
        } catch (Throwable $e) {
            // 7.7.0 (audit WWW-16): sounds.json is written whole or not at all (write_site_file); when it keeps the old
            // list, the file goes too (no sound off the list and outside its limits)
            if (!in_array($s['id'], array_column(sounds_state(true)['list'], 'id'), true)) @unlink($file);
            throw $e;
        }
        return $s;
    });
}

// 7.7.0 (audit WWW-16): the files of the sounds folder without their sound in sounds.json (a stop between the file and
// the list, or between a removal and its file) go. Called under the lock of the sounds, where every change of the list
// is made; a file of the last ten minutes stays, and without a sounds.json that reads nothing goes.
function sounds_orphans_sweep(): int
{
    $dir = site_state_path('sounds');
    $raw = is_file(site_state_path('sounds.json')) ? json_decode((string) @file_get_contents(site_state_path('sounds.json')), true, 8) : null;
    if (!is_dir($dir) || !is_array($raw) || !is_array($raw['list'] ?? null)) return 0;
    $known = [];
    foreach ($raw['list'] as $s) {
        if (is_array($s) && is_string($s['id'] ?? null) && is_string($s['kind'] ?? null)) $known[$s['id'] . '.' . $s['kind']] = true;
    }
    $gone = 0;
    foreach ((array) scandir($dir) as $name) {
        $name = (string) $name;
        if (isset($known[$name]) || !preg_match('/^[0-9a-f]{16}\.(?:ogg|wav|mp3)$/D', $name)) continue;
        $file = $dir . DIRECTORY_SEPARATOR . $name;
        if (time() - (int) @filemtime($file) >= 600 && @unlink($file)) $gone++;
    }
    return $gone;
}

// Only the name changes: the id stays, so every default and every member's choice still means the same sound
function sounds_rename(string $id, string $name): void
{
    sounds_locked(static function (array $st) use ($id, $name): void {
        foreach ($st['list'] as $i => $s) {
            if ($s['id'] !== $id) continue;
            $name = sound_clean_name($name);
            if (($bad = sound_name_problem($name, $id)) !== null) throw new InvalidArgumentException(t($bad));
            $st['list'][$i]['name'] = $name;
            sounds_save_state($st);
            return;
        }
        throw new InvalidArgumentException(t('adm_bad_action'));
    });
}

// A default that named it goes with it (to none); a member's choice of it follows the default from then on
// (sound_prefs_validate drops what the library no longer has)
function sounds_delete(string $id): void
{
    sounds_locked(static function (array $st) use ($id): void {
        foreach ($st['list'] as $i => $s) {
            if ($s['id'] !== $id) continue;
            array_splice($st['list'], $i, 1);
            foreach ($st['defaults'] as $k => $v) if ($v === 'c:' . $id) $st['defaults'][$k] = '';
            sounds_save_state($st);
            if (is_file(sound_file($s))) @unlink(sound_file($s));
            return;
        }
        throw new InvalidArgumentException(t('adm_bad_action'));
    });
}

// The switch and the defaults of the events from the form ('' = none; an id the library does not have is none)
function sounds_settings_save(bool $on, array $defaults): void
{
    sounds_locked(static function (array $st) use ($on, $defaults): void {
        $lib = sounds_library();
        $st['on'] = $on;
        foreach (SOUND_EVENTS as $k) {
            $v = is_string($defaults[$k] ?? null) ? $defaults[$k] : '';
            $st['defaults'][$k] = isset($lib[$v]) ? $v : '';
        }
        sounds_save_state($st);
    });
}

function sound_kb(int $bytes): string
{
    return number_format($bytes / 1024, 0, '.', ' ') . ' KB';
}

// "0.8 s"
function sound_length(?int $ms): string
{
    return $ms === null ? '' : number_format($ms / 1000, 1, '.', '') . ' s';
}

// ---------------- a member's preferences ----------------

// Off, 60 % loud, a second of silence first, every event on the site's default (7.6.1: the kind of the pre-roll is gone,
// it is silence; a 'pre_kind' kept by 7.6.0 is left out at the next save)
function sound_prefs_default(): array
{
    return ['on'=>0, 'vol'=>60, 'pre'=>1000, 'ev'=>array_fill_keys(SOUND_EVENTS, null)];
}

// Whatever came in (the stored JSON, a form, nothing) as preferences this code vouches for: numbers clamped, the
// pre-roll in tenths of a second, an event null (the default), '' (silence) or a sound of the library
function sound_prefs_validate($raw, array $ids): array
{
    $p = sound_prefs_default();
    if (is_string($raw)) $raw = json_decode($raw, true, 4);
    if (!is_array($raw)) return $p;
    $p['on'] = !empty($raw['on']) ? 1 : 0;
    if (isset($raw['vol']) && is_numeric($raw['vol'])) $p['vol'] = max(0, min(100, (int) $raw['vol']));
    if (isset($raw['pre']) && is_numeric($raw['pre'])) $p['pre'] = max(0, min(SOUNDS_PREROLL_MAX_MS, (int) (round((int) $raw['pre'] / 100) * 100)));
    $ev = is_array($raw['ev'] ?? null) ? $raw['ev'] : [];
    foreach (SOUND_EVENTS as $k) {
        // missing, null or no string at all: the default
        $v = $ev[$k] ?? null;
        if (!is_string($v)) continue;
        $p['ev'][$k] = $v === '' ? '' : (in_array($v, $ids, true) ? $v : null);
    }
    return $p;
}

function sound_prefs_of(?array $member, ?array $lib = null): array
{
    return sound_prefs_validate($member['sound_prefs'] ?? null, array_keys($lib ?? sounds_library()));
}

// The preferences of the signed-in member saved (its row made when it has none yet)
function sound_prefs_save(array $viewer, array $prefs): void
{
    // 7.8.0: only the events the member chose (null follows the default): the column stays small with every type
    $p = sound_prefs_validate($prefs, array_keys(sounds_library()));
    $p['ev'] = (object) array_filter($p['ev'], static fn($v): bool => $v !== null);
    $json = json_encode($p, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    community_atomic(static function () use ($viewer, $json): void {
        $m = social_lock_me($viewer);
        q('UPDATE zs_web_members SET sound_prefs=? WHERE id=?', [$json, (int) $m['id']]);
    });
}

// The sound of an event for these preferences, or null for silence
function sound_resolve(array $prefs, array $lib, array $defaults, string $kind): ?array
{
    $choice = $prefs['ev'][$kind] ?? null;
    if ($choice === '') return null;
    $id = $choice ?? ($defaults[$kind] ?? '');
    return $id !== '' ? ($lib[$id] ?? null) : null;
}

// What the browser needs to play by itself (assets/social.js), or null: the sounds off on the site, no member signed
// in, its sounds not on, or every event silent
function sound_client_config(): ?array
{
    static $memo = false;
    if ($memo !== false) return $memo;
    return $memo = sound_client_build();
}

function sound_client_build(): ?array
{
    if (!sounds_on()) return null;
    $me = people_me();
    $raw = $me['sound_prefs'] ?? null;
    $quick = is_string($raw) ? json_decode($raw, true, 4) : null;
    if (!is_array($quick) || empty($quick['on'])) return null;
    $lib = sounds_library();
    $p = sound_prefs_validate($raw, array_keys($lib));
    $defaults = sounds_defaults($lib);
    $ev = [];
    foreach (SOUND_EVENTS as $k) {
        $s = sound_resolve($p, $lib, $defaults, $k);
        if ($s !== null) $ev[$k] = $s['url'];
    }
    // me: whose counts the browser keeps between pages (assets/social.js, zs_snd)
    return $ev ? ['me'=>(int) ($me['id'] ?? 0), 'vol'=>$p['vol'], 'pre'=>$p['pre'], 'ev'=>$ev, 'order'=>SOUND_EVENTS] : null;
}

// For the pulse of a member who hears sounds: the newest unread message from a friend and from anyone else (by id: a
// count stays the same when one message is read as the next one comes, and the open conversation tells the browser
// the id it played, so the pulse does not play it again), and the unread notifications by event ('n'; 7.8.0: every
// event of its own, so one thing is one sound)
function sound_pulse_counts(array $viewer): array
{
    $out = ['pm_top_friend'=>0, 'pm_top_other'=>0, 'n'=>[]];
    $me = (int) ($viewer['member']['id'] ?? 0);
    try {
        if ($me > 0 && people_messages_on()) {
            $from = ' FROM ' . pm_mine_sql() . ' x JOIN zs_web_pm_messages m ON m.thread_id=x.id AND m.id>GREATEST(x.cleared, x.trash)';
            $where = " WHERE x.last_id>GREATEST(x.cleared, x.trash) AND m.sender_id<>? AND m.read_at=0 AND m.removed=''";
            $r = people_friends_on()
                ? row('SELECT COALESCE(MAX(CASE WHEN f.u_low IS NOT NULL THEN m.id END), 0) AS tf, COALESCE(MAX(CASE WHEN f.u_low IS NULL THEN m.id END), 0) AS tx'
                    . $from . " LEFT JOIN zs_web_friends f ON f.u_low=LEAST(x.other, ?) AND f.u_high=GREATEST(x.other, ?) AND f.status='accepted'"
                    . $where, [$me, $me, $me, $me, $me])
                : row('SELECT 0 AS tf, COALESCE(MAX(m.id), 0) AS tx' . $from . $where, [$me, $me, $me]);
            $out['pm_top_friend'] = (int) ($r['tf'] ?? 0);
            $out['pm_top_other'] = (int) ($r['tx'] ?? 0);
        }
        // 7.8.0: every type counted under its own event (lib/notify_prefs.php notify_type), 'notification' the rest
        if (notifications_ready()) {
            foreach (rows('SELECT kind, COUNT(*) AS n FROM zs_web_notifications WHERE owner=UNHEX(?) AND seen=0 GROUP BY kind', [$viewer['owner']]) as $r) {
                $event = notify_type((string) $r['kind']);
                $out['n'][$event] = ($out['n'][$event] ?? 0) + (int) $r['n'];
            }
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: sound counts: ' . $e->getMessage());
    }
    return $out;
}

// ---------------- the file of an upload ----------------

// Public as the shipped files are (while the switch is off too: the admin's list plays them); strongly cached (the address carries a part of the sha1: a new file is a new
// address), the type the sniff decided, never anything the uploader said
function sound_send(string $id): void
{
    $found = null;
    foreach (sounds_state()['list'] as $s) if ($s['id'] === $id) $found = $s;
    $file = $found !== null ? sound_file($found) : '';
    $size = $file !== '' && is_file($file) ? filesize($file) : false;
    if ($found === null || $size === false) api_out(404, ['error'=>'no such sound']);
    $etag = '"s' . $found['sha1'] . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: public, max-age=2592000, immutable');
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: ' . SOUND_TYPES[$found['kind']]);
    header('Content-Disposition: inline; filename="sound-' . $found['id'] . '.' . $found['kind'] . '"');
    // one byte range, as music_send (Safari's <audio> in Admin -> Sounds asks for them); several ranges or another
    // unit get the whole file, as HTTP allows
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
    echo (string) file_get_contents($file, false, null, $from, $to - $from + 1);
    exit;
}
