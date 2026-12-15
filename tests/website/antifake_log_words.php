<?php
// php tests/website/antifake_log_words.php: 7.12.1 (the owner's review of 7.12.0, point 6). AntiFake -> System ->
// Journal shows its details in words of the page's language where the panel wrote keys (the switches, the privacy, a
// resend, the worker's "ask N" of My AntiFake data), the stored text in the tooltip, anything else as it was; Multi
// accounts -> To check: the column of the days names its three numbers and the window's first day says what it is, and
// the column of the last plays shows the day for both accounts (the time and how long ago in the tooltip). The
// functions of pages/antifake.php, taken out of the file, with the real words of lib/lang*.php.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';
require_once AFT_ROOT . '/website/lib/lang.php';

$GLOBALS['ZS_LANG'] = 'pl';
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }
function af_game_now(): int { return (int) af_unix('2026-12-15 20:00:00'); }
function af_today(): string { return '2026-12-15'; }
$src = (string) file_get_contents(AFT_ROOT . '/website/pages/antifake.php');
foreach (['af_log_detail', 'af_th_tip', 'af_when_day', 'af_when', 'af_days_cell'] as $fn) {
    check(preg_match('/\nfunction ' . $fn . '\(.*?\n}\n/s', $src, $m) === 1, "$fn is in pages/antifake.php");
    eval($m[0]);
}
function ok(bool $c, string $what): void
{
    check($c, $what);
    echo "[ OK ] $what\n";
}
$plain = static fn(string $html): string => html_entity_decode(strip_tags($html), ENT_QUOTES);

// the journal
$site = 'pub_visitors=1 pub_unknown_ok=1 rows=100 own_view=1';
$pl = af_log_detail('site', $site);
ok($plain($pl) === 'Lista ostatnio odwiedzających: wł. · Lista bez ustawień serwerów (potwierdzone): wł. · Najwyżej wierszy: 100 · Moje dane AntiFake: wł.', 'the switches in Polish: ' . $plain($pl));
ok(str_contains($pl, 'title="' . $site . '"'), 'the stored text in the tooltip');
ok($plain(af_log_detail('site', 'pub_visitors=0 pub_unknown_ok=0 rows=40 own_view=0')) === 'Lista ostatnio odwiedzających: wył. · Lista bez ustawień serwerów (potwierdzone): wył. · Najwyżej wierszy: 40 · Moje dane AntiFake: wył.', 'off in Polish');
ok($plain(af_log_detail('own_view', 'ask 12')) === 'Prośba nr 12 gracza o jego własne dane („Moje dane AntiFake”): to konto było w odpowiedzi', 'the worker\'s "ask 12" in Polish');
ok($plain(af_log_detail('site', 'mask=1 reveal=10 audit=90')) === 'Maskowanie domyślnie: wł. · Pełne dane przez (minuty): 10 · Przechowuj dziennik (dni): 90', 'the privacy in Polish');
ok($plain(af_log_detail('site', 'resend')) === 'Przełączniki wysłane ponownie do usługi w tle', 'a resend in Polish');
$GLOBALS['ZS_LANG'] = 'en';
ok($plain(af_log_detail('site', $site)) === 'List of the last visitors: on · The list without the servers\' settings (confirmed): on · Rows at most: 100 · My AntiFake data: on', 'the switches in English');
ok($plain(af_log_detail('own_view', 'ask 7')) === 'Request no. 7 of a player for his own data (My AntiFake data): this account was in the answer', '"ask 7" in English');
ok(af_log_detail('site', 'pub_visitors=1 new_key=1') === 'pub_visitors=1 new_key=1', 'a key it does not know: the text as it is');
ok(af_log_detail('verdict', '#4 #9: same person') === '#4 #9: same person' && af_log_detail('own_view', 'ask x') === 'ask x', 'other details as they are');
ok(af_log_detail('search', '<b>') === '&lt;b&gt;', 'and escaped');

// the days of a pair and the last plays
$GLOBALS['ZS_LANG'] = 'pl';
$cell = af_days_cell(['days_from' => '2025-12-16', 'days_both' => 0, 'days_a' => 1, 'days_b' => 0, 'day_turns' => 0, 'days_skipped' => 0], 'Ola', 'Ala');
ok(str_contains($plain($cell), '0 · 1 · 0') && str_contains($plain($cell), 'liczone od 2025-12-16'), 'the days: 0 · 1 · 0, "liczone od" the window\'s first day');
ok(str_contains($cell, 'title="Okno pary: ostatnie 12 miesięcy'), 'the window explained in the tooltip of the date');
// 7.12.2: the date in one piece (it broke into "2025-12-" / "16" in a narrow cell); a time of the lists too
ok(str_contains($cell, 'liczone od <span class="nowrap">2025-12-16</span>'), 'the first day of the window never breaks');
ok(str_starts_with(af_when('2026-12-08 18:45:10'), '<time class="nowrap" '), 'a time of a list ("2 godz. temu", a date) never breaks');
$th = af_th_tip('<th scope="col"><a class="order-link" href="?x" title="Sort">Dni (razem · A · B)</a></th>', t('af_col_days_tip'));
ok(str_contains($th, 'title="Dni z grą w oknie: oba konta tego samego dnia · tylko konto A · tylko konto B · Sort"'), 'the heading of the days says what the three numbers are');
ok(t('af_col_days_abc') === 'Dni (razem · A · B)', 'and names them');
$recent = af_when_day('2026-12-08 18:45:10');
$old = af_when_day('2026-10-27 09:00:00');
ok($plain($recent) === '2026-12-08' && $plain($old) === '2026-10-27', 'the last plays: the day for a recent one and an old one alike');
ok(str_contains($recent, 'title="2026-12-08 18:45 · ' . t('soc_ago_days', 7) . '"'), 'the time and how long ago in the tooltip');
ok(str_contains($plain(af_when_day(null)), '—'), 'none: a dash');
echo "AntiFake log words OK\n";
