<?php
// the teleports and launch pads of the climb maps. A version of the
// objects of a map is a row of zs_web_tele_sets (tools/tele.sql): a draft, a member's proposal (with its request of
// kind tele or telefix), the published version (a change is a new row) and the ones before it. The published version
// goes to the game as a decision tele_set with its text in payload; the library keeps it in its own file. The shapes
// are checked here as the library checks them, and more: no two shapes may meet, and the map holds them. The editor is
// assets/tele-editor.js, its requests pages/tele.php. Without the table the site has none of this.
declare(strict_types=1);

const TELE_MAX_TUNNELS = 26;
const TELE_MAX_PADS = 26;
const TELE_MAX_BYTES = 65536;
const TELE_MAX_VERTS = 32;
const TELE_MAP_MARGIN = 512;
const TELE_MAX_COORD = 1000000;
const TELE_NOTE_MAX = 500;
const TELE_COLORS = ['#e4572e', '#17bebb', '#ffc914', '#76b041', '#9b5de5', '#f15bb5', '#00bbf9', '#fb8500', '#c0c0c0', '#ff595e',
    '#8ac926', '#4361ee'];

function tele_ready(): bool
{
    static $ok;
    if ($ok === null) {
        try {
            $ok = has_table('zs_web_tele_sets') && has_column('zs_web_tele_sets', 'request_id');
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

// the game reads a set from its decision (the column payload: the library or tools/tele.sql adds it)
function tele_game_ready(): bool
{
    static $ok;
    if ($ok === null) {
        try {
            $ok = has_table('zs_climb_decisions') && has_column('zs_climb_decisions', 'map_name') && has_column('zs_climb_decisions', 'payload');
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

// the members' requests have the kinds tele and telefix (tools/tele.sql)
function tele_requests_ready(): bool
{
    static $ok;
    if ($ok === null) {
        try {
            $ok = tele_ready() && requests_ready() && enum_has('zs_web_requests', 'kind', 'telefix');
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

// the objects belong to the maps of Climb: the library runs them only there
function tele_server_on(int $sid): bool
{
    $mode = registered_servers()[$sid]['mode'] ?? 'mixed';
    return in_array($mode, ['climb', 'mixed'], true) && tele_ready() && climb_ready();
}

// the members' proposals (Admin → Community; the defaults without its tables): one daily and one open limit for both
// kinds, and the drafts of a member
function tele_limits(): array
{
    $s = community_ready() ? community_settings() : community_defaults();
    return ['on' => (bool) ($s['tele_on'] ?? true), 'day' => (int) ($s['tele_day'] ?? 5), 'open' => (int) ($s['tele_open'] ?? 20),
        'drafts' => (int) ($s['tele_drafts'] ?? 10)];
}

// ---------------- the shapes (as zs_tele.pas reads them) ----------------

// a number of the JSON within lo..hi, kept to $dec decimals; null when it is none
function tele_num($v, float $lo, float $hi, int $dec = 1): ?float
{
    if (!is_int($v) && !is_float($v)) return null;
    $v = round((float) $v, $dec);
    if (!is_finite($v) || $v < $lo || $v > $hi) return null;
    return $v == 0.0 ? 0.0 : $v;
}

function tele_cross(float $ax, float $ay, float $bx, float $by, float $cx, float $cy): float
{
    return ($bx - $ax) * ($cy - $ay) - ($by - $ay) * ($cx - $ax);
}

function tele_seg_dist(float $px, float $py, float $ax, float $ay, float $bx, float $by): float
{
    $dx = $bx - $ax;
    $dy = $by - $ay;
    $l = $dx * $dx + $dy * $dy;
    $t = $l > 0 ? max(0.0, min(1.0, (($px - $ax) * $dx + ($py - $ay) * $dy) / $l)) : 0.0;
    return hypot($px - $ax - $t * $dx, $py - $ay - $t * $dy);
}

// two edges that cross or touch (SegsMeet of zs_tele.pas)
function tele_segs_meet(array $a, array $b, array $c, array $d): bool
{
    $d1 = tele_cross($c[0], $c[1], $d[0], $d[1], $a[0], $a[1]);
    $d2 = tele_cross($c[0], $c[1], $d[0], $d[1], $b[0], $b[1]);
    $d3 = tele_cross($a[0], $a[1], $b[0], $b[1], $c[0], $c[1]);
    $d4 = tele_cross($a[0], $a[1], $b[0], $b[1], $d[0], $d[1]);
    if (($d1 > 0) !== ($d2 > 0) && $d1 != 0 && $d2 != 0 && ($d3 > 0) !== ($d4 > 0) && $d3 != 0 && $d4 != 0) return true;
    return ($d1 == 0 && tele_seg_dist($a[0], $a[1], $c[0], $c[1], $d[0], $d[1]) < 1e-6) || ($d2 == 0 && tele_seg_dist($b[0], $b[1], $c[0], $c[1], $d[0], $d[1]) < 1e-6)
        || ($d3 == 0 && tele_seg_dist($c[0], $c[1], $a[0], $a[1], $b[0], $b[1]) < 1e-6) || ($d4 == 0 && tele_seg_dist($d[0], $d[1], $a[0], $a[1], $b[0], $b[1]) < 1e-6);
}

function tele_poly_area(array $p): float
{
    $a = 0.0;
    $n = count($p);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) $a += $p[$j][0] * $p[$i][1] - $p[$i][0] * $p[$j][1];
    return $a / 2;
}

// no two edges that are not neighbours meet (PolySimple of zs_tele.pas)
function tele_poly_simple(array $p): bool
{
    $n = count($p);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            if ($j === $i + 1 || ($i === 0 && $j === $n - 1)) continue;
            if (tele_segs_meet($p[$i], $p[($i + 1) % $n], $p[$j], $p[($j + 1) % $n])) return false;
        }
    }
    return true;
}

function tele_poly_inside(array $p, float $x, float $y): bool
{
    $in = false;
    $n = count($p);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        if ((($p[$i][1] > $y) !== ($p[$j][1] > $y)) && $x < ($p[$j][0] - $p[$i][0]) * ($y - $p[$i][1]) / ($p[$j][1] - $p[$i][1]) + $p[$i][0]) $in = !$in;
    }
    return $in;
}

// the corners of a rectangle or a polygon (none of a circle). A rectangle turned by a degrees, counter-clockwise about its
// middle, has its corners to one tenth: the game gets them as a polygon
function tele_shape_pts(array $s): array
{
    if ($s['type'] !== 'rect') return $s['type'] === 'poly' ? $s['pts'] : [];
    $pts = [[$s['x'], $s['y']], [$s['x'] + $s['w'], $s['y']], [$s['x'] + $s['w'], $s['y'] + $s['h']], [$s['x'], $s['y'] + $s['h']]];
    if (empty($s['a'])) return $pts;
    [$cx, $cy, $cos, $sin] = [$s['x'] + $s['w'] / 2, $s['y'] + $s['h'] / 2, cos(deg2rad($s['a'])), sin(deg2rad($s['a']))];
    return array_map(static fn(array $p): array => [round($cx + ($p[0] - $cx) * $cos + ($p[1] - $cy) * $sin, 1),
        round($cy - ($p[0] - $cx) * $sin + ($p[1] - $cy) * $cos, 1)], $pts);
}

// [x0, y0, x1, y1]
function tele_shape_box(array $s): array
{
    if ($s['type'] === 'circle') return [$s['x'] - $s['r'], $s['y'] - $s['r'], $s['x'] + $s['r'], $s['y'] + $s['r']];
    $pts = tele_shape_pts($s);
    $xs = array_column($pts, 0);
    $ys = array_column($pts, 1);
    return [min($xs), min($ys), max($xs), max($ys)];
}

// two shapes that overlap or touch: a soldier there would be in both, so the object of an event would not be clear
function tele_shapes_meet(array $a, array $b): bool
{
    [$a0, $a1, $a2, $a3] = tele_shape_box($a);
    [$b0, $b1, $b2, $b3] = tele_shape_box($b);
    if ($a2 < $b0 || $b2 < $a0 || $a3 < $b1 || $b3 < $a1) return false;
    if ($a['type'] === 'circle' && $b['type'] === 'circle') return hypot($a['x'] - $b['x'], $a['y'] - $b['y']) <= $a['r'] + $b['r'];
    if ($b['type'] === 'circle') [$a, $b] = [$b, $a];
    $pb = tele_shape_pts($b);
    $n = count($pb);
    if ($a['type'] === 'circle') {
        if (tele_poly_inside($pb, $a['x'], $a['y'])) return true;
        for ($i = 0; $i < $n; $i++) {
            if (tele_seg_dist($a['x'], $a['y'], $pb[$i][0], $pb[$i][1], $pb[($i + 1) % $n][0], $pb[($i + 1) % $n][1]) <= $a['r']) return true;
        }
        return false;
    }
    $pa = tele_shape_pts($a);
    $m = count($pa);
    for ($i = 0; $i < $m; $i++) {
        for ($j = 0; $j < $n; $j++) {
            if (tele_segs_meet($pa[$i], $pa[($i + 1) % $m], $pb[$j], $pb[($j + 1) % $n])) return true;
        }
    }
    return tele_poly_inside($pb, $pa[0][0], $pa[0][1]) || tele_poly_inside($pa, $pb[0][0], $pb[0][1]);
}

// a shape of the JSON (circle, rect with square, poly), checked as the library checks it; $what names it in a message
function tele_shape($s, string $what, array &$err): ?array
{
    $c = static fn($v): ?float => tele_num($v, -TELE_MAX_COORD, TELE_MAX_COORD);
    $type = is_array($s) ? ($s['type'] ?? '') : '';
    if ($type === 'circle') {
        $x = $c($s['x'] ?? null);
        $y = $c($s['y'] ?? null);
        $r = tele_num($s['r'] ?? null, 8, 1024);
        if ($x !== null && $y !== null && $r !== null) return ['type' => 'circle', 'x' => $x, 'y' => $y, 'r' => $r];
        $err[] = t('tl_err_circle', $what);
        return null;
    }
    if ($type === 'rect') {
        $x = $c($s['x'] ?? null);
        $y = $c($s['y'] ?? null);
        $w = tele_num($s['w'] ?? null, 8, 4096);
        $h = tele_num($s['h'] ?? null, 8, 4096);
        $a = tele_num($s['a'] ?? 0, 0, 359.9);
        if ($x !== null && $y !== null && $w !== null && $h !== null && $a !== null) {
            return ['type' => 'rect', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'square' => ($s['square'] ?? false) === true && $w == $h]
                + ($a > 0 ? ['a' => $a] : []);
        }
        $err[] = t('tl_err_rect', $what);
        return null;
    }
    if ($type === 'poly') {
        $pts = $s['pts'] ?? null;
        $out = [];
        if (is_array($pts) && array_is_list($pts) && count($pts) >= 3 && count($pts) <= TELE_MAX_VERTS) {
            foreach ($pts as $p) {
                $x = is_array($p) && array_is_list($p) && count($p) === 2 ? $c($p[0]) : null;
                $y = $x !== null ? $c($p[1]) : null;
                if ($y === null) {
                    $out = [];
                    break;
                }
                $out[] = [$x, $y];
            }
        }
        if (!$out) {
            $err[] = t('tl_err_poly_n', $what, TELE_MAX_VERTS);
            return null;
        }
        if (abs(tele_poly_area($out)) < 1 || !tele_poly_simple($out)) {
            $err[] = t('tl_err_poly_simple', $what);
            return null;
        }
        return ['type' => 'poly', 'pts' => $out];
    }
    $err[] = t('tl_err_shape', $what);
    return null;
}

function tele_point($p, string $what, array &$err): ?array
{
    $x = is_array($p) ? tele_num($p['x'] ?? null, -TELE_MAX_COORD, TELE_MAX_COORD) : null;
    $y = is_array($p) ? tele_num($p['y'] ?? null, -TELE_MAX_COORD, TELE_MAX_COORD) : null;
    if ($x !== null && $y !== null) return ['x' => $x, 'y' => $y];
    $err[] = t('tl_err_point', $what);
    return null;
}

// The set of the editor (JSON v2; v1: tunnels with "mode" and without flag or speed) checked and
// put in order: the set, or null with the reasons in $err. $bounds [x0, y0, x1, y1] of the map: every shape and exit
// lies within TELE_MAP_MARGIN of them.
function tele_clean($in, array &$err, ?array $bounds = null): ?array
{
    $err = [];
    if (!is_array($in)) {
        $err[] = t('tl_err_format');
        return null;
    }
    $v2 = ($in['v'] ?? 1) === 2;
    $tunnels = $in['tunnels'] ?? [];
    $pads = $v2 ? ($in['pads'] ?? []) : [];
    if (!is_array($tunnels) || !array_is_list($tunnels) || !is_array($pads) || !array_is_list($pads)) {
        $err[] = t('tl_err_format');
        return null;
    }
    if (count($tunnels) > TELE_MAX_TUNNELS || count($pads) > TELE_MAX_PADS) {
        $err[] = t('tl_err_count', TELE_MAX_TUNNELS, TELE_MAX_PADS);
        return null;
    }
    $color = static fn($c, int $i): string => is_string($c) && preg_match('/^#[0-9a-f]{6}$/iD', $c) ? strtolower($c) : TELE_COLORS[$i % count(TELE_COLORS)];
    $pick = static fn($v, array $list): string => is_string($v) && in_array($v, $list, true) ? $v : $list[0];
    $out = ['v' => 2, 'tunnels' => [], 'pads' => []];
    $shapes = [];
    $points = [];
    $seen = [];
    foreach ($tunnels as $i => $t) {
        $id = is_array($t) && is_string($t['id'] ?? null) ? $t['id'] : '';
        if (!preg_match('/^[A-Z]$/D', $id) || isset($seen[$id])) {
            $err[] = t('tl_err_tunnel_id', $id);
            continue;
        }
        $seen[$id] = true;
        $two = ($t['way'] ?? 1) === 2;
        if ($two && $id === 'P') {
            $err[] = t('tl_err_tunnel_p');
            continue;
        }
        $k = array_key_exists('k', $t) ? tele_num($t['k'], 0, 4) : 1.0;
        $arm = array_key_exists('arm', $t) ? tele_num($t['arm'], 0, 5) : 1.0;
        if ($k === null || $arm === null) {
            $err[] = t('tl_err_value', $id);
            continue;
        }
        $name = $id . ($two ? '1' : '');
        $row = ['id' => $id, 'color' => $color($t['color'] ?? null, $i), 'way' => $two ? 2 : 1,
            'trigger' => $pick($t['trigger'] ?? ($t['mode'] ?? null), ['auto', 'key']), 'flag' => $pick($t['flag'] ?? null, ['any', 'noflag', 'flag']),
            'k' => $k, 'arm' => $arm, 'in' => tele_shape($t['in'] ?? null, $name, $err), 'out' => tele_point($t['out'] ?? null, $name . ':OUT', $err)];
        if ($two) {
            $row['in2'] = tele_shape($t['in2'] ?? null, $id . '2', $err);
            $row['out2'] = tele_point($t['out2'] ?? null, $id . '2:OUT', $err);
        }
        if (in_array(null, $row, true)) continue;
        $out['tunnels'][] = $row;
        $shapes[$name] = $row['in'];
        $points[$name . ':OUT'] = $row['out'];
        if ($two) {
            $shapes[$id . '2'] = $row['in2'];
            $points[$id . '2:OUT'] = $row['out2'];
        }
    }
    foreach ($pads as $i => $p) {
        $id = is_array($p) && is_string($p['id'] ?? null) ? $p['id'] : '';
        if (!preg_match('/^P([1-9]|1[0-9]|2[0-6])$/D', $id) || isset($seen[$id])) {
            $err[] = t('tl_err_pad_id', $id);
            continue;
        }
        $seen[$id] = true;
        $mode = in_array($p['mode'] ?? 'set', ['set', 'mul', 'boost'], true) ? ($p['mode'] ?? 'set') : 'set';
        $mul = $mode === 'mul';
        // a boost zone multiplies the whole speed, across (kx) and up and down (ky); it has no angle
        $boost = $mode === 'boost';
        $angle = $boost ? 0 : tele_num($p['angle'] ?? null, 0, 359, 0);
        $value = $boost ? tele_num($p['kx'] ?? null, 0, 4) : ($mul ? tele_num($p['k'] ?? null, 0, 4) : tele_num($p['power'] ?? null, 0.5, 11));
        $valueY = $boost ? tele_num($p['ky'] ?? null, 0, 4) : 0;
        // a part of a boost may work one way only (dx left/right, dy up/down); kept only when it is not "any"
        $dx = $boost ? $pick($p['dx'] ?? null, ['any', 'left', 'right']) : 'any';
        $dy = $boost ? $pick($p['dy'] ?? null, ['any', 'up', 'down']) : 'any';
        $arm = array_key_exists('arm', $p) ? tele_num($p['arm'], 0, 5) : 1.0;
        if ($angle === null || $value === null || $valueY === null || $arm === null) {
            $err[] = t('tl_err_value', $id);
            continue;
        }
        $row = ['id' => $id, 'color' => $color($p['color'] ?? null, $i + 6), 'trigger' => $pick($p['trigger'] ?? null, ['auto', 'key']),
            'flag' => $pick($p['flag'] ?? null, ['any', 'noflag', 'flag']), 'mode' => $mode]
            + ($boost ? ['kx' => $value, 'ky' => $valueY] + ($dx !== 'any' ? ['dx' => $dx] : []) + ($dy !== 'any' ? ['dy' => $dy] : [])
                : ['angle' => (int) $angle, ($mul ? 'k' : 'power') => $value])
            + ['arm' => $arm, 'shape' => tele_shape($p['shape'] ?? null, $id, $err)];
        if ($row['shape'] === null) continue;
        $out['pads'][] = $row;
        $shapes[$id] = $row['shape'];
    }
    // no two shapes meet (the kind and the object of an event are then always clear)
    $names = array_keys($shapes);
    for ($i = 0; $i < count($names); $i++) {
        for ($j = $i + 1; $j < count($names); $j++) {
            if (tele_shapes_meet($shapes[$names[$i]], $shapes[$names[$j]])) $err[] = t('tl_err_meet', (string) $names[$i], (string) $names[$j]);
        }
    }
    if ($bounds !== null) {
        [$x0, $y0, $x1, $y1] = [$bounds[0] - TELE_MAP_MARGIN, $bounds[1] - TELE_MAP_MARGIN, $bounds[2] + TELE_MAP_MARGIN, $bounds[3] + TELE_MAP_MARGIN];
        foreach ($shapes as $name => $s) {
            $b = tele_shape_box($s);
            if ($b[0] < $x0 || $b[1] < $y0 || $b[2] > $x1 || $b[3] > $y1) $err[] = t('tl_err_outside', (string) $name);
        }
        foreach ($points as $name => $p) {
            if ($p['x'] < $x0 || $p['y'] < $y0 || $p['x'] > $x1 || $p['y'] > $y1) $err[] = t('tl_err_outside', (string) $name);
        }
    }
    return $err ? null : $out;
}

// ---------------- the text for the game ----------------

function tele_fmt(float $v): string
{
    $s = rtrim(rtrim(sprintf('%.1f', $v), '0'), '.');
    return $s === '-0' ? '0' : $s;
}

function tele_shape_text(array $s): string
{
    if ($s['type'] === 'circle') return 'c,' . tele_fmt($s['x']) . ',' . tele_fmt($s['y']) . ',' . tele_fmt($s['r']);
    if ($s['type'] === 'rect' && empty($s['a'])) return 'r,' . tele_fmt($s['x']) . ',' . tele_fmt($s['y']) . ',' . tele_fmt($s['w']) . ',' . tele_fmt($s['h']);
    $pts = tele_shape_pts($s);
    $parts = ['p', (string) count($pts)];
    foreach ($pts as $p) {
        $parts[] = tele_fmt($p[0]);
        $parts[] = tele_fmt($p[1]);
    }
    return implode(',', $parts);
}

// The text the library reads: v2;<id>;<geo>; then one segment a
// direction of a tunnel (T) or a pad (P). Only numbers and the letters of the codes: nothing a member wrote.
function tele_game_text(array $set, int $id, string $geo): string
{
    $seg = ['v2', (string) $id, preg_match('/^[0-9a-f]{1,16}$/D', $geo) ? $geo : ''];
    $code = static fn(array $o): array => [$o['trigger'] === 'key' ? 'k' : 'a', ['any' => 'a', 'noflag' => 'n', 'flag' => 'f'][$o['flag']],
        (string) (int) round($o['arm'] * 10)];
    foreach ($set['tunnels'] as $t) {
        $two = $t['way'] === 2;
        $seg[] = implode(',', array_merge(['T', $t['id'] . ($two ? '1' : '')], $code($t), [(string) (int) round($t['k'] * 10), tele_shape_text($t['in']),
            tele_fmt($t['out']['x']), tele_fmt($t['out']['y'])]));
        if ($two) {
            $seg[] = implode(',', array_merge(['T', $t['id'] . '2'], $code($t), [(string) (int) round($t['k'] * 10), tele_shape_text($t['in2']),
                tele_fmt($t['out2']['x']), tele_fmt($t['out2']['y'])]));
        }
    }
    foreach ($set['pads'] as $p) {
        if ($p['mode'] === 'boost') {
            // b: the multipliers across and up and down in tenths, in the places of the angle and the value
            // the ways after the b ("bau": across any, up only) when a part works one way only
            $ways = ($p['dx'] ?? 'any') === 'any' && ($p['dy'] ?? 'any') === 'any' ? ''
                : ['any' => 'a', 'left' => 'l', 'right' => 'r'][$p['dx'] ?? 'any'] . ['any' => 'a', 'up' => 'u', 'down' => 'd'][$p['dy'] ?? 'any'];
            $seg[] = implode(',', array_merge(['P', $p['id']], $code($p), ['b' . $ways, (string) (int) round($p['kx'] * 10),
                (string) (int) round($p['ky'] * 10), tele_shape_text($p['shape'])]));
            continue;
        }
        $mul = $p['mode'] === 'mul';
        $seg[] = implode(',', array_merge(['P', $p['id']], $code($p), [$mul ? 'm' : 's', (string) $p['angle'],
            (string) (int) round(($mul ? $p['k'] : $p['power']) * 10), tele_shape_text($p['shape'])]));
    }
    return implode(';', $seg);
}

// ---------------- the maps ----------------

// The name of a map of $sid for its objects, with the letters the game has: its row of Climb; for a map nobody climbed
// yet its file in the server's folders (the letters of the file), its row of the rotation or the statistics' name. A
// file only the folders have counts as its page does: when the viewer sees the tab "All maps". Null: no such map.
function tele_map_name(int $sid, string $map): ?string
{
    static $memo = [];
    if ($map === '' || mb_strlen($map) > 64) return null;
    $key = $sid . "\n" . $map;
    if (array_key_exists($key, $memo)) return $memo[$key];
    $climb = climb_map_kind($sid, $map);
    if ($climb !== null) return $memo[$key] = $climb['name'];
    $row = rotation_map_name($sid, $map);
    $known = registered_map_names($sid, [$map])[mb_strtolower($map)] ?? null;
    $file = asset_name_ok($map . '.pms') ? asset_find('pms', $map . '.pms', $sid) : null;
    if ($file !== null && ($row !== null || $known !== null || allmaps_visible($sid))) return $memo[$key] = pathinfo($file, PATHINFO_FILENAME);
    return $memo[$key] = $row ?? $known;
}

// the revision of the map's walls the library sent (zs_climb_mapgeo), lower case; '' when there is none
function tele_map_geo(int $sid, string $map): string
{
    if (!has_table('zs_climb_mapgeo')) return '';
    $h = val('SELECT geo_hash FROM zs_climb_mapgeo WHERE server_id = ? AND map_name = ?', [$sid, $map]);
    return is_string($h) && preg_match('/^[0-9a-f]{1,16}$/iD', $h) ? strtolower($h) : '';
}

// [x0, y0, x1, y1] of the map's polygons (not the two kinds a soldier never meets, as replay.js counts them)
function tele_map_bounds(int $sid, string $map): ?array
{
    if (!has_table('zs_climb_mapgeo')) return null;
    $g = json_decode((string) val('SELECT geometry FROM zs_climb_mapgeo WHERE server_id = ? AND map_name = ?', [$sid, $map]), true);
    $b = null;
    foreach (is_array($g) && is_array($g['polygons'] ?? null) ? $g['polygons'] : [] as $p) {
        if (!is_array($p) || count($p) < 7 || in_array((int) $p[6], [24, 25], true)) continue;
        for ($i = 0; $i < 6; $i += 2) {
            $x = (float) $p[$i];
            $y = (float) $p[$i + 1];
            if (abs($x) > 1e6 || abs($y) > 1e6) continue;
            $b = $b === null ? [$x, $y, $x, $y] : [min($b[0], $x), min($b[1], $y), max($b[2], $x), max($b[3], $y)];
        }
    }
    return $b;
}

// the published version of a map, or null
function tele_published(int $sid, string $map): ?array
{
    static $memo = [];
    $key = $sid . "\n" . mb_strtolower($map, 'UTF-8');
    if (!array_key_exists($key, $memo)) {
        $memo[$key] = tele_ready() ? row("SELECT id, map_name, geo_hash, data, tunnels, pads, admin, created, published FROM zs_web_tele_sets
            WHERE server_id = ? AND map_name = ? AND state = 'published' ORDER BY id DESC LIMIT 1", [$sid, $map]) : null;
    }
    return $memo[$key];
}

// the published versions with objects of the maps named (lower-case name => [id, tunnels, pads, published])
function tele_published_for(int $sid, array $maps): array
{
    if (!tele_ready() || !$maps) return [];
    $out = [];
    foreach (array_chunk(array_values(array_unique(array_map('strval', $maps))), 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (rows("SELECT id, map_name, tunnels, pads, published FROM zs_web_tele_sets WHERE server_id = ? AND state = 'published' AND map_name IN ($in)
            ORDER BY id", array_merge([$sid], $chunk)) as $r) {
            $out[mb_strtolower((string) $r['map_name'], 'UTF-8')] = ['id' => (int) $r['id'], 'tunnels' => (int) $r['tunnels'], 'pads' => (int) $r['pads'],
                'published' => (int) $r['published']];
        }
    }
    return $out;
}

// SQL: the map of the row ($map column, $sid column) has a published version with objects (the filter "Tele"). The
// collation is named: the game's tables and this one may have been made with different defaults of the server.
function tele_exists_sql(string $map, string $sid): string
{
    return "EXISTS (SELECT 1 FROM zs_web_tele_sets ts WHERE ts.server_id = $sid AND ts.map_name = $map COLLATE utf8mb4_general_ci AND ts.state = 'published'
        AND ts.tunnels + ts.pads > 0)";
}

// the mark of a list of maps: the icon alone (a word pushed the row's other marks under the map's name), its words in
// the hint and for a screen reader
function tele_badge(?array $p): string
{
    if ($p === null || $p['tunnels'] + $p['pads'] === 0) return '';
    $words = h(t('tl_badge_icon'));
    return ' <span class="tele-mark" role="img" title="' . $words . '" aria-label="' . $words . '">' . site_icon('tele') . '</span>';
}

// the chip "Tele" of a list of maps: $params the link (the filter switched over), $on its state
function tele_filter_chip(array $params, bool $on): string
{
    return '<a class="chip' . ($on ? ' on' : '') . '" href="' . h(url($params)) . '" aria-pressed="' . ($on ? 'true' : 'false') . '" title="'
        . h(t('tl_filter_hint')) . '">' . site_icon('tele') . ' ' . h(t('tl_badge')) . '</a>';
}

// The mark of a run made with other objects than the ones in force: its version, or none when the map has no published
// set. A version with the same objects (another colour, or on again after they were off) is no other one. $runs: run
// id => tele_set of the run (0: without objects).
function tele_other_marks(int $sid, string $map, array $runs): array
{
    $p = tele_published($sid, $map);
    if ($p === null || !$runs) return [];
    $now = (int) $p['id'];
    $ids = array_values(array_unique(array_filter(array_map('intval', $runs), static fn(int $i): bool => $i > 0 && $i !== $now)));
    $sets = $ids ? array_column(rows('SELECT id, published, game_text FROM zs_web_tele_sets WHERE id IN (' . implode(',', [$now, ...$ids]) . ')'), null, 'id') : [];
    // the text for the game without its head (v2, the number, the revision of the map); '' when it is not known
    $objects = static fn(int $id): string => implode(';', array_slice(explode(';', (string) ($sets[$id]['game_text'] ?? '')), 3));
    $out = [];
    foreach ($runs as $run => $set) {
        $set = (int) $set;
        if ($set === $now || ($set > 0 && $objects($set) !== '' && $objects($set) === $objects($now))) continue;
        $hint = $set > 0 ? t('tl_other_hint', $set, isset($sets[$set]) ? community_date((int) $sets[$set]['published'], false) : '–') : t('tl_other_none');
        $out[(int) $run] = ' <span class="badge warn tele-other" title="' . h($hint) . '">' . h(t('tl_other')) . '</span>';
    }
    return $out;
}

// What the game does with the map's objects, from the newest decision about them and what the library wrote with its
// answer (zs_climb_maps.tele_set and tele_state). [state, the decision, the version that works in the game or 0]; the
// states: none (nothing decided yet), setting (the server plays without them), waiting, refused, off (switched off in the
// game, or a set it cannot read), stale (the map changed), back (off here, on again in the game) and applied.
function tele_game_state(int $sid, string $map): array
{
    $d = tele_game_ready() ? row("SELECT id, action, value, created_at, applied_at, result FROM zs_climb_decisions WHERE server_id = ? AND run_id = 0 AND map_name = ?
        AND action IN ('tele_set', 'tele_off') ORDER BY id DESC LIMIT 1", [$sid, $map]) : null;
    $game = has_column('zs_climb_maps', 'tele_state') ? row('SELECT tele_set, tele_state FROM zs_climb_maps WHERE server_id = ? AND map_name = ?', [$sid, $map]) : null;
    $state = (string) ($game['tele_state'] ?? '');
    $works = $state === 'on' ? (int) $game['tele_set'] : 0;
    if (game_setting_value($sid, 'Climb.Tele') === '0') return ['setting', $d, 0];
    if ($d === null) return ['none', null, $works];
    if ($d['applied_at'] === null) return ['waiting', $d, $works];
    if (!str_starts_with((string) $d['result'], 'ok')) return ['refused', $d, $works];
    if ($d['action'] === 'tele_off') return [$works > 0 ? 'back' : 'applied', $d, $works];
    return [in_array($state, ['off', 'stale'], true) ? $state : 'applied', $d, $works];
}

// the same for the editor: [class, words] and true as the third while the game has not answered
function tele_game_answer(int $sid, string $map): array
{
    if (!tele_game_ready()) return ['warn', t('tl_game_old')];
    [$state, $d, $works] = tele_game_state($sid, $map);
    if ($state === 'setting') return ['warn', t('tl_game_setting')];
    if ($state === 'none') return ['info', ''];
    $what = $d['action'] === 'tele_off' ? t('tl_off_word') : '#' . (int) $d['value'];
    if ($state === 'waiting') return ['info', t('tl_game_waiting', $what, fmt_date($d['created_at'])), true];
    if ($state === 'refused') {
        return ['bad', t('tl_game_refused', $what, fmt_date($d['applied_at']), preg_replace('/^refused:\s*/', '', (string) $d['result']))
            . ($works > 0 ? ' ' . t('tl_game_still', $works) : '')];
    }
    if ($state === 'back') return ['warn', t('tl_game_back', $works)];
    if ($state === 'off' || $state === 'stale') return ['warn', t('tl_game_' . $state, $what)];
    return ['ok', t('tl_game_applied', $what, fmt_date($d['applied_at'])) . ($d['action'] === 'tele_set' ? ' ' . t('tl_game_look') : '')];
}

// A line under the numbers of the published objects on the page of the map, when they do not work in the game; '' else.
function tele_tile_note(int $sid, string $map): string
{
    $key = ['setting' => 'off', 'off' => 'off', 'stale' => 'check', 'waiting' => 'not_yet', 'refused' => 'not_yet'][tele_game_state($sid, $map)[0]] ?? '';
    return $key !== '' ? t('tl_tile_' . $key) : '';
}

// ---------------- who sees and changes what ----------------

// the viewer's owner (hex) when a member is signed in
function tele_owner(): ?string
{
    $v = community_ready() ? community_viewer() : null;
    return $v === null ? null : (string) $v['owner'];
}

// a version the viewer may open: a published one (and its history) for all; a draft, proposal or rejection for its
// member and the admins
function tele_can_view(array $r): bool
{
    if (in_array($r['state'], ['published', 'superseded'], true) && $r['owner_hex'] === null) return true;
    if (is_admin()) return true;
    $me = tele_owner();
    return $me !== null && $r['owner_hex'] !== null && hash_equals(strtolower((string) $r['owner_hex']), strtolower($me));
}

function tele_row(int $id): ?array
{
    return tele_ready() && $id > 0 ? row('SELECT *, HEX(owner) AS owner_hex FROM zs_web_tele_sets WHERE id = ?', [$id]) : null;
}

// The versions of a map the viewer may see, newest first: [id, state, date and time, by, tunnels, pads, note, reason (of a
// rejection), mine, canEdit (a draft this one may save and delete), request].
function tele_versions(int $sid, string $map): array
{
    // the objects work without the tables of the community, where the requests are
    $asked = requests_ready();
    $rows = rows('SELECT s.id, s.state, s.tunnels, s.pads, s.admin, s.created, s.published, s.note, s.request_id, HEX(s.owner) AS owner_hex, '
        . ($asked ? 'r.reason' : "'' AS reason") . ' FROM zs_web_tele_sets s ' . ($asked ? 'LEFT JOIN zs_web_requests r ON r.id = s.request_id ' : '')
        . 'WHERE s.server_id = ? AND s.map_name = ? ORDER BY s.id DESC LIMIT 200', [$sid, $map]);
    $me = tele_owner();
    $admin = is_admin();
    $owners = $admin ? array_values(array_unique(array_filter(array_column($rows, 'owner_hex')))) : [];
    $names = [];
    if ($owners && community_ready()) {
        foreach (rows('SELECT HEX(owner) AS o, display FROM zs_web_members WHERE owner IN (' . implode(',', array_fill(0, count($owners), 'UNHEX(?)')) . ')', $owners) as $m) {
            $names[strtolower((string) $m['o'])] = (string) $m['display'];
        }
    }
    $out = [];
    foreach ($rows as $r) {
        if (!tele_can_view($r)) continue;
        $mine = $me !== null && $r['owner_hex'] !== null && hash_equals(strtolower((string) $r['owner_hex']), strtolower($me));
        // the login of the panel is for admins only
        $by = $r['owner_hex'] === null ? ($admin ? (string) $r['admin'] : t('by_admin'))
            : ($mine ? t('tl_by_me') : ($names[strtolower((string) $r['owner_hex'])] ?? t('tl_by_member')));
        $reason = ($admin || $mine) && $r['state'] === 'rejected' ? (string) $r['reason'] : '';
        $at = (int) ($r['published'] ?: $r['created']);
        $out[] = ['id' => (int) $r['id'], 'state' => (string) $r['state'], 'date' => community_date($at), 'time' => $at,
            'by' => $by, 'tunnels' => (int) $r['tunnels'], 'pads' => (int) $r['pads'],
            // an old rejection wrote its reason over the member's words
            'note' => ($admin || $mine) && ($reason === '' || $r['note'] !== $reason) ? (string) $r['note'] : '', 'reason' => $reason,
            'mine' => $mine, 'canEdit' => $r['state'] === 'draft' && ($admin ? $r['owner_hex'] === null : $mine),
            'request' => $admin ? (int) $r['request_id'] : 0];
    }
    return $out;
}

// ---------------- saving, proposing, publishing ----------------

// the set of a request checked against the map; a refusal names the first reasons
function tele_checked(int $sid, string $map, string $json): array
{
    if ($json === '' || strlen($json) > TELE_MAX_BYTES) throw new CommunityRefusal(413, t('tl_err_size'));
    try {
        $in = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new CommunityRefusal(400, t('tl_err_format'));
    }
    $err = [];
    $set = tele_clean($in, $err, tele_map_bounds($sid, $map));
    if ($set === null) throw new CommunityRefusal(422, implode(' ', array_slice($err, 0, 6)) . (count($err) > 6 ? ' (+' . (count($err) - 6) . ')' : ''));
    $set['geo'] = tele_map_geo($sid, $map);
    return $set;
}

function tele_data(array $set): string
{
    return json_encode($set, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

// A draft: a new one, or the viewer's own updated (an admin's draft belongs to all the admins). The draft's id.
function tele_save_draft(int $sid, string $map, array $set, int $id): int
{
    $admin = is_admin();
    $me = $admin ? null : tele_owner();
    if (!$admin && $me === null) throw new CommunityRefusal(401, t('req_signin'));
    $data = tele_data($set);
    $now = time();
    return community_atomic(static function () use ($sid, $map, $set, $id, $admin, $me, $data, $now): int {
        if ($id > 0) {
            $r = row('SELECT id, state, server_id, map_name, HEX(owner) AS owner_hex FROM zs_web_tele_sets WHERE id = ? FOR UPDATE', [$id]);
            $own = $r !== null && $r['state'] === 'draft' && (int) $r['server_id'] === $sid && mb_strtolower((string) $r['map_name'], 'UTF-8') === mb_strtolower($map, 'UTF-8')
                && ($admin ? $r['owner_hex'] === null : $r['owner_hex'] !== null && hash_equals(strtolower((string) $r['owner_hex']), strtolower((string) $me)));
            if ($own) {
                q('UPDATE zs_web_tele_sets SET data = ?, geo_hash = ?, tunnels = ?, pads = ?, created = ?, admin = ? WHERE id = ?',
                    [$data, $set['geo'], count($set['tunnels']), count($set['pads']), $now, $admin ? admin_name() : '', $id]);
                return $id;
            }
        }
        if (!$admin) {
            $limit = tele_limits()['drafts'];
            $n = (int) val("SELECT COUNT(*) FROM zs_web_tele_sets WHERE owner = UNHEX(?) AND state = 'draft'", [$me]);
            if ($n >= $limit) {
                $maps = array_column(rows("SELECT DISTINCT map_name FROM zs_web_tele_sets WHERE owner = UNHEX(?) AND state = 'draft' ORDER BY map_name LIMIT 11", [$me]), 'map_name');
                throw new CommunityRefusal(429, t('tl_drafts_limit', $limit, implode(', ', array_slice($maps, 0, 10)) . (count($maps) > 10 ? '…' : '')));
            }
        }
        q("INSERT INTO zs_web_tele_sets (server_id, map_name, geo_hash, state, data, game_text, tunnels, pads, owner, admin, created)
            VALUES (?, ?, ?, 'draft', ?, '', ?, ?, " . ($admin ? 'NULL' : 'UNHEX(?)') . ', ?, ?)',
            array_merge([$sid, $map, $set['geo'], $data, count($set['tunnels']), count($set['pads'])], $admin ? [] : [$me], [$admin ? admin_name() : '', $now]));
        return (int) db()->lastInsertId();
    });
}

// a member's own draft removed, or the admins' one
function tele_delete_draft(int $sid, int $id): string
{
    $admin = is_admin();
    $me = tele_owner();
    $n = q("DELETE FROM zs_web_tele_sets WHERE id = ? AND server_id = ? AND state = 'draft' AND " . ($admin ? 'owner IS NULL' : 'owner = UNHEX(?)'),
        $admin ? [$id, $sid] : [$id, $sid, (string) $me])->rowCount();
    if (!$n) throw new CommunityRefusal(404, t('tl_gone'));
    return t('tl_draft_deleted');
}

// A member's request: "this map has teleports" (tele, a proposal optional) or "fix the teleports" (telefix, with
// a proposal and words). A second request of a map is a vote for the open one; every proposal is a row of its own.
// The daily and the open limit count both kinds together (v2.1 #8).
function tele_propose(int $sid, string $map, string $kind, array $set, string $note): string
{
    $viewer = community_ready() ? community_viewer() : null;
    if ($viewer === null) throw new CommunityRefusal(401, t('req_signin'));
    if (!tele_requests_ready()) throw new CommunityRefusal(503, t('community_off'));
    $lim = tele_limits();
    if (!$lim['on']) throw new CommunityRefusal(403, t('req_off'));
    if (!in_array($kind, ['tele', 'telefix'], true)) throw new CommunityRefusal(400, t('failed'));
    $objects = count($set['tunnels']) + count($set['pads']);
    $note = mb_substr(trim(preg_replace('/[[:cntrl:]]+/u', ' ', $note) ?? ''), 0, TELE_NOTE_MAX);
    if ($kind === 'telefix' && ($objects === 0 || $note === '')) throw new CommunityRefusal(422, t('tl_fix_needs'));
    $s = community_settings();
    $target = mb_strtolower($map, 'UTF-8');
    $data = tele_data($set);
    return community_atomic(static function () use ($viewer, $s, $lim, $sid, $map, $kind, $set, $note, $target, $data, $objects): string {
        $now = time();
        $m = community_lock_member($viewer);
        community_blocked($m, 'rate');
        if ($s['min_minutes'] > 0 && community_minutes($viewer['profiles'], $sid) < $s['min_minutes']) {
            throw new CommunityRefusal(403, t('req_need_time', $s['min_minutes']));
        }
        val('SELECT id FROM zs_web_requests WHERE server_id = ? AND open_key = ? FOR UPDATE', [$sid, $kind . ':' . $target]);
        $rejected = row("SELECT decided_at, reason FROM zs_web_requests WHERE server_id = ? AND kind = ? AND target = ? AND state = 'rejected'
            AND decided_at > ? ORDER BY decided_at DESC LIMIT 1", [$sid, $kind, $target, $now - REQUEST_COOLDOWN_DAYS * 86400]);
        if ($rejected !== null) {
            $reason = trim((string) $rejected['reason']);
            throw new CommunityRefusal(409, t('req_cooldown', community_date((int) $rejected['decided_at'] + REQUEST_COOLDOWN_DAYS * 86400, false))
                . ($reason !== '' ? ' ' . t('blocked_reason', $reason) : ''));
        }
        // every request of the member with or without objects is a row (request_id > 0): the limits count them
        $day = (int) val('SELECT COUNT(*) FROM zs_web_tele_sets WHERE owner = UNHEX(?) AND request_id > 0 AND created > ?', [$viewer['owner'], $now - 86400]);
        if ($day >= $lim['day']) throw new CommunityRefusal(429, t('tl_day_limit', $lim['day']), 3600);
        $open = (int) val("SELECT COUNT(*) FROM zs_web_tele_sets WHERE owner = UNHEX(?) AND state = 'proposed'", [$viewer['owner']]);
        if ($open >= $lim['open']) throw new CommunityRefusal(429, t('tl_open_limit', $lim['open']));
        q("INSERT INTO zs_web_requests (server_id, kind, target, name, state, created, open_key) VALUES (?, ?, ?, ?, 'open', ?, ?)
            ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)", [$sid, $kind, $target, mb_substr($map, 0, 120), $now, $kind . ':' . $target]);
        $id = (int) db()->lastInsertId();
        q('INSERT IGNORE INTO zs_web_request_votes (request_id, owner, created) VALUES (?, UNHEX(?), ?)', [$id, $viewer['owner'], $now]);
        q("INSERT INTO zs_web_tele_sets (server_id, map_name, geo_hash, state, based_on, data, game_text, tunnels, pads, owner, admin, request_id, created, note)
            VALUES (?, ?, ?, 'proposed', ?, ?, '', ?, ?, UNHEX(?), '', ?, ?, ?)",
            [$sid, $map, $set['geo'], (int) (tele_published($sid, $map)['id'] ?? 0), $data, count($set['tunnels']), count($set['pads']), $viewer['owner'], $id, $now, $note]);
        return t($objects > 0 ? 'tl_proposed' : 'tl_requested', $map);
    });
}

// The proposals of a request that wait are closed with it (rejected, or superseded: published or withdrawn), or only those
// of one member ($owner, hex) who takes their support back. The rows stay: the daily limit counts them.
function tele_request_closed(int $request, string $state, ?string $owner = null): void
{
    if (!tele_ready() || $request <= 0) return;
    q("UPDATE zs_web_tele_sets SET state = ? WHERE request_id = ? AND state = 'proposed'" . ($owner !== null ? ' AND owner = UNHEX(?)' : ''),
        array_merge([$state === 'rejected' ? 'rejected' : 'superseded', $request], $owner !== null ? [$owner] : []));
}

// The admin publishes a set: a new row, the one before superseded, the decision for the game with the text,
// the open requests of the map closed as approved (their members are told). $basedOn: the published version the editor
// started from (another one meanwhile: a refusal). Optional: the reset of the map's statistics (the climb times and
// runs stay) and its minimum time.
function tele_publish(int $sid, string $map, array $set, int $basedOn, bool $reset, string $minTime): array
{
    if (!is_admin()) throw new CommunityRefusal(403, t('tl_admin_only'));
    if (!tele_game_ready()) throw new CommunityRefusal(503, t('tl_game_old'));
    if (count($set['tunnels']) + count($set['pads']) === 0) throw new CommunityRefusal(422, t('tl_publish_empty'));
    // said before anything is published, not left out after it
    if ($minTime !== '' && !preg_match('/^\d{1,5}(\.\d{1,3})?$/D', $minTime)) throw new CommunityRefusal(422, t('tl_min_bad'));
    $actor = request_actor();
    $data = tele_data($set);
    $result = community_atomic(static function () use ($sid, $map, $set, $basedOn, $actor, $data): array {
        $now = time();
        $current = (int) (val("SELECT MAX(id) FROM zs_web_tele_sets WHERE server_id = ? AND map_name = ? AND state = 'published' FOR UPDATE", [$sid, $map]) ?? 0);
        if ($current !== $basedOn) throw new CommunityRefusal(409, $current > 0 ? t('tl_conflict', $current) : t('tl_conflict_off'));
        q("INSERT INTO zs_web_tele_sets (server_id, map_name, geo_hash, state, based_on, data, game_text, tunnels, pads, owner, admin, created, published)
            VALUES (?, ?, ?, 'published', ?, ?, '', ?, ?, NULL, ?, ?, ?)",
            [$sid, $map, $set['geo'], $current, $data, count($set['tunnels']), count($set['pads']), admin_name(), $now, $now]);
        $id = (int) db()->lastInsertId();
        $text = tele_game_text($set, $id, $set['geo']);
        if (strlen($text) > TELE_MAX_BYTES) throw new CommunityRefusal(413, t('tl_err_size'));
        q('UPDATE zs_web_tele_sets SET game_text = ? WHERE id = ?', [$text, $id]);
        q("UPDATE zs_web_tele_sets SET state = 'superseded' WHERE server_id = ? AND map_name = ? AND state = 'published' AND id <> ?", [$sid, $map, $id]);
        q("INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value, payload) VALUES (?, 0, 'tele_set', NULL, ?, ?, ?, ?)",
            [$sid, mb_substr(admin_name(), 0, 64), $map, (string) $id, $text]);
        // the requests of the map are done: their members hear of it, their proposals are closed with them
        if (tele_requests_ready()) {
            foreach (rows("SELECT id FROM zs_web_requests WHERE server_id = ? AND kind IN ('tele', 'telefix') AND target = ? AND state = 'open'",
                [$sid, mb_strtolower($map, 'UTF-8')]) as $r) tele_request_closed((int) $r['id'], 'superseded');
            requests_close_for($sid, 'tele', $map, $actor, 'tele' . $id, 'ok');
            requests_close_for($sid, 'telefix', $map, $actor, 'tele' . $id, 'ok');
        }
        return ['id' => $id];
    });
    $notes = [t('tl_published', $result['id'], $map)];
    // the statistics of the map from now on (the operation mapreset; it leaves the climb times and runs), when the admin asked
    if ($reset) {
        $name = map_reset_ready() ? val('SELECT name FROM zs_maps WHERE server_id = ? AND name = ? LIMIT 1', [$sid, $map]) : null;
        if (!is_string($name) || $name === '') $notes[] = t('map_reset_no_stats');
        elseif (map_reset_waiting(map_reset_last($sid, $name))) $notes[] = t('map_reset_already');
        elseif (($open = server_op_open($sid)) !== null) $notes[] = t('op_busy', t('op_name_' . $open['action']));
        else {
            q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, 0, ?, NULL, ?, ?, NULL)',
                [$sid, 'mapreset', admin_name(), $name]);
            $notes[] = t('map_reset_sent', registered_servers()[$sid]['name'] ?? '', $name);
        }
    }
    // the minimum time of the map (the decision mintime of Admin → Maps), when it changed (a map of Climb only)
    if ($minTime !== '' && climb_map_kind($sid, $map) !== null) {
        $old = (int) (val('SELECT min_ticks FROM zs_climb_maps WHERE server_id = ? AND map_name = ?', [$sid, $map]) ?? -1);
        if ((int) round((float) $minTime * 60) !== $old) {
            q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, 0, ?, NULL, ?, ?, ?)',
                [$sid, 'mintime', admin_name(), $map, $minTime]);
            $notes[] = t('tl_mintime_sent', $minTime);
        }
    }
    return ['id' => $result['id'], 'message' => implode(' ', $notes)];
}

// the admin switches the map's objects off: the published version is superseded, the game drops them (tele_off)
function tele_switch_off(int $sid, string $map): string
{
    if (!is_admin()) throw new CommunityRefusal(403, t('tl_admin_only'));
    if (!tele_game_ready()) throw new CommunityRefusal(503, t('tl_game_old'));
    return community_atomic(static function () use ($sid, $map): string {
        $n = q("UPDATE zs_web_tele_sets SET state = 'superseded' WHERE server_id = ? AND map_name = ? AND state = 'published'", [$sid, $map])->rowCount();
        if (!$n) throw new CommunityRefusal(409, t('tl_none_published'));
        q("INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value, payload) VALUES (?, 0, 'tele_off', NULL, ?, ?, '', NULL)",
            [$sid, mb_substr(admin_name(), 0, 64), $map]);
        return t('tl_switched_off', $map);
    });
}

// the admin rejects a proposal: its request with every proposal of it (the members are told, as of any request)
function tele_reject(int $id, string $reason): string
{
    if (!is_admin()) throw new CommunityRefusal(403, t('tl_admin_only'));
    $r = tele_row($id);
    if ($r === null || $r['state'] !== 'proposed' || (int) $r['request_id'] <= 0) throw new CommunityRefusal(404, t('tl_gone'));
    return request_decide((int) $r['request_id'], false, $reason, request_actor());
}

// ---------------- Admin → Server data ----------------

// What became of the teleports and launch pads since the library started (the key "tele" of the server's data,
// zs_engine_tele.inc): the events, the ones the game confirmed and in how many ticks, the rollbacks the server saw,
// the retries, the ones never confirmed and the ones broken off; then the last days
function tele_admin_card(int $sid): string
{
    if (!tele_server_on($sid)) return '';
    $t = server_json()['tele'] ?? null;
    if (!is_array($t)) return '';
    $tiles = static function (array $c): string {
        $ok = (int) ($c['confirmed'] ?? 0);
        return stat_tiles([t('tl_data_events') => fmt_num((int) ($c['events'] ?? 0)), t('tl_data_confirmed') => fmt_num($ok),
            t('tl_data_avg') => $ok > 0 ? number_format((int) ($c['confirm_sum'] ?? 0) / $ok, 1) : '–', t('tl_data_max') => fmt_num((int) ($c['confirm_max'] ?? 0)),
            t('tl_data_rollbacks') => fmt_num((int) ($c['rollbacks'] ?? 0)), t('tl_data_retries') => fmt_num((int) ($c['retries'] ?? 0)),
            t('tl_data_unconfirmed') => fmt_num((int) ($c['unconfirmed'] ?? 0)), t('tl_data_aborted') => fmt_num((int) ($c['aborted'] ?? 0))]);
    };
    $html = '<section class="card tele-data" id="tele-data"><h2>' . site_icon('tele') . h(t('tl_data_title')) . '</h2><p class="dim small">'
        . h(t('tl_data_since', (string) ($t['since'] ?? '–'))) . '</p>';
    foreach (['tunnels' => 'tl_data_tunnels', 'pads' => 'tl_data_pads'] as $key => $label) {
        $html .= '<h3>' . h(t($label)) . '</h3>' . $tiles(is_array($t[$key] ?? null) ? $t[$key] : []);
    }
    $days = array_slice(array_reverse(array_values(array_filter(is_array($t['days'] ?? null) ? $t['days'] : [], 'is_array'))), 0, 7);
    if ($days) {
        $cell = static fn($c): string => '<td class="r">' . fmt_num((int) ($c['events'] ?? 0)) . ' <span class="dim">/ ' . fmt_num((int) ($c['confirmed'] ?? 0)) . '</span></td>';
        $html .= '<div class="scroll"><table class="list compact"><thead><tr><th>' . h(t('date')) . '</th><th class="r">' . h(t('tl_data_tunnels')) . '</th><th class="r">'
            . h(t('tl_data_pads')) . '</th></tr></thead><tbody>';
        foreach ($days as $d) $html .= '<tr><td>' . h((string) ($d['day'] ?? '')) . '</td>' . $cell($d['tunnels'] ?? []) . $cell($d['pads'] ?? []) . '</tr>';
        $html .= '</tbody></table></div><p class="dim small">' . h(t('tl_data_days_hint')) . '</p>';
    }
    return $html . '</section>';
}

// ---------------- the button of a map's page ----------------

// The editor's button among the tools of a map's title (a map the viewer shows; any map of the server, tele_map_name):
// "Edit teleports" for an admin, "Propose teleports" or "Propose a fix" for a member. The editor (assets/tele-editor.js)
// gets its words and addresses here, and the key of the copy it keeps in the browser (the work survives a reload).
function tele_map_button(int $sid, string $map): string
{
    $label = tele_button_label($sid, $map);
    if ($label === '') return '';
    $admin = is_admin();
    $map = (string) tele_map_name($sid, $map);
    return '<button type="button" class="btn small tele-open" data-tele-edit data-tele-js="' . h(asset('tele-editor.js')) . '" data-tele-api="'
        . h(url(['s' => $sid, 'p' => 'tele', 'map' => $map])) . '" data-tele-map="' . h($map) . '" data-tele-key="' . h('zs-tele:' . $sid . ':' . mb_strtolower($map, 'UTF-8'))
        . '" data-tele-max="' . TELE_MAX_BYTES . '" data-csrf="' . h(csrf_token()) . '" data-tele-role="'
        . ($admin ? 'admin' : 'member') . '"' . ($admin && get_int('tele') > 0 ? ' data-tele-request="' . get_int('tele') . '"' : '')
        // opened from the window of the map (lib/map_change.php)
        . (get_str('tele', 4) === 'edit' ? ' data-tele-start' : '')
        . ' data-tele-labels="' . h(json_encode(tele_editor_labels($sid), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) . '">'
        . site_icon('tele') . h($label) . '</button>';
}

// what that button says to this viewer; '' for whoever has no editor of the map
function tele_button_label(int $sid, string $map): string
{
    if (all_servers_view() || !tele_server_on($sid)) return '';
    $admin = is_admin();
    if (!$admin && !(community_ready() && community_viewer() !== null && tele_requests_ready() && tele_limits()['on'])) return '';
    $map = tele_map_name($sid, $map);
    if ($map === null) return '';
    return t($admin ? 'tl_edit' : (tele_published($sid, $map) === null ? 'tl_propose' : 'tl_propose_fix'));
}

// the words of the editor (lang_teleports.php)
function tele_editor_labels(int $sid): array
{
    $keys = ['title', 'close', 'add_tunnel', 'add_pad', 'shape', 'shape_new', 'sh_circle', 'sh_square', 'sh_rect', 'sh_poly', 'undo', 'redo', 'grid', 'grid_off', 'magnet',
        'objects', 'none', 'loading', 'load_failed', 'retry', 'open_failed', 'tunnel', 'pad', 'boost', 'way', 'way1', 'way2', 'trigger', 'trig_auto', 'trig_key', 'flag', 'flag_any', 'flag_noflag', 'flag_flag',
        'speed', 'speed_hint', 'arm', 'arm_hint', 'color', 'mode', 'mode_set', 'mode_mul', 'angle', 'power', 'mul', 'mul_hint', 'exit', 'entry', 'entry2', 'exit2',
        'x', 'y', 'w', 'h', 'r', 'turn', 'pts', 'pts_hint', 'duplicate', 'delete', 'delete_q', 'way_off_q', 'save', 'propose', 'publish', 'switch_off', 'switch_off_q',
        'why_errors', 'why_empty', 'why_server', 'history', 'load', 'load_q', 'reject', 'reject_reason', 'del_draft', 'st_draft', 'st_proposed', 'st_published', 'st_superseded', 'st_rejected',
        'kind', 'kind_tele', 'kind_telefix', 'note', 'note_hint', 'send', 'cancel', 'pub_title', 'pub_added', 'pub_changed', 'pub_removed', 'pub_same',
        'pub_reset', 'pub_reset_hint', 'pub_min', 'pub_min_hint', 'pub_go', 'geo_bar', 'published_n', 'published_none', 'note_is', 'reason_is', 'errors', 'warnings',
        'w_wall', 'w_loop', 'w_pad_wall', 'w_thin', 'i_centroid', 'e_meet', 'e_outside', 'e_count', 'e_poly', 'e_p_two', 'tip_key',
        'tip_arm', 'busy', 'failed', 'loaded', 'from_proposal', 'help', 'unsaved_q', 'empty_q', 'by',
        'col_red', 'col_teal', 'col_yellow', 'col_green', 'col_purple', 'col_pink', 'col_sky', 'col_orange', 'col_silver', 'col_coral', 'col_lime',
        'col_blue', 'col_custom', 'add_tunnel_short', 'add_pad_short', 'add_boost', 'add_boost_short', 'mode_boost', 'boost_x', 'boost_y', 'boost_hint', 'boost_dx', 'boost_dy',
        'dir_any', 'dir_left', 'dir_right', 'dir_up', 'dir_down', 'fold', 'unfold', 'restored', 'discard', 'restored_newer', 'other_work', 'draft_waits',
        'prop_by', 'prop_nth', 'prop_next', 'pub_others', 'rej_others'];
    $out = [];
    foreach ($keys as $k) $out[$k] = t('tle_' . $k);
    // the key of the "key" objects by its name, when the game server said which one it is
    $key = game_setting_value($sid, 'Climb.TeleKey');
    if (in_array($key, ['throw', 'changeweapon', 'flagthrow'], true)) $out['trig_key'] = t('tle_trig_key_' . $key);
    $out['limitsLine'] = t('tle_limits_line', tele_limits()['day'], tele_limits()['open'], tele_limits()['drafts']);
    return $out;
}
