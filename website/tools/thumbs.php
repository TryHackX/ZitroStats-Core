<?php
// Draws the card pictures of the tab "All maps" (lib/allmaps.php) ahead of the visitors, one map at a time,
// then takes away the pictures of map files that are gone or changed. Run it as the user of the website (the
// owner of data_dir), at a low priority, for example:
//   sudo -u www-data nice -n 19 ionice -c3 php tools/thumbs.php      the servers that show the tab
//   php tools/thumbs.php --server=2 --limit=500                      one server, at most 500 new pictures
//   php tools/thumbs.php --prune                                     only the clean-up
//   php tools/thumbs.php --pack                                      only the archives of all maps (7.2.0)
// A run stops after --hours (6) and a new run goes on where it stopped: pictures already made are skipped,
// and so are the files of the archives already read.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$opts = getopt('', ['server:', 'limit:', 'hours:', 'prune', 'pack', 'quiet', 'help']);
if ($opts === false || isset($opts['help'])) {
    echo "php tools/thumbs.php [--server=ID] [--limit=N] [--hours=H] [--prune | --pack] [--quiet]\n";
    exit(0);
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';
require dirname(__DIR__) . '/lib/bootstrap.php';
if (function_exists('proc_nice')) @proc_nice(19);

$quiet = isset($opts['quiet']);
$say = static function (string $line) use ($quiet): void {
    if (!$quiet) echo date('H:i:s'), ' ', $line, "\n";
};
// --pack: the archives of the whole collection that the tab offers (lib/allmaps.php allmaps_pack_build). They
// have their own lock, so this runs beside the drawing of the pictures.
if (isset($opts['pack'])) {
    if (!allmaps_pack_variants()) {
        $say('The archives of all maps are off (admin: Settings).');
        exit(0);
    }
    $settings = allmaps_settings();
    $code = 0;
    foreach (array_keys(registered_servers()) as $sid) {
        $sid = (int) $sid;
        if (isset($opts['server']) ? $sid !== (int) $opts['server'] : empty($settings['servers'][$sid])) continue;
        if (allmaps_pack_state($sid)['fresh']) {
            $say("server $sid: the archives are ready");
            continue;
        }
        if (!allmaps_pack_build($sid, (int) round(3600 * max(0.05, (float) ($opts['hours'] ?? 6))), $say)) {
            $say("server $sid: not finished (another run is busy, or the time is up: run it again)");
            $code = 2;
        }
    }
    exit($code);
}

$dir = thumb_dir();
if ($dir === '') {
    fwrite(STDERR, "No writable folder for the pictures (config.php data_dir).\n");
    exit(1);
}
$lock = fopen($dir . '/.warm.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another tools/thumbs.php is running.\n");
    exit(1);
}
$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $signal) pcntl_signal($signal, static function () use (&$stop): void { $stop = true; });
}

$registered = array_keys(registered_servers());
if (isset($opts['server'])) {
    if (!in_array((int) $opts['server'], $registered, true)) {
        fwrite(STDERR, "Unknown ServerID.\n");
        exit(1);
    }
    $servers = [(int) $opts['server']];
} else {
    $settings = allmaps_settings();
    $servers = array_values(array_filter($registered, static fn(int $sid): bool => !empty($settings['servers'][$sid])));
    if (!$servers && !isset($opts['prune'])) $say('No server shows the tab "All maps": nothing to draw (admin: Settings, or --server=ID).');
}

if (!isset($opts['prune'])) {
    $limit = isset($opts['limit']) ? max(1, (int) $opts['limit']) : PHP_INT_MAX;
    $until = time() + (int) round(3600 * max(0.05, (float) ($opts['hours'] ?? 6)));
    $have = array_flip(array_map('strval', (array) scandir($dir)));
    $drawn = $failed = 0;
    foreach ($servers as $sid) {
        $index = allmaps_index($sid);
        $all = count($index['names']);
        $say(sprintf('server %d: %d maps', $sid, $all));
        $ready = 0;
        foreach ($index['names'] as $i => $name) {
            if ($stop || $drawn >= $limit || time() >= $until) break 2;
            $file = thumb_base($name) . '-' . thumb_key($name . '.pms', $index['sizes'][$i], $index['times'][$i]) . '-' . ALLMAPS_THUMB;
            if (isset($have[$file . '.webp']) || isset($have[$file . '.png'])) {
                ++$ready;
                continue;
            }
            $src = thumb_source($name, $sid);
            if ($src === null || thumb_failed($name, $src)) {
                ++$failed;
                continue;
            }
            // the website draws too (two at once): wait for a free slot a few times
            for ($try = 0; $try < 5; $try++) {
                $made = thumb_file($name, ALLMAPS_THUMB, $src, $busy);
                set_time_limit(0);
                if ($made !== null || !$busy || $stop) break;
                sleep(2);
            }
            if ($made !== null) {
                ++$drawn;
                ++$ready;
                $have[basename($made)] = true;
                if ($drawn % 250 === 0) $say(sprintf('server %d: %d of %d ready (%d drawn now, %d failed)', $sid, $ready, $all, $drawn, $failed));
            } else {
                ++$failed;
            }
        }
        $say(sprintf('server %d: %d of %d ready', $sid, $ready, $all));
    }
    $say(sprintf('drawn %d, failed or skipped %d%s', $drawn, $failed, $stop ? ' (stopped)' : (time() >= $until ? ' (time is up: run it again)' : '')));
}

// The clean-up: a picture of no map file of any server (the file changed or is gone), the heat of the old
// naming (lib/thumb.php heat_file), failure marks older than a day, pieces of a drawing that died.
$live = [];
foreach ($registered as $sid) {
    $index = allmaps_index($sid);
    if (!$index['names'] && allmaps_dirs($sid)) {
        $say("server $sid lists no maps now: nothing is removed");
        exit(0);
    }
    foreach ($index['names'] as $i => $name) {
        $live[thumb_base($name)][thumb_key($name . '.pms', $index['sizes'][$i], $index['times'][$i])] = true;
    }
}
$removed = $bytes = 0;
foreach ((array) scandir($dir) as $f) {
    $f = (string) $f;
    $path = $dir . '/' . $f;
    $old = false;
    if (preg_match('/^([A-Za-z0-9_]*-[0-9a-f]{6})-([0-9a-f]{10})-\d+\.(?:webp|png)$/D', $f, $m)) {
        $old = !isset($live[$m[1]][$m[2]]);
    } elseif (preg_match('/^([A-Za-z0-9_]*-[0-9a-f]{6})-heat-(?:kills|deaths)-[0-9a-f]{10}\.(?:webp|png)$/D', $f)) {
        $old = true;
    } elseif (preg_match('/^([A-Za-z0-9_]*-[0-9a-f]{6})-heat-s\d+-(?:kills|deaths)-[0-9a-f]{10}\.(?:webp|png)$/D', $f, $m)) {
        $old = !isset($live[$m[1]]);
    } elseif (preg_match('/^[A-Za-z0-9_]*-[0-9a-f]{6}-[0-9a-f]{10}\.fail$/D', $f)) {
        $old = time() - (int) @filemtime($path) > 86400;
    } elseif (str_ends_with($f, '.tmp') || preg_match('/^\.[A-Za-z0-9_]*-[0-9a-f]{6}\.lock$/D', $f)) {
        // a piece of a drawing that died, the lock of a map of an older version of lib/thumb.php
        $old = time() - (int) @filemtime($path) > 3600;
    }
    if ($old && is_file($path)) {
        $size = (int) @filesize($path);
        if (@unlink($path)) {
            ++$removed;
            $bytes += $size;
        }
    }
}
$say(sprintf('removed %d old pictures (%.1f MB)', $removed, $bytes / 1048576));
