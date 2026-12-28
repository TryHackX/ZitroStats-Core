<?php
// 7.5.0: Admin → Game settings (p=admin&a=gamesettings): the keys of settings.ini of a game server the website may
// change - gameplay, messages and limits; the list is the library's (source_dll/zs_setedit.pas), never paths,
// passwords, commands, the database or the keeping of data - with one deliberate exception since 7.12.0, the fight log
// ([FightLog], PLAN.md 9.7): its review step says in red that a smaller KeepDays or MaxSizeMB removes the oldest fights
// for good, and what switching it off keeps (game_setting_warning). The library sends the keys with their values, types,
// limits and defaults (zs_server.settings, with the hash of the file). A change is a row of zs_settings_requests: one
// line per key, "Section.Key=value", or "Section.Key" alone = back to the default. The library takes it at its next
// pass, checks it with its own parser, refuses it when the file changed since the page read it, keeps the old file
// in BackupPath, writes the new one and loads it as /zs_reload does; its answer and the keys it changed (old and new
// values) come back into the row. The page shows the changes before they go (a second step, with the password of the
// panel again), one request at a time per server, and a history whose Undo puts a key back the same way.
declare(strict_types=1);

function game_settings_ready(): bool
{
    return has_table('zs_server') && has_column('zs_server', 'settings');
}

function game_settings_of(int $sid): array
{
    $raw = val('SELECT settings FROM zs_server WHERE server_id = ?', [$sid]);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || !is_array($j['keys'] ?? null) || !is_string($j['hash'] ?? null)) return [];
    $j['keys'] = array_values(array_filter($j['keys'], fn($k) => is_array($k) && isset($k['section'], $k['key'], $k['type'], $k['value'], $k['def'])));
    return $j;
}

// The value of one key ("Section.Key") as the game server sent it, null when it sent none.
function game_setting_value(int $sid, string $name): ?string
{
    foreach (game_settings_ready() ? game_settings_of($sid)['keys'] ?? [] : [] as $k) {
        if (game_setting_name($k) === $name) return (string) $k['value'];
    }
    return null;
}

function game_settings_rows(int $sid, int $limit = 20): array
{
    if (!has_table('zs_settings_requests')) return [];
    return rows('SELECT id, admin, created_at, payload, applied_at, result, changes, ' . server_op_ages_sql() . ' FROM zs_settings_requests WHERE server_id = ? ORDER BY id DESC LIMIT '
        . max(1, min(100, $limit)), [$sid]);
}

// the request of the server that waits for its answer, or null
function game_settings_open(int $sid): ?array
{
    foreach (game_settings_rows($sid, 3) as $r) {
        if (admin_op_answer($r)['open']) return $r;
    }
    return null;
}

// the changes as the admin checked them: the save sends them only when the values give the same lines again
function game_settings_digest(array $review): string
{
    return hash('sha256', implode("\n", array_column($review, 'line')));
}

function game_setting_name(array $k): string
{
    return $k['section'] . '.' . $k['key'];
}

function game_setting_id(array $k): string
{
    return 'gs-' . strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', game_setting_name($k)));
}

function game_setting_label(array $k): string
{
    $key = 'gs_k_' . strtolower($k['section'] . '_' . $k['key']);
    $label = t($key);
    return $label === $key ? (string) $k['key'] : $label;
}

function game_setting_desc(array $k): string
{
    $key = 'gs_d_' . strtolower($k['section'] . '_' . $k['key']);
    $desc = t($key);
    return $desc === $key ? '' : $desc;
}

// a value as the page shows it
function game_setting_show(array $k, string $v): string
{
    if ($k['type'] === 'bool') return t($v === '1' ? 'gs_on' : 'gs_off');
    if ($k['type'] === 'choice') {
        // 7.13.0: a key's own words first (Climb.Review "all" is not RankedMaps' "all maps")
        $own = 'gs_c_' . strtolower($k['section'] . '_' . $k['key'] . '_' . $v);
        $hint = t($own);
        if ($hint === $own) $hint = t('gs_c_' . strtolower($v));
        return $hint === 'gs_c_' . strtolower($v) ? $v : $v . ' (' . $hint . ')';
    }
    if ($k['type'] === 'text' && $v === '') return t('gs_empty');
    // a Polish page writes 7,5 as its number fields show it; the file keeps 7.5
    if ($k['type'] === 'float' && lang() === 'pl') return str_replace('.', ',', $v);
    return $v;
}

// the value as the library would read it ($norm), or why not ($why): the same rules as SettingValid of the library
function game_setting_valid(array $k, string $v, ?string &$norm, ?string &$why): bool
{
    $norm = null;
    $why = null;
    $v = trim($v);
    switch ($k['type']) {
        case 'bool':
            $l = strtolower($v);
            if (in_array($l, ['1', 'true', 'yes', 'on'], true)) $norm = '1';
            elseif (in_array($l, ['0', 'false', 'no', 'off'], true)) $norm = '0';
            else $why = t('gs_err_bool');
            break;
        case 'int':
            if (!preg_match('/^-?\d{1,10}$/', $v)) $why = t('gs_err_int');
            elseif ((int) $v < (float) ($k['min'] ?? PHP_INT_MIN) || (int) $v > (float) ($k['max'] ?? PHP_INT_MAX)) $why = t('gs_err_range', t('gs_range', $k['min'], $k['max']));
            else $norm = (string) (int) $v;
            break;
        case 'float':
            $v = str_replace(',', '.', $v);
            if (!is_numeric($v) || !is_finite((float) $v)) $why = t('gs_err_num');
            elseif ((float) $v < (float) ($k['min'] ?? -INF) || (float) $v > (float) ($k['max'] ?? INF)) $why = t('gs_err_range', t('gs_range', $k['min'], $k['max']));
            else $norm = rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
            break;
        case 'choice':
            $l = strtolower($v);
            if (in_array($l, array_map('strtolower', (array) ($k['choices'] ?? [])), true)) $norm = $l;
            else $why = t('gs_err_choice');
            break;
        default:
            if (preg_match('/[\x00-\x1F\x7F]/', $v)) $why = t('gs_err_text');
            elseif (mb_strlen($v, 'UTF-8') > (int) ($k['max'] ?? 255)) $why = t('gs_err_long', (int) ($k['max'] ?? 255));
            else $norm = $v;
    }
    return $norm !== null;
}

// 7.12.0 (PLAN.md 9.7): what a change does beyond its value, for the review step ('' for nothing): the fight log - a
// smaller KeepDays or MaxSizeMB removes the oldest fights at the next pass and cannot be undone; switched off, the
// fights written stay and are shown, and the disk gets no space back
function game_setting_warning(array $c): string
{
    $k = $c['key'];
    if (strcasecmp((string) $k['section'], 'FightLog') !== 0) return '';
    $key = strtolower((string) $k['key']);
    if (in_array($key, ['keepdays', 'maxsizemb'], true) && is_numeric($c['old']) && is_numeric($c['new']) && (float) $c['new'] < (float) $c['old']) {
        return '<p class="note bad gs-warn">' . site_icon('warning') . ' ' . h(t('gs_warn_fightlog_less')) . '</p>';
    }
    if ($key === 'enabled' && (string) $c['old'] === '1' && (string) $c['new'] === '0') return '<p class="note info gs-warn">' . h(t('gs_warn_fightlog_off')) . '</p>';
    return '';
}

function game_setting_same(array $k, string $a, string $b): bool
{
    if ($k['type'] === 'float') return is_numeric($a) && is_numeric($b) && abs((float) $a - (float) $b) <= 0.01;
    if ($k['type'] === 'choice') return strtolower($a) === strtolower($b);
    return $a === $b;
}

// The changes the form asks for against the values the server sent: [changes, errors]; a change: name, key, old
// (the value now), new (what it will read), remove (back to the default), line (of the request).
function game_settings_changes(array $keys, array $values, array $defaults): array
{
    $changes = [];
    $errors = [];
    foreach ($keys as $k) {
        $name = game_setting_name($k);
        $old = (string) $k['value'];
        if (!empty($defaults[$name]) && !empty($k['set'])) {
            $changes[] = ['name' => $name, 'key' => $k, 'old' => $old, 'new' => (string) $k['def'], 'remove' => true, 'line' => $name];
            continue;
        }
        if (!array_key_exists($name, $values) || !is_string($values[$name])) continue;
        if (!game_setting_valid($k, $values[$name], $norm, $why)) {
            $errors[$name] = t('gs_bad_value', game_setting_label($k), $why);
            continue;
        }
        if (!game_setting_same($k, $norm, $old)) {
            $changes[] = ['name' => $name, 'key' => $k, 'old' => $old, 'new' => $norm, 'remove' => false, 'line' => $name . '=' . $norm];
        }
    }
    return [$changes, $errors];
}

// the posted form: name => value, name => back to the default (PHP turns the dots of the names into _, so the
// form sends the names in the keys of arrays: k[Section.Key], d[Section.Key])
function game_settings_posted(): array
{
    $values = [];
    foreach ((array) ($_POST['k'] ?? []) as $name => $v) {
        if (is_string($name) && is_string($v) && strlen($v) <= 1000) $values[$name] = $v;
    }
    $defaults = [];
    foreach ((array) ($_POST['d'] ?? []) as $name => $v) {
        if (is_string($name) && $v === '1') $defaults[$name] = true;
    }
    return [$values, $defaults];
}

function admin_game_settings(): void
{
    $sid = server_id();
    $target = ['p' => 'admin', 'a' => 'gamesettings'];
    $ready = game_settings_ready() && !all_servers_view() && isset(registered_servers()[$sid]);
    $settings = $ready ? game_settings_of($sid) : [];
    $keys = $settings['keys'] ?? [];
    $values = [];
    $defaults = [];
    $review = null;
    $errors = [];
    $notice = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!csrf_ok()) {
            flash('bad', t('form_expired'));
            redirect(url($target));
        }
        if (!$keys) {
            flash('bad', t('adm_bad_action'));
            redirect(url($target));
        }
        [$values, $defaults] = game_settings_posted();
        [$review, $errors] = game_settings_changes($keys, $values, $defaults);
        if (post_str('op', 8) === 'save' && !$errors) {
            $server = (string) registered_servers()[$sid]['name'];
            if (!$review) {
                flash('info', t('gs_nothing'));
                redirect(url($target));
            }
            if (!hash_equals((string) $settings['hash'], post_str('hash', 64))) {
                $notice = t('gs_stale');
            } elseif (!hash_equals(game_settings_digest($review), post_str('reviewed', 64))) {
                // a value was changed after the check: the changes as they are now are shown to be checked again
                $notice = t('gs_review_changed');
            } elseif (($why = admin_reauth()) !== '') {
                $notice = $why;
            } elseif (!has_table('zs_settings_requests')) {
                $notice = t('gs_no_table');
            } elseif (($open = game_settings_open($sid)) !== null) {
                $notice = t('gs_pending', fmt_date($open['created_at']));
            } else {
                try {
                    q('INSERT INTO zs_settings_requests (server_id, admin, file_hash, payload) VALUES (?, ?, ?, ?)',
                        [$sid, admin_name(), (string) $settings['hash'], implode("\n", array_column($review, 'line'))]);
                    flash('ok', t('gs_sent', $server));
                    redirect(url($target) . '#gs-history');
                } catch (Throwable $e) {
                    error_log('ZitroStats website: game settings: ' . $e->getMessage());
                    $notice = has_table('zs_settings_requests') ? t('failed') : t('gs_no_table');
                }
            }
        }
    } elseif ($keys && ($undo = get_str('undo', 120)) !== '') {
        // Undo of the history: the old value of one key in the form, its change shown for saving
        foreach ($keys as $k) {
            if (game_setting_name($k) !== $undo) continue;
            $old = get_str('to', 255);
            if (get_str('def', 1) === '1') $defaults[$undo] = true;
            else $values[$undo] = $old;
            [$review, $errors] = game_settings_changes($keys, $values, $defaults);
            if (!$review && !$errors) $notice = t('gs_nothing');
        }
    }
    page_head(t('gs_title'), 'admin');
    admin_tabs('gamesettings');
    echo '<h1>' . site_icon('gamesettings') . h(t('gs_title')) . (all_servers_view() ? '' : ' <span class="dim">' . h(server_name()) . '</span>') . '</h1>';
    if (all_servers_view() || !isset(registered_servers()[$sid])) {
        echo '<p class="note info">' . h(t('data_pick_server')) . '</p><ul class="data-servers">';
        foreach (registered_servers() as $id => $server) {
            echo '<li><a class="btn" href="' . h(url(['s' => $id, 'p' => 'admin', 'a' => 'gamesettings'])) . '">' . site_icon('server') . h($server['name']) . '</a></li>';
        }
        echo '</ul>';
        page_foot();
        return;
    }
    $backups = server_backups($sid);
    $days = (int) ($backups['days'] ?? 0);
    echo '<p class="dim data-lead">' . h(t('gs_lead')) . ' ' . h($days > 0 ? t('gs_lead_days', $days) : t('gs_lead_keep')) . '</p>';
    if (!$keys) {
        echo '<p class="note warn">' . h(t('gs_none')) . '</p>';
        page_foot();
        return;
    }
    if (!has_table('zs_settings_requests')) echo '<p class="note warn">' . h(t('gs_no_table')) . '</p>';
    if (empty($settings['active'])) echo '<p class="note warn">' . site_icon('warning') . ' ' . h(t('gs_not_active')) . '</p>';
    if ((int) ($settings['warnings'] ?? 0) > 0) echo '<p class="note info">' . h(t('gs_warnings', (int) $settings['warnings'])) . '</p>';
    $open = game_settings_open($sid);
    if ($open !== null) {
        // a page of a POST (the review) is not loaded again: the browser would ask to send the form again
        $wait = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' ? ' data-refresh-wait="15"' : '';
        echo '<p class="note info data-open" role="status"' . $wait . '>' . site_icon('pending') . ' ' . h(t('gs_pending', fmt_date($open['created_at'])))
            . ' <span class="dim small">' . h(t('op_refresh_note')) . '</span></p>';
    }
    $byName = [];
    foreach ($keys as $k) $byName[game_setting_name($k)] = $k;
    echo '<form method="post" class="gs-form" action="' . h(url($target)) . '" novalidate>' . csrf_field()
        . '<input type="hidden" name="hash" value="' . h((string) $settings['hash']) . '"><fieldset class="gs-fields"' . ($open !== null ? ' disabled' : '') . '>'
        . '<div class="gs-bar"><label class="gs-find">' . site_icon('search') . '<span class="sr-only">' . h(t('gs_search')) . '</span><input type="search" data-gs-filter placeholder="'
        . h(t('gs_search')) . '" aria-label="' . h(t('gs_search')) . '"></label><button type="submit" name="op" value="review" class="primary">' . site_icon('review')
        . h(t('gs_review_btn')) . '</button></div>';
    echo '<p class="small dim gs-scope">' . h(t(!empty($settings['climb']) ? 'gs_climb' : 'gs_match')) . '</p>';
    if ($notice !== '') echo '<p class="note bad" role="alert">' . h($notice) . '</p>';
    if ($errors) {
        echo '<div class="note bad" role="alert"><ul class="gs-errors">';
        foreach ($errors as $name => $text) echo '<li><a href="#' . h(game_setting_id($byName[$name])) . '">' . h($text) . '</a></li>';
        echo '</ul></div>';
    }
    if ($review !== null && !$errors) {
        $server = (string) registered_servers()[$sid]['name'];
        echo '<section class="card gs-review" id="gs-review" aria-labelledby="gs-review-title"><h2 id="gs-review-title">' . site_icon('review') . h(t('gs_review_title', $server)) . '</h2>';
        if (!$review) {
            echo '<p class="dim">' . h(t('gs_review_none')) . '</p>';
        } else {
            echo '<div class="scroll"><table class="list"><thead><tr><th scope="col">' . h(t('gs_col_change')) . '</th><th scope="col">' . h(t('gs_review_default'))
                . '</th></tr></thead><tbody>';
            foreach ($review as $c) {
                $k = $c['key'];
                echo '<tr><td><strong>' . h(game_setting_label($k)) . '</strong> <code>' . h($c['name']) . '</code><div class="gs-diff"><del>' . h(game_setting_show($k, $c['old']))
                    . '</del> → <ins>' . h($c['remove'] ? t('gs_val_default', game_setting_show($k, $c['new'])) : game_setting_show($k, $c['new'])) . '</ins></div>'
                    . game_setting_warning($c) . '</td><td>'
                    . h(game_setting_show($k, (string) $k['def'])) . '</td></tr>';
            }
            echo '</tbody></table></div><input type="hidden" name="reviewed" value="' . h(game_settings_digest($review)) . '">' . admin_reauth_guard(false, 'save')
                . '<div class="op-submit"><button type="submit" name="op" value="save" class="bad">' . site_icon('save')
                . h(t('gs_save_btn')) . '</button></div>';
        }
        echo '</section>';
    }
    // the two fields of [Climb] that wait while a rule of the website decides which runs need an admin
    require_once ZS_ROOT . '/pages/review_policy.php';
    $rule = review_policy_active($sid);
    $rule = $rule === null || $rule['mode'] === 'legacy' ? '' : review_policy_summary($rule['mode'] . ':' . (int) $rule['ticks']);
    $section = '';
    foreach ($keys as $k) {
        $name = game_setting_name($k);
        if ($k['section'] !== $section) {
            if ($section !== '') echo '</div></details>';
            $section = (string) $k['section'];
            $label = t('gs_sec_' . strtolower($section));
            echo '<details class="card gs-section" open><summary><h2><i class="fa-solid fa-chevron-right gs-chev" aria-hidden="true"></i>'
                . h($label === 'gs_sec_' . strtolower($section) ? $section : $label) . ' <code>[' . h($section) . ']</code></h2></summary>'
                . '<div class="gs-keys">';
        }
        $id = game_setting_id($k);
        $value = array_key_exists($name, $values) ? $values[$name] : (string) $k['value'];
        $changed = !game_setting_same($k, (string) $k['value'], (string) $k['def']);
        $desc = game_setting_desc($k);
        $idle = $rule !== '' && in_array(strtolower($name), ['climb.review', 'climb.reviewimprovepercent'], true)
            ? '<p class="small gs-idle">' . site_icon('warning') . ' <a href="' . h(url(['p' => 'admin', 'a' => 'rules', 's' => $sid])) . '">' . h(t('gs_review_rule_now', $rule)) . '</a></p>' : '';
        echo '<div class="gs-key' . (isset($errors[$name]) ? ' gs-bad' : '') . '" id="' . h($id) . '" data-gs-text="' . h(mb_strtolower($section . ' ' . $k['key'] . ' '
            . game_setting_label($k) . ' ' . $desc, 'UTF-8')) . '"><div class="gs-key-head"><label for="' . h($id) . '-in">' . h(game_setting_label($k)) . '</label> <code>'
            . h((string) $k['key']) . '</code>' . ($changed ? ' <span class="badge warn">' . h(t('gs_changed')) . '</span>' : '')
            . (!empty($k['set']) ? ' <span class="badge info">' . h(t('gs_set')) . '</span>' : '') . '</div>' . ($desc !== '' ? '<p class="gs-desc">' . h($desc) . '</p>' : '') . $idle
            . '<div class="gs-input">' . game_setting_input($k, $id . '-in', $value) . '<span class="small dim">' . h(t('gs_default', game_setting_show($k, (string) $k['def'])))
            . ($k['type'] === 'int' || $k['type'] === 'float' ? ' · ' . h(t('gs_range_label', game_setting_show($k, (string) $k['min']), game_setting_show($k, (string) $k['max']))) : '')
            . ($k['type'] === 'text' ? ' · ' . h(t('gs_max_chars', (int) $k['max'])) : '') . '</span>';
        if (!empty($k['set'])) {
            echo '<label class="gs-default" title="' . h(t('gs_reset_default_title')) . '"><input type="checkbox" name="d[' . h($name) . ']" value="1"'
                . (!empty($defaults[$name]) ? ' checked' : '') . '> ' . h(t('gs_reset_default')) . '</label>';
        }
        echo '</div></div>';
    }
    if ($section !== '') echo '</div></details>';
    echo '<p class="dim gs-filter-none" hidden>' . h(t('gs_search_none')) . '</p></fieldset></form>';
    game_settings_history($sid, $byName);
    game_settings_copies($backups);
    page_foot();
}

function game_setting_input(array $k, string $id, string $value): string
{
    $name = 'k[' . game_setting_name($k) . ']';
    $base = ' id="' . h($id) . '" name="' . h($name) . '"';
    switch ($k['type']) {
        case 'bool':
            return '<select' . $base . '><option value="1"' . ($value === '1' ? ' selected' : '') . '>' . h(t('gs_on')) . '</option><option value="0"'
                . ($value !== '1' ? ' selected' : '') . '>' . h(t('gs_off')) . '</option></select>';
        case 'choice':
            $html = '<select' . $base . '>';
            foreach ((array) ($k['choices'] ?? []) as $c) {
                $html .= '<option value="' . h((string) $c) . '"' . (strtolower($value) === strtolower((string) $c) ? ' selected' : '') . '>'
                    . h(game_setting_show($k, (string) $c)) . '</option>';
            }
            return $html . '</select>';
        case 'int':
        case 'float':
            return '<input type="number" inputmode="' . ($k['type'] === 'int' ? 'numeric' : 'decimal') . '"' . $base . ' value="' . h($value) . '" min="' . h((string) $k['min']) . '" max="' . h((string) $k['max']) . '" step="'
                . ($k['type'] === 'int' ? '1' : 'any') . '">';
        default:
            return '<input type="text"' . $base . ' value="' . h($value) . '" maxlength="' . (int) ($k['max'] ?? 255) . '" spellcheck="false">';
    }
}

// the requests of the server: when, who, the answer, the keys changed with Undo
function game_settings_history(int $sid, array $byName): void
{
    $rows = game_settings_rows($sid, 20);
    echo '<section class="card" id="gs-history"><h2>' . site_icon('history') . h(t('gs_history')) . '</h2>';
    if (!$rows) {
        echo '<p class="dim">' . h(t('gs_history_empty')) . '</p></section>';
        return;
    }
    echo '<div class="scroll"><table class="list stack-sm gs-history"><thead><tr><th scope="col">' . h(t('gs_col_change')) . '</th><th scope="col">' . h(t('op_col_admin'))
        . '</th><th scope="col">' . h(t('op_col_state')) . '</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $a = admin_op_answer($r);
        $changes = is_string($r['changes']) ? json_decode($r['changes'], true) : null;
        $list = '';
        if (is_array($changes)) {
            foreach ($changes as $name => $c) {
                if (!is_array($c)) continue;
                $k = $byName[$name] ?? null;
                $old = (string) ($c['old'] ?? '');
                $new = (string) ($c['new'] ?? '');
                $show = fn($v, $set) => $k ? (empty($set) ? t('gs_val_default', game_setting_show($k, $v)) : game_setting_show($k, $v)) : $v;
                $list .= '<li><code>' . h((string) $name) . '</code> <del>' . h($show($old, $c['old_set'] ?? true)) . '</del> → <ins>' . h($show($new, $c['new_set'] ?? true)) . '</ins>';
                // Undo: the old value back into the form, its change shown for saving (only while the key reads the new value)
                if ($k !== null && game_setting_same($k, (string) $k['value'], $new)) {
                    $undo = ['p' => 'admin', 'a' => 'gamesettings', 'undo' => $name] + (empty($c['old_set']) ? ['def' => '1'] : ['to' => $old]);
                    $list .= ' <a class="btn small" href="' . h(url($undo) . '#gs-review') . '">' . site_icon('undo') . h(t('gs_undo')) . '</a>';
                }
                $list .= '</li>';
            }
        } else {
            foreach (array_filter(explode("\n", (string) $r['payload'])) as $line) $list .= '<li><code>' . h($line) . '</code></li>';
        }
        echo '<tr><td class="cell-wide"><span class="small dim">' . h(fmt_date($r['created_at'])) . '</span><ul class="gs-changes">' . $list . '</ul></td><td>'
            . h(preg_replace('/^web:/', '', (string) $r['admin'])) . '</td><td class="cell-wide">' . admin_op_badge($a)
            . ($a['detail'] !== '' ? '<span class="small dim op-said">' . h(t('op_server_said', $a['detail'])) . '</span>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}

// the copies of settings.ini the library keeps (zs_server.backups)
function game_settings_copies(array $backups): void
{
    $list = array_values(array_filter((array) ($backups['settings'] ?? []), 'is_array'));
    if (!$list) return;
    echo '<section class="card" id="gs-copies"><h2>' . site_icon('box') . h(t('gs_copies')) . '</h2><p class="dim">' . h(t('gs_copies_help')) . '</p>'
        . '<div class="scroll"><table class="list stack-sm gs-copies"><thead><tr><th scope="col">' . h(t('bk_col_date')) . '</th><th scope="col">' . h(t('name')) . '</th><th scope="col">'
        . h(t('bk_col_size')) . '</th><th scope="col">' . h(t('bk_col_expires')) . '</th></tr></thead><tbody>';
    foreach (array_slice($list, 0, 20) as $item) {
        if ($item['expires'] === null) $exp = t('bk_keeps');
        else {
            $left = (int) ceil((strtotime((string) $item['expires']) - time()) / 86400);
            $exp = $left <= 0 ? t('bk_expires_today') : t('bk_expires_in', $left);
        }
        echo '<tr><td class="cell-main nowrap">' . h(fmt_date(str_replace('T', ' ', (string) ($item['time'] ?? '')))) . '</td><td class="cell-wide"><code>' . h((string) ($item['name'] ?? '')) . '</code></td><td>'
            . h(server_op_bytes($item['bytes'] ?? 0)) . '</td><td>' . h($exp) . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}
