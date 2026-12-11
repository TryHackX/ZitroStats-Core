<?php
// 7.4.0: the statistics of one map reset from the website. The admin's request is a row of zs_climb_decisions (run_id 0,
// action 'mapreset' with the map's name): the library of the server (7.4.0, climb module or not) takes it at its next
// pass of the copy, writes a backup first and then clears the map's counters, records and heat and the numbers of the
// players on it, as /resetmapstats does after /yes. The climb times and runs stay. The answer comes back into the row.
// 7.5.0: the reset of all maps is one of the operations of Admin → Server data (lib/server_ops.php), whose answers
// (admin_op_answer) these use too.
declare(strict_types=1);

function map_reset_ready(): bool
{
    return has_table('zs_climb_decisions') && has_column('zs_climb_decisions', 'map_name') && has_table('zs_maps');
}

// the newest reset of the map (one of it or of all maps), or of all maps when $map is ''
function map_reset_last(int $sid, string $map = ''): ?array
{
    static $seen = [];
    $key = $sid . "\n" . mb_strtolower($map, 'UTF-8');
    if (array_key_exists($key, $seen)) return $seen[$key];
    $sql = 'SELECT id, action, value, reason, map_name, admin, created_at, applied_at, result, ' . server_op_ages_sql()
        . ' FROM zs_climb_decisions WHERE server_id = ? AND run_id = 0 AND ';
    $row = $map === '' ? row($sql . "action = 'mapsreset' ORDER BY id DESC LIMIT 1", [$sid])
        : row($sql . "(action = 'mapsreset' OR (action = 'mapreset' AND map_name = ?)) ORDER BY id DESC LIMIT 1", [$sid, $map]);
    return $seen[$key] = $row;
}

// the server's answer in the words of the page: [badge class, text]
function map_reset_answer(array $d): array
{
    $a = admin_op_answer($d);
    // 7.7.0 (audit WWW-35): "done" only when the server said so; taken without an end is unknown, not done
    if ($a['state'] === 'done') {
        return ['ok', t($d['action'] === 'mapsreset' ? 'maps_reset_finished' : 'map_reset_finished', fmt_date($d['applied_at']))];
    }
    if ($a['class'] === 'info') return ['info', $a['text']];
    if ($a['state'] === 'expired' || $a['state'] === 'unknown') return ['warn', $a['text']];
    if ($a['state'] === 'refused') return ['bad', t('map_reset_refused', fmt_date($d['applied_at']), $a['detail'])];
    return ['bad', $a['text'] . ($a['detail'] !== '' ? ' (' . $a['detail'] . ')' : '')];
}

// the reset has not finished yet (sent, taken, or accepted and running)
function map_reset_waiting(?array $d): bool
{
    return $d !== null && admin_op_answer($d)['open'];
}

// the admin's button in the header of a map's page (a map with numbers), or a badge while a reset waits
function map_reset_action(int $sid, string $map): string
{
    if (!is_admin() || all_servers_view() || !map_reset_ready()) return '';
    $last = map_reset_last($sid, $map);
    if (map_reset_waiting($last)) {
        return '<span class="badge info map-reset-badge" title="' . h(map_reset_answer($last)[1]) . '">' . site_icon('pending') . ' '
            . h(t('map_reset_queued')) . '</span>';
    }
    $server = registered_servers()[$sid]['name'] ?? server_name();
    return '<form method="post" class="rotation-action map-reset" action="' . h(url(['s' => $sid, 'p' => 'admin', 'a' => 'mapreset'])) . '"'
        . ' data-title="' . h(t('map_reset_title', $map)) . '" data-confirm="' . h(t('map_reset_question', $server, $map)) . '">' . csrf_field()
        . '<input type="hidden" name="map" value="' . h($map) . '">'
        . '<button class="btn small" type="submit">' . site_icon('wipe') . ' ' . h(t('map_reset_btn')) . '</button></form>';
}

// what the server answered lately, for the admins under the map's header: a refusal for a week, a reset for a day
function map_reset_note(int $sid, string $map): string
{
    if (!is_admin() || all_servers_view() || !map_reset_ready()) return '';
    $last = map_reset_last($sid, $map);
    if ($last === null) return '';
    [$class, $text] = map_reset_answer($last);
    if ($class === 'info') return '';
    // a reset the server never took (expired) counts from when it was sent
    $age = server_op_since($last, $last['applied_at'] === null ? 'created_at' : 'applied_at');
    if ($age > ($class === 'ok' ? 86400 : 7 * 86400)) return '';
    return '<p class="note ' . ($class === 'ok' ? 'ok' : 'warn') . ' map-reset-note" role="status">' . site_icon($class === 'ok' ? 'check' : 'warning')
        . ' ' . h($text) . '</p>';
}

// POST p=admin&a=mapreset: map=<name>, one map of the server (all maps: Admin → Server data)
function admin_map_reset(): void
{
    $sid = server_id();
    $map = post_str('map', 64);
    $back = url(['s' => $sid, 'p' => 'map', 'map' => $map]);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        page_error(405, t('adm_bad_action'));
        return;
    }
    if (!csrf_ok()) {
        flash('bad', t('form_expired'));
        redirect($back);
    }
    if (!isset(registered_servers()[$sid]) || !map_reset_ready() || $map === '') {
        flash('bad', t('adm_bad_action'));
        redirect($back);
    }
    // the name as the statistics have it: the library finds the map in any case, the page links the same way
    $name = val('SELECT name FROM zs_maps WHERE server_id = ? AND name = ? LIMIT 1', [$sid, $map]);
    if (!is_string($name) || $name === '') {
        flash('bad', t('map_reset_no_stats'));
        redirect($back);
    }
    $map = $name;
    if (map_reset_waiting(map_reset_last($sid, $map))) {
        flash('info', t('map_reset_already'));
        redirect($back);
    }
    // one operation at a time on a server (the library refuses a second one while the first runs)
    if (($open = server_op_open($sid)) !== null) {
        flash('info', t('op_busy', t('op_name_' . $open['action'])));
        redirect($back);
    }
    try {
        q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, 0, ?, NULL, ?, ?, NULL)',
            [$sid, 'mapreset', admin_name(), $map]);
        flash('ok', t('map_reset_sent', registered_servers()[$sid]['name'] ?? '', $map));
    } catch (Throwable $e) {
        error_log('ZitroStats website: map reset: ' . $e->getMessage());
        flash('bad', t('failed'));
    }
    redirect($back);
}
