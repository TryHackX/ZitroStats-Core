<?php
declare(strict_types=1);
// php tests/website/richtext_tables.php: 7.7.0 (audit WWW-17). A Markdown table makes every row as wide as its row of
// dashes: a short text of one wide row of dashes and many empty rows asked for millions of cells. Now a table has at
// most RT_TABLE_COLS columns and the tables of a text at most RT_TABLE_CELLS cells (lib/richtext.php rt_md_tables):
// past them the table stays as its text, in time and memory of the size of the text. Ordinary tables look as before,
// and the size of a text is checked before anything is drawn of it (rt_size_problem, the preview of pages/talk.php).
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';

function cfg(string $key, $fallback = null) { return $fallback; }
class CommunityRefusal extends RuntimeException
{
    public function __construct(public int $status, string $message, public int $retry = 0) { parent::__construct($message); }
}
function community_set(string $key)
{
    return ['rt_formats' => 'both', 'rt_default' => 'markdown', 'cmt_max' => 1000, 'cmt_lines' => 20, 'cmt_links' => 3, 'pm_max' => 20000, 'pm_links' => 10][$key] ?? null;
}
function people_card(int $id): array { return ['name' => 'Name' . $id, 'gone' => false]; }
function rows(string $sql, array $args = []): array { return []; }
require __DIR__ . '/../../website/lib/richtext.php';

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
$none = static fn(array $ids): array => [];

// an ordinary table: as before (a header, the alignments, a short row filled up to the width of the table)
$t = rt_html("| A | B | C |\n|:--|:-:|--:|\n| 1 | 2 | 3 |\n| 4 |\n", 'markdown', false, $none);
check(substr_count($t, '<table class="rt-table">') === 1 && substr_count($t, '<th') === 3 && substr_count($t, '<td') === 6, 'an ordinary table: 3 headers, 6 cells');
check(str_contains($t, '<th class="rt-t-left">A</th>') && str_contains($t, '<th class="rt-t-center">B</th>') && str_contains($t, '<th class="rt-t-right">C</th>'),
    'the alignments of an ordinary table');
check(str_contains($t, '<tr><td class="rt-t-left">4</td><td class="rt-t-center"></td><td class="rt-t-right"></td></tr>'), 'a short row is filled up');

// 5 KB: a row of 1000 dashes and 1000 empty rows (a million cells before: 128 MB were not enough). Past the limits the
// text stays as text, quickly and in little memory.
$wide = "||\n|" . str_repeat('-|', 1000) . "\n" . str_repeat("||\n", 1000);
$t0 = microtime(true);
$out = rt_html($wide, 'markdown', false, $none);
$ms = (microtime(true) - $t0) * 1000;
check(!str_contains($out, '<table') && !str_contains($out, '<td'), 'a table past the limits stays as its text');
check($ms < 2000 && memory_get_peak_usage() < 64 * 1048576, sprintf('in %.0f ms, at most %.1f MB', $ms, memory_get_peak_usage() / 1048576));

// more columns than RT_TABLE_COLS: text; just RT_TABLE_COLS: a table
$cols = static fn(int $n, int $rows): string => '|' . str_repeat(' h |', $n) . "\n|" . str_repeat('---|', $n) . "\n" . str_repeat('|' . str_repeat(' x |', $n) . "\n", $rows);
check(!str_contains(rt_html($cols(RT_TABLE_COLS + 1, 1), 'markdown', false, $none), '<table'), 'more columns than the limit: text');
check(substr_count(rt_html($cols(RT_TABLE_COLS, 2), 'markdown', false, $none), '<td') === 2 * RT_TABLE_COLS, 'as many columns as the limit: a table');

// the cells of all the tables of a text count together: the table that would pass the budget stays as text, a smaller
// one after it is still made
// (a table of 10 columns with four fifths of the budget: the second one would pass it, the small third one not)
$big = $cols(10, intdiv(RT_TABLE_CELLS * 4, 50) - 1);
$two = rt_html($big . "\ntext\n\n" . $big . "\ntext\n\n" . $cols(2, 1), 'markdown', false, $none);
check(substr_count($two, '<table class="rt-table">') === 2, 'the budget of the cells is shared by the tables of a text');

// the size is checked before anything is drawn
check(rt_size_problem(str_repeat('a', 1001), 'comment') === t('rt_too_long', fmt_num(1001), fmt_num(1000)), 'a comment too long: said from the source');
check(rt_size_problem(str_repeat("a\n", 21), 'comment') !== null, 'too many lines: said from the source');
check(rt_size_problem('fine', 'comment') === null && rt_problem('fine', 'markdown', 'comment') === null, 'a text within the limits');
check(rt_problem('[a](https://a.example) [b](https://b.example) [c](https://c.example) [d](https://d.example)', 'markdown', 'comment') === t('rt_too_many_links', 4, 3),
    'the links are still counted');
check(rt_problem('x', 'markdown', 'comment', 4) === t('rt_too_many_links', 4, 3), 'the links counted by the caller are used');
echo "Richtext tables OK\n";
