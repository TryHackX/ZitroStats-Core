<?php
// 7.11.0 (M2, WWW-21): what the panel asks of the game servers through the box of requests of AntiFake 2.2.0
// (af_web_requests, PLAN.md 5 and 6.1): the settings of one server (class S), the values every server of the database
// takes (class W, the desired state), the decision about a pair of accounts and the retirement of a server that is
// gone. The panel only inserts a row; the library checks it with its own parser, against its own list and floor, and
// answers. The panel's account may SELECT and INSERT af_web_requests and SELECT af_web_servers and af_web_shared -
// nothing else of the exchange (PLAN.md 5.7, SEC-07). Every function that reads starts with af_guard().
declare(strict_types=1);

require_once __DIR__ . '/antifake_query.php';

// The 33 keys a request may name (appendix A; AF_SETTINGS_ALLOWED of AntiFake 2.2.0): Section.Key => [type, min, max,
// default, class, group]. W: one value for the whole database (5.3), S: a value of one server. Any other key is
// shown read-only, never asked.
const AF_SET = [
    'Retention.AddressDays' => ['int', 0, 3650, '180', 'W', 'retention'],
    'Retention.MaxAddresses' => ['int', 0, 1000, '50', 'W', 'retention'],
    'Retention.NameDays' => ['int', 0, 3650, '0', 'W', 'retention'],
    'Retention.HwidDays' => ['int', 0, 3650, '0', 'W', 'retention'],
    'Visits.VisitKeepDays' => ['int', 0, 3650, '365', 'W', 'retention'],
    'Visits.VisitKeepCount' => ['int', 0, 200, '50', 'W', 'retention'],
    'Geo.GeoKeepDays' => ['int', 0, 3650, '365', 'W', 'retention'],
    'Geo.RefreshDays' => ['int', 1, 3650, '90', 'S', 'geo'],
    'Geo.Enabled' => ['bool', 0, 1, '1', 'S', 'geo'],
    'Visits.VisitCooldownMinutes' => ['int', 0, 1440, '10', 'S', 'visits'],
    'Visits.LastVisitsRows' => ['int', 10, 5000, '500', 'S', 'visits'],
    'Retention.ActiveDays' => ['int', 0, 3650, '30', 'S', 'visits'],
    'MultiAccounts.MultiAccountNotice' => ['bool', 0, 1, '1', 'S', 'multi'],
    'MultiAccounts.MultiAccountReportScore' => ['int', 1, 100, '55', 'S', 'multi'],
    'MultiAccounts.MultiAccountMinSignals' => ['int', 1, 4, '1', 'S', 'multi'],
    'MultiAccounts.MultiAccountMinLinks' => ['int', 1, 100, '1', 'S', 'multi'],
    'MultiAccounts.MultiAccountByAddress' => ['bool', 0, 1, '1', 'S', 'multi'],
    'MultiAccounts.MultiAccountMaxShared' => ['int', 2, 1000, '20', 'S', 'multi'],
    'MultiAccounts.MultiAccountMaxSharedComputer' => ['int', 2, 5000, '200', 'S', 'multi'],
    'MultiAccounts.MultiAccountMaxLinks' => ['int', 1, 500, '25', 'S', 'multi'],
    'PlayerCommands.PlayerLastVisitors' => ['choice', 0, 2, 'all', 'S', 'players'],
    'PlayerCommands.PlayerVisitStats' => ['choice', 0, 2, 'all', 'S', 'players'],
    'PlayerCommands.PlayerVisits' => ['choice', 0, 2, 'self', 'S', 'players'],
    'PlayerCommands.PlayerStatus' => ['choice', 0, 2, 'self', 'S', 'players'],
    'PlayerCommands.PlayerNames' => ['choice', 0, 2, 'self', 'S', 'players'],
    'PlayerCommands.PlayerSteam' => ['choice', 0, 2, 'self', 'S', 'players'],
    'PlayerCommands.PlayerLocate' => ['choice', 0, 2, 'self', 'S', 'players'],
    'PlayerCommands.PlayerVisitsOf' => ['choice', 0, 2, 'off', 'S', 'players'],
    'PlayerCommands.PlayerProfiles' => ['choice', 0, 2, 'off', 'S', 'players'],
    'PlayerCommands.PlayerSearch' => ['choice', 0, 2, 'off', 'S', 'players'],
    'PlayerCommands.PlayerMulti' => ['choice', 0, 2, 'off', 'S', 'players'],
    'PlayerCommands.PlayerHelp' => ['choice', 0, 2, 'all', 'S', 'players'],
    'Steam.SteamRefreshDays' => ['int', 1, 365, '7', 'S', 'steam'],
];
const AF_SET_GROUPS = ['retention', 'geo', 'visits', 'multi', 'players', 'steam'];
const AF_SET_SCOPES = ['off', 'self', 'all'];
const AF_SET_FLOOR_DAYS = 30;       // the floor of the days of a W key while no server says its own (WebRetentionFloor)
const AF_SET_FLOOR_COUNT = 10;      // counters: 0 or at least this many
const AF_SET_PER_HOUR = 20;         // requests of settings, shared values and retirements of one admin an hour (7.2)
const AF_VERDICT_PER_HOUR = 120;    // requests of decisions of one admin an hour
const AF_REQ_EXPIRE = 3600;         // a request nobody took within an hour is expired by the library
const AF_REQ_RETIRE_DAYS = 7;       // a server not seen this long may be retired (AF-18)
const AF_VERDICT_WORDS = ['same' => 1, 'family' => 2, 'ignore' => 3, 'clear' => 0];

// ---------------- the keys ----------------

function af_set_meta(string $name): ?array
{
    if (!isset(AF_SET[$name])) return null;
    [$type, $min, $max, $def, $class, $group] = AF_SET[$name];
    [$section, $key] = explode('.', $name, 2);
    return ['name' => $name, 'section' => $section, 'key' => $key, 'type' => $type, 'min' => $min, 'max' => $max, 'def' => $def, 'class' => $class,
        'group' => $group, 'floor' => in_array($name, ['Retention.MaxAddresses', 'Visits.VisitKeepCount'], true) ? 'count' : ($class === 'W' ? 'days' : '')];
}

function af_set_label(string $name): string
{
    return t('af_set_k_' . strtolower(str_replace('.', '_', $name)));
}

function af_set_desc(string $name): string
{
    return t('af_set_d_' . strtolower(str_replace('.', '_', $name)));
}

// a value as the page shows it: on / off, the reach of a player key in words, a number
function af_set_show(string $name, string $v): string
{
    $m = af_set_meta($name);
    if ($m === null) return $v;
    if ($m['type'] === 'bool') return t($v === '1' ? 'gs_on' : 'gs_off');
    if ($m['type'] === 'choice') return in_array($v, AF_SET_SCOPES, true) ? $v . ' (' . t('af_scope_' . $v) . ')' : $v;
    return $v;
}

// A value of the form as the library reads it ($norm: 180, 1, self) or why not ($why): the type, the range of the panel,
// for a W key the floor (days 0 or at least $floor, counters 0 or at least 10 - the library refuses the rest too).
function af_set_valid(string $name, string $v, ?string &$norm, ?string &$why, int $floor = AF_SET_FLOOR_DAYS): bool
{
    $norm = null;
    $why = null;
    $m = af_set_meta($name);
    $v = strtolower(trim($v));
    if ($m === null) {
        $why = t('af_set_err_unknown');
        return false;
    }
    if ($m['type'] === 'bool') {
        if (in_array($v, ['1', 'yes', 'true', 'on'], true)) $norm = '1';
        elseif (in_array($v, ['0', 'no', 'false', 'off'], true)) $norm = '0';
        else $why = t('gs_err_bool');
    } elseif ($m['type'] === 'choice') {
        $map = ['0' => 'off', '1' => 'self', '2' => 'all'];
        $v = $map[$v] ?? $v;
        if (in_array($v, AF_SET_SCOPES, true)) $norm = $v;
        else $why = t('gs_err_choice');
    } elseif (!preg_match('/^\d{1,9}$/D', $v)) {
        $why = t('gs_err_int');
    } elseif ((int) $v < $m['min'] || (int) $v > $m['max']) {
        $why = t('gs_err_range', t('gs_range', $m['min'], $m['max']));
    } elseif ($m['floor'] === 'days' && (int) $v > 0 && (int) $v < $floor) {
        $why = t('af_set_err_floor', $floor);
    } elseif ($m['floor'] === 'count' && (int) $v > 0 && (int) $v < AF_SET_FLOOR_COUNT) {
        $why = t('af_set_err_count', AF_SET_FLOOR_COUNT);
    } else {
        $norm = (string) (int) $v;
    }
    return $norm !== null;
}

// how much a W value keeps, to compare two of them: 0 ("no limit") keeps the most; VisitKeepCount 0 means 200
function af_set_keeps(string $name, string $v): int
{
    $n = (int) $v;
    if ($name === 'Visits.VisitKeepCount') return $n === 0 ? 200 : $n;
    return $n === 0 ? PHP_INT_MAX : $n;
}

// ---------------- the servers ----------------

// The keys a server published (af_web_servers.settings of AntiFake 2.2.0) that the panel may change: name => [value,
// set (the file has the key), def, floor]. Values as the library writes them; a key of the list it did not publish
// is missing here (the panel never asks it of that server).
function af_set_published(array $json): array
{
    $out = [];
    foreach ((array) ($json['keys'] ?? []) as $k) {
        if (!is_array($k) || !is_string($k['section'] ?? null) || !is_string($k['key'] ?? null) || !is_scalar($k['value'] ?? null)) continue;
        $name = $k['section'] . '.' . $k['key'];
        if (!isset(AF_SET[$name])) continue;
        $out[$name] = ['value' => strtolower((string) $k['value']), 'set' => ($k['set'] ?? false) === true, 'def' => is_scalar($k['def'] ?? null) ? strtolower((string) $k['def']) : AF_SET[$name][3],
            'floor' => isset($k['floor']) && is_int($k['floor']) ? $k['floor'] : null];
    }
    return $out;
}

// the read-only part of a server's settings: key => value, a secret only as set / not set (PLAN.md 5.2)
function af_set_readonly(array $json): array
{
    $out = [];
    foreach ((array) ($json['readonly'] ?? []) as $k) {
        if (!is_array($k) || !is_string($k['key'] ?? null)) continue;
        $name = (is_string($k['section'] ?? null) ? $k['section'] . '.' : '') . $k['key'];
        if (($k['secret'] ?? false) === true) $out[$name] = ['secret' => true, 'set' => ($k['set'] ?? false) === true];
        elseif (is_scalar($k['value'] ?? null)) $out[$name] = ['secret' => false, 'value' => (string) $k['value']];
    }
    return $out;
}

// The servers as the page of settings needs them: af_state()'s view of each (version, running, the switches of
// [Website] in use) and, from af_web_servers, the hash of its settings.ini, the keys it may change, the read-only ones,
// the floor it holds the W keys to and the limits in effect it publishes. id => [...]
function af_set_servers(?array $st = null): array
{
    af_guard();
    $st ??= af_state();
    $raw = [];
    try {
        foreach (afq_rows('SELECT server_id, settings, status FROM af_web_servers') as $r) $raw[(int) $r['server_id']] = $r;
    } catch (PDOException $e) {
        if (!af_db_missing($e)) throw $e;
    }
    $out = [];
    foreach ($st['servers'] as $id => $s) {
        $j = json_decode((string) ($raw[$id]['settings'] ?? ''), true, 16);
        $j = is_array($j) ? $j : [];
        $status = json_decode((string) ($raw[$id]['status'] ?? ''), true, 16);
        $effect = [];
        foreach (['AddressDays', 'MaxAddresses', 'NameDays', 'HwidDays', 'VisitKeepDays', 'VisitKeepCount', 'GeoKeepDays'] as $k) {
            if (is_array($status) && is_int($status['retention'][$k] ?? null)) $effect[$k] = $status['retention'][$k];
        }
        $out[$id] = $s + ['label' => $s['name'] !== '' ? $s['name'] : '#' . $id, 'hash' => is_string($j['hash'] ?? null) && preg_match('/^[0-9a-f]{40,64}$/D', $j['hash']) ? $j['hash'] : '',
            'keys' => af_set_published($j), 'readonly' => af_set_readonly($j), 'website_file' => is_array($j['website'] ?? null) ? $j['website'] : [],
            'floor' => (int) ($s['website_in_use']['WebRetentionFloor'] ?? AF_SET_FLOOR_DAYS), 'effect' => $effect];
    }
    return $out;
}

// May a server take a change of its settings.ini now: AntiFake 2.2.0, running, WebSettings = 1 in use, the file read
// ('' = yes, else the key of the reason)
function af_set_server_why(array $s): string
{
    if ($s['retired']) return 'retired';
    if (!$s['published']) return 'unpublished';
    if (!$s['modern']) return 'old';
    if (!$s['running']) return 'offline';
    if ((int) ($s['website_in_use']['WebSettings'] ?? 0) !== 1) return (int) ($s['website_file']['WebSettings'] ?? 0) === 1 ? 'web_restart' : 'web_off';
    if ($s['hash'] === '' || !$s['keys']) return 'no_file';
    return '';
}

// The shared values may be changed only while every joined server that is not retired runs AntiFake 2.2.0 with
// WebSettings = 1 in use (PLAN.md 5.3; website_in_use, not the file - AF220-07): id => the key of its reason, [] = may.
function af_set_shared_block(array $servers): array
{
    $out = [];
    $active = array_filter($servers, static fn(array $s): bool => $s['joined'] && !$s['retired']);
    if (!$active) return [0 => 'none'];
    foreach ($active as $id => $s) {
        $why = af_set_server_why($s);
        if ($why !== '' && $why !== 'no_file') $out[$id] = $why;
    }
    return $out;
}

// the floor the W keys are held to: the highest WebRetentionFloor of the servers (the library of each refuses less)
function af_set_floor(array $servers): int
{
    $floor = 0;
    foreach ($servers as $s) {
        if ($s['modern'] && !$s['retired']) $floor = max($floor, (int) $s['floor']);
    }
    return $floor > 0 ? $floor : AF_SET_FLOOR_DAYS;
}

// The values of the W keys: what the desired state says (af_web_shared: value, admin, changed_at, gen), what each
// server's file says, and the value in effect - the most keeping of the servers that publish it (PLAN.md 5.6).
function af_set_shared_state(array $servers): array
{
    af_guard();
    $desired = [];
    try {
        foreach (afq_rows('SELECT name, value, admin, changed_at, gen FROM af_web_shared') as $r) {
            if (isset(AF_SET[(string) $r['name']])) $desired[(string) $r['name']] = $r;
        }
    } catch (PDOException $e) {
        if (!af_db_missing($e)) throw $e;
    }
    $out = [];
    foreach (AF_SET as $name => $meta) {
        if ($meta[4] !== 'W') continue;
        $key = explode('.', $name, 2)[1];
        $files = [];
        $effect = null;
        foreach ($servers as $id => $s) {
            if ($s['retired'] || !$s['modern']) continue;
            if (isset($s['keys'][$name])) $files[$id] = $s['keys'][$name]['value'];
            if (isset($s['effect'][$key])) {
                $v = (string) $s['effect'][$key];
                if ($effect === null || af_set_keeps($name, $v) > af_set_keeps($name, $effect)) $effect = $v;
            }
        }
        $out[$name] = ['desired' => $desired[$name] ?? null, 'files' => $files, 'effect' => $effect, 'differ' => count(array_unique($files)) > 1];
    }
    return $out;
}

// ---------------- the changes asked ----------------

// The form: values (k[Section.Key]), back to the default (d[...]), forgotten shared values (f[...]), the values the form
// showed (o[...]: with every server at once only what the admin edited is a change). PHP turns the dots of names into
// _, so the names are the keys of arrays.
function af_set_posted(): array
{
    $out = ['values' => [], 'defaults' => [], 'forget' => [], 'shown' => []];
    foreach (['k' => 'values', 'o' => 'shown'] as $field => $to) {
        foreach ((array) ($_POST[$field] ?? []) as $name => $v) {
            if (is_string($name) && isset(AF_SET[$name]) && is_string($v) && strlen($v) <= 32) $out[$to][$name] = $v;
        }
    }
    foreach (['d' => 'defaults', 'f' => 'forget'] as $field => $to) {
        foreach ((array) ($_POST[$field] ?? []) as $name => $v) {
            if (is_string($name) && isset(AF_SET[$name]) && $v === '1') $out[$to][$name] = true;
        }
    }
    return $out;
}

// The changes of S keys for each target server: [server id => [change ...]], the errors (name => text) and the
// warnings (keys of words with their arguments). A change: name, old (the value of that server), new, remove (back to
// the built-in value), line ("Section.Key=value", or "Section.Key" alone for the default).
function af_set_server_changes(array $targets, array $posted, array $shared): array
{
    $changes = [];
    $errors = [];
    $warnings = [];
    $all = count($targets) > 1;
    foreach ($targets as $id => $s) {
        $list = [];
        foreach ($s['keys'] as $name => $k) {
            if (AF_SET[$name][4] !== 'S') continue;
            if (!empty($posted['defaults'][$name])) {
                if ($k['set']) $list[] = ['name' => $name, 'old' => $k['value'], 'new' => $k['def'], 'remove' => true, 'line' => $name];
                continue;
            }
            if (!array_key_exists($name, $posted['values'])) continue;
            // every server at once: a field the admin did not touch changes nothing (the servers may differ in it)
            if ($all && array_key_exists($name, $posted['shown']) && trim($posted['values'][$name]) === trim($posted['shown'][$name])) continue;
            if (!af_set_valid($name, $posted['values'][$name], $norm, $why)) {
                $errors[$name] = t('gs_bad_value', af_set_label($name), $why);
                continue;
            }
            if ($norm !== $k['value']) $list[] = ['name' => $name, 'old' => $k['value'], 'new' => $norm, 'remove' => false, 'line' => $name . '=' . $norm];
        }
        if ($list) $changes[$id] = $list;
    }
    foreach ($changes as $id => $list) {
        foreach ($list as $c) {
            $short = explode('.', $c['name'], 2)[1];
            if ($short === 'VisitCooldownMinutes' && ((int) $c['new'] === 0 || (int) $c['new'] > 60)) $warnings['cooldown'] = ['af_set_warn_cooldown'];
            if (str_starts_with($short, 'Player') && af_set_scope_rank($c['new']) > af_set_scope_rank(AF_SET[$c['name']][3])) $warnings['players'] = ['af_set_warn_players'];
            if ($short === 'RefreshDays') {
                $geo = (int) ($shared['Geo.GeoKeepDays']['effect'] ?? 0);
                if ($geo !== 0 && $geo <= (int) $c['new']) $warnings['geo_refresh'] = ['af_set_warn_geo_refresh', $geo, (int) $c['new']];
            }
        }
    }
    return [$changes, $errors, array_values($warnings)];
}

function af_set_scope_rank(string $v): int
{
    return (int) array_search($v, AF_SET_SCOPES, true);
}

// The changes of the W keys: [change ...], errors, warnings. A key is sent when its value differs from the desired
// state, or - with no desired value yet - from the value shown ($all: "set the shared values" sends every key that has
// none). A change: name, old (the desired value, '' for none), effect (in effect now), new, forget, line, less (it keeps
// less than in effect now: the red warning and "I understand", PLAN.md 5.5).
function af_set_shared_changes(array $shared, array $posted, int $floor, bool $all, array $servers = []): array
{
    $changes = [];
    $errors = [];
    $warnings = [];
    $new = [];
    foreach ($shared as $name => $s) {
        $old = $s['desired'] !== null ? strtolower((string) $s['desired']['value']) : '';
        $effect = $s['effect'] ?? '';
        if (!empty($posted['forget'][$name])) {
            if ($old !== '') $changes[] = ['name' => $name, 'old' => $old, 'effect' => $effect, 'new' => '', 'forget' => true, 'line' => 'forget=' . $name, 'less' => false];
            continue;
        }
        if (!array_key_exists($name, $posted['values'])) continue;
        if (!af_set_valid($name, $posted['values'][$name], $norm, $why, $floor)) {
            $errors[$name] = t('gs_bad_value', af_set_label($name), $why);
            continue;
        }
        $new[$name] = $norm;
        $shown = $posted['shown'][$name] ?? ($old !== '' ? $old : $effect);
        if ($old !== '' ? $norm === $old : (!$all && $norm === trim($shown))) continue;
        $changes[] = ['name' => $name, 'old' => $old, 'effect' => $effect, 'new' => $norm, 'forget' => false, 'line' => $name . '=' . $norm,
            'less' => $effect !== '' && af_set_keeps($name, $norm) < af_set_keeps($name, $effect)];
    }
    $value = static fn(string $n): int => (int) ($new[$n] ?? $shared[$n]['effect'] ?? 0);
    $geo = $value('Geo.GeoKeepDays');
    $refresh = 0;
    foreach ($servers as $s) {
        if (isset($s['keys']['Geo.RefreshDays'])) $refresh = max($refresh, (int) $s['keys']['Geo.RefreshDays']['value']);
    }
    if ($changes) {
        if ($geo !== 0 && $refresh > 0 && $geo <= $refresh) $warnings[] = ['af_set_warn_geo_refresh', $geo, $refresh];
        if ($geo !== 0 && $value('Retention.AddressDays') !== 0 && $geo < $value('Retention.AddressDays')) $warnings[] = ['af_set_warn_geo_address', $geo, $value('Retention.AddressDays')];
        $max = $value('Retention.MaxAddresses');
        $days = $value('Retention.AddressDays');
        if ($max > 0 && ($days === 0 || $max < $days)) $warnings[] = ['af_set_hint_max_addresses', $max, $max];
    }
    return [$changes, $errors, $warnings];
}

// the review a save repeats: the lines of every server, so a value changed after the check is checked again
function af_set_digest(array $changes): string
{
    $lines = [];
    foreach ($changes as $id => $list) {
        foreach (isset($list['line']) ? [$list] : $list as $c) $lines[] = $id . ':' . $c['line'];
    }
    return hash('sha256', implode("\n", $lines));
}

// May the archive of the website keep what a shorter VisitKeepCount or VisitKeepDays cuts: the background service runs,
// the archive is on and not paused, no account failed to be written (PLAN.md 7.10)
function af_set_archive_ok(array $st): bool
{
    $arch = af_archive_status();
    return $arch['ok'] && $arch['on'] && !$arch['pauses'] && $st['beat_age'] !== null && $st['beat_age'] <= AF_BEAT_DOWN
        && (int) ($st['x']['failed']['value'] ?? 0) === 0;
}

// The website keeps visits longer than the game (PLAN.md 7.10): [the game's VisitKeepDays in effect, the archive's
// days] when the game keeps them for a limited time shorter than the archive, else null
function af_set_archive_longer(array $shared): ?array
{
    $game = (int) ($shared['Visits.VisitKeepDays']['effect'] ?? 0);
    $arch = (int) (af_archive_status()['state']['keep_visits']['value'] ?? 0);
    return $game > 0 && $arch > $game && af_archive_on() ? [$arch, $game] : null;
}

// ---------------- the requests ----------------

// the name of the admin as the library takes it: web: and letters, digits, . _ - (PLAN.md 6.1: 31 characters for a
// decision - the field of TPairVerdict.By)
function af_req_who(int $max = 31): string
{
    $name = (string) preg_replace('/[^A-Za-z0-9._-]/', '', admin_name());
    return substr('web:' . ($name !== '' ? $name : 'website'), 0, $max);
}

// the clock of the database now, as seconds (the dates of af_web_requests are its own)
function af_req_now(): int
{
    try {
        $now = (string) af_db()->query('SELECT NOW()')->fetchColumn();
        $t = strtotime($now . ' UTC');
        if ($t !== false) return $t;
    } catch (Throwable $e) {
        // SQLite of the tests: the process' clock
    }
    return time();
}

function af_req_epoch(?string $dt): ?int
{
    if ($dt === null || $dt === '') return null;
    $t = strtotime(substr($dt, 0, 19) . ' UTC');
    return $t === false ? null : $t;
}

// the open request of a server (not answered and younger than an hour; an older one the library expires), else null
function af_req_open(int $server, array $kinds = ['settings']): ?array
{
    af_guard();
    $from = gmdate('Y-m-d H:i:s', af_req_now() - AF_REQ_EXPIRE);
    return afq_row('SELECT id, kind, created_at FROM af_web_requests WHERE server_id = ? AND kind IN (' . implode(', ', array_fill(0, count($kinds), '?'))
        . ') AND applied_at IS NULL AND created_at >= ? ORDER BY id DESC LIMIT 1', array_merge([$server], $kinds, [$from]));
}

function af_req_insert(int $server, string $kind, string $payload, string $hash = '', ?string $batch = null, int $who = 64): int
{
    af_guard();
    $db = af_db();
    $db->prepare('INSERT INTO af_web_requests (server_id, kind, batch, admin, file_hash, payload) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$server, $kind, $batch, af_req_who($who), $hash, $payload]);
    return (int) $db->lastInsertId();
}

// A decision about two accounts (numbers of the database): one request for any server (server_id 0); null when one of
// them is not an account of the index or an open request about the same pair waits
function af_req_verdict(int $a, int $b, string $word): ?int
{
    af_guard();
    if ($a === $b || !isset(AF_VERDICT_WORDS[$word])) return null;
    [$a, $b] = [min($a, $b), max($a, $b)];
    if ((int) afq_val('SELECT COUNT(*) FROM afx_accounts WHERE id IN (?, ?) AND state = 0', [$a, $b]) !== 2) return null;
    $pending = af_verdict_requests(true)[$a . ':' . $b] ?? null;
    if ($pending !== null && $pending['open']) return null;
    $id = af_req_insert(0, 'verdict', 'a=' . $a . ';b=' . $b . ';verdict=' . $word, '', null, 31);
    af_verdict_requests(true);
    return $id;
}

// The newest request of a decision about each pair of the last day: "a:b" (numbers of the database, the smaller
// first) => [id, word, open, done, class, said, at]
function af_verdict_requests(bool $fresh = false): array
{
    static $memo = null;
    if ($memo !== null && !$fresh) return $memo;
    af_guard();
    $memo = [];
    $now = af_req_now();
    try {
        $rows = afq_rows("SELECT id, payload, created_at, applied_at, result FROM af_web_requests WHERE kind = 'verdict' AND created_at >= ? ORDER BY id DESC LIMIT 500",
            [gmdate('Y-m-d H:i:s', $now - 86400)]);
    } catch (PDOException $e) {
        if (!af_db_missing($e)) throw $e;
        return $memo;
    }
    foreach ($rows as $r) {
        if (!preg_match('/^a=(\d+);b=(\d+);verdict=(same|family|ignore|clear)$/D', (string) $r['payload'], $m)) continue;
        $key = min((int) $m[1], (int) $m[2]) . ':' . max((int) $m[1], (int) $m[2]);
        if (isset($memo[$key])) continue;
        $memo[$key] = ['id' => (int) $r['id'], 'word' => $m[3], 'at' => $r['applied_at']] + af_req_answer($r, $now);
    }
    return $memo;
}

// What the cell of a pair shows (PLAN.md 6.1): [verdict, badge]. The decision of the index, or the one of an answered
// request until the index takes it - not when the index decided again after that answer (in the game, /multiset: audit
// M2, AM2-04). Badges: 'wait' (open), 'asked' (shown from the request), 'refused' (not taken), 'expired' (no game server
// took it within an hour, AM2-05), '' none.
function af_verdict_shown(int $v, ?string $decided, ?array $req): array
{
    if ($req === null) return [$v, ''];
    if ($req['open']) return [$v, 'wait'];
    if ($req['state'] === 'expired') return [$v, 'expired'];
    if (!$req['done']) return [$v, 'refused'];
    $asked = AF_VERDICT_WORDS[$req['word']];
    if ($asked === $v) return [$v, ''];
    $at = af_req_epoch(is_string($req['at'] ?? null) ? $req['at'] : null);
    $then = af_req_epoch($decided);
    if ($at !== null && $then !== null && $then > $at) return [$v, ''];
    return [$asked, 'asked'];
}

// ---------------- the answers ----------------

// The state of a request: class and state of the badge, open (the page refreshes itself), done, the answer in the words
// of the page (said) and the library's own words (raw)
function af_req_answer(array $r, ?int $now = null): array
{
    $now ??= af_req_now();
    $res = (string) ($r['result'] ?? '');
    $age = $now - (int) af_req_epoch((string) $r['created_at']);
    if ($r['applied_at'] === null) {
        if ($age > AF_REQ_EXPIRE) return ['class' => 'warn', 'state' => 'expired', 'open' => false, 'done' => false, 'said' => t('af_said_expired'), 'raw' => ''];
        return ['class' => 'info', 'state' => $res === 'running' ? 'running' : 'waiting', 'open' => true, 'done' => false, 'said' => '', 'raw' => ''];
    }
    $kind = strtolower((string) strstr($res . ':', ':', true));
    $class = match ($kind) {
        'done' => 'ok',
        'refused' => str_starts_with($res, 'refused: expired') ? 'warn' : 'bad',
        'unknown' => 'warn',
        default => 'bad',
    };
    $state = $kind === 'refused' && str_starts_with($res, 'refused: expired') ? 'expired' : (in_array($kind, ['done', 'refused', 'failed', 'unknown'], true) ? $kind : 'failed');
    return ['class' => $class, 'state' => $state, 'open' => false, 'done' => $kind === 'done', 'said' => af_req_said($res), 'raw' => $res];
}

// What AntiFake answered, in the words of the page: its known sentences (source_dll/af_web.inc, af_setedit.inc) with
// their numbers; any other sentence as "AntiFake answered (in its own words)" - the page shows its words beside it.
function af_req_said(string $res): string
{
    $warning = '';
    if (($p = strpos($res, '; warning: ')) !== false) {
        $warning = ' ' . t('af_said_warning');
        $res = substr($res, 0, $p);
    }
    $rules = [
        '/^done: (\d+) setting\(s\) changed and in use/' => 'af_said_settings',
        '/^done: (\d+) shared value\(s\) set and (\d+) forgotten \(number (\d+)\)/' => 'af_said_shared',
        '/^done: #(\d+) and #(\d+) marked as (same|family|ignore)/' => 'af_said_verdict',
        '/^done: the decision about #(\d+) and #(\d+) was cleared/' => 'af_said_cleared',
        '/^done: server (\d+) is retired/' => 'af_said_retired',
        '/^refused: expired: game server (\d+) does not answer/' => 'af_said_expired_server',
        '/^refused: expired/' => 'af_said_expired',
        '/WebSettings = 0/' => 'af_said_web_off',
        '/WebVerdicts = 0/' => 'af_said_verdicts_off',
        '/settings\.ini was changed on the game server/' => 'af_said_file_changed',
        '/^refused: nothing to change/' => 'af_said_nothing',
        '/^refused: too many (?:changes|decisions): (\d+) an hour/' => 'af_said_too_many',
        '/under the floor of this server \(WebRetentionFloor = (\d+)\)/' => 'af_said_floor',
        '/is too few: 0 or at least (\d+)/' => 'af_said_few',
        '/is not a setting a website may change/' => 'af_said_not_allowed',
        '/^failed: one of the accounts is not known/' => 'af_said_no_account',
        '/^failed: the decision could not be written down/' => 'af_said_verdict_full',
        '/^refused: a server does not retire itself/' => 'af_said_self_retire',
        '/^refused: a change of settings\.ini names its game server/' => 'af_said_wrong_server',
        '/^unknown: the game server stopped/' => 'af_said_stopped',
        '/^refused: server (\d+) (?:was seen|wrote accounts) in the last (\d+) days/' => 'af_said_not_gone',
        '/^refused: server (\d+) never joined/' => 'af_said_never_joined',
        '/^failed: the copy of settings\.ini could not be written/' => 'af_said_copy_failed',
        '/^failed: settings\.ini could not be written/' => 'af_said_write_failed',
        '/^failed: this game server started without settings\.ini/' => 'af_said_no_file',
        '/^failed: settings\.ini cannot be read/' => 'af_said_no_file',
    ];
    foreach ($rules as $re => $key) {
        if (!preg_match($re, $res, $m)) continue;
        $args = array_slice($m, 1);
        if ($key === 'af_said_verdict') $args[2] = t('af_verdict_' . AF_VERDICT_WORDS[$args[2]]);
        return t($key, ...array_map(static fn($v) => is_numeric($v) ? (int) $v : $v, $args)) . $warning;
    }
    return t('af_said_other') . $warning;
}

// ---------------- the history (PLAN.md 5.8) ----------------

// The requests of settings, shared values and retirements, newest first, the rows of one batch together: [[rows of the
// batch ...], ...]
function af_set_history(int $limit = 20): array
{
    af_guard();
    try {
        $rows = afq_rows("SELECT id, server_id, kind, batch, admin, created_at, applied_at, result, changes, payload FROM af_web_requests "
            . "WHERE kind IN ('settings', 'shared', 'retire') ORDER BY id DESC LIMIT " . max(1, min(200, $limit * 4)));
    } catch (PDOException $e) {
        if (!af_db_missing($e)) throw $e;
        return [];
    }
    $groups = [];
    foreach ($rows as $r) {
        $key = $r['batch'] !== null && $r['batch'] !== '' ? 'b' . $r['batch'] : 'r' . $r['id'];
        $groups[$key][] = $r;
    }
    return array_slice(array_values($groups), 0, $limit);
}

// The servers not seen for AF_REQ_RETIRE_DAYS days that still hold back the cleanup: no row of af_web_servers newer, no
// account of the index written by them in that time (the library checks both again)
function af_set_retirable(array $servers): array
{
    af_guard();
    $out = [];
    foreach ($servers as $id => $s) {
        if ($s['retired'] || !$s['joined'] || ($s['seen_age'] !== null && $s['seen_age'] < AF_REQ_RETIRE_DAYS * 86400)) continue;
        $last = afq_val('SELECT MAX(src_updated) FROM afx_accounts WHERE src_server = ?', [$id]);
        $t = af_req_epoch($last === null ? null : (string) $last);
        if ($t !== null && af_game_now() - $t < AF_REQ_RETIRE_DAYS * 86400) continue;
        $out[$id] = $s;
    }
    return $out;
}
