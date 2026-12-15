<?php
// Admin: Settings - the features of the site an admin turns on and tunes: the tab "All maps" (lib/allmaps.php),
// the chat of the website (lib/webchat.php) and, since 7.9.0, the seconds of a time in a tooltip (assets/app.js); since
// 7.12.2 also the record of the column "Last record" of the climb maps (pages/public.php).
declare(strict_types=1);

function admin_settings(): void
{
    $target = ['p' => 'admin', 'a' => 'settings'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = post_str('action', 16);
        if (!csrf_ok()) {
            flash('bad', t('form_expired'));
            redirect(url($target));
        }
        try {
            if ($action === 'allmaps') {
                $on = [];
                foreach ((array) ($_POST['servers'] ?? []) as $id) {
                    if (is_string($id) && ctype_digit($id) && isset(registered_servers()[(int) $id])) $on[] = (int) $id;
                }
                $per = filter_var($_POST['per_page'] ?? null, FILTER_VALIDATE_INT);
                $parallel = filter_var($_POST['pack_parallel'] ?? null, FILTER_VALIDATE_INT);
                $daily = filter_var($_POST['pack_daily'] ?? null, FILTER_VALIDATE_INT);
                allmaps_save($on, post_str('who', 8), $per === false ? 0 : (int) $per, ['downloads' => post_str('downloads', 1) === '1',
                    'pack' => post_str('pack', 8), 'pack_parallel' => $parallel === false ? 0 : (int) $parallel, 'pack_daily' => $daily === false ? -1 : (int) $daily]);
                flash('ok', t('allmaps_saved'));
            } elseif ($action === 'webchat') {
                $values = [];
                foreach (array_keys(WEBCHAT_LIMITS) as $key) {
                    $n = filter_var($_POST[$key] ?? null, FILTER_VALIDATE_INT);
                    $values[$key] = $n === false ? WEBCHAT_LIMITS[$key][0] : (int) $n;
                }
                webchat_save_settings(post_str('on', 1) === '1', $values);
                flash('ok', t('webchat_saved'));
            } elseif ($action === 'times') {
                // 7.12.2: the record of the column "Last record" of the climb maps, checked before anything is saved
                last_record_mode_save(post_str('last_record', 12));
                sec_tips_save(post_str('sec_tip', 1) === '1');
                flash('ok', t('times_saved'));
            } elseif ($action === 'pack_build') {
                // the archives of the whole collection of one server: in the background after the answer (PHP-FPM),
                // else for a minute now (the next press goes on where this one stopped)
                $sid = (int) post_str('sid', 9);
                if (!isset(registered_servers()[$sid]) || !allmaps_visible($sid) || !allmaps_pack_variants()) throw new InvalidArgumentException(t('adm_bad_action'));
                if (function_exists('fastcgi_finish_request')) {
                    allmaps_pack_refresh_later($sid, true);
                    flash('ok', t('allmaps_pack_started'));
                } else {
                    @set_time_limit(120);
                    flash(allmaps_pack_build($sid, 50) ? 'ok' : 'info', t(allmaps_pack_state($sid)['fresh'] ? 'allmaps_pack_ready' : 'allmaps_pack_partly'));
                }
            } else {
                flash('bad', t('adm_bad_action'));
            }
        } catch (InvalidArgumentException $e) {
            flash('bad', $e->getMessage());
        } catch (Throwable $e) {
            error_log('ZitroStats website: settings: ' . $e->getMessage());
            flash('bad', t('failed'));
        }
        redirect(url($target) . (in_array($action, ['allmaps', 'pack_build'], true) ? '#allmaps' : ($action === 'webchat' ? '#webchat' : ($action === 'times' ? '#times' : ''))));
    }
    page_head(t('settings_title'), 'admin');
    admin_tabs('settings');
    echo '<h1>' . site_icon('settings') . ' ' . h(t('settings_title')) . '</h1>';
    $s = allmaps_settings();
    echo '<section class="card settings-card" id="allmaps"><h2>' . site_icon('allmaps') . ' ' . h(t('allmaps_settings')) . '</h2>'
        . '<p class="dim">' . h(t('allmaps_settings_help')) . '</p>'
        . '<form method="post" class="form settings-form" action="' . h(url($target)) . '">' . csrf_field()
        . '<input type="hidden" name="action" value="allmaps"><fieldset class="settings-servers"><legend>' . h(t('allmaps_on_for')) . '</legend>';
    foreach (registered_servers() as $id => $server) {
        echo '<label class="check"><input type="checkbox" name="servers[]" value="' . (int) $id . '"' . (!empty($s['servers'][$id]) ? ' checked' : '')
            . '> ' . h($server['name']) . '</label>';
    }
    echo '</fieldset><div class="limit-grid"><label>' . h(t('allmaps_who')) . '<select name="who">';
    foreach (ALLMAPS_WHO as $who) {
        echo '<option value="' . h($who) . '"' . ($s['who'] === $who ? ' selected' : '') . '>' . h(t('who_' . $who)) . '</option>';
    }
    echo '</select></label><label>' . h(t('allmaps_per_page')) . '<select name="per_page">';
    foreach (ALLMAPS_PER_PAGE as $n) {
        echo '<option value="' . $n . '"' . ($s['per_page'] === $n ? ' selected' : '') . '>' . $n . '</option>';
    }
    echo '</select></label></div>';
    // 7.2.0: the downloads of the tab (one map with its files, the whole collection streamed as one ZIP)
    echo '<fieldset class="settings-downloads"><legend>' . h(t('allmaps_downloads')) . '</legend>'
        . '<label class="check"><input type="checkbox" name="downloads" value="1"' . ($s['downloads'] ? ' checked' : '') . '> ' . h(t('allmaps_downloads_one')) . '</label>'
        . '<div class="limit-grid"><label>' . h(t('allmaps_pack_offer')) . '<select name="pack">';
    foreach (ALLMAPS_PACKS as $pack) echo '<option value="' . $pack . '"' . ($s['pack'] === $pack ? ' selected' : '') . '>' . h(t('allmaps_pack_opt_' . $pack)) . '</option>';
    echo '</select></label><label>' . h(t('allmaps_pack_parallel')) . '<input type="number" name="pack_parallel" min="1" max="4" required value="' . (int) $s['pack_parallel'] . '"></label>'
        . '<label>' . h(t('allmaps_pack_daily')) . '<input type="number" name="pack_daily" min="0" max="1000" required value="' . (int) $s['pack_daily'] . '"></label></div>'
        . '<small class="dim">' . h(t('allmaps_pack_limits_help')) . '</small></fieldset>'
        . '<div><button class="primary">' . site_icon('save') . ' ' . h(t('settings_save')) . '</button></div></form>';
    // how far the pictures of the cards are
    $shown = false;
    foreach (registered_servers() as $id => $server) {
        if (empty($s['servers'][$id])) continue;
        [$done, $all] = allmaps_thumb_progress(allmaps_index((int) $id), (int) $id);
        echo '<p class="settings-progress">' . h(t('allmaps_pictures', $server['name'], fmt_num($done), fmt_num($all))) . '</p>';
        $shown = true;
    }
    if ($shown) {
        $command = 'sudo -u <web user> nice -n 19 ionice -c3 php ' . ZS_ROOT . '/tools/thumbs.php';
        echo '<p class="dim small">' . h(t('allmaps_pictures_help', '')) . '<code>' . h($command) . '</code></p>';
    }
    // the archives of the whole collection: how far each server is, and the button that prepares them
    if ($shown && allmaps_pack_variants()) {
        echo '<h3>' . site_icon('box') . ' ' . h(t('allmaps_pack')) . '</h3><ul class="pack-status">';
        foreach (registered_servers() as $id => $server) {
            if (empty($s['servers'][$id])) continue;
            $state = allmaps_pack_state((int) $id);
            $total = (int) ($state['total'] ?? 0);
            if ($state['fresh']) {
                $parts = [];
                foreach (allmaps_pack_variants() as $v) {
                    $parts[] = t('allmaps_pack_' . $v) . ': ' . t('allmaps_pack_files', fmt_num((int) $state['variants'][$v]['files'])) . ', '
                        . allmaps_size_text((int) $state['variants'][$v]['bytes']);
                }
                $text = '<span class="badge ok">' . h(t('allmaps_pack_state_ready')) . '</span> ' . h(implode(' · ', $parts))
                    . ' <span class="dim">(' . h(community_date((int) ($state['built'] ?? 0))) . ')</span>'
                    . ((int) ($state['skipped'] ?? 0) > 0 ? ' <span class="badge warn">' . h(t('allmaps_pack_skipped', fmt_num((int) $state['skipped']))) . '</span>' : '');
            } elseif (($state['status'] ?? '') === 'building' && $total > 0) {
                $text = '<span class="badge warn">' . h(t('allmaps_pack_building', (int) floor(100 * (int) ($state['done'] ?? 0) / $total))) . '</span>';
            } else {
                $text = '<span class="badge info">' . h(t('allmaps_pack_state_none')) . '</span>';
            }
            echo '<li><strong>' . h($server['name']) . '</strong> ' . $text;
            if (!$state['fresh']) {
                echo '<form method="post" class="inline-form" action="' . h(url($target)) . '">' . csrf_field()
                    . '<input type="hidden" name="action" value="pack_build"><input type="hidden" name="sid" value="' . (int) $id . '">'
                    . '<button type="submit" class="small">' . site_icon('box') . ' ' . h(t('allmaps_pack_build')) . '</button></form>';
            }
            echo '</li>';
        }
        $command = 'sudo -u <web user> nice -n 19 ionice -c3 php ' . ZS_ROOT . '/tools/thumbs.php --pack';
        echo '</ul><p class="dim small">' . h(t('allmaps_pack_cli')) . ' <code>' . h($command) . '</code></p>';
    }
    echo '</section>';
    webchat_settings_card($target);
    times_settings_card($target);
    page_foot();
}

// The chat of the website: on or off, and its flood guard; which servers can take lines (their exchange)
function webchat_settings_card(array $target): void
{
    $w = webchat_settings();
    $ready = [];
    foreach (registered_servers() as $id => $server) {
        if (rotation_dir((int) $id) !== null) $ready[] = $server['name'];
    }
    echo '<section class="card settings-card" id="webchat"><h2>' . site_icon('send') . ' ' . h(t('webchat_title')) . '</h2>'
        . '<p class="dim">' . h(t('webchat_help')) . '</p>'
        . '<form method="post" class="form settings-form" action="' . h(url($target)) . '">' . csrf_field()
        . '<input type="hidden" name="action" value="webchat">'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . ($w['on'] ? ' checked' : '') . '> ' . h(t('webchat_on')) . '</label>'
        . '<div class="limit-grid">';
    foreach (WEBCHAT_LIMITS as $key => [, $low, $high]) {
        echo '<label>' . h(t('webchat_' . $key)) . '<input type="number" name="' . $key . '" min="' . $low . '" max="' . $high . '" required value="' . (int) $w[$key] . '"></label>';
    }
    echo '</div><small class="dim">' . h($ready ? t('webchat_servers', implode(', ', $ready)) : t('webchat_no_exchange')) . '</small>'
        . '<div><button class="primary">' . site_icon('save') . ' ' . h(t('settings_save')) . '</button></div></form></section>';
}

// 7.9.0: the times of runs and records: their seconds in a tooltip (assets/app.js), on by default. 7.12.2: which record
// the column "Last record" of the list of climb maps and its default order go by (lib/site_settings.php last_record_mode)
function times_settings_card(array $target): void
{
    $mode = last_record_mode();
    echo '<section class="card settings-card" id="times"><h2>' . site_icon('timer') . ' ' . h(t('times_title')) . '</h2>'
        . '<p class="dim">' . h(t('times_help')) . '</p>'
        . '<form method="post" class="form settings-form" action="' . h(url($target)) . '">' . csrf_field()
        . '<input type="hidden" name="action" value="times">'
        . '<label class="check"><input type="checkbox" name="sec_tip" value="1"' . (sec_tips_on() ? ' checked' : '') . '> <span>' . h(t('times_sec_tip')) . '</span></label>'
        . '<fieldset class="settings-choice"><legend>' . h(t('times_last_record')) . '</legend>';
    foreach (LAST_RECORD_MODES as $m) {
        echo '<label class="check"><input type="radio" name="last_record" value="' . $m . '"' . ($m === $mode ? ' checked' : '') . '> '
            . h(t('times_last_record_' . $m)) . '</label>';
    }
    echo '<small class="dim">' . h(t('times_last_record_help')) . '</small></fieldset>'
        . '<div><button class="primary">' . site_icon('save') . ' ' . h(t('settings_save')) . '</button></div></form></section>';
}
