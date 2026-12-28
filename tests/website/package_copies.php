<?php
// php tests/website/package_copies.php: 7.7.0 (audit WWW-14). The copies of an approved map package for the other
// servers (pages/map-packages.php rotation_package_copies) go to all of them or to none: a copy that fails takes back
// what the try made, the jobs are queued only once every copy is there, a failed approval takes them back, and a
// second try queues each server once. No game host: the exchanges are folders in the temporary directory.
declare(strict_types=1);
require __DIR__ . '/../../website/pages/map-packages.php';

$root = sys_get_temp_dir() . '/zs-copies-' . bin2hex(random_bytes(6));
$GLOBALS['dirs'] = [];
foreach ([1, 2, 3, 4] as $sid) {
    $GLOBALS['dirs'][$sid] = $root . '/server' . $sid;
    mkdir($GLOBALS['dirs'][$sid] . '/inbox', 0777, true);
    mkdir($GLOBALS['dirs'][$sid] . '/jobs', 0777, true);
}
$GLOBALS['fail_queue'] = 0;
function registered_servers(): array { return [1 => ['name' => 'One'], 2 => ['name' => 'Two'], 3 => ['name' => 'Three'], 4 => ['name' => 'Four']]; }
function rotation_dir(int $sid): ?string { return $GLOBALS['dirs'][$sid] ?? null; }
function map_files_members(int $sid): array { return $sid === 1 ? [2, 3] : []; }
function rot_label(string $en, string $pl): string { return $en; }
function rotation_input_error(string $text): void { throw new DomainException($text); }
function rotation_log(int $sid, array $entry): void { $GLOBALS['log'][] = [$sid, implode(',', $entry['maps'])]; }
function read_json_file(string $path, array $default = [], int $depth = 64): array { return is_file($path) ? json_decode((string) file_get_contents($path), true) : $default; }
function rotation_job_state(string $dir, string $id): array
{
    if (is_file($dir . '/inbox/' . $id . '.json')) return ['status' => 'waiting'];
    if (is_file($dir . '/inbox/' . $id . '.work')) return ['status' => 'taken'];
    return ['status' => read_json_file($dir . '/jobs/' . $id . '.json')['status'] ?? 'gone'];
}
function rotation_queue(string $dir, array $job, ?string $id = null): string
{
    if ($GLOBALS['fail_queue'] > 0 && $dir === $GLOBALS['dirs'][$GLOBALS['fail_queue']]) throw new RuntimeException('No space left on device');
    file_put_contents($dir . '/inbox/' . $id . '.json', json_encode(['id' => $id] + $job));
    return (string) $id;
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
// what a server's exchange holds: [archives, jobs waiting, jobs taken]
function held(int $sid): array
{
    $d = $GLOBALS['dirs'][$sid] . '/inbox/';
    return [count(glob($d . '*.zip')), count(glob($d . '*.json')), count(glob($d . '*.work'))];
}
function attempt(array $choice = ['ctf_A' => 'rotation', 'ctf_B' => 'skip'], ?array &$sent = null): ?string
{
    $GLOBALS['log'] = [];
    try {
        $sent = rotation_package_copies($GLOBALS['dirs'][1], 1, str_repeat('a', 32), $choice);
        return null;
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

try {
    file_put_contents($GLOBALS['dirs'][1] . '/inbox/' . str_repeat('a', 32) . '.zip', str_repeat('PK', 1000));
    $_POST['servers'] = ['2', '3', '4'];

    // the last server cannot take the copy: nothing is queued anywhere, the copies made go
    rename($GLOBALS['dirs'][4] . '/inbox', $GLOBALS['dirs'][4] . '/inbox-gone');
    check(attempt() === 'The package could not be copied to Four.', 'a copy that fails is said');
    check(held(2) === [0, 0, 0] && held(3) === [0, 0, 0], 'no server got a copy or a job');
    rename($GLOBALS['dirs'][4] . '/inbox-gone', $GLOBALS['dirs'][4] . '/inbox');

    // the job of a later server cannot be written: the jobs queued before it are taken back with their copies
    $GLOBALS['fail_queue'] = 3;
    check(attempt() === 'No space left on device', 'a job that cannot be written is said');
    check(held(2) === [0, 0, 0] && held(3) === [0, 0, 0] && held(4) === [0, 0, 0], 'the jobs and copies of this try are taken back');
    $GLOBALS['fail_queue'] = 0;

    // all well: one copy and one job on each server, the same at a second try
    check(attempt(sent: $first) === null, 'the copies go');
    check(held(2) === [1, 1, 0] && held(3) === [1, 1, 0] && held(4) === [1, 1, 0], 'one copy and one job a server');
    check($GLOBALS['log'] === [[2, 'ctf_A'], [3, 'ctf_A'], [4, 'ctf_A']], 'the history of each server names the maps it got');
    check(attempt(sent: $again) === null && $again === $first && held(2) === [1, 1, 0] && held(3) === [1, 1, 0] && held(4) === [1, 1, 0] && $GLOBALS['log'] === [],
        'a second try queues no server twice and writes no second line');

    // the game host of server 1 refused the approval, the next one chooses other maps: server 2 has done the first copy, server
    // 3 is at work on it, on server 4 it still waits
    $answer = static function (int $sid, string $id, string $status): void {
        $d = $GLOBALS['dirs'][$sid];
        @unlink($d . '/inbox/' . $id . '.json');
        @unlink($d . '/inbox/' . $id . '.zip');
        file_put_contents($d . '/jobs/' . $id . '.json', json_encode(['status' => $status]));
    };
    $answer(2, $first[2], 'ok');
    rename($GLOBALS['dirs'][3] . '/inbox/' . $first[3] . '.json', $GLOBALS['dirs'][3] . '/inbox/' . $first[3] . '.work');
    check(attempt(['ctf_A' => 'rotation', 'ctf_B' => 'files'], $both) === null && !array_intersect($both, $first), 'another choice is another job');
    check(held(2) === [1, 1, 0] && held(3) === [2, 1, 1] && held(4) === [1, 1, 0], 'a copy that waits makes way for it, one at work stays');
    check(rotation_job_state($GLOBALS['dirs'][4], $first[4]) === ['status' => 'gone'], 'the older choice is taken back');
    $job = read_json_file($GLOBALS['dirs'][4] . '/inbox/' . $both[4] . '.json');
    check($job['maps'] === ['ctf_A' => 'files', 'ctf_B' => 'files'] && $GLOBALS['log'][2] === [4, 'ctf_A,ctf_B'], 'the job and the history have the new choice');
    // the first choice again: server 2 has it already, the others get it anew or go on with it
    check(attempt(sent: $back) === null && $back[2] === $first[2] && $back[3] === $first[3] && $back[4] === $first[4], 'the same choice has the same job');
    check(held(2) === [0, 0, 0] && held(3) === [1, 0, 1] && held(4) === [1, 1, 0] && $GLOBALS['log'] === [[4, 'ctf_A']], 'only what did not go before goes');

    // a copy that failed on its server goes again
    $answer(4, $first[4], 'error');
    check(attempt(sent: $retry) === null && $retry[4] !== $first[4] && held(4) === [1, 1, 0], 'after a failure the same choice is sent once more');
    check(attempt(sent: $same) === null && $same == $retry && held(4) === [1, 1, 0], 'and only once');

    // the approval of the package itself fails afterwards: the copies not taken yet go back, a taken one stays
    rotation_package_copies_undo($retry);
    check(held(3) === [1, 0, 1] && held(4) === [0, 0, 0], 'a failed approval takes back the copies their game hosts have not taken');

    // a replaced map: the confirmation goes to the servers with shared map files only, and only when it was given
    $confirmed = static fn(array $sent): array => array_map(static fn(int $to, string $id): bool
        => read_json_file($GLOBALS['dirs'][$to] . '/inbox/' . $id . '.json')['confirm_updates'] ?? false, array_keys($sent), $sent);
    $all = ['ctf_A' => 'files', 'ctf_B' => 'rotation'];
    unlink($GLOBALS['dirs'][3] . '/inbox/' . $first[3] . '.work');
    check(attempt($all, $plain) === null && $confirmed($plain) === [false, false, false], 'no confirmation, none sent');
    $_POST['confirm_updates'] = '1';
    check(attempt($all, $sent) === null && $confirmed($sent) === [true, true, false], 'replaced on the servers with shared map files too');
    check($plain[4] === $sent[4] && !array_intersect_key(array_flip($plain), array_flip(array_slice($sent, 0, 2))), 'another confirmation is another job there');
} finally {
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($all as $f) {
        if ($f->isFile()) @unlink($f->getPathname()); else @rmdir($f->getPathname());
    }
    @rmdir($root);
}
echo "Package copies OK\n";
