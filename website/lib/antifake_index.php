<?php
// The index of AntiFake (PLAN.md 3.4-3.7): the background worker (tools/antifake-worker.php) reads the shared database
// of the game servers (af_db_profiles, af_db_geo, af_db_verdicts, af_db_meta) on a connection of its own that only
// reads and never locks, and writes the tables of the website on a second one: the index afx_*, the public set
// zs_afpub_* and, through lib/antifake_archive.php, the archive afa_*. Only what changed is written, one transaction
// an account, so a pass over the same data writes nothing. Loaded by the worker only, never by a page.
//
// The SQL here is plain SELECT, INSERT, UPDATE and DELETE (no statement of one engine): the tests run it on SQLite.
// No query of the writing connection names af_db_ (it has no rights there), and nothing here locks a row it reads.
declare(strict_types=1);

require_once __DIR__ . '/antifake_codec.php';
require_once __DIR__ . '/antifake.php';
require_once __DIR__ . '/antifake_archive.php';
// 7.11.0: "My AntiFake data" on request (WWW-32)
require_once __DIR__ . '/antifake_own.php';

const AF_PAGE = 200;                 // accounts read from the source at a time
const AF_GEO_PAGE = 500;
const AF_PROFILES_EVERY = 600;       // the links to ZitroStats profiles of the accounts of the last 30 days
const AF_PROFILES_RETRY = 60;        // ... when they could not be read
const AF_PROFILES_DAYS = 30;
const AF_DAILY = 86400;
const AF_TOTALS_EVERY = 60;
const AF_STATS_EVERY = 600;
// What the index takes from a record: raise it when that changes (a new column, a number counted another way), and the
// next pass reads every account again (af_index_older)
const AF_INDEX_BUILD = 1;

// what one worker works with: the two connections, its settings and the clocks (the tests replace the clocks)
final class AfWork
{
    public PDO $src;
    public PDO $dst;
    public string $stats = '';       // the prefix of the website's tables (`soldat_stats`.) or '' when they are beside
    public array $cfg = [];
    public array $site = [];
    public array $codepages = [];    // MysqlServerId => its code page (af_web_servers, AntiFake 2.2.0)
    public array $servers = [];      // the rows of af_web_servers
    public array $map = [];          // ZitroStats server => AntiFake server (af_server_map)
    public ?int $gameNow = null;     // the game clock now: the database's clock and clock_offset (the archive's "today")
    public array $forget = [];       // accounts emptied in this pass whose archive waits for af_archive_removals
    public ?array $periods = null;   // the archive's periods in effect (af_archive_periods), once a pass
    public bool $fresh = false;      // the previous pass was moments ago: rows of the newest exchange are fresh
    public array $staleMarked = [];  // the sums of periods already marked in this pass
    public int $cleanTried = 0;      // the last try of the clean-up by age (at most once an hour)
    public int $writes = 0;          // rows written into the tables of data (not the state rows)
    public int $started;
    public ?Closure $clock = null;   // time() of this process
    public ?Closure $dbClock = null; // [NOW() as 'Y-m-d H:i:s', UNIX_TIMESTAMP()] of the database
    public ?Closure $say = null;
    public array $xstate = [];       // afx_state as it is in the table
    public array $astate = [];       // afa_state as it is in the table
    public ?array $players = null;   // the ZitroStats profiles (af_players_snapshot)
    public int $playersAt = 0;
    public array $problems = [];
    public bool $pubOn = false;      // the list "Last visitors" may be shown: the public set is kept (af_public_visible)
    public int $pubFillPage = 2000;  // accounts a pass when the public set is filled from the index
    public array $patternDirty = []; // accounts whose visits changed: the patterns of their pairs are counted again
    public array $patternAt = [];    // ... at most once in 10 minutes an account (af_patterns_due)
    public bool $inJobs = false;     // af_jobs_run() is working: the pass of a rebuild job takes no job (audit AM1-02)

    public function __construct(PDO $src, PDO $dst, array $cfg)
    {
        $this->src = $src;
        $this->dst = $dst;
        $this->cfg = $cfg;
        $this->started = time();
        $stats = (string) ($cfg['stats_db'] ?? '');
        $this->stats = $stats === '' ? '' : '`' . $stats . '`.';
    }

    public function now(): int
    {
        return $this->clock ? (int) ($this->clock)() : time();
    }

    // the database's clock: its wall clock (NOW()) and the seconds since 1970 (UNIX_TIMESTAMP())
    public function dbNow(): array
    {
        if ($this->dbClock) return ($this->dbClock)();
        $r = $this->dst->query('SELECT NOW(), UNIX_TIMESTAMP()')->fetch(PDO::FETCH_NUM);
        return [(string) $r[0], (int) $r[1]];
    }

    public function log(string $line): void
    {
        if ($this->say) ($this->say)($line);
    }
}

// ---------------- the database, portable ----------------

function afw_q(PDO $db, string $sql, array $args = []): PDOStatement
{
    $st = $db->prepare($sql);
    $i = 1;
    foreach ($args as $a) {
        if (is_int($a)) $st->bindValue($i, $a, PDO::PARAM_INT);
        elseif ($a === null) $st->bindValue($i, null, PDO::PARAM_NULL);
        else $st->bindValue($i, (string) $a, PDO::PARAM_STR);
        $i++;
    }
    $st->execute();
    return $st;
}

function afw_rows(PDO $db, string $sql, array $args = []): array
{
    return afw_q($db, $sql, $args)->fetchAll(PDO::FETCH_ASSOC);
}

function afw_row(PDO $db, string $sql, array $args = []): ?array
{
    $r = afw_q($db, $sql, $args)->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}

function afw_val(PDO $db, string $sql, array $args = [])
{
    $v = afw_q($db, $sql, $args)->fetchColumn();
    return $v === false ? null : $v;
}

// a statement that changes data of the website: counted, so a pass can say it wrote nothing
function afw_exec(AfWork $w, string $sql, array $args = []): int
{
    $n = afw_q($w->dst, $sql, $args)->rowCount();
    $w->writes += $n;
    return $n;
}

// the name of a table of the website's own database (zs_afpub_*, zs_players)
function afw_t(AfWork $w, string $table): string
{
    return $w->stats . $table;
}

function afw_insert(AfWork $w, string $table, array $row): void
{
    afw_exec($w, 'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES ('
        . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
}

// UPDATE $table SET <$set> WHERE <$key>
function afw_update(AfWork $w, string $table, array $set, array $key): void
{
    $cols = [];
    foreach (array_keys($set) as $c) $cols[] = $c . ' = ?';
    $where = [];
    foreach (array_keys($key) as $c) $where[] = $c . ' = ?';
    afw_exec($w, 'UPDATE ' . $table . ' SET ' . implode(', ', $cols) . ' WHERE ' . implode(' AND ', $where),
        array_merge(array_values($set), array_values($key)));
}

function afw_delete(AfWork $w, string $table, array $key): void
{
    $where = [];
    foreach (array_keys($key) as $c) $where[] = $c . ' = ?';
    afw_exec($w, 'DELETE FROM ' . $table . ' WHERE ' . implode(' AND ', $where), array_values($key));
}

// a value as the database gives it back, for comparing: numbers and text alike
function afw_norm($v): ?string
{
    if ($v === null) return null;
    if (is_bool($v)) return $v ? '1' : '0';
    if (is_float($v)) return (string) (int) $v === (string) $v ? (string) (int) $v : (string) $v;
    return (string) $v;
}

// the columns of $want that $have does not hold the same
function afw_changed(array $want, ?array $have): array
{
    if ($have === null) return $want;
    $out = [];
    foreach ($want as $k => $v) {
        if (!array_key_exists($k, $have) || afw_norm($v) !== afw_norm($have[$k])) $out[$k] = $v;
    }
    return $out;
}

// Rows of one key set made to be $want (key => row): INSERT the new, UPDATE the changed columns, DELETE the gone.
// $have comes from the table; $keys are the key columns (kept in every row of $want).
function afw_sync(AfWork $w, string $table, array $keys, array $want, array $have): void
{
    foreach ($have as $k => $row) {
        if (!isset($want[$k])) afw_delete($w, $table, array_intersect_key($row, array_flip($keys)));
    }
    foreach ($want as $k => $row) {
        if (!isset($have[$k])) {
            afw_insert($w, $table, $row);
            continue;
        }
        $set = afw_changed(array_diff_key($row, array_flip($keys)), $have[$k]);
        if ($set) afw_update($w, $table, $set, array_intersect_key($row, array_flip($keys)));
    }
}

// ---------------- the state rows ----------------

function af_xstate(AfWork $w, string $name, $default = 0)
{
    if (!$w->xstate) {
        foreach (afw_rows($w->dst, 'SELECT name, value, note FROM afx_state') as $r) $w->xstate[$r['name']] = $r;
        $w->xstate['.'] = ['name' => '.', 'value' => 0, 'note' => null];
    }
    return isset($w->xstate[$name]) ? (int) $w->xstate[$name]['value'] : $default;
}

function af_xstate_note(AfWork $w, string $name): ?string
{
    af_xstate($w, $name);
    return isset($w->xstate[$name]) ? $w->xstate[$name]['note'] : null;
}

// written only when it differs
function af_xstate_set(AfWork $w, string $name, int $value, ?string $note = null): void
{
    af_xstate($w, $name);
    $note = $note === null ? null : substr($note, 0, 255);
    $old = $w->xstate[$name] ?? null;
    if ($old !== null && (int) $old['value'] === $value && $old['note'] === $note) return;
    if ($old === null) afw_q($w->dst, 'INSERT INTO afx_state (name, value, note) VALUES (?, ?, ?)', [$name, $value, $note]);
    else afw_q($w->dst, 'UPDATE afx_state SET value = ?, note = ? WHERE name = ?', [$value, $note, $name]);
    $w->xstate[$name] = ['name' => $name, 'value' => $value, 'note' => $note];
}

// ---------------- the source (reading connection only) ----------------

// the rows of af_db_meta: seq, next_profile, joined_<id>, format, retired_<id>; null when the source cannot be read
// ($why: down, no_tables, mirror_only)
function af_source_meta(AfWork $w, ?string &$why = null): ?array
{
    try {
        $meta = [];
        foreach (afw_rows($w->src, 'SELECT name, value FROM af_db_meta') as $r) $meta[(string) $r['name']] = (int) $r['value'];
        return $meta;
    } catch (PDOException $e) {
        $code = (string) ($e->errorInfo[1] ?? '');
        if ($code === '1146' || stripos($e->getMessage(), 'no such table') !== false) {
            // Engine = mirror writes af_profiles and af_meta instead (WWW-40 would read them)
            try {
                afw_q($w->src, 'SELECT 1 FROM af_profiles WHERE 1 = 0');
                $why = 'mirror_only';
            } catch (PDOException $e2) {
                $why = 'no_tables';
            }
        } else {
            $why = 'down';
        }
        return null;
    }
}

// af_web_servers (AntiFake 2.2.0): the state and settings each server publishes; [] for 2.1.1
function af_source_servers(AfWork $w): array
{
    try {
        $out = [];
        foreach (afw_rows($w->src, 'SELECT server_id, version, name, port, codepage, data_format, started_at, seen_at, retention, '
            . 'shared_gen, settings_gen, settings FROM af_web_servers') as $r) {
            $out[(int) $r['server_id']] = $r;
        }
        return $out;
    } catch (PDOException $e) {
        return [];
    }
}

function af_joined(array $meta, string $prefix = 'joined_'): array
{
    $out = [];
    foreach ($meta as $k => $v) {
        if (strncmp($k, $prefix, strlen($prefix)) === 0 && preg_match('/^\d+$/D', substr($k, strlen($prefix)))) $out[(int) substr($k, strlen($prefix))] = $v;
    }
    ksort($out);
    return $out;
}

// the servers that left the shared database for good (retired_<id> = 1, AntiFake 2.2.0)
function af_retired(array $meta): array
{
    return array_keys(array_filter(af_joined($meta, 'retired_'), static fn($v): bool => (int) $v !== 0));
}

// the code page of the names a server writes (MysqlCodepage): af_web_servers, else the worker's setting
function af_codepage_of(AfWork $w, int $server): int
{
    return $w->codepages[$server] ?? (int) ($w->cfg['codepage'] ?? 1250);
}

// ---------------- one account ----------------

// What the index holds of one source row: the account row and, for a good account, its entries, visits, places and
// profiles and its rows of the public set. The record is the source's (af_db_profiles), $now the database's clock.
function af_index_build(AfWork $w, array $row, string $now): array
{
    $id = (int) $row['id'];
    $data = $row['data'];
    $cp = af_codepage_of($w, (int) $row['updated_by']);
    $src = ['src_version' => (int) $row['version'], 'src_seq' => (int) $row['seq'], 'src_server' => (int) $row['updated_by'],
        'src_updated' => $row['updated_at'], 'src_bytes' => strlen((string) $data)];
    $rec = af_unpack_profile((string) $data);
    if (!$rec['ok']) {
        // unreadable: what the columns beside the record say, nothing else (the archive stays as it is)
        $acc = af_account_defaults() + $src;
        $acc['id'] = $id;
        $acc['state'] = 2;
        $acc['note'] = substr('unreadable record: ' . $rec['error'], 0, 190);
        $acc['name'] = af_shown(af_utf8_left(af_clean_utf8((string) $row['name']), 64));
        $acc['steam'] = $row['steam'] === null || $row['steam'] === '' ? null : af_utf8_left(af_clean_utf8((string) $row['steam']), 32);
        $acc['computer'] = $row['computer'] === null || $row['computer'] === '' ? null : af_utf8_left(af_clean_utf8((string) $row['computer']), 32);
        $acc['address'] = $row['address'] === null || $row['address'] === '' ? null : af_utf8_left(af_clean_utf8((string) $row['address']), 46);
        $acc['last_played'] = $row['last_played'];
        $acc['time_played'] = (int) $row['time_played'];
        return ['account' => $acc, 'rec' => null, 'entries' => [], 'visits' => [], 'places' => [], 'profiles' => [], 'public' => null];
    }
    $h = $rec['head'];
    $ccp = af_console_cp($cp);
    $state = af_profile_empty($rec) ? 1 : (af_is_technical($rec) ? 4 : 0);
    $visits = af_keep_newest($rec['visits'], AF_MAX_VISITS);
    $newest = null;
    foreach ($visits as $v) {
        if (af_date_ok((float) $v['started']) && ($newest === null || $v['started'] > $newest['started'])) $newest = $v;
    }
    $s = $rec['steam'];
    $persona = $s['persona'] === '' ? null : af_shown(af_utf8_left(af_clean_utf8(af_cp_text(af_text_kept($s['persona'], $ccp), $ccp)), 64));
    $acc = [
        'id' => $id, 'state' => $state, 'note' => $rec['warn'] ? substr('warning: ' . implode(', ', $rec['warn']), 0, 190) : null,
        'name' => af_shown(af_db_text($h['name'], $cp, 64)), 'name_plain' => af_name_plain($h['name']),
        'steam' => $h['steam'] === '' ? null : af_raw_text($h['steam'], 32),
        'computer' => $h['hwid'] === '' ? null : af_db_text($h['hwid'], $cp, 32),
        'address' => $h['ip'] === '' ? null : af_raw_text($h['ip'], 46),
        'registered' => af_dt((float) $h['register_time']), 'last_played' => af_dt((float) $h['last_played']),
        'time_played' => (int) $h['time_played'], 'time_spectator' => (int) $h['time_spectator'],
        'logins' => (int) array_sum(array_column($rec['lists'][AF_KIND_NAME], 'logins')),   // counted under each name apart
        'names' => min(65535, count($rec['lists'][0])), 'steams' => min(65535, count($rec['lists'][1])),
        'computers' => min(65535, count($rec['lists'][2])), 'addresses' => min(65535, count($rec['lists'][3])),
        'visits' => min(65535, count($rec['visits'])),
        'last_visit' => $newest ? af_dt((float) $newest['started']) : null,
        'last_country' => $newest ? af_raw_text($newest['country'], 4) : null,
        'visit_flags' => $newest ? (int) $newest['flags'] : 0,
        'steam_id' => $s['steam_id'] === '' ? null : af_raw_text($s['steam_id'], 24), 'steam_persona' => $persona,
        'steam_country' => $s['country'] === '' ? null : af_raw_text($s['country'], 4),
        'steam_created' => af_dt((float) $s['created']) === null ? null : substr((string) af_dt((float) $s['created']), 0, 10),
        'steam_fetched' => af_dt((float) $s['fetched']), 'steam_visible' => (int) $s['visible'],
        'vac_bans' => (int) $s['vac_bans'], 'game_bans' => (int) $s['game_bans'], 'community_ban' => (int) $s['community_ban'],
        'trade_ban' => (int) $s['trade_ban'], 'days_since_ban' => (int) $s['days_since_last_ban'],
        'bans_unsure' => $s['filler'] & 1,   // STEAM_BANS_UNSURE
    ] + $src;
    $out = ['account' => $acc, 'rec' => $rec, 'entries' => [], 'visits' => [], 'places' => [], 'profiles' => [], 'public' => null];
    if ($state !== 0) {
        $acc['keys_hash'] = '';
        $out['account'] = $acc;
        return $out;
    }
    // the four lists; the value is the library's exact text, the key of the links
    foreach ($rec['lists'] as $kind => $list) {
        foreach ($list as $e) {
            if ($e['text'] === '') continue;
            $value = af_db_text($e['text'], $cp, 64);
            $plain = $kind === AF_KIND_NAME ? af_name_plain($e['text']) : ($kind === AF_KIND_ADDRESS ? substr(af_net24($value), 0, 64) : '');
            if (!mb_check_encoding($plain, 'ASCII')) $plain = '';
            $k = $kind . "\0" . $value;
            $new = ['account_id' => $id, 'kind' => $kind, 'value' => $value, 'plain' => $plain, 'logins' => (int) $e['logins'],
                'time_played' => (int) $e['played'], 'time_spectator' => (int) $e['spectator'],
                'first_used' => af_dt((float) $e['first_date']), 'last_used' => af_dt((float) $e['last_date']),
                'is_current' => $e['last_used'] ? 1 : 0];
            if (isset($out['entries'][$k])) {
                // the same text twice in a list (a merge of two servers): one entry, the counts added up
                $old = $out['entries'][$k];
                $new['logins'] += $old['logins'];
                $new['time_played'] += $old['time_played'];
                $new['time_spectator'] += $old['time_spectator'];
                $new['first_used'] = af_min_dt($old['first_used'], $new['first_used']);
                $new['last_used'] = af_max_dt($old['last_used'], $new['last_used']);
                $new['is_current'] = max($old['is_current'], $new['is_current']);
            }
            $out['entries'][$k] = $new;
        }
    }
    // the mirror of the visits (the newest 200, in the order of the record) and the same without anything but times
    foreach ($visits as $pos => $v) {
        $started = af_dt((float) $v['started']);
        if ($started === null) continue;   // no key without a date (the mirror of AntiFake skips them as well)
        $out['visits'][$pos] = ['account_id' => $id, 'pos' => $pos, 'started' => $started, 'seconds' => max(0, (int) $v['seconds']),
            'name' => af_shown(af_db_text($v['name'], $cp, 64)), 'address' => af_raw_text($v['ip'], 46),
            'computer' => af_db_text($v['hwid'], $cp, 32), 'country' => af_raw_text($v['country'], 4),
            'confidence' => (int) $v['confidence'], 'flags' => (int) $v['flags'], 'servers' => (int) $v['servers']];
    }
    $keys = [];
    foreach ($out['entries'] as $e) {
        if ($e['kind'] !== AF_KIND_NAME) $keys[] = $e['kind'] . ':' . $e['value'];
    }
    sort($keys, SORT_STRING);
    $acc['keys_hash'] = sha1(implode("\n", $keys) . "\n" . $acc['name_plain']);
    $out['account'] = $acc;
    $out['places'] = af_places_of($w, $id, $out['entries']);
    $out['profiles'] = af_profiles_for($w, $id, $rec, $acc['name']);
    $pub = [];
    foreach ($out['visits'] as $pos => $v) {
        $pub[$pos] = ['account_id' => $id, 'pos' => $pos, 'started' => $v['started'], 'seconds' => $v['seconds'], 'servers' => $v['servers']];
    }
    $out['public'] = ['account' => ['account_id' => $id, 'name' => $acc['name'], 'last_visit' => $acc['last_visit']], 'visits' => $pub];
    return $out;
}

function af_account_defaults(): array
{
    return ['note' => null, 'name' => '', 'name_plain' => '', 'steam' => null, 'computer' => null, 'address' => null, 'registered' => null,
        'last_played' => null, 'time_played' => 0, 'time_spectator' => 0, 'logins' => 0, 'names' => 0, 'steams' => 0, 'computers' => 0,
        'addresses' => 0, 'visits' => 0, 'last_visit' => null, 'last_country' => null, 'visit_flags' => 0, 'steam_id' => null,
        'steam_persona' => null, 'steam_country' => null, 'steam_created' => null, 'steam_fetched' => null, 'steam_visible' => 0,
        'vac_bans' => 0, 'game_bans' => 0, 'community_ban' => 0, 'trade_ban' => 0, 'days_since_ban' => 0, 'bans_unsure' => 0, 'keys_hash' => ''];
}

function af_min_dt(?string $a, ?string $b): ?string
{
    if ($a === null) return $b;
    if ($b === null) return $a;
    return strcmp($a, $b) <= 0 ? $a : $b;
}

function af_max_dt(?string $a, ?string $b): ?string
{
    if ($a === null) return $b;
    if ($b === null) return $a;
    return strcmp($a, $b) >= 0 ? $a : $b;
}

// the places of an account: the place of each of its addresses (afx_geo), with the count of addresses and the last use
function af_places_of(AfWork $w, int $id, array $entries): array
{
    $addr = [];
    foreach ($entries as $e) {
        if ($e['kind'] === AF_KIND_ADDRESS) $addr[$e['value']] = $e['last_used'];
    }
    if (!$addr) return [];
    $out = [];
    foreach (array_chunk(array_keys($addr), 200) as $chunk) {
        $rows = afw_rows($w->dst, 'SELECT address, place_id FROM afx_geo WHERE place_id > 0 AND address IN ('
            . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk);
        foreach ($rows as $r) {
            $p = (int) $r['place_id'];
            $last = $addr[(string) $r['address']] ?? null;
            if (!isset($out[$p])) $out[$p] = ['account_id' => $id, 'place_id' => $p, 'addresses' => 0, 'last_used' => null];
            $out[$p]['addresses'] = min(65535, $out[$p]['addresses'] + 1);
            $out[$p]['last_used'] = af_max_dt($out[$p]['last_used'], $last);
        }
    }
    ksort($out);
    return $out;
}

// The rows of the index for one source row written in one transaction, only what differs. The archive part goes
// into the same transaction; when the index cannot be written, the archive is tried again alone and the account gets
// state 3 (PLAN.md 3.6 point 3). Returns the state, or -1 for a row without data (skipped).
function af_index_account(AfWork $w, array $row): int
{
    if ($row['data'] === null) return -1;
    $id = (int) $row['id'];
    [$now] = $w->dbNow();
    $built = af_index_build($w, $row, $now);
    $state = (int) $built['account']['state'];
    try {
        $w->dst->beginTransaction();
        $old = afw_row($w->dst, 'SELECT * FROM afx_accounts WHERE id = ?', [$id]);
        af_index_write($w, $id, $built, $old, $now);
        af_archive_of($w, $id, $built, $row);
        $w->dst->commit();
        if ($old === null || (string) $old['keys_hash'] !== (string) $built['account']['keys_hash'] || (int) $old['state'] !== $state) {
            af_xstate_set($w, 'links_dirty', 1);
        }
        // a changed row is play (or a correction): the patterns of the account's pairs are counted again soon
        $w->patternDirty[$id] = true;
        return $state;
    } catch (Throwable $e) {
        if ($w->dst->inTransaction()) $w->dst->rollBack();
        // the state rows and the marks written in the transaction are gone with it
        $w->astate = [];
        $w->staleMarked = [];
        $w->forget = array_diff_key($w->forget, [$id => true]);
        $why = af_error_text($e);
        $w->log("account id $id: the index could not be written ($why)");
        // the archive alone: an error of the index must not cost a visit
        if ($state === 0 || $state === 1 || $state === 4) {
            try {
                $w->dst->beginTransaction();
                af_archive_of($w, $id, $built, $row);
                $w->dst->commit();
            } catch (Throwable $e2) {
                if ($w->dst->inTransaction()) $w->dst->rollBack();
                $w->astate = [];
                $w->staleMarked = [];
                $w->log("account id $id: the archive could not be written either (" . af_error_text($e2) . ')');
            }
        }
        af_index_failed($w, $id, $row, $why);
        return 3;
    }
}

// an error as a short text without the data (a PDO message can hold a value of the statement)
function af_error_text(Throwable $e): string
{
    if ($e instanceof PDOException) return 'database error ' . ($e->errorInfo[1] ?? $e->getCode());
    return get_class($e) . ($e->getMessage() !== '' ? ': ' . substr(preg_replace('/[^\x20-\x7E]/', '?', $e->getMessage()), 0, 120) : '');
}

// state 3 with a note, in a transaction of its own
function af_index_failed(AfWork $w, int $id, array $row, string $why): void
{
    try {
        [$now] = $w->dbNow();
        $note = substr('write failed: ' . $why, 0, 190);
        if (afw_val($w->dst, 'SELECT COUNT(*) FROM afx_accounts WHERE id = ?', [$id])) {
            afw_exec($w, 'UPDATE afx_accounts SET state = 3, note = ?, src_seq = ?, indexed_at = ? WHERE id = ?', [$note, (int) $row['seq'], $now, $id]);
        } else {
            afw_insert($w, 'afx_accounts', ['id' => $id, 'state' => 3, 'note' => $note, 'src_seq' => (int) $row['seq'], 'indexed_at' => $now]);
        }
        $w->problems[$id] = $why;
    } catch (Throwable $e) {
        $w->log("account id $id: not even its state could be written (" . af_error_text($e) . ')');
    }
}

// the index part of one account (inside the transaction of af_index_account)
function af_index_write(AfWork $w, int $id, array $built, ?array $old, string $now): void
{
    $acc = $built['account'];
    if ($old === null) {
        afw_insert($w, 'afx_accounts', $acc + ['indexed_at' => $now]);
    } else {
        $set = afw_changed($acc, $old);
        unset($set['id']);
        if ($set) afw_update($w, 'afx_accounts', $set + ['indexed_at' => $now], ['id' => $id]);
    }
    $have = [];
    foreach (afw_rows($w->dst, 'SELECT * FROM afx_entries WHERE account_id = ?', [$id]) as $r) $have[$r['kind'] . "\0" . $r['value']] = $r;
    afw_sync($w, 'afx_entries', ['account_id', 'kind', 'value'], $built['entries'], $have);
    $have = [];
    foreach (afw_rows($w->dst, 'SELECT * FROM afx_visits WHERE account_id = ?', [$id]) as $r) $have[(int) $r['pos']] = $r;
    afw_sync($w, 'afx_visits', ['account_id', 'pos'], $built['visits'], $have);
    af_places_write($w, $id, $built['places']);
    if ($built['profiles'] !== null) af_profiles_write($w, $id, $built['profiles']);
    if ($w->pubOn) af_public_write($w, $id, $built['public'], $now);
}

function af_places_write(AfWork $w, int $id, array $want): void
{
    $have = [];
    foreach (afw_rows($w->dst, 'SELECT * FROM afx_account_places WHERE account_id = ?', [$id]) as $r) $have[(int) $r['place_id']] = $r;
    $touched = array_keys(array_diff_key($want, $have) + array_diff_key($have, $want));
    afw_sync($w, 'afx_account_places', ['account_id', 'place_id'], $want, $have);
    foreach ($touched as $p) af_place_count($w, (int) $p);
}

// the number of accounts of one place
function af_place_count(AfWork $w, int $place): void
{
    $n = (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afx_account_places WHERE place_id = ?', [$place]);
    $have = afw_val($w->dst, 'SELECT accounts FROM afx_places WHERE place_id = ?', [$place]);
    if ($have !== null && (int) $have !== $n) afw_exec($w, 'UPDATE afx_places SET accounts = ? WHERE place_id = ?', [$n, $place]);
}

// the links to profiles in the index, and in the public set while the list is shown (PLAN.md 3.5)
function af_profiles_write(AfWork $w, int $id, array $want): void
{
    foreach ($w->pubOn ? ['afx_profiles', afw_t($w, 'zs_afpub_profiles')] : ['afx_profiles'] as $table) {
        $have = [];
        foreach (afw_rows($w->dst, 'SELECT * FROM ' . $table . ' WHERE account_id = ?', [$id]) as $r) $have[$r['server_id'] . ':' . $r['profile_id']] = $r;
        afw_sync($w, $table, ['account_id', 'server_id', 'profile_id'], $want, $have);
    }
}

// the public set: only a good account (state 0), nothing else of it; only while the list is shown (af_public_visible)
function af_public_write(AfWork $w, int $id, ?array $pub, string $now): void
{
    $table = afw_t($w, 'zs_afpub_accounts');
    $old = afw_row($w->dst, 'SELECT * FROM ' . $table . ' WHERE account_id = ?', [$id]);
    if ($pub === null) {
        if ($old !== null) afw_delete($w, $table, ['account_id' => $id]);
        afw_exec($w, 'DELETE FROM ' . afw_t($w, 'zs_afpub_visits') . ' WHERE account_id = ?', [$id]);
        return;
    }
    if ($old === null) afw_insert($w, $table, $pub['account'] + ['updated_at' => $now]);
    elseif ($set = afw_changed($pub['account'], $old)) afw_update($w, $table, $set + ['updated_at' => $now], ['account_id' => $id]);
    $have = [];
    foreach (afw_rows($w->dst, 'SELECT * FROM ' . afw_t($w, 'zs_afpub_visits') . ' WHERE account_id = ?', [$id]) as $r) $have[(int) $r['pos']] = $r;
    afw_sync($w, afw_t($w, 'zs_afpub_visits'), ['account_id', 'pos'], $pub['visits'], $have);
}

// the archive's part of one account: archived (good), forgotten (empty, demo recorder) or left alone (unreadable)
function af_archive_of(AfWork $w, int $id, array $built, array $row): void
{
    $state = (int) $built['account']['state'];
    if ($state === 0) af_archive_account($w, $id, $built['rec'], $row);
    elseif ($state === 1) af_archive_forget($w, $id, 'empty');
    elseif ($state === 4) af_archive_forget($w, $id, 'technical');
}

// every row of an account out of the index and the public set (an account the source no longer has)
function af_index_drop(AfWork $w, int $id): void
{
    foreach (['afx_entries', 'afx_visits', 'afx_profiles', afw_t($w, 'zs_afpub_visits'), afw_t($w, 'zs_afpub_profiles')] as $t) {
        afw_exec($w, 'DELETE FROM ' . $t . ' WHERE account_id = ?', [$id]);
    }
    $places = array_map('intval', array_column(afw_rows($w->dst, 'SELECT place_id FROM afx_account_places WHERE account_id = ?', [$id]), 'place_id'));
    afw_exec($w, 'DELETE FROM afx_account_places WHERE account_id = ?', [$id]);
    foreach ($places as $p) af_place_count($w, $p);
    afw_exec($w, 'DELETE FROM ' . afw_t($w, 'zs_afpub_accounts') . ' WHERE account_id = ?', [$id]);
    afw_exec($w, 'DELETE FROM afx_links WHERE a = ? OR b = ?', [$id, $id]);
    afw_exec($w, 'DELETE FROM afx_accounts WHERE id = ?', [$id]);
}

// ---------------- ZitroStats profiles (F-11, WWW-09) ----------------

// The profiles of the mapped ZitroStats servers, read once and kept for AF_PROFILES_EVERY seconds: by Steam account
// (site_steam), by the key of a computer (steam_id 'H:' + md5 of the computer in capitals) and by name (any case).
// 'failed': they could not be read. The links are then left as they are, and the state players_failed hides the list of
// the last visitors: who hides the activity is known only by the links (af_public_state). It outlives a restart and goes
// only when the links were made again (af_profiles_refresh).
function af_players_snapshot(AfWork $w, bool $fresh = false): array
{
    if (!$fresh && $w->players !== null && $w->now() - $w->playersAt < ($w->players['failed'] ? AF_PROFILES_RETRY : AF_PROFILES_EVERY)) return $w->players;
    $snap = ['steam' => [], 'hkey' => [], 'name' => [], 'failed' => false];
    try {
        $known = array_map('intval', array_column(afw_rows($w->dst, 'SELECT DISTINCT server_id FROM ' . afw_t($w, 'zs_players')), 'server_id'));
        $w->map = af_server_map($w->cfg, $w->site, $known);
        $servers = array_keys($w->map);
        $rows = $servers ? afw_rows($w->dst, 'SELECT server_id, profile_id, name, site_steam, steam_id FROM ' . afw_t($w, 'zs_players')
            . ' WHERE server_id IN (' . implode(', ', array_map('intval', $servers)) . ')') : [];
        foreach ($rows as $r) {
            $p = [(int) $r['server_id'], (int) $r['profile_id']];
            $steam = trim((string) ($r['site_steam'] ?? ''));
            if ($steam !== '' && $steam !== '0' && $steam !== 'S0') $snap['steam'][$steam][] = $p;
            $key = (string) ($r['steam_id'] ?? '');
            if (strncmp($key, 'H:', 2) === 0) $snap['hkey'][$key][] = $p;
            $snap['name'][af_name_key((string) $r['name'])][] = $p;
        }
    } catch (PDOException $e) {
        $snap['failed'] = true;
        // the servers known until now
        $w->map = af_server_map($w->cfg, $w->site, array_keys($w->map));
        if (af_xstate($w, 'players_failed', 0) === 0) {
            $w->log('the profiles of ZitroStats cannot be read (' . af_error_text($e) . '): the links to them stay, the list of last visitors is hidden until they can');
            af_xstate_set($w, 'players_failed', 1);
        }
    }
    $w->players = $snap;
    $w->playersAt = $w->now();
    return $snap;
}

function af_name_key(string $name): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
}

// The profiles of one account, server by server the surest way there is: 1 by its Steam accounts; for an account
// without Steam 2 by its computers; else 3 by the name it uses now (only to hide, never shown as a link). null: the
// profiles cannot be read now.
function af_profiles_for(AfWork $w, int $id, array $rec, string $name): ?array
{
    $snap = af_players_snapshot($w);
    if ($snap['failed']) return null;
    $found = [];
    $add = static function (array $list, int $how) use (&$found): void {
        foreach ($list as [$sid, $pid]) {
            if (!isset($found[$sid]) || $found[$sid]['how'] > $how) $found[$sid] = ['how' => $how, 'ids' => []];
            if ($found[$sid]['how'] === $how) $found[$sid]['ids'][$pid] = true;
        }
    };
    $steams = [];
    if ($rec['head']['steam'] !== '') $steams[] = $rec['head']['steam'];
    foreach ($rec['lists'][AF_KIND_STEAM] as $e) $steams[] = $e['text'];
    $forms = [];
    foreach ($steams as $s) {
        foreach (af_steam_forms($s) as $f) $forms[$f] = true;
    }
    foreach (array_keys($forms) as $f) $add($snap['steam'][$f] ?? [], 1);
    if (!$forms) {
        $hwids = [];
        if ($rec['head']['hwid'] !== '') $hwids[] = $rec['head']['hwid'];
        foreach ($rec['lists'][AF_KIND_COMPUTER] as $e) $hwids[] = $e['text'];
        foreach (array_unique($hwids) as $hw) $add($snap['hkey']['H:' . md5(strtoupper(trim($hw)))] ?? [], 2);
    }
    if ($name !== '') $add($snap['name'][af_name_key($name)] ?? [], 3);
    $out = [];
    ksort($found);
    foreach ($found as $sid => $f) {
        ksort($f['ids']);
        foreach (array_keys($f['ids']) as $pid) $out[$sid . ':' . $pid] = ['account_id' => $id, 'server_id' => $sid, 'profile_id' => $pid, 'how' => $f['how']];
    }
    return $out;
}

// Every AF_PROFILES_EVERY seconds the links of the accounts of the last 30 days are made again (a profile made
// after the account, a Steam account linked later) - of all accounts after the profiles could not be read, the accounts
// indexed meanwhile have none. null: they still cannot be read.
function af_profiles_refresh(AfWork $w): ?int
{
    [$now, $epoch] = $w->dbNow();
    $since = gmdate('Y-m-d H:i:s', (int) af_unix($now) - AF_PROFILES_DAYS * 86400);
    $all = af_xstate($w, 'players_failed', 0) > 0;
    if (af_players_snapshot($w, true)['failed']) return null;
    $ids = array_map('intval', array_column(afw_rows($w->dst, 'SELECT id FROM afx_accounts WHERE state = 0'
        . ($all ? '' : ' AND last_played >= ?'), $all ? [] : [$since]), 'id'));
    $changed = 0;
    foreach (array_chunk($ids, AF_PAGE) as $chunk) {
        $rows = afw_rows($w->src, 'SELECT id, name, steam, computer, address, last_played, time_played, data, version, seq, updated_by, '
            . 'updated_at FROM af_db_profiles WHERE id IN (' . implode(', ', $chunk) . ')');
        foreach ($rows as $row) {
            if ($row['data'] === null) continue;
            $rec = af_unpack_profile((string) $row['data']);
            if (!$rec['ok'] || af_profile_empty($rec) || af_is_technical($rec)) continue;
            $cp = af_codepage_of($w, (int) $row['updated_by']);
            $want = af_profiles_for($w, (int) $row['id'], $rec, af_shown(af_db_text($rec['head']['name'], $cp, 64)));
            if ($want === null) return null;
            $before = $w->writes;
            $w->dst->beginTransaction();
            try {
                af_profiles_write($w, (int) $row['id'], $want);
                $w->dst->commit();
            } catch (Throwable $e) {
                $w->dst->rollBack();
                throw $e;
            }
            if ($w->writes > $before) $changed++;
        }
    }
    af_xstate_set($w, 'players_failed', 0);
    return $changed;
}

// ---------------- places and decisions ----------------

// one row of af_db_geo into afx_geo and afx_places: the texts of a place are kept in the code page of the console
function af_geo_build(AfWork $w, array $row): ?array
{
    $g = af_unpack_geo((string) $row['data']);
    if ($g === null) return null;
    $ccp = af_console_cp((int) ($w->cfg['codepage'] ?? 1250));
    $t = static fn(string $s, int $max): ?string => $s === '' ? null : af_shown(af_db_text($s, $ccp, $max));
    return ['address' => af_utf8_left(af_clean_utf8((string) $row['address']), 46), 'continent' => $t($g['continent'], 32),
        'continent_code' => $t($g['continent_code'], 8), 'country' => $t($g['country'], 64), 'country_code' => $t($g['country_code'], 8),
        'region' => $t($g['region'], 64), 'city' => $t($g['city'], 64), 'zip' => $t($g['zip'], 16), 'timezone' => $t($g['timezone'], 32),
        'isp' => $t($g['isp'], 96), 'reverse_dns' => $t($g['reverse_dns'], 128), 'mobile' => (int) $g['is_mobile'],
        'proxy' => (int) $g['is_proxy'], 'hosting' => (int) $g['is_hosting'], 'looked_up' => af_dt((float) $row['looked_up']),
        'src_seq' => (int) $row['seq']];
}

function af_index_geo(AfWork $w, array $rows): int
{
    $bad = 0;
    $w->dst->beginTransaction();
    try {
        foreach ($rows as $row) {
            $g = af_geo_build($w, $row);
            if ($g === null) {
                $bad++;
                continue;
            }
            $g['place_id'] = af_place_id($w, (string) ($g['country_code'] ?? ''), (string) ($g['region'] ?? ''), (string) ($g['city'] ?? ''),
                (string) ($g['isp'] ?? ''));
            $old = afw_row($w->dst, 'SELECT * FROM afx_geo WHERE address = ?', [$g['address']]);
            if ($old === null) afw_insert($w, 'afx_geo', $g);
            elseif ($set = afw_changed($g, $old)) afw_update($w, 'afx_geo', $set, ['address' => $g['address']]);
            if ($old === null || (int) $old['place_id'] !== $g['place_id']) af_geo_accounts($w, $g['address']);
        }
        $w->dst->commit();
    } catch (Throwable $e) {
        $w->dst->rollBack();
        throw $e;
    }
    return $bad;
}

// the place of a country, city and provider; a new one is made
function af_place_id(AfWork $w, string $country, string $region, string $city, string $isp): int
{
    if ($country === '' && $city === '' && $isp === '') return 0;
    $id = afw_val($w->dst, 'SELECT place_id FROM afx_places WHERE country_code = ? AND city = ? AND isp = ?', [$country, $city, $isp]);
    if ($id !== null) return (int) $id;
    afw_insert($w, 'afx_places', ['country_code' => $country, 'region' => $region, 'city' => $city, 'isp' => $isp, 'accounts' => 0]);
    return (int) $w->dst->lastInsertId();
}

// the accounts that use an address whose place changed: their places again
function af_geo_accounts(AfWork $w, string $address): void
{
    $ids = array_map('intval', array_column(afw_rows($w->dst, 'SELECT account_id FROM afx_entries WHERE kind = ? AND value = ?',
        [AF_KIND_ADDRESS, $address]), 'account_id'));
    foreach ($ids as $id) {
        $entries = [];
        foreach (afw_rows($w->dst, 'SELECT kind, value, last_used FROM afx_entries WHERE account_id = ? AND kind = ?', [$id, AF_KIND_ADDRESS]) as $e) {
            $entries[] = ['kind' => (int) $e['kind'], 'value' => (string) $e['value'], 'last_used' => $e['last_used']];
        }
        af_places_write($w, $id, af_places_of($w, $id, $entries));
    }
}

// af_db_verdicts into afx_verdicts (WWW-43): the panel never reads the tables of the exchange
function af_index_verdicts(AfWork $w, array $rows): void
{
    $w->dst->beginTransaction();
    try {
        foreach ($rows as $r) {
            $v = ['a' => (int) $r['a'], 'b' => (int) $r['b'], 'verdict' => (int) $r['verdict'], 'decided' => af_dt((float) $r['decided']),
                'decided_by' => $r['decided_by'] === null ? null : af_shown(af_utf8_left(af_clean_utf8((string) $r['decided_by']), 32)),
                'src_seq' => (int) $r['seq']];
            $old = afw_row($w->dst, 'SELECT * FROM afx_verdicts WHERE a = ? AND b = ?', [$v['a'], $v['b']]);
            if ($old === null) afw_insert($w, 'afx_verdicts', $v);
            elseif ($set = afw_changed($v, $old)) afw_update($w, 'afx_verdicts', $set, ['a' => $v['a'], 'b' => $v['b']]);
        }
        $w->dst->commit();
    } catch (Throwable $e) {
        $w->dst->rollBack();
        throw $e;
    }
}

// ---------------- one pass ----------------

// The index was built by an earlier version, which took less from a record: every account is read again from the start and
// only what differs is written. The cursor goes back together with the number of the build, so a pass cut short goes on
// from where it was.
function af_index_older(AfWork $w): void
{
    // without its column every account would be marked as failed: better the service that stops and says why
    try {
        afw_val($w->dst, 'SELECT bans_unsure FROM afx_accounts LIMIT 1');
    } catch (PDOException $e) {
        throw new RuntimeException('afx_accounts lacks a column: apply tools/antifake.sql of this version to its database first');
    }
    $w->dst->beginTransaction();
    try {
        foreach (['cursor_seq' => 0, 'cursor_id' => 0, 'index_build' => AF_INDEX_BUILD] as $k => $v) af_xstate_set($w, $k, $v);
        $w->dst->commit();
    } catch (Throwable $e) {
        $w->dst->rollBack();
        $w->xstate = [];
        throw $e;
    }
    $w->fresh = false;   // the newest row is read last, long after the start: its age is no offset of the clocks
}

// One pass of the worker (PLAN.md 3.6): the marks of the source, the accounts changed since the last pass (pages of
// 200 by seq and id, never past the seq read at the start), places, decisions, then what is due: links, sums of
// periods, jobs, the work of the day. Returns what it did.
function af_index_pass(AfWork $w, array $opt = []): array
{
    $out = ['accounts' => 0, 'skipped' => 0, 'failed' => 0, 'geo' => 0, 'verdicts' => 0, 'writes' => 0, 'status' => 'ok'];
    $w->xstate = [];
    $w->astate = [];
    $w->staleMarked = [];
    $w->forget = [];
    $w->fresh = af_xstate($w, 'beat', 0) > 0 && $w->now() - af_xstate($w, 'beat', 0) <= 60;
    // the switches the panel sent; a list switched off empties the public set at once, also while the source is down
    af_site_jobs($w);
    $w->pubOn = false;
    if (empty($w->site['pub_visitors'])) af_public_empty($w);
    $why = null;
    $meta = af_source_meta($w, $why);
    if ($meta === null) {
        af_xstate_set($w, 'src_ok', 0);
        af_xstate_set($w, 'src_error', 1, $why);
        $out['status'] = (string) $why;
        return $out;
    }
    $format = $meta['format'] ?? null;
    af_xstate_set($w, 'src_format', $format ?? 0);
    if ($format !== null && $format !== AF_DATA_FORMAT) {
        // a newer format: nothing is read (the archive is left as it is)
        af_xstate_set($w, 'src_ok', 0);
        af_xstate_set($w, 'src_error', 1, 'format_unknown');
        $out['status'] = 'format_unknown';
        return $out;
    }
    $w->servers = af_source_servers($w);
    $w->codepages = [];
    foreach ($w->servers as $sid => $s) {
        if ((int) $s['codepage'] > 0) $w->codepages[$sid] = (int) $s['codepage'];
    }
    // the list may be shown (the switch and the settings of the games): the public set is filled, else emptied
    $w->pubOn = af_public_visible($w);
    if ($w->pubOn) af_public_fill($w);
    elseif (!empty($w->site['pub_visitors'])) af_public_empty($w);
    $top = (int) ($meta['seq'] ?? 0);
    $joined = af_joined($meta);
    af_xstate_set($w, 'joined', count($joined), implode(',', array_keys($joined)));
    $retired = af_retired($meta);
    af_xstate_set($w, 'retired', count($retired), implode(',', $retired));
    // a seq that went back: the source is another or a restored database - the index is built anew from the start
    $rewound = $top < af_xstate($w, 'src_seq', 0);
    if ($rewound || !empty($opt['rebuild'])) {
        af_xstate_set($w, 'cursor_seq', 0);
        af_xstate_set($w, 'cursor_id', 0);
        af_xstate_set($w, 'geo_seq', 0);
        af_xstate_set($w, 'geo_cursor', 0, '');
        af_xstate_set($w, 'verdicts_seq', 0);
        if ($rewound) {
            // the decisions are read again from the start below: one the restored source no longer has must not stay
            afw_exec($w, 'DELETE FROM afx_verdicts');
            af_xstate_set($w, 'source_rewound', $w->now());
            $w->log("the seq of the source went back from " . af_xstate($w, 'src_seq') . " to $top: the index is built anew");
        }
    }
    if (af_xstate($w, 'index_build', 0) !== AF_INDEX_BUILD) af_index_older($w);
    af_archive_marks($w, $meta);
    af_archive_consent($w);
    $before = $w->writes;
    // ---- accounts
    $cs = af_xstate($w, 'cursor_seq', 0);
    $ci = af_xstate($w, 'cursor_id', 0);
    $limit = (int) ($opt['max_accounts'] ?? PHP_INT_MAX);
    while ($out['accounts'] < $limit) {
        $rows = afw_rows($w->src, 'SELECT id, name, steam, computer, address, last_played, time_played, data, version, seq, updated_by, '
            . 'updated_at FROM af_db_profiles WHERE (seq > ? OR (seq = ? AND id > ?)) AND seq <= ? ORDER BY seq, id LIMIT ' . AF_PAGE,
            [$cs, $cs, $ci, $top]);
        if (!$rows) break;
        foreach ($rows as $row) {
            $state = af_index_account($w, $row);
            if ($state === -1) $out['skipped']++;
            elseif ($state === 3) $out['failed']++;
            else $out['accounts']++;
            af_archive_clock($w, $row, $top);
            $cs = (int) $row['seq'];
            $ci = (int) $row['id'];
        }
        af_xstate_set($w, 'cursor_seq', $cs);
        af_xstate_set($w, 'cursor_id', $ci);
        if (count($rows) < AF_PAGE) break;
        af_xstate_set($w, 'beat', $w->now());   // a pass over every account takes minutes: the panel sees that it runs
    }
    // accounts that became empty or demo recorders lose their archive here, all of the pass at once (the guard
    // counts them together: one forgotten account passes, a crowd waits)
    if ($w->forget) af_archive_removals($w);
    // ---- places
    $gs = af_xstate($w, 'geo_seq', 0);
    $ga = (string) af_xstate_note($w, 'geo_cursor');
    while (true) {
        $rows = afw_rows($w->src, 'SELECT address, data, looked_up, seq FROM af_db_geo WHERE (seq > ? OR (seq = ? AND address > ?)) AND seq <= ? '
            . 'ORDER BY seq, address LIMIT ' . AF_GEO_PAGE, [$gs, $gs, $ga, $top]);
        if (!$rows) break;
        $bad = af_index_geo($w, $rows);
        if ($bad) af_xstate_set($w, 'geo_bad', af_xstate($w, 'geo_bad') + $bad);
        $out['geo'] += count($rows);
        $last = end($rows);
        $gs = (int) $last['seq'];
        $ga = (string) $last['address'];
        af_xstate_set($w, 'geo_seq', $gs);
        af_xstate_set($w, 'geo_cursor', 0, $ga);
        if (count($rows) < AF_GEO_PAGE) break;
    }
    // ---- decisions
    $vs = af_xstate($w, 'verdicts_seq', 0);
    $rows = afw_rows($w->src, 'SELECT a, b, verdict, decided, decided_by, seq FROM af_db_verdicts WHERE seq > ? AND seq <= ? ORDER BY seq, a, b',
        [$vs, $top]);
    if ($rows) {
        af_index_verdicts($w, $rows);
        $out['verdicts'] = count($rows);
    }
    // ---- the state the panel reads
    $caught = $out['accounts'] + $out['skipped'] + $out['failed'] < $limit;
    af_xstate_set($w, 'src_ok', 1);
    af_xstate_set($w, 'src_error', 0, null);
    af_xstate_set($w, 'src_seq', $top);
    if ($caught) {
        af_xstate_set($w, 'profiles_seq', $top);
        af_xstate_set($w, 'geo_seq', max($gs, $top));
        af_xstate_set($w, 'verdicts_seq', $top);
        af_xstate_set($w, 'behind_since', 0);
    } elseif (af_xstate($w, 'behind_since', 0) === 0) {
        af_xstate_set($w, 'behind_since', $w->now());
    }
    af_xstate_set($w, 'beat', $w->now());
    if (af_xstate($w, 'full_at', 0) === 0 && $caught) af_xstate_set($w, 'full_at', $w->now());
    af_archive_after_pass($w, $caught);
    af_public_state($w);
    af_own_asks($w);
    // ---- what is due
    if (empty($opt['no_extras'])) af_index_due($w, $opt, $rewound);
    $out['writes'] = $w->writes - $before;
    return $out;
}

// links, sums, jobs, profiles and the work of the day, each when it is due
function af_index_due(AfWork $w, array $opt, bool $rewound): void
{
    $now = $w->now();
    $minutes = (int) ($w->site['links_minutes'] ?? 5);
    $took = af_xstate($w, 'links_ms', 0);
    $print = af_link_rules_print($w);
    if (af_xstate_note($w, 'links_rules') !== $print) {
        af_xstate_set($w, 'links_dirty', 1);
        af_xstate_set($w, 'links_rules', 0, $print);
        // 7.14.0 (AF-09): when the rules changed - the panel says the pairs are worked out again until the next run
        // of the links (af_state_read, warning links_pending)
        af_xstate_set($w, 'links_rules_at', $now);
    }
    if (af_xstate($w, 'links_dirty', 0) &&($now - af_xstate($w, 'links_at', 0) >= max($minutes * 60, (int) ceil($took * 20 / 1000)) || !empty($opt['links']))) {
        af_links_rebuild($w);
    }
    af_patterns_due($w);
    if ($now - af_xstate($w, 'totals_at', 0) >= AF_TOTALS_EVERY || !empty($opt['totals'])) {
        af_totals_refresh($w);
        af_xstate_set($w, 'totals_at', $now);
    }
    af_jobs_run($w);
    // after a failed reading as soon as the profiles can be read (af_players_snapshot tries every minute)
    if (af_xstate($w, 'players_failed', 0) > 0 ? !af_players_snapshot($w)['failed'] : $now - af_xstate($w, 'profiles_at', 0) >= AF_PROFILES_EVERY) {
        if (af_profiles_refresh($w) !== null) af_xstate_set($w, 'profiles_at', $now);
    }
    if ($rewound || $now - af_xstate($w, 'daily_at', 0) >= AF_DAILY || !empty($opt['daily'])) {
        af_index_daily($w);
        af_xstate_set($w, 'daily_at', $now);
    }
    // the clean-up by age has a clock of its own: once a day, never in the first 10 minutes of the service (it restarts
    // every hour), tried again at most once an hour while it cannot run
    if ($now - af_astate($w, 'cleaned_at') >= AF_DAILY && $now - $w->started >= AFA_QUIET_START && $now - $w->cleanTried >= 3600) {
        $w->cleanTried = $now;
        af_archive_cleanup($w);
    }
    if ($now - af_xstate($w, 'stats_at', 0) >= AF_STATS_EVERY || !empty($opt['daily'])) {
        af_index_stats($w);
        af_archive_stats($w);
        af_xstate_set($w, 'stats_at', $now);
    }
}

// the counts the panel shows: accounts, unreadable, failed, demo recorders
function af_index_stats(AfWork $w): void
{
    $n = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0];
    foreach (afw_rows($w->dst, 'SELECT state, COUNT(*) AS n FROM afx_accounts GROUP BY state') as $r) $n[(int) $r['state']] = (int) $r['n'];
    af_xstate_set($w, 'accounts', array_sum($n));
    af_xstate_set($w, 'bad', $n[2]);
    af_xstate_set($w, 'failed', $n[3]);
    af_xstate_set($w, 'technical', $n[4]);
}

// Once a day (PLAN.md 3.6 point 9): accounts and places the source no longer has (the lists of numbers read on the
// reading connection and compared here), the failed accounts again, the journal after audit_days, the archive's
// part (lib/antifake_archive.php).
function af_index_daily(AfWork $w): array
{
    $ids = [];
    foreach (afw_rows($w->src, 'SELECT id FROM af_db_profiles WHERE data IS NOT NULL') as $r) $ids[(int) $r['id']] = true;
    $gone = [];
    foreach (afw_rows($w->dst, 'SELECT id FROM afx_accounts') as $r) {
        if (!isset($ids[(int) $r['id']])) $gone[] = (int) $r['id'];
    }
    foreach ($gone as $id) {
        $w->dst->beginTransaction();
        try {
            af_index_drop($w, $id);
            $w->dst->commit();
        } catch (Throwable $e) {
            $w->dst->rollBack();
            throw $e;
        }
    }
    $places = [];
    foreach (afw_rows($w->src, 'SELECT address FROM af_db_geo') as $r) $places[(string) $r['address']] = true;
    foreach (afw_rows($w->dst, 'SELECT address FROM afx_geo') as $r) {
        if (!isset($places[(string) $r['address']])) {
            afw_exec($w, 'DELETE FROM afx_geo WHERE address = ?', [(string) $r['address']]);
            af_geo_accounts($w, (string) $r['address']);
        }
    }
    // the accounts that failed are tried again
    $failed = array_map('intval', array_column(afw_rows($w->dst, 'SELECT id FROM afx_accounts WHERE state = 3'), 'id'));
    foreach (array_chunk($failed, AF_PAGE) as $chunk) {
        foreach (afw_rows($w->src, 'SELECT id, name, steam, computer, address, last_played, time_played, data, version, seq, updated_by, '
            . 'updated_at FROM af_db_profiles WHERE id IN (' . implode(', ', $chunk) . ')') as $row) {
            af_index_account($w, $row);
        }
    }
    $days = (int) ($w->site['audit_days'] ?? 365);
    afw_exec($w, 'DELETE FROM afx_audit WHERE at_time < ?', [$w->now() - $days * 86400]);
    $arch = af_archive_daily($w, $ids);
    return ['gone' => count($gone), 'retried' => count($failed)] + $arch;
}

// the rows of zs_afpub_state: may the public list be shown, how many rows, do visits carry the servers, when, and for the
// page of the privacy policy the two periods of the archive and those of the game (a period no server states has no row)
function af_public_state(AfWork $w): void
{
    $site = $w->site;
    af_players_snapshot($w);
    $map = $w->map;
    $settings = [];
    foreach ($map as $af) $settings[] = isset($w->servers[$af]) ? af_settings_values($w->servers[$af]['settings'] ?? null) : [];
    // shown only once the set is whole (af_public_fill) and while the links to the profiles are known
    $visitors = $w->pubOn && af_xstate($w, 'pub_filled', 0) === 1 && af_xstate($w, 'players_failed', 0) === 0 ? 1 : 0;
    $rows = (int) ($site['visitors_rows'] ?? 100);
    foreach ($settings as $s) {
        if (isset($s['LastVisitsRows']) && (int) $s['LastVisitsRows'] > 0) $rows = min($rows, (int) $s['LastVisitsRows']);
    }
    $masks = $map ? 1 : 0;
    foreach ($map as $af) {
        if (!isset($w->servers[$af]) || version_compare((string) $w->servers[$af]['version'], '2.2.0', '<')) $masks = 0;
    }
    [$keepVisits, $keepDays] = af_archive_public_days($w);
    // 7.11.0: "My AntiFake data" answered (the switch and the tables of WWW-32), and the map of the servers the public list
    // names its servers by (audit M1 Q-A3: the panel's map, not the numbers alone)
    $own = !empty($site['own_view']) ? 1 : 0;
    if ($own === 1) {
        try {
            afw_val($w->dst, 'SELECT 1 FROM ' . afw_t($w, 'zs_afpub_own') . ' LIMIT 1');
        } catch (PDOException $e) {
            $own = 0;
        }
    }
    $want = ['ready' => af_xstate($w, 'full_at', 0) > 0 ? 1 : 0, 'visitors' => $visitors, 'rows' => $rows, 'server_masks' => $masks,
        'arch_days' => $keepVisits, 'day_days' => $keepVisits > 0 ? $keepDays : 0, 'own' => $own,
        // the game's clock against the database's, for "playing now" of the public list (lib/antifake_public.php)
        'clock_known' => af_astate_has($w, 'clock_offset') ? 1 : 0, 'clock_offset' => af_astate($w, 'clock_offset')];
    $table = afw_t($w, 'zs_afpub_state');
    $have = [];
    foreach (afw_rows($w->dst, 'SELECT name, value FROM ' . $table) as $r) $have[(string) $r['name']] = (int) $r['value'];
    $changed = false;
    foreach (array_intersect_key(af_own_keep($w), ['address_days' => 1, 'visit_days' => 1]) as $k => $days) {
        if ($days !== null) $want[$k] = $days;
        elseif (array_key_exists($k, $have)) {
            afw_q($w->dst, 'DELETE FROM ' . $table . ' WHERE name = ?', [$k]);
            $changed = true;
        }
    }
    foreach ($want as $k => $v) {
        if (!array_key_exists($k, $have)) afw_q($w->dst, 'INSERT INTO ' . $table . ' (name, value) VALUES (?, ?)', [$k, $v]);
        elseif ($have[$k] !== $v) afw_q($w->dst, 'UPDATE ' . $table . ' SET value = ? WHERE name = ?', [$v, $k]);
        else continue;
        $changed = true;
    }
    $pairs = [];
    foreach ($map as $zs => $af) $pairs[] = [(int) $zs, (int) $af];
    $note = af_map_note($pairs);
    $had = afw_row($w->dst, 'SELECT value, note FROM ' . $table . ' WHERE name = ?', ['map']);
    if ($had === null) afw_q($w->dst, 'INSERT INTO ' . $table . ' (name, value, note) VALUES (?, ?, ?)', ['map', count($pairs), $note]);
    elseif ((string) $had['note'] !== $note || (int) $had['value'] !== count($pairs)) afw_q($w->dst, 'UPDATE ' . $table . ' SET value = ?, note = ? WHERE name = ?', [count($pairs), $note, 'map']);
    // "updated" says how fresh the set is: written at most once a minute
    if ($changed || !isset($have['updated']) || $w->now() - $have['updated'] >= 60) {
        if (!isset($have['updated'])) afw_q($w->dst, 'INSERT INTO ' . $table . ' (name, value) VALUES (?, ?)', ['updated', $w->now()]);
        else afw_q($w->dst, 'UPDATE ' . $table . ' SET value = ? WHERE name = ?', [$w->now(), 'updated']);
    }
}

// ---------------- the switches of the site (PLAN.md 4.1) ----------------

// The switches the panel sent (afx_jobs kind 'site'): the newest valid job is applied and kept in afx_state (site_*),
// an older valid one is marked superseded, a malformed one refused - each answer in its row, the refusals also in the
// log. Until the first job the worker runs with the defaults: the public list off. Sets $w->site.
function af_site_jobs(AfWork $w): void
{
    $jobs = afw_rows($w->dst, "SELECT id, payload FROM afx_jobs WHERE kind = 'site' AND done_at IS NULL ORDER BY id");
    if ($jobs) {
        $valid = [];
        $answers = [];
        foreach ($jobs as $j) {
            $id = (int) $j['id'];
            $why = null;
            $part = af_site_job_check($j['payload'] === null ? null : (string) $j['payload'], $why);
            if ($part === null) {
                $answers[$id] = 'refused: ' . $why;
                $w->log("job #$id (switches of the site) refused: $why");
            } else {
                $valid[$id] = $part;
            }
        }
        $last = $valid ? max(array_keys($valid)) : 0;
        foreach (array_keys($valid) as $id) $answers[$id] = $id === $last ? 'done: applied' : 'superseded by #' . $last;
        [$now] = $w->dbNow();
        $w->dst->beginTransaction();
        try {
            if ($last > 0) af_site_apply($w, $valid[$last], $last);
            foreach ($answers as $id => $a) afw_q($w->dst, 'UPDATE afx_jobs SET done_at = ?, result = ? WHERE id = ?', [$now, $a, $id]);
            $w->dst->commit();
        } catch (Throwable $e) {
            $w->dst->rollBack();
            $w->xstate = [];
            throw $e;
        }
    }
    $w->site = af_site_applied($w);
}

function af_site_apply(AfWork $w, array $part, int $job): void
{
    foreach (['pub_visitors', 'pub_unknown_ok'] as $k) af_xstate_set($w, 'site_' . $k, $part[$k] ? 1 : 0);
    foreach (['visitors_rows', 'audit_days', 'index_seconds', 'links_minutes'] as $k) af_xstate_set($w, 'site_' . $k, (int) $part[$k]);
    af_xstate_set($w, 'site_map', count($part['map']), af_map_note($part['map']));
    af_xstate_set($w, 'site_own_view', empty($part['own_view']) ? 0 : 1);
    af_xstate_set($w, 'site_job', $job, af_site_worker_hash($part));
    // another map: the profiles of ZitroStats are read again
    $w->players = null;
}

// the switches the worker applied (afx_state site_*): the defaults before the first job
function af_site_applied(AfWork $w): array
{
    $part = af_site_worker_part([]);
    if (af_xstate($w, 'site_job', 0) <= 0) return $part;
    $in = [];
    foreach (['pub_visitors', 'pub_unknown_ok'] as $k) $in[$k] = af_xstate($w, 'site_' . $k, 0) === 1;
    foreach (['visitors_rows', 'audit_days', 'index_seconds', 'links_minutes'] as $k) $in[$k] = af_xstate($w, 'site_' . $k, $part[$k]);
    $in['map'] = af_map_from_note((string) af_xstate_note($w, 'site_map'));
    $in['own_view'] = af_xstate($w, 'site_own_view', 0) === 1;
    return af_site_worker_part($in);
}

// ---------------- the public set follows the list (PLAN.md 3.5, 8.1) ----------------

// May the list "Last visitors" be shown: the switch of the site and, when the game servers publish their settings,
// PlayerLastVisitors = all and PublicCommands on at every mapped server; without them the confirmation pub_unknown_ok.
function af_public_visible(AfWork $w): bool
{
    if (empty($w->site['pub_visitors'])) return false;
    af_players_snapshot($w);
    $settings = [];
    foreach ($w->map as $af) $settings[] = isset($w->servers[$af]) ? af_settings_values($w->servers[$af]['settings'] ?? null) : [];
    if ($settings && !in_array([], $settings, true)) {
        foreach ($settings as $s) {
            if (strtolower($s['PlayerLastVisitors'] ?? '') !== 'all' || af_switch_off($s['PublicCommands'] ?? '0')) return false;
        }
        return true;
    }
    return !empty($w->site['pub_unknown_ok']);
}

// The list is off: the state says so first (the page stops showing it), then the three tables are emptied, a page of
// accounts at a time - also rows a worker before 7.10.0 wrote with the list off.
function af_public_empty(AfWork $w): void
{
    $state = afw_t($w, 'zs_afpub_state');
    if ((int) afw_val($w->dst, 'SELECT value FROM ' . $state . " WHERE name = 'visitors'") === 1) {
        afw_q($w->dst, 'UPDATE ' . $state . " SET value = 0 WHERE name = 'visitors'");
    }
    af_xstate_set($w, 'pub_filled', 0);
    af_xstate_set($w, 'pub_fill_id', 0);
    $gone = 0;
    foreach (['zs_afpub_accounts', 'zs_afpub_visits', 'zs_afpub_profiles'] as $t) {
        $table = afw_t($w, $t);
        while ($ids = array_map('intval', array_column(afw_rows($w->dst, 'SELECT DISTINCT account_id FROM ' . $table . ' ORDER BY account_id LIMIT 500'), 'account_id'))) {
            $gone += afw_exec($w, 'DELETE FROM ' . $table . ' WHERE account_id IN (' . implode(', ', $ids) . ')');
        }
    }
    if ($gone > 0) $w->log("the list of last visitors is off: $gone row(s) of the public set removed");
}

// The list is on and the set not whole yet: the good accounts of the index, their visits (times and servers only) and
// their links to profiles, $w->pubFillPage accounts a pass from where the last one stopped. The accounts a pass writes
// meanwhile get their rows the usual way; zs_afpub_state says visitors = 1 once the set is whole.
function af_public_fill(AfWork $w): void
{
    if (af_xstate($w, 'pub_filled', 0) === 1) return;
    [$now] = $w->dbNow();
    $ids = array_map('intval', array_column(afw_rows($w->dst, 'SELECT id FROM afx_accounts WHERE state = 0 AND id > ? ORDER BY id LIMIT '
        . max(1, $w->pubFillPage), [af_xstate($w, 'pub_fill_id', 0)]), 'id'));
    foreach (array_chunk($ids, 200) as $chunk) {
        $in = implode(', ', $chunk);
        $acc = [];
        foreach (afw_rows($w->dst, "SELECT id, name, last_visit FROM afx_accounts WHERE id IN ($in)") as $r) {
            $acc[(int) $r['id']] = ['account' => ['account_id' => (int) $r['id'], 'name' => $r['name'], 'last_visit' => $r['last_visit']], 'visits' => []];
        }
        foreach (afw_rows($w->dst, "SELECT account_id, pos, started, seconds, servers FROM afx_visits WHERE account_id IN ($in)") as $r) {
            $acc[(int) $r['account_id']]['visits'][(int) $r['pos']] = ['account_id' => (int) $r['account_id'], 'pos' => (int) $r['pos'],
                'started' => $r['started'], 'seconds' => (int) $r['seconds'], 'servers' => (int) $r['servers']];
        }
        $links = [];
        foreach (afw_rows($w->dst, "SELECT account_id, server_id, profile_id, how FROM afx_profiles WHERE account_id IN ($in)") as $r) {
            $links[(int) $r['account_id']][$r['server_id'] . ':' . $r['profile_id']] = ['account_id' => (int) $r['account_id'],
                'server_id' => (int) $r['server_id'], 'profile_id' => (int) $r['profile_id'], 'how' => (int) $r['how']];
        }
        $w->dst->beginTransaction();
        try {
            foreach ($chunk as $id) {
                if (!isset($acc[$id]['account'])) continue;
                af_public_write($w, $id, $acc[$id], $now);
                $have = [];
                foreach (afw_rows($w->dst, 'SELECT * FROM ' . afw_t($w, 'zs_afpub_profiles') . ' WHERE account_id = ?', [$id]) as $r) $have[$r['server_id'] . ':' . $r['profile_id']] = $r;
                afw_sync($w, afw_t($w, 'zs_afpub_profiles'), ['account_id', 'server_id', 'profile_id'], $links[$id] ?? [], $have);
            }
            af_xstate_set($w, 'pub_fill_id', (int) end($chunk));
            $w->dst->commit();
        } catch (Throwable $e) {
            $w->dst->rollBack();
            $w->xstate = [];
            throw $e;
        }
    }
    if (count($ids) < max(1, $w->pubFillPage)) {
        af_xstate_set($w, 'pub_filled', 1);
        af_xstate_set($w, 'pub_fill_id', 0);
        $w->log('the list of last visitors is on: the public set is filled from the index');
    }
}

// ---------------- links (WWW-08, PLAN.md 3.7) ----------------

// the limits of CollectLinks: the strictest the servers published, else the defaults of AntiFake (af_link_rules)
function af_link_limits(AfWork $w): array
{
    return af_link_rules(array_map(static fn(array $s): array => af_settings_values($s['settings'] ?? null), array_values(af_live_servers($w))));
}

// the servers of the source but the retired ones, as the panel counts them (af_settings_list)
function af_live_servers(AfWork $w): array
{
    $retired = array_flip(array_map('intval', array_filter(explode(',', (string) af_xstate_note($w, 'retired')), 'strlen')));
    return array_filter($w->servers, static fn($sid): bool => !isset($retired[(int) $sid]), ARRAY_FILTER_USE_KEY);
}

// the way af_links_rebuild counts and scores the pairs: raise it when that changes
const AF_LINK_RULE = 2;

// the way and the limits of the links as a short print: when they change (a rule switched, a server retired), the
// links are counted again at the next turn of af_index_due, though no account changed
function af_link_rules_print(AfWork $w): string
{
    return hash('crc32b', json_encode([AF_LINK_RULE, af_link_limits($w)]));
}

// Every pair of good accounts with a computer, a Steam account, an address or a /24 network in common, scored like
// LinkScoreOf. A key more accounts share than the limit says nothing and is skipped; a key exactly at the limit counts.
// Written in one transaction, only what differs; the patterns of time and days are left as they are.
function af_links_rebuild(AfWork $w): array
{
    $t0 = microtime(true);
    $lim = af_link_limits($w);
    $pairs = [];
    $kinds = [AF_KIND_COMPUTER => [AF_LINK_COMPUTER, $lim['shared_pc']], AF_KIND_STEAM => [AF_LINK_STEAM, $lim['shared_pc']]];
    if ($lim['by_address']) $kinds[AF_KIND_ADDRESS] = [AF_LINK_ADDRESS, $lim['shared']];
    foreach ($kinds as $kind => [$bit, $cap]) {
        $keys = afw_rows($w->dst, 'SELECT value FROM afx_entries WHERE kind = ? GROUP BY value HAVING COUNT(*) > 1 AND COUNT(*) <= ?', [$kind, $cap]);
        foreach (array_chunk(array_column($keys, 'value'), 200) as $chunk) {
            $by = [];
            foreach (afw_rows($w->dst, 'SELECT value, account_id FROM afx_entries WHERE kind = ? AND value IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                array_merge([$kind], $chunk)) as $r) {
                $by[(string) $r['value']][] = (int) $r['account_id'];
            }
            foreach ($by as $ids) af_link_pairs($pairs, $ids, $bit, $kind);
        }
    }
    if ($lim['by_address']) {
        // an account is one, however many addresses of the network it has
        $nets = afw_rows($w->dst, 'SELECT plain FROM afx_entries WHERE kind = ? AND plain <> \'\' GROUP BY plain '
            . 'HAVING COUNT(DISTINCT account_id) > 1 AND COUNT(DISTINCT account_id) <= ?', [AF_KIND_ADDRESS, $lim['shared']]);
        foreach (array_chunk(array_column($nets, 'plain'), 200) as $chunk) {
            $by = [];
            foreach (afw_rows($w->dst, 'SELECT plain, account_id FROM afx_entries WHERE kind = ? AND plain IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                array_merge([AF_KIND_ADDRESS], $chunk)) as $r) {
                $by[(string) $r['plain']][(int) $r['account_id']] = (int) $r['account_id'];
            }
            foreach ($by as $ids) af_link_pairs($pairs, array_values($ids), AF_LINK_NETWORK, -1);
        }
    }
    $names = [];
    foreach (afw_rows($w->dst, 'SELECT id, name, name_plain FROM afx_accounts WHERE state = 0') as $r) $names[(int) $r['id']] = $r;
    $want = [];
    foreach ($pairs as $k => $p) {
        [$a, $b] = array_map('intval', explode(':', $k));
        if (!isset($names[$a], $names[$b])) continue;
        $bits = $p['bits'];
        if ($bits & AF_LINK_ADDRESS) $bits &= ~AF_LINK_NETWORK;
        $sim = af_accounts_similarity($names[$a], $names[$b]);
        [$score, $signals] = af_link_score($bits, true, $sim);
        $want[$k] = ['a' => $a, 'b' => $b, 'bits' => $bits, 'score' => $score, 'signals' => $signals, 'name_sim' => $sim,
            'shared_computers' => min(65535, $p['pc']), 'shared_addresses' => min(65535, $p['ip'])];
    }
    $have = [];
    foreach (afw_rows($w->dst, 'SELECT a, b, bits, score, signals, name_sim, shared_computers, shared_addresses FROM afx_links') as $r) $have[$r['a'] . ':' . $r['b']] = $r;
    $w->dst->beginTransaction();
    try {
        afw_sync($w, 'afx_links', ['a', 'b'], $want, $have);
        $w->dst->commit();
    } catch (Throwable $e) {
        $w->dst->rollBack();
        throw $e;
    }
    // the patterns of the new pairs at once (the rest of them in the next passes, af_patterns_due)
    af_patterns_write($w, afw_rows($w->dst, 'SELECT ' . AF_PATTERN_COLUMNS . ' FROM afx_links WHERE days_from IS NULL ORDER BY a, b LIMIT ' . AF_PATTERN_NEW));
    $ms = (int) round((microtime(true) - $t0) * 1000);
    af_xstate_set($w, 'links_dirty', 0);
    af_xstate_set($w, 'links_at', $w->now());
    af_xstate_set($w, 'links_ms', $ms);
    return ['pairs' => count($want), 'ms' => $ms];
}

// ---------------- the patterns of the pairs (WWW-48, PLAN.md 3.7) ----------------

const AF_PATTERN_COLUMNS = 'a, b, handovers, overlaps, days_both, days_a, days_b, day_turns, days_from, days_skipped';
const AF_PATTERN_NEW = 500;              // new pairs counted right after the links
const AF_PATTERN_EVERY = 600;            // the pairs of an account whose visits changed: at most once in 10 minutes
const AF_PATTERN_ACCOUNTS = 20;          // such accounts a pass
const AF_PATTERN_ROUND = 200;            // pairs of the slow round of all of them (the window moves with the days) ...
const AF_PATTERN_ROUND_EVERY = 60;       // ... every minute

// The patterns of some pairs (rows of afx_links with AF_PATTERN_COLUMNS) counted again and written where they differ:
// from the archive of visits, or from the mirror while the archive is off. The rows written.
function af_patterns_write(AfWork $w, array $pairs): int
{
    if (!$pairs) return 0;
    $archive = af_archive_p($w)['on'];
    $today = af_archive_today($w);
    $from = af_pattern_from($today);
    $keep = af_visit_limits($w)['count'];
    $cache = [];
    $n = 0;
    foreach ($pairs as $p) {
        $a = (int) $p['a'];
        $b = (int) $p['b'];
        if (count($cache) > 400) $cache = [];
        $cache[$a] = $cache[$a] ?? af_pattern_account($w->dst, $archive, $a, $from, $keep);
        $cache[$b] = $cache[$b] ?? af_pattern_account($w->dst, $archive, $b, $from, $keep);
        $want = af_pair_patterns($cache[$a], $cache[$b], $today, $cache[$a]['start'], $cache[$b]['start']);
        $set = [];
        foreach ($want as $k => $v) {
            if ((string) ($p[$k] ?? '') !== (string) $v) $set[$k] = $v;
        }
        if ($set) {
            afw_update($w, 'afx_links', $set, ['a' => $a, 'b' => $b]);
            $n++;
        }
    }
    return $n;
}

// Each pass: the pairs of accounts that played (at most once in 10 minutes an account), the pairs never counted,
// and every minute a portion of the slow round over all pairs (a cursor in afx_state), so no step takes long.
function af_patterns_due(AfWork $w): void
{
    $now = $w->now();
    $ids = [];
    foreach (array_keys($w->patternDirty) as $id) {
        if (count($ids) >= AF_PATTERN_ACCOUNTS) break;
        if ($now - ($w->patternAt[$id] ?? 0) >= AF_PATTERN_EVERY) $ids[] = (int) $id;
    }
    foreach ($ids as $id) {
        unset($w->patternDirty[$id]);
        $w->patternAt[$id] = $now;
        af_patterns_write($w, afw_rows($w->dst, 'SELECT ' . AF_PATTERN_COLUMNS . ' FROM afx_links WHERE a = ? OR b = ?', [$id, $id]));
    }
    if (count($w->patternAt) > 50000) $w->patternAt = array_filter($w->patternAt, static fn(int $t): bool => $now - $t < AF_PATTERN_EVERY);
    af_patterns_write($w, afw_rows($w->dst, 'SELECT ' . AF_PATTERN_COLUMNS . ' FROM afx_links WHERE days_from IS NULL ORDER BY a, b LIMIT ' . AF_PATTERN_ROUND));
    if ($now - af_xstate($w, 'patterns_at', 0) < AF_PATTERN_ROUND_EVERY) return;
    af_xstate_set($w, 'patterns_at', $now);
    $cursor = preg_match('/^(\d+):(\d+)$/D', (string) af_xstate_note($w, 'patterns_cursor'), $m) ? [(int) $m[1], (int) $m[2]] : [0, 0];
    $rows = afw_rows($w->dst, 'SELECT ' . AF_PATTERN_COLUMNS . ' FROM afx_links WHERE a > ? OR (a = ? AND b > ?) ORDER BY a, b LIMIT ' . AF_PATTERN_ROUND,
        [$cursor[0], $cursor[0], $cursor[1]]);
    af_patterns_write($w, $rows);
    // the value counts the rounds done, the note is where this one stands
    $done = count($rows) < AF_PATTERN_ROUND;
    $last = $rows ? end($rows) : null;
    af_xstate_set($w, 'patterns_cursor', af_xstate($w, 'patterns_cursor', 0) + ($done ? 1 : 0), $done ? '' : $last['a'] . ':' . $last['b']);
}

function af_link_pairs(array &$pairs, array $ids, int $bit, int $kind): void
{
    $ids = array_values(array_unique($ids));
    sort($ids);
    $n = count($ids);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $k = $ids[$i] . ':' . $ids[$j];
            if (!isset($pairs[$k])) $pairs[$k] = ['bits' => 0, 'pc' => 0, 'ip' => 0];
            $pairs[$k]['bits'] |= $bit;
            if ($kind === AF_KIND_COMPUTER) $pairs[$k]['pc']++;
            if ($kind === AF_KIND_ADDRESS) $pairs[$k]['ip']++;
        }
    }
}

// ---------------- jobs, rebuild, verify, the check of the source ----------------

// the jobs the panel leaves in afx_jobs: rebuild, verify, links (the switches of the site go through af_site_jobs at
// the start of a pass); the answer in the row, a refusal also in the log
function af_jobs_run(AfWork $w): void
{
    // never inside itself: a rebuild makes a pass of its own, and the work that pass finds due would take the same open
    // job again - a rebuild without end (audit AM1-02)
    if ($w->inJobs) return;
    $w->inJobs = true;
    try {
        foreach (afw_rows($w->dst, "SELECT id, kind, payload FROM afx_jobs WHERE done_at IS NULL AND kind <> 'site' ORDER BY id LIMIT 5") as $job) {
            $kind = (string) $job['kind'];
            try {
                if ($kind === 'rebuild') {
                    $r = af_index_rebuild($w);
                    $result = 'done: ' . $r['accounts'] . ' accounts';
                } elseif ($kind === 'verify') {
                    $r = af_index_verify($w);
                    $result = 'done: ' . $r['differences'] . ' differences' . ($r['changed'] ? ', ' . $r['changed'] . ' changed meanwhile' : '');
                } elseif ($kind === 'links') {
                    $r = af_links_rebuild($w);
                    $result = 'done: ' . $r['pairs'] . ' pairs';
                } elseif ($kind === 'gaps_ack') {
                    // 7.12.4: the known gaps of the archive accepted by an admin (antifake_archive.php)
                    $result = af_archive_gaps_ack($w, (string) ($job['payload'] ?? ''));
                } elseif ($kind === 'gaps_unack') {
                    af_astate_drop($w, 'gaps_ack');
                    $result = 'done: applied';
                } else {
                    $result = 'refused: unknown job';
                    $w->log('job #' . (int) $job['id'] . ' (' . preg_replace('/[^A-Za-z0-9_]/', '?', substr($kind, 0, 16)) . ') refused: unknown job');
                }
            } catch (Throwable $e) {
                $result = 'failed: ' . af_error_text($e);
            }
            [$now] = $w->dbNow();
            afw_q($w->dst, 'UPDATE afx_jobs SET done_at = ?, result = ? WHERE id = ?', [$now, substr($result, 0, 255), (int) $job['id']]);
        }
    } finally {
        $w->inJobs = false;
    }
}

// The index made again from the source: every table afx_* but the journal and the jobs, and the public set; the
// archive afa_* is never emptied here (each account goes through it again and nothing changes).
function af_index_rebuild(AfWork $w): array
{
    // a source that cannot be read now leaves the index as it is (emptied, it would wait for a source that is down)
    $why = null;
    $meta = af_source_meta($w, $why);
    if ($meta === null || (($meta['format'] ?? null) !== null && $meta['format'] !== AF_DATA_FORMAT)) {
        throw new RuntimeException('the source of AntiFake cannot be read (' . ($meta === null ? (string) $why : 'format_unknown')
            . '): the index is left as it is');
    }
    $w->dst->beginTransaction();
    try {
        foreach (['afx_accounts', 'afx_entries', 'afx_visits', 'afx_geo', 'afx_places', 'afx_account_places', 'afx_links', 'afx_verdicts',
            'afx_profiles', afw_t($w, 'zs_afpub_accounts'), afw_t($w, 'zs_afpub_visits'), afw_t($w, 'zs_afpub_profiles')] as $t) {
            afw_exec($w, 'DELETE FROM ' . $t);
        }
        // the public list waits for the set to be whole again: the end of the pass below says visitors = 1 (audit AM1-07)
        afw_q($w->dst, 'UPDATE ' . afw_t($w, 'zs_afpub_state') . " SET value = 0 WHERE name = 'visitors' AND value <> 0");
        // with the rows go the cursors: a pass cut short (the source went down) reads the whole source the next time,
        // and the index is marked whole (full_at) only once it caught up from the start
        foreach (['cursor_seq', 'cursor_id', 'geo_seq', 'verdicts_seq', 'full_at'] as $k) af_xstate_set($w, $k, 0);
        af_xstate_set($w, 'geo_cursor', 0, '');
        $w->dst->commit();
    } catch (Throwable $e) {
        $w->dst->rollBack();
        throw $e;
    }
    $w->players = null;
    af_xstate_set($w, 'full_at', 0);
    $r = af_index_pass($w, ['rebuild' => true, 'links' => true, 'no_extras' => false]);
    return ['accounts' => $r['accounts'] + $r['failed']];
}

// The index compared with the source, nothing written (--verify): for every account of the source what the index
// should hold against what it holds, the places and decisions, and the archive's checks. Lists account numbers; an
// account a game wrote since the last pass is no difference, only counted ('changed').
function af_index_verify(AfWork $w, int $show = 50): array
{
    $out = ['accounts' => 0, 'differences' => 0, 'ids' => [], 'tables' => [], 'changed' => 0];
    $top = (int) af_xstate($w, 'profiles_seq', 0);
    $filled = af_xstate($w, 'pub_filled', 0) === 1;
    [$now] = $w->dbNow();
    $seen = [];
    $cs = 0;
    $ci = 0;
    $note = static function (string $table, int $id) use (&$out, $show): void {
        $out['differences']++;
        $out['tables'][$table] = ($out['tables'][$table] ?? 0) + 1;
        if (count($out['ids']) < $show) $out['ids'][$id] = true;
    };
    while (true) {
        $rows = afw_rows($w->src, 'SELECT id, name, steam, computer, address, last_played, time_played, data, version, seq, updated_by, updated_at '
            . 'FROM af_db_profiles WHERE (seq > ? OR (seq = ? AND id > ?)) AND seq <= ? ORDER BY seq, id LIMIT ' . AF_PAGE, [$cs, $cs, $ci, $top]);
        if (!$rows) break;
        foreach ($rows as $row) {
            $cs = (int) $row['seq'];
            $ci = (int) $row['id'];
            if ($row['data'] === null) continue;
            $id = (int) $row['id'];
            $seen[$id] = true;
            $out['accounts']++;
            $b = af_index_build($w, $row, $now);
            $old = afw_row($w->dst, 'SELECT * FROM afx_accounts WHERE id = ?', [$id]);
            if ($old === null || (int) $old['state'] === 3) { $note('afx_accounts', $id); continue; }
            $diff = afw_changed($b['account'], $old);
            unset($diff['id']);
            if ($diff) $note('afx_accounts', $id);
            foreach ([['afx_entries', 'entries', ['kind', 'value']], ['afx_visits', 'visits', ['pos']]] as [$table, $part, $keys]) {
                $have = [];
                foreach (afw_rows($w->dst, 'SELECT * FROM ' . $table . ' WHERE account_id = ?', [$id]) as $r) {
                    $have[implode("\0", array_map(static fn($k) => (string) $r[$k], $keys))] = $r;
                }
                $want = [];
                foreach ($b[$part] as $r) $want[implode("\0", array_map(static fn($k) => (string) $r[$k], $keys))] = $r;
                // the same keys in any order (MariaDB gives the rows in the order of the primary key, SQLite as written)
                $hk = array_map('strval', array_keys($have));
                $wk = array_map('strval', array_keys($want));
                sort($hk, SORT_STRING);
                sort($wk, SORT_STRING);
                if ($hk !== $wk) { $note($table, $id); continue; }
                foreach ($want as $k => $r) {
                    if (afw_changed($r, $have[$k])) { $note($table, $id); break; }
                }
            }
            // the public set holds the account only while the list is shown and the set is whole (3.5)
            $pubWant = $filled ? $b['public'] : null;
            $pub = afw_row($w->dst, 'SELECT * FROM ' . afw_t($w, 'zs_afpub_accounts') . ' WHERE account_id = ?', [$id]);
            if (($pubWant === null) !== ($pub === null) || ($pub !== null && $pubWant !== null && afw_changed($pubWant['account'], $pub))) $note('zs_afpub_accounts', $id);
            $pv = (int) afw_val($w->dst, 'SELECT COUNT(*) FROM ' . afw_t($w, 'zs_afpub_visits') . ' WHERE account_id = ?', [$id]);
            if ($pv !== ($pubWant === null ? 0 : count($pubWant['visits']))) $note('zs_afpub_visits', $id);
        }
        if (count($rows) < AF_PAGE) break;
    }
    foreach (afw_rows($w->src, 'SELECT id FROM af_db_profiles WHERE data IS NOT NULL AND seq > ?', [$top]) as $r) {
        if (!isset($seen[(int) $r['id']])) $out['changed']++;
        $seen[(int) $r['id']] = true;
    }
    foreach (afw_rows($w->dst, 'SELECT id FROM afx_accounts') as $r) {
        if (!isset($seen[(int) $r['id']])) $note('afx_accounts', (int) $r['id']);
    }
    // places and decisions
    $geo = [];
    foreach (afw_rows($w->src, 'SELECT address, data, looked_up, seq FROM af_db_geo WHERE seq <= ?', [$top]) as $row) {
        $g = af_geo_build($w, $row);
        if ($g === null) continue;
        $geo[$g['address']] = true;
        $old = afw_row($w->dst, 'SELECT * FROM afx_geo WHERE address = ?', [$g['address']]);
        unset($g['place_id']);
        if ($old === null || afw_changed($g, $old)) { $out['differences']++; $out['tables']['afx_geo'] = ($out['tables']['afx_geo'] ?? 0) + 1; }
    }
    $pairs = [];
    foreach (afw_rows($w->src, 'SELECT a, b FROM af_db_verdicts', []) as $r) $pairs[(int) $r['a'] . ':' . (int) $r['b']] = true;
    // a decision of the index the source does not have (a restored source): a difference too
    foreach (afw_rows($w->dst, 'SELECT a, b FROM afx_verdicts', []) as $r) {
        if (!isset($pairs[(int) $r['a'] . ':' . (int) $r['b']])) {
            $out['differences']++;
            $out['tables']['afx_verdicts'] = ($out['tables']['afx_verdicts'] ?? 0) + 1;
        }
    }
    foreach (afw_rows($w->src, 'SELECT a, b, verdict, decided, seq FROM af_db_verdicts WHERE seq <= ?', [$top]) as $r) {
        $old = afw_row($w->dst, 'SELECT verdict, decided FROM afx_verdicts WHERE a = ? AND b = ?', [(int) $r['a'], (int) $r['b']]);
        if ($old === null || (int) $old['verdict'] !== (int) $r['verdict'] || afw_norm($old['decided']) !== afw_norm(af_dt((float) $r['decided']))) {
            $out['differences']++;
            $out['tables']['afx_verdicts'] = ($out['tables']['afx_verdicts'] ?? 0) + 1;
        }
    }
    $out['archive'] = af_archive_verify($w);
    $out['differences'] += $out['archive']['differences'];
    $out['ids'] = array_keys($out['ids']);
    return $out;
}

// TEST-14 (--check-source): every row of af_db_profiles decoded here and compared with the columns the library wrote
// beside it (name, steam, computer, address, last_played, time_played), on the reading connection only - nothing is
// written anywhere. Then numbers only, never a name, an address, a computer or a Steam id: the demo recorder, the
// visits the archive would take, full lists, gaps before the archive, dates.
function af_index_check_source(AfWork $w, array $opt = []): array
{
    $out = ['rows' => 0, 'no_data' => 0, 'unreadable' => [], 'mismatch' => [], 'columns' => [], 'empty' => 0, 'technical' => 0,
        'technical_with_visits' => 0, 'technical_visit_seconds' => 0, 'technical_visit_max' => 0, 'visits' => 0, 'visits_archive' => 0,
        'full_list' => 0, 'gap_rule' => 0, 'gap_distance' => 0, 'no_visits' => 0, 'full_from' => null, 'bad_dates' => 0,
        'future' => 0, 'over_200' => 0, 'stretch_max' => 0, 'warnings' => 0, 'format' => null];
    $why = null;
    $meta = af_source_meta($w, $why);
    if ($meta === null) throw new RuntimeException('the source cannot be read: ' . $why);
    $out['format'] = $meta['format'] ?? null;
    $w->servers = af_source_servers($w);
    foreach ($w->servers as $sid => $s) {
        if ((int) $s['codepage'] > 0) $w->codepages[$sid] = (int) $s['codepage'];
    }
    $visitDays = (int) ($opt['visit_days'] ?? af_worker_archive_value($w->cfg, 'archive_visit_days') ?? 365);
    $limits = af_visit_limits($w);
    // "now" of the copy: the newest row the game wrote (a dump is checked the day it is made, or later)
    $newest = afw_val($w->src, 'SELECT MAX(updated_at) FROM af_db_profiles');
    [$dbNow] = $w->dbNow();
    $now = max((int) af_unix($dbNow), (int) af_unix($newest === null ? null : (string) $newest));
    $latestGap = null;
    $cs = 0;
    $ci = 0;
    while (true) {
        $rows = afw_rows($w->src, 'SELECT id, name, steam, computer, address, last_played, time_played, data, version, seq, updated_by, updated_at '
            . 'FROM af_db_profiles WHERE seq > ? OR (seq = ? AND id > ?) ORDER BY seq, id LIMIT ' . AF_PAGE, [$cs, $cs, $ci]);
        if (!$rows) break;
        foreach ($rows as $row) {
            $cs = (int) $row['seq'];
            $ci = (int) $row['id'];
            $id = (int) $row['id'];
            $out['rows']++;
            if ($row['data'] === null) { $out['no_data']++; continue; }
            $rec = af_unpack_profile((string) $row['data']);
            if (!$rec['ok']) { $out['unreadable'][] = $id; continue; }
            if ($rec['warn']) $out['warnings']++;
            $cols = af_header_columns($rec, af_codepage_of($w, (int) $row['updated_by']));
            $bad = [];
            foreach ($cols as $c => $v) {
                if (afw_norm($v) !== afw_norm($row[$c])) $bad[] = $c;
            }
            if ($bad) {
                $out['mismatch'][$id] = $bad;
                foreach ($bad as $c) $out['columns'][$c] = ($out['columns'][$c] ?? 0) + 1;
            }
            if (af_profile_empty($rec)) { $out['empty']++; continue; }
            $updated = af_unix((string) $row['updated_at']);
            $n = count($rec['visits']);
            if (af_is_technical($rec)) {
                $out['technical']++;
                if ($n) $out['technical_with_visits']++;
                foreach ($rec['visits'] as $v) {
                    $s = max(0, (int) $v['seconds']);
                    $out['technical_visit_seconds'] += $s;
                    $out['technical_visit_max'] = max($out['technical_visit_max'], $s);
                }
                continue;
            }
            $out['visits'] += $n;
            if ($n === 0) $out['no_visits']++;
            if ($n > AF_MAX_VISITS) $out['over_200']++;
            $plan = af_archive_first_look($rec, $updated, $visitDays, $limits, $w->cfg, $now);
            $out['visits_archive'] += $plan['archive'];
            $out['bad_dates'] += $plan['bad'];
            $out['future'] += $plan['future'];
            if ($plan['full']) $out['full_list']++;
            if ($plan['gap']) {
                $out['gap_rule']++;
                $latestGap = $latestGap === null ? $plan['gap']['to_day'] : max($latestGap, $plan['gap']['to_day']);
            }
            if ($plan['distance']) $out['gap_distance']++;
            if ($plan['stretch'] !== null) $out['stretch_max'] = max($out['stretch_max'], $plan['stretch']);
        }
        if (count($rows) < AF_PAGE) break;
    }
    $out['full_from'] = $latestGap === null ? null : gmdate('Y-m-d', af_unix($latestGap . ' 00:00:00') + 86400);
    return $out;
}
