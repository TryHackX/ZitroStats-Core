<?php
// The pictures of the maps: a map drawn small from its file (maps/<map>.pms) as the game draws it - the
// background's gradient, the polygons behind the soldiers, the sceneries of the two levels around the
// soldiers, the polygons before them, the sceneries before the polygons. A polygon has its vertex colours
// times its texture's, the texture taken at the size the polygon is drawn at (a big polygon is cut into
// smaller ones: it keeps its shading and the patches of the texture). Drawn bigger and made smaller (smooth
// sides), made once for a map, a width and the map file, and kept in data_dir/thumbs.
declare(strict_types=1);

const THUMB_WIDTHS = [96, 160, 320, 640];
const THUMB_RATIO = 0.75;    // height / width (4:3): the map fits inside, its background fills the rest
const THUMB_VERSION = 3;     // a new way of drawing makes new pictures

// the folder of the pictures: data_dir of config.php, else data/ beside the pages (closed to the browser),
// else the system's temporary folder; '' when none can be written
function thumb_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $list = [];
    $cfg = (string) cfg('data_dir', '');
    if ($cfg !== '' && is_dir($cfg)) {
        $list[] = $cfg;
    }
    $list[] = ZS_ROOT . '/data';
    $list[] = sys_get_temp_dir() . '/zsweb_' . substr(hash('sha256', ZS_ROOT), 0, 12);
    foreach ($list as $d) {
        $d = rtrim(str_replace('\\', '/', $d), '/') . '/thumbs';
        if ((is_dir($d) || @mkdir($d, 0775, true)) && is_writable($d)) {
            return $dir = $d;
        }
    }
    return $dir = '';
}

function thumb_width(int $w): int
{
    foreach (THUMB_WIDTHS as $x) {
        if ($w <= $x) {
            return $x;
        }
    }
    return THUMB_WIDTHS[count(THUMB_WIDTHS) - 1];
}

// the map's file, the key of its pictures and the server whose file it is (its textures and sceneries draw it), null
// without the file
function thumb_source(string $map, ?int $origin = null): ?array
{
    if ($map === '' || !asset_name_ok($map . '.pms')) {
        return null;
    }
    $file = asset_find('pms', $map . '.pms', $origin);
    if ($file === null) {
        return null;
    }
    return [$file, thumb_key(basename($file), (int) @filesize($file), (int) @filemtime($file), thumb_scope($origin)), $origin ?? server_id()];
}

// the key of the pictures of a map file: its name, size and time, not its folder (the same file in the
// folders of two servers has one picture), and the folders of the textures and sceneries it is drawn with ($scope)
function thumb_key(string $fileName, int $size, int $mtime, string $scope = ''): string
{
    return substr(md5(strtolower($fileName) . '|' . $mtime . '|' . $size . '|' . THUMB_VERSION . ($scope !== '' ? '|' . $scope : '')), 0, 10);
}

// the textures and sceneries of a server, as a part of the key of its pictures. '' for the first
// server and for every server with its folders (the keys of before, one picture for all of them); a server with
// folders of its own has pictures of its own, drawn with them (a map file of one name, size and time drew the
// textures of whichever server asked first). A texture changed in place keeps its picture until the map file changes.
function thumb_scope(?int $origin = null): string
{
    static $memo = [];
    $sid = $origin ?? server_id();
    if (!isset($memo[$sid])) {
        $first = (int) array_key_first(cfg('servers', []));
        $dirs = static fn(int $s): array => [asset_dirs('texture', $s), asset_dirs('scenery', $s)];
        $own = $dirs($sid);
        $memo[$sid] = $sid === $first || $own === $dirs($first) ? '' : substr(md5(json_encode($own)), 0, 8);
    }
    return $memo[$sid];
}

// the keys of the map's file on every server: a picture of any of them stays
function thumb_live_keys(string $map): array
{
    $keys = [];
    foreach (array_merge([null], array_keys(registered_servers())) as $sid) {
        $src = thumb_source($map, $sid === null ? null : (int) $sid);
        if ($src !== null) $keys[$src[1]] = true;
    }
    return $keys;
}

// the address of a map's picture ('' without the map's file, or when drawing it failed today); the key goes
// along: the browser keeps it
function thumb_url(string $map, int $w = 160, ?int $origin = null): string
{
    return thumb_urls($map, [$w], $origin)[$w] ?? '';
}

// the addresses of a map's picture in several widths with one look for its file: [width => address], []
// where thumb_url gives ''
function thumb_urls(string $map, array $widths, ?int $origin = null): array
{
    $src = thumb_source($map, $origin);
    if ($src === null || thumb_failed($map, $src)) return [];
    $scope = $origin === null ? [] : ['s'=>$origin];
    $out = [];
    foreach ($widths as $w) $out[(int) $w] = url($scope + ['p' => 'api', 'f' => 'thumb', 'map' => $map, 'w' => thumb_width((int) $w), 'v' => $src[1]]);
    return $out;
}

// the start of the names of a map's files in the folder of the pictures
function thumb_base(string $map): string
{
    return substr((string) preg_replace('/[^A-Za-z0-9_]+/', '_', $map), 0, 60) . '-' . substr(md5(strtolower($map)), 0, 6);
}

// the mark of a drawing of this map's file that failed or died (memory, time): no new try for a day
function thumb_fail_mark(string $dir, string $map, array $src): string
{
    return $dir . '/' . thumb_base($map) . '-' . $src[1] . '.fail';
}

function thumb_failed(string $map, array $src): bool
{
    $dir = thumb_dir();
    if ($dir === '') return false;
    $mark = thumb_fail_mark($dir, $map, $src);
    return is_file($mark) && time() - (int) @filemtime($mark) < 86400;
}

// one of $slots numbered locks of $name in $dir, tried for $wait seconds (null: all stay taken): at most
// $slots heavy drawings at once. The lock goes with fclose() or the end of the request.
function work_slot(string $dir, string $name, int $slots, float $wait)
{
    $until = microtime(true) + $wait;
    do {
        for ($i = 0; $i < $slots; $i++) {
            $h = @fopen($dir . '/.' . $name . '-' . $i . '.lock', 'c');
            if ($h && flock($h, LOCK_EX | LOCK_NB)) return $h;
            if ($h) fclose($h);
        }
        if (microtime(true) >= $until) break;
        usleep(100000);
    } while (true);
    return null;
}

// the <img> of a map's picture ('' without one); $size: xs (in a line of a table, 44 px: the 96 px file is
// enough for a sharp picture on a phone), sm, md (a card), lg (the picture at the top of a map: not lazy)
function map_thumb(string $map, string $size = 'sm', ?int $origin = null): string
{
    $w = ['xs' => 96, 'sm' => 160, 'md' => 320, 'lg' => 640][$size] ?? 160;
    $u = thumb_url($map, $w, $origin);
    if ($u === '') {
        return '';
    }
    return '<img class="thumb ' . h($size) . '" src="' . h($u) . '" width="' . $w . '" height="' . (int) round($w * THUMB_RATIO)
        . '" alt=""' . ($size === 'lg' ? '' : ' loading="lazy"') . ' decoding="async">';
}

// $tools: the dialog of the preview shows the map's heart, rating, download and rotation buttons on top
// (pages/maptools.php); not on the map's own page, which has them already, nor for a private package
function map_preview_link(string $name, int $sid, string $content, ?string $review = null, bool $rotation = false, bool $tools = true): string
{
    if ($content === '') return '';
    $params = ['p'=>'preview','s'=>$sid,'map'=>$name];
    if ($review !== null) $params['review'] = $review;
    if ($rotation) $params['rotation'] = 1;
    $toolsUrl = $tools && $review === null ? url(['s'=>$sid,'p'=>'maptools','map'=>$name]) : '';
    return map_preview_anchor($name, url($params), $content, false, $toolsUrl);
}

function map_preview_anchor(string $name, string $href, string $content, bool $image = false, string $tools = ''): string
{
    $label = rot_label('Enlarge map', 'Powiększ mapę');
    return '<a class="map-preview-link" href="'.h($href).'" data-map-preview="'.h($name).'"'.($image ? ' data-preview-image' : '').' data-close="'.h(rot_label('Close','Zamknij')).'"'
        .($tools !== '' ? ' data-map-tools="'.h($tools).'"' : '')
        .' aria-haspopup="dialog" aria-label="'.h($label.' · '.$name).'">'.$content.'</a>';
}

function map_thumb_preview(string $map, string $size = 'xs', ?int $origin = null): string
{
    $sid = $origin ?? server_id();
    return map_preview_link($map, $sid, map_thumb($map, $size, $sid));
}

// Keep the preview and the statistics page as independent keyboard and touch targets. $heart: the heart of a
// signed-in player (the tables of runs and records; a guest gets none there, the pages of maps show him the
// link to the sign-in); $tail: more marks (the mode). In a table the heart and the marks stand at the right
// end of the cell, one under another from row to row (style.css). $link false: the name without the link
// of a map with no statistics (as the map rotation and "All maps" show such a map).
function map_cell(string $map, string $size = 'xs', ?int $origin = null, ?string $mode = null, bool $heart = true, string $tail = '', bool $link = true, string $after = ''): string
{
    $sid = $origin ?? server_id();
    $href = url(['s'=>$sid,'p'=>'map','map'=>$map,'mode'=>$mode]);
    $end = ($heart ? community_list_heart($sid, $map, null, '', true, false) : '').$after;
    $name = $link ? '<a href="'.h($href).'">'.h($map).'</a>' : '<span class="mapname-text">'.h($map).'</span>';
    // the heart and what follows the name ($after: the "+" of a list) right after the name; the marks ($tail: the
    // mode of a run) keep their place at the end of the cell, one under another down the table
    return '<span class="mapname">'.map_thumb_preview($map,$size,$sid).$name
        .($end !== '' ? '<span class="mapname-tail">'.$end.'</span>' : '')
        .($tail !== '' ? '<span class="mapname-marks">'.$tail.'</span>' : '').'</span>';
}

// the file of a map's picture, drawn when it is not there yet; null when the map cannot be drawn, or not
// now ($busy: the map or both drawing slots are taken, a later try may get it). $src: thumb_source()
function thumb_file(string $map, int $w, array $src, ?bool &$busy = null): ?string
{
    $busy = false;
    $dir = thumb_dir();
    if ($dir === '') {
        return null;
    }
    $base = thumb_base($map);
    $ext = function_exists('imagewebp') ? 'webp' : 'png';
    $file = $dir . '/' . $base . '-' . $src[1] . '-' . $w . '.' . $ext;
    if (is_file($file)) {
        return $file;
    }
    // one drawing of a map at a time (the others get no picture now instead of waiting), at most two
    // drawings at once, and a map whose drawing failed or died is not drawn again for a day. The lock comes first: a
    // map that is being drawn bears the mark of a failed one until its picture is there
    $one = @fopen($dir . '/.' . $base . '.lock', 'c');
    if (!$one || !flock($one, LOCK_EX | LOCK_NB)) {
        if ($one) fclose($one);
        // on Windows a lock that is being deleted cannot be opened for a moment
        $busy = $one !== false || is_writable($dir);
        return null;
    }
    $slot = null;
    try {
        if (is_file($file)) return $file;
        if (thumb_failed($map, $src)) return null;
        $slot = work_slot($dir, 'draw', 2, 3.0);
        if ($slot === null) {
            $busy = true;
            return null;
        }
        $mark = thumb_fail_mark($dir, $map, $src);
        @touch($mark);
        @set_time_limit(90);
        $im = thumb_draw($src[0], $w, $src[2] ?? null);
        if ($im === null) {
            return null;
        }
        $tmp = $file . '.' . getmypid() . '.tmp';
        $ok = $ext === 'webp' ? imagewebp($im, $tmp, 88) : imagepng($im, $tmp, 9);
        if (!$ok || !@rename($tmp, $file)) {
            @unlink($tmp);
            return is_file($file) ? $file : null;
        }
        @unlink($mark);
    } finally {
        if ($slot) fclose($slot);
        // the map's lock goes with its drawing (a folder of 16 000 maps would keep 16 000 empty files): one
        // that opened it meanwhile may draw the map once more, nothing worse
        @unlink($dir . '/.' . $base . '.lock');
        fclose($one);
    }
    // the pictures of the map's files before this one go (not the one of a file another server still has)
    $re = '/^' . preg_quote($base, '/') . '-([0-9a-f]{10})-' . $w . '\.(webp|png)$/';
    $live = null;
    foreach ((array) glob($dir . '/' . $base . '-*-' . $w . '.*') as $old) {
        if ($old !== $file && preg_match($re, basename((string) $old), $m)) {
            $live ??= thumb_live_keys($map) + [$src[1] => true];
            if (!isset($live[$m[1]])) @unlink((string) $old);
        }
    }
    return $file;
}

// ---------------- the map file ----------------

// the parts of a map file a picture needs (the layout replay.js reads: Soldat Map Studio's pmsParser)
function pms_read(string $file): array
{
    // no more than a map file may have (PMS_MAX_BYTES of lib/pms.php, as pms_details): the size
    // is asked first, and the read stops past it (a file that grew meanwhile)
    $max = defined('PMS_MAX_BYTES') ? PMS_MAX_BYTES : 8388608;
    $size = @filesize($file);
    if ($size === false || $size > $max) {
        throw new RuntimeException('bad map file');
    }
    $b = (string) @file_get_contents($file, false, null, 0, $max + 1);
    $n = strlen($b);
    if ($n > $max) {
        throw new RuntimeException('bad map file');
    }
    if ($n < 100) {
        throw new RuntimeException('short map file');
    }
    $str = function (int $at, int $max) use ($b, $n): string {
        if ($at + 1 + $max > $n) {
            throw new RuntimeException('short map file');
        }
        $s = substr($b, $at + 1, min(ord($b[$at]), $max));
        $z = strpos($s, "\0");
        return $z === false ? $s : substr($s, 0, $z);
    };
    $i32 = function (int $at) use ($b, $n): int {
        if ($at + 4 > $n) {
            throw new RuntimeException('short map file');
        }
        $v = unpack('V', $b, $at)[1];
        return $v > 0x7fffffff ? $v - 0x100000000 : $v;
    };
    $rgb = function (int $at) use ($b): array {
        return [ord($b[$at + 2]), ord($b[$at + 1]), ord($b[$at])];
    };
    // the header: version, name (1 + 38), texture (1 + 24), the background's two colours, the jets, the
    // counts of the kits, the weather, the steps, the random number
    $m = ['texture' => $str(43, 24), 'bgTop' => $rgb(68), 'bgBottom' => $rgb(72), 'polys' => [], 'props' => [], 'scenery' => []];
    $p = 88;
    $count = $i32($p);
    $p += 4;
    if ($count < 0 || $count > 100000 || $p + $count * 121 > $n) {
        throw new RuntimeException('bad polygon count');
    }
    // a polygon: 3 vertices (x, y, z, rhw, colour b g r a, u, v), 3 normals (x, y, z), its type
    for ($i = 0; $i < $count; $i++, $p += 121) {
        $m['polys'][] = unpack('g2a/x8/C4ca/g2ta/g2b/x8/C4cb/g2tb/g2c/x8/C4cc/g2tc/x36/Ct', $b, $p);
    }
    $m['secDiv'] = $i32($p);
    $num = $i32($p + 4);
    $p += 8;
    if ($num < 0 || $num > 200) {
        throw new RuntimeException('bad sectors');
    }
    for ($i = 0, $e = (2 * $num + 1) ** 2; $i < $e; $i++) {
        if ($p + 2 > $n) {
            throw new RuntimeException('short map file');
        }
        $p += 2 + 2 * (ord($b[$p]) | (ord($b[$p + 1]) << 8));
    }
    // where the sceneries stand (44 bytes each), then the list of their pictures (55 bytes each)
    $props = $i32($p);
    $p += 4;
    if ($props < 0 || $props > 50000 || $p + $props * 44 > $n) {
        throw new RuntimeException('bad scenery count');
    }
    for ($i = 0; $i < $props; $i++, $p += 44) {
        $m['props'][] = unpack('Con/x/vstyle/Vw/Vh/gx/gy/gr/gsx/gsy/Ca/x3/Ccb/Ccg/Ccr/x/Clevel', $b, $p);
    }
    $scen = $i32($p);
    $p += 4;
    if ($scen >= 0 && $scen <= 50000 && $p + $scen * 55 <= $n) {
        for ($i = 0; $i < $scen; $i++, $p += 55) {
            $m['scenery'][] = $str($p, 50);
        }
    }
    return $m;
}

// ---------------- drawing ----------------

// an image of GD, not the false of a call that failed
function thumb_img($im): bool
{
    return $im instanceof \GdImage;
}

// a picture of the game's folders as a true-colour image with its see-through parts (null when unreadable)
function thumb_load(string $file)
{
    $fn = ['png' => 'imagecreatefrompng', 'bmp' => 'imagecreatefrombmp', 'jpg' => 'imagecreatefromjpeg', 'jpeg' => 'imagecreatefromjpeg',
        'gif' => 'imagecreatefromgif'][strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? '';
    if ($fn === '' || !function_exists($fn)) {
        return null;
    }
    $im = @$fn($file);
    if (!thumb_img($im)) {
        return null;
    }
    if (!imageistruecolor($im)) {
        imagepalettetotruecolor($im);
    }
    imagealphablending($im, false);
    imagesavealpha($im, true);
    return $im;
}

// the map's texture made small: [n => [[r, g, b, a] of every texel of an n x n picture], 'max' => n]
function thumb_texture(string $name, ?int $origin = null): ?array
{
    $file = $name !== '' ? asset_find('texture', $name, $origin) : null;
    $img = $file !== null ? thumb_load($file) : null;
    if ($img === null) {
        return null;
    }
    $tw = imagesx($img);
    $th = imagesy($img);
    $out = ['max' => 1];
    for ($n = 1; $n <= 64 && ($n === 1 || $n <= max($tw, $th)); $n *= 2) {
        $mip = imagecreatetruecolor($n, $n);
        imagealphablending($mip, false);
        imagesavealpha($mip, true);
        imagecopyresampled($mip, $img, 0, 0, 0, 0, $n, $n, $tw, $th);
        $px = [];
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $c = imagecolorat($mip, $x, $y);
                $px[] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255, 255 - (int) round((($c >> 24) & 127) * 255 / 127)];
            }
        }
        $out[$n] = $px;
        $out['max'] = $n;
    }
    return $out;
}

// a polygon (or a part of one): [x, y, u, v, r, g, b, a] of its corners in the picture's pixels. A big
// one of a solid polygon is cut in four (its corners' colours and the texture vary across it); a polygon
// one sees through stays whole (its parts would overlap at their sides)
function thumb_tri($im, array $a, array $b, array $c, ?array $tex, int $depth, bool $solid, float $lim): void
{
    $e = max(abs($a[0] - $b[0]) + abs($a[1] - $b[1]), abs($b[0] - $c[0]) + abs($b[1] - $c[1]), abs($c[0] - $a[0]) + abs($c[1] - $a[1]));
    if ($solid && $depth < 6 && $e > $lim) {
        $ab = thumb_mid($a, $b);
        $bc = thumb_mid($b, $c);
        $ca = thumb_mid($c, $a);
        thumb_tri($im, $a, $ab, $ca, $tex, $depth + 1, true, $lim);
        thumb_tri($im, $ab, $b, $bc, $tex, $depth + 1, true, $lim);
        thumb_tri($im, $ca, $bc, $c, $tex, $depth + 1, true, $lim);
        thumb_tri($im, $ab, $bc, $ca, $tex, $depth + 1, true, $lim);
        return;
    }
    $r = ($a[4] + $b[4] + $c[4]) / 3;
    $g = ($a[5] + $b[5] + $c[5]) / 3;
    $bl = ($a[6] + $b[6] + $c[6]) / 3;
    $al = ($a[7] + $b[7] + $c[7]) / 3;
    if ($tex !== null) {
        // the texel at the middle, from the small texture of the size the part covers
        $f = max(max($a[2], $b[2], $c[2]) - min($a[2], $b[2], $c[2]), max($a[3], $b[3], $c[3]) - min($a[3], $b[3], $c[3]));
        $n = $f > 0 ? 1 << max(0, min(6, (int) floor(log(1 / $f, 2)))) : 64;
        $n = min($n, $tex['max']);
        $u = ($a[2] + $b[2] + $c[2]) / 3;
        $v = ($a[3] + $b[3] + $c[3]) / 3;
        $x = min($n - 1, (int) (($u - floor($u)) * $n));
        $y = min($n - 1, (int) (($v - floor($v)) * $n));
        $t = $tex[$n][$y * $n + $x];
        $r = $r * $t[0] / 255;
        $g = $g * $t[1] / 255;
        $bl = $bl * $t[2] / 255;
        $al = $al * $t[3] / 255;
    }
    $ga = 127 - (int) round($al * 127 / 255);
    if ($ga >= 127) {
        return;
    }
    $col = ($ga << 24) | (min(255, (int) round($r)) << 16) | (min(255, (int) round($g)) << 8) | min(255, (int) round($bl));
    imagefilledpolygon($im, [(int) round($a[0]), (int) round($a[1]), (int) round($b[0]), (int) round($b[1]), (int) round($c[0]),
        (int) round($c[1])], $col);
}

function thumb_mid(array $p, array $q): array
{
    return [($p[0] + $q[0]) / 2, ($p[1] + $q[1]) / 2, ($p[2] + $q[2]) / 2, ($p[3] + $q[3]) / 2, ($p[4] + $q[4]) / 2,
        ($p[5] + $q[5]) / 2, ($p[6] + $q[6]) / 2, ($p[7] + $q[7]) / 2];
}

// a scenery's picture, pure green see-through as the game makes it; made smaller first (keeping every
// pixel's colour) when it is drawn much smaller than it is. Kept for the picture being drawn
function thumb_scenery(string $name, float $px, array &$cache, ?int $origin = null)
{
    if (array_key_exists($name, $cache)) {
        return $cache[$name];
    }
    $file = asset_find('scenery', $name, $origin);
    $im = $file !== null ? thumb_load($file) : null;
    if ($im !== null) {
        $w = imagesx($im);
        $h = imagesy($im);
        $want = (int) ceil($px * 2) + 2;
        if ($want < max($w, $h)) {
            $f = $want / max($w, $h);
            $small = imagescale($im, max(1, (int) round($w * $f)), max(1, (int) round($h * $f)), IMG_NEAREST_NEIGHBOUR);
            if (thumb_img($small)) {
                $im = $small;
                imagealphablending($im, false);
                imagesavealpha($im, true);
                $w = imagesx($im);
                $h = imagesy($im);
            }
        }
        $clear = imagecolorallocatealpha($im, 0, 0, 0, 127);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ((imagecolorat($im, $x, $y) & 0xffffff) === 0x00ff00) {
                    imagesetpixel($im, $x, $y, $clear);
                }
            }
        }
    }
    return $cache[$name] = $im;
}

// a scenery where the map puts it: its picture stretched to its size and scale (mirrored by a scale below
// zero), coloured, as see-through as the map says, turned; its quad is Soldat Map Studio's computePropCorners
function thumb_prop($canvas, $src, array $p, float $k, float $ox, float $oy): void
{
    $sx = is_finite($p['sx']) ? $p['sx'] : 1.0;
    $sy = is_finite($p['sy']) ? $p['sy'] : 1.0;
    $rot = is_finite($p['r']) ? $p['r'] : 0.0;
    $pw = (float) $p['w'];
    $ph = (float) $p['h'];
    $dw = abs($pw * $sx) * $k;
    $dh = abs($ph * $sy) * $k;
    if ($dw < 0.6 || $dh < 0.6 || $dw > 8000 || $dh > 8000 || (int) $p['a'] === 0) {
        return;
    }
    $iw = max(1, (int) round($dw));
    $ih = max(1, (int) round($dh));
    $im = imagecreatetruecolor($iw, $ih);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefilledrectangle($im, 0, 0, $iw - 1, $ih - 1, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagecopyresampled($im, $src, 0, 0, 0, 0, $iw, $ih, imagesx($src), imagesy($src));
    if ($sx < 0) {
        imageflip($im, IMG_FLIP_HORIZONTAL);
    }
    if ($sy < 0) {
        imageflip($im, IMG_FLIP_VERTICAL);
    }
    $cr = (int) $p['cr'];
    $cg = (int) $p['cg'];
    $cb = (int) $p['cb'];
    $ca = (int) $p['a'];
    if ($cr < 255 || $cg < 255 || $cb < 255 || $ca < 255) {
        for ($y = 0; $y < $ih; $y++) {
            for ($x = 0; $x < $iw; $x++) {
                $c = imagecolorat($im, $x, $y);
                $a = ($c >> 24) & 127;
                if ($a === 127) {
                    continue;
                }
                $na = 127 - (int) round((127 - $a) * $ca / 255);
                imagesetpixel($im, $x, $y, ($na << 24) | (intdiv((($c >> 16) & 255) * $cr, 255) << 16)
                    | (intdiv((($c >> 8) & 255) * $cg, 255) << 8) | intdiv(($c & 255) * $cb, 255));
            }
        }
    }
    $deg = rad2deg($rot);
    if (abs($deg) > 0.05) {
        // GD cannot turn a picture a pixel or two thin: a see-through border around it first (same middle)
        if ($iw < 3 || $ih < 3) {
            $px = $iw < 3 ? 2 : 0;
            $py = $ih < 3 ? 2 : 0;
            $pad = imagecreatetruecolor($iw + 2 * $px, $ih + 2 * $py);
            imagealphablending($pad, false);
            imagesavealpha($pad, true);
            imagefilledrectangle($pad, 0, 0, $iw + 2 * $px - 1, $ih + 2 * $py - 1, imagecolorallocatealpha($pad, 0, 0, 0, 127));
            imagecopy($pad, $im, $px, $py, 0, 0, $iw, $ih);
            $im = $pad;
        }
        $turned = @imagerotate($im, $deg, imagecolorallocatealpha($im, 0, 0, 0, 127));
        if (!thumb_img($turned)) {
            return;
        }
        imagealphablending($turned, false);
        imagesavealpha($turned, true);
        $im = $turned;
    }
    // the middle of the quad in the map: the corners are turned by -r about (0, 1) of the picture
    $t = -$rot;
    $c = cos($t);
    $s = sin($t);
    $wx = $c * $sx * $pw / 2 - $s * $sy * $ph / 2 + $p['x'] + $s;
    $wy = $s * $sx * $pw / 2 + $c * $sy * $ph / 2 + $p['y'] - $c + 1;
    $w2 = imagesx($im);
    $h2 = imagesy($im);
    imagecopy($canvas, $im, (int) round($wx * $k + $ox - $w2 / 2), (int) round($wy * $k + $oy - $h2 / 2), 0, 0, $w2, $h2);
}

// where a picture of the map puts it: [k, ox, oy] (a pixel = a point of the map * k + o) for a picture W x H
// pixels - the box of the polygons one plays on: not the ones nothing touches, the deadly ones (a frame around
// many maps), the backgrounds, the unseen; all the seen ones when that leaves too few, the sceneries' box when
// there are none; a little room around
function thumb_frame(array $m, int $W, int $H): array
{
    $minX = $minY = INF;
    $maxX = $maxY = -INF;
    foreach ([true, false] as $solidOnly) {
        $n = 0;
        foreach ($m['polys'] as $q) {
            if (max($q['ca4'], $q['cb4'], $q['cc4']) === 0 || ($solidOnly && in_array($q['t'], [3, 5, 6, 24, 25], true))) {
                continue;
            }
            $n++;
            foreach (['a', 'b', 'c'] as $v) {
                $x = $q[$v . '1'];
                $y = $q[$v . '2'];
                if (is_finite($x) && is_finite($y) && abs($x) < 1e6 && abs($y) < 1e6) {
                    $minX = min($minX, $x);
                    $maxX = max($maxX, $x);
                    $minY = min($minY, $y);
                    $maxY = max($maxY, $y);
                }
            }
        }
        if ($n >= 4 && is_finite($minX)) {
            break;
        }
        $minX = $minY = INF;
        $maxX = $maxY = -INF;
    }
    if (!is_finite($minX)) {
        foreach ($m['props'] as $q) {
            if (is_finite($q['x']) && is_finite($q['y']) && abs($q['x']) < 1e6 && abs($q['y']) < 1e6) {
                $minX = min($minX, $q['x']);
                $maxX = max($maxX, $q['x'] + $q['w']);
                $minY = min($minY, $q['y']);
                $maxY = max($maxY, $q['y'] + $q['h']);
            }
        }
    }
    if (!is_finite($minX)) {
        $minX = $minY = -500.0;
        $maxX = $maxY = 500.0;
    }
    $room = max($maxX - $minX, $maxY - $minY, 100) * 0.035;
    $minX -= $room;
    $maxX += $room;
    $minY -= $room;
    $maxY += $room;
    $k = min($W / ($maxX - $minX), $H / ($maxY - $minY));
    $ox = $W / 2 - ($minX + $maxX) / 2 * $k;
    $oy = $H / 2 - ($minY + $maxY) / 2 * $k;
    return [$k, $ox, $oy];
}

// the picture of a map file, $w pixels wide (null when the file cannot be read), with the textures and sceneries of
// server $origin (the server of the map file; null: this page's)
function thumb_draw(string $pmsFile, int $w, ?int $origin = null)
{
    try {
        $m = pms_read($pmsFile);
    } catch (Throwable $e) {
        return null;
    }
    $h = (int) round($w * THUMB_RATIO);
    $ss = $w <= 320 ? 3 : 2;
    $W = $w * $ss;
    $H = $h * $ss;

    [$k, $ox, $oy] = thumb_frame($m, $W, $H);

    $im = imagecreatetruecolor($W, $H);
    imagealphablending($im, true);

    // the background: its top colour above the sectors, a gradient across them, its bottom colour below
    $d = 25 * max((int) $m['secDiv'] ?: 1, 10);
    [$tr, $tg, $tb] = $m['bgTop'];
    [$br, $bg, $bb] = $m['bgBottom'];
    for ($y = 0; $y < $H; $y++) {
        $f = min(1.0, max(0.0, (($y + 0.5 - $oy) / $k + $d) / (2 * $d)));
        imageline($im, 0, $y, $W - 1, $y, ((int) round($tr + ($br - $tr) * $f) << 16) | ((int) round($tg + ($bg - $tg) * $f) << 8)
            | (int) round($tb + ($bb - $tb) * $f));
    }

    $tex = thumb_texture((string) $m['texture'], $origin);
    // a part of a polygon at most about 11 pixels of the picture across
    $lim = 16.0 * $ss;
    $polys = function (bool $back) use ($m, $im, $tex, $k, $ox, $oy, $lim): void {
        foreach ($m['polys'] as $q) {
            if (($q['t'] === 24 || $q['t'] === 25) !== $back) {
                continue;
            }
            $v = [];
            foreach (['a', 'b', 'c'] as $n) {
                $x = $q[$n . '1'] * $k + $ox;
                $y = $q[$n . '2'] * $k + $oy;
                if (!is_finite($x) || !is_finite($y) || abs($x) > 1e6 || abs($y) > 1e6) {
                    continue 2;
                }
                $u = is_finite($q['t' . $n . '1']) ? $q['t' . $n . '1'] : 0.0;
                $vv = is_finite($q['t' . $n . '2']) ? $q['t' . $n . '2'] : 0.0;
                // colour b, g, r, a
                $v[] = [$x, $y, $u, $vv, $q['c' . $n . '3'], $q['c' . $n . '2'], $q['c' . $n . '1'], $q['c' . $n . '4']];
            }
            thumb_tri($im, $v[0], $v[1], $v[2], $tex, 0, min($v[0][7], $v[1][7], $v[2][7]) >= 250, $lim);
        }
    };

    // the sceneries the map uses, each as big as it is drawn at most
    $big = [];
    foreach ($m['props'] as $q) {
        if ($q['on'] && $q['level'] <= 2 && $q['style'] >= 1 && $q['style'] <= count($m['scenery'])) {
            $sx = is_finite($q['sx']) ? abs($q['sx']) : 1.0;
            $sy = is_finite($q['sy']) ? abs($q['sy']) : 1.0;
            $big[$q['style']] = max($big[$q['style']] ?? 0.0, $q['w'] * $sx * $k, $q['h'] * $sy * $k);
        }
    }
    $cache = [];
    $props = function (int $level) use ($m, $im, $k, $ox, $oy, $big, &$cache, $origin): void {
        foreach ($m['props'] as $q) {
            if (!$q['on'] || $q['level'] !== $level || !isset($big[$q['style']]) || $q['w'] <= 0 || $q['h'] <= 0
                || !is_finite($q['x']) || !is_finite($q['y']) || abs($q['x']) > 200000 || abs($q['y']) > 200000) {
                continue;
            }
            $src = thumb_scenery($m['scenery'][$q['style'] - 1], $big[$q['style']], $cache, $origin);
            if ($src !== null) {
                thumb_prop($im, $src, $q, $k, $ox, $oy);
            }
        }
    };

    $polys(true);
    $props(0);
    $props(1);
    $polys(false);
    $props(2);

    $out = imagecreatetruecolor($w, $h);
    imagecopyresampled($out, $im, 0, 0, 0, 0, $w, $h, $W, $H);
    return $out;
}

// ---------------- the heat of a map ----------------

// the address of a map's heat (kills or deaths over its picture); '' without the map file or the cells
function heat_url(string $map, array $cells, string $kind): string
{
    $src = thumb_source($map);
    if ($src === null || !$cells) {
        return '';
    }
    return url(['p' => 'api', 'f' => 'heat', 'map' => $map, 'kind' => $kind, 'v' => heat_key($src, $cells, $kind)]);
}

function heat_key(array $src, array $cells, string $kind): string
{
    // v2 - one scale for kills and deaths, the busiest cells numbered
    return substr(md5('v2|' . $src[1] . '|' . $kind . '|' . json_encode($cells)), 0, 10);
}

// the busiest cells of the heat (kills and deaths together; ties: higher up, then further left), the
// numbers on the pictures and the rows of the table under them
function heat_top_cells(array $cells, int $n = 8): array
{
    $ok = array_values(array_filter($cells, static fn($c): bool => is_array($c) && count($c) >= 4 && (int) $c[2] + (int) $c[3] > 0));
    usort($ok, static fn(array $a, array $b): int => [(int) $b[2] + (int) $b[3], (int) $a[1], (int) $a[0]] <=> [(int) $a[2] + (int) $a[3], (int) $b[1], (int) $b[0]]);
    return array_slice($ok, 0, $n);
}


// the picture of the map (640 wide) with the cells of 64 x 64 pixels of the map where its kills (or its
// deaths) happened over it: few in yellow, many in red (a logarithmic scale), the map a little darker.
// $cells: [x, y, kills, deaths] of the cells (zs_maps.data of the library 5.8). Null when it cannot be drawn
function heat_file(string $map, array $cells, string $kind, array $src): ?string
{
    $dir = thumb_dir();
    $w = 640;
    // a page asks for the heat of the kills and of the deaths at once, and both lie on one picture of the map: while one
    // request draws it the other waits
    $thumb = null;
    $busy = $dir !== '';
    for ($n = 0; $busy && $n < 100; $n++) {
        if ($n > 0) usleep(100000);
        $thumb = thumb_file($map, $w, $src, $busy);
    }
    if ($thumb === null) {
        return null;
    }
    // a server's own heat (two servers can have a map of one name with one picture and other kills)
    $base = thumb_base($map) . '-heat-s' . server_id() . '-' . $kind;
    $key = heat_key($src, $cells, $kind);
    $ext = function_exists('imagewebp') ? 'webp' : 'png';
    $file = $dir . '/' . $base . '-' . $key . '.' . $ext;
    if (is_file($file)) {
        return $file;
    }
    try {
        $m = pms_read($src[0]);
    } catch (Throwable $e) {
        return null;
    }
    $h = (int) round($w * THUMB_RATIO);
    [$k, $ox, $oy] = thumb_frame($m, $w, $h);
    $im = substr($thumb, -5) === '.webp' ? @imagecreatefromwebp($thumb) : @imagecreatefrompng($thumb);
    if (!thumb_img($im)) {
        return null;
    }
    imagealphablending($im, true);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha($im, 0, 0, 0, 70));
    $i = $kind === 'deaths' ? 3 : 2;
    // one scale for the kills and the deaths, so the two pictures compare
    $max = 1;
    foreach ($cells as $c) {
        if (is_array($c) && isset($c[2], $c[3])) {
            $max = max($max, (int) $c[2], (int) $c[3]);
        }
    }
    $px = 64 * $k;
    foreach ($cells as $c) {
        if (!is_array($c) || count($c) < 4 || (int) $c[$i] <= 0) {
            continue;
        }
        $t = log(1 + (int) $c[$i]) / log(1 + $max);
        $r = 255 - (int) round(25 * $t);
        $g = (int) round(225 * (1 - $t) + 30 * $t);
        $b = (int) round(40 * (1 - $t));
        $a = 127 - (int) round((0.45 + 0.5 * $t) * 127);
        $x0 = (int) floor((float) $c[0] * $px + $ox);
        $y0 = (int) floor((float) $c[1] * $px + $oy);
        imagefilledrectangle($im, $x0, $y0, max($x0, (int) ceil($x0 + $px) - 1), max($y0, (int) ceil($y0 + $px) - 1),
            imagecolorallocatealpha($im, $r, $g, $b, $a));
    }
    // the numbers of the busiest cells, as in the table under the pictures
    foreach (heat_top_cells($cells) as $rank => $c) {
        $cx = (int) round(((float) $c[0] + 0.5) * $px + $ox);
        $cy = (int) round(((float) $c[1] + 0.5) * $px + $oy);
        imagefilledellipse($im, $cx, $cy, 17, 17, imagecolorallocatealpha($im, 15, 18, 26, 20));
        imageellipse($im, $cx, $cy, 17, 17, imagecolorallocate($im, 255, 255, 255));
        $label = (string) ($rank + 1);
        imagestring($im, 3, $cx - (int) (imagefontwidth(3) * strlen($label) / 2), $cy - (int) (imagefontheight(3) / 2), $label, imagecolorallocate($im, 255, 255, 255));
    }
    $tmp = $file . '.' . getmypid() . '.tmp';
    $ok = $ext === 'webp' ? imagewebp($im, $tmp, 88) : imagepng($im, $tmp, 9);
    if (!$ok || !@rename($tmp, $file)) {
        @unlink($tmp);
        return is_file($file) ? $file : null;
    }
    // the heat of an older state of the map goes
    $re = '/^' . preg_quote($base, '/') . '-[0-9a-f]{10}\.(webp|png)$/';
    foreach ((array) glob($dir . '/' . $base . '-*') as $old) {
        if ($old !== $file && preg_match($re, basename((string) $old))) {
            @unlink((string) $old);
        }
    }
    return $file;
}
