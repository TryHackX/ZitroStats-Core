<?php
// php tests/website/run_demo_note.php: 7.8.1. The review of a waiting run says when its replay cannot show grenades, kits,
// grenade boxes and flags (website/lib/run_review.php run_demo_note): the server demo has not reached the website yet
// (a note replay.js hides once the viewer has loaded it, with a refresh link), or the server was not recording. No
// note for a decided run, a run whose demo is in, or a website without the table of demos. Its words in both languages.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/run_review.php';

$GLOBALS['tables'] = true;
$GLOBALS['demos'] = [];

function has_table(string $t): bool { return $GLOBALS['tables'] && $t === 'zs_climb_demos'; }
function has_demo(int $run): bool { return in_array($run, $GLOBALS['demos'], true); }
function site_icon(string $key): string { return '<i class="icon-' . $key . '"></i>'; }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function t(string $key, ...$args): string { return '{' . $key . '}'; }

$waiting = ['run_id' => 319, 'status' => 'pending', 'demo' => 'climb-2026-12-12-17.sdm'];
$refresh = '/index.php?s=1&p=admin&a=run&run=319&check=1#run-decision';

$note = run_demo_note($waiting, $refresh);
check(str_contains($note, '{demo_wait_title}') && str_contains($note, '{demo_wait_text}'), 'a waiting run whose demo is on its way: the note');
check(str_contains($note, 'data-demo-wait="319"'), 'the viewer finds it by the run (replay.js hides it once the demo is in)');
check(str_contains($note, 'href="/index.php?s=1&amp;p=admin&amp;a=run&amp;run=319&amp;check=1#run-decision"')
    && str_contains($note, '{demo_wait_refresh}'), 'the refresh link, escaped');
check(str_contains($note, 'class="decision-pending demo-wait"') && str_contains($note, 'icon-warn'), 'the look of a warning');

$GLOBALS['demos'] = [319];
check(run_demo_note($waiting, $refresh) === '', 'the demo is in: no note');
$GLOBALS['demos'] = [];

$none = run_demo_note(['run_id' => 320, 'status' => 'pending', 'demo' => ''], $refresh);
check(str_contains($none, '{demo_none_title}') && str_contains($none, '{demo_none_text}'), 'the server was not recording: its own note');
check(!str_contains($none, 'data-demo-wait') && !str_contains($none, '<a '), 'that note waits for nothing: no refresh, nothing for the viewer to hide');

foreach (['approved', 'rejected', 'superseded'] as $status) {
    check(run_demo_note(['status' => $status] + $waiting, $refresh) === '', "a $status run: no note");
}
check(run_demo_note(['run_id' => 0] + $waiting, $refresh) === '', 'no run number: no note');
$GLOBALS['tables'] = false;
check(run_demo_note($waiting, $refresh) === '', 'a website without the table of demos: no note');
$GLOBALS['tables'] = true;

$words = array_filter(require __DIR__ . '/../../website/lib/lang_runs.php', static fn(string $k): bool => (bool) preg_match('/^demo_(wait_|none_t)/', $k), ARRAY_FILTER_USE_KEY);
$keys = ['demo_wait_title', 'demo_wait_text', 'demo_wait_refresh', 'demo_none_title', 'demo_none_text'];
foreach (['en', 'pl'] as $i => $lang) {
    $missing = array_filter($keys, static fn(string $k): bool => trim((string) ($words[$k][$i] ?? '')) === '');
    check(!$missing && count($words) === count($keys), "the words in $lang");
}

echo "Run demo note OK\n";
