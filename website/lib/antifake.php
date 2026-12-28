<?php
// AntiFake Extended in the website (PLAN.md 4): the connection file of the panel, its connection and guard, the
// switches of the site (data_dir/antifake.json, their worker part sent as a job), what the panel can do (af_state)
// and the mapping of the servers. Only definitions: the panel loads it after lib/bootstrap.php, the background worker
// (tools/antifake-worker.php) without it - so nothing here may call cfg(), db() or a page function at load time, and
// the functions the worker uses (af_read_config, af_connect, af_site_clean, af_site_job_check, af_server_map,
// af_worker_*, af_link_rules, af_pattern_account) never touch them at all.
declare(strict_types=1);

require_once __DIR__ . '/antifake_codec.php';

const AF_STATE_TTL = 30;             // af_state() in APCu
const AF_BEAT_DOWN = 120;            // seconds without a pass of the worker: "the service does not run"
const AF_SEEN_ALIVE = 90;            // a game server whose seen_at is older does not run (af_web_servers)
const AF_STALE_AFTER = 120;          // the index behind the source for longer than this: index_stale
const AF_CLOCK_WARN = 300;           // the clocks of the game and of the database further apart: clock_offset
const AF_REWOUND_SHOW = 86400;       // source_rewound is shown for a day
const AF_SCOPE = ['off' => 0, 'self' => 1, 'all' => 2];
const AF_ARCHIVE_PAUSES = ['pause_source', 'pause_holes', 'pause_accounts', 'pause_retention', 'pause_clock', 'pause_shorten', 'pause_rows'];

// A refused look into the data (no admin, AntiFake not connected): the status for the page.
final class AfRefusal extends RuntimeException
{
}

// ---------------- configuration files ----------------

// A file of settings: JSON, as install.py writes it, or PHP returning an array. The text decides, not the name: PHP prints
// a file that is no PHP, here with the password of the database.
function af_read_config(string $path): array
{
    if ($path === '' || !is_file($path) || !is_readable($path)) throw new RuntimeException('the file cannot be read: ' . basename($path));
    $text = ltrim((string) file_get_contents($path), "\xEF\xBB\xBF \t\r\n");
    if (!str_starts_with($text, '<?')) {
        $value = json_decode($text, true, 32);
    } else {
        $value = (static function (string $file) {
            return require $file;
        })($path);
    }
    if (!is_array($value)) throw new RuntimeException('the file does not hold settings: ' . basename($path));
    return $value;
}

// The connection file of the panel (config.php 'antifake_file'), read only by the panel's code; [] when there is none
// or it cannot be read.
function af_cfg(): array
{
    static $c = null;
    if ($c === null) {
        $c = [];
        $file = (string) cfg('antifake_file', '');
        if ($file !== '') {
            try {
                $c = af_read_config($file);
                if (!isset($c['db']) || !is_array($c['db'])) $c = [];
            } catch (Throwable $e) {
                error_log('ZitroStats website: the AntiFake connection file cannot be read (' . $e->getMessage() . ')');
                $c = [];
            }
        }
    }
    return $c;
}

// a connection to MariaDB: errors as exceptions, real prepared statements, a short wait for the server
function af_connect(array $c, int $timeout = 3): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string) ($c['host'] ?? '127.0.0.1'), (int) ($c['port'] ?? 3306),
        (string) ($c['name'] ?? ''));
    return new PDO($dsn, (string) ($c['user'] ?? ''), (string) ($c['pass'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => $timeout,
    ]);
}

// The panel's own connection to the database of AntiFake (account zs_www_af: it reads the index and the archive, adds
// requests, journal entries and jobs; the time limit of its queries is in the account's definition).
function af_db(?PDO $use = null): PDO
{
    static $pdo = null;
    // the tests give a connection of their own (SQLite)
    if ($use !== null) return $pdo = $use;
    if ($pdo === null) {
        $c = af_cfg();
        if (!$c) throw new AfRefusal('AntiFake is not connected');
        $pdo = af_connect((array) $c['db'], 3);
    }
    return $pdo;
}

// Every query of the panel goes through here first: only an admin (PLAN.md 4.2, AP-14).
function af_guard(string $context = 'admin'): void
{
    if ($context !== 'admin') throw new AfRefusal('unknown context');
    if (!function_exists('is_admin') || !is_admin()) throw new AfRefusal('admins only');
}

// ---------------- the switches of the site (data_dir/antifake.json) ----------------

function af_site_defaults(): array
{
    return [
        'pub_visitors' => false, 'pub_unknown_ok' => false, 'visitors_rows' => 100, 'visitors_span' => '7', 'own_view' => false,
        'mask_default' => true, 'reveal_minutes' => 30, 'audit_days' => 365, 'index_seconds' => 5, 'links_minutes' => 5,
        'place_group_max' => 30, 'privacy_contact' => '', 'privacy_address_days' => 0, 'privacy_visit_days' => 0,
        'mod_access' => 'none', 'map' => [],
    ];
}

function af_site_ranges(): array
{
    return ['visitors_rows' => [10, 500], 'reveal_minutes' => [5, 120], 'audit_days' => [90, 730], 'index_seconds' => [3, 60],
        'links_minutes' => [1, 120], 'place_group_max' => [2, 100], 'privacy_address_days' => [0, 3650], 'privacy_visit_days' => [0, 3650]];
}

function af_site_choices(): array
{
    return ['visitors_span' => ['1', '7', '30', '0'], 'mod_access' => ['none', 'read']];
}

// Known keys only, each one checked like community_clean(): a flag is a boolean, a number stays in its range, a
// choice in its list; the contact is one line of at most 200 characters; the map holds pairs of a ZitroStats server
// and an AntiFake server (0 = none), each AntiFake server at most once.
function af_site_clean(array $in): array
{
    $out = af_site_defaults();
    $ranges = af_site_ranges();
    $choices = af_site_choices();
    foreach ($out as $k => $default) {
        if (!array_key_exists($k, $in)) continue;
        $v = $in[$k];
        if (is_bool($default)) {
            $b = is_bool($v) ? $v : filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($b !== null) $out[$k] = $b;
        } elseif (is_int($default)) {
            if (is_int($v) || (is_string($v) && preg_match('/^-?\d{1,9}$/D', $v))) $out[$k] = max($ranges[$k][0], min($ranges[$k][1], (int) $v));
        } elseif ($k === 'privacy_contact') {
            if (is_string($v)) {
                $line = trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', $v));
                if (preg_match('//u', $line)) $out[$k] = mb_substr($line, 0, 200, 'UTF-8');
            }
        } elseif ($k === 'map') {
            $out[$k] = af_map_clean($v);
        } elseif ((is_string($v) || is_int($v)) && in_array((string) $v, $choices[$k] ?? [], true)) {
            $out[$k] = (string) $v;
        }
    }
    return $out;
}

// [[zitrostats server, antifake server], ...] sorted by the ZitroStats server; a pair with a number out of range is
// dropped, the second pair naming the same AntiFake server too
function af_map_clean($v): array
{
    if (!is_array($v)) return [];
    $pairs = [];
    $used = [];
    foreach ($v as $key => $pair) {
        if (is_array($pair) && array_keys($pair) === [0, 1]) [$zs, $af] = $pair;
        elseif (!is_array($pair)) [$zs, $af] = [$key, $pair];
        else continue;
        if (!af_is_num($zs, 1) || !af_is_num($af, 0)) continue;
        $zs = (int) $zs;
        $af = (int) $af;
        if (isset($pairs[$zs]) || ($af > 0 && isset($used[$af]))) continue;
        $pairs[$zs] = $af;
        if ($af > 0) $used[$af] = true;
    }
    ksort($pairs);
    $out = [];
    foreach ($pairs as $zs => $af) $out[] = [$zs, $af];
    return $out;
}

function af_is_num($v, int $min): bool
{
    return (is_int($v) || (is_string($v) && preg_match('/^\d{1,6}$/D', $v))) && (int) $v >= $min && (int) $v <= 999999;
}

// the switches as the panel and the pages use them (website only: needs bootstrap; the worker gets its part as a job)
function af_site_settings(): array
{
    static $s = null;
    if ($s === null) $s = af_site_clean(read_json_file(site_state_path('antifake.json')));
    return $s;
}

function af_site_set(string $key)
{
    return af_site_settings()[$key];
}

// The switches saved for the panel and the pages (data_dir/antifake.json), and their part for the worker sent as a
// job: 'sent', 'not_connected' (no connection file of the panel) or 'failed' (the database did not take the job: the
// panel says so and offers to send it again). $db: the tests give a connection of their own.
function af_site_save(array $values, ?PDO $db = null): string
{
    $site = af_site_clean($values);
    write_site_file('antifake.json', json_encode($site, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    return af_site_send($site, $db);
}

// ---------------- the worker's part of the switches (PLAN.md 4.1: through the database, never a file) ----------------

// What the background worker needs of the switches: the public list and its rows, its own clocks, the map of the
// servers. The panel sends it as a job (afx_jobs kind 'site'); the worker keeps what it applied in afx_state and never
// reads data_dir - its user has no access there (PLAN.md 3.6).
const AF_WORKER_SITE_KEYS = ['pub_visitors', 'pub_unknown_ok', 'visitors_rows', 'audit_days', 'index_seconds', 'links_minutes', 'map'];

// 7.11.0: "My AntiFake data" (own_view, WWW-32) goes with them only while it is on - the part of a site without it, and
// its fingerprint, stay those of 7.10 (no "send again" after the upgrade)
const AF_WORKER_SITE_OPTIONAL = ['own_view'];

function af_site_worker_part(array $site): array
{
    $clean = af_site_clean($site);
    $out = [];
    foreach (AF_WORKER_SITE_KEYS as $k) $out[$k] = $clean[$k];
    foreach (AF_WORKER_SITE_OPTIONAL as $k) {
        if ($clean[$k] === true) $out[$k] = true;
    }
    return $out;
}

// the fingerprint of a part: the worker keeps the one it applied (afx_state site_job), the panel compares its own
function af_site_worker_hash(array $part): string
{
    return hash('sha256', json_encode($part, JSON_THROW_ON_ERROR));
}

function af_site_send(array $site, ?PDO $db = null): string
{
    af_guard();
    try {
        if ($db === null) {
            if (!af_cfg()) return 'not_connected';
            $db = af_db();
        }
        $db->prepare('INSERT INTO afx_jobs (kind, admin, created_at, payload) VALUES (?, ?, CURRENT_TIMESTAMP, ?)')
            ->execute(['site', substr(admin_name(), 0, 64), json_encode(af_site_worker_part($site), JSON_THROW_ON_ERROR)]);
        return 'sent';
    } catch (AfRefusal $e) {
        throw $e;
    } catch (Throwable $e) {
        error_log('ZitroStats website: the switches could not be sent to the AntiFake worker ('
            . ($e instanceof PDOException ? 'database error ' . ($e->errorInfo[1] ?? $e->getCode()) : get_class($e)) . ')');
        return 'failed';
    }
}

// A job's switches checked strictly, nothing corrected: a JSON object with every key of AF_WORKER_SITE_KEYS and no
// other; flags true or false; numbers whole and in their ranges; the map as af_map_clean() leaves it and short enough
// for its state row. The part, or null with the reason in $why.
function af_site_job_check(?string $payload, ?string &$why = null): ?array
{
    $why = null;
    if ($payload === null || $payload === '') {
        $why = 'no switches';
        return null;
    }
    if (strlen($payload) > 4096) {
        $why = 'too long';
        return null;
    }
    $v = json_decode($payload, true, 8);
    if (!is_array($v) || $v === [] || array_keys($v) === range(0, count($v) - 1)) {
        $why = 'not an object of switches';
        return null;
    }
    foreach (array_keys($v) as $k) {
        if (!in_array($k, AF_WORKER_SITE_KEYS, true) && !in_array($k, AF_WORKER_SITE_OPTIONAL, true)) {
            $why = 'unknown key ' . preg_replace('/[^A-Za-z0-9_]/', '?', substr((string) $k, 0, 24));
            return null;
        }
    }
    $defaults = af_site_defaults();
    $ranges = af_site_ranges();
    $out = [];
    foreach (AF_WORKER_SITE_KEYS as $k) {
        if (!array_key_exists($k, $v)) {
            $why = 'missing key ' . $k;
            return null;
        }
        $x = $v[$k];
        if ($k === 'map') $ok = is_array($x) && af_map_clean($x) === $x && strlen(af_map_note($x)) <= 255;
        elseif (is_bool($defaults[$k])) $ok = is_bool($x);
        else $ok = is_int($x) && $x >= $ranges[$k][0] && $x <= $ranges[$k][1];
        if (!$ok) {
            $why = 'bad value of ' . $k;
            return null;
        }
        $out[$k] = $x;
    }
    foreach (AF_WORKER_SITE_OPTIONAL as $k) {
        if (!array_key_exists($k, $v)) continue;
        if ($v[$k] !== true) {
            $why = 'bad value of ' . $k;
            return null;
        }
        $out[$k] = true;
    }
    return $out;
}

// the map in one state row and back: "1:1,2:2"
function af_map_note(array $map): string
{
    return implode(',', array_map(static fn(array $p): string => (int) $p[0] . ':' . (int) $p[1], $map));
}

function af_map_from_note(string $note): array
{
    $pairs = [];
    foreach (explode(',', $note) as $p) {
        if (preg_match('/^(\d{1,6}):(\d{1,6})$/D', $p, $m)) $pairs[] = [(int) $m[1], (int) $m[2]];
    }
    return af_map_clean($pairs);
}

// ---------------- the mask, the full view, the journal (PLAN.md 7.2, WWW-11, WWW-12, WWW-37) ----------------

const AF_AUDIT_MERGE = 600;          // the same admin, action and target within this: one entry
const AF_AUDIT_EACH = ['reveal_on', 'settings', 'shared', 'retire', 'verdict', 'site', 'map', 'gaps_ack', 'gaps_unack'];   // never merged
const AF_REVEAL_PER_HOUR = 10;       // the full view switched on, counted from the journal
const AF_SEARCH_PER_MINUTE = 60;     // searches by address, computer or Steam of one admin (APCu)

// an address as the game shows it to whom may not see it (AddressFor): IPv4 keeps its first two numbers
function af_mask_address(string $v): string
{
    $v = trim($v);
    if ($v === '') return '';
    return preg_match('/^(\d{1,3})\.(\d{1,3})\.\d{1,3}\.\d{1,3}$/D', $v, $m) ? $m[1] . '.' . $m[2] . '.*.*' : '*';
}

// a computer or a Steam account (SecretFor): its first three characters
function af_mask_secret(string $v): string
{
    $v = trim($v);
    if ($v === '') return '';
    return mb_substr($v, 0, 3, 'UTF-8') . '***';
}

// The full view: switched on by the password asked again for reveal_minutes, or for good when the site says so
// (mask_default off). It belongs to one sign-in: the session outlives the sign-out of the admin. $site: the tests.
function af_reveal_on(int $minutes): void
{
    $_SESSION['af_reveal_until'] = time() + $minutes * 60;
    $_SESSION['af_reveal_by'] = [admin_name(), (int) ($_SESSION['admin_since'] ?? 0)];
}

function af_reveal_until(?array $site = null): int
{
    $site = $site ?? af_site_settings();
    if (empty($site['mask_default'])) return PHP_INT_MAX;
    $until = (int) ($_SESSION['af_reveal_until'] ?? 0);
    if ($until <= time()) return 0;
    return ($_SESSION['af_reveal_by'] ?? null) === [admin_name(), (int) ($_SESSION['admin_since'] ?? 0)] ? $until : 0;
}

function af_reveal_active(?array $site = null): bool
{
    return af_reveal_until($site) > 0;
}

// A value of a kind (address, computer, steam, host, zip) as the panel may show it now: whole in the full view, else
// masked; a host name and a postal code only in the full view.
function af_show(string $kind, ?string $value, ?bool $full = null): string
{
    $value = (string) $value;
    if ($value === '') return '';
    $full = $full ?? af_reveal_active();
    if ($full) return $value;
    if ($kind === 'address') return af_mask_address($value);
    if ($kind === 'computer' || $kind === 'steam') return af_mask_secret($value);
    return '';
}

// The journal (afx_audit): what was looked at or changed, by whom, from which network. A value is kept masked and as
// an HMAC with the key of the connection file, never whole; the same admin, action and target within 10 minutes make
// one entry. Never stops the page: a journal that cannot be written is logged by the server.
function af_audit(string $action, ?int $accountId, string $kind = '', string $value = '', string $detail = ''): void
{
    af_guard();
    try {
        $db = af_db();
        $name = substr(admin_name(), 0, 64);
        // one digest however the value was written (af_audit_rows)
        $hash = $value === '' ? '' : af_audit_hash(match ($kind) {
            'steam' => af_steam_forms($value)[0] ?? $value,
            'computer' => strtoupper($value),
            default => $value,
        });
        $show = $value === '' ? '' : ($kind === 'address' ? af_mask_address($value) : ($kind === '' ? '' : af_mask_secret($value)));
        $now = time();
        // every full view switched on is an entry of its own: the limit of AF_REVEAL_PER_HOUR counts them (audit AM1-04);
        // so is every change - a request to the game servers, a decision, a switch or the map of the site (SEC-05: the
        // second server of a batch or a second decision within AF_AUDIT_MERGE was lost, audit AM2-02). Views merge.
        if (!in_array($action, AF_AUDIT_EACH, true)) {
            $st = $db->prepare('SELECT COUNT(*) FROM afx_audit WHERE actor_name = ? AND at_time >= ? AND action = ? AND target_hash = ? AND '
                . ($accountId === null ? 'account_id IS NULL' : 'account_id = ?'));
            $st->execute(array_merge([$name, $now - AF_AUDIT_MERGE, $action, $hash], $accountId === null ? [] : [$accountId]));
            if ((int) $st->fetchColumn() > 0) return;
        }
        $network = function_exists('community_network') ? (string) community_network() : '';
        $db->prepare('INSERT INTO afx_audit (at_time, actor_type, actor_name, action, account_id, target_show, target_hash, detail, network) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$now, 'admin', $name, substr($action, 0, 24), $accountId, mb_substr($show, 0, 64, 'UTF-8'), $hash,
                mb_substr($detail, 0, 400, 'UTF-8'), preg_match('/^[0-9a-f]{64}$/D', $network) ? $network : hash('sha256', $network)]);
    } catch (AfRefusal $e) {
        throw $e;
    } catch (Throwable $e) {
        error_log('ZitroStats website: the AntiFake journal could not be written (' . ($e instanceof PDOException ? 'database error '
            . ($e->errorInfo[1] ?? $e->getCode()) : get_class($e)) . ')');
    }
}

// the HMAC of a value with the key of the connection file: "who looked for address X" = this of X
function af_audit_hash(string $value): string
{
    $key = (string) (af_cfg()['audit_key'] ?? '');
    return hash_hmac('sha256', trim($value), $key !== '' ? $key : 'zitrostats-antifake');
}

// entries of one action of this admin in the last $seconds (the limits that must hold without APCu)
function af_audit_count(string $action, int $seconds): int
{
    af_guard();
    $st = af_db()->prepare('SELECT COUNT(*) FROM afx_audit WHERE actor_name = ? AND action = ? AND at_time >= ?');
    $st->execute([substr(admin_name(), 0, 64), $action, time() - $seconds]);
    return (int) $st->fetchColumn();
}

// ---------------- the thresholds of the links (PLAN.md 3.7) ----------------

// The limits and thresholds of the links from the settings the servers publish (af_settings_values of each): the
// strictest value the servers publish, the default of AntiFake only where none does. shared: an address or a network
// more accounts share says nothing; shared_pc: a computer or Steam account; report and signals: the rule
// of "worth a look"; max_links: the length of the game's own lists. Ranges as the library reads them.
function af_link_rules(array $settingsList): array
{
    $keys = ['shared' => ['MultiAccountMaxShared', 20, 2, 1000, 'min'], 'shared_pc' => ['MultiAccountMaxSharedComputer', 200, 2, 5000, 'min'],
        'report' => ['MultiAccountReportScore', 55, 1, 100, 'max'], 'signals' => ['MultiAccountMinSignals', 1, 1, 4, 'max'],
        'max_links' => ['MultiAccountMaxLinks', 25, 1, 500, 'min']];
    $r = ['by_address' => true];
    foreach ($keys as $k => [$key, $default, $lo, $hi, $pick]) {
        $seen = [];
        foreach ($settingsList as $set) {
            if (isset($set[$key]) && preg_match('/^-?\d{1,9}$/D', trim((string) $set[$key]))) $seen[] = max($lo, min($hi, (int) trim((string) $set[$key])));
        }
        $r[$k] = $seen ? ($pick === 'min' ? min($seen) : max($seen)) : $default;
    }
    foreach ($settingsList as $set) {
        if (isset($set['MultiAccountByAddress']) && af_switch_off((string) $set['MultiAccountByAddress'])) $r['by_address'] = false;
    }
    return $r;
}

// ---------------- the visits of the patterns (PLAN.md 3.7, WWW-48) ----------------

// One account's visits for the patterns (af_pattern_visits) since $fromDay, and 'start': the day its data begins, ''
// when it has the whole history. From the archive (afa_visits; a held account has none; the data begins the day after
// its gap of history cut before the archive), or, with the archive off, from the mirror (afx_visits; a full list
// begins with its oldest visit). The worker and the panel both read it this way.
function af_pattern_account(PDO $db, bool $archive, int $id, string $fromDay, int $keep = AF_MAX_VISITS): array
{
    $one = static function (string $sql, array $args) use ($db) {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    };
    $all = static function (string $sql, array $args) use ($db): array {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };
    if ($archive) {
        $rows = (int) $one('SELECT hold FROM afa_accounts WHERE account_id = ?', [$id]) === 1 ? []
            : $all('SELECT started, seconds, last_seen FROM afa_visits WHERE account_id = ? AND started >= ? ORDER BY started', [$id, $fromDay . ' 00:00:00']);
        $to = $one('SELECT MAX(to_day) FROM afa_gaps WHERE account_id = ? AND kind = 1', [$id]);
        $start = $to ? gmdate('Y-m-d', (int) af_unix(substr((string) $to, 0, 10) . ' 00:00:00') + 86400) : '';
    } else {
        $rows = $all('SELECT started, seconds FROM afx_visits WHERE account_id = ? ORDER BY started', [$id]);
        $start = $rows && count($rows) >= $keep ? substr((string) $rows[0]['started'], 0, 10) : '';
    }
    return af_pattern_visits($rows) + ['start' => $start];
}

// ---------------- servers ----------------

// ZitroStats server => AntiFake server (MysqlServerId): the same numbers unless the connection file says otherwise
// ('servers' => [zs => af]), and the map of the panel over both; 0 = the ZitroStats server has no AntiFake.
// $known: the ZitroStats servers there are (the registered ones, or the ones zs_players holds).
function af_server_map(array $cfg, array $site, array $known = []): array
{
    $map = [];
    foreach ($known as $zs) {
        if (af_is_num($zs, 1)) $map[(int) $zs] = (int) $zs;
    }
    foreach ((array) ($cfg['servers'] ?? []) as $zs => $af) {
        if (af_is_num($zs, 1) && af_is_num($af, 0)) $map[(int) $zs] = (int) $af;
    }
    foreach (af_map_clean($site['map'] ?? []) as [$zs, $af]) $map[$zs] = $af;
    ksort($map);
    $out = [];
    $used = [];
    foreach ($map as $zs => $af) {
        if ($af <= 0 || isset($used[$af])) continue;
        $used[$af] = true;
        $out[$zs] = $af;
    }
    return $out;
}

// the settings a server published (af_web_servers.settings, AntiFake 2.2.0) as key => value text; [] when none
function af_settings_values(?string $json): array
{
    $j = json_decode((string) $json, true, 16);
    if (!is_array($j)) return [];
    $out = [];
    foreach (array_merge((array) ($j['keys'] ?? []), (array) ($j['readonly'] ?? [])) as $k) {
        if (is_array($k) && isset($k['key']) && array_key_exists('value', $k) && is_scalar($k['value'])) $out[(string) $k['key']] = (string) $k['value'];
    }
    return $out;
}

// One AntiFake server as the panel sees it: from af_web_servers (2.2.0) or only from joined_<id> (2.1.x or older).
function af_server_row(int $id, ?array $row, string $dbNow, bool $joined, bool $retired): array
{
    $s = ['id' => $id, 'joined' => $joined, 'retired' => $retired, 'published' => $row !== null, 'version' => '', 'name' => '', 'port' => 0,
        'codepage' => 0, 'running' => false, 'seen_age' => null, 'modern' => false, 'settings' => [], 'website' => [], 'website_in_use' => [],
        'active_file' => true, 'held' => false, 'hold' => '', 'shared_gen' => 0, 'shared_wanted' => 0, 'shared_keys' => []];
    if ($row === null) return $s;
    $s['version'] = (string) $row['version'];
    $s['name'] = (string) ($row['name'] ?? '');
    $s['port'] = (int) $row['port'];
    $s['codepage'] = (int) $row['codepage'];
    $s['modern'] = version_compare($s['version'], '2.2.0', '>=');
    if ($row['seen_at'] !== null && $dbNow !== '') {
        $s['seen_age'] = strtotime($dbNow . ' UTC') - strtotime((string) $row['seen_at'] . ' UTC');
        $s['running'] = $s['seen_age'] < AF_SEEN_ALIVE;
    }
    $j = json_decode((string) ($row['settings'] ?? ''), true, 16);
    if (is_array($j)) {
        $s['settings'] = af_settings_values((string) $row['settings']);
        $s['website'] = is_array($j['website'] ?? null) ? $j['website'] : [];
        $s['website_in_use'] = is_array($j['website_in_use'] ?? null) ? $j['website_in_use'] : [];
        $s['active_file'] = ($j['active'] ?? true) !== false;
        foreach ((array) ($j['keys'] ?? []) as $k) {
            if (is_array($k) && ($k['class'] ?? '') === 'W' && isset($k['key']) && is_scalar($k['value'] ?? null)) $s['shared_keys'][(string) $k['key']] = (string) $k['value'];
        }
    }
    $st = json_decode((string) ($row['status'] ?? ''), true, 16);
    if (is_array($st)) {
        $s['held'] = ($st['retention']['held'] ?? false) === true;
        $s['hold'] = is_string($st['retention']['hold'] ?? null) ? $st['retention']['hold'] : '';
        $s['shared_gen'] = (int) ($st['shared']['gen'] ?? $row['shared_gen'] ?? 0);
        $s['shared_wanted'] = (int) ($st['shared']['wanted'] ?? 0);
    } else {
        $s['shared_gen'] = (int) ($row['shared_gen'] ?? 0);
    }
    return $s;
}

// ---------------- what the panel can do (PLAN.md 4.2) ----------------

// The state of AntiFake for the panel, kept in APCu for 30 seconds: code ('ok' or why not), features, warnings,
// servers, the state rows of the index (x) and of the archive (a). Read once per request as well: a page asks for it
// per row (masks, features, scopes), and without APCu each ask was five queries (TEST-20: an account page made ~1 900).
function af_state(bool $fresh = false): array
{
    static $memo = [];
    $file = (string) cfg('antifake_file', '');
    $key = 'zitrostats.af.state.' . hash('sha256', ZS_ROOT . "\0" . $file);
    if (!$fresh && isset($memo[$key])) return $memo[$key];
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    if ($apcu && !$fresh) {
        $hit = apcu_fetch($key);
        if (is_array($hit)) return $memo[$key] = $hit;
    }
    $cfg = af_cfg();
    if (!$cfg) {
        $state = af_state_empty('not_configured');
    } else {
        try {
            $db = af_db();
        } catch (Throwable $e) {
            $db = null;
        }
        $state = $db === null ? af_state_empty('panel_db_down')
            : af_state_read($db, $cfg, af_site_settings(), array_keys(registered_servers()), time());
    }
    if ($apcu) apcu_store($key, $state, AF_STATE_TTL);
    return $memo[$key] = $state;
}

function af_state_empty(string $code): array
{
    return ['code' => $code, 'features' => ['read' => false, 'settings' => false, 'verdicts' => false, 'shared' => false, 'masks' => false],
        'warnings' => [], 'servers' => [], 'map' => [], 'x' => [], 'a' => [], 'beat_age' => null, 'db_now' => ''];
}

// The detection itself, on any connection that reads the index (the tests give SQLite and their own clock). $exchange
// reads af_web_servers and af_web_shared when $db may not: the worker's writer has no right on them (its --status gives
// its reader, which reads af_web_servers only); the panel reads all of it on its one connection.
function af_state_read(PDO $db, array $cfg, array $site, array $known, int $now, ?string $dbNow = null, ?PDO $exchange = null): array
{
    $ex = $exchange ?? $db;
    $st = af_state_empty('ok');
    try {
        $x = [];
        foreach ($db->query('SELECT name, value, note FROM afx_state')->fetchAll(PDO::FETCH_ASSOC) as $r) $x[(string) $r['name']] = $r;
    } catch (PDOException $e) {
        return ['code' => af_db_missing($e) ? 'no_index_tables' : 'panel_db_down'] + $st;
    }
    $a = [];
    try {
        foreach ($db->query('SELECT name, value, note FROM afa_state')->fetchAll(PDO::FETCH_ASSOC) as $r) $a[(string) $r['name']] = $r;
    } catch (PDOException $e) {
        // the archive's tables come with the same file; without them the archive simply says nothing
    }
    $st['x'] = $x;
    $st['a'] = $a;
    if (!$x) return ['code' => 'worker_never_ran'] + $st;
    $xv = static fn(string $k, int $d = 0): int => isset($x[$k]) ? (int) $x[$k]['value'] : $d;
    $xn = static fn(string $k): string => isset($x[$k]) ? (string) $x[$k]['note'] : '';
    $av = static fn(string $k, int $d = 0): int => isset($a[$k]) ? (int) $a[$k]['value'] : $d;
    if ($dbNow === null) {
        try {
            $dbNow = (string) $db->query('SELECT NOW()')->fetchColumn();
        } catch (PDOException $e) {
            $dbNow = gmdate('Y-m-d H:i:s', $now);
        }
    }
    $st['db_now'] = $dbNow;
    $beat = $xv('beat');
    $st['beat_age'] = $beat > 0 ? $now - $beat : null;
    if ($xv('src_ok', 1) === 0) {
        $why = $xn('src_error');
        $st['code'] = in_array($why, ['down', 'no_tables', 'mirror_only', 'format_unknown'], true) ? $why : 'down';
    } elseif ($beat === 0 || $now - $beat > AF_BEAT_DOWN) {
        $st['code'] = 'worker_down';
    } elseif ($xv('behind_since') > 0 && $now - $xv('behind_since') > AF_STALE_AFTER) {
        $st['code'] = 'index_stale';
    } elseif ($xv('full_at') === 0) {
        // the first pass or a rebuild is still going: not "up to date" (audit AM1-06)
        $st['code'] = 'building';
    }
    // ---- the servers
    $joined = [];
    foreach (explode(',', $xn('joined')) as $id) {
        if (preg_match('/^\d+$/D', trim($id))) $joined[(int) trim($id)] = true;
    }
    $retired = [];
    foreach (explode(',', $xn('retired')) as $id) {
        if (preg_match('/^\d+$/D', trim($id))) $retired[(int) trim($id)] = true;
    }
    $rows = [];
    try {
        foreach ($ex->query('SELECT server_id, version, name, port, codepage, data_format, started_at, seen_at, retention, shared_gen, '
            . 'settings_gen, settings, status FROM af_web_servers')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[(int) $r['server_id']] = $r;
        }
    } catch (PDOException $e) {
        // AntiFake 2.1.x or older: no table of servers
    }
    $wanted = 0;
    try {
        $wanted = (int) $ex->query('SELECT COALESCE(MAX(gen), 0) FROM af_web_shared')->fetchColumn();
    } catch (PDOException $e) {
        // none before 2.2.0
    }
    $ids = array_keys($joined + $rows);
    sort($ids);
    foreach ($ids as $id) $st['servers'][$id] = af_server_row($id, $rows[$id] ?? null, $dbNow, isset($joined[$id]), isset($retired[$id]));
    $map = af_server_map($cfg, $site, $known);
    $st['map'] = $map;
    // ---- features
    $st['features']['read'] = in_array($st['code'], ['ok', 'worker_down', 'index_stale', 'down'], true) && $xv('full_at') > 0;
    $active = array_filter($st['servers'], static fn(array $s): bool => !$s['retired'] && $s['joined']);
    foreach ($st['servers'] as $s) {
        if ($s['modern'] && $s['running'] && (int) ($s['website_in_use']['WebSettings'] ?? 0) === 1) $st['features']['settings'] = true;
        if ($s['modern'] && $s['running'] && (int) ($s['website_in_use']['WebVerdicts'] ?? 0) === 1) $st['features']['verdicts'] = true;
    }
    $shared = (bool) $active;
    foreach ($active as $s) {
        $shared = $shared && $s['modern'] && $s['running'] && (int) ($s['website_in_use']['WebSettings'] ?? 0) === 1;
    }
    $st['features']['shared'] = $shared;
    $masks = (bool) $map;
    foreach ($map as $af) $masks = $masks && isset($st['servers'][$af]) && $st['servers'][$af]['modern'];
    $st['features']['masks'] = $masks;
    // ---- warnings
    $w = [];
    foreach ($active as $id => $s) {
        if (!$s['modern']) $w[] = ['old_version', $id];
        elseif (!$s['running']) $w[] = ['server_offline', $id];
        if ($s['published'] && !$s['active_file']) $w[] = ['inactive_file', $id];
        if ($s['held']) $w[] = ['retention_paused', $id, $s['hold']];
        if ($s['modern'] && $wanted > 0 && $s['shared_gen'] < $wanted) $w[] = ['shared_pending', $id];
    }
    $keys = [];
    foreach ($active as $s) {
        foreach ($s['shared_keys'] as $k => $v) $keys[$k][$v] = true;
    }
    foreach ($keys as $k => $values) {
        if (count($values) > 1) $w[] = ['settings_differ', $k];
    }
    if ($st['code'] === 'index_stale') $w[] = ['index_stale', $now - $xv('behind_since')];
    if ($st['code'] === 'worker_down') $w[] = ['worker_down', $beat > 0 ? $now - $beat : 0];
    if ($xn('src_error') === 'format_unknown') $w[] = ['format_unknown', $xv('src_format')];
    foreach ($map as $zs => $af) {
        if (!isset($joined[$af]) && !isset($rows[$af])) $w[] = ['map_missing', $zs, $af];
    }
    foreach ($known as $zs) {
        if (!isset($map[(int) $zs])) $w[] = ['map_missing', (int) $zs, 0];
    }
    if ($xv('failed') > 0) $w[] = ['failed_accounts', $xv('failed')];
    if ($xv('players_failed') > 0) $w[] = ['players_failed'];
    $pauses = [];
    foreach (AF_ARCHIVE_PAUSES as $p) {
        if ($av($p) === 1) $pauses[] = $p;
    }
    if ($pauses) $w[] = ['archive_paused', implode(',', $pauses)];
    if ($av('cut_accounts') > 0) {
        // 7.12.4: once an admin accepted the known gaps, only those found later; the form of the acceptance (pages/
        // antifake.php af_gaps_ack_form) takes the newest gap and whether an acceptance already waits
        [$cut, $upto] = af_archive_gaps_new($db, $a);
        if ($cut > 0) {
            $open = 0;
            try {
                $open = (int) $db->query("SELECT COUNT(*) FROM afx_jobs WHERE kind = 'gaps_ack' AND done_at IS NULL")->fetchColumn();
            } catch (PDOException $e) {
                // no table of jobs: the form says nothing of a waiting one
            }
            $w[] = ['archive_gap', $cut, (string) ($a['full_from']['note'] ?? '')];
            $st['gaps'] = ['upto' => $upto, 'open' => $open];
        }
    }
    if ($av('holes') > 0) $w[] = ['archive_holes', $av('holes')];
    if ($av('held') > 0) $w[] = ['archive_held', $av('held')];
    if ($av('stretched') > 0) $w[] = ['archive_stretched', $av('stretched')];
    if ($xv('source_rewound') > 0 && $now - $xv('source_rewound') < AF_REWOUND_SHOW) $w[] = ['source_rewound', $xv('source_rewound')];
    // the switches the worker applied against the panel's (4.1): different and no job of them waiting - send again
    $part = af_site_worker_part($site);
    $applied = isset($x['site_job']) ? (string) $x['site_job']['note'] : af_site_worker_hash(af_site_worker_part([]));
    if (af_site_worker_hash($part) !== $applied) {
        $open = 0;
        try {
            $open = (int) $db->query("SELECT COUNT(*) FROM afx_jobs WHERE kind = 'site' AND done_at IS NULL")->fetchColumn();
        } catch (PDOException $e) {
            // no table of jobs: the warning stays
        }
        if ($open === 0) $w[] = ['site_pending'];
    }
    if (isset($a['clock_offset']) && abs($av('clock_offset')) > AF_CLOCK_WARN) $w[] = ['clock_offset', $av('clock_offset')];
    // 7.14.0 (AF-09): the link rules changed after the last run of the links - the pairs shown are of the rules before
    // until the worker works them out again (at its next run of the links: minutes since the change, minutes to it)
    $rulesAt = $xv('links_rules_at');
    if ($rulesAt > 0 && $xv('links_dirty') === 1 && $rulesAt >= $xv('links_at')) {
        $due = $xv('links_at') + max(max(1, (int) ($site['links_minutes'] ?? 5)) * 60, (int) ceil($xv('links_ms') * 20 / 1000));
        $w[] = ['links_pending', max(0, intdiv($now - $rulesAt, 60)), max(1, (int) ceil(max(0, $due - $now) / 60))];
    }
    $st['warnings'] = $w;
    return $st;
}

// 7.12.4: the accounts whose history was cut before the archive began (afa_gaps kind 1) that no admin accepted yet:
// without an acceptance the worker's count (cut_accounts) of all of them; after one only those found later than the note
// of afa_state gaps_ack (a DATETIME as text, compared in SQL as it is, so no time zone matters). [their number, the
// newest found_at among them ('' when unknown)]. A connection that cannot read afa_gaps keeps the worker's count, and
// after an acceptance says none.
function af_archive_gaps_new(PDO $db, array $a): array
{
    $acked = isset($a['gaps_ack']);
    $all = (int) ($a['cut_accounts']['value'] ?? 0);
    try {
        $q = $db->prepare('SELECT COUNT(DISTINCT account_id), MAX(found_at) FROM afa_gaps WHERE kind = 1' . ($acked ? ' AND found_at > ?' : ''));
        $q->execute($acked ? [(string) $a['gaps_ack']['note']] : []);
        $r = $q->fetch(PDO::FETCH_NUM) ?: [0, null];
        return [$acked ? (int) $r[0] : $all, (string) ($r[1] ?? '')];
    } catch (PDOException $e) {
        return [$acked ? 0 : $all, ''];
    }
}

// a table (or a database) that is not there, MariaDB or SQLite
function af_db_missing(PDOException $e): bool
{
    $code = (string) ($e->errorInfo[1] ?? '');
    return $code === '1146' || $code === '1049' || stripos($e->getMessage(), 'no such table') !== false;
}

function af_feature(string $name): bool
{
    return !empty(af_state()['features'][$name]);
}

function af_servers(): array
{
    return af_state()['servers'];
}

// The strictest value of a player setting (PlayerLastVisitors, PlayerStatus ...) over the mapped servers: 0 off,
// 1 self, 2 all, -1 unknown (a server publishes no settings: AntiFake before 2.2.0). PublicCommands = 0 on a
// server turns every one of them off (PLAN.md 8.4).
function af_scope_of(array $servers, array $map, string $key): int
{
    if (!$map) return -1;
    $best = 2;
    foreach ($map as $af) {
        $s = $servers[$af] ?? null;
        if ($s === null || !$s['settings']) return -1;
        if (af_switch_off($s['settings']['PublicCommands'] ?? '1')) return 0;
        $v = $s['settings'][$key] ?? null;
        if ($v === null || !isset(AF_SCOPE[strtolower($v)])) return -1;
        $best = min($best, AF_SCOPE[strtolower($v)]);
    }
    return $best;
}

// a switch of settings.ini as AntiFake reads it: 0, no, false, off
function af_switch_off(string $v): bool
{
    return in_array(strtolower(trim($v)), ['0', 'no', 'false', 'off'], true);
}

function af_scope(string $key): int
{
    $st = af_state();
    return af_scope_of($st['servers'], $st['map'], $key);
}

// ---------------- the worker's own settings ----------------

// archive_visit_days: 0 (the archive is off) or 30-1095; archive_day_days: 90-1825, not less than the visits;
// a value out of range is null (the worker keeps the one it applied last and says so - PLAN.md 4.1)
function af_worker_archive_value(array $cfg, string $key): ?int
{
    $defaults = ['archive_visit_days' => 365, 'archive_day_days' => 400];
    $v = $cfg[$key] ?? $defaults[$key] ?? null;
    if (!is_int($v) && !(is_string($v) && preg_match('/^\d{1,5}$/D', $v))) return null;
    $v = (int) $v;
    if ($key === 'archive_visit_days') return $v === 0 || ($v >= 30 && $v <= 1095) ? $v : null;
    if ($key === 'archive_day_days') {
        $visits = af_worker_archive_value($cfg, 'archive_visit_days');
        return $v >= 90 && $v <= 1825 && ($visits === null || $v >= $visits) ? $v : null;
    }
    return null;
}

// What is wrong in the worker's file, one line each (no value of a password): [] when it can run.
function af_worker_config_problems(array $cfg): array
{
    $out = [];
    foreach (['reader', 'writer'] as $c) {
        if (!is_array($cfg[$c] ?? null) || (string) ($cfg[$c]['user'] ?? '') === '' || (string) ($cfg[$c]['name'] ?? '') === '') $out[] = "$c: host, port, name, user and pass are needed";
    }
    if (is_array($cfg['reader'] ?? null) && is_array($cfg['writer'] ?? null) && (string) ($cfg['reader']['user'] ?? '') !== ''
        && ($cfg['reader']['user'] ?? '') === ($cfg['writer']['user'] ?? '')) {
        $out[] = 'reader and writer must be two accounts (zs_af_reader only reads the source, zs_af_worker only writes the website\'s tables)';
    }
    if (!preg_match('/^[A-Za-z0-9_$]{1,64}$/D', (string) ($cfg['stats_db'] ?? ''))) $out[] = 'stats_db: the name of the website\'s database (soldat_stats)';
    if (!in_array((int) ($cfg['codepage'] ?? 1250), [1250, 1252, 28591, 65001], true)) $out[] = 'codepage: 1250, 1252, 28591 or 65001';
    foreach (['archive_visit_days', 'archive_day_days'] as $k) {
        if (af_worker_archive_value($cfg, $k) === null) $out[] = "$k: out of range (archive_visit_days 0 or 30-1095, archive_day_days 90-1825 and not less than archive_visit_days)";
    }
    $limit = $cfg['backfill_old_limit'] ?? 0;
    if (!is_int($limit) || $limit < 0 || $limit > 200) $out[] = 'backfill_old_limit: 0-200';
    $at = (string) ($cfg['backfill_limit_at'] ?? '');
    if ($at !== '' && !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d(:\d\d)?$/D', $at)) $out[] = 'backfill_limit_at: YYYY-MM-DD HH:MM (the game clock)';
    if ((int) $limit > 0 && $at === '') $out[] = 'backfill_limit_at is needed with backfill_old_limit';
    return $out;
}
