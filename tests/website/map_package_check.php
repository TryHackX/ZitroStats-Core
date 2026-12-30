<?php
declare(strict_types=1);
// The check of a map package on the website: the reasons of the game host's check in Polish (with the file they come from),
// the first look at an uploaded ZIP (a map is any PMS file, in any folder and letter case), the card of a package the check
// refused (named by the maps it found, its number beside, the reason, "Remove from the list"), and a map with missing files,
// which waits for a moderator: its choices are open, a confirmation is asked for, the website checks it before the game host does.
// Run: php tests/website/map_package_check.php (needs the zip extension)
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/rotation.php';
require __DIR__ . '/../../website/pages/map-packages.php';

function cfg(string $key, $fallback = null) { return $fallback; }
function mod_may(string $right): bool { return true; }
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

$GLOBALS['ZS_LANG'] = 'pl';
check(map_check_error_text('maps/broken.pms: Incomplete PMS') === 'maps/broken.pms: plik mapy jest niepełny', 'a reason of one file keeps its path');
check(map_check_error_text('No maps/*.pms in this ZIP') === 'W paczce nie ma żadnej mapy (.pms)', 'a reason of the whole package starts upper case');
check(map_check_error_text('Pack (1)/Maps/X.PMS: Another file of the package goes to maps/X.pms') === 'Pack (1)/Maps/X.PMS: inny plik paczki trafia do maps/X.pms', 'two files to one place');
check(map_check_error_text('maps/a.pms: Invalid spawn') === 'maps/a.pms: uszkodzona mapa (spawn)', 'another fault of a map');
check(map_check_error_text('Unexpected PMS trailer') === 'Zbędne dane na końcu pliku mapy (od 7.17.1 są obcinane)', 'a reason of an older check');
check(map_check_error_text('Something new') === 'Something new', 'an unknown reason stays as it is');
$GLOBALS['ZS_LANG'] = 'en';
check(map_check_error_text('maps/broken.pms: Incomplete PMS') === 'maps/broken.pms: Incomplete PMS', 'English stays English');

// the first look at a ZIP: a map anywhere counts, a ZIP without one is refused
$dir = sys_get_temp_dir() . '/zs-package-' . bin2hex(random_bytes(4));
mkdir($dir);
$zipOf = static function (string $name, array $entries) use ($dir): string {
    $path = $dir . '/' . $name;
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $entry => $data) $zip->addFromString($entry, $data);
    $zip->close();
    return $path;
};
$ok = static function (string $path): string {
    try { rotation_upload_archive($path, filesize($path)); return ''; } catch (DomainException $e) { return $e->getMessage(); }
};
$packer = $zipOf('packer.zip', ['README_PACK.txt' => 'x', 'missing/Hydro.txt' => 'x', 'Soldat_MapPack/Maps/Hydro.PMS' => 'pms', 'Soldat_MapPack/Textures/b.png' => 'png']);
check($ok($packer) === '', 'a pack of Map Packer passes the first look');
check($ok($zipOf('root.zip', ['Solo.pms' => 'pms'])) === '', 'a PMS beside no folder passes');
check($ok($zipOf('plain.zip', ['maps/a.pms' => 'pms', 'textures/a.png' => 'png'])) === '', 'the usual layout passes');
check($ok($zipOf('none.zip', ['README.txt' => 'x', 'maps/' => ''])) !== '', 'a ZIP without a map is refused');
$many = [];
for ($i = 0; $i < 17; $i++) $many["maps/m$i.pms"] = 'pms';
check($ok($zipOf('many.zip', $many)) !== '', 'more than 16 maps are refused');
$path = $dir . '/bzip2.zip';
$zip = new ZipArchive();
$zip->open($path, ZipArchive::CREATE);
$zip->addFromString('maps/a.pms', str_repeat('pms', 100));
if (ZipArchive::isCompressionMethodSupported(ZipArchive::CM_BZIP2) && $zip->setCompressionName('maps/a.pms', ZipArchive::CM_BZIP2) && $zip->close()) {
    check(str_contains($ok($path), 'ordinary ZIP'), 'a ZIP packed another way is refused at once, the reason says how to pack it');
} else {
    echo "skipped: this PHP packs no bzip2\n";
}
$GLOBALS['ZS_LANG'] = 'pl';
foreach (['Unsupported ZIP compression', 'The check was stopped twice', 'The worker was stopped twice while doing this'] as $error) {
    check(map_check_error_text($error) !== $error, "in Polish: $error");
}
array_map('unlink', glob($dir . '/*'));
rmdir($dir);

// the card of a refused package
$GLOBALS['ZS_LANG'] = 'pl';
$review = ['id' => str_repeat('8d0af4ed', 4), 'status' => 'invalid', 'reason' => 'invalid', 'maps' => [], 'files' => [], 'conflicts' => [],
    'found' => ['Hydrofluoric_HB', 'Other'], 'error' => 'Soldat_MapPack/Maps/Hydrofluoric_HB.PMS: Incomplete PMS', 'bytes' => 60550];
ob_start();
rotation_review_card($review, '<input type="hidden" name="csrf" value="x">', []);
$html = ob_get_clean();
check(str_contains($html, '<strong>Hydrofluoric_HB +1</strong>'), 'the card is named by the maps it found');
check(str_contains($html, '#8d0af4ed') && str_contains($html, '2 mapy'), 'its number and the count of its maps stand beside');
check(str_contains($html, 'Soldat_MapPack/Maps/Hydrofluoric_HB.PMS: plik mapy jest niepełny'), 'the reason is in Polish with its file');
check(str_contains($html, 'value="deduplicate"') && str_contains($html, 'Usuń z listy') && str_contains($html, 'po tygodniu'), 'it can be removed from the list');
$waiting = $review;
$waiting['status'] = 'pending';
$waiting['error'] = '';
$waiting['reason'] = '';
$waiting['maps'] = [['name' => 'Hydrofluoric_HB', 'files' => ['maps/Hydrofluoric_HB.pms'], 'assets' => [], 'missing' => [], 'conflicts' => [],
    'width' => 100, 'height' => 50, 'polygons' => 381, 'scenery' => 0, 'scenery_removed' => [], 'trailer' => 677]];
$waiting['skipped'] = ['README_PACK.txt', 'missing/Hydrofluoric_HB.txt'];
$waiting['skipped_total'] = 2;
ob_start();
rotation_review_card($waiting, '', []);
$html = ob_get_clean();
check(str_contains($html, 'zbędnych danych na końcu pliku') && str_contains($html, '677'), 'the cut bytes after the waypoints are told');
check(str_contains($html, 'Inne pliki ZIP-a (pominięte)') && str_contains($html, 'README_PACK.txt'), 'the files left out are listed');
check(!str_contains($html, 'Usuń z listy'), 'a package waiting for a decision has no "Remove from the list"');

// ---- a map with missing files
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

// a package an older worker refused for missing files: the reason once, in Polish
$old = ['id' => str_repeat('c2d3a558', 4), 'status' => 'invalid', 'reason' => 'missing', 'error' => 'Required map assets are missing.',
    'maps' => [$map('Hydrofluoric_HB', ['textures/grass.bmp'])], 'files' => [], 'conflicts' => []];
ob_start();
rotation_review_card($old, '', []);
$html = ob_get_clean();
check(str_contains($html, 'W paczce brakuje plików wymaganych przez mapę.') && !str_contains($html, 'Required map assets are missing.'),
    'an older refusal is said once, in Polish');
check(str_contains($html, 'Usuń z listy'), 'it can still be removed from the list');

// the approval: a chosen map with missing files needs the confirmation (the website asks before the game host does)
$dir = sys_get_temp_dir() . '/zs-package-' . bin2hex(random_bytes(4));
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
echo "Map package check OK\n";
