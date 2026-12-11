<?php
// php tests/website/community_sql_resume.php: 7.7.0 (audit WWW-20). Two data steps of website/tools/community.sql ran
// only when the same run had made their column or table: the dates of the members of before 7.6.0 (joined) and the first
// rows of zs_web_member_profiles. An install stopped between the DDL and the data never copied them. Now the column and
// the table come with a mark in their comment, made by the DDL itself; the data step runs while the mark is there and
// the mark goes after it. No database here: the order and the guards of the statements are read from the file, then
// the protocol is played with a stop after every step, against a run that was never stopped.
declare(strict_types=1);

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
$sql = (string) file_get_contents(__DIR__ . '/../../website/tools/community.sql');
// where a statement is in the file (the first one matching), or -1
$at = static function (string $re) use ($sql): int {
    return preg_match($re, $sql, $m, PREG_OFFSET_CAPTURE) ? (int) $m[0][1] : -1;
};

// ---- the file: joined
$add = $at("/ADD COLUMN joined INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''zs:fill:',UNIX_TIMESTAMP\(\),''''/");
$mark = $at("/SET @zs_fill=\(SELECT column_comment FROM information_schema\.columns WHERE [^;]*column_name='joined'\);/");
$fill = $at("/IF\(@zs_fill LIKE 'zs:fill:%',CONCAT\('UPDATE zs_web_members SET joined=created WHERE created<=',CAST\(SUBSTRING\(@zs_fill,9\) AS UNSIGNED\)\)/");
$clear = $at("/IF\(@zs_fill LIKE 'zs:fill:%','ALTER TABLE zs_web_members MODIFY joined INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '''''/");
check($add > 0 && $add < $mark && $mark < $fill && $fill < $clear, 'joined: the column with its mark, the mark read, the dates copied, the mark cleared - in that order');
check(!preg_match('/IF\(@zs_new,\s*\'UPDATE zs_web_members SET joined/', $sql), 'joined: the copy no longer depends on the column made in the same run');
// ---- the file: zs_web_member_profiles
$create = $at("/CREATE TABLE IF NOT EXISTS zs_web_member_profiles \([^;]*\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='zs:fill';/");
$tmark = $at("/SET @zs_fill=EXISTS\(SELECT 1 FROM information_schema\.tables WHERE [^;]*table_name='zs_web_member_profiles' AND table_comment='zs:fill'\);/");
$seed = $at("/IF\(@zs_fill,'INSERT IGNORE INTO zs_web_member_profiles /");
$tclear = $at("/IF\(@zs_fill,'ALTER TABLE zs_web_member_profiles COMMENT='''''/");
check($create > $clear && $create < $tmark && $tmark < $seed && $seed < $tclear, 'member profiles: the table with its mark, the mark read, the rows, the mark cleared - in that order');
check(!str_contains($sql, "IF(@zs_new,'INSERT IGNORE INTO zs_web_member_profiles"), 'member profiles: the rows no longer depend on the table made in the same run');
// every prepared statement of the file is run where it is made
check(substr_count($sql, 'SET @zs_sql=') === substr_count($sql, 'PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;'),
    'every statement made is run');

// ---- the protocol, played. The database: the members [created, joined or null without the column], the comment of
// the column (null: no column), the table of the profiles (null: none) with its comment and rows.
$steps = [
    // ALTER ... ADD COLUMN joined ... COMMENT 'zs:fill:<now>' (when there is no column)
    static function (array &$db): void {
        if ($db['col'] !== null) return;
        $db['col'] = 'zs:fill:' . $db['now'];
        foreach ($db['members'] as &$m) $m['joined'] = 0;
    },
    // the mark read; UPDATE ... SET joined=created WHERE created<=<time of the mark>
    static function (array &$db): void {
        $db['fill'] = $db['col'];
        if (!str_starts_with((string) $db['fill'], 'zs:fill:')) return;
        $t = (int) substr($db['fill'], 8);
        foreach ($db['members'] as &$m) if ($m['created'] <= $t) $m['joined'] = $m['created'];
    },
    // the mark cleared
    static function (array &$db): void {
        if (str_starts_with((string) $db['fill'], 'zs:fill:')) $db['col'] = '';
    },
    // CREATE TABLE IF NOT EXISTS zs_web_member_profiles ... COMMENT='zs:fill'
    static function (array &$db): void {
        if ($db['table'] === null) $db['table'] = ['comment'=>'zs:fill', 'rows'=>[]];
    },
    // the mark read; INSERT IGNORE of the home profiles (seen last first)
    static function (array &$db): void {
        $db['tfill'] = $db['table']['comment'] === 'zs:fill';
        if (!$db['tfill']) return;
        foreach ($db['members'] as $id => $m) $db['table']['rows'][$m['home']] ??= $id;
    },
    // the mark cleared
    static function (array &$db): void {
        if ($db['tfill']) $db['table']['comment'] = '';
    },
];
$install = static function (array &$db, int $stopAfter = -1) use ($steps): void {
    foreach ($steps as $i => $step) {
        $step($db);
        if ($i === $stopAfter) return;
    }
};
// the website between two runs: an old member acts for the first time since (joined = now), a new member arrives
$website = static function (array &$db): void {
    $db['now'] += 100;
    if ($db['col'] === null) return;
    if ($db['members'][1]['joined'] === 0) $db['members'][1]['joined'] = $db['now'];
    $db['members'][9] = ['created'=>$db['now'], 'joined'=>0, 'home'=>'1:90'];
    if ($db['table'] !== null) $db['table']['rows']['1:90'] = 9;
};
$old = static fn(): array => ['now'=>5000, 'col'=>null, 'fill'=>null, 'table'=>null, 'tfill'=>false, 'members'=>[
    1=>['created'=>1000, 'joined'=>null, 'home'=>'1:10'], 2=>['created'=>2000, 'joined'=>null, 'home'=>'1:20']]];

$whole = $old();
$install($whole);
check($whole['members'][1]['joined'] === 1000 && $whole['members'][2]['joined'] === 2000 && $whole['col'] === '', 'a run never stopped: the old members keep their dates, no mark left');
check($whole['table']['rows'] === ['1:10'=>1, '1:20'=>2] && $whole['table']['comment'] === '', 'a run never stopped: the profiles of the members, no mark left');
foreach (array_keys($steps) as $stop) {
    $db = $old();
    $install($db, $stop);
    $website($db);
    $install($db);
    check($db['members'][1]['joined'] === 1000 && $db['members'][2]['joined'] === 2000 && $db['col'] === '',
        'stopped after step ' . ($stop + 1) . ': the old members get their dates at the next run (one acted meanwhile)');
    check(array_intersect_key($db['table']['rows'], ['1:10'=>1, '1:20'=>1]) === ['1:10'=>1, '1:20'=>2] && $db['table']['comment'] === '',
        'stopped after step ' . ($stop + 1) . ': the profiles are all there at the next run');
    check($db['members'][9]['joined'] === 0 && $db['table']['rows']['1:90'] === 9, 'stopped after step ' . ($stop + 1) . ': a member who came later keeps its own');
}
// a database of 7.6.0 (column and table without a mark): nothing is copied again
$done = $whole;
$done['members'][1]['joined'] = 4000;
$done['table']['rows'] = [];
$install($done);
check($done['members'][1]['joined'] === 4000 && $done['table']['rows'] === [], 'a finished migration is never run again');
echo "Community SQL resume OK\n";
