<?php
declare(strict_types=1);
// 7.17.1: the reasons of the game host's check of a map package in Polish (with the file they come from), the website's
// first look at an uploaded ZIP (a map is any PMS file, in any folder and letter case) and the card of a package the
// check refused (named by the maps it found, its number beside, the reason in Polish, "Remove from the list").
// Run: php tests/website/map_check_7171.php (needs the zip extension)
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/rotation.php';
require __DIR__ . '/../../website/pages/map-packages.php';

function cfg(string $key, $fallback = null) { return $fallback; }
function registered_servers(): array { return []; }
function site_icon(string $key): string { return '<i class="' . $key . '"></i>'; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}

$GLOBALS['ZS_LANG'] = 'pl';
check(map_check_error_text('maps/broken.pms: Incomplete PMS') === 'maps/broken.pms: plik mapy jest niepełny', 'a reason of one file keeps its path');
check(map_check_error_text('No maps/*.pms in this ZIP') === 'W paczce nie ma żadnej mapy (.pms)', 'a reason of the whole package starts upper case');
check(map_check_error_text('Pack (1)/Maps/X.PMS: Another file of the package goes to maps/X.pms') === 'Pack (1)/Maps/X.PMS: inny plik paczki trafia do maps/X.pms', 'two files to one place');
check(map_check_error_text('maps/a.pms: Invalid spawn') === 'maps/a.pms: uszkodzona mapa (spawn)', 'another fault of a map');
check(map_check_error_text('Unexpected PMS trailer') === 'Zbędne dane na końcu pliku mapy (od 7.17.1 są obcinane)', 'a reason of a check before 7.17.1');
check(map_check_error_text('Something new') === 'Something new', 'an unknown reason stays as it is');
$GLOBALS['ZS_LANG'] = 'en';
check(map_check_error_text('maps/broken.pms: Incomplete PMS') === 'maps/broken.pms: Incomplete PMS', 'English stays English');

// the first look at a ZIP: a map anywhere counts, a ZIP without one is refused
$dir = sys_get_temp_dir() . '/zs7171-' . bin2hex(random_bytes(4));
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
$ok7171 = $review;
$ok7171['status'] = 'pending';
$ok7171['error'] = '';
$ok7171['reason'] = '';
$ok7171['maps'] = [['name' => 'Hydrofluoric_HB', 'files' => ['maps/Hydrofluoric_HB.pms'], 'assets' => [], 'missing' => [], 'conflicts' => [],
    'width' => 100, 'height' => 50, 'polygons' => 381, 'scenery' => 0, 'scenery_removed' => [], 'trailer' => 677]];
$ok7171['skipped'] = ['README_PACK.txt', 'missing/Hydrofluoric_HB.txt'];
$ok7171['skipped_total'] = 2;
if (!function_exists('all_servers_view')) { function all_servers_view(): bool { return false; } }
if (!function_exists('base_path')) { function base_path(): string { return '/'; } }
if (!function_exists('map_files_members')) { function map_files_members(int $sid): array { return []; } }
ob_start();
rotation_review_card($ok7171, '', []);
$html = ob_get_clean();
check(str_contains($html, 'zbędnych danych na końcu pliku') && str_contains($html, '677'), 'the cut bytes after the waypoints are told');
check(str_contains($html, 'Inne pliki ZIP-a (pominięte)') && str_contains($html, 'README_PACK.txt'), 'the files left out are listed');
check(!str_contains($html, 'Usuń z listy'), 'a package waiting for a decision has no "Remove from the list"');
echo "ALL OK\n";
