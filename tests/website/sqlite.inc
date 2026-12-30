<?php
// Shared by the tests of the website that need its database (tests/website/*.php): the tables of website/tools/community.sql
// in memory, and the functions of lib/db.php over them, with the few words of MariaDB's SQL that SQLite spells otherwise.
// Not a test itself. The tables of the library (zs_players, zs_climb_runs, ...) are made by each test, as it needs them.
declare(strict_types=1);

// the parts of a list at its outer commas
function sqlite_parts(string $list): array
{
    preg_match_all("~(?:[^,('\"]|'[^']*'|(\\((?:[^()']|'[^']*'|(?1))*\\)))+~", $list, $m);
    return array_values(array_filter(array_map('trim', $m[0]), static fn(string $p): bool => $p !== ''));
}

// a column of MariaDB in SQLite: numbers, bytes and texts without the letter case
function sqlite_column(string $name, string $type): string
{
    $kind = preg_match('/^(TINY|SMALL|MEDIUM|BIG)?INT/', $type) ? 'INTEGER' : (preg_match('/BINARY|BLOB/', $type) ? 'BLOB' : 'TEXT COLLATE NOCASE');
    if (str_contains($type, 'AUTO_INCREMENT')) return $name . ' INTEGER PRIMARY KEY AUTOINCREMENT';
    return $name . ' ' . $kind . (str_contains($type, 'PRIMARY KEY') ? ' PRIMARY KEY' : '') . (preg_match("/DEFAULT ('[^']*'|-?\d+)/", $type, $m) ? ' DEFAULT ' . $m[1] : '');
}

// the tables one file of website/tools makes, as it leaves them; a column it adds to a table of another file only when the test made that table
function sqlite_tables(PDO $pdo, string $file): void
{
    $sql = (string) preg_replace('~(^|\s)--.*$~m', '', (string) file_get_contents(dirname(__DIR__, 2) . '/website/tools/' . $file));
    $columns = $keys = [];
    preg_match_all('~CREATE TABLE IF NOT EXISTS (\w+) \((.*?)\n\) ENGINE~s', $sql, $m, PREG_SET_ORDER);
    foreach ($m as [, $table, $body]) {
        foreach (sqlite_parts($body) as $part) {
            // the keys: only what makes a row unique matters here, without the lengths of its columns
            if (preg_match('/^(PRIMARY KEY|UNIQUE KEY \w+)\s*(\(.*\))$/s', $part, $k)) {
                $keys[$table][] = (str_starts_with($k[1], 'P') ? 'PRIMARY KEY ' : 'UNIQUE ') . preg_replace('/\(\d+\)/', '', $k[2]);
            } elseif (!preg_match('/^(KEY|INDEX|CONSTRAINT|FULLTEXT)\b/', $part) && preg_match('/^(\w+)\s+(.+)$/s', $part, $c)) {
                $columns[$table][$c[1]] = sqlite_column($c[1], $c[2]);
            }
        }
    }
    foreach (explode("\n", $sql) as $line) {
        if (!preg_match("~ALTER TABLE (\w+) ~", $line, $t)) continue;
        preg_match_all("~ADD COLUMN (\w+) (.*?)(?=, ADD |, MODIFY |$)~", str_replace("''", "'", $line), $m, PREG_SET_ORDER);
        foreach ($m as $c) {
            if (isset($columns[$t[1]])) $columns[$t[1]][$c[1]] = sqlite_column($c[1], $c[2]);
            elseif ($pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='{$t[1]}'")->fetchColumn()) $pdo->exec("ALTER TABLE {$t[1]} ADD COLUMN " . sqlite_column($c[1], $c[2]));
        }
    }
    foreach ($columns as $table => $list) $pdo->exec("CREATE TABLE $table (" . implode(', ', array_merge(array_values($list), $keys[$table] ?? [])) . ')');
}

// a database with the tables of community.sql
function sqlite_site(): PDO
{
    $class = class_exists('Pdo\Sqlite') ? 'Pdo\Sqlite' : 'PDO';
    $pdo = new $class('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $add = [$pdo, $class === 'PDO' ? 'sqliteCreateFunction' : 'createFunction'];
    sqlite_tables($pdo, 'community.sql');
    foreach (['UNHEX' => static fn($s) => hex2bin((string) $s), 'HEX' => static fn($s) => $s === null ? null : strtoupper(bin2hex((string) $s)), 'LAST_INSERT_ID' => static fn($id) => $id, 'GREATEST' => static fn(...$v) => max($v), 'LEAST' => static fn(...$v) => min($v),
        'IF' => static fn($c, $a, $b) => $c ? $a : $b, 'GET_LOCK' => static fn($name, $wait) => 1, 'RELEASE_LOCK' => static fn($name) => 1,
        'UNIX_TIMESTAMP' => static fn(...$at) => $at ? strtotime((string) $at[0]) : time()] as $name => $does) $add($name, $does);
    [$pdo, $class === 'PDO' ? 'sqliteCreateCollation' : 'createCollation']('utf8mb4_general_ci', 'strcasecmp');
    return $GLOBALS['sqlite'] = $pdo;
}

function db(): PDO { return $GLOBALS['sqlite']; }

function q(string $sql, array $args = []): PDOStatement
{
    $sql = strtr($sql, [' FOR UPDATE' => '', 'INSERT IGNORE' => 'INSERT OR IGNORE', 'UPDATE IGNORE' => 'UPDATE OR IGNORE']);
    $sql = (string) preg_replace('/TIMESTAMPDIFF\(SECOND, ([\w.]+), NOW\(\)\)/', "(strftime('%s','now')-strftime('%s',$1))", $sql);
    $sql = (string) preg_replace(['/\bIF\(/', '/COUNT\(DISTINCT (\w+), (\w+)\)/', '/(^|UNION ALL )\(SELECT /', '/^(DELETE .*) LIMIT \d+$/s'],
        ['iif(', "COUNT(DISTINCT $1 || '/' || $2)", '$1SELECT * FROM (SELECT ', '$1'], $sql);
    if (str_contains($sql, 'ON DUPLICATE KEY UPDATE')) {
        $sql = (string) preg_replace('/VALUES\((\w+)\)/', 'excluded.$1', str_replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT DO UPDATE SET', $sql));
    }
    $st = db()->prepare($sql);
    foreach (array_values($args) as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
    $st->execute();
    return $st;
}

function rows(string $sql, array $args = []): array { return q($sql, $args)->fetchAll(); }
function row(string $sql, array $args = []): ?array { return q($sql, $args)->fetch() ?: null; }
function val(string $sql, array $args = []) { $v = q($sql, $args)->fetchColumn(); return $v === false ? null : $v; }
function has_table(string $table): bool { return (bool) val("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?", [$table]); }
function has_column(string $table, string $column): bool { return in_array($column, array_column(rows("PRAGMA table_info($table)"), 'name'), true); }
function enum_has(string $table, string $column, string $value): bool { return has_column($table, $column); }
