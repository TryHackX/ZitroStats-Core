<?php
// php tests/website/rotation_job_state.php: 7.7.0 (audit WWW-25). After the undo window of a removal from the rotation
// the page no longer says "Removed" by its own clock: it asks what became of the job (lib/rotation.php
// rotation_job_state, ?p=admin&a=maplist&job=..) and says what the game host answered - removed, refused with
// its words, or cancelled - and "not confirmed" while no answer comes (a stopped worker). The exchange of the game host
// is a folder in the temporary directory; the script of the page is checked for the same rules.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/rotation.php';

function read_json_file(string $file, array $default = [], int $depth = 8): array
{
    $v = is_file($file) ? json_decode((string) file_get_contents($file), true, $depth) : null;
    return is_array($v) ? $v : $default;
}

$dir = sys_get_temp_dir() . '/zs-rotjob-' . bin2hex(random_bytes(6));
mkdir($dir . '/inbox', 0777, true);
mkdir($dir . '/jobs', 0777, true);
$id = str_repeat('ab', 16);
try {
    // the removal waits (its undo window, or a stopped worker after it): waiting, however long
    file_put_contents("$dir/inbox/$id.json", json_encode(['id'=>$id, 'action'=>'remove', 'name'=>'ctf_A', 'not_before'=>time() - 600]));
    check(rotation_job_state($dir, $id) === ['status'=>'waiting'], 'a removal the game host has not taken: waiting (never "removed")');
    // taken by the game host
    rename("$dir/inbox/$id.json", "$dir/inbox/$id.work");
    check(rotation_job_state($dir, $id) === ['status'=>'taken'], 'taken by the game host: taken');
    // refused, with its words
    file_put_contents("$dir/jobs/$id.json", json_encode(['status'=>'error', 'message'=>'ctf_A is not in the rotation']));
    unlink("$dir/inbox/$id.work");
    check(rotation_job_state($dir, $id) === ['status'=>'error', 'message'=>'ctf_A is not in the rotation'], 'refused: error with the words of the game host');
    // done
    file_put_contents("$dir/jobs/$id.json", json_encode(['status'=>'ok', 'action'=>'remove']));
    check(rotation_job_state($dir, $id) === ['status'=>'ok', 'message'=>''], 'done: ok');
    // cancelled by a Restore: neither a job nor a result
    unlink("$dir/jobs/$id.json");
    check(rotation_job_state($dir, $id) === ['status'=>'gone'], 'cancelled: gone');
    check(rotation_job_state($dir, '../../x') === ['status'=>'gone'], 'a name that is no job: gone');
} finally {
    foreach (['inbox', 'jobs'] as $sub) {
        foreach (glob("$dir/$sub/*") ?: [] as $f) @unlink($f);
        @rmdir("$dir/$sub");
    }
    @rmdir($dir);
}

// the script: the end of the countdown waits for the answer; "Removed" only for ok
// read with either line ending (a Windows checkout has CRLF)
$js = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../website/assets/app.js'));
$countdown = substr($js, (int) strpos($js, 'function countdown(form, button, answer)'), 4000);
check(str_contains($countdown, "clearInterval(timer);\n      settle();"), 'the end of the countdown waits for the game host');
check(str_contains($countdown, 'follow(form, answer.job, function (status, words) {') && str_contains($countdown, "if (status === 'ok') {"), 'it asks for the state of the job');
// the panel is asked with a link; the window of a map asks its own page (tests/website/map_change.php)
$follow = substr($js, (int) strpos($js, 'function follow(form, job, tell)'), 1500);
check(str_contains($follow, "address.searchParams.set('job', job)"), 'the panel is asked with a link');
$window = substr($js, (int) strpos($js, 'function setupMapChange()'), 9000);
check(str_contains($window, "'job'") && str_contains((string) file_get_contents(__DIR__ . '/../../website/pages/mapchange.php'), "'job'"), 'and the window asks its page');
check(substr_count($countdown, 'rotation-done') === 1 && strpos($countdown, 'rotation-done') > strpos($countdown, "if (status === 'ok') {"),
    '"Removed" only after the answer ok');
check(str_contains($countdown, 'T.unconfirmed') && str_contains($countdown, "status === 'gone'"), 'no answer: unconfirmed; cancelled: the button again');
echo "Rotation job state OK\n";
