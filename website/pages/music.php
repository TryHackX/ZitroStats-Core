<?php
declare(strict_types=1);

// The admin's music for the run player (lib/music.php): upload (dropped or picked files, sent in pieces by
// assets/music-upload.js), the limits, titles, on or off, order, removal.
function admin_music(): void
{
    $step = get_str('upload', 8);
    if ($step !== '') {
        music_upload_step($step);
        return;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            // a file larger than post_max_size arrives without any field, the token included
            flash('bad', empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 ? t('music_too_big') : t('form_expired'));
        } else {
            try {
                $action = post_str('action', 8);
                if ($action === 'upload') {
                    music_upload($_FILES['track'] ?? [], post_str('title', 120));
                    flash('ok', t('music_added'));
                } elseif ($action === 'limits') {
                    music_limits_save($_POST);
                    flash('ok', t('music_limits_saved'));
                } else {
                    music_change($action, post_str('id', 16), post_str('title', 120), isset($_POST['on']));
                    flash('ok', t($action === 'delete' ? 'music_deleted' : 'music_saved'));
                }
            } catch (InvalidArgumentException $e) {
                flash('bad', $e->getMessage());
            } catch (Throwable $e) {
                error_log('ZitroStats music: ' . $e->getMessage());
                flash('bad', t('failed'));
            }
        }
        redirect(url(['p'=>'admin', 'a'=>'music']));
    }
    page_head(t('music_title'), 'admin');
    admin_tabs('music');
    $lim = music_limits();
    $tracks = music_tracks(true);
    $used = array_sum(array_map(static fn($t) => $t['size'], $tracks));
    $free = music_disk_free();
    $labels = ['waiting'=>t('music_js_waiting'), 'sending'=>t('music_js_sending'), 'done'=>t('music_js_done'),
        'failed'=>t('music_js_failed'), 'type'=>t('music_js_type'), 'big'=>t('music_too_big_limit', music_size(music_max_bytes())),
        'remove'=>t('music_js_remove'), 'none'=>t('music_js_none'), 'network'=>t('music_js_network'),
        'skipped'=>t('music_js_skipped'), 'again'=>t('music_js_add_again'), 'replace'=>t('music_js_replace')];
    echo '<div class="settings-page"><h1>' . site_icon('music') . h(t('music_title')) . '</h1>'
        . '<p class="dim">' . h(t('music_help')) . '</p>'
        . '<div class="admin-pair"><section class="card"><h2>' . site_icon('upload') . h(t('music_upload')) . '</h2>'
        . '<form method="post" enctype="multipart/form-data" class="form site-settings music-upload" data-music-upload'
        . ' data-endpoint="' . h(url(['p'=>'admin', 'a'=>'music'])) . '" data-max="' . music_max_bytes() . '"'
        . ' data-labels="' . h(json_encode($labels, JSON_UNESCAPED_UNICODE)) . '">' . csrf_field()
        . '<input type="hidden" name="action" value="upload">'
        . '<label class="dropzone">' . site_icon('upload') . '<span class="dropzone-text"><strong>' . h(t('music_drop')) . '</strong>'
        . '<small>' . h(t('music_file')) . '</small></span><input type="file" name="track" required '
        . 'accept="audio/mpeg,audio/ogg,audio/mp4,audio/webm,audio/wav,audio/flac,.mp3,.ogg,.oga,.opus,.m4a,.webm,.wav,.flac"></label>'
        . '<ul class="upload-queue" aria-live="polite" hidden></ul>'
        . '<label>' . h(t('music_name')) . '<input name="title" maxlength="80" placeholder="' . h(t('music_name_hint')) . '"></label>'
        . '<small class="dim">' . h(t('music_limits', music_size(music_max_bytes()), $lim['max_tracks'], music_size($lim['total_mb'] * 1048576))) . '</small>'
        . '<div><button class="primary" type="submit">' . site_icon('upload') . h(t('music_upload')) . '</button></div>'
        . '</form></section>';
    echo '<section class="card"><h2>' . site_icon('filters') . h(t('music_limits_title')) . '</h2>'
        . '<form method="post" class="form site-settings music-limits">' . csrf_field()
        . '<input type="hidden" name="action" value="limits"><div class="limit-grid">';
    foreach (['max_mb'=>'music_max_mb', 'max_tracks'=>'music_max_tracks', 'total_mb'=>'music_total_mb'] as $key => $label) {
        [, $low, $high] = MUSIC_LIMITS[$key];
        echo '<label>' . h(t($label)) . '<input type="number" name="' . $key . '" min="' . $low . '" max="' . $high . '" step="1" required value="'
            . (int) $lim[$key] . '"></label>';
    }
    echo '</div><p class="dim small">' . h(t('music_usage', music_size($used), count($tracks), $free === null ? '?' : music_size((int) $free))) . '</p>'
        . '<div><button class="primary" type="submit">' . site_icon('save') . h(t('music_limits_save')) . '</button></div></form></section></div>';
    echo '<section class="card"><h2>' . site_icon('music') . h(t('music_list')) . ' (' . count($tracks) . ')</h2>';
    if (!$tracks) {
        echo '<p class="dim">' . h(t('music_empty')) . '</p>';
    } else {
        echo '<ol class="music-list">';
        $last = count($tracks) - 1;
        foreach ($tracks as $i => $t) {
            $id = h($t['id']);
            $form = 'music-' . $id;
            echo '<li class="music-item' . ($t['on'] ? '' : ' off') . '">'
                . '<form id="' . $form . '" method="post" class="music-row">' . csrf_field()
                . '<input type="hidden" name="id" value="' . $id . '">'
                . '<input name="title" maxlength="80" required value="' . h($t['title']) . '" aria-label="' . h(t('music_name')) . '">'
                . '<label class="music-on"><input type="checkbox" name="on"' . ($t['on'] ? ' checked' : '') . '>' . h(t('music_on')) . '</label>'
                . '<span class="dim small">' . h(strtoupper($t['kind'])) . ' · ' . h(music_size($t['size'])) . '</span>'
                . '<span class="music-actions">'
                . '<button class="btn small" name="action" value="save">' . site_icon('save') . h(t('music_save')) . '</button>'
                . '<button class="btn small" name="action" value="up"' . ($i === 0 ? ' disabled' : '') . ' aria-label="' . h(t('music_up')) . '" title="' . h(t('music_up')) . '">&uarr;</button>'
                . '<button class="btn small" name="action" value="down"' . ($i === $last ? ' disabled' : '') . ' aria-label="' . h(t('music_down')) . '" title="' . h(t('music_down')) . '">&darr;</button>'
                . '</span></form>'
                . '<form method="post" data-confirm="' . h(t('music_delete_ask', $t['title'])) . '">' . csrf_field()
                . '<input type="hidden" name="id" value="' . $id . '">'
                . '<button class="btn small ghost" name="action" value="delete">' . site_icon('delete') . h(t('music_delete')) . '</button></form>'
                . ($t['on'] ? '<audio controls preload="none" src="' . h(url(['p'=>'api', 'f'=>'music', 'id'=>$t['id']])) . '"></audio>' : '')
                . '</li>';
        }
        echo '</ol>';
    }
    echo '</section></div><script defer src="' . h(asset('music-upload.js')) . '"></script>';
    page_foot();
}

// One step of an upload in pieces (assets/music-upload.js), answered in JSON: start (the size, name and
// title in a small JSON body), piece (the bytes at &offset=), finish, cancel. The CSRF token comes in the
// X-CSRF-Token header, as these bodies are no forms.
function music_upload_step(string $step): void
{
    header('Cache-Control: private, no-store');
    $reply = static function (int $code, array $data): void {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        $reply(405, ['error'=>t('adm_bad_action')]);
    }
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || $token === '' || empty($_SESSION['csrf']) || !hash_equals((string) $_SESSION['csrf'], $token)) {
        $reply(403, ['error'=>t('form_expired')]);
    }
    $id = get_str('id', 16);
    if ($step !== 'start' && !preg_match('/^[0-9a-f]{16}$/D', $id)) $reply(400, ['error'=>t('adm_bad_action')]);
    // the pieces need no session: other pages of the admin stay usable while a big file goes up
    if ($step !== 'finish') session_write_close();
    try {
        if ($step === 'start') {
            $body = json_decode((string) file_get_contents('php://input', false, null, 0, 4096), true, 4);
            $size = is_array($body) ? filter_var($body['size'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : false;
            if ($size === false) $reply(400, ['error'=>t('music_invalid')]);
            $name = is_string($body['name'] ?? null) ? mb_substr($body['name'], 0, 200) : '';
            $title = is_string($body['title'] ?? null) ? mb_substr($body['title'], 0, 120) : '';
            $reply(200, ['id'=>music_upload_begin($size, $name, $title), 'piece'=>music_piece_bytes()]);
        } elseif ($step === 'piece') {
            $offset = filter_var($_GET['offset'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
            if ($offset === false) $reply(400, ['error'=>t('adm_bad_action')]);
            $in = fopen('php://input', 'rb');
            if ($in === false) throw new RuntimeException('no request body');
            $reply(200, ['offset'=>music_upload_piece($id, $offset, $in)]);
        } elseif ($step === 'finish') {
            $t = music_upload_finish($id);
            flash('ok', t('music_added'));
            $reply(200, ['title'=>$t['title']]);
        } elseif ($step === 'cancel') {
            music_upload_cancel($id);
            $reply(200, []);
        }
        $reply(400, ['error'=>t('adm_bad_action')]);
    } catch (InvalidArgumentException $e) {
        $reply(422, ['error'=>$e->getMessage()]);
    } catch (Throwable $e) {
        error_log('ZitroStats music upload: ' . $e->getMessage());
        $reply(500, ['error'=>t('failed')]);
    }
}
