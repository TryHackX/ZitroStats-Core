<?php
// 7.10.0: the background worker of AntiFake Extended (PLAN.md 3.6, 3.9). It reads the shared database of the game
// servers on one connection that only reads (zs_af_reader: af_db_*, af_web_servers) and writes the website's tables on
// another (zs_af_worker: the index afx_*, the archive afa_*, the public set zs_afpub_*, and reads five columns of
// zs_players). It never loads the website's config.php and never reads its data_dir: its own file (JSON or PHP
// returning an array, readable only by its user) comes from the environment ZS_AF_WORKER_CONFIG or --config, and the
// switches of the panel come as jobs in afx_jobs. Run it as its own user, never as root:
//   php tools/antifake-worker.php --loop --quiet --max-seconds=3600   the service (tools/zitrostats-antifake.service)
//   php tools/antifake-worker.php --once            one pass (also carries out a consent given below)
//   php tools/antifake-worker.php --rebuild         the index afx_* built anew from the source (never the archive afa_*)
//   php tools/antifake-worker.php --verify          the index and the archive compared with the source; changes nothing
//   php tools/antifake-worker.php --check-source    every record decoded and compared with its columns (TEST-14); reads only
//   php tools/antifake-worker.php --status          the state of the source, the index and the archive
//   php tools/antifake-worker.php --archive-accept [--token=T]   what waits for a consent, then the consent itself
//   php tools/antifake-worker.php --archive-reset [--token=T]    empty the archive (a new AntiFake database, or no archive)
//   php tools/antifake-worker.php --archive-import=old.json      add the visits of an older copy loaded into a throwaway
//                                                   MariaDB (old.json: host, port, name, user, pass); stop the service first
// One worker runs at a time (a lock of the database). The output names accounts by their number in the database
// (id; the game shows id - 1) and gives counts: never a name, an address, a computer or a Steam id.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "Run the AntiFake worker as its own user (soldataf on the VPS), not as root.\n");
    exit(2);
}
require dirname(__DIR__) . '/lib/antifake_index.php';

$opts = getopt('', ['config:', 'once', 'loop', 'quiet', 'max-seconds:', 'rebuild', 'verify', 'check-source', 'status', 'archive-accept',
    'archive-reset', 'token:', 'archive-import:', 'help']);
if (isset($opts['help']) || $opts === []) {
    // the comment at the top of this file, to its last line
    foreach (array_slice(file(__FILE__), 1) as $l) {
        if (strncmp($l, '//', 2) !== 0) break;
        echo preg_replace('~^// ?~', '', $l);
    }
    exit(isset($opts['help']) ? 0 : 2);
}
$quiet = isset($opts['quiet']);
$say = static function (string $line) use ($quiet): void {
    if (!$quiet) echo '[', gmdate('Y-m-d H:i:s'), ' UTC] ', $line, "\n";
};
$fail = static function (string $line, int $code = 1): void {
    fwrite(STDERR, $line . "\n");
    exit($code);
};

$file = (string) ($opts['config'] ?? getenv('ZS_AF_WORKER_CONFIG') ?: '');
if ($file === '') $fail('No settings: set ZS_AF_WORKER_CONFIG or --config to the worker\'s file (install.py web --antifake-worker or install.py antifake --antifake-worker-config writes it).', 2);
try {
    $cfg = af_read_config($file);
} catch (Throwable $e) {
    $fail('The worker\'s settings cannot be read: ' . $e->getMessage(), 2);
}

// ---- the reading connection: autocommit, read only, short waits; never a lock (SEC-03)
$reader = static function (array $c): PDO {
    $pdo = af_connect($c, 5);
    foreach (['SET SESSION TRANSACTION READ ONLY', 'SET SESSION innodb_lock_wait_timeout = 5', 'SET SESSION idle_transaction_timeout = 30',
        'SET SESSION lock_wait_timeout = 5'] as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            // an older server without one of them: the account's own limits stay
        }
    }
    return $pdo;
};

if (isset($opts['check-source'])) {
    if (!is_array($cfg['reader'] ?? null)) $fail('reader: host, port, name, user and pass are needed', 2);
    try {
        $src = $reader($cfg['reader']);
        $w = new AfWork($src, $src, $cfg);
        $r = af_index_check_source($w);
    } catch (Throwable $e) {
        $fail('check-source: ' . af_error_text($e));
    }
    af_print_check($r);
    exit($r['mismatch'] || $r['unreadable'] ? 4 : 0);
}

$problems = af_worker_config_problems($cfg);
if ($problems) $fail("The worker's settings are not complete:\n  " . implode("\n  ", $problems), 2);
try {
    $src = $reader($cfg['reader']);
    $dst = af_connect($cfg['writer'], 5);
    $dst->exec('SET SESSION innodb_lock_wait_timeout = 10');
} catch (Throwable $e) {
    $fail('The database cannot be reached: ' . af_error_text($e));
}
$w = new AfWork($src, $dst, $cfg);
$w->say = static function (string $line) use ($say): void {
    $say($line);
};
$lockName = 'zitrostats.antifake.' . substr(hash('sha256', (string) ($cfg['writer']['name'] ?? '')), 0, 16);
$lock = static function () use ($dst, $lockName): bool {
    return (int) $dst->query('SELECT GET_LOCK(' . $dst->quote($lockName) . ', 0)')->fetchColumn() === 1;
};

// ---- modes that read
if (isset($opts['status'])) {
    af_print_status($w);
    exit(0);
}
if (isset($opts['verify'])) {
    // the check works out the periods of the archive and may store them (af_archive_p): never beside the running
    // service - it gets the check as a job
    if (!$lock()) {
        afw_q($dst, 'INSERT INTO afx_jobs (kind, admin, created_at) VALUES (?, ?, NOW())', ['verify', 'cli']);
        echo "The service runs: the check is left to it as a job (System in the panel shows the result).\n";
        exit(0);
    }
    try {
        $r = af_index_verify($w);
    } catch (Throwable $e) {
        $fail('verify: ' . af_error_text($e));
    }
    echo 'accounts checked: ', $r['accounts'], "\n", 'differences: ', $r['differences'], "\n";
    if ($r['changed']) echo 'accounts written since the last pass, not compared: ', $r['changed'], "\n";
    foreach ($r['tables'] as $t => $n) echo "  $t: $n\n";
    foreach (['live', 'day_sums', 'totals'] as $k) echo "  archive $k: ", $r['archive'][$k], "\n";
    if ($r['ids']) echo 'accounts (id): ', implode(' ', $r['ids']), "\n";
    exit($r['differences'] > 0 ? 4 : 0);
}
foreach (['archive-accept' => 'accept', 'archive-reset' => 'reset'] as $opt => $kind) {
    if (!isset($opts[$opt])) continue;
    try {
        $w->xstate = [];
        $w->astate = [];
        if (isset($opts['token'])) {
            if (!af_archive_consent_store($w, $kind, (string) $opts['token'])) {
                $fail("The token no longer matches the state of the archive: run --$opt again and read what it says now.", 3);
            }
            echo "The consent is stored. The running service carries it out at its next pass (without the service: --once).\n";
            exit(0);
        }
        af_print_consent($w, $kind, $opt);
    } catch (Throwable $e) {
        $fail("$opt: " . af_error_text($e));
    }
    exit(0);
}

// ---- modes that write: one worker at a time
$have = $lock();
if (!$have && isset($opts['rebuild'])) {
    afw_q($dst, 'INSERT INTO afx_jobs (kind, admin, created_at) VALUES (?, ?, NOW())', ['rebuild', 'cli']);
    echo "The service runs: the rebuild is left to it as a job (System in the panel shows the result).\n";
    exit(0);
}
if (!$have && isset($opts['loop']) && !isset($opts['archive-import'])) {
    // another service holds the lock: wait for it a while, then let systemd start this one again
    $waited = time();
    while (!$have && time() - $waited < 600) {
        sleep(5);
        $have = $lock();
    }
    if (!$have) exit(0);
}
if (!$have) $fail('Another worker runs (the service): stop it first (systemctl stop zitrostats-antifake), or leave the work to it.', 3);
if (isset($opts['archive-import'])) {
    try {
        $old = af_connect(af_read_config((string) $opts['archive-import']), 10);
        $p = af_index_pass($w);
        $say('the index and the archive are up to date (' . $p['accounts'] . ' account(s) changed); the copy is read');
        $r = af_archive_import($w, $old);
    } catch (Throwable $e) {
        $fail('archive-import: ' . af_error_text($e));
    }
    echo 'accounts compared: ', $r['compared'], "\n", 'accounts with visits added: ', $r['accounts'], "\n", 'accounts skipped: ', $r['skipped'], "\n",
        'visits added: ', $r['visits'], "\n",
        'visits with more seconds: ', $r['raised'], "\n", 'gaps removed: ', $r['gaps_removed'], "\n", 'gaps made smaller: ', $r['gaps_changed'], "\n",
        'accounts with history cut before the archive: ', af_astate($w, 'cut_accounts'), "\n", 'complete from: ', af_astate_note($w, 'full_from') ?? '-', "\n";
    exit(0);
}
if (isset($opts['rebuild'])) {
    try {
        $r = af_index_rebuild($w);
    } catch (Throwable $e) {
        $fail('rebuild: ' . af_error_text($e));
    }
    echo 'index built anew: ', $r['accounts'], " account(s)\n";
    exit(0);
}

$loop = isset($opts['loop']) && !isset($opts['once']);
$max = max(60, (int) ($opts['max-seconds'] ?? 3600));
$started = time();
$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop): void {
        $stop = true;
    });
}
$say('AntiFake worker started (' . ($loop ? 'loop' : 'one pass') . ')');
do {
    try {
        $r = af_index_pass($w);
    } catch (Throwable $e) {
        // the database went away: systemd starts the worker again (Restart=always)
        fwrite(STDERR, '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . af_error_text($e) . "\n");
        exit(1);
    }
    if ($r['status'] !== 'ok') {
        // a single pass (--once, a timer) tells it on the error output whatever --quiet says, and ends with 3 below
        if ($loop) $say('the source cannot be read: ' . $r['status']);
        else fwrite(STDERR, '[' . gmdate('Y-m-d H:i:s') . ' UTC] the source cannot be read: ' . $r['status'] . "\n");
        if ($loop && $r['status'] === 'down') {
            // perhaps only this connection was closed: the next pass takes a new one. The worker stays up either way, so
            // the panel says that the source is down, not the worker
            try {
                $w->src = $reader($cfg['reader']);
            } catch (Throwable $e) {
                // down indeed
            }
        }
    } elseif ($r['accounts'] + $r['failed'] + $r['geo'] + $r['verdicts'] > 0 || !$loop) {
        $say(sprintf('accounts %d, failed %d, places %d, decisions %d, rows written %d', $r['accounts'], $r['failed'], $r['geo'], $r['verdicts'], $r['writes']));
    }
    if (!$loop || $stop) break;
    $wait = max(3, min(60, (int) ($w->site['index_seconds'] ?? 5)));
    for ($i = 0; $i < $wait && !$stop; $i++) sleep(1);
} while (!$stop && time() - $started < $max);
exit($loop || ($r['failed'] === 0 && $r['status'] === 'ok') ? 0 : 3);

// ---------------- output ----------------

function af_print_check(array $r): void
{
    $lines = [
        'rows of af_db_profiles' => $r['rows'], 'rows without data' => $r['no_data'], 'format' => $r['format'] ?? 'none (AntiFake before 2.2.0)',
        'unreadable records' => count($r['unreadable']), 'records whose columns differ' => count($r['mismatch']),
        'records with a warning' => $r['warnings'], 'empty accounts' => $r['empty'],
        'demo recorder accounts' => $r['technical'], '  of them with visits' => $r['technical_with_visits'],
        '  their visits, seconds in all' => $r['technical_visit_seconds'], '  their longest visit, seconds' => $r['technical_visit_max'],
        'visits of the other accounts' => $r['visits'], 'visits the archive would take' => $r['visits_archive'],
        'accounts with a full list of visits' => $r['full_list'], 'accounts with a gap before the archive (rule of 3.9)' => $r['gap_rule'],
        'accounts whose first visit is over a day after the registration' => $r['gap_distance'],
        'accounts without a visit' => $r['no_visits'], 'complete from (day)' => $r['full_from'] ?? 'every account',
        'visits with an unreadable start' => $r['bad_dates'], 'visits starting in the future' => $r['future'],
        'records with more than 200 visits' => $r['over_200'], 'largest lag of updated_at behind the newest visit, seconds' => $r['stretch_max'],
    ];
    foreach ($lines as $k => $v) echo str_pad($k, 66), ' ', $v, "\n";
    if ($r['columns']) {
        $c = [];
        foreach ($r['columns'] as $col => $n) $c[] = "$col $n";
        echo 'columns that differ: ', implode(', ', $c), "\n";
    }
    if ($r['mismatch']) echo 'differing records (id): ', implode(' ', array_slice(array_keys($r['mismatch']), 0, 200)), "\n";
    if ($r['unreadable']) echo 'unreadable records (id): ', implode(' ', array_slice($r['unreadable'], 0, 200)), "\n";
}

function af_print_status(AfWork $w): void
{
    $meta = af_source_meta($w, $why);
    echo 'source: ', $meta === null ? 'cannot be read (' . $why . ')' : 'seq ' . ($meta['seq'] ?? 0) . ', format ' . ($meta['format'] ?? 'none')
        . ', servers ' . implode(',', array_keys(af_joined($meta))), "\n";
    foreach (['afx_state' => 'index', 'afa_state' => 'archive'] as $table => $label) {
        try {
            $rows = afw_rows($w->dst, "SELECT name, value, note FROM $table ORDER BY name");
        } catch (PDOException $e) {
            echo "$label: the table $table is missing (tools/antifake.sql)\n";
            continue;
        }
        echo "$label:\n";
        foreach ($rows as $r) {
            if (in_array($r['name'], ['accept_token', 'reset_token'], true)) $r['note'] = '(a consent waits)';
            // the cursor of the places is an address: never in the output (audit AM1-08)
            if ($r['name'] === 'geo_cursor' && (string) $r['note'] !== '') $r['note'] = '(an address)';
            echo '  ', str_pad((string) $r['name'], 18), ' ', $r['value'], $r['note'] !== null && $r['note'] !== '' ? '  ' . $r['note'] : '', "\n";
        }
    }
    // the servers through the reader: the writer has no right on af_web_* (af_web_shared is the panel's alone); the
    // switches are the ones the worker applied (site_* above), it never reads the website's files
    $st = af_state_read($w->dst, $w->cfg, af_site_applied($w), [], time(), null, $w->src);
    echo 'state for the panel: ', $st['code'], "\n";
    foreach ($st['warnings'] as $warn) echo '  warning: ', implode(' ', array_map('strval', $warn)), "\n";
}

function af_print_consent(AfWork $w, string $kind, string $opt): void
{
    if ($kind === 'reset') {
        $p = af_archive_reset_preview($w);
        echo "The archive would be emptied: visits {$p['rows']['visits']}, days {$p['rows']['days']}, accounts {$p['rows']['accounts']}, "
            . "gaps {$p['rows']['gaps']}. The sums of periods stay.\n";
    } else {
        $p = af_archive_accept_preview($w);
        if (!$p['reasons'] && !$p['pending']) {
            echo "Nothing waits for a consent.\n";
            return;
        }
        foreach ($p['reasons'] as $k => $why) echo "waits: $k - $why\n";
        echo 'accounts whose rows would be removed: ', count($p['pending']), " (visits {$p['rows']['visits']}, days {$p['rows']['days']})\n";
        foreach ($p['pending'] as $id => $why) {
            if ($why !== 'held') echo "  id $id: $why\n";
        }
        foreach ($p['held'] as $id => $h) {
            echo "  id $id: held - oldest archived visit {$h['first_visit']}, registered now " . ($h['registered'] ?? '?') . "\n";
        }
        if (isset($p['reasons']['pause_retention'])) {
            echo "periods after the consent: visits {$p['periods']['visits']}, days {$p['periods']['days']}\n";
            // 7.11.0 (Q-A1): what the shorter period removes; the clean-up asks once more before it does (pause_shorten)
            $cut = af_archive_shorten_counts($w);
            if ($cut !== null) echo "the first clean-up after it removes: visits {$cut[0]} started before {$cut[2]}, days {$cut[1]} before {$cut[3]}"
                . " - when that is more than the clean-up's limit for one go, it waits for a second consent (pause_shorten) first\n";
        }
        if (isset($p['reasons']['pause_shorten'])) echo "the consent lets the clean-up remove what the shorter period leaves out (above); it cannot be undone\n";
    }
    echo "To agree: php tools/antifake-worker.php --$opt --token={$p['token']}\n";
}
