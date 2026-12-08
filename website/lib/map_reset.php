<?php
// 7.4.0: the statistics of one map, or of all maps of a server, reset from the website. The admin's request is a
// row of zs_climb_decisions (run_id 0, action 'mapreset' with the map's name, or 'mapsreset'): the library of
// the server (7.4.0, climb module or not) takes it at its next pass of the copy, writes a backup first and then
// clears the map's counters, records and heat and the numbers of the players on it, as /resetmapstats and
// /resetallmapsstats do after /yes. The climb times and runs stay. The answer comes back into the row.
declare(strict_types=1);

const MAP_RESET_ACTIONS = ['mapreset', 'mapsreset'];
// the word an admin types before all maps of a server are reset
const MAP_RESET_WORD = 'RESET';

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
    $sql = 'SELECT id, action, map_name, admin, created_at, applied_at, result FROM zs_climb_decisions WHERE server_id = ? AND run_id = 0 AND ';
    $row = $map === '' ? row($sql . "action = 'mapsreset' ORDER BY id DESC LIMIT 1", [$sid])
        : row($sql . "(action = 'mapsreset' OR (action = 'mapreset' AND map_name = ?)) ORDER BY id DESC LIMIT 1", [$sid, $map]);
    return $seen[$key] = $row;
}

// the server's answer in the words of the page: [badge class, text]
function map_reset_answer(array $d): array
{
    if ($d['applied_at'] === null) {
        // a server that runs an older library (or stands still) leaves the row waiting
        $late = (time() - (int) strtotime((string) $d['created_at'])) > 600;
        return ['info', t($late ? 'map_reset_late' : 'map_reset_waiting', fmt_date($d['created_at']))];
    }
    $res = (string) $d['result'];
    if (str_starts_with($res, 'ok')) {
        return ['ok', t($d['action'] === 'mapsreset' ? 'maps_reset_done' : 'map_reset_done', fmt_date($d['applied_at']))];
    }
    $detail = (string) preg_replace('/^refused:\s*/', '', $res);
    $why = match (true) {
        str_contains($detail, 'read-only') => t('map_reset_ro'),
        str_contains($detail, 'another operation'), str_contains($detail, 'save is in progress') => t('map_reset_busy'),
        str_contains($detail, 'no statistics of map') => t('map_reset_unknown'),
        str_contains($detail, '[Climb]'), str_contains($detail, 'the action is') => t('map_reset_old'),
        default => $detail,
    };
    return ['bad', t('map_reset_refused', fmt_date($d['applied_at']), $why)];
}

function map_reset_waiting(?array $d): bool
{
    return $d !== null && $d['applied_at'] === null;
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
    if ($last === null || $last['applied_at'] === null) return '';
    $age = time() - (int) strtotime((string) $last['applied_at']);
    [$class, $text] = map_reset_answer($last);
    if ($age > ($class === 'ok' ? 86400 : 7 * 86400)) return '';
    return '<p class="note ' . ($class === 'ok' ? 'ok' : 'warn') . ' map-reset-note" role="status">' . site_icon($class === 'ok' ? 'check' : 'warning')
        . ' ' . h($text) . '</p>';
}

// POST p=admin&a=mapreset: map=<name> (one map of the server) or scope=all with the typed word (all maps)
function admin_map_reset(): void
{
    $sid = server_id();
    $all = post_str('scope', 4) === 'all';
    if ($all) $sid = (int) post_str('sid', 9) ?: $sid;
    $map = $all ? '' : post_str('map', 64);
    $back = $all ? url(['p' => 'admin', 'a' => 'settings']) . '#map-reset' : url(['s' => $sid, 'p' => 'map', 'map' => $map]);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        page_error(405, t('adm_bad_action'));
        return;
    }
    if (!csrf_ok()) {
        flash('bad', t('form_expired'));
        redirect($back);
    }
    if (!isset(registered_servers()[$sid]) || !map_reset_ready()) {
        flash('bad', t('adm_bad_action'));
        redirect($back);
    }
    if ($all && strtoupper(trim(post_str('word', 16))) !== MAP_RESET_WORD) {
        flash('bad', t('maps_reset_word_wrong', MAP_RESET_WORD));
        redirect($back);
    }
    if (!$all) {
        // the name as the statistics have it: the library finds the map in any case, the page links the same way
        $name = val('SELECT name FROM zs_maps WHERE server_id = ? AND name = ? LIMIT 1', [$sid, $map]);
        if (!is_string($name) || $name === '') {
            flash('bad', t('map_reset_no_stats'));
            redirect($back);
        }
        $map = $name;
    }
    if (map_reset_waiting(map_reset_last($sid, $map))) {
        flash('info', t('map_reset_already'));
        redirect($back);
    }
    try {
        q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, 0, ?, NULL, ?, ?, NULL)',
            [$sid, $all ? 'mapsreset' : 'mapreset', admin_name(), $all ? null : $map]);
        flash('ok', t($all ? 'maps_reset_sent' : 'map_reset_sent', registered_servers()[$sid]['name'] ?? '', $map));
    } catch (Throwable $e) {
        error_log('ZitroStats website: map reset: ' . $e->getMessage());
        flash('bad', t('failed'));
    }
    redirect($back);
}

// Admin → Settings: all maps of one server at once, after the typed word; the last answer of each server
function map_reset_settings_card(): void
{
    if (!map_reset_ready() || !registered_servers()) return;
    echo '<section class="card settings-card danger-zone" id="map-reset"><h2>' . site_icon('wipe') . ' ' . h(t('maps_reset_title')) . '</h2>'
        . '<p class="dim">' . h(t('maps_reset_help')) . '</p><ul class="pack-status map-reset-status">';
    $busy = [];
    foreach (registered_servers() as $id => $server) {
        $last = map_reset_last((int) $id);
        if (map_reset_waiting($last)) $busy[(int) $id] = true;
        [$class, $text] = $last === null ? ['', t('maps_reset_never')] : map_reset_answer($last);
        echo '<li><strong>' . h($server['name']) . '</strong> ' . ($class === '' ? '<span class="dim">' . h($text) . '</span>'
            : '<span class="badge ' . $class . '">' . h(t($class === 'ok' ? 'maps_reset_state_ok' : ($class === 'info' ? 'map_reset_queued' : 'refused'))) . '</span> '
            . '<span class="small">' . h($text) . '</span>') . '</li>';
    }
    echo '</ul><form method="post" class="form settings-form map-reset-form" action="' . h(url(['p' => 'admin', 'a' => 'mapreset'])) . '"'
        . ' data-title="' . h(t('maps_reset_confirm_title')) . '" data-confirm="' . h(t('maps_reset_question')) . '">' . csrf_field()
        . '<input type="hidden" name="scope" value="all"><div class="limit-grid"><label>' . h(t('list_server')) . '<select name="sid" required data-confirm-from>';
    foreach (registered_servers() as $id => $server) {
        echo '<option value="' . (int) $id . '" data-confirm="' . h(t('maps_reset_question_on', $server['name'])) . '"'
            . ((int) $id === server_id() ? ' selected' : '') . (isset($busy[(int) $id]) ? ' disabled' : '') . '>'
            . h($server['name']) . (isset($busy[(int) $id]) ? ' · ' . h(t('map_reset_queued')) : '') . '</option>';
    }
    echo '</select></label><label>' . h(t('maps_reset_word', MAP_RESET_WORD)) . '<input name="word" required maxlength="16" autocomplete="off"'
        . ' spellcheck="false" pattern="[Rr][Ee][Ss][Ee][Tt]" placeholder="' . MAP_RESET_WORD . '"></label></div>'
        . '<div><button class="bad" type="submit">' . site_icon('wipe') . ' ' . h(t('maps_reset_btn')) . '</button></div></form></section>';
}
