<?php
// php tests/website/flash_notes.php: what came of a form stands on the next page once (lib/util.php flash, lib/layout.php
// page_head). Many files sent at once leave the same words one after another: they are one message. An error interrupts a
// screen reader, the rest waits for its turn.
declare(strict_types=1);
require __DIR__ . '/whole_site.inc';
whole_site('player', [1 => ['Climb', 'climb']]);
$_GET = ['s' => '1', 'p' => 'account'];

$notes = static function (array $messages): array {
    foreach ($messages as [$kind, $text]) flash($kind, $text);
    $pages = [];
    foreach ([1, 2] as $_) {
        ob_start();
        page_head('x', 'account');
        preg_match_all('~<div class="note flash-note (\w+)" role="(\w+)">([^<]*)</div>~', (string) ob_get_clean(), $m, PREG_SET_ORDER);
        $pages[] = array_map(static fn(array $n): string => "$n[1] $n[2] " . html_entity_decode($n[3]), $m);
    }
    same([], $pages[1], 'the page after it says nothing');
    return $pages[0];
};
same(['ok status Sent'], $notes([['ok', 'Sent'], ['ok', 'Sent'], ['ok', 'Sent']]), 'three equal messages');
same(['ok status Sent', 'bad alert Too large <b>'], $notes([['ok', 'Sent'], ['bad', 'Too large <b>']]), 'two different ones');
same(['bad alert Sent', 'ok status Sent'], $notes([['bad', 'Sent'], ['ok', 'Sent']]), 'the same words of another kind');
same([], $notes([]), 'nothing to say');
echo "The messages of the next page OK\n";
