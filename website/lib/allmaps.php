<?php
// The tab "Map archive" (p=allmaps; the comments call it "All maps"): every map file in the maps/ folders of a server (config.php 'server_asset_dirs', else
// 'asset_dirs'), searchable, by kind, sorted, with its picture (lib/thumb.php). Off until an admin turns it
// on for a server (admin: Settings) or config.php does ('all_maps' => true for every server, or a list of
// ServerIDs); the admin also says who sees it and how many maps a page shows.
declare(strict_types=1);

const ALLMAPS_PER_PAGE = [24, 48, 96];
const ALLMAPS_WHO = ['all', 'members', 'admins'];
const ALLMAPS_SORTS = ['az', 'za', 'random', 'new', 'old', 'big', 'small', 'area', 'areaup', 'polys', 'polysup', 'rated', 'votes'];
// the orders by a map's measures (tools/thumbs.php reads them with the pictures) and by its rating
const ALLMAPS_MEASURE_SORTS = ['area', 'areaup', 'polys', 'polysup'];
const ALLMAPS_RATING_SORTS = ['rated', 'votes'];
// the list of the files is read again after this many seconds, or at once when a maps folder changes (only a file
// replaced under its own name shows its old size and date that long)
const ALLMAPS_INDEX_TTL = 21600;
// the width of the pictures of the cards (tools/thumbs.php draws them ahead of the visitors)
const ALLMAPS_THUMB = 160;
// a kind of maps (the prefix of their names: ctf_, inf_ ...) needs this many maps for its own entry of the filter
const ALLMAPS_KIND_MIN = 20;
// the archives of the whole collection (lib/zipstream.php): the map files, or the maps with every texture and
// scenery of the same folders; how many download at once and how many a day (0: no daily limit)
const ALLMAPS_PACKS = ['off', 'maps', 'full', 'both'];
const ALLMAPS_PACK_FOLDERS = ['textures' => 'texture', 'textures/edges' => 'edge', 'scenery-gfx' => 'scenery'];
const ALLMAPS_PACK_IMAGES = ['png', 'bmp', 'jpg', 'jpeg', 'gif', 'tga'];
// one request of the archive sends for at most this long; the download goes on with a range
const ALLMAPS_PACK_SECONDS = 10800;
// a client that takes less than this many bytes a second (over a minute) is let go: its slot is free again
const ALLMAPS_PACK_MIN_RATE = 32768;
// the format of the lists of the archives: [name, file, size, mtime, crc, MS-DOS time] (tools/pack_server.py)
const ALLMAPS_PACK_FORMAT = 2;

function allmaps_settings(): array
{
    static $memo = null;
    if ($memo !== null) return $memo;
    $default = cfg('all_maps', false);
    $servers = [];
    foreach (array_keys(registered_servers()) as $sid) {
        $servers[(int) $sid] = $default === true || (is_array($default) && in_array((int) $sid, array_map('intval', $default), true));
    }
    $saved = read_json_file(site_state_path('allmaps.json'), [], 8);
    foreach ((array) ($saved['servers'] ?? []) as $sid => $on) {
        if (isset($servers[(int) $sid])) $servers[(int) $sid] = $on === true;
    }
    $who = in_array($saved['who'] ?? null, ALLMAPS_WHO, true) ? $saved['who'] : 'all';
    $per = in_array($saved['per_page'] ?? null, ALLMAPS_PER_PAGE, true) ? $saved['per_page'] : 48;
    // downloads of one map (with its textures and sceneries) and of the whole collection
    // (off until the admin turns them on: they cost the line and the disk of the server)
    $downloads = is_bool($saved['downloads'] ?? null) ? $saved['downloads'] : false;
    $pack = in_array($saved['pack'] ?? null, ALLMAPS_PACKS, true) ? $saved['pack'] : 'off';
    $parallel = is_int($saved['pack_parallel'] ?? null) ? max(1, min(4, $saved['pack_parallel'])) : 1;
    $daily = is_int($saved['pack_daily'] ?? null) ? max(0, min(1000, $saved['pack_daily'])) : 20;
    return $memo = ['servers' => $servers, 'who' => $who, 'per_page' => $per, 'downloads' => $downloads, 'pack' => $pack,
        'pack_parallel' => $parallel, 'pack_daily' => $daily];
}

// $on: the ServerIDs that show the tab; $more: downloads (bool), pack (ALLMAPS_PACKS), pack_parallel, pack_daily
function allmaps_save(array $on, string $who, int $per, array $more = []): void
{
    if (!in_array($who, ALLMAPS_WHO, true) || !in_array($per, ALLMAPS_PER_PAGE, true)) {
        throw new InvalidArgumentException(t('adm_bad_action'));
    }
    $now = allmaps_settings();
    $pack = $more['pack'] ?? $now['pack'];
    $parallel = (int) ($more['pack_parallel'] ?? $now['pack_parallel']);
    $daily = (int) ($more['pack_daily'] ?? $now['pack_daily']);
    if (!in_array($pack, ALLMAPS_PACKS, true) || $parallel < 1 || $parallel > 4 || $daily < 0 || $daily > 1000) {
        throw new InvalidArgumentException(t('adm_bad_action'));
    }
    $servers = [];
    foreach (array_keys(registered_servers()) as $sid) $servers[(int) $sid] = in_array((int) $sid, $on, true);
    write_site_file('allmaps.json', json_encode(['servers' => $servers, 'who' => $who, 'per_page' => $per,
        'downloads' => (bool) ($more['downloads'] ?? $now['downloads']), 'pack' => $pack, 'pack_parallel' => $parallel, 'pack_daily' => $daily],
        JSON_THROW_ON_ERROR));
}

// a visitor of the tab may download single maps of $sid
function allmaps_downloads_allowed(int $sid): bool
{
    return allmaps_settings()['downloads'] && allmaps_visible($sid);
}

// the archives of the whole collection the admin offers: ['maps'], ['full'], both or none
function allmaps_pack_variants(): array
{
    return match (allmaps_settings()['pack']) {
        'maps' => ['maps'], 'full' => ['full'], 'both' => ['maps', 'full'], default => [],
    };
}

function allmaps_zip_link(int $sid, string $name, bool $short = false): string
{
    return map_zip_html(url(['s' => $sid, 'p' => 'allmaps', 'download' => 'map', 'map' => $name]), $name, $short);
}

// One map as a ZIP with its texture and sceneries: the same button in the rotation's list and in "All maps"
// ($short: "ZIP") and on the map's page or its preview, whichever of the two serves the file
function map_zip_html(string $href, string $map, bool $short): string
{
    $label = t('allmaps_zip');
    return '<a class="btn small zip-btn" rel="nofollow" href="' . h($href) . '" title="' . h(t('allmaps_zip_help')) . '"'
        . ($short ? ' aria-label="' . h($label . ': ' . $map) . '"' : '') . '>' . site_icon('download') . ' ' . h($short ? 'ZIP' : $label) . '</a>';
}

// the tab is on for $sid and this visitor may see it
function allmaps_visible(int $sid): bool
{
    $settings = allmaps_settings();
    if (empty($settings['servers'][$sid])) return false;
    try {
        return match ($settings['who']) {
            'admins' => is_admin(),
            'members' => is_admin() || player_rating_identity() !== null,
            default => true,
        };
    } catch (Throwable $e) {
        // a page of an error (the database is down) still draws its menu
        return false;
    }
}

// the maps/ folders of $sid (the first that has a map wins, as asset_find() takes it)
function allmaps_dirs(int $sid): array
{
    $dirs = [];
    foreach (asset_dirs('pms', $sid) as $root) {
        if (is_dir($root . '/maps')) $dirs[] = $root . '/maps';
    }
    return $dirs;
}

// The map files of $sid: names (without .pms, in natural order, letter case aside), sizes, times, and the
// kinds with their counts. Kept in APCu (else in data_dir) for ALLMAPS_INDEX_TTL; read again at once when a
// maps folder changes (a map added, removed or renamed changes the folder's time).
function allmaps_index(int $sid): array
{
    $dirs = allmaps_dirs($sid);
    $empty = ['names' => [], 'sizes' => [], 'times' => [], 'kinds' => []];
    if (!$dirs) return $empty;
    $sig = hash('sha256', serialize(array_map(static fn(string $d): array => [$d, (int) @filemtime($d)], $dirs)));
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    $key = 'zitrostats.allmaps.' . hash('sha256', ZS_ROOT . '|' . $sid);
    $file = 'allmaps-index-' . $sid . '.json';
    $hit = $apcu ? apcu_fetch($key) : read_json_file(site_state_path($file), [], 4);
    if (is_array($hit) && ($hit['sig'] ?? '') === $sig && time() - (int) ($hit['built'] ?? 0) < ALLMAPS_INDEX_TTL
        && is_array($hit['names'] ?? null)) {
        return $hit;
    }
    $index = allmaps_build($dirs) + ['sig' => $sig, 'built' => time()];
    if ($apcu) {
        apcu_store($key, $index, ALLMAPS_INDEX_TTL);
    } else {
        try {
            write_site_file($file, json_encode($index, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {
            error_log('ZitroStats website: all maps: ' . $e->getMessage());
        }
    }
    return $index;
}

function allmaps_build(array $dirs): array
{
    $seen = $names = $sizes = $times = [];
    foreach ($dirs as $dir) {
        foreach ((array) @scandir($dir) as $f) {
            $f = (string) $f;
            if (strlen($f) < 5 || strcasecmp(substr($f, -4), '.pms') !== 0) continue;
            $lower = strtolower($f);
            if (isset($seen[$lower]) || !asset_name_ok($f) || !mb_check_encoding($f, 'UTF-8')) continue;
            $st = @stat($dir . '/' . $f);
            if ($st === false || ($st['mode'] & 0170000) !== 0100000) continue;
            $seen[$lower] = true;
            $names[] = substr($f, 0, -4);
            $sizes[] = (int) $st['size'];
            $times[] = (int) $st['mtime'];
        }
    }
    $order = $names;
    natcasesort($order);
    $index = ['names' => [], 'sizes' => [], 'times' => [], 'kinds' => []];
    foreach (array_keys($order) as $i) {
        $index['names'][] = $names[$i];
        $index['sizes'][] = $sizes[$i];
        $index['times'][] = $times[$i];
        $kind = allmaps_kind($names[$i]);
        $index['kinds'][$kind] = ($index['kinds'][$kind] ?? 0) + 1;
    }
    arsort($index['kinds']);
    return $index;
}

// the kind of a map by the prefix of its name (ctf_, inf_, htf_ ...); '' without one
function allmaps_kind(string $name): string
{
    return preg_match('/^([A-Za-z0-9]{1,8})_./', $name, $m) ? strtolower($m[1]) : '';
}

// the kinds of the filter: [kind => count] of the kinds with ALLMAPS_KIND_MIN maps or more ('' = no prefix)
function allmaps_kinds(array $index): array
{
    $out = [];
    foreach ($index['kinds'] as $kind => $count) {
        if ($count >= ALLMAPS_KIND_MIN || (string) $kind === '') $out[(string) $kind] = $count;
    }
    return array_slice($out, 0, 40, true);
}

// The positions in $index of the maps that match: every word of $q in the name, the kind ('' any, '-' no
// prefix), in the rotation or not ($rotation: [lower-case name => true], null without one), with a profile
// of statistics or not ($profiles: [lower-case name => name]); sorted by $sort. The orders by measures and
// ratings take their values from $keys ([position => number]): a map without one comes last, by its name.
function allmaps_find(array $index, string $q, string $kind, ?array $rotation, string $rot, ?array $profiles, string $rec, string $sort,
    array $keys = [], int $draw = 0): array
{
    $words = preg_split('/\s+/u', mb_strtolower(trim($q)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out = [];
    foreach ($index['names'] as $i => $name) {
        foreach ($words as $w) {
            if (mb_stripos($name, $w) === false) continue 2;
        }
        if ($kind !== '' && allmaps_kind($name) !== ($kind === '-' ? '' : $kind)) continue;
        if (($rot !== '' && $rotation !== null) || ($rec !== '' && $profiles !== null)) {
            $lower = mb_strtolower($name);
            if ($rot !== '' && $rotation !== null && isset($rotation[$lower]) !== ($rot === 'in')) continue;
            if ($rec !== '' && $profiles !== null && isset($profiles[$lower]) !== ($rec === 'yes')) continue;
        }
        $out[] = $i;
    }
    if ($sort === 'za') return array_reverse($out);
    if ($sort === 'random') return draw_order($out, $draw, static fn(int $i): string => (string) $index['names'][$i]);
    if (in_array($sort, ALLMAPS_MEASURE_SORTS, true) || in_array($sort, ALLMAPS_RATING_SORTS, true)) {
        $known = $unknown = [];
        foreach ($out as $i) {
            if (isset($keys[$i])) $known[] = $i;
            else $unknown[] = $i;
        }
        $values = array_map(static fn(int $i): float => (float) $keys[$i], $known);
        array_multisort($values, in_array($sort, ['areaup', 'polysup'], true) ? SORT_ASC : SORT_DESC, SORT_NUMERIC, $known, SORT_ASC, SORT_NUMERIC);
        return array_merge($known, $unknown);
    }
    if (in_array($sort, ['new', 'old', 'big', 'small'], true)) {
        $column = in_array($sort, ['new', 'old'], true) ? $index['times'] : $index['sizes'];
        $keys = [];
        foreach ($out as $i) $keys[] = $column[$i];
        // equal times or sizes keep the order of the names
        array_multisort($keys, in_array($sort, ['new', 'big'], true) ? SORT_DESC : SORT_ASC, SORT_NUMERIC, $out, SORT_ASC, SORT_NUMERIC);
    }
    return $out;
}

// the measures of the map files for the orders of the tab. tools/thumbs.php reads every file once (and
// again when it changes) and keeps [lower-case name => [size, time, width, height, polygons]] in data_dir;
// polygons -1: a file it could not read.
function allmaps_facts_file(int $sid): string
{
    return 'allmaps-facts-' . $sid . '.json';
}

function allmaps_facts_read(int $sid): array
{
    $data = read_json_file(site_state_path(allmaps_facts_file($sid)), [], 6);
    return ($data['v'] ?? 0) === 1 && is_array($data['maps'] ?? null) ? $data['maps'] : [];
}

function allmaps_facts_write(int $sid, array $maps): void
{
    write_site_file(allmaps_facts_file($sid), json_encode(['v' => 1, 'maps' => $maps], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

// The measures of the maps of $index: [position => [width, height, polygons]] of the files read as they are now
// (the same size and time), else the rotation's own measures of its maps of the same size; a map not read yet
// has none.
function allmaps_measures(int $sid, array $index): array
{
    $facts = allmaps_facts_read($sid);
    $rotation = [];
    foreach (rotation_catalog($sid)['rows'] ?? [] as $row) {
        if (isset($row['name'], $row['width'], $row['height'], $row['polygons'])) $rotation[mb_strtolower((string) $row['name'])] = $row;
    }
    $out = [];
    foreach ($index['names'] as $i => $name) {
        $lower = mb_strtolower($name);
        $f = $facts[$lower] ?? null;
        if (is_array($f) && count($f) === 5 && (int) $f[0] === (int) $index['sizes'][$i] && (int) $f[1] === (int) $index['times'][$i]) {
            if ((int) $f[4] >= 0) $out[$i] = [(int) $f[2], (int) $f[3], (int) $f[4]];
        } elseif (isset($rotation[$lower]) && (int) ($rotation[$lower]['bytes'] ?? -1) === (int) $index['sizes'][$i]) {
            $out[$i] = [(int) $rotation[$lower]['width'], (int) $rotation[$lower]['height'], (int) $rotation[$lower]['polygons']];
        }
    }
    return $out;
}

// The values of the orders by rating: [position => number]. 'rated': the mean pulled toward the mean of all the
// maps by two votes (a map of one vote of 10 is not first before one of fifty of 9), the number of votes after it;
// 'votes': the number of votes, the mean after it.
function allmaps_rating_keys(int $sid, array $index, string $sort): array
{
    if (!has_table('zs_web_ratings')) return [];
    $sums = [];
    $all = $votes = 0;
    foreach (rows(map_rating_totals_sql([$sid])) as $r) {
        $n = (int) $r['vote_count'];
        if ($n <= 0) continue;
        $sums[(string) $r['rating_target']] = [(int) $r['score_sum'], $n];
        $all += (int) $r['score_sum'];
        $votes += $n;
    }
    if (!$votes) return [];
    $mean = $all / $votes;
    $out = [];
    foreach ($index['names'] as $i => $name) {
        $v = $sums[mb_strtolower($name, 'UTF-8')] ?? null;
        if ($v === null) continue;
        [$sum, $n] = $v;
        $out[$i] = $sort === 'votes' ? $n + ($sum / $n) / 100 : ($sum + 2 * $mean) / ($n + 2) + $n / 1e7;
    }
    return $out;
}

// the maps of $sid with a profile of statistics: [lower-case name => name as the statistics have it]
function allmaps_profiles(int $sid): array
{
    $out = [];
    foreach (['zs_maps' => 'name', 'zs_climb_maps' => 'map_name'] as $table => $column) {
        if (!has_table($table)) continue;
        foreach (rows("SELECT DISTINCT $column AS name FROM $table WHERE server_id=?", [$sid]) as $r) {
            $out[mb_strtolower((string) $r['name'])] = (string) $r['name'];
        }
    }
    return $out;
}

// the maps of the rotation of $sid: [lower-case name => true], null without a rotation
function allmaps_rotation(int $sid): ?array
{
    $catalog = rotation_catalog($sid);
    if (!$catalog) return null;
    $out = [];
    foreach ($catalog['rows'] ?? [] as $row) $out[mb_strtolower((string) $row['name'])] = true;
    return $out;
}

// the address of the picture of a map of the index ('' when drawing it failed today): its key comes from the
// size and the time of the index, no file is looked at
function allmaps_thumb_url(int $sid, string $name, int $size, int $mtime): string
{
    $key = thumb_key($name . '.pms', $size, $mtime, thumb_scope($sid));
    if (thumb_failed($name, ['', $key])) return '';
    return url(['s' => $sid, 'p' => 'api', 'f' => 'thumb', 'map' => $name, 'w' => ALLMAPS_THUMB, 'v' => $key]);
}

// how many maps of the index of server $sid have their card picture already: [drawn, all]
function allmaps_thumb_progress(array $index, ?int $sid = null): array
{
    $dir = thumb_dir();
    if ($dir === '') return [0, count($index['names'])];
    $have = array_flip(array_map('strval', (array) @scandir($dir)));
    $done = 0;
    $scope = thumb_scope($sid);
    foreach ($index['names'] as $i => $name) {
        $base = thumb_base($name) . '-' . thumb_key($name . '.pms', $index['sizes'][$i], $index['times'][$i], $scope) . '-' . ALLMAPS_THUMB;
        if (isset($have[$base . '.webp']) || isset($have[$base . '.png'])) ++$done;
    }
    return [$done, count($index['names'])];
}

// Sends one map with its textures and sceneries as a ZIP built in memory: $files [name in the ZIP => file], the map's own
// first; what is $missing, or cannot be read, is named in missing-assets.txt.
function map_zip_send(int $sid, string $name, array $files, array $missing): void
{
    // a map too big for one ZIP is refused by the sizes in its folders, before it takes a download
    if (array_sum(array_map(static fn(string $f): int => (int) @filesize($f), $files)) > ZIP_MAP_MAX) {
        page_error(413, t('allmaps_zip_big'));
        return;
    }
    // the files are read only for a download that got its slot (HEAD: the headers, without the length)
    $head = $_SERVER['REQUEST_METHOD'] === 'HEAD';
    $zip = '';
    if (!$head) {
        if (!($slot = rotation_download_slot($sid))) return;
        $entries = [];
        $total = 0;
        foreach ($files as $zipName => $path) {
            $data = @file_get_contents($path);
            if ($data === false) {
                if (!$entries) {
                    page_error(404, t('not_found'));
                    return;
                }
                $missing[] = $zipName;
                continue;
            }
            $total += strlen($data);
            if ($total > ZIP_MAP_MAX) {
                page_error(413, t('allmaps_zip_big'));
                return;
            }
            $entries[] = [$zipName, $data, (int) @filemtime($path)];
        }
        unset($data);
        if ($missing) $entries[] = ['missing-assets.txt', implode("\r\n", $missing) . "\r\n", $entries[0][2]];
        try {
            $zip = zip_build($entries);
        } catch (LengthException $e) {
            page_error(413, t('allmaps_zip_big'));
            return;
        }
        unset($entries);
    }
    session_write_close();
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/zip');
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name . '.zip'));
    if (!$head) header('Content-Length: ' . strlen($zip));
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    if (!$head) echo $zip;
}

// ---------------- the archives of a server's map files ----------------

// An archive is laid out ahead and then sent from the files themselves (lib/zipstream.php). Each kind of archives of a
// server ('allmaps': the ones of this tab, 'rotation': lib/rotation.php) keeps in data_dir its state (<kind>-pack-<sid>.json),
// the list of each archive (<kind>-pack-<sid>-<variant>.json: a row is [name, file, size, mtime, crc, MS-DOS time], and
// [name, null, ..., text] for a text made on the spot) and the checksums of its files; tools/pack_server.py reads the first two.

// The state of the archives of $kind: ['sig', 'status' (ready, building), 'built', 'done', 'total', 'variants' =>
// [variant => ['files', 'bytes', 'etag']]]; 'fresh': they are ready and were made for $sig
function pack_state(string $kind, int $sid, string $sig): array
{
    $state = read_json_file(site_state_path($kind . '-pack-' . $sid . '.json'), [], 8);
    $state['fresh'] = ($state['sig'] ?? '') === $sig && ($state['status'] ?? '') === 'ready' && (int) ($state['format'] ?? 0) === ALLMAPS_PACK_FORMAT;
    return $state;
}

// The layout of one archive for its download (lib/zipstream.php), with its 'etag'; null while $state is not fresh.
function pack_layout(string $kind, int $sid, string $variant, array $state): ?array
{
    if (!$state['fresh'] || !isset($state['variants'][$variant])) return null;
    $list = read_json_file(site_state_path($kind . '-pack-' . $sid . '-' . $variant . '.json'), [], 4);
    if (($list['etag'] ?? '') !== $state['variants'][$variant]['etag'] || !is_array($list['files'] ?? null)) return null;
    $entries = [];
    foreach ($list['files'] as $f) {
        if (!is_array($f) || count($f) < 6) return null;
        [$name, $file, $size, $mtime, $crc, $dos] = $f;
        $entries[] = ['name' => (string) $name, 'size' => (int) $size, 'mtime' => (int) $mtime, 'crc' => (int) $crc, 'dos' => (int) $dos]
            + ($file === null ? ['data' => (string) ($f[6] ?? '')] : ['file' => (string) $file]);
    }
    return zip_stored_layout($entries) + ['etag' => (string) $list['etag']];
}

// Reads the files whose CRC-32 is not known yet (at most $seconds; null: no limit), then writes the lists of the archives
// of $kind. $wanted says, with the lock held, what they are made for and of: [sig, [variant => files]], a file ['name' (in
// the archive), 'file' or 'data', 'size', 'mtime'], a variant 'full' holding the files of the others; null: nothing to do.
// True when they are ready. One builder at a time ($say: a line of progress for the command line).
function pack_build(string $kind, int $sid, callable $wanted, ?int $seconds = null, ?callable $say = null): bool
{
    $lock = @fopen(site_state_path($kind . '-pack-' . $sid . '.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock) fclose($lock);
        return false;
    }
    try {
        $until = $seconds === null ? PHP_INT_MAX : time() + $seconds;
        $made = $wanted();
        if ($made === null) return false;
        [$sig, $files] = $made;
        $base = array_filter($files['full'] ?? ($files ? reset($files) : []), static fn(array $f): bool => isset($f['file']));
        $cache = zip_crc_cache($sid, $kind);
        // the maps of the rotation are maps of the collection too
        if ($kind !== 'allmaps') $cache += zip_crc_cache($sid);
        $todo = [];
        $total = 0;
        foreach ($base as $f) {
            $c = $cache[$f['file']] ?? null;
            if ($c !== null && $c[1] === $f['size'] && $c[2] === $f['mtime']) continue;
            $todo[] = $f;
            $total += $f['size'];
        }
        $state = ['sig' => $sig, 'format' => ALLMAPS_PACK_FORMAT, 'status' => 'building', 'built' => 0, 'done' => 0, 'total' => $total, 'variants' => []];
        $write = static function (array $state) use ($kind, $sid): void {
            write_site_file($kind . '-pack-' . $sid . '.json', json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        };
        $saved = time();
        $skipped = [];
        if ($todo) $write($state);
        if ($say && $todo) $say(sprintf('server %d: %d files (%s) to read for the archives', $sid, count($todo), allmaps_size_text($total)));
        foreach ($todo as $f) {
            if (time() >= $until) {
                zip_crc_save($sid, $cache, $kind);
                $write($state);
                return false;
            }
            // the CRC-32 of the whole file: one that cannot be opened, or reads short while it did not change, is
            // left out (the error log names it); one that changed while it was read waits for the next run
            $h = @fopen($f['file'], 'rb');
            $ctx = hash_init('crc32b');
            $read = $h ? (int) @hash_update_stream($ctx, $h) : -1;
            if ($h) fclose($h);
            clearstatcache(true, $f['file']);
            $st = @stat($f['file']);
            $same = $st !== false && (int) $st['size'] === $f['size'] && (int) $st['mtime'] === $f['mtime'];
            if ($read === -1 || ($same && $read !== $f['size'])) {
                $skipped[] = $f['file'];
            } elseif ($same) {
                $cache[$f['file']] = [(int) hexdec(hash_final($ctx)), $f['size'], $f['mtime']];
            }
            $state['done'] += $f['size'];
            if (time() - $saved >= 5) {
                zip_crc_save($sid, $cache, $kind);
                $write($state);
                $saved = time();
                if ($say) $say(sprintf('server %d: %d%%', $sid, (int) floor(100 * $state['done'] / max(1, $total))));
            }
        }
        if ($skipped) {
            error_log('ZitroStats website: archives of server ' . $sid . ' (' . $kind . '): ' . count($skipped) . ' unreadable files left out: '
                . implode(', ', array_slice($skipped, 0, 5)) . (count($skipped) > 5 ? ', ...' : ''));
        }
        $skip = array_flip($skipped);
        // only the files of the collection stay in the kept list
        $kept = [];
        foreach ($base as $f) {
            if (isset($cache[$f['file']])) $kept[$f['file']] = $cache[$f['file']];
        }
        zip_crc_save($sid, $kept, $kind);
        $state['variants'] = [];
        foreach ($files as $variant => $list) {
            $rows = [];
            foreach ($list as $f) {
                if (isset($f['data'])) {
                    $rows[] = [$f['name'], null, $f['size'], $f['mtime'], crc32($f['data']), zip_dos($f['mtime']), $f['data']];
                    continue;
                }
                if (isset($skip[$f['file']])) continue;
                $c = $kept[$f['file']] ?? null;
                if ($c === null || $c[1] !== $f['size'] || $c[2] !== $f['mtime']) {
                    $write(['status' => 'building'] + $state);
                    return false;
                }
                $rows[] = [$f['name'], $f['file'], $f['size'], $f['mtime'], $c[0], zip_dos($f['mtime'])];
            }
            $etag = 'pk' . substr(hash('sha256', serialize($rows)), 0, 30);
            $layout = zip_stored_layout(array_map(static fn(array $r): array => ['name' => $r[0], 'size' => $r[2], 'mtime' => $r[3],
                'crc' => $r[4], 'dos' => $r[5]], $rows));
            write_site_file($kind . '-pack-' . $sid . '-' . $variant . '.json', json_encode(['etag' => $etag, 'files' => $rows],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $state['variants'][$variant] = ['files' => count($rows), 'bytes' => $layout['size'], 'etag' => $etag];
        }
        $state['status'] = 'ready';
        $state['skipped'] = count($skipped);
        $state['built'] = time();
        $state['done'] = $state['total'];
        $write($state);
        if ($say) {
            foreach ($state['variants'] as $variant => $v) $say(sprintf('server %d: archive "%s" ready: %d files, %s', $sid, $variant, $v['files'], allmaps_size_text($v['bytes'])));
        }
        return true;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// After the page went out (only with PHP-FPM: fastcgi_finish_request) $build goes on in the background: reading every
// file of a big collection takes a while.
function pack_build_later(callable $build): void
{
    register_shutdown_function(static function () use ($build): void {
        // the visitor's session goes first: his next pages do not wait for the archives
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        @fastcgi_finish_request();
        ignore_user_abort(true);
        @set_time_limit(0);
        try {
            $build();
        } catch (Throwable $e) {
            error_log('ZitroStats website: the archives of a server: ' . $e->getMessage());
        }
    });
}

// A file of the archive changed after it was laid out (a download broke off at it): it is laid out again, its next
// download gets a new ETag.
function pack_forget(string $kind, int $sid): void
{
    @unlink(site_state_path($kind . '-pack-' . $sid . '.json'));
    error_log('ZitroStats website: a file of an archive (' . $kind . ') of server ' . $sid . ' changed during a download; the archive is prepared again');
}

// ---------------- the archives of the whole collection ----------------

// the folders the maps of $sid come from (their game folders: maps/, textures/, scenery-gfx/ beside it)
function allmaps_pack_roots(int $sid): array
{
    return array_map('dirname', allmaps_dirs($sid));
}

// The files of both archives in their order: ['maps' => [...], 'full' => [...]], each file
// ['name' (in the archive), 'file', 'size', 'mtime']. The first folder that has a name wins, as for the game.
function allmaps_pack_files(int $sid): array
{
    $seen = [];
    $maps = $extra = [];
    $list = static function (string $dir, string $folder, callable $ok) use (&$seen): array {
        $out = [];
        foreach ((array) @scandir($dir) as $f) {
            $f = (string) $f;
            if (!$ok($f) || !asset_name_ok($f) || !mb_check_encoding($f, 'UTF-8')) continue;
            $key = strtolower($folder . '/' . $f);
            if (isset($seen[$key])) continue;
            $st = @stat($dir . '/' . $f);
            if ($st === false || ($st['mode'] & 0170000) !== 0100000 || $st['size'] > ZIP_FILE_MAX) continue;
            // a link that leads out of the folder is no file of the collection
            if (!zip_file_inside($dir . '/' . $f)) continue;
            $seen[$key] = true;
            $out[$f] = ['name' => $folder . '/' . $f, 'file' => $dir . '/' . $f, 'size' => (int) $st['size'], 'mtime' => (int) $st['mtime']];
        }
        return $out;
    };
    foreach (allmaps_dirs($sid) as $dir) {
        $maps += $list($dir, 'maps', static fn(string $f): bool => strlen($f) > 4 && strcasecmp(substr($f, -4), '.pms') === 0);
    }
    $byFolder = [];
    foreach (ALLMAPS_PACK_FOLDERS as $folder => $kind) {
        $byFolder[$folder] = [];
        foreach (allmaps_pack_roots($sid) as $root) {
            $byFolder[$folder] += $list($root . '/' . $folder, $folder,
                static fn(string $f): bool => in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), ALLMAPS_PACK_IMAGES, true));
        }
    }
    $sorted = static function (array $files): array {
        uksort($files, 'strnatcasecmp');
        return array_values($files);
    };
    $maps = $sorted($maps);
    foreach ($byFolder as $folder => $files) $extra = array_merge($extra, $sorted($files));
    return ['maps' => $maps, 'full' => array_merge($maps, $extra)];
}

// what the archives depend on: the folders of the maps and of the textures and sceneries (a file added, removed
// or renamed changes its folder's time)
function allmaps_pack_sig(int $sid): string
{
    $parts = [];
    foreach (allmaps_pack_roots($sid) as $root) {
        foreach (array_merge(['maps'], array_keys(ALLMAPS_PACK_FOLDERS)) as $folder) {
            $parts[] = [$root . '/' . $folder, (int) @filemtime($root . '/' . $folder)];
        }
    }
    return hash('sha256', serialize($parts));
}

// the state of the archives of $sid (pack_state), 'fresh' while its folders are as they were and every variant is there
function allmaps_pack_state(int $sid): array
{
    $state = pack_state('allmaps', $sid, allmaps_pack_sig($sid));
    $state['fresh'] = $state['fresh'] && !array_diff(allmaps_pack_variants(), array_keys((array) ($state['variants'] ?? [])));
    return $state;
}

function allmaps_pack_layout(int $sid, string $variant): ?array
{
    return pack_layout('allmaps', $sid, $variant, allmaps_pack_state($sid));
}

function allmaps_pack_build(int $sid, ?int $seconds = null, ?callable $say = null): bool
{
    return pack_build('allmaps', $sid, static function () use ($sid): ?array {
        $wanted = allmaps_pack_variants();
        return $wanted ? [allmaps_pack_sig($sid), array_intersect_key(allmaps_pack_files($sid), array_flip($wanted))] : null;
    }, $seconds, $say);
}

// The archives of $sid get ready in the background when their folders changed, once the admin prepared them (or began
// to: $first, his button). Without PHP-FPM the admin's button or tools/thumbs.php --pack does it.
function allmaps_pack_refresh_later(int $sid, bool $first = false): void
{
    static $asked = [];
    if (isset($asked[$sid]) || !allmaps_pack_variants() || !function_exists('fastcgi_finish_request')) return;
    if (!$first && !allmaps_pack_begun($sid)) return;
    $state = allmaps_pack_state($sid);
    if ($state['fresh']) return;
    $asked[$sid] = true;
    pack_build_later(static fn() => allmaps_pack_build($sid, 1800));
}

// the archives of $sid were prepared, or their preparing began (the admin asked for them)
function allmaps_pack_begun(int $sid): bool
{
    return is_file(site_state_path('allmaps-crc-' . $sid . '.tsv')) || is_file(site_state_path('allmaps-pack-' . $sid . '.json'));
}

// The daily limit of the archives counts the data sent, in archives: a download takes the share of its archive
// it sent (a resumed one only the part it adds, many small ranges as much as one whole download). What all
// networks and this one took today on $sid: [all, this network] (the network's part lives in APCu; 0 without).
function allmaps_pack_used(int $sid): array
{
    $row = read_json_file(site_state_path('pack-transfer-' . $sid . '-count.json'), [], 8);
    $all = ($row['day'] ?? '') === gmdate('Y-m-d') ? (float) ($row['used'] ?? 0) : 0.0;
    $mine = function_exists('apcu_enabled') && apcu_enabled() ? apcu_fetch(allmaps_pack_network_key($sid)) : false;
    return [$all, is_int($mine) ? $mine / 1000000 : 0.0];
}

function allmaps_pack_network_key(int $sid): string
{
    return 'zitrostats.packshare.' . $sid . '.' . hash('sha256', ZS_ROOT . '|' . client_network()) . '.' . gmdate('Y-m-d');
}

// a download of an archive may begin: the day's limit is not used up (else an answer 429)
function allmaps_pack_budget_ok(int $sid): bool
{
    $daily = allmaps_settings()['pack_daily'];
    if ($daily <= 0) return true;
    [$all, $mine] = allmaps_pack_used($sid);
    // one network may take a quarter of the day (at least 3 archives): a crawler does not use it up for all
    if ($all < $daily && $mine < max(3, intdiv($daily, 4))) return true;
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('Retry-After: ' . (86400 - time() % 86400));
    page_error(429, rot_label('The daily download limit resets at 00:00 UTC.', 'Dzienny limit pobrań odnawia się o 00:00 UTC.'));
    return false;
}

// what a download took from the day: $sent bytes of an archive of $size bytes (when its request ends)
function allmaps_pack_charge(int $sid, int $sent, int $size): void
{
    if ($sent <= 0 || $size <= 0) return;
    $share = min(1.0, $sent / $size);
    $gate = @fopen(site_state_path('pack-transfer-' . $sid . '.lock'), 'c');
    try {
        if (!$gate || !flock($gate, LOCK_EX)) throw new RuntimeException('cannot lock the count');
        $file = 'pack-transfer-' . $sid . '-count.json';
        $day = gmdate('Y-m-d');
        $row = read_json_file(site_state_path($file), [], 8);
        $used = ($row['day'] ?? '') === $day ? (float) ($row['used'] ?? 0) : 0.0;
        write_site_file($file, json_encode(['day' => $day, 'used' => round($used + $share, 6)], JSON_THROW_ON_ERROR));
    } catch (Throwable $e) {
        error_log('ZitroStats website: the count of archive downloads: ' . $e->getMessage());
    } finally {
        if ($gate) fclose($gate);
    }
    if (function_exists('apcu_enabled') && apcu_enabled()) {
        $key = allmaps_pack_network_key($sid);
        apcu_add($key, 0, 90000);
        apcu_inc($key, (int) round($share * 1000000));
    }
}

// ---------------- the archive server (tools/pack_server.py) ----------------

// config.php 'pack_server' (e.g. 'http://127.0.0.1:8093'): the archives are sent by that server, which Apache
// reaches through the site's .htaccess (/transfer/pack, mod_proxy_http); PHP only checks the visitor and signs
// his link. '' without it: PHP sends them itself.
function allmaps_pack_server(): string
{
    $url = cfg('pack_server', '');
    return is_string($url) && preg_match('~^http://(?:127\.0\.0\.1|\[::1\]|localhost):[1-9][0-9]{1,4}$~D', $url) ? $url : '';
}

// the archive server takes connections
function allmaps_pack_server_up(): bool
{
    $p = parse_url(allmaps_pack_server());
    $h = @fsockopen((string) ($p['host'] ?? ''), (int) ($p['port'] ?? 0), $errno, $error, 1.0);
    if ($h) {
        fclose($h);
        return true;
    }
    error_log('ZitroStats website: the archive server ' . allmaps_pack_server() . ' does not answer: ' . $error);
    return false;
}

// the secret of the signed links, shared with the archive server (data_dir/pack-transfer.key, made once)
function allmaps_pack_key(): string
{
    $path = site_state_path('pack-transfer.key');
    $h = @fopen($path, 'c+');
    if (!$h || !flock($h, LOCK_EX)) throw new RuntimeException('Cannot open the key of the archive server');
    try {
        $key = trim((string) stream_get_contents($h));
        if (!preg_match('/^[0-9a-f]{64}$/D', $key)) {
            $key = bin2hex(random_bytes(32));
            ftruncate($h, 0);
            rewind($h);
            if (fwrite($h, $key) !== 64 || !fflush($h)) throw new RuntimeException('Cannot write the key of the archive server');
        }
        @chmod($path, 0600);
        return $key;
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

// the visitor's network as the archive server sees it: an IPv4 address or the /64 of an IPv6 one (as
// client_network()), in hex
function allmaps_pack_network(): string
{
    $bin = @inet_pton((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($bin === false) return '';
    if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $bin = substr($bin, 12);
    return bin2hex(strlen($bin) === 16 ? substr($bin, 0, 8) : $bin);
}

// The signed link to the archive $variant of $sid for this visitor: a day, his network, the tab's audience now
// (tools/pack_server.py checks all three; a browser resumes a broken download with the same link). The rotation is
// everybody's.
function allmaps_pack_link(int $sid, string $variant): string
{
    $expires = time() + 86400;
    $who = $variant === 'rotation' ? 'all' : allmaps_settings()['who'];
    $mac = hash_hmac('sha256', implode('|', ['pack', $sid, $variant, $who, $expires, allmaps_pack_network()]), allmaps_pack_key());
    $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
    return $base . '/transfer/pack?' . http_build_query(['s' => $sid, 'v' => $variant, 'w' => $who, 'e' => $expires, 't' => $mac]);
}

// one download of an archive of the collection: slots of its own, and one at a time from a network for as long
// as it may last (lib/rotation.php download_slot); the daily limit is allmaps_pack_budget_ok()
function allmaps_pack_slot(int $sid)
{
    return download_slot($sid, 'pack-transfer-' . $sid, allmaps_settings()['pack_parallel'], 0, 'pack-' . $sid, false, 'pack', ALLMAPS_PACK_SECONDS + 600);
}
