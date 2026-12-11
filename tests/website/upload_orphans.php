<?php
// php tests/website/upload_orphans.php: 7.7.0 (audit WWW-16). An uploaded track or sound whose list cannot be written
// goes with it (lib/music.php music_store, lib/sounds.php sounds_store), and a file left without its entry by a stop
// between the two (or between a removal and its file) goes at the next upload, under the lock of the list - never a
// file of the list, never anything when the list does not read. A data folder in the temporary directory.
declare(strict_types=1);
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
require __DIR__ . '/../../website/lib/music.php';
require __DIR__ . '/../../website/lib/sounds.php';

$GLOBALS['data'] = sys_get_temp_dir() . '/zs-orphans-' . bin2hex(random_bytes(6));
mkdir($GLOBALS['data'], 0777, true);
$GLOBALS['fail_write'] = '';
function site_state_path(string $name): string { return $GLOBALS['data'] . '/' . $name; }
function write_site_file(string $name, string $body): void
{
    if ($GLOBALS['fail_write'] === $name) throw new RuntimeException('cannot write ' . $name);
    $tmp = $GLOBALS['data'] . '/.tmp-' . bin2hex(random_bytes(4));
    file_put_contents($tmp, $body);
    rename($tmp, $GLOBALS['data'] . '/' . $name);
}
function read_json_file(string $file, array $default = [], int $depth = 8): array
{
    $v = is_file($file) ? json_decode((string) file_get_contents($file), true, $depth) : null;
    return is_array($v) ? $v : $default;
}
function t(string $key, ...$args): string { return $key; }
function asset(string $file): string { return '/assets/' . $file; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
function files_in(string $dir): array
{
    $out = [];
    foreach ((array) @scandir($GLOBALS['data'] . '/' . $dir) as $f) if ($f !== '.' && $f !== '..') $out[] = $f;
    sort($out);
    return $out;
}
function wav_bytes(int $n): string
{
    $data = str_repeat("\0\x10", $n);
    $fmt = pack('vvVVvv', 1, 1, 8000, 16000, 2, 16);
    $body = 'WAVE' . 'fmt ' . pack('V', strlen($fmt)) . $fmt . 'data' . pack('V', strlen($data)) . $data;
    return 'RIFF' . pack('V', strlen($body)) . $body;
}
function track(string $bytes): string
{
    $f = $GLOBALS['data'] . '/in-' . bin2hex(random_bytes(4));
    file_put_contents($f, $bytes);
    return $f;
}
function age(string $file, int $seconds): void { touch($file, time() - $seconds); }

try {
    // ---- music ----
    $one = music_store(track(wav_bytes(4000)), strlen(wav_bytes(4000)), 'One', false);
    check(count(music_tracks(true)) === 1 && files_in('music') === [$one['id'] . '.wav'], 'a track: one entry, one file');
    // the list cannot be written: the file goes too
    $GLOBALS['fail_write'] = 'music.json';
    $failed = false;
    try { music_store(track(wav_bytes(4100)), strlen(wav_bytes(4100)), 'Two', false); } catch (RuntimeException $e) { $failed = true; }
    $GLOBALS['fail_write'] = '';
    check($failed && count(music_tracks(true)) === 1 && files_in('music') === [$one['id'] . '.wav'], 'a list that cannot be written: no file left off it');
    // a stop between the file and the list left one: the next upload takes it away (an old one; a new one waits)
    $stray = $GLOBALS['data'] . '/music/0123456789abcdef.wav';
    file_put_contents($stray, wav_bytes(100));
    $fresh = $GLOBALS['data'] . '/music/fedcba9876543210.mp3';
    file_put_contents($fresh, 'ID3');
    $other = $GLOBALS['data'] . '/music/notes.txt';
    file_put_contents($other, 'kept');
    age($stray, 3600);
    age($other, 3600);
    age($GLOBALS['data'] . '/music/' . $one['id'] . '.wav', 3600);
    $three = music_store(track(wav_bytes(4200)), strlen(wav_bytes(4200)), 'Three', false);
    check(!is_file($stray) && is_file($fresh) && is_file($other), 'the next upload takes away an old file without its track (only that)');
    check(is_file(music_file($one)) && is_file(music_file($three)) && count(files_in('music')) === 4 && count(music_tracks(true)) === 2,
        'the tracks of the list stay');
    // a list that does not read: nothing goes
    age($fresh, 3600);
    file_put_contents($GLOBALS['data'] . '/music.json', '{broken');
    check(music_orphans_sweep() === 0 && is_file($fresh), 'a broken list: nothing goes');
    unlink($GLOBALS['data'] . '/music.json');
    check(music_orphans_sweep() === 0 && is_file($fresh), 'no list: nothing goes');

    // ---- sounds ----
    $s1 = sounds_store('First sound', track(wav_bytes(4000)), strlen(wav_bytes(4000)));
    check(files_in('sounds') === [$s1['id'] . '.wav'], 'a sound: one file');
    $GLOBALS['fail_write'] = 'sounds.json';
    $failed = false;
    try { sounds_store('Second sound', track(wav_bytes(4100)), strlen(wav_bytes(4100))); } catch (RuntimeException $e) { $failed = true; }
    $GLOBALS['fail_write'] = '';
    check($failed && count(sounds_state(true)['list']) === 1 && files_in('sounds') === [$s1['id'] . '.wav'], 'sounds.json that cannot be written: no file left off it');
    $stray = $GLOBALS['data'] . '/sounds/00112233445566aa.mp3';
    file_put_contents($stray, 'ID3');
    age($stray, 3600);
    age($GLOBALS['data'] . '/sounds/' . $s1['id'] . '.wav', 3600);
    $s3 = sounds_store('Third sound', track(wav_bytes(4200)), strlen(wav_bytes(4200)));
    check(!is_file($stray) && is_file(sound_file($s1)) && is_file(sound_file($s3)) && count(files_in('sounds')) === 2,
        'the next upload takes away an old sound without its entry, the listed ones stay');
} finally {
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($GLOBALS['data'], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($all as $f) {
        if ($f->isFile()) @unlink($f->getPathname()); else @rmdir($f->getPathname());
    }
    @rmdir($GLOBALS['data']);
}
echo "Upload orphans OK\n";
