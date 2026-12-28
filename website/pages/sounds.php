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
        . '<input type="hidden" name="op" value="snd_prefs"><input type="hidden" name="back" value="' . h(community_here()) . '">'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . ($p['on'] ? ' checked' : '') . '> <span><strong>' . h(t('snd_on'))
        . '</strong><small>' . h(t('snd_on_help')) . '</small></span></label><div class="limit-grid">'
        . '<label>' . h(t('snd_volume')) . '<span class="snd-volume"><input type="range" name="vol" min="0" max="100" step="5" value="' . (int) $p['vol']
        . '" data-snd-vol aria-label="' . h(t('snd_volume')) . '"><output data-snd-vol-out>' . (int) $p['vol'] . '%</output></span></label>'
        . '<label>' . h(t('snd_pre')) . '<select name="pre">';
    foreach ([0, 500, 1000, 1500, 2000, 3000] as $ms) {
        echo '<option value="' . $ms . '"' . ($ms === (int) $p['pre'] ? ' selected' : '') . '>'
            . h($ms === 0 ? t('snd_pre_none') : t('snd_pre_s', number_format($ms / 1000, 1, '.', ''))) . '</option>';
    }
    // 7.6.1: the wake-up is silence; the audible hum of 7.6.0 is gone
    echo '</select></label></div><small class="dim">' . h(t('snd_pre_help')) . '</small><p class="dim small">' . h(t('snd_events_help')) . ' ' . h(t('snd_off_too'))
        . (notify_prefs_ready() ? ' <a href="' . h(url(['p'=>'account', 'tab'=>'notify'])) . '#notify-prefs">' . h(t('ntp_settings_link')) . '</a>' : '') . '</p>';
    // a sound for every type of notification, in the sections of Account -> Notifications and e-mail; a type the member does
    // not receive says so (its sound is kept for when it comes back)
    $member = $viewer['member'] ?? null;
    $first = true;
    foreach (NOTIFY_SECTIONS as $section => [$icon, $types]) {
        $rows = '';
        foreach ($types as $k) {
            if (!notify_type_shown($k)) continue;
            $v = $p['ev'][$k];
            $cur = $v === null ? 'default' : ($v === '' ? 'off' : $v);
            $def = $defaults[$k] !== '' ? $lib[$defaults[$k]]['name'] : t('snd_none');
            $off = !notify_receives($member, $k);
            $rows .= '<div class="snd-row' . ($off ? ' snd-row-off' : '') . '"><label>' . h(t('snd_ev_' . $k))
                . ($off ? ' <small class="dim">' . h(t('snd_not_received')) . '</small>' : '') . '<select name="ev_' . $k . '">'
                . '<option value="default"' . ($cur === 'default' ? ' selected' : '') . '>' . h(t('snd_default', $def)) . '</option>'
                . '<option value="off"' . ($cur === 'off' ? ' selected' : '') . '>' . h(t('snd_silent')) . '</option>' . sound_options($lib, $cur)
                . '</select></label><button type="button" class="btn small" data-snd-test="' . $k . '" hidden>' . site_icon('volume') . h(t('snd_test')) . '</button></div>';
        }
        if ($rows !== '') {
            echo '<details class="privacy-parts snd-events"' . ($first ? ' open' : '') . '><summary>' . site_icon($icon) . h(t('ntp_sec_' . $section)) . '</summary><div class="snd-grid">' . $rows . '</div></details>';
            $first = false;
        }
    }
    echo '<p class="snd-status dim small" data-snd-status aria-live="polite"></p>'
        . '<div><button class="primary" type="submit">' . site_icon('save') . h(t('snd_save')) . '</button></div></form></section>';
}

// op=snd_prefs of ?p=talk: the form of Account -> Sounds saved; the words of the answer
function talk_sound_prefs(array $viewer): string
{
    if (!sounds_on()) throw new CommunityRefusal(503, t('snd_off_site'));
    if (!social_quick_ok('sndprefs', 30, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
    $ev = [];
    // 7.8.0: an event the form did not show (a part of the site turned off) keeps the member's choice
    $was = sound_prefs_of($viewer['member'] ?? null)['ev'];
    foreach (SOUND_EVENTS as $k) {
        if (!isset($_POST['ev_' . $k])) {
            $ev[$k] = $was[$k] ?? null;
            continue;
        }
        $v = post_str('ev_' . $k, 24);
        $ev[$k] = $v === 'default' || $v === '' ? null : ($v === 'off' ? '' : $v);
    }
    sound_prefs_save($viewer, ['on'=>isset($_POST['on']) ? 1 : 0, 'vol'=>post_str('vol', 4), 'pre'=>post_str('pre', 5), 'ev'=>$ev]);
    return t('snd_saved');
}

// Admin -> Sounds: the switch and the default of every event, an upload (7.6.1: a file dropped on the field or picked
// in it, its name taken from the file when the field stays empty), the limits of an upload (7.6.1) and the library as
// small tiles whose button plays the sound (assets/social.js; without JavaScript it is a link to the file)
function admin_sounds(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            // a file larger than post_max_size arrives without any field, the token included
            flash('bad', empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 ? t('snd_too_big', sound_size(sounds_max_bytes())) : t('form_expired'));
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
                    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) throw new InvalidArgumentException(t('snd_too_big', sound_size(sounds_max_bytes())));
                    if ($error !== UPLOAD_ERR_OK || !is_string($f['tmp_name'] ?? null) || !is_uploaded_file($f['tmp_name'])) {
                        throw new InvalidArgumentException(t('snd_not_audio'));
                    }
                    $name = post_str('name', 200);
                    if (trim($name) === '') $name = sound_name_from_file((string) ($f['name'] ?? ''));
                    $s = sounds_store($name, $f['tmp_name'], (int) $f['size']);
                    flash('ok', t('snd_uploaded', $s['name']));
                } elseif ($action === 'limits') {
                    sounds_limits_save($_POST);
                    flash('ok', t('snd_limits_saved'));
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
    $lim = $st['limits'];
    // the events in equal columns, a short last row in the middle (assets/social.css .even-grid)
    echo '<section class="card"><h2>' . site_icon('settings') . h(t('snd_admin_settings')) . '</h2>'
        . '<form method="post" class="form site-settings snd-settings">' . csrf_field() . '<input type="hidden" name="action" value="settings">'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . ($st['on'] ? ' checked' : '') . '> <span><strong>' . h(t('snd_admin_on'))
        . '</strong><small>' . h(t('snd_admin_on_help')) . '</small></span></label>'
        . '<p class="dim small">' . h(t('snd_admin_defaults')) . '</p>';
    // 7.8.0: the default of every type of notification, in the sections of the members' pages
    foreach (NOTIFY_SECTIONS as $section => [$icon, $types]) {
        echo '<fieldset class="privacy-parts"><legend>' . site_icon($icon) . h(t('ntp_sec_' . $section)) . '</legend><div class="even-grid">';
        foreach ($types as $k) {
            echo '<label>' . h(t('snd_ev_' . $k)) . '<select name="def_' . $k . '"><option value="">' . h(t('snd_silent')) . '</option>'
                . sound_options($lib, $defaults[$k]) . '</select></label>';
        }
        echo '</div></fieldset>';
    }
    echo '<div><button class="primary" type="submit">' . site_icon('save') . h(t('snd_save')) . '</button></div></form></section>';
    // the upload: the drop field shows the file (app.js), its length and the limits it breaks (social.js); the server
    // checks it all again
    $max = sounds_max_bytes();
    $cap = sounds_php_cap();
    echo '<section class="card"><h2>' . site_icon('upload') . h(t('snd_admin_upload')) . '</h2>'
        . '<form method="post" enctype="multipart/form-data" class="form site-settings snd-upload" data-snd-upload data-max-bytes="' . $max
        . '" data-max-ms="' . ($lim['max_s'] * 1000) . '" data-msg-big="' . h(t('snd_js_big', sound_size($max))) . '" data-msg-long="' . h(t('snd_js_long', $lim['max_s'])) . '">'
        . csrf_field() . '<input type="hidden" name="action" value="upload"><input type="hidden" name="MAX_FILE_SIZE" value="' . $max . '">'
        . '<label class="dropzone" data-dropzone>' . site_icon('upload') . '<span class="dropzone-text"><strong>' . h(t('snd_drop')) . '</strong><small data-file-name>'
        . h(t('snd_drop_types')) . '</small></span><input type="file" name="sound" required accept="audio/mpeg,audio/ogg,audio/wav,.mp3,.ogg,.oga,.opus,.wav"></label>'
        . '<p class="snd-check small" data-snd-check role="status" hidden></p>'
        . '<label>' . h(t('snd_name')) . '<input name="name" minlength="' . SOUNDS_NAME_MIN . '" maxlength="' . SOUNDS_NAME_MAX . '" placeholder="' . h(t('snd_name_hint'))
        . '" data-snd-name></label>'
        . '<small class="dim">' . h(t('snd_rules', sound_size($max), $lim['max_s'], $lim['max_count'], count($st['list']), sound_size($lim['total_mb'] * 1048576),
            sound_size(sounds_used_bytes($st)))) . '</small>'
        . ($cap > 0 && $cap < $lim['max_kb'] * 1024 ? '<p class="note warn small">' . h(t('snd_php_cap', sound_size($cap))) . '</p>' : '')
        . '<div><button class="primary" type="submit">' . site_icon('upload') . h(t('snd_upload')) . '</button></div></form></section>';
    echo '<section class="card"><h2>' . site_icon('filters') . h(t('snd_limits_title')) . '</h2>'
        . '<form method="post" class="form site-settings snd-limits">' . csrf_field() . '<input type="hidden" name="action" value="limits"><div class="even-grid">';
    foreach (['max_kb'=>'snd_lim_max_kb', 'max_s'=>'snd_lim_max_s', 'max_count'=>'snd_lim_max_count', 'total_mb'=>'snd_lim_total_mb'] as $key => $label) {
        [, $low, $high] = SOUNDS_LIMITS[$key];
        echo '<label>' . h(t($label)) . '<input type="number" name="' . $key . '" min="' . $low . '" max="' . $high . '" step="1" required value="' . (int) $lim[$key] . '"></label>';
    }
    echo '</div><p class="dim small">' . h(t('snd_limits_help')) . '</p><div><button class="primary" type="submit">' . site_icon('save') . h(t('snd_limits_save'))
        . '</button></div></form></section>';
    // which events a sound is the default of
    $of = [];
    foreach ($defaults as $k => $id) if ($id !== '') $of[$id][] = t('snd_ev_' . $k);
    echo '<section class="card"><h2>' . site_icon('music') . h(t('snd_admin_list')) . ' (' . count($lib) . ')</h2>'
        . '<ul class="snd-lib" data-snd-tiles data-label-play="' . h(t('snd_play')) . '" data-label-stop="' . h(t('snd_stop')) . '">';
    foreach ($lib as $id => $s) {
        echo '<li class="snd-tile' . ($s['custom'] ? ' custom' : '') . '"><a class="snd-play" href="' . h($s['url']) . '" data-snd-play role="button" title="' . h(t('snd_play'))
            . '" aria-label="' . h(t('snd_play') . ': ' . $s['name']) . '">' . site_icon('play') . '</a>'
            . '<div class="snd-tile-main"><strong class="snd-tile-name">' . h($s['name']) . '</strong><span class="snd-tile-meta">' . h(sound_tile_meta($s)) . '</span>'
            . (isset($of[$id]) ? '<span class="snd-tile-uses">' . h(t('snd_default_of', implode(', ', $of[$id]))) . '</span>' : '') . '</div>';
        if ($s['custom']) {
            echo '<details class="snd-tile-edit"><summary title="' . h(t('snd_edit')) . '" aria-label="' . h(t('snd_edit') . ': ' . $s['name']) . '">' . site_icon('edit') . '</summary>'
                . '<div class="snd-tile-forms"><form method="post" class="snd-rename">' . csrf_field() . '<input type="hidden" name="id" value="' . h($s['num']) . '">'
                . '<input name="name" required minlength="' . SOUNDS_NAME_MIN . '" maxlength="' . SOUNDS_NAME_MAX . '" value="' . h($s['name']) . '" aria-label="' . h(t('snd_name')) . '">'
                . '<button class="btn small" name="action" value="rename">' . site_icon('save') . h(t('snd_rename')) . '</button></form>'
                . '<form method="post" class="snd-delete" data-confirm="' . h(t('snd_delete_ask', $s['name'])) . '">' . csrf_field()
                . '<input type="hidden" name="id" value="' . h($s['num']) . '"><button class="btn small ghost" name="action" value="delete">' . site_icon('delete')
                . h(t('snd_delete')) . '</button></form></div></details>';
        }
        echo '</li>';
    }
    echo '</ul></section></div>';
    page_foot();
}

// "built in · MP3 · 24 KB · 1.2 s": the kind, size and length of a sound for its tile. A shipped file is measured here,
// on the admin's page only (no other page reads the files).
function sound_tile_meta(array $s): string
{
    $parts = [t($s['custom'] ? 'snd_custom' : 'snd_builtin')];
    if ($s['custom']) {
        [$kind, $size, $ms] = [(string) $s['kind'], (int) $s['size'], $s['ms']];
    } else {
        $file = (string) ($s['file'] ?? '');
        $bytes = $file !== '' && is_file($file) ? (string) file_get_contents($file, false, null, 0, 4 << 20) : '';
        $sniff = $bytes !== '' ? sound_sniff($bytes) : null;
        [$kind, $size, $ms] = [(string) ($sniff['kind'] ?? strtolower(pathinfo($file, PATHINFO_EXTENSION))), strlen($bytes), $sniff['ms'] ?? null];
    }
    if ($kind !== '') $parts[] = strtoupper($kind);
    if ($size > 0) $parts[] = sound_size($size);
    if ($ms !== null) $parts[] = sound_length($ms);
    return implode(' · ', $parts);
}
