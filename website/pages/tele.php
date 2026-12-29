<?php
// the requests of the editor of teleports and launch pads (assets/tele-editor.js, lib/tele.php), as JSON.
// GET op=state (the map: its published version, the game's answer, the versions the viewer may see, the limits) and
// op=version (one version). POST (with the form's token) op=save, propose, publish, reject, off or delete.
declare(strict_types=1);

function page_tele(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $status = 200;
    try {
        $sid = server_id();
        if (all_servers_view() || !tele_server_on($sid)) throw new CommunityRefusal(404, t('tl_off'));
        $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
        // any map of the server, also one nobody climbed yet: every set, decision and request takes this name
        $map = tele_map_name($sid, $post ? post_str('map', 64) : get_str('map', 64));
        if ($map === null) throw new CommunityRefusal(404, t('fav_no_map'));
        if ($post) {
            // the editor keeps its work in the browser: a reload brings it back with the token of now
            if (!csrf_ok()) throw new CommunityRefusal(403, t(is_admin() || community_viewer() !== null ? 'tl_reload' : 'tl_signed_out'));
            $out = tele_post($sid, $map, post_str('op', 10));
        } else {
            $out = tele_get($sid, $map, get_str('op', 10));
        }
    } catch (CommunityRefusal $e) {
        $status = $e->status;
        $out = ['error' => $e->getMessage()];
        if ($e->retry > 0) {
            header('Retry-After: ' . $e->retry);
            $out['retry'] = $e->retry;
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: tele: ' . $e->getMessage());
        $status = 500;
        $out = ['error' => t('failed')];
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    while (ob_get_level() > 0) ob_end_clean();
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_HEX_TAG | JSON_HEX_AMP);
    exit;
}

function tele_get(int $sid, string $map, string $op): array
{
    if ($op === 'version') {
        $r = tele_row(get_int('id'));
        if ($r === null || (int) $r['server_id'] !== $sid || mb_strtolower((string) $r['map_name'], 'UTF-8') !== mb_strtolower($map, 'UTF-8') || !tele_can_view($r)) {
            throw new CommunityRefusal(404, t('tl_gone'));
        }
        return ['id' => (int) $r['id'], 'state' => (string) $r['state'], 'geo' => (string) $r['geo_hash'], 'data' => json_decode((string) $r['data'], true),
            'request' => is_admin() ? (int) $r['request_id'] : 0];
    }
    $p = tele_published($sid, $map);
    $admin = is_admin();
    $member = !$admin && community_ready() && community_viewer() !== null;
    [$class, $words, $waiting] = tele_game_answer($sid, $map) + [2 => false];
    $out = ['geo' => tele_map_geo($sid, $map),
        'published' => $p === null ? null : ['id' => (int) $p['id'], 'geo' => (string) $p['geo_hash'], 'date' => community_date((int) $p['published']), 'time' => (int) $p['published'],
            'by' => $admin ? (string) $p['admin'] : t('by_admin'), 'data' => json_decode((string) $p['data'], true)],
        'game' => ['class' => $class, 'text' => $words, 'waiting' => $waiting], 'versions' => tele_versions($sid, $map),
        'canPropose' => $member && tele_requests_ready() && tele_limits()['on'], 'canPublish' => $admin && tele_game_ready()];
    if ($admin) {
        // a map without its row of Climb has no minimum time yet (null: the editor leaves the field out)
        $min = climb_map_kind($sid, $map) === null ? false : val('SELECT min_ticks FROM zs_climb_maps WHERE server_id = ? AND map_name = ?', [$sid, $map]);
        $out['minTime'] = $min === false ? null : ($min === null ? '' : rtrim(rtrim(number_format((int) $min / 60, 2, '.', ''), '0'), '.'));
        $out['resetReady'] = map_reset_ready();
    }
    return $out;
}

function tele_post(int $sid, string $map, string $op): array
{
    $json = is_string($_POST['data'] ?? null) ? $_POST['data'] : '';
    switch ($op) {
        case 'save':
            $set = tele_checked($sid, $map, $json);
            $id = tele_save_draft($sid, $map, $set, max(0, (int) post_str('id', 10)));
            return ['id' => $id, 'message' => t('tl_saved', $id)];
        case 'propose':
            $set = tele_checked($sid, $map, $json);
            return ['message' => tele_propose($sid, $map, post_str('kind', 8), $set, post_str('note', TELE_NOTE_MAX))];
        case 'publish':
            $set = tele_checked($sid, $map, $json);
            return tele_publish($sid, $map, $set, max(0, (int) post_str('based_on', 10)), post_str('reset', 1) === '1', post_str('min', 12));
        case 'reject':
            return ['message' => tele_reject(max(0, (int) post_str('id', 10)), post_str('reason', 200))];
        case 'off':
            return ['message' => tele_switch_off($sid, $map)];
        case 'delete':
            return ['message' => tele_delete_draft($sid, max(0, (int) post_str('id', 10)))];
    }
    throw new CommunityRefusal(400, t('failed'));
}
