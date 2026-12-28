<?php
// The files of the game the replay viewer draws with: the map itself (maps/<map>.pms), its textures and
// edges, the soldier's body parts and animations. They come from the folders of config.php 'asset_dirs'
// (the server's folder, the game's folder), each kind from its own subfolder only, by a plain file name:
// the map files, the textures, the sceneries, the soldier's parts, its animations, the jets' sparks.
declare(strict_types=1);

// The run cutter emits a player-list message containing the Soldat map name.
// Read at most two maximum-size SDM records when choosing a viewer.
function run_sdm_matches(string $data, string $map): bool
{
    $end = min(strlen($data), 131076);
    for ($p = 1; $p + 2 <= $end;) {
        $size = ord($data[$p]) | (ord($data[$p + 1]) << 8);
        $p += 2;
        if ($size < 2) continue;
        if ($p + $size > $end) break;
        $msg = substr($data, $p, $size);
        $p += $size;
        if ($msg[0] === "\xff") $msg = @gzuncompress(substr($msg, 1), 1048576);
        if (is_string($msg) && strlen($msg) >= 20 && $msg[0] === "\x10") {
            $name = explode("\0", substr($msg, 3, 16), 2)[0];
            return $name !== '' && strcasecmp($name, substr($map, 0, 16)) === 0;
        }
    }
    return false;
}

const ASSET_KINDS = [
    'pms' => 'maps',
    'texture' => 'textures',
    'edge' => 'textures/edges',
    'gostek' => 'gostek-gfx',
    'anim' => 'anims',
    'object' => 'objects',
    'item' => 'objects',
    'scenery' => 'scenery-gfx',
    'spark' => 'sparks-gfx',
    'demo' => 'demos',
    'weapon' => 'weapons-gfx',
];

// the animations of the replay viewer (ANIMS of assets/replay.js)
const REPLAY_ANIMS = ['stoi', 'biega', 'biegatyl', 'skok', 'skokwbok', 'spada', 'kuca', 'kucaidzie', 'kucaidzietyl', 'skokdolobrot', 'skokdolobrottyl',
    'lezy', 'lezyidzie', 'wstaje', 'celuje', 'odrzut', 'odrzut2', 'celujeodrzut', 'shotgun', 'barret', 'rzuca', 'change', 'laduje', 'strzala', 'bije'];

// the pictures and animations of the game change only with the game: a browser keeps them for a week
const GAME_FILES_AGE = 604800;

// [name => its file], without those no folder has
function replay_anims(): array
{
    $files = [];
    foreach (REPLAY_ANIMS as $name) $files[$name] = asset_find('anim', $name . '.poa');
    return array_filter($files);
}

// the demos of the folders (newest first): [name => [size, time]] (.sdm only)
function demo_files(): array
{
    $out = [];
    foreach (asset_dirs('demo') as $root) {
        $dir = $root . '/demos';
        if (!is_dir($dir)) {
            continue;
        }
        foreach ((array) scandir($dir) as $f) {
            $f = (string) $f;
            if (strtolower(pathinfo($f, PATHINFO_EXTENSION)) === 'sdm' && asset_name_ok($f) && !isset($out[$f])) {
                $out[$f] = [(int) filesize($dir . '/' . $f), (int) filemtime($dir . '/' . $f)];
            }
        }
    }
    uasort($out, fn($a, $b) => $b[1] <=> $a[1]);
    return $out;
}

// the map of a demo's name (yyyy-mm-dd_hh-nn-ss_<map>.sdm, as the server and the game name them)
function demo_map(string $name): string
{
    $base = pathinfo($name, PATHINFO_FILENAME);
    return preg_match('/^\d{4}-\d\d-\d\d_\d\d-\d\d-\d\d_(.+)$/', $base, $m) ? $m[1] : '';
}

function asset_dirs(string $kind = '', ?int $origin = null): array
{
    $out = [];
    $common = (array)cfg('asset_dirs',[]);
    $sid = $origin ?? server_id();
    $local = (array)(cfg('server_asset_dirs',[])[$sid] ?? []);
    // Game installations can have different PMS revisions and unrelated recordings of the same name.
    $first = (int)array_key_first(cfg('servers',[]));
    $dirs = in_array($kind,['pms','demo'],true) ? ($local ?: ($sid===$first ? $common : [])) : array_merge($local,$common);
    foreach ($dirs as $d) {
        $d = rtrim(str_replace('\\', '/', (string) $d), '/');
        if ($d !== '' && is_dir($d)) {
            $out[] = $d;
        }
    }
    return $out;
}

// a plain file name: no folder, nothing hidden
function asset_name_ok(string $name): bool
{
    return $name !== '' && strlen($name) <= 120 && strpos($name, '..') === false && !preg_match('#[/\\\\:\x00-\x1f]#', $name)
        && $name[0] !== '.';
}

// the file of a kind by its name: the letter case of the name does not matter (maps of Windows name their
// files as they like), a .png beside a .bmp is taken first as the game does; null when none
function asset_find(string $kind, string $name, ?int $origin = null): ?string
{
    if (!isset(ASSET_KINDS[$kind]) || !asset_name_ok($name)) {
        return null;
    }
    $sub = ASSET_KINDS[$kind];
    if (($kind === 'gostek' || $kind === 'spark') && strpos($name, '|') !== false) {
        // gostek-gfx has the folders ranny and team2, sparks-gfx the explosion and the flames
        [$folder, $name] = explode('|', $name, 2);
        $folders = $kind === 'gostek' ? ['ranny', 'team2'] : ['explosion', 'flames'];
        if (!in_array($folder, $folders, true) || !asset_name_ok($name)) {
            return null;
        }
        $sub .= '/' . $folder;
    }
    $base = pathinfo($name, PATHINFO_FILENAME);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $extensions = ['pms'=>['pms'],'anim'=>['poa'],'object'=>['po'],'demo'=>['sdm']];
    if (!in_array($ext,$extensions[$kind] ?? ['bmp','png','jpg','jpeg','gif'],true)) return null;
    $want = [$name];
    if (in_array($ext, ['bmp', 'png', 'jpg', 'jpeg', 'gif'], true)) {
        $want = [$base . '.png', $name, $base . '.bmp', $base . '.jpg'];
    }
    // a better kind of file first from any of the folders (the game's .png before the server's .bmp)
    foreach ($want as $w) {
        foreach (asset_dirs($kind,$origin) as $root) {
            $dir = $root . '/' . $sub;
            // the spelling asked for, then small letters: the folder is read only when neither is there
            foreach (array_unique([$w, strtolower($w)]) as $spelling) {
                $direct = asset_in_dir($dir, $spelling);
                if ($direct !== null) return $direct;
            }
            $other = asset_spelling($dir, strtolower($w));
            $path = $other !== '' ? asset_in_dir($dir, $other) : null;
            if ($path !== null) return $path;
        }
    }
    // Dedicated servers ship animation data but may omit the client-side artwork.
    if ($ext === 'png' && in_array($kind, ['gostek', 'spark', 'weapon', 'item'], true)) {
        $sprite = ZS_ROOT . '/assets/replay-sprites/' . $sub . '/' . strtolower($name);
        if (is_file($sprite)) return $sprite;
    }
    return null;
}

// the file of this very name in the folder itself (never behind a link out of it), null when there is none
function asset_in_dir(string $dir, string $name): ?string
{
    $path = realpath($dir . '/' . $name);
    return $path !== false && dirname($path) === realpath($dir) && is_file($path) ? $path : null;
}

// The name on disk of a file given in small letters, '' when the folder has none. Kept in APCu until the folder changes;
// its time counts whole seconds, so "none" is kept for a minute only: the file may have come in the same second.
function asset_spelling(string $dir, string $lower): string
{
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    $key = $apcu ? 'zitrostats.asset.' . hash('sha256', serialize([$dir, (int) @filemtime($dir), $lower])) : '';
    $known = $apcu ? apcu_fetch($key) : false;
    if (is_string($known)) return $known;
    $name = (string) (asset_listing($dir)[$lower] ?? '');
    if ($apcu) apcu_store($key, $name, $name !== '' ? 3600 : 60);
    return $name;
}

// lower-case name => the name on disk, for one folder (kept for the request)
function asset_listing(string $dir): array
{
    static $cache = [];
    if (!isset($cache[$dir])) {
        $cache[$dir] = [];
        if (is_dir($dir)) {
            foreach ((array) scandir($dir) as $f) {
                if ($f !== '.' && $f !== '..') {
                    $cache[$dir][strtolower($f)] = $f;
                }
            }
        }
    }
    return $cache[$dir];
}

function asset_send(string $file, bool $toPng, bool $private, int $age = 86400): void
{
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $etag = '"a' . substr(md5($file . '|' . filemtime($file) . '|' . filesize($file) . ($toPng ? 'p' : '')), 0, 16) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: ' . ($private ? 'private, no-store' : 'public, max-age=' . $age));
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    // a BMP the browser cannot read: the same picture as PNG (GD)
    if ($toPng && $ext === 'bmp' && function_exists('imagecreatefrombmp')) {
        $im = @imagecreatefrombmp($file);
        if ($im !== false) {
            header('Content-Type: image/png');
            imagepng($im);
            exit;
        }
    }
    $types = ['png' => 'image/png', 'bmp' => 'image/bmp', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'];
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}
