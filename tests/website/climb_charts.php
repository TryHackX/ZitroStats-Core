<?php
declare(strict_types=1);
require __DIR__.'/../../website/lib/util.php';
require __DIR__.'/../../website/lib/lang.php';
require __DIR__.'/../../website/lib/climb_history.php';

function cfg(string $key, $default=null) { return $default; }
function all_servers_view(): bool { return false; }
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function split_rows(array $run, array $wr, bool $same): array {
    ob_start();
    run_split_chart($run,$wr,$same);
    $dom = new DOMDocument();
    $dom->loadHTML('<meta charset="utf-8">'.ob_get_clean(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $out = [];
    foreach ((new DOMXPath($dom))->query('//tbody/tr') as $row) {
        $cells = $row->getElementsByTagName('td');
        $out[$cells[0]->textContent] = $cells->length === 4 ? $cells[3]->textContent : null;
    }
    return $out;
}
$run = ['run_id'=>7,'ticks'=>361,'splits'=>'59,0,180,240,300'];
$wr = ['best_run'=>2,'best_ticks'=>360,'splits'=>'60,120,179,240,0'];
check(split_rows($run,$wr,true) === [1=>'−0.017',3=>'+0.017',4=>'0.000',5=>'–','Finish'=>'+0.017'],
    'Checkpoints retain their numbers, missing values and signed tick differences.');
check(split_rows($run,$wr,false) === [1=>null,3=>null,4=>null,5=>null], 'Routes cannot be mixed.');
$wr['best_run']=7;
check(split_rows($run,$wr,true) === [1=>null,3=>null,4=>null,5=>null], 'The record is never compared to itself.');
$points=[['ticks'=>120,'run_id'=>1,'player_name'=>'A&B','run_date'=>'2026-10-01'],
    ['ticks'=>90,'run_id'=>3,'player_name'=>'B','run_date'=>'2026-10-02']];
check(wr_trend_chart([]) === '' && wr_trend_chart([$points[0]]) === '', 'A trend requires two records.');
$chart=wr_trend_chart($points);
check(substr_count($chart,'<circle ')===2 && str_contains($chart,'0:01.500') && str_contains($chart,'A&amp;B'),
    'Both records and the millisecond scale are present.');
echo "Climb chart regressions passed.\n";
