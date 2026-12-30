<?php
declare(strict_types=1);

// the shared map files of the servers of one machine (tools/map_share.py). The admin makes the map files of a
// server "Own" or "Shared" in Admin → Servers (data/map-files.json); the website sends the setting to the rotation
// workers as jobs and names the servers only by their IDs. Each worker says who it is (worker.json of its exchange
// directory) and how its check or linking goes (share.json): the card under the list of servers shows both. The
// lead keeps every file of the shared servers (it takes in, as links, the files only the others have) and the workers
// link by themselves when files come or go; a stop from the card pauses that until a linking from the card.

const MAP_FILES_VERSION = '7.5.2';
const MAP_FILES_STALE = 180;

// the IDs of the servers set to shared, sorted: only servers of the list with a folder of their rotation (one that left
// the list of servers drops out of the card, the buttons and the next setting alike)
function map_files_shared(): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) (map_files_data()['shared'] ?? [])), 'map_files_server_ok')));
    sort($ids);
    return $ids;
}

function map_files_server_ok(int $sid): bool
{
    return $sid > 0 && rotation_dir($sid) !== null;
}

// the server whose rotation takes the map packages sent on the pages of $sid: the lead of the shared map files
// (the lowest ID of the shared servers) while $sid shares them, else $sid itself. The lead's folders hold every shared
// file; its approval installs the chosen maps on the other shared servers too, where they become links to its files.
function map_files_upload_target(int $sid): int
{
    $shared = map_files_shared();
    return count($shared) > 1 && in_array($sid, $shared, true) ? $shared[0] : $sid;
}

// where the map packages sent on the pages of the servers $sids go: [target server => the servers of $sids that
// send there], targets with a folder of their rotation only, by their IDs. A server that shares its map files sends to
// the lead of the shared ones, so the page of every shared server and the view of several servers take packages;
// whether this visitor may send one is the target's upload policy (pages/map-packages.php rotation_upload_form).
function map_files_upload_targets(array $sids): array
{
    $out = [];
    foreach ($sids as $sid) {
        $to = map_files_upload_target((int) $sid);
        if (rotation_dir($to) !== null) $out[$to][] = (int) $sid;
    }
    ksort($out);
    return $out;
}

// The servers $sids by the map files they stand on: [the server whose folder has them => the servers of $sids on it]. Servers
// with shared map files stand on the files of their lead, every other one on its own.
function map_files_groups(array $sids): array
{
    $out = [];
    foreach ($sids as $sid) $out[map_files_upload_target((int) $sid)][] = (int) $sid;
    ksort($out);
    return $out;
}

// the other shared servers of a lead (its approval of a package ticks them at once); [] for any other server
function map_files_members(int $sid): array
{
    $shared = map_files_shared();
    return count($shared) > 1 && $shared[0] === $sid ? array_slice($shared, 1) : [];
}

// the time of a job in milliseconds: the setting's revision, and when a job was queued (a check or a linking queued
// before a Stop does not start after it)
function map_files_ms(): int
{
    return (int) floor(microtime(true) * 1000);
}

function map_files_data(): array
{
    return read_json_file(site_state_path('map-files.json'), [], 4);
}

// a change of data/map-files.json under a lock: two admins saving at once do not lose a change
function map_files_change(callable $change): array
{
    $lock = fopen(site_state_path('map-files.lock'), 'c');
    if ($lock === false) throw new RuntimeException('Cannot open map-files.lock');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock map-files.lock');
        $data = $change(map_files_data());
        write_site_file('map-files.json', json_encode($data, JSON_THROW_ON_ERROR));
        return $data;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// worker.json of the server's rotation worker (null: no folder of its rotation, or the worker has not started)
function map_files_worker(int $sid): ?array
{
    $dir = rotation_dir($sid);
    if ($dir === null || !is_file($dir . '/worker.json')) return null;
    $info = read_json_file($dir . '/worker.json', [], 4);
    return $info ?: null;
}

// whether the worker of the server can share its files: 7.5.2 or later, in the exchange directory of this server
function map_files_worker_ok(int $sid, ?array $info = null): bool
{
    $info ??= map_files_worker($sid);
    return $info !== null && version_compare((string) ($info['version'] ?? '0'), MAP_FILES_VERSION, '>=')
        && in_array('share', (array) ($info['actions'] ?? []), true) && (int) ($info['sid'] ?? 0) === $sid;
}

function map_files_status(int $sid): array
{
    $dir = rotation_dir($sid);
    return $dir === null ? [] : read_json_file($dir . '/share.json', [], 6);
}

// sends a job of the shared files to the workers of the servers; remembers the job of each (the card shows a job that
// waits in the inbox, and an error the worker answered)
function map_files_send(array $sids, array $job): array
{
    $sent = [];
    $job = ['action' => 'share'] + $job + ['queued_ms' => map_files_ms()];
    foreach ($sids as $sid) {
        $dir = rotation_dir((int) $sid);
        if ($dir !== null) $sent[(int) $sid] = rotation_queue($dir, $job);
    }
    if ($sent) {
        map_files_change(static function (array $data) use ($sent): array {
            $jobs = is_array($data['jobs'] ?? null) ? $data['jobs'] : [];
            foreach ($sent as $sid => $id) $jobs[(string) $sid] = $id;
            $data['jobs'] = $jobs;
            return $data;
        });
    }
    return $sent;
}

// the list a worker of the server should have in force while $now are shared (a server out of it shares nothing)
function map_files_want(int $sid, array $now): array
{
    return count($now) > 1 && in_array($sid, $now, true) ? $now : [];
}

// whether the worker of the server has the setting of the website in force (its share.json); a worker that cannot
// take the setting yet counts as in step (its job waits for it)
function map_files_in_step(int $sid, array $now): bool
{
    if (!map_files_worker_ok($sid)) return true;
    $have = array_values(array_map('intval', (array) (map_files_status($sid)['shared'] ?? [])));
    return $have === map_files_want($sid, $now);
}

// the setting of one server; the workers of the servers shared before and now learn the new list (a server left
// alone shares nothing). The same setting again is sent again only when a worker does not have it in force (a job it
// answered with an error, a server that left the list of servers). Returns whether anything was sent.
function map_files_set(int $sid, bool $shared): bool
{
    $before = map_files_shared();
    if (in_array($sid, $before, true) === $shared) {
        $now = $before;
        $targets = array_values(array_unique(array_merge($before, [$sid])));
        if (array_filter($targets, static fn(int $s): bool => !map_files_in_step($s, $now)) === []) return false;
        $rev = (int) (map_files_data()['rev'] ?? 0);
    } else {
        $data = map_files_change(static function (array $data) use ($sid, $shared): array {
            $ids = array_map('intval', (array) ($data['shared'] ?? []));
            $ids = $shared ? array_merge($ids, [$sid]) : array_diff($ids, [$sid]);
            $ids = array_values(array_unique(array_filter($ids, 'map_files_server_ok')));
            sort($ids);
            $data['shared'] = $ids;
            // the order of the settings for the workers (one that arrives after a newer one is left out); it never goes
            // back, and stays above the time of the change if the file is ever made anew
            $data['rev'] = max((int) ($data['rev'] ?? 0) + 1, map_files_ms());
            return $data;
        });
        $now = array_values(array_map('intval', (array) $data['shared']));
        $rev = (int) $data['rev'];
        $targets = array_values(array_unique(array_merge($before, $now, [$sid])));
    }
    map_files_send($targets, ['op' => 'set', 'rev' => $rev, 'lead' => count($now) > 1 ? $now[0] : null, 'shared' => count($now) > 1 ? $now : []]);
    rotation_log($sid, ['what' => 'files', 'shared' => $shared]);
    return true;
}

// the cell "Map files" of a server's row in the list of servers ($form: the id of the row's form)
function map_files_cell(int $sid, string $name, string $form): string
{
    $info = map_files_worker($sid);
    if (!map_files_worker_ok($sid, $info)) {
        // a worker before 7.5.2 writes no worker.json, but its catalog shows it ran
        $dir = rotation_dir($sid);
        $ran = $dir !== null && is_file($dir . '/catalog.json');
        $old = $info === null ? $ran : version_compare((string) ($info['version'] ?? '0'), MAP_FILES_VERSION, '<');
        $why = t($old ? 'mf_old_worker' : ($info === null ? 'mf_no_worker' : 'mf_bad_dir'));
        return '<span class="dim small registry-files-off">' . h($why) . '</span>';
    }
    $on = in_array($sid, map_files_shared(), true);
    return '<select name="files" form="' . h($form) . '" aria-label="' . h(t('mf_select', $name)) . '" title="' . h(t('mf_col_help')) . '">'
        . '<option value="own"' . ($on ? '' : ' selected') . '>' . h(t('mf_own')) . '</option>'
        . '<option value="shared"' . ($on ? ' selected' : '') . '>' . h(t('mf_shared')) . '</option></select>';
}

// a server on the card: [the words of its state, its <progress> while a task runs, numbers, problems, waiting or running]
function map_files_state(int $sid, int $lead, array $names): array
{
    $dir = rotation_dir($sid);
    $status = map_files_status($sid);
    $jobs = (array) (map_files_data()['jobs'] ?? []);
    $job = (string) ($jobs[(string) $sid] ?? '');
    $waitFile = null;
    if ($dir !== null && preg_match('/^[a-f0-9]{32}$/D', $job)) {
        foreach (['.json', '.work'] as $suffix) {
            if (is_file($dir . '/inbox/' . $job . $suffix)) $waitFile = $dir . '/inbox/' . $job . $suffix;
        }
    }
    $waiting = $waitFile !== null;
    $problems = array_map(static fn($p): string => map_check_error_text((string) $p), (array) ($status['problems'] ?? []));
    $answer = $dir !== null && preg_match('/^[a-f0-9]{32}$/D', $job) ? read_json_file($dir . '/jobs/' . $job . '.json', [], 4) : [];
    if (($answer['status'] ?? '') === 'error') $problems[] = map_check_error_text((string) ($answer['message'] ?? ''));
    // a job nobody takes (the worker stopped): said once, and the card stops reloading itself
    $age = $waiting ? time() - (int) @filemtime($waitFile) : 0;
    $stuck = $waiting && $age > MAP_FILES_STALE;
    if ($stuck) $problems[] = t('mf_job_stale', fmt_hours($age));
    // the worker does not have the setting of the website in force (no job of it waits)
    if (!$waiting && !map_files_in_step($sid, map_files_shared())) $problems[] = t('mf_out_of_step');
    $task = is_array($status['task'] ?? null) ? $status['task'] : null;
    $busy = $waiting && !$stuck;
    $progress = '';
    $numbers = [];
    $isLead = $sid === $lead;
    $state = $isLead ? t('mf_lead') : t('mf_member', $names[$lead] ?? ('#' . $lead));
    // the lead has tasks of its own (it takes in the files only the other servers have); a task of the other
    // role (from before the setting changed) is not this server's state any more
    if ($task !== null && (($task['role'] ?? 'member') === 'lead') !== $isLead) $task = null;
    if ($task !== null) {
        $op = ($task['op'] ?? '') === 'link' ? 'link' : 'check';
        $st = (string) ($task['status'] ?? '');
        $running = $st === 'running';
        $busy = $busy || $running;
        $word = $running ? t('mf_st_running_' . $op) : ($st === 'done' ? t('mf_st_done_' . $op) : ($st === 'failed' ? t('mf_st_failed') : t('mf_st_stopped')));
        if (!empty($task['auto'])) $word .= ' (' . t('mf_auto_run') . ')';
        $state .= ' · ' . $word;
        $n = static fn(string $k): int => (int) ($task[$k] ?? 0);
        $numbers[] = t($isLead ? 'mf_n_files_lead' : 'mf_n_files', fmt_num($running ? $n('done') : $n('total')) . ($running ? ' / ' . fmt_num($n('total')) : ''));
        if ($n('same')) $numbers[] = t('mf_n_same', fmt_num($n('same'))) . ' · ' . t('mf_would_free', allmaps_size_text($n('same_bytes')));
        if ($n('linked_before')) $numbers[] = t('mf_n_linked_before', fmt_num($n('linked_before')));
        if ($n('linked')) $numbers[] = t('mf_n_linked', fmt_num($n('linked'))) . ' · ' . t('mf_freed', allmaps_size_text($n('freed')));
        if ($n('conflicts')) $numbers[] = t('mf_n_conflicts', fmt_num($n('conflicts')));
        if ($n('only')) $numbers[] = t('mf_n_only', fmt_num($n('only')));
        if ($n('missing')) $numbers[] = t('mf_n_missing', fmt_num($n('missing')));
        if ($n('adopted')) $numbers[] = t('mf_n_adopted', fmt_num($n('adopted')));
        if ($n('case')) $numbers[] = t('mf_n_case', fmt_num($n('case')));
        if ($n('fresh')) $numbers[] = t('mf_n_fresh', fmt_num($n('fresh')));
        if ($n('skipped') + $n('names')) $numbers[] = t('mf_n_skipped', fmt_num($n('skipped') + $n('names')));
        if ($n('errors')) $numbers[] = t('mf_n_errors', fmt_num($n('errors')));
        $free = $task['free_after'] ?? $task['free_before'] ?? null;
        if (is_int($free)) $numbers[] = t('mf_disk', allmaps_size_text($free));
        $at = (int) ($task['finished'] ?? 0) ?: (int) ($status['updated'] ?? 0);
        if ($at > 0) $numbers[] = t('mf_when', date('Y-m-d H:i', $at));
        if ($running && time() - (int) ($status['updated'] ?? 0) > MAP_FILES_STALE) {
            $problems[] = t('mf_stale', fmt_hours(time() - (int) ($status['updated'] ?? 0)));
        }
        if ((string) ($task['message'] ?? '') !== '' && $st !== 'done') $problems[] = map_check_error_text((string) $task['message']);
        foreach ((array) ($task['reasons'] ?? []) as $r) $problems[] = map_check_error_text((string) $r);
        if ($running) $progress = '<progress max="' . max(1, $n('total')) . '" value="' . min($n('done'), max(1, $n('total'))) . '" aria-label="' . h($word) . '"></progress>';
    } else {
        $state .= ' · ' . t('mf_st_none');
    }
    // a stop from the panel pauses the automatic linking until a linking from the panel
    if (!empty($status['auto_paused'])) $numbers[] = t('mf_auto_paused');
    if ($waiting) $state .= ' · ' . t('mf_waiting');
    return [$state, $progress, $numbers, array_values(array_filter($problems, static fn(string $p): bool => $p !== '')), $busy];
}

// the card under the list of servers, while two servers or more share their files
function map_files_card(array $registry, array $target): string
{
    $shared = map_files_shared();
    if (count($shared) < 2) return '';
    $lead = $shared[0];
    $names = array_map(static fn(array $s): string => (string) $s['name'], $registry);
    $rows = '';
    $busy = false;
    foreach ($shared as $sid) {
        [$state, $progress, $numbers, $problems, $waiting] = map_files_state($sid, $lead, $names);
        $busy = $busy || $waiting;
        $rows .= '<li class="map-files-server"><strong>' . h($names[$sid] ?? ('#' . $sid)) . ' <small>#' . $sid . '</small></strong>'
            . '<span class="map-files-state">' . h($state) . '</span>' . $progress
            . ($numbers ? '<span class="map-files-numbers">' . implode('', array_map(static fn(string $n): string => '<span>' . h($n) . '</span>', $numbers)) . '</span>' : '')
            . ($problems ? '<ul class="map-files-problems">' . implode('', array_map(static fn(string $p): string => '<li>' . h($p) . '</li>', array_slice($problems, 0, 8))) . '</ul>' : '')
            . '</li>';
    }
    $button = static fn(string $action, string $icon, string $label, string $hint, string $confirm = ''): string =>
        '<form method="post" action="' . h(url($target) . '#map-files') . '"' . ($confirm !== '' ? ' data-confirm="' . h($confirm) . '" data-safe' : '') . '>' . csrf_field()
        . '<input type="hidden" name="action" value="' . $action . '"><button type="submit" class="btn small" title="' . h($hint) . '">' . site_icon($icon) . h($label) . '</button></form>';
    return '<section class="card map-files" id="map-files"' . ($busy ? ' data-refresh-wait="10"' : '') . '><h2>' . site_icon('box') . h(t('mf_title')) . '</h2>'
        . '<p class="dim">' . h(t('mf_help')) . '</p>' . more_text(t('mf_more')) . '<p class="note warn">' . site_icon('warning') . ' ' . h(t('mf_effects')) . '</p>'
        . '<ul class="map-files-list">' . $rows . '</ul>'
        . '<div class="map-files-actions">' . $button('shcheck', 'search', t('mf_check'), t('mf_check_hint'))
        . $button('shlink', 'link', t('mf_link'), t('mf_link_hint'), t('mf_link_q'))
        . ($busy ? $button('shstop', 'reject', t('mf_stop'), t('mf_stop')) : '') . '</div></section>';
}

// POST of the card: a check, a linking or a stop on every shared server (the lead too, which takes in the files
// only the other servers have; a worker before 7.5.4 answers that it is the lead)
function map_files_post(string $action, array $registry): void
{
    $op = ['shcheck' => 'check', 'shlink' => 'link', 'shstop' => 'stop'][$action] ?? '';
    $shared = map_files_shared();
    if ($op === '' || count($shared) < 2) {
        flash('bad', t('adm_bad_action'));
        return;
    }
    // the lead the website shows: a worker with another setting refuses the job instead of acting on its own one
    $sent = map_files_send($shared, $op === 'stop' ? ['op' => $op] : ['op' => $op, 'lead' => $shared[0]]);
    foreach (array_keys($sent) as $sid) rotation_log($sid, ['what' => 'share', 'op' => $op]);
    flash('ok', t('mf_queued', implode(', ', array_map(static fn(int $s): string => (string) ($registry[$s]['name'] ?? ('#' . $s)), array_keys($sent)))));
}
