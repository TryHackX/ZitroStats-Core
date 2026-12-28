<?php
// php tests/website/download_lock.php: one download of maps at a time from one network (lib/rotation.php
// rotation_client_transfer), also after a transfer that outlasted its lock in APCu. Every download is a PHP process of its
// own; the stand-in of APCu is a file between them and behaves as the real one: a counter lowered below a missing key
// makes it, without an end.
declare(strict_types=1);
require __DIR__ . '/common.inc';
if (extension_loaded('apcu')) {
    fwrite(STDERR, "skipped: this PHP has APCu, the test brings its own\n");
    exit(2);
}
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
function apcu_enabled(): bool { return true; }
function apcu_add(string $k, $v, int $ttl = 0): bool { if (isset($GLOBALS['apcu'][$k])) return false; $GLOBALS['apcu'][$k] = $v; return true; }
function apcu_inc(string $k) { return $GLOBALS['apcu'][$k] = ($GLOBALS['apcu'][$k] ?? 0) + 1; }
function apcu_dec(string $k) { return $GLOBALS['apcu'][$k] = ($GLOBALS['apcu'][$k] ?? 0) - 1; }
function apcu_delete(string $k): bool { unset($GLOBALS['apcu'][$k]); return true; }
function cfg(string $key, $default = null) { return $default; }
require ZS_ROOT . '/lib/util.php';
require ZS_ROOT . '/lib/rotation.php';

$file = $argv[2] ?? sys_get_temp_dir() . '/zs-lock-' . bin2hex(random_bytes(6)) . '.json';
if (isset($argv[1])) {
    // a download: "ends" takes its slot and gives it back, "outlasts" finds its lock gone when it ends, "runs" goes on
    $GLOBALS['apcu'] = json_decode((string) file_get_contents($file), true);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    echo rotation_client_transfer(1) ? 'taken' : 'refused', "\n";
    if ($argv[1] === 'outlasts') $GLOBALS['apcu'] = [];
    $save = static fn() => file_put_contents($file, json_encode($GLOBALS['apcu']));
    if ($argv[1] === 'runs') $save();
    else register_shutdown_function($save);
    exit;
}
$download = static function (string $how) use ($file): string {
    exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'xdebug.mode=off', __FILE__, $how, $file])) . ' 2>&1', $out, $code);
    return $code === 0 ? (string) end($out) : implode("\n", $out);
};
try {
    file_put_contents($file, '{}');
    same(['taken', 'taken'], [$download('ends'), $download('ends')], 'one after another');
    same('taken', $download('runs'), 'one that goes on');
    same('refused', $download('ends'), 'a second one at the same time is refused');
    same('refused', $download('ends'), 'and the refused one gives nobody\'s slot back');
    file_put_contents($file, '{}');
    same('taken', $download('outlasts'), 'a transfer longer than its lock');
    same('taken', $download('runs'), 'the next one after it');
    same('refused', $download('ends'), 'still one at a time');
} finally {
    unlink($file);
}
echo "Download lock OK\n";
