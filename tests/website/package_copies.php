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
function rot_label(string $en, string $pl): string { return $en; }
function rotation_input_error(string $text): void { throw new DomainException($text); }
function rotation_log(int $sid, array $entry): void {}
function rotation_job_known(string $dir, string $id): bool
{
    foreach (['/inbox/' . $id . '.json', '/inbox/' . $id . '.work', '/jobs/' . $id . '.json'] as $file) if (is_file($dir . $file)) return true;
    return false;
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
function attempt(): ?string
{
    try {
        rotation_package_copies($GLOBALS['dirs'][1], 1, str_repeat('a', 32), ['ctf_A' => 'rotation', 'ctf_B' => 'skip']);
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
    check(attempt() === null, 'the copies go');
    check(held(2) === [1, 1, 0] && held(3) === [1, 1, 0] && held(4) === [1, 1, 0], 'one copy and one job a server');
    check(attempt() === null && held(2) === [1, 1, 0] && held(3) === [1, 1, 0] && held(4) === [1, 1, 0], 'a second try queues no server twice');

    // the approval of the package itself fails afterwards: the copies not taken yet go back, a taken one stays
    $sent = [];
    foreach ([2, 3, 4] as $sid) $sent[$sid] = rotation_package_copy_id(str_repeat('a', 32), 1, $sid);
    rename($GLOBALS['dirs'][2] . '/inbox/' . $sent[2] . '.json', $GLOBALS['dirs'][2] . '/inbox/' . $sent[2] . '.work');
    rotation_package_copies_undo($sent);
    check(held(2) === [1, 0, 1] && held(3) === [0, 0, 0] && held(4) === [0, 0, 0], 'a failed approval takes back the copies their game hosts have not taken');
} finally {
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($all as $f) {
        if ($f->isFile()) @unlink($f->getPathname()); else @rmdir($f->getPathname());
    }
    @rmdir($root);
}
echo "Package copies OK\n";
