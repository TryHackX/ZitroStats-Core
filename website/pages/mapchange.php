<?php
declare(strict_types=1);

// p=mapchange&map=: the window "Suggest a change" / "Change the map" of one map (lib/map_change.php). The script shows it over
// the page it was opened from and gets JSON (Accept: application/json): title, html, wait, count and job; a refusal has error.
// Without the script it is a page of its own. GET with job tells what the game server made of that change.
function page_mapchange(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $json = strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $sid = server_id();
    $job = $post ? '' : get_str('job', 40);
    $say = null;
    $name = null;
    try {
        if (!is_admin() && community_viewer() === null) {
            if (!$json && !$post) redirect(player_signin_url());
            throw new CommunityRefusal(401, t('req_signin'));
        }
        $name = community_map_name($sid, get_str('map', 120));
        if ($name === null) throw new CommunityRefusal(404, t('fav_no_map'));
        if (!map_change_on($sid)) throw new CommunityRefusal(403, t('req_off'));
        if ($post) {
            if (!csrf_ok()) throw new CommunityRefusal(403, t('form_expired'));
            [$words, $job] = map_change_do($sid, $name, post_str('do', 8), post_str('undo', 32));
            $say = ['ok', $words];
        }
    } catch (CommunityRefusal $e) {
        if ($e->retry > 0) header('Retry-After: ' . $e->retry);
        if ($json) {
            map_change_json(['error' => $e->getMessage()], $e->status);
        } elseif ($post && $name !== null) {
            flash('bad', $e->getMessage());
            redirect(map_change_url($sid, $name));
        } else {
            page_error($e->status, $e->getMessage());
        }
        return;
    }
    if ($json) {
        map_change_json(map_change_view($sid, $name, $say, $job) + ['job' => $job], 200);
        return;
    }
    if ($post) {
        flash('ok', $say[1]);
        redirect(map_change_url($sid, $name, $job !== '' ? ['job' => $job] : []));
    }
    $view = map_change_view($sid, $name, null, $job);
    page_head($view['title'] . ' · ' . $name, 'maps');
    echo '<h1>' . site_icon('edit') . h($view['title']) . '</h1><section class="card mc-page">' . $view['html'] . '</section>'
        . '<p><a class="btn small" href="' . h(url(['s' => $sid, 'p' => 'map', 'map' => $name])) . '">' . site_icon('maps') . h(t('map_page')) . '</a></p>';
    page_foot();
}

function map_change_json(array $out, int $status): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}
