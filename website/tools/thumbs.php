<?php
// Draws the card pictures of the tab "All maps" (lib/allmaps.php) ahead of the visitors, one map at a time,
// measures the map files for the tab's orders (dimensions, polygons: 7.5.0), then takes away the pictures of map
// files that are gone or changed. Run it as the user of the website (the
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
            $file = thumb_base($name) . '-' . thumb_key($name . '.pms', $index['sizes'][$i], $index['times'][$i], thumb_scope($sid)) . '-' . ALLMAPS_THUMB;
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

    // 7.5.0: the measures of the map files (lib/allmaps.php allmaps_measures): a file is read once, and again when
    // its size or time changes; the measures of files that are gone go with them
    foreach ($servers as $sid) {
        if ($stop || time() >= $until) break;
        $index = allmaps_index($sid);
        $facts = allmaps_facts_read($sid);
        $keep = $todo = [];
        foreach ($index['names'] as $i => $name) {
            $lower = mb_strtolower($name);
            $f = $facts[$lower] ?? null;
            if (is_array($f) && count($f) === 5 && (int) $f[0] === (int) $index['sizes'][$i] && (int) $f[1] === (int) $index['times'][$i]) $keep[$lower] = $f;
            else $todo[] = $i;
        }
        $measured = 0;
        foreach ($todo as $i) {
            if ($stop || time() >= $until) break;
            $name = $index['names'][$i];
            $src = thumb_source($name, $sid);
            // the file the index saw (another folder of the server may have one of the same name)
            if ($src === null || (int) @filesize($src[0]) !== (int) $index['sizes'][$i] || (int) @filemtime($src[0]) !== (int) $index['times'][$i]) continue;
            $fact = [(int) $index['sizes'][$i], (int) $index['times'][$i], 0, 0, -1];
            $bytes = $index['sizes'][$i] <= PMS_MAX_BYTES ? @file_get_contents($src[0]) : false;
            // a file that could not be read now (a disk error) is no broken map: no measure is kept, it is read again
            // at the next run (and the view may take the rotation's meanwhile)
            if ($bytes === false && $index['sizes'][$i] <= PMS_MAX_BYTES) continue;
            if (is_string($bytes)) {
                try {
                    $d = pms_details($bytes);
                    $fact = [$fact[0], $fact[1], (int) $d['width'], (int) $d['height'], (int) $d['polygons']];
                } catch (Throwable $e) {
                    // no map: it stays without measures (polygons -1) until the file changes
                }
            }
            $keep[mb_strtolower($name)] = $fact;
            if (++$measured % 1000 === 0) {
                allmaps_facts_write($sid, $keep + $facts);
                $say(sprintf('server %d: %d of %d maps measured now', $sid, $measured, count($todo)));
            }
        }
        // the old entries of maps not measured yet stay until their turn (a run that stopped goes on next time);
        // entries of files that are gone go
        $live = array_flip(array_map('mb_strtolower', $index['names']));
        $save = array_intersect_key($keep + $facts, $live);
        if ($measured || count($save) !== count($facts)) allmaps_facts_write($sid, $save);
        $say(sprintf('server %d: measures of %d of %d maps (%d now)', $sid, count(array_filter($save, static fn($f): bool => (int) $f[4] >= 0)),
            count($index['names']), $measured));
    }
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
        // 7.7.0: with the folders of the textures and sceneries of the server (lib/thumb.php thumb_scope)
        $live[thumb_base($name)][thumb_key($name . '.pms', $index['sizes'][$i], $index['times'][$i], thumb_scope($sid))] = true;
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
