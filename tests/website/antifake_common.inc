<?php
// Shared by the AntiFake tests (antifake_*.php): records written the way the library writes them, the tables of
// website/tools/antifake.sql and antifake-site.sql made in SQLite, a made-up source database (af_db_*) and the context
// of the worker. Not a test itself (the runner takes tests/website/*.php only).
declare(strict_types=1);

require_once __DIR__ . '/common.inc';

const AFT_ROOT = __DIR__ . '/../..';
require_once AFT_ROOT . '/website/lib/antifake_codec.php';

// the pages of AntiFake in the panel: the frame and the files it loads, without the settings (pages/antifake_settings.php)
const AFT_PANEL = ['pages/antifake.php', 'pages/antifake_players.php', 'pages/antifake_multi.php', 'pages/antifake_activity.php', 'pages/antifake_system.php'];

// their sources one after the other, as one file
function aft_panel(): string
{
    return "<?php\n" . implode("\n", array_map(static fn(string $f): string => substr(aft_source(AFT_ROOT . '/website/' . $f), 6), AFT_PANEL));
}

// a wall-clock time of the game server as a TDateTime (days since 1899-12-30)
function aft_td(string $when): float
{
    return af_unix($when) / 86400.0 + 25569.0;
}

function aft_text(string $s, int $size): string
{
    return str_pad(substr($s, 0, $size), $size, "\0");
}

// One account record, byte for byte as PackProfile writes it. $o: name, steam, hwid, ip (raw bytes; the lengths are
// the byte lengths unless name_len... say otherwise), registered, last_played (TDateTime), time_played,
// time_spectator, names, steams, hwids, ips (lists of entries: text, logins, played, spectator, first, last,
// is_active, first_used, last_used), visits (started, seconds, ip, name, hwid, country, confidence, flags, servers),
// steam_info (the Steam block: steam_id, persona, country, created, fetched, visible, vac_bans, game_bans, community_ban,
// trade_ban, days, unsure),
// counts (the four counts of the profile, the list lengths when missing)
function aft_record(array $o): string
{
    $lists = [$o['names'] ?? [], $o['steams'] ?? [], $o['hwids'] ?? [], $o['ips'] ?? []];
    $counts = $o['counts'] ?? array_map('count', $lists);
    $head = '';
    foreach ([['name', 64], ['steam', 32], ['hwid', 32], ['ip', 24]] as [$k, $size]) {
        $v = (string) ($o[$k] ?? '');
        $head .= aft_text($v, $size) . pack('v', $o[$k . '_len'] ?? min(strlen($v), $size));
    }
    $head .= pack('e', $o['registered'] ?? 0.0) . pack('e', $o['last_played'] ?? 0.0) . pack('P', $o['time_played'] ?? 0)
        . pack('P', $o['time_spectator'] ?? 0) . pack('v4', ...$counts);
    $out = pack('V', $o['index'] ?? 0) . $head;
    foreach ($lists as $list) {
        $out .= pack('V', count($list));
        foreach ($list as $e) {
            $t = (string) $e['text'];
            $out .= aft_text($t, 64) . pack('v', $e['len'] ?? min(strlen($t), 64))
                . pack('CCC', $e['is_active'] ?? 1, $e['first_used'] ?? 0, $e['last_used'] ?? 0)
                . pack('PPP', $e['logins'] ?? 1, $e['spectator'] ?? 0, $e['played'] ?? 0)
                . pack('ee', $e['first'] ?? 0.0, $e['last'] ?? 0.0);
        }
    }
    $visits = $o['visits'] ?? [];
    $out .= pack('V', count($visits));
    foreach ($visits as $v) {
        $out .= pack('e', $v['started']) . pack('V', ($v['seconds'] ?? 0) & 0xFFFFFFFF) . aft_text($v['ip'] ?? '', 24)
            . aft_text($v['name'] ?? '', 32) . aft_text($v['hwid'] ?? '', 16) . aft_text($v['country'] ?? '', 4)
            . pack('CCv', $v['confidence'] ?? 0, $v['flags'] ?? 0, $v['servers'] ?? 0);
    }
    $s = $o['steam_info'] ?? [];
    $out .= aft_text($s['steam_id'] ?? '', 24) . aft_text($s['persona'] ?? '', 64) . aft_text($s['country'] ?? '', 4)
        . pack('ee', $s['created'] ?? 0.0, $s['fetched'] ?? 0.0)
        . pack('CCCCC', $s['visible'] ?? 0, $s['vac_bans'] ?? 0, $s['game_bans'] ?? 0, $s['community_ban'] ?? 0, $s['trade_ban'] ?? 0)
        . pack('vv', $s['days'] ?? 0, empty($s['unsure']) ? 0 : 1);
    return $out;
}

// one place, as GeoBytes writes it
function aft_geo(array $g): string
{
    $out = '';
    foreach ([['ip', 24], ['continent', 32], ['continent_code', 8], ['country', 64], ['country_code', 8], ['region', 64],
        ['city', 64], ['isp', 64], ['reverse_dns', 128], ['zip', 16], ['timezone', 32]] as [$k, $size]) {
        $out .= aft_text((string) ($g[$k] ?? ''), $size);
    }
    return $out . pack('CCCe', $g['mobile'] ?? 0, $g['proxy'] ?? 0, $g['hosting'] ?? 0, $g['last_updated'] ?? 0.0);
}

// an ordinary player: one name, Steam id, computer and address, $visits visits of $seconds each
function aft_player(string $name, string $steam, string $hwid, string $ip, array $visits, array $extra = []): array
{
    $first = $visits ? $visits[0]['started'] : aft_td('2026-12-01 10:00:00');
    $last = $visits ? end($visits)['started'] : $first;
    $played = 0;
    foreach ($visits as $v) $played += $v['seconds'] ?? 0;
    $entry = static fn(string $t): array => ['text' => $t, 'logins' => max(1, count($visits)), 'played' => $played, 'first' => $first,
        'last' => $last, 'last_used' => 1, 'first_used' => 1];
    $o = ['name' => $name, 'steam' => $steam, 'hwid' => $hwid, 'ip' => $ip, 'registered' => $first, 'last_played' => $last,
        'time_played' => $played, 'names' => [$entry($name)], 'steams' => $steam === '' ? [] : [$entry($steam)],
        'hwids' => $hwid === '' ? [] : [$entry($hwid)], 'ips' => $ip === '' ? [] : [$entry($ip)], 'visits' => $visits];
    return array_replace($o, $extra);
}

// a visit: start on the game server's clock, seconds, address and computer
function aft_visit(string $start, int $seconds, string $ip = '192.0.2.10', string $hwid = 'A1B2C3D4E5F60718', array $extra = []): array
{
    return array_replace(['started' => aft_td($start), 'seconds' => $seconds, 'ip' => $ip, 'name' => 'Player', 'hwid' => $hwid,
        'country' => 'PL', 'confidence' => 90, 'flags' => 0, 'servers' => 0], $extra);
}

// ---------------- databases in memory ----------------

function aft_pdo(): PDO
{
    $class = class_exists('Pdo\Sqlite') ? 'Pdo\Sqlite' : 'PDO';
    return new $class('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}

// The CREATE TABLE statements of a MariaDB file as SQLite statements: the types by family (whole numbers INTEGER,
// DOUBLE REAL, blobs BLOB, the rest TEXT), NOT NULL and DEFAULT kept, AUTO_INCREMENT as INTEGER PRIMARY KEY
// AUTOINCREMENT, the keys as indexes of their own. Every statement of the file must be a CREATE TABLE, or a column added
// for the tables of earlier versions, which the CREATE TABLE before it holds as well.
function aft_ddl(string $file): array
{
    $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($file));
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', $sql) as $stmt) {
        $stmt = trim($stmt);
        if ($stmt === '') continue;
        if (preg_match('/^ALTER TABLE (\w+) ADD COLUMN IF NOT EXISTS (\w+) (.+?)(?: AFTER \w+)?$/s', $stmt, $m)) {
            if (!preg_match('/CREATE TABLE IF NOT EXISTS ' . $m[1] . ' \([^;]*\b' . preg_quote("$m[2] $m[3]", '/') . ',/s', $sql)) {
                throw new RuntimeException("a new table $m[1] has no column $m[2] $m[3]");
            }
            continue;
        }
        if (!preg_match('/^CREATE TABLE IF NOT EXISTS (\w+) \((.*)\)\s*ENGINE=InnoDB DEFAULT CHARSET=utf8mb4$/s', $stmt, $m)) {
            throw new RuntimeException('not a table of the usual build: ' . substr($stmt, 0, 60));
        }
        [$table, $body] = [$m[1], $m[2]];
        $parts = [];
        $depth = 0;
        $cur = '';
        foreach (str_split($body) as $ch) {
            if ($ch === '(') $depth++;
            if ($ch === ')') $depth--;
            if ($ch === ',' && $depth === 0) {
                $parts[] = trim($cur);
                $cur = '';
                continue;
            }
            $cur .= $ch;
        }
        $parts[] = trim($cur);
        $cols = [];
        $index = [];
        $pk = null;
        $auto = null;
        foreach ($parts as $p) {
            if (preg_match('/^PRIMARY KEY \((.+)\)$/', $p, $mm)) {
                $pk = $mm[1];
                continue;
            }
            if (preg_match('/^(UNIQUE )?KEY (\w+) \((.+)\)$/', $p, $mm)) {
                $index[] = sprintf('CREATE %sINDEX %s_%s ON %s (%s)', $mm[1] !== '' ? 'UNIQUE ' : '', $table, $mm[2], $table, $mm[3]);
                continue;
            }
            if (!preg_match('/^(\w+)\s+(.+)$/s', $p, $mm)) throw new RuntimeException("$table: cannot read $p");
            [$name, $rest] = [$mm[1], $mm[2]];
            $type = preg_match('/^(BIGINT|INT|TINYINT|SMALLINT)\b/i', $rest) ? 'INTEGER'
                : (preg_match('/^DOUBLE\b/i', $rest) ? 'REAL' : (preg_match('/^(MEDIUM)?BLOB\b/i', $rest) ? 'BLOB' : 'TEXT'));
            if (stripos($rest, 'AUTO_INCREMENT') !== false) {
                $auto = $name;
                $cols[] = "$name INTEGER PRIMARY KEY AUTOINCREMENT";
                continue;
            }
            $col = "$name $type" . (preg_match('/NOT NULL/', $rest) ? ' NOT NULL' : '');
            if (preg_match("/DEFAULT ('(?:[^']|'')*'|-?\\d+)/", $rest, $d)) $col .= ' DEFAULT ' . $d[1];
            if (preg_match('/PRIMARY KEY/', $rest)) $col .= ' PRIMARY KEY';
            $cols[] = $col;
        }
        if ($pk !== null && $pk !== $auto) $cols[] = "PRIMARY KEY ($pk)";
        $out[] = "CREATE TABLE $table (" . implode(', ', $cols) . ')';
        array_push($out, ...$index);
    }
    return $out;
}

// the tables AntiFake writes into the shared database (af_shared.inc AFS_*_COLS) and af_web_servers of 2.2.0
function aft_source_schema(PDO $db): void
{
    $db->exec("CREATE TABLE af_db_profiles (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '', steam TEXT NULL, computer TEXT NULL,
        address TEXT NULL, last_played TEXT NULL, time_played INTEGER NOT NULL DEFAULT 0, data BLOB NULL, version INTEGER NOT NULL DEFAULT 0,
        seq INTEGER NOT NULL DEFAULT 0, updated_by INTEGER NOT NULL DEFAULT 0, updated_at TEXT NULL)");
    $db->exec('CREATE INDEX af_db_profiles_seq ON af_db_profiles (seq)');
    $db->exec('CREATE TABLE af_db_verdicts (a INTEGER NOT NULL, b INTEGER NOT NULL, verdict INTEGER NOT NULL DEFAULT 0, decided REAL NOT NULL DEFAULT 0,
        decided_by TEXT NULL, seq INTEGER NOT NULL DEFAULT 0, updated_by INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (a, b))');
    $db->exec('CREATE TABLE af_db_geo (address TEXT NOT NULL PRIMARY KEY, data BLOB NULL, looked_up REAL NOT NULL DEFAULT 0,
        seq INTEGER NOT NULL DEFAULT 0, updated_by INTEGER NOT NULL DEFAULT 0)');
    $db->exec('CREATE TABLE af_db_meta (name TEXT NOT NULL PRIMARY KEY, value INTEGER NOT NULL DEFAULT 0)');
    $db->exec("CREATE TABLE af_web_servers (server_id INTEGER NOT NULL PRIMARY KEY, version TEXT NOT NULL DEFAULT '', name TEXT NULL,
        port INTEGER NOT NULL DEFAULT 0, codepage INTEGER NOT NULL DEFAULT 1250, data_format INTEGER NOT NULL DEFAULT 6, started_at TEXT NULL,
        seen_at TEXT NULL, retention TEXT NOT NULL DEFAULT '', shared_gen INTEGER NOT NULL DEFAULT 0, settings_gen INTEGER NOT NULL DEFAULT 0,
        settings TEXT NULL, status TEXT NULL)");
}

// all rows of some tables, sorted, for comparing two states
function aft_dump(PDO $db, array $tables): array
{
    $out = [];
    foreach ($tables as $t) {
        $rows = $db->query("SELECT * FROM $t")->fetchAll(PDO::FETCH_ASSOC);
        // bytes that are no UTF-8 (a record) as {"b": base64}, so a restore gets them back exactly
        $rows = array_map(static fn(array $r): string => json_encode(array_map(static fn($v) => $v === null ? null
            : (preg_match('//u', (string) $v) ? (string) $v : ['b' => base64_encode((string) $v)]), $r), JSON_THROW_ON_ERROR), $rows);
        sort($rows);
        $out[$t] = $rows;
    }
    return $out;
}

// rows of tables copied from one database into another (a restore from a copy)
function aft_restore(PDO $db, array $copy): void
{
    foreach ($copy as $t => $rows) {
        $db->exec("DELETE FROM $t");
        foreach ($rows as $json) {
            $r = array_map(static fn($v) => is_array($v) ? base64_decode($v['b']) : $v, json_decode($json, true));
            $st = $db->prepare("INSERT INTO $t (" . implode(', ', array_keys($r)) . ') VALUES (' . implode(', ', array_fill(0, count($r), '?')) . ')');
            $i = 1;
            foreach ($r as $value) $st->bindValue($i++, $value, $value === null ? PDO::PARAM_NULL : (preg_match('//u', (string) $value) ? PDO::PARAM_STR : PDO::PARAM_LOB));
            $st->execute();
        }
    }
}

const AFT_ARCHIVE = ['afa_visits', 'afa_days', 'afa_totals', 'afa_accounts', 'afa_gaps', 'afa_state'];
const AFT_SOURCE = ['af_db_profiles', 'af_db_geo', 'af_db_verdicts', 'af_db_meta'];

// A source database, the website's tables and a worker on them, with a clock of the test: the game, the database and
// the worker all say $t unless a test moves one of them.
final class AftEnv
{
    public PDO $src;
    public PDO $dst;
    public AfWork $w;
    public int $t;
    public ?int $dbT = null;      // the database's clock when it differs from $t
    public ?int $gameT = null;    // the clock the game writes updated_at with when it differs from $t

    public function __construct(array $cfg = [], string $now = '2026-12-14 12:00:00')
    {
        require_once AFT_ROOT . '/website/lib/antifake_index.php';
        $this->src = aft_pdo();
        $this->dst = aft_pdo();
        aft_source_schema($this->src);
        foreach (['antifake.sql', 'antifake-site.sql'] as $f) {
            foreach (aft_ddl(AFT_ROOT . '/website/tools/' . $f) as $s) $this->dst->exec($s);
        }
        $this->dst->exec('CREATE TABLE zs_players (server_id INTEGER NOT NULL, profile_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT \'\',
            site_steam TEXT NULL, steam_id TEXT NULL, last_seen TEXT NULL, PRIMARY KEY (server_id, profile_id))');
        $this->t = (int) af_unix($now);
        $this->w = new AfWork($this->src, $this->dst, $cfg + ['codepage' => 1250, 'archive_visit_days' => 365, 'archive_day_days' => 400,
            'servers' => [1 => 1]]);
        $this->w->clock = fn(): int => $this->t;
        $this->w->dbClock = fn(): array => [gmdate('Y-m-d H:i:s', $this->dbT ?? $this->t), $this->dbT ?? $this->t];
        $this->w->started = $this->t - 3600;
        $this->meta(['seq' => 0, 'next_profile' => 1, 'format' => 6, 'joined_1' => 1000]);
    }

    public function at(string $when): void
    {
        $this->t = (int) af_unix($when);
    }

    public function meta(array $set): void
    {
        foreach ($set as $k => $v) {
            if ($v === null) {
                $this->src->prepare('DELETE FROM af_db_meta WHERE name = ?')->execute([$k]);
                continue;
            }
            $this->src->prepare('DELETE FROM af_db_meta WHERE name = ?')->execute([$k]);
            $this->src->prepare('INSERT INTO af_db_meta (name, value) VALUES (?, ?)')->execute([$k, (int) $v]);
        }
    }

    public function metaValue(string $k): int
    {
        return (int) afw_val($this->src, 'SELECT value FROM af_db_meta WHERE name = ?', [$k]);
    }

    // one exchange of a game server: the row as SharedRow writes it, the next seq for it
    public function put(int $id, ?string $data, int $by = 1, ?string $updated = null): void
    {
        $seq = $this->metaValue('seq') + 1;
        $cols = ['name' => '', 'steam' => null, 'computer' => '', 'address' => '', 'last_played' => null, 'time_played' => 0];
        if ($data !== null) {
            $rec = af_unpack_profile($data);
            if ($rec['ok']) $cols = af_header_columns($rec, 1250);
        }
        $version = (int) afw_val($this->src, 'SELECT version FROM af_db_profiles WHERE id = ?', [$id]);
        $this->src->prepare('DELETE FROM af_db_profiles WHERE id = ?')->execute([$id]);
        $this->src->prepare('INSERT INTO af_db_profiles (id, name, steam, computer, address, last_played, time_played, data, version, seq, updated_by, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$id, $cols['name'], $cols['steam'], $cols['computer'], $cols['address'],
            $cols['last_played'], $cols['time_played'], $data, $version + 1, $seq, $by, $updated ?? gmdate('Y-m-d H:i:s', $this->gameT ?? $this->t)]);
        $this->meta(['seq' => $seq, 'next_profile' => max($this->metaValue('next_profile'), $id + 1)]);
    }

    public function record(int $id, array $o, int $by = 1, ?string $updated = null): void
    {
        $this->put($id, aft_record($o), $by, $updated);
    }

    // the switches of the panel as the panel sends them (afx_jobs kind 'site', af_site_send()): the next pass applies them
    public function site(array $values): int
    {
        $this->dst->prepare("INSERT INTO afx_jobs (kind, admin, created_at, payload) VALUES ('site', 'test', CURRENT_TIMESTAMP, ?)")
            ->execute([json_encode(af_site_worker_part($values), JSON_THROW_ON_ERROR)]);
        return (int) $this->dst->lastInsertId();
    }

    public function pass(array $opt = []): array
    {
        return af_index_pass($this->w, $opt + ['no_extras' => false]);
    }

    public function val(string $sql, array $args = [])
    {
        return afw_val($this->dst, $sql, $args);
    }

    // rows with every value as text (SQLite gives whole numbers as numbers, the tests compare text)
    public function rows(string $sql, array $args = []): array
    {
        return array_map(static fn(array $r): array => array_map(static fn($x) => $x === null ? null : (string) $x, $r), afw_rows($this->dst, $sql, $args));
    }

    public function astate(string $name): int
    {
        return (int) ($this->val('SELECT value FROM afa_state WHERE name = ?', [$name]) ?? 0);
    }

    public function xstate(string $name): int
    {
        return (int) ($this->val('SELECT value FROM afx_state WHERE name = ?', [$name]) ?? 0);
    }

    // one account's archive alone, in a transaction, as a pass does it; the rows it wrote
    public function archive(int $id): int
    {
        $row = afw_row($this->src, 'SELECT * FROM af_db_profiles WHERE id = ?', [$id]);
        $rec = af_unpack_profile((string) $row['data']);
        $before = $this->w->writes;
        $this->w->astate = [];
        $this->w->periods = null;
        $this->w->gameNow = null;
        $this->dst->beginTransaction();
        af_archive_account($this->w, $id, $rec, $row);
        $this->dst->commit();
        return $this->w->writes - $before;
    }
}
