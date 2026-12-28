<?php
// The technical details of a map file (.pms of Soldat 1.7.1, the layout of PolyMap.pas and of
// tools/map_assets.py): its header, the kinds of its polygons, its sceneries, colliders, spawn points and
// waypoints, and the files the map needs (its texture, the edges of it, its sceneries).
declare(strict_types=1);

// a map file is at most 8 MiB (tools/map_assets.py)
const PMS_MAX_BYTES = 8388608;
// the kinds of polygons (PolyMap.pas POLY_TYPE_*): the key of their name and the colour of the viewer
const PMS_POLY_TYPES = [
    0 => 'normal', 1 => 'only_bullets', 2 => 'only_players', 3 => 'no_collide', 4 => 'ice', 5 => 'deadly', 6 => 'bloody_deadly',
    7 => 'hurts', 8 => 'regenerates', 9 => 'lava', 10 => 'alpha_bullets', 11 => 'alpha_players', 12 => 'bravo_bullets',
    13 => 'bravo_players', 14 => 'charlie_bullets', 15 => 'charlie_players', 16 => 'delta_bullets', 17 => 'delta_players',
    18 => 'bouncy', 19 => 'explosive', 20 => 'hurt_flaggers', 21 => 'flagger_collides', 22 => 'non_flagger_collides',
    23 => 'flag_collides', 24 => 'background', 25 => 'background_transition',
];
// the kinds of spawn points (the team of a spawn point): the soldiers, the flags, the kits and the weapons
const PMS_SPAWN_TYPES = [
    0 => 'general', 1 => 'alpha', 2 => 'bravo', 3 => 'charlie', 4 => 'delta', 5 => 'alpha_flag', 6 => 'bravo_flag',
    7 => 'grenades', 8 => 'medkits', 9 => 'clusters', 10 => 'vest', 11 => 'flamer', 12 => 'berserker', 13 => 'predator',
    14 => 'yellow_flag', 15 => 'bow', 16 => 'stat_gun',
];
const PMS_WEATHER = [0 => 'none', 1 => 'rain', 2 => 'sandstorm', 3 => 'snow'];
const PMS_STEPS = [0 => 'hard', 1 => 'soft', 2 => 'none'];

// Every part of a map file a page shows. RuntimeException for a file that is no map.
function pms_details(string $b): array
{
    $n = strlen($b);
    if ($n < 92 || $n > PMS_MAX_BYTES) throw new RuntimeException('bad map file');
    $need = static function (int $at, int $len) use ($n): void {
        if ($at < 0 || $at + $len > $n) throw new RuntimeException('short map file');
    };
    $str = static function (int $at, int $max) use ($b, $need): string {
        $need($at, $max + 1);
        $s = substr($b, $at + 1, min(ord($b[$at]), $max));
        $z = strpos($s, "\0");
        if ($z !== false) $s = substr($s, 0, $z);
        // the names of the game are Windows-1252 (a name already in UTF-8 stays as it is)
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    };
    $i32 = static function (int $at) use ($b, $need): int {
        $need($at, 4);
        $v = unpack('V', $b, $at)[1];
        return $v > 0x7fffffff ? $v - 0x100000000 : $v;
    };
    $count = static function (int $at, int $max) use ($i32): int {
        $v = $i32($at);
        if ($v < 0 || $v > $max) throw new RuntimeException('bad count');
        return $v;
    };
    $rgb = static fn(int $at): array => [ord($b[$at + 2]), ord($b[$at + 1]), ord($b[$at])];
    $d = [
        'bytes' => $n, 'version' => $i32(0), 'name' => $str(4, 38), 'texture' => $str(43, 24),
        'bg_top' => $rgb(68), 'bg_bottom' => $rgb(72), 'jet' => $i32(76),
        'grenades' => ord($b[80]), 'medikits' => ord($b[81]), 'weather' => ord($b[82]), 'steps' => ord($b[83]),
    ];
    $p = 88;
    $polys = $count($p, 100000);
    $p += 4;
    $need($p, $polys * 121);
    $types = [];
    $x0 = $y0 = INF;
    $x1 = $y1 = -INF;
    for ($i = 0; $i < $polys; $i++, $p += 121) {
        // three vertices of 28 bytes (x, y, z, rhw, colour, u, v), three normals of 12, the kind
        $v = unpack('ga/gb/x20/gc/gd/x20/ge/gf', $b, $p);
        foreach ([[$v['a'], $v['b']], [$v['c'], $v['d']], [$v['e'], $v['f']]] as [$x, $y]) {
            if (!is_finite($x) || !is_finite($y) || abs($x) > 2000000 || abs($y) > 2000000) continue;
            $x0 = min($x0, $x);
            $x1 = max($x1, $x);
            $y0 = min($y0, $y);
            $y1 = max($y1, $y);
        }
        $t = ord($b[$p + 120]);
        $types[$t] = ($types[$t] ?? 0) + 1;
    }
    ksort($types);
    $d['polygons'] = $polys;
    $d['poly_types'] = $types;
    $d['width'] = is_finite($x0) ? (int) ceil($x1 - $x0) : 0;
    $d['height'] = is_finite($y0) ? (int) ceil($y1 - $y0) : 0;
    $d['sector_div'] = $i32($p);
    $d['sectors'] = $count($p + 4, 200);
    $p += 8;
    for ($i = 0, $e = (2 * $d['sectors'] + 1) ** 2; $i < $e; $i++) {
        $need($p, 2);
        $p += 2 + 2 * (ord($b[$p]) | (ord($b[$p + 1]) << 8));
    }
    // where the sceneries stand (44 bytes: on, style, size, place, rotation, scale, alpha, colour, layer)
    $props = $count($p, 50000);
    $p += 4;
    $need($p, $props * 44);
    $layers = [0 => 0, 1 => 0, 2 => 0];
    $uses = [];
    $active = 0;
    for ($i = 0; $i < $props; $i++, $p += 44) {
        if (ord($b[$p]) === 0) continue;
        $level = ord($b[$p + 40]);
        if ($level > 2) continue;
        ++$active;
        ++$layers[$level];
        $style = ord($b[$p + 2]) | (ord($b[$p + 3]) << 8);
        $uses[$style] = ($uses[$style] ?? 0) + 1;
    }
    $d['props'] = $props;
    $d['props_active'] = $active;
    $d['props_layers'] = $layers;
    // the pictures of the sceneries (55 bytes: the name, its date)
    $scen = $count($p, 50000);
    $p += 4;
    $need($p, $scen * 55);
    $d['sceneries'] = [];
    for ($i = 0; $i < $scen; $i++, $p += 55) {
        $d['sceneries'][] = ['name' => $str($p, 50), 'uses' => $uses[$i + 1] ?? 0];
    }
    // colliders, spawn points and the waypoints of the bots: an old map file may end before them
    $d['colliders'] = $d['waypoints'] = 0;
    $d['spawns'] = [];
    foreach (['colliders' => 16, 'spawns' => 16, 'waypoints' => 112] as $key => $size) {
        if ($p + 4 > $n) break;
        $k = $count($p, 20000);
        $p += 4;
        $need($p, $k * $size);
        if ($key === 'spawns') {
            for ($i = 0; $i < $k; $i++) {
                $at = $p + $i * $size;
                if (ord($b[$at]) === 0) continue;
                $team = $i32($at + 12);
                $d['spawns'][$team] = ($d['spawns'][$team] ?? 0) + 1;
            }
            ksort($d['spawns']);
        } elseif ($key === 'colliders') {
            for ($i = 0; $i < $k; $i++) $d['colliders'] += ord($b[$p + $i * $size]) !== 0 ? 1 : 0;
        } else {
            $d['waypoints'] = $k;
        }
        $p += $k * $size;
    }
    return $d;
}

// the details of a map file kept in APCu by its path, size and time (null when it is no map)
function pms_file_details(string $file): ?array
{
    $st = @stat($file);
    if ($st === false || $st['size'] > PMS_MAX_BYTES) return null;
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    $key = 'zitrostats.pms.' . md5($file) . '.' . $st['size'] . '.' . $st['mtime'];
    if ($apcu) {
        $hit = apcu_fetch($key);
        if (is_array($hit)) return $hit;
    }
    try {
        $d = pms_details((string) @file_get_contents($file));
    } catch (RuntimeException $e) {
        return null;
    }
    $d['mtime'] = (int) $st['mtime'];
    if ($apcu) apcu_store($key, $d, 86400);
    return $d;
}

// The files a map needs as tools/map_assets.py dependency_files() finds them: the texture as named and as
// .png, its edges (textures/edges/<name>, .png, .bmp) and every scenery a shown object uses (as named and as
// .png). [[path in the ZIP => file], [missing paths]]; the folders of $sid's game files, the first wins.
function pms_dependency_files(int $sid, array $d): array
{
    $deps = [['texture', 'textures', (string) $d['texture']]];
    foreach ($d['sceneries'] as $s) {
        if ($s['uses'] > 0) $deps[] = ['scenery', 'scenery-gfx', (string) $s['name']];
    }
    $files = $missing = [];
    foreach ($deps as [$kind, $folder, $name]) {
        if (!asset_name_ok($name)) {
            if ($name !== '') $missing[] = $folder . '/' . $name;
            continue;
        }
        $found = false;
        foreach (array_unique([$name, pathinfo($name, PATHINFO_FILENAME) . '.png']) as $candidate) {
            $file = asset_exact($kind, $candidate, $sid);
            if ($file !== null) {
                $files[$folder . '/' . basename($file)] = $file;
                $found = true;
            }
        }
        if (!$found) $missing[] = $folder . '/' . $name;
        if ($kind === 'texture') {
            $base = pathinfo($name, PATHINFO_FILENAME);
            foreach (array_unique([$name, $base . '.png', $base . '.bmp']) as $candidate) {
                $file = asset_exact('edge', $candidate, $sid);
                if ($file !== null) $files['textures/edges/' . basename($file)] = $file;
            }
        }
    }
    return [$files, array_values(array_unique($missing))];
}

// one file of a kind by exactly this name (the letter case aside), not another format of it as asset_find()
// takes: the first folder of the game files that has it
function asset_exact(string $kind, string $name, ?int $origin = null): ?string
{
    if (!isset(ASSET_KINDS[$kind]) || !asset_name_ok($name)) return null;
    foreach (asset_dirs($kind, $origin) as $root) {
        $dir = $root . '/' . ASSET_KINDS[$kind];
        $list = asset_listing($dir);
        $disk = $list[strtolower($name)] ?? null;
        if ($disk === null) continue;
        $path = realpath($dir . '/' . $disk);
        if ($path !== false && dirname($path) === realpath($dir) && is_file($path)) return $path;
    }
    return null;
}

// a small square of a colour as a picture (the preview's policy allows no inline style)
function pms_swatch(array $rgb): string
{
    $hex = sprintf('%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2]);
    // the colour alone; its rounded corners and the thin ring in the colour of the theme's lines come from style.css
    // (.tech-swatch), so no light edge of a drawn border shows on a dark page (7.4.0)
    $svg = "<svg xmlns='http://www.w3.org/2000/svg' width='14' height='14'><rect width='14' height='14' fill='#" . $hex . "'/></svg>";
    return '<img class="tech-swatch" width="14" height="14" alt="" src="data:image/svg+xml,' . rawurlencode($svg) . '"><code>#' . $hex . '</code>';
}

// The panel "Technical details": every part of the map in a few groups. $has($kind, $name): true when the
// server has the file (texture, edge, scenery), false when it has not, null when it is not known; $file:
// ['name', 'date'] of the file when known.
function map_tech_details(array $d, ?callable $has = null, array $file = [], bool $open = false): string
{
    $has ??= static fn(string $kind, string $name): ?bool => null;
    $mark = static function (?bool $on): string {
        if ($on === null) return '';
        return ' <span class="badge ' . ($on ? 'ok' : 'bad') . '">' . h(t($on ? 'tech_found' : 'tech_missing')) . '</span>';
    };
    $row = static fn(string $label, string $html): string => '<dt>' . h($label) . '</dt><dd>' . $html . '</dd>';
    $num = static fn(int $v): string => h(fmt_num($v));
    $groups = [];
    $rows = '';
    if (!empty($file['name'])) $rows .= $row(t('tech_file'), '<code>' . h($file['name']) . '</code>');
    $rows .= $row(t('tech_size'), h(allmaps_size_text((int) $d['bytes'])));
    if (!empty($file['date'])) $rows .= $row(t('tech_saved'), h(date('Y-m-d H:i', (int) $file['date'])));
    $rows .= $row(t('tech_version'), $num((int) $d['version']));
    if (trim((string) $d['name']) !== '') $rows .= $row(t('tech_description'), h((string) $d['name']));
    $groups[] = [t('tech_group_file'), 'file', '<dl class="tech-list">' . $rows . '</dl>'];

    $texture = (string) $d['texture'];
    $edge = null;
    if ($texture !== '') {
        $base = pathinfo($texture, PATHINFO_FILENAME);
        foreach ([$texture, $base . '.png', $base . '.bmp'] as $candidate) {
            $edge = $has('edge', $candidate);
            if ($edge) break;
        }
    }
    $rows = $row(t('tech_texture'), ($texture !== '' ? '<code>' . h($texture) . '</code>' : '–') . $mark($texture !== '' ? $has('texture', $texture) : null))
        . $row(t('tech_edges'), h(t($edge === null ? 'tech_unknown' : ($edge ? 'tech_edges_yes' : 'tech_edges_no'))))
        . $row(t('tech_bg_top'), pms_swatch($d['bg_top'])) . $row(t('tech_bg_bottom'), pms_swatch($d['bg_bottom']))
        . $row(t('tech_weather'), h(t('tech_weather_' . (PMS_WEATHER[$d['weather']] ?? 'none'))))
        . $row(t('tech_steps'), h(t('tech_steps_' . (PMS_STEPS[$d['steps']] ?? 'hard'))));
    $groups[] = [t('tech_group_look'), 'look', '<dl class="tech-list">' . $rows . '</dl>'];

    $rows = $row(t('tech_dimensions'), h(fmt_num((int) $d['width']) . ' × ' . fmt_num((int) $d['height'])))
        . $row(t('tech_polygons'), $num((int) $d['polygons']))
        . $row(t('tech_sectors'), h(t('tech_sectors_v', fmt_num((2 * (int) $d['sectors'] + 1) ** 2), fmt_num((int) $d['sector_div']))))
        . $row(t('tech_colliders'), $num((int) $d['colliders']))
        . $row(t('tech_waypoints'), $num((int) $d['waypoints']))
        . $row(t('tech_jet'), $num((int) $d['jet']))
        . $row(t('tech_grenades'), $num((int) $d['grenades'])) . $row(t('tech_medikits'), $num((int) $d['medikits']));
    $groups[] = [t('tech_group_play'), 'play', '<dl class="tech-list">' . $rows . '</dl>'];

    $list = '';
    arsort($d['poly_types']);
    foreach ($d['poly_types'] as $type => $count) {
        $key = PMS_POLY_TYPES[$type] ?? null;
        $list .= '<li><span class="pt-dot pt-' . (int) $type . '" aria-hidden="true"></span><span>' . h($key !== null ? t('pt_' . $key) : t('tech_type_n', $type))
            . '</span><span class="tech-n">' . $num($count) . '</span></li>';
    }
    $groups[] = [t('tech_group_polys'), 'polys', $list === '' ? '<p class="dim">–</p>' : '<ul class="tech-counts">' . $list . '</ul>'];

    $list = '';
    foreach ($d['spawns'] as $team => $count) {
        $key = PMS_SPAWN_TYPES[$team] ?? null;
        $list .= '<li><span>' . h($key !== null ? t('sp_' . $key) : t('tech_type_n', $team)) . '</span><span class="tech-n">' . $num($count) . '</span></li>';
    }
    $groups[] = [t('tech_group_spawns'), 'spawns', $list === '' ? '<p class="dim">' . h(t('tech_none')) . '</p>' : '<ul class="tech-counts">' . $list . '</ul>'];

    $used = array_values(array_filter($d['sceneries'], static fn(array $s): bool => $s['uses'] > 0));
    usort($used, static fn(array $a, array $b): int => [$b['uses'], strtolower($a['name'])] <=> [$a['uses'], strtolower($b['name'])]);
    $layers = $d['props_layers'];
    $rows = $row(t('tech_objects'), h(t('tech_objects_v', fmt_num((int) $d['props_active']), fmt_num($layers[0]), fmt_num($layers[1]), fmt_num($layers[2]))))
        . $row(t('tech_scenery_files'), h(t('tech_scenery_files_v', fmt_num(count($used)), fmt_num(count($d['sceneries'])))));
    $list = '';
    $missing = 0;
    foreach ($used as $s) {
        $on = $has('scenery', (string) $s['name']);
        if ($on === false) ++$missing;
        $list .= '<li><code>' . h((string) $s['name']) . '</code>' . $mark($on) . '<span class="tech-n">× ' . $num((int) $s['uses']) . '</span></li>';
    }
    if ($missing) $rows .= $row(t('tech_missing_files'), '<span class="badge bad">' . $num($missing) . '</span>');
    $groups[] = [t('tech_group_scenery'), 'scenery', '<dl class="tech-list">' . $rows . '</dl>' . ($list !== '' ? '<ul class="tech-files">' . $list . '</ul>' : '')];

    $html = '<details class="card map-tech"' . ($open ? ' open' : '') . '><summary>' . site_icon('settings') . h(t('tech_title'))
        . '<span class="dim"> · ' . h(t('tech_summary', fmt_num((int) $d['polygons']), fmt_num(count($used)), fmt_num(array_sum($d['spawns'])))) . '</span></summary>'
        . '<div class="map-tech-grid">';
    foreach ($groups as [$title, $key, $body]) {
        $html .= '<section class="tech-group tech-' . $key . '"><h3>' . h($title) . '</h3>' . $body . '</section>';
    }
    return $html . '</div></details>';
}

// map_tech_details' question "is this file there?" for a map installed in the server's folders
function pms_has_installed(int $sid): callable
{
    return static fn(string $kind, string $name): ?bool => asset_name_ok($name) ? asset_find($kind, $name, $sid) !== null : false;
}

// the same for a map that comes with its files (the rotation's archive, a package): $members are the paths in it
function pms_has_members(array $members): callable
{
    $known = array_change_key_case(array_flip(array_map('strval', $members)), CASE_LOWER);
    $folders = ['texture' => 'textures/', 'edge' => 'textures/edges/', 'scenery' => 'scenery-gfx/'];
    return static function (string $kind, string $name) use ($known, $folders): ?bool {
        $base = $folders[$kind] ?? '';
        return isset($known[strtolower($base . $name)]) || isset($known[strtolower($base . pathinfo($name, PATHINFO_FILENAME) . '.png')]);
    };
}

// a size of a file in words (KiB below one MiB, GiB from one GiB)
function allmaps_size_text(int $bytes): string
{
    $point = lang() === 'pl' ? ',' : '.';
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2, $point, '') . ' GiB';
    return $bytes < 1048576 ? number_format($bytes / 1024, 1, $point, '') . ' KiB' : number_format($bytes / 1048576, 1, $point, '') . ' MiB';
}

// the map file of a map of the rotation: from the game folder, else from the archive of the game host (lib/rotation.php
// rotation_archive); null when neither has it
function pms_rotation_bytes(int $sid, array $row): ?string
{
    if (!is_string($row['name'] ?? null)) return null;
    $file = rotation_map_file($sid, $row);
    if ($file !== null && @filesize($file) <= PMS_MAX_BYTES && ($data = (string) @file_get_contents($file)) !== '') return $data;
    $archive = rotation_archive($sid);
    if ($archive === null || !class_exists('ZipArchive')) return null;
    $want = strtolower('maps/' . $row['name'] . '.pms');
    $member = null;
    foreach ((array) ($row['members'] ?? []) as $m) {
        if (strtolower((string) $m) === $want) {
            $member = (string) $m;
            break;
        }
    }
    if ($member === null) return null;
    $zip = new ZipArchive();
    if ($zip->open($archive, ZipArchive::RDONLY) !== true) return null;
    try {
        $st = $zip->statName($member);
        if (!$st || $st['size'] <= 0 || $st['size'] > PMS_MAX_BYTES) return null;
        $data = $zip->getFromIndex($st['index'], $st['size']);
        return is_string($data) && strlen($data) === $st['size'] ? $data : null;
    } finally {
        $zip->close();
    }
}
