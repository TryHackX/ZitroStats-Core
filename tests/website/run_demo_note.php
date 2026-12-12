<?php
// php tests/website/run_demo_note.php: 7.8.1. The review of a waiting run says when its replay cannot show grenades, kits,
// grenade boxes and flags (website/lib/run_review.php run_demo_note): the server demo has not reached the website yet
// (a note replay.js hides once the viewer has loaded it, with a refresh link), or the server was not recording. No
// note for a decided run, a run whose demo is in, or a website without the table of demos. Its words in both languages.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/run_review.php';
require __DIR__ . '/../../website/lib/lang_781.php';

$GLOBALS['tables'] = true;
$GLOBALS['demos'] = [];

function has_table(string $t): bool { return $GLOBALS['tables'] && $t === 'zs_climb_demos'; }
function has_demo(int $run): bool { return in_array($run, $GLOBALS['demos'], true); }
function site_icon(string $key): string { return '<i class="icon-' . $key . '"></i>'; }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function t(string $key, ...$args): string { return '{' . $key . '}'; }

$fails = 0;
function check(string $name, bool $ok): void
{
    global $fails;
    echo ($ok ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$ok) $fails++;
}

$waiting = ['run_id' => 319, 'status' => 'pending', 'demo' => 'climb-2026-12-12-17.sdm'];
$refresh = '/index.php?s=1&p=admin&a=run&run=319&check=1#run-decision';

$note = run_demo_note($waiting, $refresh);
check('a waiting run whose demo is on its way: the note', str_contains($note, '{demo_wait_title}') && str_contains($note, '{demo_wait_text}'));
check('the viewer finds it by the run (replay.js hides it once the demo is in)', str_contains($note, 'data-demo-wait="319"'));
check('the refresh link, escaped', str_contains($note, 'href="/index.php?s=1&amp;p=admin&amp;a=run&amp;run=319&amp;check=1#run-decision"')
    && str_contains($note, '{demo_wait_refresh}'));
check('the look of a warning', str_contains($note, 'class="decision-pending demo-wait"') && str_contains($note, 'icon-warn'));

$GLOBALS['demos'] = [319];
check('the demo is in: no note', run_demo_note($waiting, $refresh) === '');
$GLOBALS['demos'] = [];

$none = run_demo_note(['run_id' => 320, 'status' => 'pending', 'demo' => ''], $refresh);
check('the server was not recording: its own note', str_contains($none, '{demo_none_title}') && str_contains($none, '{demo_none_text}'));
check('that note waits for nothing: no refresh, nothing for the viewer to hide', !str_contains($none, 'data-demo-wait') && !str_contains($none, '<a '));

foreach (['approved', 'rejected', 'superseded'] as $status) {
    check("a $status run: no note", run_demo_note(['status' => $status] + $waiting, $refresh) === '');
}
check('no run number: no note', run_demo_note(['run_id' => 0] + $waiting, $refresh) === '');
$GLOBALS['tables'] = false;
check('a website without the table of demos: no note', run_demo_note($waiting, $refresh) === '');
$GLOBALS['tables'] = true;

$words = lang_words_781();
$keys = ['demo_wait_title', 'demo_wait_text', 'demo_wait_refresh', 'demo_none_title', 'demo_none_text'];
foreach (['en', 'pl'] as $lang) {
    $missing = array_filter($keys, static fn(string $k): bool => trim((string) ($words[$lang][$k] ?? '')) === '');
    check("the words in $lang", !$missing && count($words[$lang]) === count($keys));
}

echo $fails ? "FAILED: $fails" . PHP_EOL : 'all passed' . PHP_EOL;
exit($fails ? 1 : 0);
