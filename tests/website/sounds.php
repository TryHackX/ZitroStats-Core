<?php
declare(strict_types=1);
// 7.6.0: the sounds of the notifications (website/lib/sounds.php) without a database or a web server: what an upload is
// told to be from its bytes (the 13 shipped MP3s, PCM WAVE made here, Ogg pages with Opus and Vorbis headers made here,
// and files that must be refused), the names, and a member's preferences checked and resolved.
require __DIR__ . '/../../website/lib/sounds.php';

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
}

function wav(int $format, int $rate, int $bits, string $data): string
{
    $fmt = pack('vvVVvv', $format, 1, $rate, $rate * intdiv($bits, 8), intdiv($bits, 8), $bits);
    $body = 'WAVE' . 'fmt ' . pack('V', strlen($fmt)) . $fmt . 'data' . pack('V', strlen($data)) . $data;
    return 'RIFF' . pack('V', strlen($body)) . $body;
}

function ogg_page(int $granule, int $seq, string $payload, int $type = 0): string
{
    $segs = str_repeat("\xff", intdiv(strlen($payload), 255)) . chr(strlen($payload) % 255);
    return 'OggS' . "\0" . chr($type) . pack('P', $granule) . pack('V', 0x1234) . pack('V', $seq) . pack('V', 0) . chr(strlen($segs)) . $segs . $payload;
}

$shipped = glob(__DIR__ . '/../../website/assets/sounds/*.mp3');
check(count($shipped) === 13, 'the 13 shipped sounds');
foreach ($shipped as $f) {
    $r = sound_sniff((string) file_get_contents($f));
    check($r !== null && $r['kind'] === 'mp3' && $r['ms'] > 50 && $r['ms'] <= SOUNDS_LIMITS['max_s'][0] * 1000, basename($f) . ' is an MP3 under the cap');
}
$mp3 = (string) file_get_contents($shipped[0]);
check(sound_sniff(substr($mp3, 0, 100)) === null, 'the first 100 bytes of an MP3 are no run of frames');
// other bytes between the frames are skipped as a player skips them: what follows them is measured too (the cap
// cannot be passed by a few frames, something else, then the long sound)
$one = sound_sniff($mp3)['ms'];
$r = sound_sniff($mp3 . str_repeat("\0", 3000) . $mp3);
check($r !== null && $r['kind'] === 'mp3' && abs($r['ms'] - 2 * $one) <= 30, 'an MP3, other bytes, the MP3 again: both measured (' . ($r['ms'] ?? '-') . ' ms of ' . 2 * $one . ')');

// WAVE: PCM of 0.5 s, 16 s (over the cap), ADPCM (no browser plays it), empty
$r = sound_sniff(wav(1, 8000, 16, str_repeat("\0\x10", 4000)));
check($r === ['kind'=>'wav', 'ms'=>500], 'PCM WAVE of 500 ms');
$r = sound_sniff(wav(1, 8000, 8, str_repeat("\x80", 128000)));
check($r !== null && $r['ms'] === 16000 && $r['ms'] > SOUNDS_LIMITS['max_s'][0] * 1000, 'a WAVE of 16 s is measured (and over the default cap)');
check(sound_sniff(wav(2, 8000, 4, str_repeat("\0", 4000))) === null, 'an ADPCM WAVE is refused');
$r = sound_sniff(wav(1, 8000, 16, '') . str_repeat("\0", 300));
check($r !== null && $r['ms'] === 0, 'an empty WAVE has no length (the upload refuses it as no sound)');

// Ogg: Opus at 48 kHz less its pre-skip, past a last page without a granule; Vorbis at its own rate; headers only
$head = 'OpusHead' . chr(1) . chr(1) . pack('v', 312) . pack('V', 48000) . pack('v', 0) . chr(0);
$opus = ogg_page(0, 0, $head, 2) . ogg_page(0, 1, 'OpusTags' . pack('V', 4) . 'test' . pack('V', 0)) . ogg_page(-1, 2, str_repeat("\0", 200))
    . ogg_page(48000 + 312, 3, str_repeat("\0", 120), 4) . ogg_page(-1, 4, str_repeat("\0", 10));
check(sound_sniff($opus) === ['kind'=>'ogg', 'ms'=>1000], 'Ogg Opus of 1 s');
check(sound_sniff($opus . ogg_page(4800, 5, str_repeat("\0", 10))) === ['kind'=>'ogg', 'ms'=>1000], 'a last page with a lower granule: the highest counts');
check(sound_sniff($opus . 'other bytes') === null, 'bytes after the pages: refused (they could hide more sound)');
check(sound_sniff(substr($opus, 0, -5)) === null, 'a last page cut short: refused');
$vorbis = ogg_page(0, 0, "\x01vorbis" . pack('V', 0) . chr(1) . pack('V', 22050) . pack('VVV', 0, 64000, 0) . "\xb8\x01", 2)
    . ogg_page(0, 1, str_repeat("\0", 250)) . ogg_page(44100, 2, str_repeat("\0", 100), 4);
check(sound_sniff($vorbis) === ['kind'=>'ogg', 'ms'=>2000], 'Ogg Vorbis of 2 s at 22050 Hz');
$r = sound_sniff(ogg_page(0, 0, $head, 2) . ogg_page(-1, 1, str_repeat("\0", 300)));
check($r === null || $r['ms'] < 50, 'an Ogg of headers only has no length worth a sound');
check(sound_sniff(ogg_page(0, 0, 'Speex   ' . str_repeat("\0", 60), 2) . str_repeat("\0", 300)) === null, 'an Ogg of another codec is refused');

// other files
check(sound_sniff("\x89PNG\r\n\x1a\n" . str_repeat("\0\x01\x02", 700)) === null, 'a PNG is no sound');
check(sound_sniff(str_repeat('This is no sound at all. ', 80)) === null, 'text is no sound');
check(sound_sniff(str_repeat("\xff", 4000)) === null, 'bytes of 0xFF are no MP3');

// names
check(sound_clean_name("  Ding\x07  \n dong ") === 'Ding dong', 'a name loses control characters and runs of spaces');
check(mb_strlen(sound_clean_name(str_repeat('ż', 80))) === SOUNDS_NAME_MAX, 'a name is cut at its limit');
check(sound_pretty_name('notification-center') === 'Notification center', 'a shipped file gets a readable name');
check(sound_name_key('Ąę Dźwięk') === 'ąę dźwięk', 'names compare without case');

// preferences
$ids = ['b:ding', 'c:0123456789abcdef'];
$p = sound_prefs_validate(['on'=>'1', 'vol'=>150, 'pre'=>1234, 'pre_kind'=>'bogus', 'ev'=>['message'=>'c:0123456789abcdef', 'comment'=>'',
    'friend'=>'c:ffffffffffffffff', 'notification'=>['x'], 'nonsense'=>'b:ding']], $ids);
check($p['on'] === 1 && $p['vol'] === 100 && $p['pre'] === 1200 && !array_key_exists('pre_kind', $p), 'clamped, rounded; the kind of pre-roll of 7.6.0 is left out (7.6.1: silence only)');
check($p['ev']['message'] === 'c:0123456789abcdef' && $p['ev']['comment'] === '' && $p['ev']['friend'] === null && $p['ev']['notification'] === null
    && !isset($p['ev']['nonsense']) && array_keys($p['ev']) === SOUND_EVENTS, 'a sound kept, silence kept, the unknown and the wrong follow the default');
$p = sound_prefs_validate('{"on":0,"vol":-5,"pre":99999}', $ids);
check($p['on'] === 0 && $p['vol'] === 0 && $p['pre'] === SOUNDS_PREROLL_MAX_MS, 'clamped both ways from JSON');
check(sound_prefs_validate('not json', $ids) === sound_prefs_default(), 'broken JSON gives the defaults');
// 7.8.0: a sound for every type of notification; the column is TEXT (tools/community.sql), and a member who chose
// the longest name for every event still stays far below it
check(strlen(json_encode(sound_prefs_validate(['on'=>1, 'vol'=>100, 'pre'=>3000, 'pre_kind'=>'silence',
    'ev'=>array_fill_keys(SOUND_EVENTS, 'b:' . str_repeat('a', 49))], ['b:' . str_repeat('a', 49)]))) <= 8000, 'the longest preferences fit their column');
check(count(SOUND_EVENTS) === count(array_unique(SOUND_EVENTS)) && SOUND_EVENTS[0] === 'message_friend' && SOUND_EVENTS[count(SOUND_EVENTS) - 1] === 'notification',
    'every event once, a message from a friend first, any other notification last');
$lib = ['b:ding'=>['id'=>'b:ding'], 'b:pop'=>['id'=>'b:pop']];
$defaults = array_fill_keys(SOUND_EVENTS, 'b:pop');
$p = sound_prefs_default();
check(sound_resolve($p, $lib, $defaults, 'message')['id'] === 'b:pop', 'null follows the default');
$p['ev']['message'] = '';
check(sound_resolve($p, $lib, $defaults, 'message') === null, "'' is silence");
$p['ev']['message'] = 'b:ding';
check(sound_resolve($p, $lib, $defaults, 'message')['id'] === 'b:ding', 'an own choice wins');
$defaults['friend'] = '';
check(sound_resolve(sound_prefs_default(), $lib, $defaults, 'friend') === null, 'a default of none is silence');
check(count(SOUND_DEFAULTS) === count(SOUND_EVENTS) && !array_diff(SOUND_EVENTS, array_keys(SOUND_DEFAULTS)), 'every event has a shipped default');
foreach (SOUND_DEFAULTS as $id) check(is_file(__DIR__ . '/../../website/assets/sounds/' . substr($id, 2) . '.mp3'), $id . ' is shipped');

// 7.6.1: the limits of an upload, the sizes in words, the name taken from a file
foreach (SOUNDS_LIMITS as $k => [$default, $low, $high]) check($low <= $default && $default <= $high, $k . ': the default lies in its range');
check(SOUNDS_LIMITS['total_mb'][0] * 1024 >= SOUNDS_LIMITS['max_kb'][0] * SOUNDS_LIMITS['max_count'][0], 'the default total holds the default count of the largest files');
check(sound_ini_bytes('8M') === 8388608 && sound_ini_bytes('1G') === 1073741824 && sound_ini_bytes('512k') === 524288 && sound_ini_bytes('2048') === 2048
    && sound_ini_bytes('0') === 0 && sound_ini_bytes('') === 0, 'the sizes of php.ini');
check(sound_size(524288) === '512 KB' && sound_size(1572864) === '1.5 MB' && sound_size(20 * 1048576) === '20 MB' && sound_size(1048576) === '1 MB', 'sizes in words');
check(sound_name_from_file('notify-8.mp3') === 'Notify 8' && sound_name_from_file('C:\\fakepath\\my_new__sound.OGG') === 'My new sound'
    && sound_name_from_file('a.b.wav') === 'A.b' && sound_name_from_file('.mp3') === '', 'a name from the name of a file');
echo "sounds: all checks passed\n";
