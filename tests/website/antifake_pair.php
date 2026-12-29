<?php
// php tests/website/antifake_pair.php: 7.23.0 (R5-13). The page of a pair of accounts says in plain sentences what speaks for
// one person, what against it and what the data do not say: each fact comes with its counts and in the right column, two
// accounts of one name are told apart by their numbers, and nothing is made up of data there are not. No database.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';

function is_admin(): bool
{
    return true;
}
function cfg(string $k, $d = null)
{
    return $d;
}
const ZS_ROOT = AFT_ROOT . '/website';
require_once AFT_ROOT . '/website/lib/util.php';
require_once AFT_ROOT . '/website/lib/lang.php';
require_once AFT_ROOT . '/website/lib/antifake.php';
require_once AFT_ROOT . '/website/lib/antifake_query.php';
require_once AFT_ROOT . '/website/pages/antifake_multi.php';

$account = static fn(int $no, string $name, array $more = []): array => $more + ['id' => $no + 1, 'name' => $name, 'state' => 0, 'steam' => '', 'computers' => 1, 'addresses' => 1, 'arch' => null];
$live = ['handovers' => 0, 'overlaps' => 0, 'days_both' => 0, 'days_a' => 20, 'days_b' => 9, 'day_turns' => 0, 'days_from' => '2025-12-30'];
$pair = static fn(array $x, array $y, array $more = [], array $patterns = [], array $link = []): array => $more
    + ['accounts' => [$x, $y], 'names' => [], 'shared' => [], 'places' => [], 'countries' => [], 'gaps' => [], 'archive' => true, 'window' => 365,
        'link' => $link + ['bits' => 0, 'score' => 0, 'name_sim' => 0, 'live' => $patterns + $live]];
$both = static fn(int $kind, string $value, int $a, int $b, int $accounts = 2): array => ['kind' => $kind, 'value' => $value, 'logins_a' => $a, 'logins_b' => $b, 'accounts' => $accounts];
$year = '2025-12-30';

// ---------------- one person: the same computer, one name, switches of account ----------------
$f = af_pair_facts($pair($account(11, 'Kowal', ['steam' => 'S1']), $account(23, 'Nowak'), ['shared' => [$both(AF_KIND_COMPUTER, 'PC1', 12, 5), $both(AF_KIND_ADDRESS, '1.2.3.4', 3, 1, 7), $both(AF_KIND_ADDRESS, '1.2.3.5', 4, 2, 9),
    $both(AF_KIND_NAME, 'Major', 1, 1)]], ['handovers' => 3, 'day_turns' => 4], ['name_sim' => 80]), $year);
$for = implode("\n", $f['for']);
check(str_contains($for, 'The same computer. Logins from it: Kowal – 12, Nowak – 5.'), 'one shared computer with the logins of both');
check(str_contains($for, 'Shared addresses: 2. Logins from them: Kowal – 7, Nowak – 3. Accounts that have it: at least 7'), 'two shared addresses: the logins added up, and that at least 7 accounts have them');
check(!str_contains(explode("\n", $for)[0], 'Accounts that have it'), 'a computer of these two alone carries no such note');
check(str_contains($for, 'Both played under the name: Major.') && !str_contains($for, 'Similar names'), 'a name both used, instead of how alike the present ones are');
check(str_contains($for, '3 times one account came in at most 10 minutes after the other had left.'), 'the switches of account');
check(str_contains($for, 'Never on the same day. Days with play: Kowal – 20, Nowak – 9. Their days take turns.'), 'never on the same day, the days taking turns');
check($f['against'] === [], 'nothing against it is made up: ' . implode(' | ', $f['against']));
check($f['unknown'] === ['No Steam account is known: Nowak.'], 'one account without Steam: there is nothing to compare');

// ---------------- two people: at once in the game, nothing in common ----------------
$f = af_pair_facts($pair($account(11, 'Kowal', ['steam' => 'S1', 'computers' => 3, 'addresses' => 12]), $account(23, 'Nowak', ['steam' => 'S2', 'computers' => 2, 'addresses' => 4]),
    ['countries' => [12 => ['PL'], 24 => ['CZ', 'DE']]], ['overlaps' => 1, 'days_both' => 6]), $year);
check($f['for'] === [], 'nothing for it is made up: ' . implode(' | ', $f['for']));
check($f['against'] === ['1 time both were in the game at once, for at least 2 minutes.', 'Each has a Steam account of its own.',
    'Not one computer in common. Known computers: Kowal – 3, Nowak – 2.', 'Neither an address nor a network in common. Known addresses: Kowal – 12, Nowak – 4.',
    'Different countries: Kowal – PL, Nowak – CZ, DE.'], 'the time played together comes first, then what is not shared: ' . implode(' | ', $f['against']));
check($f['unknown'] === [], 'whole data: nothing is unknown');
$f = af_pair_facts($pair($account(11, 'Kowal'), $account(23, 'Nowak'), ['countries' => [12 => ['PL', 'DE'], 24 => ['DE']]], [], ['bits' => AF_LINK_NETWORK]), $year);
check(in_array('Addresses of one network (/24), but never the same address.', $f['for'], true) && !str_contains(implode($f['against']), 'address'), 'a shared network speaks for it, not a missing address against it');
check(!str_contains(implode($f['against']), 'countries'), 'a country in common: the others are no sign');

// ---------------- what is not known ----------------
$f = af_pair_facts($pair($account(11, 'Kowal', ['computers' => 0, 'addresses' => 0, 'arch' => ['hold' => 1]]), $account(23, '', ['state' => 1]),
    ['archive' => false, 'gaps' => ['2026-01-02 2026-01-05' => [0, 1], '2025-01-01 2025-01-03' => [0]]], ['days_a' => 1, 'days_b' => 0, 'days_from' => '2026-03-01', 'handovers' => 0]), $year);
check($f['for'] === [] && $f['against'] === [], 'accounts without data say nothing for or against');
$said = implode("\n", $f['unknown']);
check(str_contains($said, 'Kowal: This number looks given anew') && str_contains($said, '#23: The account is empty'), 'a held account and an empty one are named');
check(str_contains($said, 'Too few days with play') && str_contains($said, 'Kowal – 1, #23 – 0.') && str_contains($said, 'from 2026-03-01 on'), 'few days, and from when the visits are known');
check(!str_contains($said, '2026-01-02') && !str_contains($said, '2025-01-01'), 'a break before that day is not worth a word');
$f = af_pair_facts($pair($account(11, 'Kowal'), $account(23, 'Nowak'), ['gaps' => ['2026-01-02 2026-01-05' => [0, 1]]]), $year);
check(in_array('The archive had a break from 2026-01-02 to 2026-01-05: visits of Kowal, Nowak may be missing.', $f['unknown'], true), 'a break within the window names both');

// ---------------- two accounts of one name ----------------
check(af_pair_labels([$account(82, 'You Got Served!'), $account(284, 'you got served!')]) === ['You Got Served! #82', 'you got served! #284'], 'one name written two ways: the numbers tell the two apart');
check(af_pair_labels([$account(11, 'Kowal'), $account(23, '')]) === ['Kowal', '#23'], 'an account without a name is its number');

// ---------------- Polish ----------------
$t = require AFT_ROOT . '/website/lib/lang_antifake.php';
foreach ($t as $key => $words) {
    if (!str_starts_with($key, 'af_pair_')) continue;
    preg_match_all('/%(?:\d\$)?s/', $words[0], $en);
    preg_match_all('/%(?:\d\$)?s/', $words[1], $pl);
    sort($en[0]);
    sort($pl[0]);
    check($en[0] === $pl[0], "$key has the same places for values in both languages");
}

echo "antifake pair: the facts for and against with their counts, nothing made up, what is not known named\n";
