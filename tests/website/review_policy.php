<?php
declare(strict_types=1);
require __DIR__.'/../../website/lib/util.php';
require __DIR__.'/../../website/lib/run_review.php';
require __DIR__.'/../../website/pages/review_policy.php';

foreach ([
    ['manual',null,'manual:0'], ['legacy','5','legacy:0'], ['top1','0','top1:0'],
    ['top1','3,125','top1:188'], ['top3','0.017','top3:1'], ['top3','86400','top3:5184000'],
    ['top1',null,null], ['top3','-1',null], ['top1','86400.001',null], ['top1','3.1234',null],
    ['top2','3',null], [['top1'],'3',null], ['top3',['3'],null],
] as [$mode,$seconds,$expected]) {
    if (review_policy_value($mode,$seconds) !== $expected) throw new RuntimeException('Invalid review policy conversion.');
}
foreach ([0,1,2,60,61,179,180,725,5184000] as $ticks) {
    if (review_policy_value('top3',review_policy_seconds($ticks)) !== 'top3:'.$ticks) {
        throw new RuntimeException('Protection duration did not retain its tick precision.');
    }
}
echo "Review policy conversion and bounds OK\n";
