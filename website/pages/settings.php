<?php
// Admin: Settings - the features of the site an admin turns on and tunes: the tab "All maps" (lib/allmaps.php).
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
                allmaps_save($on, post_str('who', 8), $per === false ? 0 : (int) $per);
                flash('ok', t('allmaps_saved'));
            } else {
                flash('bad', t('adm_bad_action'));
            }
        } catch (InvalidArgumentException $e) {
            flash('bad', $e->getMessage());
        } catch (Throwable $e) {
            error_log('ZitroStats website: settings: ' . $e->getMessage());
            flash('bad', t('failed'));
        }
        redirect(url($target) . ($action === 'allmaps' ? '#allmaps' : ''));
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
    echo '</select></label></div><div><button class="primary">' . site_icon('save') . ' ' . h(t('settings_save')) . '</button></div></form>';
    // how far the pictures of the cards are
    $shown = false;
    foreach (registered_servers() as $id => $server) {
        if (empty($s['servers'][$id])) continue;
        [$done, $all] = allmaps_thumb_progress(allmaps_index((int) $id));
        echo '<p class="settings-progress">' . h(t('allmaps_pictures', $server['name'], fmt_num($done), fmt_num($all))) . '</p>';
        $shown = true;
    }
    if ($shown) {
        $command = 'sudo -u <web user> nice -n 19 ionice -c3 php ' . ZS_ROOT . '/tools/thumbs.php';
        echo '<p class="dim small">' . h(t('allmaps_pictures_help', '')) . '<code>' . h($command) . '</code></p>';
    }
    echo '</section>';
    page_foot();
}
