<?php
// php tests/website/rotation_answers.php: the panel tells what the game host answered: every refusal of the rotation worker
// in Polish, the history with the outcome of each request, the note over the page, and a typed list with a mistake is
// said before it is sent. The exchange is a folder in the temporary directory.
declare(strict_types=1);
require __DIR__ . '/common.inc';
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
$GLOBALS['exchange'] = sys_get_temp_dir() . '/zs-answers-' . bin2hex(random_bytes(6));
foreach (['inbox', 'jobs', 'reviews'] as $d) mkdir($GLOBALS['exchange'] . '/' . $d, 0777, true);
register_shutdown_function(static function (): void {
    foreach (['inbox', 'jobs', 'reviews'] as $d) {
        array_map('unlink', glob($GLOBALS['exchange'] . "/$d/*"));
        rmdir($GLOBALS['exchange'] . '/' . $d);
    }
    rmdir($GLOBALS['exchange']);
});
function cfg(string $key, $default = null) { return $key === 'rotation_dirs' ? [2 => $GLOBALS['exchange']] : $default; }
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb'], 2 => ['name' => 'Fights', 'mode' => 'rscs']]; }
function all_servers_view(): bool { return false; }
function mod_may(string $right): bool { return true; }
function read_json_file(string $path, array $default = [], int $depth = 64): array { return is_file($path) ? (json_decode((string) file_get_contents($path), true) ?? $default) : $default; }
function site_icon(string $k): string { return ''; }
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/rotation.php';
require __DIR__ . '/../../website/pages/map-packages.php';
require __DIR__ . '/../../website/pages/maplist.php';
$GLOBALS['ZS_LANG'] = 'pl';
$_SERVER['SCRIPT_NAME'] = '/index.php';

// ---------------- every refusal the panel can show is worded in Polish ----------------
// checks of the requests themselves and of files no page asks for: nobody reads them in the panel
$inner = ['Use a private exchange directory outside the game', 'Missing PMS', 'PMS exceeds size limit', 'Invalid submission', 'Invalid map decision', 'Invalid chat line', 'Invalid account',
    'Invalid code', 'Invalid request', 'Invalid job', 'Invalid job ID', 'Wait for the game to answer', 'Invalid share operation'];
$worker = (string) file_get_contents(dirname(__DIR__, 2) . '/tools/map_rotation.py');
$said = [];
foreach (preg_split('/\n(?=\s*(?:require|raise|if|save|return)\b)/', $worker) as $line) {
    if (preg_match("~\\b(?:require\\(|raise (?:ValueError|Later)\\()~", $line) && preg_match_all("~'([A-Z][a-zA-Z]+ [^'\n]+)'(\\+)?~", $line, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) $said[$x[1] . (isset($x[2]) ? 'X' : '')] = true;
    }
}
check(preg_match("~SUBMISSION_ERRORS = \\{(.*?)\n\\}~s", $worker, $m) === 1, 'the reasons of a submission');
preg_match_all("~: '([^']+)'~", $m[1], $m);
$said += array_fill_keys($m[1], true);
check(count($said) > 30 && isset($said['Rotation changed. Refresh and retry.'], $said['Unknown map: X'], $said['Installed files changed since review; submit again']), 'the refusals are found in the worker');
foreach (array_diff(array_keys($said), $inner) as $text) check(map_check_error_text($text) !== $text, "in Polish: $text");
same('Na serwerze nie ma mapy ctf_X: 100%', map_check_error_text('Unknown map: ctf_X: 100%'), 'a refusal with a name');
same('Proces map serwera 3 jeszcze nie ruszył (brak worker.json)', map_check_error_text('The rotation worker of server 3 has not started yet (no worker.json)'), 'a refusal of the shared files');

// ---------------- the history says what became of each request ----------------
$put = static function (string $folder, string $id, array $what): void { file_put_contents($GLOBALS['exchange'] . "/$folder/" . str_repeat($id, 32) . '.json', json_encode($what)); };
$put('inbox', 'a', ['action' => 'add']);
$put('jobs', 'b', ['status' => 'ok']);
$put('jobs', 'c', ['status' => 'error', 'message' => 'Rotation changed. Refresh and retry.']);
$put('jobs', 'd', ['status' => 'ok', 'installed' => ['A'], 'left' => ['B']]);
$words = static fn(string $what, string $id, array $more = []): string => rotation_log_text(['what' => $what, 't' => 1, 'server' => 2, $what === 'install' ? 'ref' : 'job' => str_repeat($id, 32)] + $more + ['map' => 'ctf_X']);
same('zlecono dodanie ctf_X · czeka na serwer gry', $words('add', 'a'), 'a request that waits is no change yet');
same('zlecono dodanie ctf_X · zgłoszenie #7, graczy: 3 · czeka na serwer gry', $words('add', 'a', ['request' => 7, 'votes' => 3]), 'the answer comes last');
same('dodano ctf_X', $words('add', 'b'), 'a request that is done');
same('zlecono zapis listy (map: 9): zmieniono kolejność · odmowa: Maplista zmieniła się w międzyczasie, spróbuj ponownie', $words('replace', 'c', ['count' => 9]), 'a refused list');
$package = ['maps' => ['A'], 'files' => [], 'skipped' => ['B'], 'to' => [1]];
same('zlecono instalację paczki: do maplisty: A; odrzucone: B · wysłano także na: Climb · odmowa: Maplista zmieniła się w międzyczasie, spróbuj ponownie', $words('approve', 'c', $package), 'a refused package was not approved');
same('zatwierdzono paczkę: do maplisty: A; odrzucone: B · wysłano także na: Climb', $words('approve', 'b', $package), 'an approved one was');
same('zlecono usunięcie ctf_X · cofnięto', $words('remove', 'e'), 'a removal taken back in time');
same('paczka zatwierdzona na serwerze Climb, do instalacji: A, B · zainstalowano: A; pominięto (brak zasobów lub konflikt plików): B', $words('install', 'd', ['from' => 1, 'maps' => ['A', 'B']]), 'a copy of a package');
same('paczka zatwierdzona na serwerze Climb, do instalacji: A · cofnięto', $words('install', 'e', ['from' => 1, 'maps' => ['A']]), 'a copy taken back');
same(['dodano ctf_X', 'usunięto ctf_X'], [rotation_log_text(['what' => 'add', 'map' => 'ctf_X', 'server' => 2]), rotation_log_text(['what' => 'remove', 'map' => 'ctf_X', 'wait' => 10, 'server' => 2])], 'an entry of an older website reads as before');

// ---------------- the note over the page ----------------
$note = static fn(string $id): string => rotation_job_note(rotation_job_state($GLOBALS['exchange'], str_repeat($id, 32)), '/x?job=1');
check(str_contains($note('a'), 'Czeka na serwer gry <a data-rotation-job href="/x?job=1">'), 'a request without an answer: the link the script asks with');
same('<p class="note bad" role="status">Odmowa serwera gry: Maplista zmieniła się w międzyczasie, spróbuj ponownie</p>', $note('c'), 'a refusal is said, in Polish');
check(str_contains($note('b'), 'wykonał') && !str_contains($note('b'), '<a '), 'nothing is asked for after the answer');
same('', $note('e'), 'a request taken back has no note (the page would ask for ever)');

// ---------------- a typed list ----------------
$catalog = ['revision' => 'r2', 'rows' => [['name' => 'ctf_Old'], ['name' => 'ctf_Gone from the disk']], 'installed' => ['ctf_Old', 'ctf_New', 'Żółta']];
$typed = static fn(string $text, string $revision = 'r2', string $was = ''): string => rotation_typed_problem($catalog, rotation_typed_names($text), $revision, rotation_typed_names($was));
same(['ctf_Old', 'ctf_New'], rotation_typed_names("  ctf_Old \r\n\n\t\nctf_New"), 'spaces and empty lines are no names');
same([], rotation_typed_names("\xff\xfe"), 'no text');
same('', $typed("CTF_NEW\nctf_Gone from the disk\nżółta"), 'installed maps in any case, and those the list has already');
check(str_contains($typed("ctf_Old\nctf_Typo\nctf_Typo\nctf_x"), 'nie ma map: ctf_Typo, ctf_x. '), 'the names nobody knows, once each');
$changed = $typed('ctf_Old', 'r1', "ctf_Old\r\nctf_Before");
check(str_contains($changed, 'Dodano: ctf_Gone from the disk.') && str_contains($changed, 'Usunięto: ctf_Before.') && !str_contains($changed, 'nie ma map'), 'a list changed meanwhile: what changed since the page was opened');

// ---------------- a chosen map that replaces an installed one ----------------
file_put_contents($GLOBALS['exchange'] . '/reviews/p.json', json_encode(['status' => 'pending', 'maps' => [['name' => 'New'], ['name' => 'Better', 'update' => true]]]));
$choose = static function (array $post): mixed {
    $_POST = $post;
    try { return rotation_package_choices($GLOBALS['exchange'], 'p'); } catch (DomainException $e) { return $e->getMessage(); }
};
same(['New' => 'files', 'Better' => 'skip'], $choose(['map' => ['files', 'skip']]), 'a rejected replacement needs no consent');
same('Potwierdź zastąpienie zainstalowanych map wybranymi.', $choose(['map' => ['files', 'files']]), 'a chosen one does');
same(['New' => 'files', 'Better' => 'files'], $choose(['map' => ['files', 'files'], 'confirm_updates' => '1']), 'with it the choices go on');
echo "Answers OK\n";
