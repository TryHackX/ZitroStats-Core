<?php
declare(strict_types=1);

// 7.14.0: Admin → System status (PLAN-7140, part 1). One card a part of the system: its state, a few numbers and, at a
// problem, one line of what to do. It only reads; each card on its own (a card that cannot read its tables says so and
// the others stay). Times: the ages in the words of sys_age(), never the contents of a mail, a report or a request.

require_once __DIR__ . '/../lib/antifake_requests.php';

const SYS_QUEUE_OLD = 3 * 86400;     // a queue whose oldest item waits longer is worth a look
const SYS_DECISION_OLD = 900;        // a decision of the panel the game has not taken in 15 minutes
const SYS_MAIL_OLD = 900;            // a mail waiting longer than 15 minutes
const SYS_MEDIA_DAYS = 90;           // the approved runs of the card of the materials

function admin_system(): void
{
    page_head(t('sys_title'), 'admin');
    admin_tabs('system');
    echo '<h1>' . site_icon('system') . ' ' . h(t('sys_title')) . '</h1><div class="sys-grid">';
    foreach (['sys_fights', 'sys_af_servers', 'sys_af_archive', 'sys_decisions', 'sys_queues', 'sys_media', 'sys_mail', 'sys_shared'] as $fn) {
        try {
            $card = $fn();
        } catch (Throwable $e) {
            error_log('ZitroStats website: ' . $fn . ': ' . $e->getMessage());
            $card = sys_card(substr($fn, 4), 'warning', t($fn . '_title'), 'bad', t('sys_unreadable'));
        }
        echo sys_card_html($card);
    }
    echo '</div>';
    // 7.15.0 (IDEA-19)
    try {
        echo sys_limits_preview();
    } catch (Throwable $e) {
        error_log('ZitroStats website: limits preview: ' . $e->getMessage());
    }
    page_foot();
}

// ---------------- the frame of a card ----------------

function sys_card(string $id, string $icon, string $title, string $state, string $said): array
{
    return ['id' => $id, 'icon' => $icon, 'title' => $title, 'state' => $state, 'said' => $said, 'nums' => [], 'lines' => [], 'hint' => '', 'link' => null];
}

function sys_card_html(array $c): string
{
    $out = '<section class="card sys-card sys-' . h($c['state']) . '" id="sys-' . h($c['id']) . '"><h2>' . site_icon($c['icon']) . '<span>' . h($c['title'])
        . '</span><span class="badge ' . h($c['state']) . '">' . h($c['said']) . '</span></h2>';
    if ($c['nums']) {
        $out .= '<dl class="sys-nums">';
        foreach ($c['nums'] as [$label, $value]) $out .= '<div><dt>' . h($label) . '</dt><dd>' . h((string) $value) . '</dd></div>';
        $out .= '</dl>';
    }
    if ($c['lines']) $out .= '<ul class="sys-lines">' . implode('', $c['lines']) . '</ul>';
    if ($c['hint'] !== '') $out .= '<p class="sys-hint">' . site_icon('warning') . '<span>' . h($c['hint']) . '</span></p>';
    if ($c['link']) $out .= '<p class="sys-link"><a href="' . h($c['link'][0]) . '">' . h($c['link'][1]) . '</a></p>';
    return $out . '</section>';
}

// one line of a list: a name, what it says and a badge of its state
function sys_line(string $name, string $text, string $state = '', string $said = ''): string
{
    return '<li><strong>' . h($name) . '</strong><span>' . h($text) . '</span>' . ($said !== '' ? '<span class="badge ' . h($state) . '">' . h($said) . '</span>' : '') . '</li>';
}

// an age in a few words: 40 s, 12 min, 5 h, 3 d
function sys_age(int $seconds): string
{
    $s = max(0, $seconds);
    if ($s < 60) return t('sys_age_s', $s);
    if ($s < 3600) return t('sys_age_min', intdiv($s, 60));
    if ($s < 2 * 86400) return t('sys_age_h', intdiv($s, 3600));
    return t('sys_age_d', intdiv($s, 86400));
}

function sys_server_name(int $sid): string
{
    $reg = registered_servers();
    return isset($reg[$sid]['name']) && (string) $reg[$sid]['name'] !== '' ? (string) $reg[$sid]['name'] : '#' . $sid;
}

// the median and the 90th percentile of a list of seconds
function sys_percentiles(array $values): array
{
    if (!$values) return [0, 0];
    sort($values, SORT_NUMERIC);
    $n = count($values);
    return [(int) $values[intdiv($n - 1, 2)], (int) $values[min($n - 1, (int) ceil($n * 0.9) - 1)]];
}

// ---------------- IDEA-01: the fight log ----------------

// per server: the size against its share of MaxSizeMB, the age against KeepDays and, at the pace of the fights kept
// so far, about how many days are left before one of the limits starts to trim (the one that comes first)
function sys_fights(): array
{
    $c = sys_card('fights', 'target', t('sys_fights_title'), 'off', t('sys_off'));
    if (!has_table('zs_fight_state')) return $c;
    $rows = rows('SELECT server_id, enabled, fights, bytes, oldest_at, newest_at, lost, keep_days, limit_mb FROM zs_fight_state ORDER BY server_id');
    $on = 0;
    $lost = 0;
    foreach ($rows as $r) {
        if ((int) $r['enabled'] !== 1 && (int) $r['fights'] === 0) continue;
        $on += (int) $r['enabled'] === 1 ? 1 : 0;
        $lost += (int) $r['lost'];
        $used = fl_used_mb($r);
        $budget = (int) $r['limit_mb'] * FL_BUDGET_SHARE;
        $oldest = $r['oldest_at'] !== null ? (int) strtotime((string) $r['oldest_at']) : 0;
        $newest = $r['newest_at'] !== null ? (int) strtotime((string) $r['newest_at']) : 0;
        $age = $oldest > 0 ? max(0, (time() - $oldest) / 86400) : 0.0;
        $keep = (int) $r['keep_days'];
        $parts = [t('sys_fights_size', fmt_num($used, 1), fmt_num($budget, 0)), t('sys_fights_age', fmt_num(floor($age)), $keep > 0 ? $keep : '∞')];
        // the days left: by size at the pace so far (a day of fights at least), by age until KeepDays
        $bySize = null;
        $span = $oldest > 0 && $newest > $oldest ? ($newest - $oldest) / 86400 : 0.0;
        if ($budget > 0 && $used >= $budget) $bySize = 0.0;
        elseif ($budget > 0 && $span >= 1 && $used > 0) $bySize = ($budget - $used) / ($used / $span);
        $byAge = $keep > 0 && $oldest > 0 ? max(0.0, $keep - $age) : null;
        if ($bySize !== null && ($byAge === null || $bySize <= $byAge)) $first = [$bySize, t('sys_fights_by_size')];
        elseif ($byAge !== null) $first = [$byAge, t('sys_fights_by_age')];
        else $first = null;
        if ((int) $r['fights'] === 0) $left = t('sys_fights_empty');
        elseif ($first === null) $left = t('sys_fights_no_guess');
        elseif ($first[0] < 1) $left = t('sys_fights_trims', $first[1]);
        else $left = t('sys_fights_left', fmt_num(floor($first[0])), $first[1]);
        $c['lines'][] = sys_line(sys_server_name((int) $r['server_id']), implode(' · ', $parts) . ' · ' . $left,
            (int) $r['enabled'] === 1 ? 'ok' : 'off', (int) $r['enabled'] === 1 ? t('sys_on') : t('sys_off'));
    }
    if (!$c['lines']) return $c;
    $c['state'] = $on > 0 ? ($lost > 0 ? 'warn' : 'ok') : 'off';
    $c['said'] = $on > 0 ? ($lost > 0 ? t('sys_check') : t('sys_ok')) : t('sys_off');
    $c['nums'] = [[t('sys_fights_on'), $on], [t('sys_fights_lost'), fmt_num($lost)]];
    if ($lost > 0) $c['hint'] = t('sys_fights_lost_hint');
    return $c;
}

// ---------------- IDEA-02 and 03: AntiFake ----------------

function sys_af_off(string $id, string $icon, string $title): ?array
{
    if (af_cfg()) return null;
    $c = sys_card($id, $icon, $title, 'off', t('sys_off'));
    $c['link'] = [url(['p' => 'admin', 'a' => 'af']), t('af_menu_antifake')];
    return $c;
}

// each game server: its last exchange with the shared database, and the worker of the index
function sys_af_servers(): array
{
    if ($off = sys_af_off('af_servers', 'af_system', t('sys_af_servers_title'))) return $off;
    $st = af_state();
    $c = sys_card('af_servers', 'af_system', t('sys_af_servers_title'), 'ok', t('sys_ok'));
    $c['link'] = [url(['p' => 'admin', 'a' => 'afsystem']), t('af_menu_afsystem')];
    $running = 0;
    $total = 0;
    $behind = false;
    foreach ($st['servers'] as $s) {
        if ($s['retired'] || !$s['published']) continue;
        $total++;
        $ok = (bool) $s['running'];
        $running += $ok ? 1 : 0;
        $behind = $behind || !$ok;
        $name = $s['name'] !== '' ? $s['name'] . ' #' . $s['id'] : '#' . $s['id'];
        $c['lines'][] = sys_line($name, $s['seen_age'] === null ? t('sys_never') : t('sys_ago', sys_age((int) $s['seen_age'])),
            $ok ? 'ok' : 'warn', $ok ? t('sys_ok') : t('sys_behind'));
    }
    $c['nums'] = [[t('sys_af_running'), $running . ' / ' . $total], [t('sys_af_worker'), $st['beat_age'] === null ? t('sys_never') : t('sys_ago', sys_age((int) $st['beat_age']))]];
    if ($st['code'] !== 'ok') {
        $c['state'] = in_array($st['code'], ['panel_db_down', 'down', 'no_tables', 'no_index_tables', 'worker_never_ran', 'worker_down'], true) ? 'bad' : 'warn';
        $c['said'] = t('sys_problem');
        $c['hint'] = t('af_state_' . $st['code'], (string) intdiv((int) ($st['beat_age'] ?? 0), 60));
    } elseif ($behind) {
        $c['state'] = 'warn';
        $c['said'] = t('sys_check');
        $c['hint'] = t('sys_af_behind_hint');
    }
    return $c;
}

// the archive: since when it is whole and the days it cannot vouch for (the gaps by kind: 1 a history the game cut,
// 2 a break of the worker), with the accounts held
function sys_af_archive(): array
{
    if ($off = sys_af_off('af_archive', 'archive', t('sys_af_archive_title'))) return $off;
    $st = af_state();
    $a = $st['a'];
    $c = sys_card('af_archive', 'archive', t('sys_af_archive_title'), 'ok', t('sys_ok'));
    $c['link'] = [url(['p' => 'admin', 'a' => 'afsystem']), t('af_menu_afsystem')];
    $full = (string) ($a['full_from']['note'] ?? '');
    $held = (int) ($a['held']['value'] ?? 0);
    $gaps = [];
    try {
        foreach (afq_rows('SELECT kind, COUNT(*) AS n, MIN(from_day) AS f, MAX(to_day) AS t FROM afa_gaps GROUP BY kind ORDER BY kind') as $g) $gaps[(int) $g['kind']] = $g;
    } catch (Throwable $e) {
        // no archive tables yet: the card says what afa_state says
    }
    $c['nums'] = [[t('sys_af_full_from'), $full !== '' ? fmt_date($full, false) : '-'], [t('sys_af_held'), fmt_num($held)]];
    foreach ($gaps as $kind => $g) {
        $c['lines'][] = sys_line(t($kind === 1 ? 'sys_af_gap_cut' : 'sys_af_gap_break'), t('sys_af_gap_days', fmt_num((int) $g['n']), fmt_date((string) $g['f'], false), fmt_date((string) $g['t'], false)));
    }
    $paused = array_values(array_filter($st['warnings'], static fn(array $w): bool => $w[0] === 'archive_paused'));
    if ($paused || $held > 0 || $gaps) {
        $c['state'] = 'warn';
        $c['said'] = t('sys_check');
        $c['hint'] = $paused ? t('sys_af_paused_hint') : t('sys_af_gaps_hint');
    }
    if ($st['code'] === 'not_configured' || $st['code'] === 'panel_db_down') {
        $c['state'] = 'bad';
        $c['said'] = t('sys_problem');
    }
    return $c;
}

// ---------------- IDEA-24: the decisions of the panel in the game ----------------

// the decisions of runs and of maps, the requests of settings.ini and those of AntiFake: what waits for the game, the
// oldest of it, what the game refused (30 days: an answer other than "ok: ..." or "done: ...", so "refused: ..." and
// "failed: ...") and how long it took them (the median)
function sys_decisions(): array
{
    $c = sys_card('decisions', 'check', t('sys_decisions_title'), 'ok', t('sys_ok'));
    $since = 30 * 86400;
    $sources = [];
    foreach (['zs_climb_decisions' => 'sys_dec_climb', 'zs_settings_requests' => 'sys_dec_settings'] as $table => $label) {
        if (!has_table($table)) continue;
        $r = row("SELECT COUNT(*) AS n, SUM(applied_at IS NULL) AS waiting, MIN(CASE WHEN applied_at IS NULL THEN UNIX_TIMESTAMP(created_at) END) AS oldest,
            SUM(applied_at IS NOT NULL AND COALESCE(result, '') NOT LIKE 'done%' AND COALESCE(result, '') NOT LIKE 'ok%' AND COALESCE(result, '') <> '') AS refused
            FROM $table WHERE created_at >= FROM_UNIXTIME(?)", [time() - $since]);
        $delays = array_map('intval', array_column(rows("SELECT TIMESTAMPDIFF(SECOND, created_at, applied_at) AS d FROM $table
            WHERE applied_at IS NOT NULL AND created_at >= FROM_UNIXTIME(?) ORDER BY id DESC LIMIT 500", [time() - $since]), 'd'));
        $sources[$label] = [(int) ($r['n'] ?? 0), (int) ($r['waiting'] ?? 0), (int) ($r['oldest'] ?? 0), (int) ($r['refused'] ?? 0), sys_percentiles($delays)[0]];
    }
    if (af_cfg()) {
        try {
            $rows = afq_rows('SELECT id, created_at, applied_at, result FROM af_web_requests WHERE created_at >= ? ORDER BY id DESC LIMIT 500', [gmdate('Y-m-d H:i:s', time() - $since)]);
            $waiting = 0;
            $oldest = 0;
            $refused = 0;
            $delays = [];
            foreach ($rows as $r) {
                $ans = af_req_answer($r);
                $at = (int) af_req_epoch((string) $r['created_at']);
                if ($ans['open']) {
                    $waiting++;
                    $oldest = $oldest === 0 ? $at : min($oldest, $at);
                } elseif (!$ans['done']) {
                    $refused++;
                }
                if ($r['applied_at'] !== null) $delays[] = max(0, (int) af_req_epoch((string) $r['applied_at']) - $at);
            }
            $sources['sys_dec_af'] = [count($rows), $waiting, $oldest, $refused, sys_percentiles($delays)[0]];
        } catch (Throwable $e) {
            // AntiFake without the table of its requests: no line of it
        }
    }
    if (!$sources) {
        $c['state'] = 'off';
        $c['said'] = t('sys_off');
        return $c;
    }
    $waitAll = 0;
    $oldAll = 0;
    $refAll = 0;
    foreach ($sources as $label => [$n, $waiting, $oldest, $refused, $median]) {
        $waitAll += $waiting;
        $refAll += $refused;
        if ($waiting > 0) $oldAll = max($oldAll, time() - $oldest);
        $text = t('sys_dec_line', fmt_num($n), fmt_num($waiting), fmt_num($refused)) . ($n > $waiting ? ' · ' . t('sys_dec_median', sys_age($median)) : '');
        $late = $waiting > 0 && time() - $oldest > SYS_DECISION_OLD;
        $c['lines'][] = sys_line(t($label), $text, $late ? 'warn' : 'ok', $late ? t('sys_ago', sys_age(time() - $oldest)) : '');
    }
    $c['nums'] = [[t('sys_waiting'), fmt_num($waitAll)], [t('sys_oldest'), $waitAll > 0 ? sys_age($oldAll) : '-'], [t('sys_dec_refused'), fmt_num($refAll)]];
    if ($waitAll > 0 && $oldAll > SYS_DECISION_OLD) {
        $c['state'] = 'warn';
        $c['said'] = t('sys_check');
        $c['hint'] = t('sys_dec_hint');
    }
    return $c;
}

// ---------------- IDEA-17: the queues ----------------

// what waits for an admin or a moderator: its count and the age of the oldest
function sys_queues(): array
{
    $c = sys_card('queues', 'inbox', t('sys_queues_title'), 'ok', t('sys_ok'));
    $queues = [
        ['sys_q_runs', 'zs_climb_runs', "status = 'pending'", 'UNIX_TIMESTAMP(MIN(run_date))', ['p' => 'admin']],
        ['sys_q_run_reports', 'zs_web_run_reports', "status = 'open'", 'UNIX_TIMESTAMP(MIN(created))', ['p' => 'admin', 'a' => 'reports']],
        ['sys_q_map_reports', 'zs_web_map_reports', "status = 'open'", 'UNIX_TIMESTAMP(MIN(created))', ['p' => 'admin', 'a' => 'reports']],
        ['sys_q_content', 'zs_web_content_reports', "status = 'open'", 'MIN(created)', ['p' => 'moderate']],
        ['sys_q_requests', 'zs_web_requests', "state = 'open'", 'MIN(created)', ['p' => 'admin', 'a' => 'maplist']],
        ['sys_q_tele', 'zs_web_tele_sets', "state = 'proposed'", 'MIN(created)', null],
    ];
    $total = 0;
    $oldAll = 0;
    foreach ($queues as [$label, $table, $where, $oldest, $link]) {
        if (!has_table($table)) continue;
        $r = row("SELECT COUNT(*) AS n, $oldest AS o FROM $table WHERE $where");
        $n = (int) ($r['n'] ?? 0);
        $age = $n > 0 && (int) ($r['o'] ?? 0) > 0 ? time() - (int) $r['o'] : 0;
        $total += $n;
        $oldAll = max($oldAll, $age);
        $text = $n > 0 ? t('sys_q_line', fmt_num($n), sys_age($age)) : t('sys_q_empty');
        $old = $age > SYS_QUEUE_OLD;
        $c['lines'][] = '<li><strong>' . ($link ? '<a href="' . h(url($link)) . '">' . h(t($label)) . '</a>' : h(t($label))) . '</strong><span>' . h($text) . '</span>'
            . ($old ? '<span class="badge warn">' . h(t('sys_check')) . '</span>' : '') . '</li>';
    }
    $c['nums'] = [[t('sys_waiting'), fmt_num($total)], [t('sys_oldest'), $total > 0 ? sys_age($oldAll) : '-']];
    if ($oldAll > SYS_QUEUE_OLD) {
        $c['state'] = 'warn';
        $c['said'] = t('sys_check');
        $c['hint'] = t('sys_q_hint');
    }
    return $c;
}

// ---------------- IDEA-20: the materials of the runs ----------------

// the approved runs of the last SYS_MEDIA_DAYS days: with a replay (zs_climb_replays), with their own demo
// (zs_climb_demos), both; the newest without one of them. A run without a demo of the server (runs.demo empty) was
// not recorded: no gap of the export, counted apart
function sys_media(): array
{
    $c = sys_card('media', 'demo', t('sys_media_title'), 'ok', t('sys_ok'));
    if (!has_table('zs_climb_runs') || !has_table('zs_climb_replays') || !has_table('zs_climb_demos')) {
        $c['state'] = 'off';
        $c['said'] = t('sys_off');
        return $c;
    }
    $from = date('Y-m-d H:i:s', time() - SYS_MEDIA_DAYS * 86400);
    $join = 'FROM zs_climb_runs r LEFT JOIN zs_climb_replays p ON p.server_id = r.server_id AND p.run_id = r.run_id AND p.bytes > 0
        LEFT JOIN zs_climb_demos d ON d.server_id = r.server_id AND d.run_id = r.run_id AND d.bytes > 0';
    $where = "WHERE r.status = 'approved' AND r.run_date >= ?";
    $s = row("SELECT COUNT(*) AS n, SUM(p.run_id IS NOT NULL) AS rep, SUM(d.run_id IS NOT NULL) AS dem,
        SUM(p.run_id IS NOT NULL AND d.run_id IS NOT NULL) AS both_, SUM(COALESCE(r.demo, '') = '') AS unrecorded $join $where", [$from]);
    $n = (int) ($s['n'] ?? 0);
    $c['nums'] = [[t('sys_media_runs', SYS_MEDIA_DAYS), fmt_num($n)], [t('sys_media_both'), fmt_num((int) ($s['both_'] ?? 0))],
        [t('sys_media_replay'), fmt_num((int) ($s['rep'] ?? 0))], [t('sys_media_demo'), fmt_num((int) ($s['dem'] ?? 0))]];
    if ((int) ($s['unrecorded'] ?? 0) > 0) $c['nums'][] = [t('sys_media_unrecorded'), fmt_num((int) $s['unrecorded'])];
    $gaps = rows("SELECT r.server_id, r.run_id, r.map_name, p.run_id IS NOT NULL AS rep, d.run_id IS NOT NULL AS dem, COALESCE(r.demo, '') <> '' AS rec $join $where
        AND (p.run_id IS NULL OR (d.run_id IS NULL AND COALESCE(r.demo, '') <> '')) ORDER BY r.run_date DESC LIMIT 6", [$from]);
    foreach ($gaps as $g) {
        // a run the server did not record has no demo to miss
        $noDemo = !(int) $g['dem'] && (int) $g['rec'];
        $miss = !(int) $g['rep'] && $noDemo ? t('sys_media_no_both') : (!(int) $g['rep'] ? t('sys_media_no_replay') : t('sys_media_no_demo'));
        $c['lines'][] = '<li><strong><a href="' . h(url(['p' => 'run', 'run' => (int) $g['run_id'], 's' => (int) $g['server_id']])) . '">#' . (int) $g['run_id'] . '</a></strong><span>'
            . h((string) $g['map_name']) . '</span><span class="badge warn">' . h($miss) . '</span></li>';
    }
    if ($gaps) {
        $c['state'] = 'warn';
        $c['said'] = t('sys_check');
        $c['hint'] = t('sys_media_hint');
    } elseif ($n === 0) {
        $c['state'] = 'off';
        $c['said'] = t('sys_none');
    }
    return $c;
}

// ---------------- IDEA-23: the mail ----------------

// the queue of zs_web_mail: waiting and its oldest, failed in a day, and how long the mail of a week took to be handed
// to the mail server (median and 90th percentile of sent - created: not a delivery to the box)
function sys_mail(): array
{
    $c = sys_card('mail', 'messages', t('sys_mail_title'), 'ok', t('sys_ok'));
    $c['link'] = [url(['p' => 'admin', 'a' => 'mail']), t('mail_admin_title')];
    if (!has_table('zs_web_mail')) {
        $c['state'] = 'off';
        $c['said'] = t('sys_off');
        return $c;
    }
    $now = time();
    $r = row('SELECT SUM(state = ?) AS waiting, MIN(CASE WHEN state = ? THEN created END) AS oldest, SUM(state = ? AND created >= ?) AS failed
        FROM zs_web_mail WHERE created >= ?', [MAIL_WAIT, MAIL_WAIT, MAIL_FAILED, $now - 86400, $now - 7 * 86400]);
    [$median, $p90] = sys_percentiles(array_map('intval', array_column(rows('SELECT sent - created AS d FROM zs_web_mail WHERE state = ? AND created >= ? ORDER BY id DESC LIMIT 2000',
        [MAIL_SENT, $now - 7 * 86400]), 'd')));
    $waiting = (int) ($r['waiting'] ?? 0);
    $age = $waiting > 0 ? $now - (int) $r['oldest'] : 0;
    $failed = (int) ($r['failed'] ?? 0);
    $c['nums'] = [[t('sys_waiting'), fmt_num($waiting)], [t('sys_oldest'), $waiting > 0 ? sys_age($age) : '-'], [t('sys_mail_failed'), fmt_num($failed)],
        [t('sys_mail_time'), sys_age($median) . ' / ' . sys_age($p90)]];
    if ($age > SYS_MAIL_OLD || $failed > 0) {
        $c['state'] = 'warn';
        $c['said'] = t('sys_check');
        $c['hint'] = t($age > SYS_MAIL_OLD ? 'sys_mail_hint' : 'sys_mail_failed_hint');
    }
    return $c;
}

// ---------------- IDEA-18: the shared map files ----------------

// each server of the group: whether its worker has the last setting of the website in force (map_files_in_step), and
// the problems of its last check
function sys_shared(): array
{
    $c = sys_card('shared', 'box', t('sys_shared_title'), 'ok', t('sys_ok'));
    $c['link'] = [url(['p' => 'admin', 'a' => 'servers']) . '#map-files', t('network_servers')];
    $registry = registered_servers();
    $shared = array_values(array_filter(map_files_shared(), static fn(int $s): bool => isset($registry[$s]) && rotation_dir($s) !== null));
    if (count($shared) < 2) {
        $c['state'] = 'off';
        $c['said'] = t('sys_off');
        $c['hint'] = '';
        return $c;
    }
    $names = array_map(static fn(array $s): string => (string) $s['name'], $registry);
    $behind = 0;
    $problems = 0;
    foreach ($shared as $sid) {
        $ok = map_files_worker_ok($sid);
        $step = $ok && map_files_in_step($sid, $shared);
        $issues = count(map_files_state($sid, $shared[0], $names)[3]);
        $problems += $issues;
        $behind += $step ? 0 : 1;
        $text = !$ok ? t('sys_shared_no_worker') : ($step ? t('sys_shared_in_step') : t('sys_shared_waiting'));
        if ($issues > 0) $text .= ' · ' . t('sys_shared_issues', $issues);
        $c['lines'][] = sys_line(($names[$sid] ?? '') !== '' ? $names[$sid] . ' #' . $sid : '#' . $sid, $text, $step && $issues === 0 ? 'ok' : 'warn',
            $step && $issues === 0 ? t('sys_ok') : t('sys_check'));
    }
    $c['nums'] = [[t('sys_shared_servers'), count($shared)], [t('sys_shared_behind'), $behind]];
    if ($behind > 0 || $problems > 0) {
        $c['state'] = 'warn';
        $c['said'] = t('sys_check');
        $c['hint'] = t($behind > 0 ? 'sys_shared_hint' : 'sys_shared_issues_hint');
    }
    return $c;
}

// ---------------- 7.15.0 (IDEA-19): what given limits would delete today, counted only ----------------

const SYS_LP_READ = 200000;         // the most fights one preview reads
const SYS_LP_CHUNK = 5000;
const SYS_LP_ROW_COST = 400;        // FL_ROW_COST of the library: the bytes of a row besides its detail
const SYS_LP_SHARE = 0.70;          // FL_BUDGET_SHARE: of the size the counted bytes may fill
const SYS_LP_PASS = 500;            // FL_CLEAN_MAX: fights one pass deletes

// the fights of a server the library would delete with these limits, by its rule (TFightWriter.Clean): the oldest
// first while the counted bytes are over the budget or the fight is older than the days; both limits must be above 0
function sys_lp_fights(int $sid, int $keep, int $mb): array
{
    $st = row('SELECT fights, bytes FROM zs_fight_state WHERE server_id = ?', [$sid]);
    $out = ['fights' => (int) ($st['fights'] ?? 0), 'used' => (int) ($st['bytes'] ?? 0) + SYS_LP_ROW_COST * (int) ($st['fights'] ?? 0),
        'budget' => (int) round($mb * 1048576 * SYS_LP_SHARE), 'gone' => 0, 'bytes' => 0, 'kept' => '', 'more' => false, 'paused' => $keep <= 0 || $mb <= 0];
    if ($out['paused'] || $out['fights'] <= 0) return $out;
    $cut = (string) val('SELECT NOW() - INTERVAL ? DAY', [$keep]);
    $used = $out['used'];
    $last = 0;
    $read = 0;
    while (true) {
        $rows = rows('SELECT fight_id, at_time, bytes FROM zs_fights WHERE server_id = ? AND fight_id > ? ORDER BY fight_id LIMIT ' . SYS_LP_CHUNK, [$sid, $last]);
        foreach ($rows as $r) {
            if ($used <= $out['budget'] && (string) $r['at_time'] >= $cut) {
                $out['kept'] = (string) $r['at_time'];
                return $out;
            }
            $used -= (int) $r['bytes'] + SYS_LP_ROW_COST;
            $out['gone']++;
            $out['bytes'] += (int) $r['bytes'] + SYS_LP_ROW_COST;
            $last = (int) $r['fight_id'];
        }
        $read += count($rows);
        if (count($rows) < SYS_LP_CHUNK) return $out;
        if ($read >= SYS_LP_READ) {
            $out['more'] = true;
            return $out;
        }
    }
}

function sys_limits_preview(): string
{
    $servers = has_table('zs_fight_state') ? rows('SELECT server_id, keep_days, limit_mb FROM zs_fight_state WHERE enabled = 1 OR fights > 0 ORDER BY server_id') : [];
    $arch = false;
    try {
        $arch = af_cfg() && af_archive_on();
    } catch (Throwable $e) {
        $arch = false;
    }
    if (!$servers && !$arch) return '';
    $sid = get_int('lps', $servers ? (int) $servers[0]['server_id'] : 0);
    $cur = [];
    foreach ($servers as $s) if ((int) $s['server_id'] === $sid) $cur = $s;
    $keep = get_int('lpk', (int) ($cur['keep_days'] ?? 0));
    $mb = get_int('lpm', (int) ($cur['limit_mb'] ?? 0));
    $afDays = get_int('lpa', 365);
    $out = '<section class="card sys-preview" id="sys-preview"><h2>' . site_icon('filters') . h(t('sys_lp_title')) . '</h2><p class="dim small">' . h(t('sys_lp_lead')) . '</p>'
        . '<form class="toolbar" method="get" action="' . h(base_path() . 'index.php') . '#sys-preview"><input type="hidden" name="p" value="admin"><input type="hidden" name="a" value="system">'
        . '<input type="hidden" name="lp" value="1">';
    if ($servers) {
        $out .= '<label>' . h(t('sys_lp_server')) . '<select name="lps">';
        foreach ($servers as $s) $out .= '<option value="' . (int) $s['server_id'] . '"' . ((int) $s['server_id'] === $sid ? ' selected' : '') . '>' . h(sys_server_name((int) $s['server_id'])) . '</option>';
        $out .= '</select></label><label>' . h(t('sys_lp_keep')) . '<input type="number" name="lpk" min="0" max="36500" value="' . $keep . '"></label>'
            . '<label>' . h(t('sys_lp_mb')) . '<input type="number" name="lpm" min="0" max="1000000" value="' . $mb . '"></label>';
    }
    if ($arch) $out .= '<label>' . h(t('sys_lp_afdays')) . '<input type="number" name="lpa" min="1" max="36500" value="' . $afDays . '"></label>';
    $out .= '<button type="submit">' . site_icon('filters') . h(t('sys_lp_go')) . '</button></form>';
    if (get_int('lp') !== 1) return $out . '</section>';
    $mbText = static fn(int $b): string => fmt_num($b / 1048576, 1) . ' MB';
    $out .= '<ul class="sys-lp-results">';
    if ($cur) {
        $f = sys_lp_fights($sid, max(0, $keep), max(0, $mb));
        if ($f['paused']) $out .= '<li>' . h(t('sys_lp_paused')) . '</li>';
        else {
            $out .= '<li><strong>' . h(t('sys_lp_fights', fmt_num($f['gone']), $mbText($f['bytes']), $f['kept'] !== '' ? substr($f['kept'], 0, 16) : '—')) . '</strong>'
                . ($f['gone'] > 0 ? ' ' . h(t('sys_lp_passes', fmt_num(min($f['gone'], SYS_LP_PASS)), fmt_num((int) ceil($f['gone'] / SYS_LP_PASS)))) : '')
                . '<br><span class="dim small">' . h(t('sys_lp_now', fmt_num($f['fights']), $mbText($f['used']), $mbText($f['budget']))) . '</span>'
                . ($f['more'] ? '<br><span class="dim small">' . h(t('sys_lp_more', fmt_num(SYS_LP_READ))) . '</span>' : '') . '</li>';
        }
    }
    if ($arch) {
        $afDays = max(1, $afDays);
        $gone = (int) afq_val('SELECT COUNT(*) FROM afa_visits WHERE started < NOW() - INTERVAL ? DAY', [$afDays]);
        $kept = (string) (afq_val('SELECT MIN(started) FROM afa_visits WHERE started >= NOW() - INTERVAL ? DAY', [$afDays]) ?? '');
        $out .= '<li><strong>' . h(t('sys_lp_visits', fmt_num($gone), $kept !== '' ? substr($kept, 0, 16) : '—')) . '</strong></li>';
    }
    return $out . '</ul></section>';
}
