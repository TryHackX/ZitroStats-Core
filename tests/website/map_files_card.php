<?php
declare(strict_types=1);
// 7.5.4: the card of the shared map files. The lead has tasks of its own (the files it takes in), a task started by
// itself says so, a stop from the card shows the pause, and the buttons go to every shared server, the lead too.
// No database and no worker: worker.json and share.json files in a temporary folder.
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/map_files.php';

$tmp = sys_get_temp_dir() . '/zs-mf-' . bin2hex(random_bytes(4));
mkdir($tmp . '/state', 0777, true);
function cfg(string $key, $fallback = null) { return $fallback; }
function rotation_dir(int $sid): ?string { global $tmp; return is_dir($tmp . '/rot/' . $sid) ? $tmp . '/rot/' . $sid : null; }
function read_json_file(string $path, array $default = [], int $depth = 64): array
{
    $data = is_file($path) ? json_decode((string) file_get_contents($path), true, $depth) : null;
    return is_array($data) ? $data : $default;
}
function site_state_path(string $file): string { global $tmp; return $tmp . '/state/' . $file; }
function write_site_file(string $name, string $data): void { file_put_contents(site_state_path($name), $data); }
$queued = [];
function rotation_queue(string $dir, array $job, ?string $id = null): string
{
    global $queued;
    $queued[] = [(int) basename($dir), (string) ($job['op'] ?? ''), $job['lead'] ?? null];
    return bin2hex(random_bytes(16));
}
function rotation_log(int $sid, array $entry): void {}
function site_icon(string $key): string { return ''; }
function csrf_field(): string { return ''; }
function session_need(): void {}
function allmaps_size_text(int $bytes): string { return $bytes . ' B'; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
}
function put(string $path, array $data): void
{
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0777, true);
    file_put_contents($path, json_encode($data));
}

$names = [1 => 'Climb', 2 => 'RSCS'];
foreach ([1, 2] as $sid) {
    mkdir($tmp . '/rot/' . $sid . '/inbox', 0777, true);
    put($tmp . '/rot/' . $sid . '/worker.json', ['sid' => $sid, 'version' => '7.5.4', 'actions' => ['share']]);
}
put($tmp . '/state/map-files.json', ['shared' => [1, 2], 'rev' => 5]);
$done = time() - 60;
put($tmp . '/rot/1/share.json', ['shared' => [1, 2], 'lead' => 1, 'role' => 'lead', 'updated' => $done, 'task' => [
    'op' => 'link', 'role' => 'lead', 'status' => 'done', 'auto' => true, 'total' => 120, 'done' => 120, 'adopted' => 2,
    'have' => 116, 'case' => 1, 'fresh' => 1, 'finished' => $done, 'reasons' => []]]);
put($tmp . '/rot/2/share.json', ['shared' => [1, 2], 'lead' => 1, 'role' => 'member', 'updated' => $done, 'auto_paused' => true, 'task' => [
    'op' => 'link', 'status' => 'done', 'total' => 118, 'done' => 118, 'linked_before' => 117, 'only' => 1, 'finished' => $done, 'reasons' => []]]);

[$state, $progress, $numbers, $problems] = map_files_state(1, 1, $names);
check(strpos($state, 'lead: holds every file of the shared servers · linked (automatically)') === 0, 'the lead: ' . $state);
foreach (['files of the other servers: 120', 'taken in now: 2', 'here under a name in other letters (left out): 1',
          'too new, taken in at the next run: 1'] as $n) {
    check(in_array($n, $numbers, true), 'the lead\'s numbers: ' . $n . ' in ' . json_encode($numbers));
}
check($problems === [] && $progress === '', 'nothing wrong with the lead: ' . json_encode($problems));

[$state, , $numbers] = map_files_state(2, 1, $names);
check(strpos($state, 'links its files to Climb · linked') === 0 && strpos($state, 'automatically') === false, 'the member: ' . $state);
check(in_array('not on the lead yet: 1', $numbers, true), 'the member\'s numbers: ' . json_encode($numbers));
check(in_array('automatic linking paused with Stop: "Link the files" resumes it', $numbers, true), 'the pause: ' . json_encode($numbers));

// a task of the other role (from before the setting changed) is not the lead's state
put($tmp . '/rot/1/share.json', ['shared' => [1, 2], 'lead' => 1, 'role' => 'lead', 'task' => ['op' => 'link', 'status' => 'done', 'total' => 3]]);
[$state, , $numbers] = map_files_state(1, 1, $names);
check($state === 'lead: holds every file of the shared servers · not checked yet' && $numbers === [], 'an old task: ' . $state);

// a running task of the lead shows its progress
put($tmp . '/rot/1/share.json', ['shared' => [1, 2], 'lead' => 1, 'role' => 'lead', 'updated' => time(), 'task' => [
    'op' => 'check', 'role' => 'lead', 'status' => 'running', 'total' => 50, 'done' => 20, 'missing' => 3, 'reasons' => []]]);
[$state, $progress, $numbers, , $busy] = map_files_state(1, 1, $names);
check($busy && strpos($progress, '<progress max="50" value="20"') === 0, 'the progress: ' . $progress);
check(in_array('files of the other servers: 20 / 50', $numbers, true) && in_array('missing here, to take in: 3', $numbers, true), json_encode($numbers));

// the buttons: every shared server, with the lead the website shows
$_SESSION = [];
map_files_post('shlink', [1 => ['name' => 'Climb'], 2 => ['name' => 'RSCS']]);
check($queued === [[1, 'link', 1], [2, 'link', 1]], 'the linking goes to both: ' . json_encode($queued));
$queued = [];
map_files_post('shstop', [1 => ['name' => 'Climb'], 2 => ['name' => 'RSCS']]);
check($queued === [[1, 'stop', null], [2, 'stop', null]], 'the stop goes to both: ' . json_encode($queued));

$GLOBALS['ZS_LANG'] = 'pl';
put($tmp . '/rot/1/share.json', ['shared' => [1, 2], 'lead' => 1, 'role' => 'lead', 'updated' => $done, 'task' => [
    'op' => 'link', 'role' => 'lead', 'status' => 'done', 'auto' => true, 'total' => 120, 'done' => 120, 'adopted' => 2, 'finished' => $done]]);
[$state, , $numbers] = map_files_state(1, 1, $names);
check(strpos($state, 'wiodący: trzyma wszystkie pliki wspólnych serwerów · połączono (automatycznie)') === 0, 'Polish: ' . $state);
check(in_array('przejęto teraz: 2', $numbers, true), 'Polish numbers: ' . json_encode($numbers));

// clean up
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
rmdir($tmp);
echo "Map files card OK\n";
