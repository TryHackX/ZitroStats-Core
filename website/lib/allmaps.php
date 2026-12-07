<?php
// The tab "All maps": every map file in the maps/ folders of a server (config.php 'server_asset_dirs', else
// 'asset_dirs'), searchable, by kind, sorted, with its picture (lib/thumb.php). Off until an admin turns it
// on for a server (admin: Settings) or config.php does ('all_maps' => true for every server, or a list of
// ServerIDs); the admin also says who sees it and how many maps a page shows.
declare(strict_types=1);

const ALLMAPS_PER_PAGE = [24, 48, 96];
const ALLMAPS_WHO = ['all', 'members', 'admins'];
const ALLMAPS_SORTS = ['az', 'za', 'new', 'old', 'big', 'small'];
// the list of the files is read again after this many seconds, or at once when a maps folder changes
const ALLMAPS_INDEX_TTL = 900;
// the width of the pictures of the cards (tools/thumbs.php draws them ahead of the visitors)
const ALLMAPS_THUMB = 160;
// a kind of maps (the prefix of their names: ctf_, inf_ ...) needs this many maps for its own entry of the filter
const ALLMAPS_KIND_MIN = 20;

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
    return $memo = ['servers' => $servers, 'who' => $who, 'per_page' => $per];
}

// $on: the ServerIDs that show the tab
function allmaps_save(array $on, string $who, int $per): void
{
    if (!in_array($who, ALLMAPS_WHO, true) || !in_array($per, ALLMAPS_PER_PAGE, true)) {
        throw new InvalidArgumentException(t('adm_bad_action'));
    }
    $servers = [];
    foreach (array_keys(registered_servers()) as $sid) $servers[(int) $sid] = in_array((int) $sid, $on, true);
    write_site_file('allmaps.json', json_encode(['servers' => $servers, 'who' => $who, 'per_page' => $per], JSON_THROW_ON_ERROR));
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
// of statistics or not ($profiles: [lower-case name => name]); sorted by $sort.
function allmaps_find(array $index, string $q, string $kind, ?array $rotation, string $rot, ?array $profiles, string $rec, string $sort): array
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
    if (in_array($sort, ['new', 'old', 'big', 'small'], true)) {
        $column = in_array($sort, ['new', 'old'], true) ? $index['times'] : $index['sizes'];
        $keys = [];
        foreach ($out as $i) $keys[] = $column[$i];
        // equal times or sizes keep the order of the names
        array_multisort($keys, in_array($sort, ['new', 'big'], true) ? SORT_DESC : SORT_ASC, SORT_NUMERIC, $out, SORT_ASC, SORT_NUMERIC);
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
    $key = thumb_key($name . '.pms', $size, $mtime);
    if (thumb_failed($name, ['', $key])) return '';
    return url(['s' => $sid, 'p' => 'api', 'f' => 'thumb', 'map' => $name, 'w' => ALLMAPS_THUMB, 'v' => $key]);
}

// how many maps of the index have their card picture already: [drawn, all]
function allmaps_thumb_progress(array $index): array
{
    $dir = thumb_dir();
    if ($dir === '') return [0, count($index['names'])];
    $have = array_flip(array_map('strval', (array) @scandir($dir)));
    $done = 0;
    foreach ($index['names'] as $i => $name) {
        $base = thumb_base($name) . '-' . thumb_key($name . '.pms', $index['sizes'][$i], $index['times'][$i]) . '-' . ALLMAPS_THUMB;
        if (isset($have[$base . '.webp']) || isset($have[$base . '.png'])) ++$done;
    }
    return [$done, count($index['names'])];
}
