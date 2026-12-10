<?php
declare(strict_types=1);

// 7.6.0: the sounds of the notifications (lib/sounds.php): Account -> Sounds of a member, its save (?p=talk, op
// snd_prefs) and Admin -> Sounds (the switch, the default of every event, the uploads). The forms work without
// JavaScript; assets/social.js adds the volume as it moves and the "Test" buttons.

// The options of a choice of sound: the library, each with its length when it is known
function sound_options(array $lib, string $current): string
{
    $html = '';
    foreach ($lib as $id => $s) {
        $html .= '<option value="' . h($id) . '"' . ($id === $current ? ' selected' : '') . '>'
            . h($s['name'] . ($s['ms'] !== null ? ' · ' . sound_length($s['ms']) : '')) . '</option>';
    }
    return $html;
}

// Account -> Sounds
function account_sounds_tab(array $viewer): void
{
    $lib = sounds_library();
    $p = sound_prefs_of($viewer['member'] ?? null, $lib);
    $defaults = sounds_defaults($lib);
    $urls = [];
    foreach ($lib as $id => $s) $urls[$id] = $s['url'];
    echo '<h1>' . site_icon('volume') . h(t('snd_title')) . '</h1><section class="card snd-card"><p class="dim">' . h(t('snd_help')) . '</p>'
        . '<form method="post" class="form snd-form" action="' . h(url(['p'=>'talk'])) . '" data-snd-form data-snd-lib="'
        . h(json_encode($urls, JSON_UNESCAPED_SLASHES)) . '" data-snd-defaults="' . h(json_encode($defaults, JSON_UNESCAPED_SLASHES)) . '">' . csrf_field()
        . '<input type="hidden" name="op" value="snd_prefs"><input type="hidden" name="back" value="p=account&amp;tab=sounds">'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . ($p['on'] ? ' checked' : '') . '> <span><strong>' . h(t('snd_on'))
        . '</strong><small>' . h(t('snd_on_help')) . '</small></span></label><div class="limit-grid">'
        . '<label>' . h(t('snd_volume')) . '<span class="snd-volume"><input type="range" name="vol" min="0" max="100" step="5" value="' . (int) $p['vol']
        . '" data-snd-vol aria-label="' . h(t('snd_volume')) . '"><output data-snd-vol-out>' . (int) $p['vol'] . '%</output></span></label>'
        . '<label>' . h(t('snd_pre')) . '<select name="pre">';
    foreach ([0, 500, 1000, 1500, 2000, 3000] as $ms) {
        echo '<option value="' . $ms . '"' . ($ms === (int) $p['pre'] ? ' selected' : '') . '>'
            . h($ms === 0 ? t('snd_pre_none') : t('snd_pre_s', number_format($ms / 1000, 1, '.', ''))) . '</option>';
    }
    echo '</select></label><label>' . h(t('snd_pre_kind')) . '<select name="pre_kind">';
    foreach (['silence', 'hum'] as $kind) {
        echo '<option value="' . $kind . '"' . ($kind === $p['pre_kind'] ? ' selected' : '') . '>' . h(t('snd_pre_' . $kind)) . '</option>';
    }
    echo '</select></label></div><small class="dim">' . h(t('snd_pre_help')) . '</small>'
        . '<fieldset class="privacy-parts snd-events"><legend>' . h(t('snd_events')) . '</legend><div class="snd-grid">';
    foreach (SOUND_EVENTS as $k) {
        $v = $p['ev'][$k];
        $cur = $v === null ? 'default' : ($v === '' ? 'off' : $v);
        $def = $defaults[$k] !== '' ? $lib[$defaults[$k]]['name'] : t('snd_none');
        echo '<div class="snd-row"><label>' . h(t('snd_ev_' . $k)) . '<select name="ev_' . $k . '">'
            . '<option value="default"' . ($cur === 'default' ? ' selected' : '') . '>' . h(t('snd_default', $def)) . '</option>'
            . '<option value="off"' . ($cur === 'off' ? ' selected' : '') . '>' . h(t('snd_silent')) . '</option>' . sound_options($lib, $cur)
            . '</select></label><button type="button" class="btn small" data-snd-test="' . $k . '" hidden>' . site_icon('volume') . h(t('snd_test')) . '</button></div>';
    }
    echo '</div></fieldset><p class="snd-status dim small" data-snd-status aria-live="polite"></p>'
        . '<div><button class="primary" type="submit">' . site_icon('save') . h(t('snd_save')) . '</button></div></form></section>';
}

// op=snd_prefs of ?p=talk: the form of Account -> Sounds saved; the words of the answer
function talk_sound_prefs(array $viewer): string
{
    if (!sounds_on()) throw new CommunityRefusal(503, t('snd_off_site'));
    if (!social_quick_ok('sndprefs', 30, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
    $ev = [];
    foreach (SOUND_EVENTS as $k) {
        $v = post_str('ev_' . $k, 24);
        $ev[$k] = $v === 'default' || $v === '' ? null : ($v === 'off' ? '' : $v);
    }
    sound_prefs_save($viewer, ['on'=>isset($_POST['on']) ? 1 : 0, 'vol'=>post_str('vol', 4), 'pre'=>post_str('pre', 5),
        'pre_kind'=>post_str('pre_kind', 8), 'ev'=>$ev]);
    return t('snd_saved');
}

// Admin -> Sounds
function admin_sounds(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            // a file larger than post_max_size arrives without any field, the token included
            flash('bad', empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 ? t('snd_too_big', sound_kb(SOUNDS_MAX_BYTES)) : t('form_expired'));
        } elseif (!sounds_ready()) {
            flash('bad', t('snd_not_ready'));
        } else {
            try {
                $action = post_str('action', 8);
                if ($action === 'settings') {
                    $defaults = [];
                    foreach (SOUND_EVENTS as $k) $defaults[$k] = post_str('def_' . $k, 24);
                    sounds_settings_save(isset($_POST['on']), $defaults);
                    flash('ok', t('snd_admin_saved'));
                } elseif ($action === 'upload') {
                    $f = $_FILES['sound'] ?? [];
                    $error = $f['error'] ?? null;
                    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) throw new InvalidArgumentException(t('snd_too_big', sound_kb(SOUNDS_MAX_BYTES)));
                    if ($error !== UPLOAD_ERR_OK || !is_string($f['tmp_name'] ?? null) || !is_uploaded_file($f['tmp_name'])) {
                        throw new InvalidArgumentException(t('snd_not_audio'));
                    }
                    $s = sounds_store(post_str('name', 200), $f['tmp_name'], (int) $f['size']);
                    flash('ok', t('snd_uploaded', $s['name']));
                } elseif ($action === 'rename') {
                    sounds_rename(post_str('id', 16), post_str('name', 200));
                    flash('ok', t('snd_renamed'));
                } elseif ($action === 'delete') {
                    sounds_delete(post_str('id', 16));
                    flash('ok', t('snd_deleted'));
                } else {
                    throw new InvalidArgumentException(t('adm_bad_action'));
                }
            } catch (InvalidArgumentException $e) {
                flash('bad', $e->getMessage());
            } catch (Throwable $e) {
                error_log('ZitroStats sounds: ' . $e->getMessage());
                flash('bad', t('failed'));
            }
        }
        redirect(url(['p'=>'admin', 'a'=>'sounds']));
    }
    page_head(t('snd_admin_title'), 'admin');
    admin_tabs('sounds');
    echo '<div class="settings-page"><h1>' . site_icon('volume') . h(t('snd_admin_title')) . '</h1><p class="dim">' . h(t('snd_admin_help')) . '</p>';
    if (!sounds_ready()) {
        echo '<p class="note">' . h(t('snd_not_ready')) . '</p></div>';
        page_foot();
        return;
    }
    $st = sounds_state();
    $lib = sounds_library();
    $defaults = sounds_defaults($lib);
    echo '<section class="card"><h2>' . site_icon('settings') . h(t('snd_admin_settings')) . '</h2>'
        . '<form method="post" class="form site-settings snd-settings">' . csrf_field() . '<input type="hidden" name="action" value="settings">'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . ($st['on'] ? ' checked' : '') . '> <span><strong>' . h(t('snd_admin_on'))
        . '</strong><small>' . h(t('snd_admin_on_help')) . '</small></span></label>'
        . '<fieldset class="privacy-parts"><legend>' . h(t('snd_admin_defaults')) . '</legend><div class="limit-grid">';
    foreach (SOUND_EVENTS as $k) {
        echo '<label>' . h(t('snd_ev_' . $k)) . '<select name="def_' . $k . '"><option value="">' . h(t('snd_silent')) . '</option>'
            . sound_options($lib, $defaults[$k]) . '</select></label>';
    }
    echo '</div></fieldset><div><button class="primary" type="submit">' . site_icon('save') . h(t('snd_save')) . '</button></div></form></section>';
    echo '<section class="card"><h2>' . site_icon('upload') . h(t('snd_admin_upload')) . '</h2>'
        . '<form method="post" enctype="multipart/form-data" class="form site-settings">' . csrf_field() . '<input type="hidden" name="action" value="upload">'
        . '<input type="hidden" name="MAX_FILE_SIZE" value="' . SOUNDS_MAX_BYTES . '">'
        . '<label>' . h(t('snd_file')) . '<input type="file" name="sound" required accept="audio/mpeg,audio/ogg,audio/wav,.mp3,.ogg,.oga,.opus,.wav"></label>'
        . '<label>' . h(t('snd_name')) . '<input name="name" required minlength="' . SOUNDS_NAME_MIN . '" maxlength="' . SOUNDS_NAME_MAX . '"></label>'
        . '<small class="dim">' . h(t('snd_limits', sound_kb(SOUNDS_MAX_BYTES), SOUNDS_MAX_MS / 1000, SOUNDS_MAX_CUSTOM, count($st['list']))) . '</small>'
        . '<div><button class="primary" type="submit">' . site_icon('upload') . h(t('snd_upload')) . '</button></div></form></section>';
    // which events a sound is the default of
    $of = [];
    foreach ($defaults as $k => $id) if ($id !== '') $of[$id][] = t('snd_ev_' . $k);
    echo '<section class="card"><h2>' . site_icon('music') . h(t('snd_admin_list')) . ' (' . count($lib) . ')</h2><ul class="snd-list">';
    foreach ($lib as $id => $s) {
        echo '<li class="snd-item">';
        if ($s['custom']) {
            echo '<form method="post" class="snd-rename">' . csrf_field() . '<input type="hidden" name="id" value="' . h($s['num']) . '">'
                . '<input name="name" required minlength="' . SOUNDS_NAME_MIN . '" maxlength="' . SOUNDS_NAME_MAX . '" value="' . h($s['name']) . '" aria-label="'
                . h(t('snd_name')) . '"><button class="btn small" name="action" value="rename">' . site_icon('save') . h(t('snd_rename')) . '</button></form>'
                . '<span class="dim small">' . h(strtoupper($s['kind']) . ' · ' . sound_kb($s['size']) . ($s['ms'] !== null ? ' · ' . sound_length($s['ms']) : '')) . '</span>'
                . '<form method="post" class="snd-delete" data-confirm="' . h(t('snd_delete_ask', $s['name'])) . '">' . csrf_field()
                . '<input type="hidden" name="id" value="' . h($s['num']) . '">'
                . '<button class="btn small ghost" name="action" value="delete">' . site_icon('delete') . h(t('snd_delete')) . '</button></form>';
        } else {
            echo '<span class="snd-name">' . h($s['name']) . '</span><span class="dim small">' . h(t('snd_builtin')) . '</span>';
        }
        if (isset($of[$id])) echo '<span class="snd-uses small">' . h(t('snd_default_of', implode(', ', $of[$id]))) . '</span>';
        echo '<audio controls preload="none" src="' . h($s['url']) . '"></audio></li>';
    }
    echo '</ul></section></div>';
    page_foot();
}
