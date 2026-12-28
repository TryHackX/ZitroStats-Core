<?php
// The archive of visits and days of activity (PLAN.md 3.9, WWW-46): every visit the worker sees in the record of an
// account is kept in afa_visits before AntiFake cuts it (200 an account), for archive_visit_days, and the days an
// account played are counted from it in afa_days. AntiFake no longer has what it cut, so nothing here can be built
// again: a single visit is never deleted by inference, only three ways remove the data of an account (it became
// empty, it is a server's demo recorder, the retention), and everything that would remove more than usual, or makes
// it doubtful whether the source is still the same database, waits for a consent on the server (--archive-accept).
//
// Loaded only by the worker (through lib/antifake_index.php). Plain SQL only: the tests run it on SQLite. Every day
// is a day of the game server's wall clock (gmdate on the value of the record, never PHP's own time zone).
declare(strict_types=1);

const AFA_SCHEMA = 2;               // what af_archive_upgrade brings an older archive to
const AFA_RUNNING = 900;            // a visit whose computed end is this close to updated_at is still going on
const AFA_FUTURE = 600;             // a start later than updated_at by more: the game clock was wrong
const AFA_FINISHED_MAX = 2678400;   // 31 days: a visit known only finished never fills more of its days
const AFA_GAP1_SLACK = 600;         // the counters of an account above its visits by more than 10 minutes: it played before them
const AFA_GAP2_SLACK = 300;         // kind 2: the counters grew by more than the archive's seconds plus 5 minutes
const AFA_HOLES_ACCOUNTS = 3;       // accounts losing visits from the middle of their lists within 24 hours: pause_holes
const AFA_WINDOW = 86400;
const AFA_IDENTITY = 86400;         // registered later than the first visit by more: the number is someone else's
const AFA_QUIET_START = 600;        // no clean-up in the first 10 minutes of the service
const AFA_CLOCK_MAX = 86400;        // clocks further apart: no clean-up (pause_clock)
const AFA_CLEAN_SHARE = 0.05;       // the share of a table one clean-up may remove, more with a short period ...
const AFA_CLEAN_FLOOR = 10;         // ... but always this many rows (a small archive)
const AFA_PORTION = 1000;
const AFA_ACCOUNTS_MIN = 10;        // pause_accounts: more removed accounts within 24 hours than max(10, 2 %)
const AFA_ACCOUNTS_SHARE = 0.02;
const AFA_RECONCILE_DAYS = 35;      // the daily reconcile counts again the sums of the last 35 days, 6 weeks, 2 months

// ---------------- the state rows (afa_state) ----------------

function af_astate(AfWork $w, string $name, int $default = 0): int
{
    af_astate_load($w);
    return isset($w->astate[$name]) ? (int) $w->astate[$name]['value'] : $default;
}

function af_astate_note(AfWork $w, string $name): ?string
{
    af_astate_load($w);
    return isset($w->astate[$name]) ? $w->astate[$name]['note'] : null;
}

function af_astate_has(AfWork $w, string $name): bool
{
    af_astate_load($w);
    return isset($w->astate[$name]);
}

function af_astate_load(AfWork $w): void
{
    if ($w->astate) return;
    foreach (afw_rows($w->dst, 'SELECT name, value, note FROM afa_state') as $r) {
        $w->astate[(string) $r['name']] = ['value' => (int) $r['value'], 'note' => $r['note'] === null ? null : (string) $r['note']];
    }
    $w->astate['.'] = ['value' => 0, 'note' => null];
}

// written only when it differs (a state row is no write of data: a pass that changes nothing still writes none)
function af_astate_set(AfWork $w, string $name, int $value, ?string $note = null): void
{
    af_astate_load($w);
    $note = $note === null ? null : substr($note, 0, 255);
    $old = $w->astate[$name] ?? null;
    if ($old !== null && $old['value'] === $value && $old['note'] === $note) return;
    if ($old === null) afw_q($w->dst, 'INSERT INTO afa_state (name, value, note) VALUES (?, ?, ?)', [$name, $value, $note]);
    else afw_q($w->dst, 'UPDATE afa_state SET value = ?, note = ? WHERE name = ?', [$value, $note, $name]);
    $w->astate[$name] = ['value' => $value, 'note' => $note];
}

function af_astate_add(AfWork $w, string $name, int $delta): void
{
    if ($delta !== 0) af_astate_set($w, $name, af_astate($w, $name) + $delta, af_astate_note($w, $name));
}

function af_astate_drop(AfWork $w, string $name): void
{
    af_astate_load($w);
    if (!isset($w->astate[$name])) return;
    afw_q($w->dst, 'DELETE FROM afa_state WHERE name = ?', [$name]);
    unset($w->astate[$name]);
}

// ---------------- the journal, pauses ----------------

// an entry of the worker in afx_audit: the account's number and numbers, never a value
function af_archive_audit(AfWork $w, string $action, ?int $account, string $detail): void
{
    afw_insert($w, 'afx_audit', ['at_time' => $w->now(), 'actor_type' => 'worker', 'actor_name' => 'antifake-worker', 'action' => $action,
        'account_id' => $account, 'target_show' => '', 'target_hash' => '', 'detail' => substr($detail, 0, 400), 'network' => '']);
}

function af_archive_paused(AfWork $w, string ...$keys): bool
{
    foreach ($keys as $k) {
        if (af_astate($w, $k) === 1) return true;
    }
    return false;
}

// one reason to wait: its own key, so two at once are both kept; written to the journal when it starts
function af_archive_pause(AfWork $w, string $key, string $why): void
{
    if (af_astate($w, $key) === 1) return;
    af_astate_set($w, $key, 1, $why);
    af_archive_audit($w, 'archive_pause', null, $key . ': ' . $why);
    $w->log("archive: $key - $why");
}

// ---------------- periods, clocks, marks of the source ----------------

// The retention in effect (PLAN.md 3.9, 4.1): ['on' => new visits are archived, 'visits' => days of visits kept,
// 'days' => days of days kept] - 0 for a retention never applied. A longer period in the worker's file applies at
// once, a shorter one waits for --archive-accept (pause_retention), a value out of range keeps the last one applied
// (at the first start the default) and is reported. archive_visit_days = 0 stops new writes and keeps what there is.
function af_archive_periods(AfWork $w): array
{
    $cv = af_worker_archive_value($w->cfg, 'archive_visit_days');
    $cd = af_worker_archive_value($w->cfg, 'archive_day_days');
    $kv = af_astate($w, 'keep_visits');
    $kd = af_astate($w, 'keep_days');
    if ($cv === null || $cd === null) {
        af_astate_set($w, 'config_error', 1, 'archive_visit_days or archive_day_days out of range: the periods applied last stay');
        if ($kv === 0) {
            $kv = 365;
            $kd = 400;
            af_astate_set($w, 'keep_visits', $kv);
            af_astate_set($w, 'keep_days', $kd);
        }
        $w->periods = ['on' => true, 'visits' => $kv, 'days' => $kd];
        return $w->periods;
    }
    af_astate_set($w, 'config_error', 0);
    if ($cv === 0) {
        if (af_astate($w, 'disabled_at') === 0) af_astate_set($w, 'disabled_at', $w->now(), gmdate('Y-m-d', $w->gameNow ?? $w->now()));
        $w->periods = ['on' => false, 'visits' => $kv, 'days' => $kd];
        return $w->periods;
    }
    if (af_astate($w, 'disabled_at') !== 0) af_astate_drop($w, 'disabled_at');
    if ($kv === 0 || ($cv >= $kv && $cd >= $kd)) {
        af_astate_set($w, 'keep_visits', $cv);
        af_astate_set($w, 'keep_days', $cd);
        if (af_astate($w, 'pause_retention') === 1) af_astate_set($w, 'pause_retention', 0);
        $kv = $cv;
        $kd = $cd;
    } else {
        af_archive_pause($w, 'pause_retention', "visits $kv -> $cv days, days $kd -> $cd days");
    }
    $w->periods = ['on' => true, 'visits' => $kv, 'days' => $kd];
    return $w->periods;
}

function af_archive_p(AfWork $w): array
{
    return $w->periods ?? af_archive_periods($w);
}

// the two numbers the page "Privacy" says (zs_afpub_state arch_days, day_days): the archive's periods while it works
// or still holds visits, else none
function af_archive_public_days(AfWork $w): array
{
    $p = af_archive_p($w);
    if ($p['visits'] <= 0) return [0, 0];
    if (!$p['on'] && !afw_val($w->dst, 'SELECT 1 FROM afa_visits LIMIT 1')) return [0, 0];
    return [$p['visits'], $p['days']];
}

// the game clock now (the database's clock and the offset measured from fresh rows of the source)
function af_archive_now(AfWork $w): int
{
    if ($w->gameNow === null) {
        [$now] = $w->dbNow();
        $w->gameNow = (int) af_unix($now) + af_astate($w, 'clock_offset');
    }
    return $w->gameNow;
}

function af_archive_today(AfWork $w): string
{
    return gmdate('Y-m-d', af_archive_now($w));
}

// midnight of the first day the archive keeps for $days days: what starts before it is too old
function af_archive_bound(AfWork $w, int $days): int
{
    $today = af_archive_now($w);
    return $today - $today % 86400 - $days * 86400;
}

// the visits older than this are not archived (null: nothing is too old - the clock is doubtful or nothing applied)
function af_archive_too_old(AfWork $w): ?int
{
    $p = af_archive_p($w);
    if ($p['visits'] <= 0 || af_astate($w, 'pause_clock') === 1) return null;
    return af_archive_bound($w, $p['visits']);
}

// The marks of the source at the start of a pass: seq or next_profile lower than seen before, or a server that joined
// again (joined_<id> is written at every join), stop the archive until the owner accepts (pause_source). The marks
// are remembered only while nothing waits.
function af_archive_marks(AfWork $w, array $meta): void
{
    $w->astate = [];
    $w->gameNow = null;
    $w->periods = null;
    $schema = af_astate($w, 'schema');
    if ($schema === 0) af_astate_set($w, 'schema', AFA_SCHEMA);
    elseif ($schema < AFA_SCHEMA) af_archive_upgrade($w);
    af_archive_now($w);
    af_archive_periods($w);
    $seq = (int) ($meta['seq'] ?? 0);
    $next = (int) ($meta['next_profile'] ?? 0);
    $joined = af_joined($meta);
    $retired = af_retired($meta);
    if (!af_astate_has($w, 'src_seq')) {
        af_archive_store_marks($w, $seq, $next, $joined);
        return;
    }
    $why = [];
    if ($seq < af_astate($w, 'src_seq')) $why[] = 'seq went back from ' . af_astate($w, 'src_seq') . " to $seq";
    if ($next < af_astate($w, 'src_next')) $why[] = 'next_profile went back from ' . af_astate($w, 'src_next') . " to $next";
    foreach (af_archive_marks_joined($w) as $id => $v) {
        if (!isset($joined[$id])) {
            if (!in_array($id, $retired, true)) $why[] = "server $id is no longer in the database";
        } elseif ((int) $joined[$id] !== $v) {
            $why[] = "server $id joined the database anew";
        }
    }
    if ($why) {
        af_archive_pause($w, 'pause_source', implode('; ', $why));
        return;
    }
    if (!af_archive_paused($w, 'pause_source')) af_archive_store_marks($w, $seq, $next, $joined);
}

// An archive of an earlier version, brought to this one once, from the tables alone: the furthest limit of the clean-up
// is remembered on its own (visits_gone_upto), before a consent can drop clean_upto, and the first days are looked at
// again (af_archive_first_flag). The sums follow with af_totals_refresh.
function af_archive_upgrade(AfWork $w): void
{
    $w->dst->beginTransaction();
    try {
        $upto = af_astate($w, 'clean_upto');
        if ($upto > af_astate($w, 'visits_gone_upto')) af_astate_set($w, 'visits_gone_upto', $upto, gmdate('Y-m-d', $upto));
        $rows = afw_rows($w->dst, 'SELECT d.account_id, x.registered FROM afa_days d JOIN afx_accounts x ON x.id = d.account_id WHERE d.is_first = 1 AND x.registered < d.day');
        foreach ($rows as $r) af_archive_first_flag($w, (int) $r['account_id'], af_unix((string) $r['registered']));
        af_astate_set($w, 'schema', AFA_SCHEMA);
        $w->dst->commit();
    } catch (Throwable $e) {
        $w->dst->rollBack();
        $w->astate = [];
        $w->staleMarked = [];
        throw $e;
    }
}

function af_archive_marks_joined(AfWork $w): array
{
    $out = [];
    foreach (explode(',', (string) af_astate_note($w, 'src_joined')) as $pair) {
        if (preg_match('/^(\d+):(-?\d+)$/D', $pair, $m)) $out[(int) $m[1]] = (int) $m[2];
    }
    return $out;
}

function af_archive_store_marks(AfWork $w, int $seq, int $next, array $joined): void
{
    $pairs = [];
    foreach ($joined as $id => $v) $pairs[] = $id . ':' . (int) $v;
    af_astate_set($w, 'src_seq', $seq);
    af_astate_set($w, 'src_next', $next);
    af_astate_set($w, 'src_joined', count($pairs), implode(',', $pairs));
}

// clock_offset: the game clock (updated_at of a row the game wrote moments ago) minus NOW() of the database; measured
// only on a row of the newest exchange while the worker runs without a break, written when it moved by a minute. The
// newest exchange must be newer than the one the previous pass saw (src_seq of the index, written at the end of a
// pass): a rebuild or a source that went back reads old rows again, and the age of such a row is no offset of the
// clocks (audit AM1-03, P-3)
function af_archive_clock(AfWork $w, array $row, int $top): void
{
    if (!$w->fresh || (int) $row['seq'] !== $top || $top <= af_xstate($w, 'src_seq', 0)) return;
    $game = af_unix((string) $row['updated_at']);
    if ($game === null) return;
    [$now] = $w->dbNow();
    $offset = $game - (int) af_unix($now);
    if (!af_astate_has($w, 'clock_offset') || abs($offset - af_astate($w, 'clock_offset')) >= 60) {
        af_astate_set($w, 'clock_offset', $offset);
        $w->gameNow = (int) af_unix($now) + $offset;
    }
}

// the limits of the visit lists the servers that are not retired published (VisitKeepCount, VisitKeepDays): the
// largest, since a record holds what the server that keeps most wrote - a list at a smaller limit is not yet proof of
// a cut. 0 as AntiFake reads it: VisitKeepCount 0 = the most a record holds, VisitKeepDays 0 = no age limit (days 0
// here). Nothing published: the ones in production.
function af_visit_limits(AfWork $w): array
{
    $count = 0;
    $days = 0;
    $any = $anyDays = false;
    $noAge = false;
    foreach (af_live_servers($w) as $s) {
        $set = af_settings_values($s['settings'] ?? null);
        if (isset($set['VisitKeepCount'])) {
            $any = true;
            $n = (int) $set['VisitKeepCount'];
            $count = max($count, $n <= 0 ? AF_MAX_VISITS : $n);
        }
        if (isset($set['VisitKeepDays'])) {
            $anyDays = true;
            if ((int) $set['VisitKeepDays'] <= 0) $noAge = true;
            else $days = max($days, (int) $set['VisitKeepDays']);
        }
    }
    return ['count' => $any ? min($count, AF_MAX_VISITS) : AF_MAX_VISITS, 'days' => $noAge ? 0 : ($anyDays ? $days : 365)];
}

// ---------------- one account ----------------

// The readable visits of a record, the ones with one key folded into one (seconds added, flags and servers OR-ed):
// key "<unix start>\0<address>" => visit; $bad and $future counted on the way
function af_archive_visits(array $rec, int $cp, ?int $updated, int &$bad = 0, int &$future = 0): array
{
    $out = [];
    $bad = 0;
    $future = 0;
    foreach ($rec['visits'] as $v) {
        $t = af_dt_unix((float) $v['started']);
        if ($t === null) {
            $bad++;
            continue;
        }
        if ($updated !== null && $t > $updated + AFA_FUTURE) $future++;
        $addr = af_raw_text($v['ip'], 46);
        $k = $t . "\0" . $addr;
        $sec = max(0, (int) $v['seconds']);
        if (isset($out[$k])) {
            $out[$k]['seconds'] += $sec;
            $out[$k]['flags'] |= (int) $v['flags'];
            $out[$k]['servers'] |= (int) $v['servers'];
            continue;
        }
        $out[$k] = ['started' => $t, 'address' => $addr, 'seconds' => $sec, 'name' => af_shown(af_db_text($v['name'], $cp, 64)),
            'computer' => af_db_text($v['hwid'], $cp, 32), 'country' => af_raw_text($v['country'], 4),
            'confidence' => (int) $v['confidence'], 'flags' => (int) $v['flags'], 'servers' => (int) $v['servers']];
    }
    return $out;
}

// Kind 1 (history cut before the archive began), PLAN.md 3.9: the list reached its limit (200, the known limit, or
// backfill_old_limit visits before backfill_limit_at), or the account is younger than VisitKeepDays and its time
// counters exceed its visits by more than 10 minutes. From the day of registration to the day before the oldest
// visit, with the seconds missing. No readable visit: no gap.
function af_archive_gap_first(array $rec, array $visits, int $now, array $limits, array $cfg): ?array
{
    if (!$visits) return null;
    $oldest = min(array_column($visits, 'started'));
    $sum = array_sum(array_column($visits, 'seconds'));
    $total = (int) $rec['head']['time_played'] + (int) $rec['head']['time_spectator'];
    $registered = af_dt_unix((float) $rec['head']['register_time']);
    $full = count($rec['visits']) >= $limits['count'];
    $old = (int) ($cfg['backfill_old_limit'] ?? 0);
    $at = af_unix(strlen((string) ($cfg['backfill_limit_at'] ?? '')) === 16 ? $cfg['backfill_limit_at'] . ':00' : (string) ($cfg['backfill_limit_at'] ?? ''));
    if (!$full && $old > 0 && $at !== null) {
        $before = 0;
        foreach ($visits as $v) {
            if ($v['started'] < $at) $before++;
        }
        $full = $before >= $old;
    }
    // days 0: no visit ages out, so every account is young enough for its time to show a gap
    $young = $registered !== null && ($limits['days'] <= 0 || $registered > $now - $limits['days'] * 86400);
    if (!$full && !($young && $total - $sum > AFA_GAP1_SLACK)) return null;
    $from = $registered === null ? $oldest : min($registered, $oldest);
    $fromDay = gmdate('Y-m-d', $from);
    $toDay = gmdate('Y-m-d', $oldest - $oldest % 86400 - 86400);
    if ($toDay < $fromDay) $toDay = $fromDay;
    return ['from_day' => $fromDay, 'to_day' => $toDay, 'seconds' => max(0, $total - $sum), 'full' => $full];
}

// a segment [a, b) of the game clock as day => seconds, split at every midnight
function af_days_split(int $a, int $b): array
{
    $out = [];
    if ($b <= $a) return $out;
    for ($day = $a - $a % 86400; $day < $b; $day += 86400) {
        $part = min($b, $day + 86400) - max($a, $day);
        if ($part > 0) $out[gmdate('Y-m-d', $day)] = $part;
    }
    return $out;
}

// The archive of one account (in the transaction of the account, PLAN.md 3.9 "Zapis"): the full list of the record,
// only the differences written; days counted from the growth of the seconds; trimmed rows live = 0; rows gone from
// the middle of the list live = 0 and counted as holes; the identity of the number checked first.
function af_archive_account(AfWork $w, int $id, array $rec, array $row, bool $resume = false): void
{
    $p = af_archive_p($w);
    if (!$p['on']) return;
    $acc = afw_row($w->dst, 'SELECT * FROM afa_accounts WHERE account_id = ?', [$id]);
    if ($acc !== null && (int) $acc['hold'] === 1) return;
    $registered = af_dt_unix((float) $rec['head']['register_time']);
    if ($acc !== null && $acc['first_visit'] !== null && $registered !== null && $registered > af_unix((string) $acc['first_visit']) + AFA_IDENTITY) {
        // the number looks given to someone else (a database restored with next_profile back): nothing is written,
        // removed or shown under it until the owner accepts
        afw_exec($w, 'UPDATE afa_accounts SET hold = 1 WHERE account_id = ?', [$id]);
        $w->log("archive: account id $id looks given anew (registered after its first archived visit): held");
        return;
    }
    if (af_archive_paused($w, 'pause_source', 'pause_holes')) return;
    [$now] = $w->dbNow();
    $updated = af_unix((string) $row['updated_at']);
    $cp = af_codepage_of($w, (int) $row['updated_by']);
    $bad = 0;
    $future = 0;
    $all = af_archive_visits($rec, $cp, $updated, $bad, $future);
    $limit = af_archive_too_old($w);
    $oldest = $all ? min(array_column($all, 'started')) : null;
    $have = [];
    if ($oldest !== null) {
        foreach (afw_rows($w->dst, 'SELECT * FROM afa_visits WHERE account_id = ? AND started >= ?', [$id, gmdate('Y-m-d H:i:s', $oldest)]) as $r) {
            $have[af_unix((string) $r['started']) . "\0" . $r['address']] = $r;
        }
    }
    $changes = [];
    $grown = 0;
    $holes = 0;
    $first = null;
    $counted = null;
    foreach ($all as $k => $v) {
        if ($limit !== null && $v['started'] < $limit) continue;
        if ($registered === null || $v['started'] >= $registered - AFA_IDENTITY) $first = $first === null ? $v['started'] : min($first, $v['started']);
        $end = $v['started'] + $v['seconds'];
        $old = $have[$k] ?? null;
        if ($old === null) {
            $running = $updated !== null && abs($updated - $end) <= AFA_RUNNING;
            afw_insert($w, 'afa_visits', ['account_id' => $id, 'started' => gmdate('Y-m-d H:i:s', $v['started']), 'address' => $v['address'],
                'seconds' => $v['seconds'], 'name' => $v['name'], 'computer' => $v['computer'], 'country' => $v['country'],
                'confidence' => $v['confidence'], 'flags' => $v['flags'], 'servers' => $v['servers'], 'live' => 1, 'first_seen' => $now,
                'last_seen' => $running ? (string) $row['updated_at'] : null]);
            if (af_archive_counted($w, $id, $v['started'], $counted)) continue;
            $len = $running ? $v['seconds'] : min($v['seconds'], AFA_FINISHED_MAX);
            $changes[] = ['parts' => af_days_split($v['started'], $v['started'] + $len), 'start' => gmdate('Y-m-d', $v['started']),
                'servers' => $v['servers'], 'adjusted' => 0];
            $grown += $v['seconds'];
            continue;
        }
        $set = [];
        if ((string) $old['country'] !== $v['country']) $set['country'] = $v['country'];
        if ((int) $old['confidence'] !== $v['confidence']) $set['confidence'] = $v['confidence'];
        if ((int) $old['flags'] !== $v['flags']) $set['flags'] = $v['flags'];
        if ((int) $old['live'] !== 1) $set['live'] = 1;
        $mask = (int) $old['servers'] | $v['servers'];
        if ($mask !== (int) $old['servers']) $set['servers'] = $mask;
        $was = (int) $old['seconds'];
        if ($v['seconds'] > $was) {
            $growth = $v['seconds'] - $was;
            $set['seconds'] = $v['seconds'];
            $set['last_seen'] = (string) $row['updated_at'];
            if ($updated !== null && $end < $updated - AFA_RUNNING) {
                // stretched: AntiFake extends the visit while its computed end lags behind the clock (VisitCooldownMinutes
                // 0 or long) - the growth goes to the day it was seen
                $changes[] = ['parts' => af_days_split($updated - $growth, $updated), 'start' => null, 'servers' => $mask, 'adjusted' => 1];
                af_astate_add($w, 'stretched', 1);
            } else {
                $changes[] = ['parts' => af_days_split($v['started'] + $was, $end), 'start' => null, 'servers' => $mask, 'adjusted' => 0];
            }
            $grown += $growth;
        } elseif ($mask !== (int) $old['servers']) {
            $changes[] = ['parts' => [gmdate('Y-m-d', $v['started']) => 0], 'start' => null, 'servers' => $mask, 'adjusted' => 0];
        }
        if ($set) afw_update($w, 'afa_visits', $set, ['account_id' => $id, 'started' => $old['started'], 'address' => $old['address']]);
    }
    // gone from the list: older than the oldest visit of the record - trimmed (one statement over the key's range);
    // younger - a hole (AntiFake never takes a visit from the middle of a list): kept with live = 0, counted
    if ($oldest === null) {
        afw_exec($w, 'UPDATE afa_visits SET live = 0 WHERE account_id = ? AND live = 1', [$id]);
    } else {
        afw_exec($w, 'UPDATE afa_visits SET live = 0 WHERE account_id = ? AND live = 1 AND started < ?', [$id, gmdate('Y-m-d H:i:s', $oldest)]);
        foreach ($have as $k => $r) {
            if (isset($all[$k]) || (int) $r['live'] !== 1) continue;
            afw_exec($w, 'UPDATE afa_visits SET live = 0 WHERE account_id = ? AND started = ? AND address = ?', [$id, $r['started'], $r['address']]);
            $holes++;
        }
    }
    if ($holes && !$resume) af_archive_hole($w, $id, $holes);
    $days = $changes ? af_days_account($w, $id, $changes) : [];
    // the account's own row: first visit (only down), time counters, gaps
    $total = (int) $rec['head']['time_played'] + (int) $rec['head']['time_spectator'];
    if ($acc === null) {
        afw_insert($w, 'afa_accounts', ['account_id' => $id, 'first_visit' => $first === null ? null : gmdate('Y-m-d H:i:s', $first),
            'time_total' => $total, 'hold' => 0, 'bad_visits' => min(65535, $bad), 'future_visits' => min(65535, $future),
            'src_seq' => (int) $row['seq'], 'checked_at' => $now]);
        $gap = af_archive_gap_first($rec, $all, $updated ?? af_archive_now($w), af_visit_limits($w), $w->cfg);
        if ($gap !== null) {
            afw_insert($w, 'afa_gaps', ['account_id' => $id, 'kind' => 1, 'from_day' => $gap['from_day'], 'to_day' => $gap['to_day'],
                'seconds' => $gap['seconds'], 'found_at' => $now]);
            $days[] = '';
        }
    } else {
        $set = [];
        $fv = $acc['first_visit'] === null ? null : af_unix((string) $acc['first_visit']);
        if ($first !== null && ($fv === null || $first < $fv)) $set['first_visit'] = gmdate('Y-m-d H:i:s', $first);
        if ((int) $acc['time_total'] !== $total) $set['time_total'] = $total;
        if ((int) $acc['bad_visits'] !== min(65535, $bad)) $set['bad_visits'] = min(65535, $bad);
        if ((int) $acc['future_visits'] !== min(65535, $future)) $set['future_visits'] = min(65535, $future);
        if ((int) $acc['src_seq'] !== (int) $row['seq']) $set['src_seq'] = (int) $row['seq'];
        if ($set) {
            $set['checked_at'] = $now;
            afw_update($w, 'afa_accounts', $set, ['account_id' => $id]);
        }
        $missing = $total - (int) $acc['time_total'] - $grown;
        if (!$resume && $missing > AFA_GAP2_SLACK) {
            $from = gmdate('Y-m-d', (int) af_unix((string) $acc['checked_at']) + af_astate($w, 'clock_offset'));
            $to = gmdate('Y-m-d', $updated ?? af_archive_now($w));
            if ($to < $from) $to = $from;
            af_archive_gap_two($w, $id, $from, $to, $missing, $now);
            $days[] = '';
        }
    }
    if ($days) af_archive_first_flag($w, $id, $registered);
}

// Was a visit that comes into the archive counted in its day before? The clean-up removes visits earlier than their days,
// and a visit still on the list of AntiFake (or in a copy) comes back when the period grows or while the clock is
// doubtful: its day stands with it and must not grow again. $days: the days of the account that hold visits, read once.
function af_archive_counted(AfWork $w, int $id, int $started, ?array &$days): bool
{
    $gone = af_astate($w, 'visits_gone_upto');
    if ($started >= $gone) return false;
    if ($days === null) {
        $days = [];
        foreach (afw_rows($w->dst, 'SELECT day FROM afa_days WHERE account_id = ? AND visits > 0 AND day < ?', [$id, gmdate('Y-m-d', $gone)]) as $r) $days[(string) $r['day']] = true;
    }
    return isset($days[gmdate('Y-m-d', $started)]);
}

// kind 2: a gap after a break of the worker; one row a day it starts, the seconds added up
function af_archive_gap_two(AfWork $w, int $id, string $from, string $to, int $seconds, string $now): void
{
    $old = afw_row($w->dst, 'SELECT to_day, seconds FROM afa_gaps WHERE account_id = ? AND kind = 2 AND from_day = ?', [$id, $from]);
    if ($old === null) {
        afw_insert($w, 'afa_gaps', ['account_id' => $id, 'kind' => 2, 'from_day' => $from, 'to_day' => $to, 'seconds' => $seconds, 'found_at' => $now]);
    } else {
        afw_update($w, 'afa_gaps', ['to_day' => max((string) $old['to_day'], $to), 'seconds' => (int) $old['seconds'] + $seconds, 'found_at' => $now],
            ['account_id' => $id, 'kind' => 2, 'from_day' => $from]);
    }
    $w->log("archive: account id $id has a gap of $seconds s ($from to $to) - visits made and cut while the worker did not run");
}

// visits gone from the middle of a list: counted, and 3 or more accounts within 24 hours stop the archive
function af_archive_hole(AfWork $w, int $id, int $rows): void
{
    af_astate_add($w, 'holes', $rows);
    $now = $w->now();
    $seen = [];
    foreach (explode(',', (string) af_astate_note($w, 'holes_recent')) as $e) {
        if (preg_match('/^(\d+)@(\d+)$/D', $e, $m) && $now - (int) $m[2] < AFA_WINDOW) $seen[(int) $m[1]] = (int) $m[2];
    }
    $seen[$id] = $now;
    arsort($seen);
    $seen = array_slice($seen, 0, 12, true);
    $note = [];
    foreach ($seen as $a => $t) $note[] = $a . '@' . $t;
    af_astate_set($w, 'holes_recent', count($seen), implode(',', $note));
    $w->log("archive: account id $id lost $rows visit(s) from the middle of its list in AntiFake - kept with live = 0");
    if (count($seen) >= AFA_HOLES_ACCOUNTS) {
        af_archive_pause($w, 'pause_holes', count($seen) . ' accounts lost visits from the middle of their lists within 24 hours');
    }
}

// The days of an account from the growth of its visits, in one go (PLAN.md 3.9 "Dni"): day => seconds added, visits
// started (only when a visit is inserted), the mask of servers OR-ed, adjusted. Returns the days changed.
function af_days_account(AfWork $w, int $id, array $changes): array
{
    $acc = [];
    foreach ($changes as $c) {
        foreach ($c['parts'] as $day => $sec) {
            if (!isset($acc[$day])) $acc[$day] = ['seconds' => 0, 'visits' => 0, 'servers' => 0, 'adjusted' => 0];
            $acc[$day]['seconds'] += $sec;
            $acc[$day]['servers'] |= $c['servers'];
            $acc[$day]['adjusted'] |= $c['adjusted'];
        }
        if ($c['start'] !== null) {
            if (!isset($acc[$c['start']])) $acc[$c['start']] = ['seconds' => 0, 'visits' => 0, 'servers' => 0, 'adjusted' => 0];
            $acc[$c['start']]['visits']++;
            $acc[$c['start']]['servers'] |= $c['servers'];
        }
    }
    ksort($acc);
    $changed = [];
    foreach ($acc as $day => $d) {
        $old = afw_row($w->dst, 'SELECT seconds, visits, servers, adjusted FROM afa_days WHERE account_id = ? AND day = ?', [$id, $day]);
        if ($old === null) {
            if ($d['seconds'] === 0 && $d['visits'] === 0) continue;
            afw_insert($w, 'afa_days', ['account_id' => $id, 'day' => $day, 'seconds' => min(2147483647, $d['seconds']), 'visits' => min(65535, $d['visits']),
                'servers' => $d['servers'], 'is_first' => 0, 'adjusted' => $d['adjusted']]);
        } else {
            $set = [];
            if ($d['seconds'] > 0) $set['seconds'] = min(2147483647, (int) $old['seconds'] + $d['seconds']);
            if ($d['visits'] > 0) $set['visits'] = min(65535, (int) $old['visits'] + $d['visits']);
            if (((int) $old['servers'] | $d['servers']) !== (int) $old['servers']) $set['servers'] = (int) $old['servers'] | $d['servers'];
            if ($d['adjusted'] && (int) $old['adjusted'] === 0) $set['adjusted'] = 1;
            if (!$set) continue;
            afw_update($w, 'afa_days', $set, ['account_id' => $id, 'day' => $day]);
        }
        $changed[] = $day;
        af_totals_mark($w, $day);
    }
    return $changed;
}

// is_first sits exactly on the earliest day of the account - and only when the account was new on it: not with a gap of
// kind 1, and not when it was registered more than a day earlier and its counters ($registered, time_total) hold more
// than its stored visits - a player back after a long break, or one whose first days are past the period. An account
// registered long ago that never played is new with its first visit. A flag that moves marks both periods.
function af_archive_first_flag(AfWork $w, int $id, ?int $registered): void
{
    $earliest = afw_val($w->dst, 'SELECT MIN(day) FROM afa_days WHERE account_id = ?', [$id]);
    $want = $earliest === null || afw_val($w->dst, 'SELECT 1 FROM afa_gaps WHERE account_id = ? AND kind = 1', [$id]) !== null ? null : (string) $earliest;
    if ($want !== null && $registered !== null && $registered < (int) af_unix($want . ' 00:00:00') - 86400) {
        $before = (int) afw_val($w->dst, 'SELECT time_total FROM afa_accounts WHERE account_id = ?', [$id])
            - (int) afw_val($w->dst, 'SELECT SUM(seconds) FROM afa_visits WHERE account_id = ?', [$id]);
        if ($before > AFA_GAP1_SLACK) $want = null;
    }
    $flagged = array_map('strval', array_column(afw_rows($w->dst, 'SELECT day FROM afa_days WHERE account_id = ? AND is_first = 1', [$id]), 'day'));
    foreach ($flagged as $day) {
        if ($day === $want) continue;
        afw_exec($w, 'UPDATE afa_days SET is_first = 0 WHERE account_id = ? AND day = ?', [$id, $day]);
        af_totals_mark($w, $day);
    }
    if ($want !== null && !in_array($want, $flagged, true)) {
        afw_exec($w, 'UPDATE afa_days SET is_first = 1 WHERE account_id = ? AND day = ?', [$id, $want]);
        af_totals_mark($w, $want);
    }
}

// ---------------- sums of periods ----------------
// (the first and the last day of a period: af_period_first, af_period_last in lib/antifake_codec.php)

// the day, its week and its month to be counted again (stale)
function af_totals_mark(AfWork $w, string $day): void
{
    foreach ([1, 2, 3] as $kind) {
        $first = af_period_first($kind, $day);
        $key = $kind . ':' . $first;
        if (isset($w->staleMarked[$key])) continue;
        $old = afw_val($w->dst, 'SELECT stale FROM afa_totals WHERE kind = ? AND first_day = ?', [$kind, $first]);
        if ($old === null) {
            [$now] = $w->dbNow();
            afw_insert($w, 'afa_totals', ['kind' => $kind, 'first_day' => $first, 'accounts' => 0, 'new_accounts' => 0, 'visits' => 0,
                'seconds' => 0, 'stale' => 1, 'updated_at' => $now]);
        } elseif ((int) $old === 0) {
            afw_exec($w, 'UPDATE afa_totals SET stale = 1 WHERE kind = ? AND first_day = ?', [$kind, $first]);
        }
        $w->staleMarked[$key] = true;
    }
}

// The marked periods counted again from afa_days (PLAN.md 3.9 "Sumy okresów"); a period whose first day is older
// than the days kept is no longer counted (its numbers stay); a period with no account is removed.
function af_totals_refresh(AfWork $w): int
{
    $p = af_archive_p($w);
    $bound = $p['days'] > 0 ? gmdate('Y-m-d', af_archive_bound($w, $p['days'])) : '0000-00-00';
    $n = 0;
    foreach (afw_rows($w->dst, 'SELECT kind, first_day FROM afa_totals WHERE stale = 1 ORDER BY kind, first_day') as $t) {
        $kind = (int) $t['kind'];
        $first = (string) $t['first_day'];
        if ($first < $bound) {
            afw_exec($w, 'UPDATE afa_totals SET stale = 0 WHERE kind = ? AND first_day = ?', [$kind, $first]);
            continue;
        }
        $r = afw_row($w->dst, 'SELECT COUNT(DISTINCT account_id) AS accounts, SUM(is_first) AS new_accounts, SUM(visits) AS visits, '
            . 'SUM(seconds) AS seconds FROM afa_days WHERE day >= ? AND day <= ?', [$first, af_period_last($kind, $first)]);
        if ((int) $r['accounts'] === 0) {
            afw_exec($w, 'DELETE FROM afa_totals WHERE kind = ? AND first_day = ?', [$kind, $first]);
        } else {
            [$now] = $w->dbNow();
            afw_exec($w, 'UPDATE afa_totals SET accounts = ?, new_accounts = ?, visits = ?, seconds = ?, stale = 0, updated_at = ? WHERE kind = ? AND first_day = ?',
                [(int) $r['accounts'], (int) $r['new_accounts'], (int) $r['visits'], (int) $r['seconds'], $now, $kind, $first]);
        }
        $n++;
    }
    $w->staleMarked = [];
    return $n;
}

// ---------------- removals ----------------

// an account that became empty or a demo recorder: its archive goes, through af_archive_removals after the pass
function af_archive_forget(AfWork $w, int $id, string $why): void
{
    if (afw_val($w->dst, 'SELECT 1 FROM afa_accounts WHERE account_id = ?', [$id]) !== null
        || afw_val($w->dst, 'SELECT 1 FROM afa_visits WHERE account_id = ? LIMIT 1', [$id]) !== null) {
        $w->forget[$id] = $why;
    }
}

// The accounts whose archive is to go: empty or demo recorders in the index, missing in the source ($missing, from
// the daily reconcile), and on accept the held ones. id => why.
function af_archive_pending(AfWork $w, array $missing = []): array
{
    $out = [];
    foreach (afw_rows($w->dst, 'SELECT a.account_id, x.state FROM afa_accounts a JOIN afx_accounts x ON x.id = a.account_id WHERE x.state IN (1, 4)') as $r) {
        $out[(int) $r['account_id']] = (int) $r['state'] === 1 ? 'empty' : 'technical';
    }
    foreach ($w->forget as $id => $why) $out[$id] = $why;
    foreach ($missing as $id) $out[(int) $id] = 'not in the source';
    // a held number is someone else's now: its rows wait for the owner's consent, whatever its account does
    foreach (afw_rows($w->dst, 'SELECT account_id FROM afa_accounts WHERE hold = 1') as $r) unset($out[(int) $r['account_id']]);
    ksort($out);
    return $out;
}

// The removals of a pass or of the reconcile, through the guard (PLAN.md 3.9 "Bezpiecznik"): nothing while the source
// is doubtful (pause_source, pause_holes); more accounts within 24 hours than max(10, 2 %) stop them (pause_accounts);
// a single account (one forgotten account) passes even then.
function af_archive_removals(AfWork $w, array $missing = []): int
{
    $pending = af_archive_pending($w, $missing);
    $w->forget = [];
    if (!$pending) return 0;
    if (af_archive_paused($w, 'pause_source', 'pause_holes')) {
        $w->log('archive: ' . count($pending) . ' account(s) to remove wait: the source is doubtful');
        return 0;
    }
    $n = count($pending);
    $total = (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_accounts');
    $limit = max(AFA_ACCOUNTS_MIN, (int) ceil($total * AFA_ACCOUNTS_SHARE));
    $since = max($w->now() - AFA_WINDOW, af_astate($w, 'accounts_window'));
    $recent = (int) afw_val($w->dst, "SELECT COUNT(*) FROM afx_audit WHERE action = 'archive_remove' AND at_time >= ?", [$since]);
    if ($recent + $n > $limit) af_archive_pause($w, 'pause_accounts', "$n account(s) to remove, $recent removed within 24 hours, limit $limit");
    if ($n > 1 && af_archive_paused($w, 'pause_accounts')) return 0;
    $done = 0;
    foreach ($pending as $id => $why) $done += af_archive_remove_account($w, $id, $why) ? 1 : 0;
    return $done;
}

// every row of one account out of the archive, in a transaction of its own; the journal says it when there was data
function af_archive_remove_account(AfWork $w, int $id, string $why): bool
{
    $own = !$w->dst->inTransaction();
    if ($own) $w->dst->beginTransaction();
    try {
        $days = array_map('strval', array_column(afw_rows($w->dst, 'SELECT day FROM afa_days WHERE account_id = ?', [$id]), 'day'));
        $nv = afw_exec($w, 'DELETE FROM afa_visits WHERE account_id = ?', [$id]);
        $nd = afw_exec($w, 'DELETE FROM afa_days WHERE account_id = ?', [$id]);
        $ng = afw_exec($w, 'DELETE FROM afa_gaps WHERE account_id = ?', [$id]);
        afw_exec($w, 'DELETE FROM afa_accounts WHERE account_id = ?', [$id]);
        foreach ($days as $day) af_totals_mark($w, $day);
        $any = $nv + $nd + $ng > 0;
        if ($any) {
            af_archive_audit($w, 'archive_remove', $id, "visits $nv, days $nd, gaps $ng ($why)");
            af_astate_add($w, 'removed', 1);
        }
        if ($own) $w->dst->commit();
        return $any;
    } catch (Throwable $e) {
        if ($own && $w->dst->inTransaction()) $w->dst->rollBack();
        $w->astate = [];
        throw $e;
    }
}

// 7.12.4: an admin accepted the known gaps of the accounts whose history was cut before the archive began (the panel's
// warning archive_gap; job gaps_ack): the newest found_at the admin saw is kept as the note of afa_state gaps_ack (its
// value: when), so a gap found later brings the warning back. No data changes; gaps_unack drops the row.
function af_archive_gaps_ack(AfWork $w, string $payload): string
{
    $p = json_decode($payload, true);
    $upto = is_array($p) && is_string($p['upto'] ?? null) ? $p['upto'] : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $upto)) return 'refused: no date of the gaps';
    $n = (int) afw_val($w->dst, 'SELECT COUNT(DISTINCT account_id) FROM afa_gaps WHERE kind = 1 AND found_at <= ?', [$upto]);
    af_astate_set($w, 'gaps_ack', $w->now(), $upto);
    return 'done: ' . $n . ' accounts';
}

// ---------------- consent: --archive-accept and --archive-reset ----------------

// The source's account numbers (reading connection); the archive's accounts that are not among them.
function af_archive_missing(AfWork $w, ?array $ids = null): array
{
    if ($ids === null) {
        $ids = [];
        foreach (afw_rows($w->src, 'SELECT id FROM af_db_profiles WHERE data IS NOT NULL') as $r) $ids[(int) $r['id']] = true;
    }
    $out = [];
    foreach (afw_rows($w->dst, 'SELECT account_id FROM afa_accounts') as $r) {
        if (!isset($ids[(int) $r['account_id']])) $out[] = (int) $r['account_id'];
    }
    return $out;
}

// What --archive-accept would do now, and its token: the reasons, the accounts and rows to remove, the held accounts
// one by one (number, oldest archived visit, the new registration date), the new periods.
function af_archive_accept_preview(AfWork $w): array
{
    $reasons = [];
    foreach (AF_ARCHIVE_PAUSES as $k) {
        if (af_astate($w, $k) === 1) $reasons[$k] = (string) af_astate_note($w, $k);
    }
    $missing = af_archive_missing($w);
    $pending = af_archive_pending($w, $missing);
    $held = [];
    foreach (afw_rows($w->dst, 'SELECT a.account_id, a.first_visit, x.registered FROM afa_accounts a LEFT JOIN afx_accounts x ON x.id = a.account_id '
        . 'WHERE a.hold = 1 ORDER BY a.account_id') as $r) {
        $held[(int) $r['account_id']] = ['first_visit' => $r['first_visit'], 'registered' => $r['registered']];
        $pending[(int) $r['account_id']] = 'held';
    }
    ksort($pending);
    $rows = ['visits' => 0, 'days' => 0];
    foreach (array_chunk(array_keys($pending), 500) as $chunk) {
        $in = implode(', ', array_map('intval', $chunk));
        $rows['visits'] += (int) afw_val($w->dst, "SELECT COUNT(*) FROM afa_visits WHERE account_id IN ($in)");
        $rows['days'] += (int) afw_val($w->dst, "SELECT COUNT(*) FROM afa_days WHERE account_id IN ($in)");
    }
    $cv = af_worker_archive_value($w->cfg, 'archive_visit_days');
    $cd = af_worker_archive_value($w->cfg, 'archive_day_days');
    $periods = ['visits' => af_astate($w, 'keep_visits') . ' -> ' . ($cv ?? '?'), 'days' => af_astate($w, 'keep_days') . ' -> ' . ($cd ?? '?')];
    $token = substr(hash('sha256', json_encode([$reasons, $pending, array_keys($held), $periods, $rows])), 0, 16);
    return ['reasons' => $reasons, 'pending' => $pending, 'held' => $held, 'rows' => $rows, 'periods' => $periods, 'token' => $token];
}

// the consent itself: kept in afa_state; the running service carries it out (it holds the lock of the one worker)
function af_archive_consent_store(AfWork $w, string $kind, string $token): bool
{
    $now = $kind === 'reset' ? af_archive_reset_preview($w) : af_archive_accept_preview($w);
    if (!hash_equals($now['token'], $token)) return false;
    af_astate_set($w, $kind . '_token', $w->now(), $token);
    return true;
}

// At the start of a pass: a consent whose token still matches the state is carried out, any other is dropped.
function af_archive_consent(AfWork $w): void
{
    foreach (['reset', 'accept'] as $kind) {
        $token = af_astate_note($w, $kind . '_token');
        if ($token === null) continue;
        af_astate_drop($w, $kind . '_token');
        $now = $kind === 'reset' ? af_archive_reset_preview($w) : af_archive_accept_preview($w);
        if (!hash_equals($now['token'], $token)) {
            $w->log("archive: the consent ($kind) no longer matches the state and is dropped - ask for a new token");
            continue;
        }
        if ($kind === 'reset') af_archive_reset_do($w, $now);
        else af_archive_accept_do($w, $now);
    }
}

// The order after the owner's consent (PLAN.md 3.9): (1) the rows of the accounts the source lacks, the held ones and
// the empty ones go; (2) every good account is archived again from its record, whose missing visits only lose
// live (no hole counted); (3) the marks of the source are remembered; (4) the archive writes again.
function af_archive_accept_do(AfWork $w, array $plan): void
{
    $removed = 0;
    foreach ($plan['pending'] as $id => $why) $removed += af_archive_remove_account($w, (int) $id, $why) ? 1 : 0;
    $source = isset($plan['reasons']['pause_source']) || isset($plan['reasons']['pause_holes']);
    foreach (AF_ARCHIVE_PAUSES as $k) {
        if (af_astate($w, $k) === 1) af_astate_set($w, $k, 0);
    }
    // the second consent of a shorter period and the one of the clocks first, a period applied now last (audit M2, AM2-03):
    // a shorter period accepted with them (or before the clean-up the second consent allowed ran) must not take their
    // clean_once - its first clean-up asks again (pause_shorten) when it would remove too much at once
    if (isset($plan['reasons']['pause_shorten'])) {
        af_astate_set($w, 'clean_once', 1);
        af_astate_drop($w, 'shortened');
    }
    if (isset($plan['reasons']['pause_clock'])) {
        af_astate_drop($w, 'clean_upto');
        af_astate_drop($w, 'cleaned_at');
        af_astate_set($w, 'clean_once', 1);
    }
    if (isset($plan['reasons']['pause_rows'])) af_astate_set($w, 'clean_once', 1);
    if (isset($plan['reasons']['pause_retention'])) {
        $cv = af_worker_archive_value($w->cfg, 'archive_visit_days');
        $cd = af_worker_archive_value($w->cfg, 'archive_day_days');
        if ($cv !== null && $cd !== null && $cv > 0) {
            $kv = af_astate($w, 'keep_visits');
            $kd = af_astate($w, 'keep_days');
            af_astate_set($w, 'keep_visits', $cv);
            af_astate_set($w, 'keep_days', $cd);
            // the first clean-up after a shorter period waits once more, as pause_shorten (Q-A1)
            if ($cv < $kv || $cd < $kd) {
                af_astate_set($w, 'shortened', 1, "$kv/$kd -> $cv/$cd");
                af_astate_drop($w, 'clean_once');
            }
        }
    }
    af_astate_set($w, 'accounts_window', $w->now());
    af_astate_drop($w, 'holes_recent');
    $w->periods = null;
    $again = 0;
    if ($source) {
        $ids = array_map('intval', array_column(afw_rows($w->dst, 'SELECT id FROM afx_accounts WHERE state = 0 ORDER BY id'), 'id'));
        foreach (array_chunk($ids, AF_PAGE) as $chunk) {
            foreach (afw_rows($w->src, 'SELECT id, data, version, seq, updated_by, updated_at FROM af_db_profiles WHERE id IN (' . implode(', ', $chunk) . ')') as $row) {
                if ($row['data'] === null) continue;
                $rec = af_unpack_profile((string) $row['data']);
                if (!$rec['ok'] || af_profile_empty($rec) || af_is_technical($rec)) continue;
                $w->dst->beginTransaction();
                try {
                    af_archive_account($w, (int) $row['id'], $rec, $row, true);
                    $w->dst->commit();
                } catch (Throwable $e) {
                    $w->dst->rollBack();
                    $w->astate = [];
                    throw $e;
                }
                $again++;
            }
        }
        $meta = af_source_meta($w);
        if ($meta !== null) af_archive_store_marks($w, (int) ($meta['seq'] ?? 0), (int) ($meta['next_profile'] ?? 0), af_joined($meta));
    }
    af_archive_audit($w, 'archive_accept', null, 'accepted: ' . implode(', ', array_keys($plan['reasons'])) . "; accounts removed $removed, archived again $again");
    $w->log("archive: the consent is carried out ($removed account(s) removed, $again archived again)");
    af_totals_refresh($w);
    af_archive_stats($w);
}

function af_archive_reset_preview(AfWork $w): array
{
    $rows = ['visits' => (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_visits'), 'days' => (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_days'),
        'accounts' => (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_accounts'), 'gaps' => (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_gaps')];
    return ['rows' => $rows, 'since' => af_astate($w, 'since'), 'token' => substr(hash('sha256', 'reset' . json_encode($rows) . af_astate($w, 'since')), 0, 16)];
}

// --archive-reset: visits, days, accounts and gaps emptied, since, counters and marks of the source back to zero;
// the sums of periods stay (they hold no account)
function af_archive_reset_do(AfWork $w, array $plan): void
{
    $ids = [];
    foreach (['afa_accounts', 'afa_visits', 'afa_days', 'afa_gaps'] as $t) {
        foreach (afw_rows($w->dst, "SELECT DISTINCT account_id FROM $t") as $r) $ids[(int) $r['account_id']] = true;
    }
    foreach (array_chunk(array_keys($ids), 200) as $chunk) {
        $in = implode(', ', $chunk);
        $w->dst->beginTransaction();
        try {
            foreach (['afa_visits', 'afa_days', 'afa_gaps', 'afa_accounts'] as $t) afw_exec($w, "DELETE FROM $t WHERE account_id IN ($in)");
            $w->dst->commit();
        } catch (Throwable $e) {
            $w->dst->rollBack();
            throw $e;
        }
    }
    foreach (afw_rows($w->dst, 'SELECT name FROM afa_state') as $r) {
        if (!in_array((string) $r['name'], ['schema', 'keep_visits', 'keep_days', 'disabled_at'], true)) afw_q($w->dst, 'DELETE FROM afa_state WHERE name = ?', [(string) $r['name']]);
    }
    $w->astate = [];
    $w->periods = null;
    af_archive_audit($w, 'archive_accept', null, 'reset: visits ' . $plan['rows']['visits'] . ', days ' . $plan['rows']['days'] . ', accounts '
        . $plan['rows']['accounts'] . ', gaps ' . $plan['rows']['gaps']);
    // a first filling again: the pass reads every account from the start (its index rows stay as they are)
    if (af_archive_p($w)['on']) {
        af_xstate_set($w, 'cursor_seq', 0);
        af_xstate_set($w, 'cursor_id', 0);
    }
    $w->log('archive: emptied on the owner\'s consent (--archive-reset)');
}

// ---------------- the work of the day ----------------

// The daily part of the archive (PLAN.md 3.6 point 9, 3.9 "Uzgodnienie dobowe"): removals of accounts the source no
// longer has (through the guard), live compared with the mirror, the sums of the last weeks counted again, the
// clean-up by age, the counters. $ids: the source's account numbers (read on the reading connection).
function af_archive_daily(AfWork $w, array $ids): array
{
    $out = ['removed' => af_archive_removals($w, af_archive_missing($w, $ids)), 'live_fixed' => 0];
    // live against the mirror: an account whose mirror visit has no live row is archived again from its record
    $bad = af_archive_live_check($w, false);
    foreach (array_chunk($bad, AF_PAGE) as $chunk) {
        foreach (afw_rows($w->src, 'SELECT id, data, version, seq, updated_by, updated_at FROM af_db_profiles WHERE id IN (' . implode(', ', $chunk) . ')') as $row) {
            if ($row['data'] === null) continue;
            $rec = af_unpack_profile((string) $row['data']);
            if (!$rec['ok'] || af_profile_empty($rec) || af_is_technical($rec)) continue;
            $w->dst->beginTransaction();
            try {
                af_archive_account($w, (int) $row['id'], $rec, $row);
                $w->dst->commit();
            } catch (Throwable $e) {
                $w->dst->rollBack();
                $w->astate = [];
                throw $e;
            }
            $out['live_fixed']++;
        }
    }
    // the sums of the last 35 days, 6 weeks and 2 months again
    $today = af_archive_now($w);
    $periods = [];
    for ($i = 0; $i < 62; $i++) {
        $day = gmdate('Y-m-d', $today - $i * 86400);
        if ($i < AFA_RECONCILE_DAYS) $periods['1:' . $day] = [1, $day];
        if ($i < 42) $periods['2:' . af_period_first(2, $day)] = [2, af_period_first(2, $day)];
        $periods['3:' . af_period_first(3, $day)] = [3, af_period_first(3, $day)];
    }
    foreach ($periods as [$kind, $first]) {
        if (afw_val($w->dst, 'SELECT stale FROM afa_totals WHERE kind = ? AND first_day = ?', [$kind, $first]) !== null) {
            afw_exec($w, 'UPDATE afa_totals SET stale = 1 WHERE kind = ? AND first_day = ? AND stale = 0', [$kind, $first]);
        } elseif (afw_val($w->dst, 'SELECT 1 FROM afa_days WHERE day >= ? AND day <= ? LIMIT 1', [$first, af_period_last($kind, $first)]) !== null) {
            [$now] = $w->dbNow();
            afw_insert($w, 'afa_totals', ['kind' => $kind, 'first_day' => $first, 'accounts' => 0, 'new_accounts' => 0, 'visits' => 0,
                'seconds' => 0, 'stale' => 1, 'updated_at' => $now]);
        }
    }
    $w->staleMarked = [];
    af_totals_refresh($w);
    af_archive_stats($w);
    return $out;
}

// The accounts whose mirror (afx_visits, the newest 200 of the record) has a visit not older than the archive's
// period without a live row; with $extra also the accounts with a live row the mirror lacks, where the mirror holds
// the whole list (200 visits or fewer).
function af_archive_live_check(AfWork $w, bool $extra): array
{
    $p = af_archive_p($w);
    if (!$p['on'] && $p['visits'] <= 0) return [];
    $limit = af_archive_too_old($w);
    $from = $limit === null ? '1900-01-01 00:00:00' : gmdate('Y-m-d H:i:s', $limit);
    $out = [];
    // also the accounts the archive has no row of yet (indexed while it was off): their visits of the period come in
    // through the daily reconcile (af_archive_account skips the held, af_archive_daily the technical ones)
    $accounts = afw_rows($w->dst, 'SELECT x.id, x.visits FROM afx_accounts x LEFT JOIN afa_accounts a ON a.account_id = x.id'
        . ' WHERE x.state = 0 AND (a.account_id IS NULL OR a.hold = 0)');
    $count = [];
    foreach ($accounts as $acc) $count[(int) $acc['id']] = (int) $acc['visits'];
    // the visits read for 500 accounts at a time (two reads a portion, not two an account)
    foreach (array_chunk(array_keys($count), 500) as $chunk) {
        $in = implode(',', $chunk);
        $mirror = $live = [];
        foreach (afw_rows($w->dst, "SELECT account_id, started, address FROM afx_visits WHERE account_id IN ($in) AND started >= ?", [$from]) as $r) {
            $mirror[(int) $r['account_id']][$r['started'] . "\0" . $r['address']] = true;
        }
        foreach (afw_rows($w->dst, "SELECT account_id, started, address FROM afa_visits WHERE account_id IN ($in) AND live = 1 AND started >= ?", [$from]) as $r) {
            $live[(int) $r['account_id']][$r['started'] . "\0" . $r['address']] = true;
        }
        foreach ($chunk as $id) {
            $m = $mirror[$id] ?? [];
            $l = $live[$id] ?? [];
            $wrong = (bool) array_diff_key($m, $l);
            if ($extra && $count[$id] <= AF_MAX_VISITS && array_diff_key($l, $m)) $wrong = true;
            if ($wrong) $out[] = $id;
        }
    }
    return $out;
}

// The clean-up by age (PLAN.md 3.9 "Retencja"), once a day in portions: visits started before the midnight that ends
// archive_visit_days, days and gaps before the one of archive_day_days; the sums stay. It does not trust the clock:
// not in the first 10 minutes, not when the clocks of the worker, the database and the game are more than a day
// apart, not further than the time since the last clean-up plus 2 days (pause_clock). Nor more than 5 % of a table at
// once, or, when that is more, four times the share of a period its limit moved by since the last clean-up (2 days at
// most): of 30 days one busy Saturday alone is more than 5 % (pause_rows).
function af_archive_cleanup(AfWork $w, bool $starting = true): array
{
    $p = af_archive_p($w);
    if ($p['visits'] <= 0) return ['done' => false, 'why' => 'nothing applied'];
    if (af_archive_paused($w, 'pause_retention', 'pause_clock', 'pause_shorten', 'pause_rows')) return ['done' => false, 'why' => 'paused'];
    if ($starting && $w->now() - $w->started < AFA_QUIET_START) return ['done' => false, 'why' => 'the service has just started'];
    $w->gameNow = null;
    [$dbNow, $dbEpoch] = $w->dbNow();
    $why = [];
    if (abs($w->now() - $dbEpoch) > AFA_CLOCK_MAX) $why[] = 'the clocks of the worker and of the database are ' . abs($w->now() - $dbEpoch) . ' s apart';
    if (abs(af_astate($w, 'clock_offset')) > AFA_CLOCK_MAX) $why[] = 'the clocks of the game and of the database are ' . abs(af_astate($w, 'clock_offset')) . ' s apart';
    $newest = afw_val($w->src, 'SELECT updated_at FROM af_db_profiles ORDER BY seq DESC LIMIT 1');
    if ($newest !== null && af_unix((string) $newest) !== null && af_unix((string) $newest) > (int) af_unix($dbNow) + AFA_CLOCK_MAX) {
        $why[] = 'the newest row of the source was written ' . (af_unix((string) $newest) - (int) af_unix($dbNow)) . ' s after the clock of the database';
    }
    $clock = count($why);
    $visits = af_archive_bound($w, $p['visits']);
    $days = af_archive_bound($w, $p['days']);
    $once = af_astate($w, 'clean_once') === 1;
    if (af_astate_has($w, 'clean_upto') && !$once) {
        $allowed = af_astate($w, 'clean_upto') + max(0, $w->now() - af_astate($w, 'cleaned_at')) + 2 * 86400;
        if ($visits > $allowed) $why[] = 'the limit would move ' . intdiv($visits - af_astate($w, 'clean_upto'), 86400) . ' days at once';
    }
    $from = gmdate('Y-m-d H:i:s', $visits);
    $dayFrom = gmdate('Y-m-d', $days);
    $count = ['visits' => (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_visits WHERE started < ?', [$from]),
        'days' => (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_days WHERE day < ?', [$dayFrom])];
    $rows = [];
    if (!$once) {
        $moved = af_astate_has($w, 'clean_upto') ? max(0, intdiv($visits - af_astate($w, 'clean_upto'), 86400)) : 0;
        foreach (['visits' => 'afa_visits', 'days' => 'afa_days'] as $k => $t) {
            $all = (int) afw_val($w->dst, "SELECT COUNT(*) FROM $t");
            $share = max(AFA_CLEAN_SHARE, 4 * min(2, $moved) / $p[$k]);
            if ($count[$k] > max(AFA_CLEAN_FLOOR, (int) ceil($all * $share))) $rows[] = "$t: {$count[$k]} of $all rows would go at once";
        }
        if ($rows && $moved > 2) $rows[] = "the limit moved $moved days since the last clean-up";
    }
    if ($why || $rows) {
        // too much at once right after the owner accepted a shorter period is that period, not the clock - its own hold,
        // saying what the clean-up removes; the second consent stays (PLAN.md 3.9)
        $key = $clock === 0 && af_astate($w, 'shortened') === 1 ? 'pause_shorten' : ($why ? 'pause_clock' : 'pause_rows');
        $note = $key === 'pause_shorten' ? af_archive_shorten_note($count['visits'], gmdate('Y-m-d', $visits), $count['days'], $dayFrom)
            : implode('; ', array_merge($why, $rows));
        af_archive_pause($w, $key, $note);
        return ['done' => false, 'why' => $note];
    }
    $gone = ['visits' => 0, 'days' => 0, 'gaps' => 0];
    while (true) {
        $keys = afw_rows($w->dst, 'SELECT account_id, started, address FROM afa_visits WHERE started < ? ORDER BY started LIMIT ' . AFA_PORTION, [$from]);
        if (!$keys) break;
        $w->dst->beginTransaction();
        foreach ($keys as $k) $gone['visits'] += afw_exec($w, 'DELETE FROM afa_visits WHERE account_id = ? AND started = ? AND address = ?', [(int) $k['account_id'], $k['started'], $k['address']]);
        $w->dst->commit();
    }
    while (true) {
        $keys = afw_rows($w->dst, 'SELECT account_id, day FROM afa_days WHERE day < ? ORDER BY day LIMIT ' . AFA_PORTION, [$dayFrom]);
        if (!$keys) break;
        $w->dst->beginTransaction();
        foreach ($keys as $k) $gone['days'] += afw_exec($w, 'DELETE FROM afa_days WHERE account_id = ? AND day = ?', [(int) $k['account_id'], $k['day']]);
        $w->dst->commit();
    }
    $gone['gaps'] = afw_exec($w, 'DELETE FROM afa_gaps WHERE to_day < ?', [$dayFrom]);
    af_astate_set($w, 'clean_upto', $visits, gmdate('Y-m-d', $visits));
    // the furthest of these limits: it never goes back, as clean_upto does after a longer period (af_archive_counted)
    if ($visits > af_astate($w, 'visits_gone_upto')) af_astate_set($w, 'visits_gone_upto', $visits, gmdate('Y-m-d', $visits));
    af_astate_set($w, 'cleaned_at', $w->now());
    if ($once) af_astate_drop($w, 'clean_once');
    af_astate_drop($w, 'shortened');
    return ['done' => true] + $gone;
}

// what the first clean-up after a shorter period removes, in the note of pause_shorten (the panel reads its numbers):
// "visits 120 before 2026-06-18, days 300 before 2025-11-11"
function af_archive_shorten_note(int $visits, string $before, int $days, string $dayBefore): string
{
    return "visits $visits before $before, days $days before $dayBefore";
}

// what the archive's periods in the worker's file would remove at once: [visits, days, visits before, days before]
function af_archive_shorten_counts(AfWork $w): ?array
{
    $cv = af_worker_archive_value($w->cfg, 'archive_visit_days');
    $cd = af_worker_archive_value($w->cfg, 'archive_day_days');
    if ($cv === null || $cd === null || $cv <= 0) return null;
    $from = gmdate('Y-m-d H:i:s', af_archive_bound($w, $cv));
    $dayFrom = gmdate('Y-m-d', af_archive_bound($w, $cd));
    return [(int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_visits WHERE started < ?', [$from]), (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_days WHERE day < ?', [$dayFrom]),
        substr($from, 0, 10), $dayFrom];
}

// the counters the panel shows (PLAN.md 3.9 "afa_state"), from the tables
function af_archive_stats(AfWork $w): void
{
    if (af_astate($w, 'schema') === 0) return;
    $r = afw_row($w->dst, 'SELECT COUNT(*) AS n, SUM(live) AS live, MIN(started) AS oldest FROM afa_visits');
    af_astate_set($w, 'visits', (int) $r['n']);
    af_astate_set($w, 'live', (int) $r['live']);
    af_astate_set($w, 'oldest', $r['oldest'] === null ? 0 : (int) af_unix((string) $r['oldest']), $r['oldest'] === null ? null : (string) $r['oldest']);
    af_astate_set($w, 'days', (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_days'));
    $a = afw_row($w->dst, 'SELECT SUM(hold) AS held, SUM(bad_visits) AS bad, SUM(future_visits) AS future FROM afa_accounts');
    af_astate_set($w, 'held', (int) $a['held']);
    af_astate_set($w, 'bad_visits', (int) $a['bad']);
    af_astate_set($w, 'future_visits', (int) $a['future']);
    $g = afw_row($w->dst, 'SELECT COUNT(DISTINCT account_id) AS n, MAX(to_day) AS last FROM afa_gaps WHERE kind = 1');
    af_astate_set($w, 'cut_accounts', (int) $g['n']);
    $full = $g['last'] !== null ? gmdate('Y-m-d', (int) af_unix($g['last'] . ' 00:00:00') + 86400) : afw_val($w->dst, 'SELECT MIN(day) FROM afa_days');
    af_astate_set($w, 'full_from', $full === null ? 0 : (int) str_replace('-', '', (string) $full), $full === null ? null : (string) $full);
}

// once the first full pass is through: the day the archive began
function af_archive_after_pass(AfWork $w, bool $caught): void
{
    if ($caught && af_archive_p($w)['on'] && af_astate($w, 'since') === 0) {
        af_astate_set($w, 'since', $w->now(), af_archive_today($w));
        af_archive_stats($w);
    }
}

// ---------------- --verify ----------------

// The archive's part of --verify (PLAN.md 3.9): every visit of the mirror not older than the archive's period has a
// live row (and, where the mirror holds the whole list, nothing else is live); the days of an account without an
// adjusted day, all of them later than any limit of the clean-up, add up to its visits; the sums agree with the days.
// Nothing is changed.
function af_archive_verify(AfWork $w): array
{
    $out = ['differences' => 0, 'live' => 0, 'day_sums' => 0, 'totals' => 0];
    if (!af_astate_has($w, 'schema')) return $out;
    $p = af_archive_p($w);
    $out['live'] = count(af_archive_live_check($w, true));
    $dayBound = $p['visits'] > 0 ? gmdate('Y-m-d', max(af_archive_bound($w, $p['visits']), af_astate($w, 'visits_gone_upto')) + 86400) : '0000-00-00';
    foreach (afw_rows($w->dst, 'SELECT account_id FROM afa_accounts WHERE hold = 0') as $a) {
        $id = (int) $a['account_id'];
        $d = afw_row($w->dst, 'SELECT SUM(seconds) AS s, MAX(adjusted) AS adj, MIN(day) AS first FROM afa_days WHERE account_id = ?', [$id]);
        if ($d['first'] === null || (int) $d['adj'] === 1 || (string) $d['first'] < $dayBound) continue;
        $sum = 0;
        foreach (afw_rows($w->dst, 'SELECT seconds FROM afa_visits WHERE account_id = ?', [$id]) as $v) $sum += min((int) $v['seconds'], AFA_FINISHED_MAX);
        if ($sum !== (int) $d['s']) $out['day_sums']++;
    }
    $bound = $p['days'] > 0 ? gmdate('Y-m-d', af_archive_bound($w, $p['days'])) : '0000-00-00';
    foreach (afw_rows($w->dst, 'SELECT * FROM afa_totals WHERE stale = 0 AND first_day >= ?', [$bound]) as $t) {
        $r = afw_row($w->dst, 'SELECT COUNT(DISTINCT account_id) AS accounts, SUM(is_first) AS new_accounts, SUM(visits) AS visits, SUM(seconds) AS seconds '
            . 'FROM afa_days WHERE day >= ? AND day <= ?', [(string) $t['first_day'], af_period_last((int) $t['kind'], (string) $t['first_day'])]);
        foreach (['accounts', 'new_accounts', 'visits', 'seconds'] as $c) {
            if ((int) $r[$c] !== (int) $t[$c]) {
                $out['totals']++;
                break;
            }
        }
    }
    $out['differences'] = $out['live'] + $out['day_sums'] + $out['totals'];
    return $out;
}

// ---------------- TEST-14: the first look at a record ----------------

// What the first filling would do with one record, numbers only (--check-source): visits it would archive, unreadable
// and future starts, a full list, a gap of kind 1 by the rule of PLAN.md 3.9, and for comparison by the distance of
// the first visit from the registration alone, and the lag of updated_at behind the end of the newest visit.
function af_archive_first_look(array $rec, ?int $updated, int $visitDays, array $limits, array $cfg, int $now): array
{
    $bad = 0;
    $future = 0;
    $all = af_archive_visits($rec, 1252, $updated, $bad, $future);
    $limit = $visitDays > 0 ? $now - $now % 86400 - $visitDays * 86400 : null;
    $archive = 0;
    foreach ($all as $v) {
        if ($limit === null || $v['started'] >= $limit) $archive++;
    }
    $gap = af_archive_gap_first($rec, $all, $now, $limits, $cfg);
    $registered = af_dt_unix((float) $rec['head']['register_time']);
    $oldest = $all ? min(array_column($all, 'started')) : null;
    $newest = null;
    foreach ($all as $v) {
        if ($newest === null || $v['started'] > $newest['started']) $newest = $v;
    }
    return ['archive' => $visitDays > 0 ? $archive : 0, 'bad' => $bad, 'future' => $future, 'full' => $gap !== null && $gap['full'],
        'gap' => $gap, 'distance' => $oldest !== null && $registered !== null && $oldest - $registered > 86400,
        'stretch' => $newest !== null && $updated !== null ? $updated - ($newest['started'] + $newest['seconds']) : null];
}

// ---------------- --archive-import (WWW-49) ----------------

// Visits of an older copy of the database (a dump loaded into a throwaway instance, $old) added to the archive: only
// what is missing (live = 0, last_seen NULL) and its days; a visit the archive holds only from copies keeps the most
// seconds any copy had (so the order of the copies does not matter); the gaps of the account shrink or go. Skipped:
// accounts that in the current source (the index) are empty, demo recorders, unreadable, missing or held, whose
// archive has not begun, or whose registration in the copy differs by more than a day.
function af_archive_import(AfWork $w, PDO $old): array
{
    $out = ['compared' => 0, 'accounts' => 0, 'skipped' => 0, 'visits' => 0, 'raised' => 0, 'gaps_removed' => 0, 'gaps_changed' => 0];
    $p = af_archive_p($w);
    if (!$p['on']) throw new RuntimeException('the archive is off (archive_visit_days = 0)');
    if (af_archive_paused($w, 'pause_source', 'pause_holes')) throw new RuntimeException('the archive waits for a consent (pause_source or pause_holes)');
    $format = null;
    foreach ($old->query('SELECT name, value FROM af_db_meta')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['name'] === 'format') $format = (int) $r['value'];
    }
    if ($format !== null && $format !== AF_DATA_FORMAT) throw new RuntimeException("the copy has the format $format, this reader knows " . AF_DATA_FORMAT);
    $index = [];
    foreach (afw_rows($w->dst, 'SELECT x.id, x.state, x.registered, a.hold FROM afx_accounts x LEFT JOIN afa_accounts a ON a.account_id = x.id') as $r) {
        $index[(int) $r['id']] = $r;
    }
    $last = 0;
    while (true) {
        $rows = afw_rows($old, 'SELECT id, data, updated_by, updated_at FROM af_db_profiles WHERE id > ? AND data IS NOT NULL ORDER BY id LIMIT ' . AF_PAGE, [$last]);
        if (!$rows) break;
        foreach ($rows as $row) {
            $last = (int) $row['id'];
            $x = $index[$last] ?? null;
            if ($x === null || (int) $x['state'] !== 0 || $x['hold'] === null || (int) $x['hold'] === 1) {
                $out['skipped']++;
                continue;
            }
            $rec = af_unpack_profile((string) $row['data']);
            $reg = $rec['ok'] ? af_dt_unix((float) $rec['head']['register_time']) : null;
            $cur = af_unix($x['registered'] === null ? null : (string) $x['registered']);
            if (!$rec['ok'] || af_profile_empty($rec) || af_is_technical($rec) || $reg === null || $cur === null || abs($reg - $cur) > AFA_IDENTITY) {
                $out['skipped']++;
                continue;
            }
            $w->dst->beginTransaction();
            try {
                $r = af_archive_import_account($w, $last, $rec, $row);
                $w->dst->commit();
            } catch (Throwable $e) {
                $w->dst->rollBack();
                $w->astate = [];
                throw $e;
            }
            // compared; with visits added (or made longer) only when the copy changed something
            $out['compared']++;
            if ($r['visits'] > 0 || $r['raised'] > 0) $out['accounts']++;
            foreach (['visits', 'raised', 'gaps_removed', 'gaps_changed'] as $k) $out[$k] += $r[$k];
        }
    }
    af_totals_refresh($w);
    af_archive_stats($w);
    return $out;
}

function af_archive_import_account(AfWork $w, int $id, array $rec, array $row): array
{
    $out = ['visits' => 0, 'raised' => 0, 'gaps_removed' => 0, 'gaps_changed' => 0];
    [$now] = $w->dbNow();
    $updated = af_unix((string) $row['updated_at']);
    $cp = af_codepage_of($w, (int) $row['updated_by']);
    $all = af_archive_visits($rec, $cp, $updated);
    $limit = af_archive_too_old($w);
    $registered = af_dt_unix((float) $rec['head']['register_time']);
    $changes = [];
    $added = [];        // start => seconds added, for the gaps of kind 2
    $first = null;
    $counted = null;
    foreach ($all as $v) {
        if ($limit !== null && $v['started'] < $limit) continue;
        $start = gmdate('Y-m-d H:i:s', $v['started']);
        $have = afw_row($w->dst, 'SELECT seconds, country, confidence, flags, servers, live FROM afa_visits WHERE account_id = ? AND started = ? AND address = ?',
            [$id, $start, $v['address']]);
        if ($have === null) {
            afw_insert($w, 'afa_visits', ['account_id' => $id, 'started' => $start, 'address' => $v['address'], 'seconds' => $v['seconds'],
                'name' => $v['name'], 'computer' => $v['computer'], 'country' => $v['country'], 'confidence' => $v['confidence'],
                'flags' => $v['flags'], 'servers' => $v['servers'], 'live' => 0, 'first_seen' => $now, 'last_seen' => null]);
            $out['visits']++;
            if ($registered === null || $v['started'] >= $registered - AFA_IDENTITY) $first = $first === null ? $v['started'] : min($first, $v['started']);
            if (af_archive_counted($w, $id, $v['started'], $counted)) continue;
            $changes[] = ['parts' => af_days_split($v['started'], $v['started'] + min($v['seconds'], AFA_FINISHED_MAX)),
                'start' => gmdate('Y-m-d', $v['started']), 'servers' => $v['servers'], 'adjusted' => 0];
            $added[] = [$v['started'], $v['seconds']];
            continue;
        }
        if ((int) $have['live'] === 1) continue;
        // a visit the archive knows only from copies: the copy with the most seconds (then the higher confidence) says
        // its seconds, country and confidence; flags and servers add up
        $set = [];
        $was = (int) $have['seconds'];
        $better = $v['seconds'] > $was || ($v['seconds'] === $was && [$v['confidence'], $v['country']] > [(int) $have['confidence'], (string) $have['country']]);
        if ($better) {
            if ($v['seconds'] > $was) $set['seconds'] = $v['seconds'];
            if ($v['country'] !== (string) $have['country']) $set['country'] = $v['country'];
            if ($v['confidence'] !== (int) $have['confidence']) $set['confidence'] = $v['confidence'];
        }
        if (((int) $have['flags'] | $v['flags']) !== (int) $have['flags']) $set['flags'] = (int) $have['flags'] | $v['flags'];
        $mask = (int) $have['servers'] | $v['servers'];
        if ($mask !== (int) $have['servers']) $set['servers'] = $mask;
        if (!$set) continue;
        afw_update($w, 'afa_visits', $set, ['account_id' => $id, 'started' => $start, 'address' => $v['address']]);
        if ($v['seconds'] > $was) {
            $a = $v['started'] + min($was, AFA_FINISHED_MAX);
            $b = $v['started'] + min($v['seconds'], AFA_FINISHED_MAX);
            $changes[] = ['parts' => af_days_split($a, $b), 'start' => null, 'servers' => $mask, 'adjusted' => 0];
            $added[] = [$v['started'], $v['seconds'] - $was];
            $out['raised']++;
        } elseif ($mask !== (int) $have['servers']) {
            $changes[] = ['parts' => [gmdate('Y-m-d', $v['started']) => 0], 'start' => null, 'servers' => $mask, 'adjusted' => 0];
        }
    }
    $days = $changes ? af_days_account($w, $id, $changes) : [];
    if ($first !== null) {
        $fv = afw_val($w->dst, 'SELECT first_visit FROM afa_accounts WHERE account_id = ?', [$id]);
        if ($fv === null || $first < (int) af_unix((string) $fv)) afw_exec($w, 'UPDATE afa_accounts SET first_visit = ? WHERE account_id = ?', [gmdate('Y-m-d H:i:s', $first), $id]);
    }
    // the gaps: kind 1 goes when the copy's list was whole, else it ends the day before the oldest archived visit and
    // keeps the fewest seconds any copy says are missing; kind 2 loses the seconds added inside it
    $gapsChanged = false;
    foreach (afw_rows($w->dst, 'SELECT kind, from_day, to_day, seconds FROM afa_gaps WHERE account_id = ?', [$id]) as $g) {
        $key = ['account_id' => $id, 'kind' => (int) $g['kind'], 'from_day' => (string) $g['from_day']];
        if ((int) $g['kind'] === 1) {
            $copy = af_archive_gap_first($rec, $all, $updated ?? af_archive_now($w), af_visit_limits($w), $w->cfg);
            $oldest = afw_val($w->dst, 'SELECT MIN(started) FROM afa_visits WHERE account_id = ?', [$id]);
            $to = $oldest === null ? (string) $g['to_day'] : gmdate('Y-m-d', (int) af_unix((string) $oldest) - (int) af_unix((string) $oldest) % 86400 - 86400);
            if ($copy === null || $to < (string) $g['from_day']) {
                afw_delete($w, 'afa_gaps', $key);
                $out['gaps_removed']++;
                $gapsChanged = true;
                continue;
            }
            $set = [];
            if ($to < (string) $g['to_day']) $set['to_day'] = $to;
            if ($copy['seconds'] < (int) $g['seconds']) $set['seconds'] = $copy['seconds'];
            if ($set) {
                afw_update($w, 'afa_gaps', $set, $key);
                $out['gaps_changed']++;
            }
            continue;
        }
        $in = 0;
        foreach ($added as [$start, $sec]) {
            $day = gmdate('Y-m-d', $start);
            if ($day >= (string) $g['from_day'] && $day <= (string) $g['to_day']) $in += $sec;
        }
        if ($in === 0) continue;
        if ((int) $g['seconds'] - $in <= AFA_GAP2_SLACK) {
            afw_delete($w, 'afa_gaps', $key);
            $out['gaps_removed']++;
            $gapsChanged = true;
        } else {
            afw_update($w, 'afa_gaps', ['seconds' => (int) $g['seconds'] - $in], $key);
            $out['gaps_changed']++;
        }
    }
    if ($days || $gapsChanged) af_archive_first_flag($w, $id, $registered);
    return $out;
}
