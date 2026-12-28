<?php
// The database: one PDO connection, prepared statements only.
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = cfg('db', []);
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'] ?? '127.0.0.1', (int) ($c['port'] ?? 3306),
            $c['name'] ?? '');
        $pdo = new PDO($dsn, (string) ($c['user'] ?? ''), (string) ($c['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    }
    return $pdo;
}

// a statement with its arguments bound (whole numbers as numbers, so LIMIT ? works)
function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $i = 1;
    foreach ($args as $a) {
        if (is_int($a)) {
            $st->bindValue($i, $a, PDO::PARAM_INT);
        } elseif ($a === null) {
            $st->bindValue($i, null, PDO::PARAM_NULL);
        } else {
            $st->bindValue($i, (string) $a, PDO::PARAM_STR);
        }
        $i++;
    }
    $st->execute();
    return $st;
}

function rows(string $sql, array $args = []): array
{
    return q($sql, $args)->fetchAll();
}

function row(string $sql, array $args = []): ?array
{
    $r = q($sql, $args)->fetch();
    return $r === false ? null : $r;
}

function val(string $sql, array $args = [])
{
    $v = q($sql, $args)->fetchColumn();
    return $v === false ? null : $v;
}

// The schema rarely changes (the library adds a table or a column when it is updated), but every page
// asks for it: kept in APCu for a minute per database, so a page does not start with SHOW TABLES.
function schema_cache_key(string $what): string
{
    $c = cfg('db', []);
    return 'zitrostats.schema.' . $what . '.' . hash('sha256', serialize([ZS_ROOT, $c['host'] ?? '', $c['port'] ?? 3306, $c['name'] ?? '', $c['user'] ?? '']));
}

function schema_cached(string $what, callable $read): array
{
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    if ($apcu) {
        $hit = apcu_fetch(schema_cache_key($what));
        if (is_array($hit)) return $hit;
    }
    $value = $read();
    if ($apcu) apcu_store(schema_cache_key($what), $value, 60);
    return $value;
}

// the tables of the database (the library makes them on its first pass)
function has_table(string $name): bool
{
    static $tables = null;
    if ($tables === null) {
        $tables = schema_cached('tables', static function (): array {
            $found = [];
            foreach (db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM) as $r) $found[strtolower($r[0])] = true;
            return $found;
        });
    }
    return isset($tables[strtolower($name)]);
}

// 7.5.0: does an ENUM column take $value (a value appended by tools/community.sql); cached like the tables
function enum_has(string $table, string $column, string $value): bool
{
    static $types = [];
    $key = strtolower($table . '.' . $column);
    if (!isset($types[$key])) {
        $types[$key] = !has_column($table, $column) ? [] : schema_cached('enum.' . $key, static function () use ($table, $column): array {
            $r = db()->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '` LIKE ' . db()->quote($column))->fetch(PDO::FETCH_ASSOC);
            preg_match_all("/'((?:[^']|'')*)'/", (string) ($r['Type'] ?? ''), $m);
            return array_fill_keys(array_map(static fn(string $v): string => str_replace("''", "'", $v), $m[1]), true);
        });
    }
    return isset($types[$key][$value]);
}

function has_column(string $table, string $column): bool
{
    static $cols = [];
    $t = strtolower($table);
    if (!isset($cols[$t])) {
        $cols[$t] = !has_table($t) ? [] : schema_cached('cols.' . $t, static function () use ($t): array {
            $found = [];
            foreach (db()->query('SHOW COLUMNS FROM `' . str_replace('`', '', $t) . '`')->fetchAll() as $r) $found[strtolower($r['Field'])] = true;
            return $found;
        });
    }
    return isset($cols[$t][strtolower($column)]);
}

function climb_ready(): bool
{
    return has_table('zs_climb_maps') && has_table('zs_climb_times') && has_table('zs_climb_runs');
}

// zs_maps may hold a name twice (one row per map id): every page takes the same one, the row that was played
function map_row_order(): string
{
    return 'ORDER BY (plays > 0 OR kills > 0 OR caps > 0 OR playtime_sec > 0) DESC, map_id LIMIT 1';
}

// Rotation entries belong to an installation. Only maps registered by this server have a profile.
function registered_map_names(int $sid, array $names): array
{
    if (!$names) return [];
    $names = array_values(array_unique($names));
    $in = implode(',',array_fill(0,count($names),'?'));
    $queries = $args = [];
    foreach (['zs_maps'=>'name','zs_climb_maps'=>'map_name'] as $table=>$column) {
        if (!has_table($table)) continue;
        $queries[] = "SELECT $column AS name FROM $table WHERE server_id=? AND $column IN ($in)";
        array_push($args,$sid,...$names);
    }
    $found = [];
    if ($queries) foreach (rows(implode(' UNION ALL ',$queries),$args) as $r) {
        $found[mb_strtolower($r['name'])] = $r['name'];
    }
    return $found;
}

// Cache only public aggregate numbers. The game commits its mirror timestamp with the scores and review decisions.
function public_totals(string $view, array $servers, callable $calculate): array
{
    if (!$servers || !function_exists('apcu_enabled') || !apcu_enabled() || !has_column('zs_server','updated_at')) return $calculate();
    $servers = array_map('intval',$servers);
    sort($servers,SORT_NUMERIC);
    $stamps = rows('SELECT server_id,updated_at FROM zs_server WHERE server_id IN ('.implode(',',$servers).') ORDER BY server_id');
    if (count($stamps)!==count($servers) || in_array(null,array_column($stamps,'updated_at'),true)) return $calculate();

    $db = cfg('db',[]);
    $scope = [ZS_ROOT,$view,$db['host'] ?? '',$db['port'] ?? 3306,$db['name'] ?? '',server_scope_param(),
        $stamps,climb_ready(),(bool)cfg('climb_maps_require_demo',true)];
    $key = 'zitrostats.totals.'.hash('sha256',serialize($scope));
    $cached = apcu_fetch($key);
    if (is_array($cached)) return $cached;
    $totals = $calculate();
    apcu_store($key,$totals,300);
    return $totals;
}

// A result that is the same for every visitor, kept in APCu for $seconds. The key has no time of the game's data:
// a running game writes it so often that public_totals would hardly ever find the numbers again.
function cached_for(string $what, int $seconds, callable $calculate): array
{
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return $calculate();
    $db = cfg('db', []);
    $key = 'zitrostats.kept.' . hash('sha256', serialize([ZS_ROOT, $db['host'] ?? '', $db['port'] ?? 3306, $db['name'] ?? '', $what]));
    $cached = apcu_fetch($key);
    if (is_array($cached)) return $cached;
    $result = $calculate();
    apcu_store($key, $result, $seconds);
    return $result;
}
