<?php
// ZIP archives written on the fly. One map with its textures and sceneries is deflated in memory. The whole
// collection of a server's map files (the tab "All maps") and the maps of its rotation are stored, not
// compressed, and streamed: the length is known before the first byte, a broken download goes on with a range,
// and beyond 4 GiB or 65535 files the archive carries the ZIP64 records. A stored entry needs its CRC-32 in its
// header before its data: the CRC-32 of every file of a collection is kept in data_dir by its path, size and
// time, so a file is read once for it (lib/allmaps.php pack_build()).
declare(strict_types=1);

// one map's archive: at most this much
const ZIP_MAP_MAX = 67108864;
// a file of a collection: at most this much (a texture or a map is far smaller)
const ZIP_FILE_MAX = 268435456;

// the MS-DOS time and date of a unix time (local time of the site, as archivers expect)
function zip_dos_time(int $t): array
{
    $t = max($t, 315532800);
    [$y, $mo, $d, $h, $mi, $s] = array_map('intval', explode(' ', date('Y n j G i s', $t)));
    if ($y < 1980) return [0, 33];
    if ($y > 2107) $y = 2107;
    return [($h << 11) | ($mi << 5) | intdiv($s, 2), (($y - 1980) << 9) | ($mo << 5) | $d];
}

// The MS-DOS date and time of a unix time as one number (date << 16 | time). A collection keeps it with each of
// its files, so every sender of the archive (PHP, tools/pack_server.py) writes the same bytes whatever the
// time zone it runs in.
function zip_dos(int $t): int
{
    [$time, $date] = zip_dos_time($t);
    return ($date << 16) | $time;
}

// the [time, date] of an entry: its kept 'dos', else from its 'mtime'
function zip_entry_dos(array $e): array
{
    return isset($e['dos']) ? [$e['dos'] & 0xFFFF, $e['dos'] >> 16] : zip_dos_time($e['mtime']);
}

// A small archive in memory: [[name in the archive, data, unix time]]; each entry deflated when that makes it
// smaller. The names are UTF-8 (flag 11).
function zip_build(array $entries): string
{
    $out = $central = '';
    foreach ($entries as [$name, $data, $time]) {
        $crc = crc32($data);
        $packed = gzdeflate($data, 6);
        $method = 8;
        if ($packed === false || strlen($packed) >= strlen($data)) {
            $packed = $data;
            $method = 0;
        }
        [$dt, $dd] = zip_dos_time((int) $time);
        $fields = pack('vvvvvVVVv', 20, 0x0800, $method, $dt, $dd, $crc, strlen($packed), strlen($data), strlen($name));
        $central .= "PK\x01\x02" . pack('v', 20) . $fields . pack('vvvvVV', 0, 0, 0, 0, 0, strlen($out)) . $name;
        $out .= "PK\x03\x04" . $fields . pack('v', 0) . $name . $packed;
        if (strlen($out) > ZIP_MAP_MAX) throw new LengthException('archive too large');
    }
    $n = count($entries);
    return $out . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($central), strlen($out), 0);
}

// The local header of a stored entry ['name', 'size', 'mtime', 'crc'] (and its kept 'dos').
function zip_local_header(array $e): string
{
    [$dt, $dd] = zip_entry_dos($e);
    return "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0x0800, 0, $dt, $dd, $e['crc'], $e['size'], $e['size'], strlen($e['name']), 0) . $e['name'];
}

// The layout of a stored archive of $entries (each ['name', 'file', 'size', 'mtime', 'crc'], and 'dos' when it
// is kept, or 'data' in place of 'file' for an entry made on the spot; tools/pack_server.py build_layout() lays
// out the same bytes): every entry gets
// its 'offset'; the central directory and the end records come back as one string. ['entries', 'tail', 'size'].
// ($wide, $many: the limits of the 32-bit fields and of the number of entries; a test lowers them)
function zip_stored_layout(array $entries, int $wide = 0xFFFFFFFF, int $many = 0xFFFF): array
{
    $offset = 0;
    $central = '';
    foreach ($entries as $i => $e) {
        $entries[$i]['offset'] = $offset;
        [$dt, $dd] = zip_entry_dos($e);
        $big = $offset >= $wide;
        // beyond 4 GiB the offset of the local header lives in the ZIP64 extra field (0x0001)
        $extra = $big ? pack('vvP', 0x0001, 8, $offset) : '';
        $central .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', $big ? 45 : 20, $big ? 45 : 20, 0x0800, 0, $dt, $dd, $e['crc'], $e['size'], $e['size'],
            strlen($e['name']), strlen($extra), 0, 0, 0, 0, $big ? 0xFFFFFFFF : $offset) . $e['name'] . $extra;
        $offset += 30 + strlen($e['name']) + $e['size'];
    }
    $count = count($entries);
    $size = strlen($central);
    $tail = $central;
    if ($count >= $many || $offset >= $wide || $size >= $wide) {
        // the ZIP64 end of the central directory and its locator
        $tail .= "PK\x06\x06" . pack('PvvVVPPPP', 44, 45, 45, 0, 0, $count, $count, $size, $offset)
            . "PK\x06\x07" . pack('VPV', 0, $offset + $size, 1);
    }
    $tail .= "PK\x05\x06" . pack('vvvvVVv', 0, 0, $count >= $many ? 0xFFFF : $count, $count >= $many ? 0xFFFF : $count,
        $size >= $wide ? 0xFFFFFFFF : $size, $offset >= $wide ? 0xFFFFFFFF : $offset, 0);
    return ['entries'=>$entries, 'tail'=>$tail, 'size'=>$offset + strlen($tail)];
}

// The answer to a download of an archive (pages/allmaps.php, pages/lists.php) up to its data: the session closed,
// the buffers emptied, the headers of a ZIP of $size with $etag, the byte range $part (download_range) as 206 or the
// whole file, and Content-Length. $disposition: the Content-Disposition, with the file name each page chooses.
function zip_download_headers(string $disposition, string $etag, int $size, array $part): void
{
    session_write_close();
    while (ob_get_level()) ob_end_clean();
    @set_time_limit(0);
    header('Content-Type: application/zip');
    header('Content-Disposition: ' . $disposition);
    header('Accept-Ranges: bytes');
    header('ETag: ' . $etag);
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    // nginx passes it on as it comes (no copy of gigabytes on its disk), and a slot lasts as long as the transfer
    header('X-Accel-Buffering: no');
    if ($part[0] > 0 || $part[1] < $size - 1) {
        http_response_code(206);
        header('Content-Range: bytes ' . $part[0] . '-' . $part[1] . '/' . $size);
    }
    header('Content-Length: ' . ($part[1] - $part[0] + 1));
}

// Sends the bytes $first..$last of a stored archive laid out by zip_stored_layout(), for at most $seconds (the
// time limit of PHP does not count the waiting for the network); a client that takes less than $minRate bytes a
// second over a minute is let go. $sent: the bytes sent, also when it stops. 'ok', 'changed' when a file changed
// since the layout (the download breaks off: its CRC would not match), 'stopped' when the time ran out, the
// client left or read too slowly.
function zip_stored_send(array $layout, int $first, int $last, int $seconds, int $minRate = 0, int &$sent = 0): string
{
    $sent = 0;
    $until = time() + $seconds;
    $mark = [time(), 0];
    $going = static function () use ($until, $minRate, &$mark, &$sent): bool {
        $now = time();
        if (connection_aborted() || $now >= $until) return false;
        if ($minRate > 0 && $now - $mark[0] >= 60) {
            if ($sent - $mark[1] < $minRate * ($now - $mark[0])) return false;
            $mark = [$now, $sent];
        }
        return true;
    };
    $entries = $layout['entries'];
    // the first entry that reaches $first (the offsets grow)
    $lo = 0;
    $hi = count($entries) - 1;
    while ($lo < $hi) {
        $mid = intdiv($lo + $hi + 1, 2);
        if ($entries[$mid]['offset'] <= $first) $lo = $mid;
        else $hi = $mid - 1;
    }
    $piece = static function (string $bytes, int $at) use ($first, $last, &$sent): void {
        $end = $at + strlen($bytes) - 1;
        if ($end < $first || $at > $last) return;
        $out = substr($bytes, max(0, $first - $at), min($end, $last) - max($first, $at) + 1);
        echo $out;
        $sent += strlen($out);
    };
    for ($i = $entries ? $lo : 0, $n = count($entries); $i < $n; $i++) {
        $e = $entries[$i];
        if ($e['offset'] > $last) return 'ok';
        if (!$going()) return 'stopped';
        $header = zip_local_header($e);
        $piece($header, $e['offset']);
        $at = $e['offset'] + strlen($header);
        $end = $at + $e['size'] - 1;
        if ($e['size'] === 0 || $end < $first || $at > $last) continue;
        // 7.5.0: an entry made on the spot (the missing-assets.txt of a list of maps) carries its bytes; an entry
        // with a file is always read from it, so a file changed since the layout still breaks the download off
        if (!isset($e['file']) && isset($e['data'])) {
            $piece((string) $e['data'], $at);
            continue;
        }
        // 7.7.0 (audit WWW-04): a file is read only from its own folder, as when the archive was laid out
        if (!zip_file_inside((string) $e['file'])) return 'changed';
        $f = @fopen($e['file'], 'rb');
        $st = $f ? fstat($f) : false;
        if (!$f || !$st || (int) $st['size'] !== $e['size'] || (int) $st['mtime'] !== $e['mtime']) {
            if ($f) fclose($f);
            return 'changed';
        }
        try {
            $from = max($first, $at) - $at;
            $left = min($end, $last) - max($first, $at) + 1;
            if ($from > 0 && fseek($f, $from) !== 0) return 'changed';
            while ($left > 0) {
                if (!$going()) return 'stopped';
                $chunk = fread($f, min(262144, $left));
                if ($chunk === false || $chunk === '') return 'changed';
                echo $chunk;
                flush();
                $sent += strlen($chunk);
                $left -= strlen($chunk);
            }
        } finally {
            fclose($f);
        }
    }
    $tailAt = $layout['size'] - strlen($layout['tail']);
    $piece($layout['tail'], $tailAt);
    flush();
    return 'ok';
}

// 7.7.0 (audit WWW-04): a file of a collection is a file of its own folder: a link that leads out of the folder (to a
// file anywhere the web server may read) is none, as asset_find refuses it for a single file
function zip_file_inside(string $file): bool
{
    $real = realpath($file);
    $dir = realpath(dirname($file));
    return $real !== false && $dir !== false && dirname($real) === $dir;
}

// ---------------- the CRC-32 of the files of a collection ----------------

// the kept CRC-32 of the files of $sid's archives of a kind (lib/allmaps.php): [path => [crc, size, mtime]]
function zip_crc_cache(int $sid, string $kind = 'allmaps'): array
{
    $out = [];
    $file = site_state_path($kind . '-crc-' . $sid . '.tsv');
    $h = @fopen($file, 'rb');
    if (!$h) return $out;
    while (($line = fgets($h)) !== false) {
        $parts = explode("\t", rtrim($line, "\r\n"), 4);
        if (count($parts) === 4 && ctype_xdigit($parts[0])) $out[$parts[3]] = [(int) hexdec($parts[0]), (int) $parts[1], (int) $parts[2]];
    }
    fclose($h);
    return $out;
}

// 7.5.0: the CRC-32 of a file the kept list of its collection does not have, kept in APCu by its path, size and
// time (as file_sha256): a list asked for again reads no file twice
function file_crc32(string $path, int $size, int $mtime): ?int
{
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    $key = 'zitrostats.crc.' . md5($path) . '.' . $size . '.' . $mtime;
    if ($apcu) {
        $hit = apcu_fetch($key);
        if (is_int($hit)) return $hit;
    }
    $crc = @hash_file('crc32b', $path);
    if ($crc === false) return null;
    $value = (int) hexdec($crc);
    if ($apcu) apcu_store($key, $value, 86400);
    return $value;
}

function zip_crc_save(int $sid, array $cache, string $kind = 'allmaps'): void
{
    $lines = '';
    foreach ($cache as $path => [$crc, $size, $mtime]) {
        if (strpbrk((string) $path, "\t\r\n") !== false) continue;
        $lines .= sprintf('%08x', $crc) . "\t" . $size . "\t" . $mtime . "\t" . $path . "\n";
    }
    write_site_file($kind . '-crc-' . $sid . '.tsv', $lines);
}
