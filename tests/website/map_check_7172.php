<?php
declare(strict_types=1);
// 7.17.2: a map of a package with missing files waits for a moderator, who can install it without them after a look
// (its choices are open, a confirmation is asked for, the website checks it before the game host does), a reason the
// card words already is not said again in English, and the answer of a refused approval in Polish.
// Run: php tests/website/map_check_7172.php
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/rotation.php';
require __DIR__ . '/../../website/pages/map-packages.php';

function cfg(string $key, $fallback = null) { return $fallback; }
function registered_servers(): array { return []; }
function site_icon(string $key): string { return '<i class="' . $key . '"></i>'; }
if (!function_exists('all_servers_view')) { function all_servers_view(): bool { return false; } }
if (!function_exists('base_path')) { function base_path(): string { return '/'; } }
if (!function_exists('map_files_members')) { function map_files_members(int $sid): array { return []; } }
if (!function_exists('read_json_file')) {
    function read_json_file(string $path, array $fallback = [], int $depth = 16): array
    {
        $data = json_decode((string) @file_get_contents($path), true, $depth);
        return is_array($data) ? $data : $fallback;
    }
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}

$GLOBALS['ZS_LANG'] = 'pl';
$map = static fn(string $name, array $missing, array $conflicts = []): array => ['name' => $name, 'files' => ['maps/' . $name . '.pms'],
    'assets' => [], 'missing' => $missing, 'conflicts' => $conflicts, 'width' => 496, 'height' => 352, 'polygons' => 381, 'scenery' => 0,
    'scenery_removed' => []];
$review = ['id' => str_repeat('82cb87af', 4), 'status' => 'pending', 'files' => [], 'conflicts' => [], 'bytes' => 11400,
    'maps' => [$map('Hydrofluoric_HB', ['textures/grass.bmp']), $map('Clash', [], ['textures/a.png']), $map('Fine', [])]];
ob_start();
rotation_review_card($review, '', []);
$html = ob_get_clean();
preg_match_all('~<input type="radio" form="package-[0-9a-f]+" name="map\[(\d)\]" value="(\w+)"([^>]*)>~', $html, $radios, PREG_SET_ORDER);
$attrs = [];
foreach ($radios as [, $i, $value, $rest]) $attrs[(int) $i][$value] = $rest;
check(count($attrs) === 3, 'every map has its choices');
check(!str_contains($attrs[0]['rotation'], 'disabled') && !str_contains($attrs[0]['files'], 'disabled'), 'a map with missing files can be chosen');
check(str_contains($attrs[0]['rotation'], 'data-missing') && str_contains($attrs[0]['files'], 'data-missing')
    && !str_contains($attrs[0]['skip'], 'data-missing'), 'its choices are marked for the confirmation');
check(str_contains($attrs[0]['skip'], 'checked') && !str_contains($attrs[0]['rotation'], 'checked'), 'it starts as left out');
check(str_contains($attrs[1]['rotation'], 'disabled') && str_contains($attrs[1]['files'], 'disabled'), 'a map with a conflicting file still cannot go in');
check(str_contains($attrs[2]['rotation'], 'checked') && !str_contains($attrs[2]['rotation'], 'data-missing'), 'a whole map starts in the rotation');
check(str_contains($html, 'name="confirm_missing" data-confirms="data-missing"') && str_contains($html, 'Zainstaluj wybrane mapy bez brakujących plików'),
    'the confirmation stands under the maps');
check(str_contains($html, 'Możesz zainstalować mapę bez nich') && str_contains($html, 'textures/grass.bmp'), 'the map says what is missing and what can be done');
check(substr_count($html, 'has-problem') === 1 && substr_count($html, 'has-missing') === 1, 'only the map that cannot go in is dimmed');

$whole = $review;
$whole['maps'] = [$map('Fine', [])];
ob_start();
rotation_review_card($whole, '', []);
check(!str_contains((string) ob_get_clean(), 'confirm_missing'), 'a package without missing files asks no confirmation');

// a package a worker before 7.17.2 refused for missing files: the reason once, in Polish
$old = ['id' => str_repeat('c2d3a558', 4), 'status' => 'invalid', 'reason' => 'missing', 'error' => 'Required map assets are missing.',
    'maps' => [$map('Hydrofluoric_HB', ['textures/grass.bmp'])], 'files' => [], 'conflicts' => []];
ob_start();
rotation_review_card($old, '', []);
$html = ob_get_clean();
check(str_contains($html, 'W paczce brakuje plików wymaganych przez mapę.') && !str_contains($html, 'Required map assets are missing.'),
    'an older refusal is said once, in Polish');
check(str_contains($html, 'Usuń z listy'), 'it can still be removed from the list');

// the approval: a chosen map with missing files needs the confirmation (the website asks before the game host does)
$dir = sys_get_temp_dir() . '/zs7172-' . bin2hex(random_bytes(4));
mkdir($dir . '/reviews', 0777, true);
file_put_contents($dir . '/reviews/' . $review['id'] . '.json', json_encode($review));
$choose = static function (array $post) use ($dir, $review) {
    $_POST = $post;
    try { return rotation_package_choices($dir, $review['id']); } catch (DomainException $e) { return $e->getMessage(); }
};
check($choose(['map' => ['rotation', 'skip', 'files']]) === 'Potwierdź instalację wybranych map bez brakujących plików.', 'a chosen map with missing files needs the confirmation');
check($choose(['map' => ['rotation', 'skip', 'files'], 'confirm_missing' => '1']) === ['Hydrofluoric_HB' => 'rotation', 'Clash' => 'skip', 'Fine' => 'files'],
    'with it the choices go on');
check($choose(['map' => ['skip', 'skip', 'files']]) === ['Hydrofluoric_HB' => 'skip', 'Clash' => 'skip', 'Fine' => 'files'], 'left out, the map needs none');
unlink($dir . '/reviews/' . $review['id'] . '.json');
rmdir($dir . '/reviews');
rmdir($dir);

check(map_check_error_text('Confirm installing maps with missing assets') === 'Potwierdź instalację map bez brakujących plików', 'a refused approval is said in Polish');
echo "ALL OK\n";
