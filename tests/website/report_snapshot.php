<?php
// php tests/website/report_snapshot.php: 7.7.0 (audit WWW-11). The card of a reported comment or message in the
// moderation shows the words as they were reported (lib/content_reports.php reports_then): beside words that changed
// since, and also when the thing was removed since - by its author within the allowed time or by the moderation -
// so the moderation still reads what was reported. No database: the reports are rows given here.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/content_reports.php';

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
$report = static fn(int $id, string $snapshot): array => ['id' => $id, 'snapshot' => $snapshot, 'snapshot_format' => 'plain', 'created' => 1700000000 + $id];
// newest first, as reports_card reads them
$reports = [$report(3, 'edited words'), $report(2, 'edited words'), $report(1, 'the first words')];

check(reports_then($reports, 'edited words', false)['id'] === 1, 'words changed since: the newest report with other words');
check(reports_then([$report(2, 'same'), $report(1, 'same')], 'same', false) === null, 'words as they were reported: nothing more to show');
// the author deleted the comment (its words are gone from the row): the words of the newest report show
check(reports_then($reports, '', true)['id'] === 3, 'a deleted comment: the words of the newest report');
// the moderation removed it (the row keeps its words): the reported words show as well
check(reports_then($reports, 'edited words', true)['id'] === 3, 'a removed comment or message: the reported words still show');
check(reports_then([$report(1, '')], '', true) === null, 'a report without words shows nothing');
echo "Report snapshots OK\n";
