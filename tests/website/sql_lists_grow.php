<?php
// php tests/website/sql_lists_grow.php: every upgrade applies all SQL files of the website again, in the order of
// install.py (website_grants). A list of values (ENUM) may only grow, and a file may not cut back the list a later one
// made longer: a row with the newer value then stops the upgrade. So a list changes only while the value it adds is
// missing. No database here; tests/installer_database.py applies the files to one.
declare(strict_types=1);
require __DIR__ . '/common.inc';

$root = __DIR__ . '/../../';
check(preg_match("/^def website_grants\(.*?for name in \(([^)]+)\)/ms", aft_source($root . 'install.py'), $m) === 1, 'the order of the files is in install.py');
preg_match_all("/'([a-z-]+\.sql)'/", $m[1], $names);
check(count($names[1]) >= 7 && in_array('community.sql', $names[1], true), 'the files of the website: ' . implode(', ', $names[1]));

$values = static function (string $list): array {
    preg_match_all("/'([^']*)'/", str_replace("''", "'", $list), $v);
    return $v[1];
};
$lists = [];
$grown = 0;
foreach ($names[1] as $name) {
    $sql = (string) preg_replace('/^\s*--.*$/m', '', aft_source($root . 'website/tools/' . $name));
    check(!preg_match('/^\s*ALTER TABLE [^;]*\bENUM\s*\(/mi', $sql), "$name changes no list of values without a condition");
    preg_match_all('/^CREATE TABLE IF NOT EXISTS (\w+) \((.*?)\n\)/ms', $sql, $tables, PREG_SET_ORDER);
    foreach ($tables as [, $table, $columns]) {
        preg_match_all('/^\s*(\w+) ENUM\(([^)]*)\)/m', $columns, $enums, PREG_SET_ORDER);
        foreach ($enums as [, $column, $list]) $lists["$table.$column"] = $values($list);
    }
    preg_match_all('/^SET @zs_sql=IF\(((?:(?!^SET ).)*?)\'DO 0\',\s*[\'"]ALTER TABLE (\w+) MODIFY (\w+) ENUM\(([^)]*)\)/ms', $sql, $changes, PREG_SET_ORDER);
    foreach ($changes as [, $condition, $table, $column, $list]) {
        $new = $values($list);
        $old = $lists["$table.$column"] ?? null;
        check($old !== null && array_slice($new, 0, count($old)) === $old, "$name: the list of $table.$column only grows");
        check(str_contains($condition, "table_name='$table'") && str_contains($condition, "column_name='$column'")
            && str_contains($condition, "column_type LIKE '%''" . end($new) . "''%'"), "$name: $table.$column changes only while '" . end($new) . "' is missing");
        $lists["$table.$column"] = $new;
        $grown++;
    }
    check(count($changes) === preg_match_all('/\bMODIFY (?:COLUMN )?\w+ ENUM\s*\(/i', $sql), "$name: every change of a list is one of those");
}
check($grown >= 5 && $lists['zs_web_requests.kind'] === ['rotation', 'coop', 'unrotate', 'tele', 'telefix', 'nade', 'normal'],
    "$grown lists changed by a condition, the requests end with those about the kind of a map");
echo "SQL lists grow OK\n";
