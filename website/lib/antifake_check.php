<?php
// The checks of the index of AntiFake for the background worker: --verify (the index and the archive against the source) and
// --check-source (every record decoded and compared with its columns). Nothing is written. Loaded by lib/antifake_index.php.
declare(strict_types=1);

// The index compared with the source, nothing written (--verify): for every account of the source what the index
// should hold against what it holds, the places and decisions, and the archive's checks. Lists account numbers; an
// account a game wrote since the last pass is no difference, only counted ('changed').
function af_index_verify(AfWork $w, int $show = 50): array
{
    $out = ['accounts' => 0, 'differences' => 0, 'ids' => [], 'tables' => [], 'changed' => 0];
    $top = (int) af_xstate($w, 'profiles_seq', 0);
    $filled = af_xstate($w, 'pub_filled', 0) === 1;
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
            $b = af_index_build($w, $row);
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
            // the public set holds the account only while the list is shown and the set is whole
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

// --check-source: every row of af_db_profiles decoded here and compared with the columns the library wrote
// beside it (name, steam, computer, address, last_played, time_played), on the reading connection only - nothing is
// written anywhere. Then numbers only, never a name, an address, a computer or a Steam id: the demo recorder, the
// visits the archive would take, full lists, gaps before the archive, dates.
function af_index_check_source(AfWork $w): array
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
    $visitDays = (int) (af_worker_archive_value($w->cfg, 'archive_visit_days') ?? 365);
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
