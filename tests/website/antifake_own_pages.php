<?php
// php tests/website/antifake_own_pages.php: 7.12.1 (the owner's review of 7.12.0, point 4). "My AntiFake data": the
// answer says when it was made and until when it is kept, a player may ask again while an answer is shown (within 3
// asks an hour: how many are left, or when the next one is possible), and the names and the visits of an account come
// in pages (an answer holds up to 1000 visits and 100 names; 7.12.0 showed 200 visits and every name at once, the rest
// as "and N older visits" only). pages/account_antifake.php with the database answers made up.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/pages/account_antifake.php';

$GLOBALS['ask'] = [];
function cfg(string $k, $d = null) { return $d; }
function all_servers_view(): bool { return false; }
function t(string $k, ...$a): string { return $a ? $k . '(' . implode('|', $a) . ')' : $k; }
function site_icon(string $k): string { return '<i ' . $k . '></i>'; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="x">'; }
function row(string $sql, array $args = []): ?array { return str_contains($sql, 'zs_afpub_own_asks') ? $GLOBALS['ask'] : $GLOBALS['answer']; }
function rows(string $sql, array $args = []): array
{
    return array_map(static fn(string $k, int $v): array => ['name' => $k, 'value' => $v], array_keys($GLOBALS['state']), $GLOBALS['state']);
}
function val(string $sql, array $args = []) { return $GLOBALS['open']; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return false; }
function site_state_path(string $f): string { return $f; }
function read_json_file(string $p): array { return ['own_view' => true]; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}
function show(array $data, array $get = []): string
{
    $_GET = $get;
    ob_start();
    afpub_own_show($data);
    return (string) ob_get_clean();
}
function cells(string $html, string $id): array
{
    // the first cells of the rows of the table under the heading $id
    $part = substr($html, (int) strpos($html, 'id="' . $id . '"'));
    $part = substr($part, 0, (int) strpos($part, '</table>'));
    preg_match_all('/<tr><td class="cell-main">([^<]*)</', $part, $m);
    return $m[1];
}

// one account: 120 visits (newest first) and 45 names
$visits = [];
for ($i = 0; $i < 120; $i++) $visits[] = [sprintf('2026-12-%02d %02d:00:00', 15 - intdiv($i, 24), 23 - $i % 24), 600, 'PL', '198.18.x.x'];
$names = [];
for ($i = 1; $i <= 45; $i++) $names[] = ['Name' . $i, '2026-01-01 10:00:00', '2026-12-01 10:00:00'];
$data = ['made' => '2026-12-15 20:00:00', 'accounts' => [['no' => 7, 'name' => 'Ola', 'names' => $names, 'visits' => $visits]], 'keep' => []];

$html = show($data);
check(count(cells($html, 'af-own-0-visits')) === 50 && cells($html, 'af-own-0-visits')[0] === '2026-12-15 23:00', 'the first page: the 50 newest visits');
check(count(cells($html, 'af-own-0-names')) === 20 && cells($html, 'af-own-0-names')[0] === 'Name1', 'and the first 20 names');
check(str_contains($html, 'af_own_range(1|50|120)') && str_contains($html, 'af_own_range(1|20|45)'), 'each list says which of how many it shows');
check(str_contains($html, 'v0=3') && str_contains($html, 'n0=3') && str_contains($html, '#af-own-0-visits'), 'pages of both lists, back at their own heading');
check(str_contains($html, 'af_own_visits(120)') && str_contains($html, 'af_own_names_n(45)'), 'the headings count everything in the answer');
$html = show($data, ['v0' => '3', 'n0' => '2']);
check(cells($html, 'af-own-0-visits')[0] === '2026-12-11 19:00' && count(cells($html, 'af-own-0-visits')) === 20, 'the third page of the visits: 101-120');
check(cells($html, 'af-own-0-names')[0] === 'Name21', 'the names on their second page at the same time');
check(str_contains($html, 'af_own_range(101|120|120)') && preg_match('/href="[^"]*n0=2[^"]*v0=2|href="[^"]*v0=2[^"]*n0=2/', $html) === 1,
    'turning the visits keeps the page of the names');
$html = show($data, ['v0' => '999']);
check(cells($html, 'af-own-0-visits')[0] === '2026-12-11 19:00', 'a page past the end shows the last one');
$small = ['accounts' => [['no' => 1, 'name' => 'A', 'names' => [['N', null, null]], 'visits' => [['2026-12-15 10:00:00', 60, 'PL', 'x']]]], 'keep' => []];
check(!str_contains(show($small), 'class="pager"') && !str_contains(show($small), 'af_own_range'), 'short lists have no pages');

// the bans of the Steam account: the counts, "not known yet" when Steam never answered, the ones known from before with a
// word that they may be old; an answer the worker made before its update says only the counts
$bans = static fn(array $known): string => show(['accounts' => [['no' => 1, 'name' => 'A',
    'steam' => $known + ['persona' => 'P', 'country' => 'PL', 'created' => '2020-01-01 10:00:00', 'vac' => 1, 'game' => 0, 'days' => 5]]], 'keep' => []]);
foreach ([['bans' => ''], []] as $known) check(str_contains($bans($known), 'af_own_bans(1|0)</dd>'), 'the bans Steam said');
check(str_contains($bans(['bans' => 'unknown']), 'af_own_bans_unknown</dd>') && !str_contains($bans(['bans' => 'unknown']), 'af_own_bans('), 'no number where Steam never answered');
check(str_contains($bans(['bans' => 'old']), 'af_own_bans(1|0) af_own_bans_old</dd>'), 'a ban known from before, perhaps out of date');

// asking again: with an answer shown, the asks left this hour; at the limit, when the next one is possible
$GLOBALS['ask'] = ['n' => 1, 'wait' => 3000];
$form = afpub_own_ask_form(str_repeat('a', 64), true);
check(str_contains($form, 'value="afdata"') && str_contains($form, 'af_own_refresh') && str_contains($form, 'af_own_left(2|3)'), 'an answer shown: "Ask again", 2 of 3 left');
$GLOBALS['ask'] = ['n' => 0, 'wait' => null];
$form = afpub_own_ask_form(str_repeat('a', 64), false);
check(str_contains($form, 'class="primary"') && str_contains($form, 'af_own_button') && str_contains($form, 'af_own_left(3|3)'), 'no answer: the first ask, 3 of 3');
$GLOBALS['ask'] = ['n' => 3, 'wait' => 1200];
$t0 = time();
$form = afpub_own_ask_form(str_repeat('a', 64), true);
check(!str_contains($form, '<button') && (str_contains($form, 'af_own_next(' . date('H:i', $t0 + 1259) . ')') || str_contains($form, 'af_own_next(' . date('H:i', time() + 1259) . ')')), 'the limit reached: no button, the time of the next ask');
check(afpub_own_ago(30) === 'soc_now' && afpub_own_ago(185) === 'soc_ago_min(3)', 'the age of an answer in words');

// the whole tab: a worker that stands still or an ask it does not get to must not refresh the page for ever
$tab = static function (int $stateAge, ?int $askAge, bool $answer): string {
    $GLOBALS['state'] = ['own' => 1, 'updated' => time() - $stateAge];
    $GLOBALS['open'] = $askAge;
    $GLOBALS['answer'] = $answer ? ['data' => json_encode(['accounts' => [['no' => 7, 'name' => 'Ola']], 'keep' => []]), 'made_at' => '2026-12-15 20:00:00',
        'expires_at' => '2026-12-15 20:10:00', 'age' => 120] : null;
    $GLOBALS['ask'] = ['n' => 1, 'wait' => 3000];
    afpub_state(true);
    ob_start();
    afpub_own_tab(['owner' => str_repeat('a', 64), 'member' => []]);
    return (string) ob_get_clean();
};
$sees = static fn(string $html): array => array_values(array_filter(['data-refresh-wait', 'af_own_waiting', 'af_own_down', 'value="afdata"', '>Ola '], static fn(string $w): bool => str_contains($html, $w)));
check($sees($tab(30, 5, false)) === ['data-refresh-wait', 'af_own_waiting'], 'a fresh ask: the page waits and refreshes itself');
check($sees($tab(30, 200, false)) === ['af_own_waiting'], 'an ask of more than three minutes: it still waits, the page no longer refreshes itself');
check($sees($tab(30, null, true)) === ['value="afdata"', '>Ola '], 'an answer, and the button to ask again');
check($sees($tab(700, 5, false)) === ['af_own_down'], 'no sign of the worker for ten minutes: said so, no button, no refresh');
check($sees($tab(700, null, true)) === ['af_own_down', '>Ola '], 'an answer that is still valid is shown all the same');
check(str_contains(afpub_own_ask(['profiles' => []], ['owner' => 'x']), 'af_own_down'), 'and no ask goes in');
echo "AntiFake own pages OK\n";
