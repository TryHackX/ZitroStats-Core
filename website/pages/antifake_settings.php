<?php
// the screens of the panel that ask the game servers through AntiFake 2.2.0: AntiFake
// settings (the values every server of the database takes, the settings of a server, the history with Undo, the
// read-only part, the retirement of a server that is gone), the buttons of a decision about a pair, the groups of
// accounts, and the words of the panel for the answers of the background service (System -> Index). Loaded
// by pages/antifake.php; every change is a request the library checks again, needs CSRF and - for the settings and a
// retirement - the password once more, and is written to the journal.
declare(strict_types=1);

require_once __DIR__ . '/../lib/antifake_requests.php';

// ---------------- the page of settings ----------------

function af_page_settings(array $form = []): void
{
    $st = af_state();
    $servers = af_set_servers($st);
    $modern = array_filter($servers, static fn(array $s): bool => $s['modern'] && !$s['retired']);
    if (!$form && ($undo = get_str('undo', 64)) !== '' && isset(AF_SET[$undo])) $form = af_set_undo_form($servers, $undo);
    af_shell('afsettings', t('af_menu_afsettings'), AF_ICON['afsettings'], af_back_key('afsettings'));
    if (!$modern) {
        // before AntiFake 2.2.0
        echo '<section class="card"><h2>' . site_icon('filters') . h(t('af_settings_m1_title')) . '</h2><p>' . h(t('af_set_pre220')) . '</p>';
        $site = af_site_settings();
        if ((int) $site['privacy_address_days'] > 0 || (int) $site['privacy_visit_days'] > 0) {
            echo '<p class="dim">' . h(t('af_ret_manual', (int) $site['privacy_address_days'], (int) $site['privacy_visit_days'])) . '</p>';
        }
        echo '</section>';
        page_foot();
        return;
    }
    echo af_lead('af_set_lead');
    echo '<div class="gs-bar af-set-bar"><label class="gs-find">' . site_icon('search') . '<span class="sr-only">' . h(t('gs_search')) . '</span><input type="search" data-gs-filter placeholder="'
        . h(t('af_set_search')) . '" aria-label="' . h(t('af_set_search')) . '"></label></div><p class="dim gs-filter-none" hidden>' . h(t('gs_search_none')) . '</p>';
    $shared = af_set_shared_state($servers);
    af_set_card_shared($st, $servers, $shared, ($form['part'] ?? '') === 'shared' ? $form : []);
    af_set_card_server($servers, ($form['part'] ?? '') === 'server' ? $form : []);
    af_set_card_history($servers, $shared);
    af_set_card_readonly($servers);
    af_set_card_servers($servers);
    page_foot();
}

// Undo of the history (GET undo, to or def, srv, part): the old value back in the form and its change shown for saving
function af_set_undo_form(array $servers, string $name): array
{
    $posted = ['values' => [], 'defaults' => [], 'forget' => [], 'shown' => []];
    if (get_str('def', 1) === '1') $posted['defaults'][$name] = true;
    else $posted['values'][$name] = get_str('to', 32);
    if (AF_SET[$name][4] === 'W') {
        [$changes, $errors, $warnings] = af_set_shared_changes(af_set_shared_state($servers), $posted, af_set_floor($servers), false, $servers);
        return ['part' => 'shared', 'posted' => $posted, 'changes' => $changes, 'errors' => $errors, 'warnings' => $warnings, 'notice' => $changes || $errors ? '' : t('gs_nothing')];
    }
    $srv = get_int('srv');
    $ok = array_filter($servers, static fn(array $s): bool => af_set_server_why($s) === '');
    $targets = isset($ok[$srv]) ? [$srv => $ok[$srv]] : [];
    [$changes, $errors, $warnings] = $targets ? af_set_server_changes($targets, $posted, af_set_shared_state($servers)) : [[], [], []];
    return ['part' => 'server', 'srv' => $srv, 'posted' => $posted, 'changes' => $changes, 'errors' => $errors, 'warnings' => $warnings,
        'notice' => $changes || $errors ? '' : t('gs_nothing')];
}

// the mark of a form drawn again by a review or a refusal: the typed values stand in its fields, not saved (assets/app.js)
function af_set_unsaved(array $form): string
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (!empty($form['changes']) || !empty($form['errors'])) ? ' data-unsaved' : '';
}

// one key of a form, in the markup of "Game settings" (the filter of panel.js finds .gs-key by data-gs-text)
function af_set_row(string $name, string $value, array $o = []): string
{
    $m = af_set_meta($name);
    $id = 'afs-' . strtolower(str_replace('.', '-', $name)) . ($o['suffix'] ?? '');
    $label = af_set_label($name);
    $desc = af_set_desc($name);
    $range = $m['type'] === 'int' ? ' · ' . t('gs_range_label', $m['min'], $m['max']) . ($m['floor'] === 'days' ? ' · ' . t('af_set_floor_days', (int) ($o['floor'] ?? AF_SET_FLOOR_DAYS))
        : ($m['floor'] === 'count' ? ' · ' . t('af_set_floor_count', AF_SET_FLOOR_COUNT) : '')) : '';
    $out = '<div class="gs-key af-set-key' . (!empty($o['error']) ? ' gs-bad' : '') . '" id="' . h($id) . '" data-gs-text="' . h(mb_strtolower($name . ' ' . $label . ' ' . $desc, 'UTF-8')) . '">'
        . '<div class="gs-key-head"><label for="' . h($id) . '-in">' . h($label) . '</label> <code>' . h($m['key']) . '</code>'
        . (!empty($o['set']) ? ' <span class="badge info">' . h(t('gs_set')) . '</span>' : '') . (!empty($o['badge']) ? ' ' . $o['badge'] : '') . '</div>'
        . '<p class="gs-desc">' . h($desc) . '</p><div class="gs-input">' . af_set_input($name, $id . '-in', $value)
        . '<span class="small dim">' . h(t('gs_default', af_set_show($name, $m['def'])) . $range) . '</span>';
    if (!empty($o['default_box'])) {
        $out .= '<label class="gs-default" title="' . h(t('gs_reset_default_title')) . '"><input type="checkbox" name="d[' . h($name) . ']" value="1"' . (!empty($o['default_on']) ? ' checked' : '')
            . '> ' . h(t('gs_reset_default')) . '</label>';
    }
    if (!empty($o['forget_box'])) {
        $out .= '<label class="gs-default" title="' . h(t('af_set_forget_tip')) . '"><input type="checkbox" name="f[' . h($name) . ']" value="1"' . (!empty($o['forget_on']) ? ' checked' : '')
            . '> ' . h(t('af_set_forget')) . '</label>';
    }
    $out .= '</div>';
    foreach ((array) ($o['lines'] ?? []) as $line) $out .= '<p class="small af-set-line">' . $line . '</p>';
    return $out . '<input type="hidden" name="o[' . h($name) . ']" value="' . h((string) ($o['shown'] ?? $value)) . '"></div>';
}

function af_set_input(string $name, string $id, string $value): string
{
    $m = af_set_meta($name);
    $base = ' id="' . h($id) . '" name="k[' . h($name) . ']"';
    if ($m['type'] === 'bool') {
        return '<select' . $base . '><option value="1"' . ($value === '1' ? ' selected' : '') . '>' . h(t('gs_on')) . '</option><option value="0"' . ($value !== '1' ? ' selected' : '') . '>'
            . h(t('gs_off')) . '</option></select>';
    }
    if ($m['type'] === 'choice') {
        $out = '<select' . $base . '>';
        foreach (AF_SET_SCOPES as $c) $out .= '<option value="' . $c . '"' . ($value === $c ? ' selected' : '') . '>' . h(af_set_show($name, $c)) . '</option>';
        return $out . '</select>';
    }
    return '<input type="number" inputmode="numeric"' . $base . ' value="' . h($value) . '" min="' . (int) $m['min'] . '" max="' . (int) $m['max'] . '" step="1">';
}

// the name of a server as the panel shows it, with its number of AntiFake
function af_set_name(array $s): string
{
    return $s['label'] . ' (' . (int) $s['id'] . ')';
}

// ---------------- the values of every server (class W) ----------------

function af_set_card_shared(array $st, array $servers, array $shared, array $form): void
{
    $block = af_set_shared_block($servers);
    $floor = af_set_floor($servers);
    $posted = $form['posted'] ?? ['values' => [], 'forget' => [], 'shown' => [], 'defaults' => []];
    $errors = $form['errors'] ?? [];
    echo '<section class="card af-set-card" id="af-shared"><h2>' . site_icon('clock') . h(t('af_set_shared_title')) . '</h2>' . af_lead('af_set_shared_lead');
    echo '<ul class="af-set-states">';
    foreach ($servers as $id => $s) {
        if ($s['retired'] || (!$s['joined'] && !$s['published'])) continue;
        $why = $block[$id] ?? '';
        $step = !$s['modern'] ? '' : ($s['shared_wanted'] > 0 && $s['shared_gen'] < $s['shared_wanted'] ? '<span class="badge warn">' . h(t('af_set_waiting')) . '</span>'
            : '<span class="badge ok">' . h(t('af_set_in_step')) . '</span>');
        echo '<li><strong>' . h(af_set_name($s)) . '</strong> ' . h($s['version'] !== '' ? $s['version'] : '—') . ' · ' . h($why !== '' ? t('af_set_why_' . $why) : t('af_srv_running')) . ' ' . $step . '</li>';
    }
    echo '</ul>';
    echo $block ? '<p class="note warn">' . site_icon('lock') . ' ' . h(t('af_set_shared_blocked')) . '</p>' : '<p class="small"><span class="badge ok">' . h(t('af_set_shared_open')) . '</span></p>';
    $longer = af_set_archive_longer($shared);
    if ($longer !== null) echo '<p class="note info">' . h(t('af_set_archive_longer', $longer[0], $longer[1])) . '</p>';
    $arch = af_archive_on();
    echo '<form method="post" class="gs-form" action="' . h(af_url('afsettings') . '#af-shared') . '" novalidate' . af_set_unsaved($form) . '>' . csrf_field() . '<input type="hidden" name="part" value="shared">'
        . ($form && !empty($form['all']) ? '<input type="hidden" name="all" value="1">' : '') . '<fieldset class="gs-fields"' . ($block ? ' disabled' : '') . '>';
    if (($form['notice'] ?? '') !== '') echo '<p class="note bad" role="alert">' . h($form['notice']) . '</p>';
    af_set_errors($errors);
    $missing = false;
    echo '<div class="gs-keys">';
    foreach ($shared as $name => $s) {
        $desired = $s['desired'] !== null ? strtolower((string) $s['desired']['value']) : '';
        if ($desired === '') $missing = true;
        $shown = $desired !== '' ? $desired : (string) ($s['effect'] ?? AF_SET[$name][3]);
        $lines = [h(t('af_set_effect', $s['effect'] !== null ? af_set_show($name, (string) $s['effect']) : '—'))];
        if ($desired !== '') $lines[] = h(t('af_set_desired', af_set_show($name, $desired), preg_replace('/^web:/', '', (string) $s['desired']['admin']), substr((string) $s['desired']['changed_at'], 0, 16)));
        else $lines[] = h(t('af_set_not_shared'));
        if ($s['differ']) {
            $parts = [];
            foreach ($s['files'] as $id => $v) $parts[] = $servers[$id]['label'] . ': ' . af_set_show($name, $v);
            $lines[] = '<span class="badge warn">' . h(t('af_set_differ')) . '</span> ' . h(implode(' · ', $parts));
        }
        if (in_array($name, ['Visits.VisitKeepDays', 'Visits.VisitKeepCount'], true)) $lines[] = h(t('af_set_archive_line', t($arch ? 'af_set_arch_on' : 'af_set_arch_off')));
        echo af_set_row($name, array_key_exists($name, $posted['values']) ? $posted['values'][$name] : $shown, ['floor' => $floor, 'lines' => $lines, 'shown' => $posted['shown'][$name] ?? $shown,
            'forget_box' => $desired !== '', 'forget_on' => !empty($posted['forget'][$name]), 'error' => isset($errors[$name])]);
    }
    echo '</div><div class="af-actions"><button type="submit" name="do" value="review" class="primary">' . site_icon('review') . h(t('gs_review_btn')) . '</button>'
        . ($missing ? '<button type="submit" name="all" value="1" title="' . h(t('af_set_all_tip')) . '">' . site_icon('save') . h(t('af_set_all')) . '</button>' : '') . '</div>';
    if (isset($form['changes']) && !$errors) af_set_review_shared($st, $form);
    echo '</fieldset></form><p class="dim small">' . h(t('af_set_cleanup_note')) . '</p><p class="dim small">' . h(t('af_set_minimise')) . '</p></section>';
}

function af_set_errors(array $errors): void
{
    if (!$errors) return;
    echo '<div class="note bad" role="alert"><ul class="gs-errors">';
    foreach ($errors as $name => $text) echo '<li><a href="#afs-' . h(strtolower(str_replace('.', '-', (string) $name))) . '">' . h($text) . '</a></li>';
    echo '</ul></div>';
}

function af_set_review_shared(array $st, array $form): void
{
    $changes = $form['changes'];
    echo '<section class="gs-review af-set-review" id="af-review-shared" aria-labelledby="af-review-shared-t"><h3 id="af-review-shared-t">' . site_icon('review') . h(t('af_set_review_shared')) . '</h3>';
    if (!$changes) {
        echo '<p class="dim">' . h(t('gs_review_none')) . '</p></section>';
        return;
    }
    $less = false;
    $visits = false;
    echo '<div class="scroll"><table class="list stack-sm"><thead><tr><th scope="col">' . h(t('gs_col_change')) . '</th><th scope="col">' . h(t('af_set_col_effect')) . '</th></tr></thead><tbody>';
    foreach ($changes as $c) {
        $was = $c['old'] !== '' ? af_set_show($c['name'], $c['old']) : t('af_set_none');
        $will = $c['forget'] ? t('af_set_forgotten') : af_set_show($c['name'], $c['new']);
        echo '<tr' . ($c['less'] ? ' class="af-less"' : '') . '><td class="cell-main"><strong>' . h(af_set_label($c['name'])) . '</strong> <code>' . h($c['name']) . '</code><div class="gs-diff"><del>'
            . h($was) . '</del> → <ins>' . h($will) . '</ins></div>' . ($c['less'] ? '<p class="small bad-text">' . h(t('af_set_less', af_set_show($c['name'], $c['new']))) . '</p>' : '')
            . '</td><td>' . h($c['effect'] !== '' ? af_set_show($c['name'], $c['effect']) : '—') . '</td></tr>';
        $less = $less || $c['less'];
        if ($c['less'] && in_array($c['name'], ['Visits.VisitKeepDays', 'Visits.VisitKeepCount'], true)) $visits = true;
    }
    echo '</tbody></table></div>';
    foreach ($form['warnings'] as $w) echo '<p class="note warn">' . h(t(...$w)) . '</p>';
    if ($visits) {
        $ok = af_set_archive_ok($st);
        echo '<p class="note ' . ($ok ? 'info' : 'bad') . '">' . h(t($ok ? 'af_set_archive_ok' : 'af_set_archive_behind')) . '</p>';
    }
    if ($less) echo '<p class="note bad">' . site_icon('warning') . ' ' . h(t('af_set_less_note')) . '</p><label class="check af-understood"><input type="checkbox" name="understood" value="1"> '
        . h(t('af_set_understood')) . '</label>';
    echo '<input type="hidden" name="reviewed" value="' . h(af_set_digest($changes)) . '">' . admin_reauth_guard(false, 'save')
        . '<div class="op-submit"><button type="submit" name="do" value="save" class="bad">' . site_icon('save') . h(t('af_set_save_shared')) . '</button></div></section>';
}

// ---------------- the settings of a server (class S) ----------------

function af_set_card_server(array $servers, array $form): void
{
    $ok = array_filter($servers, static fn(array $s): bool => af_set_server_why($s) === '');
    echo '<section class="card af-set-card" id="af-server"><h2>' . site_icon('server') . h(t('af_set_server_title')) . '</h2>' . af_lead('af_set_server_lead');
    $others = array_diff_key(array_filter($servers, static fn(array $s): bool => !$s['retired'] && ($s['joined'] || $s['published'])), $ok);
    if ($others) {
        echo '<ul class="af-set-states">';
        foreach ($others as $s) echo '<li><strong>' . h(af_set_name($s)) . '</strong> · ' . h(t('af_set_why_' . af_set_server_why($s))) . '</li>';
        echo '</ul>';
    }
    if (!$ok) {
        echo '<p class="note info">' . h(t('af_set_server_none')) . '</p></section>';
        return;
    }
    $srv = (int) ($form['srv'] ?? get_int('srv'));
    if (!isset($ok[$srv])) $srv = 0;
    $targets = $srv > 0 ? [$srv => $ok[$srv]] : $ok;
    echo '<p class="filters af-set-scope"><span class="dim">' . h(t('af_set_scope')) . '</span> <a class="chip' . ($srv === 0 ? ' on' : '') . '" href="' . h(af_url('afsettings') . '#af-server') . '">'
        . h(t('af_set_scope_all')) . '</a>';
    foreach ($ok as $id => $s) echo ' <a class="chip' . ($srv === $id ? ' on' : '') . '" href="' . h(af_url('afsettings', ['srv' => $id]) . '#af-server') . '">' . h($s['label']) . '</a>';
    echo '</p>';
    $posted = $form['posted'] ?? ['values' => [], 'defaults' => [], 'shown' => [], 'forget' => []];
    $errors = $form['errors'] ?? [];
    $open = [];
    foreach ($targets as $id => $s) {
        $o = af_req_open($id);
        if ($o !== null) $open[$id] = $o;
    }
    if ($open) {
        $wait = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' ? ' data-refresh-wait="15"' : '';
        echo '<p class="note info" role="status"' . $wait . '>' . site_icon('pending') . ' ' . h(t('af_set_open_wait', implode(', ', array_map(static fn(int $id): string => $targets[$id]['label'], array_keys($open)))))
            . ' <span class="dim small">' . h(t('op_refresh_note')) . '</span></p>';
    }
    $first = reset($targets);
    echo '<form method="post" class="gs-form" action="' . h(af_url('afsettings', $srv > 0 ? ['srv' => $srv] : []) . '#af-server') . '" novalidate' . af_set_unsaved($form) . '>' . csrf_field()
        . '<input type="hidden" name="part" value="server"><input type="hidden" name="srv" value="' . $srv . '">';
    foreach ($targets as $id => $s) echo '<input type="hidden" name="h[' . (int) $id . ']" value="' . h($s['hash']) . '">';
    echo '<fieldset class="gs-fields"' . ($open ? ' disabled' : '') . '>';
    if (($form['notice'] ?? '') !== '') echo '<p class="note bad" role="alert">' . h($form['notice']) . '</p>';
    af_set_errors($errors);
    foreach (AF_SET_GROUPS as $group) {
        if ($group === 'retention') continue;
        echo '<details class="gs-section af-set-group" open><summary><h3><i class="fa-solid fa-chevron-right gs-chev" aria-hidden="true"></i>' . h(t('af_set_group_' . $group)) . '</h3></summary><div class="gs-keys">';
        foreach (AF_SET as $name => $meta) {
            if ($meta[5] !== $group || !isset($first['keys'][$name])) continue;
            $k = $first['keys'][$name];
            $values = [];
            foreach ($targets as $id => $s) {
                if (isset($s['keys'][$name])) $values[$id] = $s['keys'][$name]['value'];
            }
            $lines = [];
            if (count(array_unique($values)) > 1) {
                $parts = [];
                foreach ($values as $id => $v) $parts[] = $targets[$id]['label'] . ': ' . af_set_show($name, $v);
                $lines[] = '<span class="badge warn">' . h(t('af_set_differ')) . '</span> ' . h(implode(' · ', $parts));
            }
            $set = count($targets) === 1 ? $k['set'] : (bool) array_filter($targets, static fn(array $s): bool => !empty($s['keys'][$name]['set']));
            echo af_set_row($name, array_key_exists($name, $posted['values']) ? $posted['values'][$name] : $k['value'], ['lines' => $lines, 'shown' => $posted['shown'][$name] ?? $k['value'],
                'set' => $set, 'default_box' => $set, 'default_on' => !empty($posted['defaults'][$name]), 'error' => isset($errors[$name]),
                'badge' => $k['value'] !== $k['def'] ? '<span class="badge warn">' . h(t('gs_changed')) . '</span>' : '']);
        }
        echo '</div></details>';
    }
    echo '<div class="af-actions"><button type="submit" name="do" value="review" class="primary">' . site_icon('review') . h(t('gs_review_btn')) . '</button></div>';
    if (isset($form['changes']) && !$errors) af_set_review_server($targets, $form);
    echo '</fieldset></form></section>';
}

function af_set_review_server(array $targets, array $form): void
{
    echo '<section class="gs-review af-set-review" id="af-review-server" aria-labelledby="af-review-server-t"><h3 id="af-review-server-t">' . site_icon('review') . h(t('af_set_review_server')) . '</h3>';
    if (!$form['changes']) {
        echo '<p class="dim">' . h(t('gs_review_none')) . '</p></section>';
        return;
    }
    foreach ($form['changes'] as $id => $list) {
        echo '<h4>' . h(af_set_name($targets[$id])) . '</h4><div class="scroll"><table class="list stack-sm"><thead><tr><th scope="col">' . h(t('gs_col_change')) . '</th><th scope="col">'
            . h(t('gs_review_default')) . '</th></tr></thead><tbody>';
        foreach ($list as $c) {
            echo '<tr><td class="cell-main"><strong>' . h(af_set_label($c['name'])) . '</strong> <code>' . h($c['name']) . '</code><div class="gs-diff"><del>' . h(af_set_show($c['name'], $c['old']))
                . '</del> → <ins>' . h($c['remove'] ? t('gs_val_default', af_set_show($c['name'], $c['new'])) : af_set_show($c['name'], $c['new'])) . '</ins></div></td><td>'
                . h(af_set_show($c['name'], AF_SET[$c['name']][3])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    foreach ($form['warnings'] as $w) echo '<p class="note warn">' . h(t(...$w)) . '</p>';
    echo '<input type="hidden" name="reviewed" value="' . h(af_set_digest($form['changes'])) . '">' . admin_reauth_guard(false, 'save')
        . '<div class="op-submit"><button type="submit" name="do" value="save" class="bad">' . site_icon('save') . h(t('af_set_save_server')) . '</button></div></section>';
}

// ---------------- history, read-only, servers ----------------

function af_set_card_history(array $servers, array $shared): void
{
    $groups = af_set_history(20);
    echo '<section class="card" id="af-history"><h2>' . site_icon('history') . h(t('gs_history')) . '</h2>';
    if (!$groups) {
        echo '<p class="dim">' . h(t('gs_history_empty')) . '</p></section>';
        return;
    }
    $now = af_req_now();
    $wait = false;
    echo '<div class="scroll"><table class="list stack-sm gs-history"><thead><tr><th scope="col">' . h(t('gs_col_change')) . '</th><th scope="col">' . h(t('op_col_admin'))
        . '</th><th scope="col">' . h(t('op_col_state')) . '</th></tr></thead><tbody>';
    foreach ($groups as $rows) {
        $first = $rows[0];
        $kind = (string) $first['kind'];
        $list = '';
        $states = '';
        foreach ($rows as $r) {
            $a = af_req_answer($r, $now);
            $wait = $wait || $a['open'];
            $sid = (int) $r['server_id'];
            $who = $sid > 0 ? (isset($servers[$sid]) ? $servers[$sid]['label'] : '#' . $sid) : t('af_set_any_server');
            $states .= '<div class="af-set-state"><span class="dim small">' . h($who) . ':</span> <span class="badge ' . h($a['class']) . '">' . h(t('af_req_state_' . $a['state'])) . '</span>'
                . ($a['said'] !== '' ? ' <span class="small">' . h($a['said']) . '</span>' : '') . ($a['raw'] !== '' ? ' <span class="dim small af-words">' . h(t('af_hold_words')) . ' <q lang="en">'
                . h($a['raw']) . '</q></span>' : '') . '</div>';
        }
        $changes = json_decode((string) ($rows[0]['changes'] ?? ''), true, 8);
        if ($kind === 'retire') {
            $list = '<li>' . h(t('af_set_retire_line', preg_replace('/^server=/', '', (string) $first['payload']))) . '</li>';
        } elseif (is_array($changes) && $changes) {
            foreach ($changes as $name => $c) {
                if (!is_array($c) || !isset(AF_SET[$name])) continue;
                $old = (string) ($c['old'] ?? '');
                $new = (string) ($c['new'] ?? '');
                $list .= '<li><code>' . h($name) . '</code> ' . (!empty($c['forget']) ? h(t('af_set_forgotten'))
                    : '<del>' . h($old !== '' ? af_set_show($name, $old) : '—') . '</del> → <ins>' . h(af_set_show($name, $new)) . '</ins>');
                // Undo: while the key still reads the new value (one server: its value; shared: the desired state)
                $sid = (int) $first['server_id'];
                $holds = $kind === 'shared' ? ($shared[$name]['desired']['value'] ?? null) : ($servers[$sid]['keys'][$name]['value'] ?? null);
                if (empty($c['forget']) && $old !== '' && count($rows) === 1 && $holds !== null && strtolower((string) $holds) === strtolower($new)) {
                    $undo = ['undo' => $name] + ($kind === 'settings' ? ['srv' => $sid] : []) + (($c['old_set'] ?? true) === false ? ['def' => '1'] : ['to' => $old]);
                    $list .= ' <a class="btn small" href="' . h(af_url('afsettings', $undo) . ($kind === 'settings' ? '#af-server' : '#af-shared')) . '">' . site_icon('undo') . h(t('gs_undo')) . '</a>';
                }
                $list .= '</li>';
            }
        } else {
            foreach (array_filter(explode("\n", (string) $first['payload'])) as $line) $list .= '<li><code>' . h(trim($line)) . '</code></li>';
        }
        echo '<tr><td class="cell-wide"><span class="small dim">' . h(substr((string) $first['created_at'], 0, 16)) . ' · ' . h(t('af_set_kind_' . $kind)) . '</span><ul class="gs-changes">' . $list
            . '</ul></td><td>' . h(preg_replace('/^web:/', '', (string) $first['admin'])) . '</td><td class="cell-wide">' . $states . '</td></tr>';
    }
    echo '</tbody></table></div>' . ($wait && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' ? '<p class="dim small" data-refresh-wait="15">' . h(t('op_refresh_note')) . '</p>' : '') . '</section>';
}

function af_set_card_readonly(array $servers): void
{
    $shown = array_filter($servers, static fn(array $s): bool => $s['readonly'] || $s['website_in_use']);
    if (!$shown) return;
    echo '<section class="card" id="af-readonly"><h2>' . site_icon('lock') . h(t('af_set_readonly_title')) . '</h2>' . af_lead('af_set_readonly_lead');
    foreach ($shown as $s) {
        echo '<details class="af-more"><summary>' . h(af_set_name($s)) . '</summary><dl class="af-dl">';
        foreach (['WebState', 'WebSettings', 'WebVerdicts', 'WebRetentionFloor'] as $k) {
            if (!isset($s['website_in_use'][$k])) continue;
            $file = $s['website_file'][$k] ?? null;
            echo '<dt><code>Website.' . h($k) . '</code></dt><dd>' . h((string) $s['website_in_use'][$k]) . ($file !== null && (string) $file !== (string) $s['website_in_use'][$k]
                ? ' <span class="badge warn">' . h(t('af_set_file_says', (string) $file)) . '</span>' : '') . '</dd>';
        }
        foreach ($s['readonly'] as $name => $v) {
            echo '<dt><code>' . h($name) . '</code></dt><dd>' . ($v['secret'] ? h(t($v['set'] ? 'af_set_secret_set' : 'af_set_secret_none')) : h($v['value'] !== '' ? $v['value'] : '—'))
                . ($name === 'Diagnostics.LogKeepDays' ? ' <span class="dim small">' . h(t('af_set_log_keep')) . '</span>' : '') . '</dd>';
        }
        echo '</dl></details>';
    }
    echo '<p class="dim small">' . h(t('af_set_readonly_note')) . '</p></section>';
}

function af_set_card_servers(array $servers): void
{
    $retirable = af_set_retirable($servers);
    echo '<section class="card" id="af-servers"><h2>' . site_icon('box') . h(t('af_set_servers_title')) . '</h2><p class="dim small">' . h(t('af_set_copies_note')) . '</p>';
    if (!$retirable) echo '<p class="dim small">' . h(t('af_set_retire_none', AF_REQ_RETIRE_DAYS)) . '</p>';
    foreach ($retirable as $id => $s) {
        echo '<form method="post" class="form site-settings af-retire" action="' . h(af_url('afsettings') . '#af-servers') . '">' . csrf_field() . '<input type="hidden" name="server" value="' . (int) $id . '">'
            . '<p><strong>' . h(af_set_name($s)) . '</strong> · ' . h($s['seen_age'] === null ? t('af_set_never_seen') : t('af_set_seen', soc_ago(time() - (int) $s['seen_age']))) . '</p>'
            . '<p class="dim small">' . h(t('af_set_retire_note')) . '</p>' . admin_reauth_guard(true, 'retire')
            . '<button class="ghost" name="do" value="retire">' . site_icon('trash') . h(t('af_set_retire')) . '</button></form>';
    }
    echo '</section>';
}

// ---------------- the actions of the page (POST) ----------------

function af_settings_post(): void
{
    $do = post_str('do', 8);
    $part = post_str('part', 8);
    if (!csrf_ok()) {
        flash('bad', t('form_expired'));
        redirect(af_url('afsettings'));
    }
    $st = af_state(true);
    $servers = af_set_servers($st);
    if ($do === 'retire') {
        $id = (int) post_str('server', 6);
        $ret = af_set_retirable($servers);
        if (!isset($ret[$id])) {
            flash('bad', t('af_set_retire_no'));
        } elseif (($why = admin_reauth()) !== '') {
            flash('bad', $why);
        } elseif (!af_rate_ok('settings', AF_SET_PER_HOUR, 3600)) {
            flash('bad', t('af_set_limit', AF_SET_PER_HOUR));
        } else {
            af_req_insert(0, 'retire', 'server=' . $id);
            af_audit('retire', null, '', '', 'server ' . $id);
            flash('ok', t('af_set_sent_retire', $ret[$id]['label']));
        }
        redirect(af_url('afsettings') . '#af-servers');
    }
    if (!in_array($do, ['review', 'save'], true) && post_str('all', 1) !== '1') $do = '';
    if (!in_array($part, ['shared', 'server'], true) || ($do === '' && post_str('all', 1) !== '1')) {
        flash('bad', t('adm_bad_action'));
        redirect(af_url('afsettings'));
    }
    $posted = af_set_posted();
    $form = ['part' => $part, 'posted' => $posted, 'notice' => ''];
    if ($part === 'shared') {
        $all = post_str('all', 1) === '1';
        [$changes, $errors, $warnings] = af_set_shared_changes(af_set_shared_state($servers), $posted, af_set_floor($servers), $all, $servers);
        $form += ['changes' => $changes, 'errors' => $errors, 'warnings' => $warnings, 'all' => $all];
        if (af_set_shared_block($servers)) {
            $form['notice'] = t('af_set_shared_blocked');
        } elseif ($do === 'save' && !$errors) {
            $less = (bool) array_filter($changes, static fn(array $c): bool => $c['less']);
            if (!$changes) {
                flash('info', t('gs_nothing'));
                redirect(af_url('afsettings') . '#af-shared');
            }
            if (!hash_equals(af_set_digest($changes), post_str('reviewed', 64))) $form['notice'] = t('gs_review_changed');
            elseif ($less && post_str('understood', 1) !== '1') $form['notice'] = t('af_set_understand_needed');
            elseif (($why = admin_reauth()) !== '') $form['notice'] = $why;
            elseif (!af_rate_ok('settings', AF_SET_PER_HOUR, 3600)) $form['notice'] = t('af_set_limit', AF_SET_PER_HOUR);
            elseif (af_req_open(0, ['shared']) !== null) $form['notice'] = t('af_set_shared_pending');
            else {
                $lines = array_column($changes, 'line');
                af_req_insert(0, 'shared', implode("\n", $lines));
                af_audit('shared', null, '', '', substr(implode(' ', $lines), 0, 380));
                flash('ok', t('af_set_sent_shared'));
                redirect(af_url('afsettings') . '#af-history');
            }
        }
    } else {
        $ok = array_filter($servers, static fn(array $s): bool => af_set_server_why($s) === '');
        $srv = (int) post_str('srv', 6);
        $targets = $srv > 0 ? (isset($ok[$srv]) ? [$srv => $ok[$srv]] : []) : $ok;
        if (!$targets) {
            flash('bad', t('af_set_server_gone'));
            redirect(af_url('afsettings') . '#af-server');
        }
        [$changes, $errors, $warnings] = af_set_server_changes($targets, $posted, af_set_shared_state($servers));
        $form += ['srv' => $srv, 'changes' => $changes, 'errors' => $errors, 'warnings' => $warnings];
        if ($do === 'save' && !$errors) {
            if (!$changes) {
                flash('info', t('gs_nothing'));
                redirect(af_url('afsettings', $srv > 0 ? ['srv' => $srv] : []) . '#af-server');
            }
            $stale = false;
            foreach (array_keys($changes) as $id) {
                $h = $_POST['h'][$id] ?? '';
                if (!is_string($h) || !hash_equals($targets[$id]['hash'], $h)) $stale = true;
            }
            $open = array_filter(array_keys($changes), static fn(int $id): bool => af_req_open($id) !== null);
            if ($stale) $form['notice'] = t('gs_stale');
            elseif (!hash_equals(af_set_digest($changes), post_str('reviewed', 64))) $form['notice'] = t('gs_review_changed');
            elseif (($why = admin_reauth()) !== '') $form['notice'] = $why;
            elseif (!af_rate_ok('settings', AF_SET_PER_HOUR, 3600)) $form['notice'] = t('af_set_limit', AF_SET_PER_HOUR);
            elseif ($open) $form['notice'] = t('af_set_open_wait', implode(', ', array_map(static fn(int $id): string => $targets[$id]['label'], $open)));
            else {
                $batch = count($changes) > 1 ? bin2hex(random_bytes(8)) : null;
                foreach ($changes as $id => $list) {
                    $lines = array_column($list, 'line');
                    af_req_insert($id, 'settings', implode("\n", $lines), $targets[$id]['hash'], $batch);
                    af_audit('settings', null, '', '', substr('server ' . $id . ': ' . implode(' ', $lines), 0, 380));
                }
                flash('ok', t('af_set_sent_server', count($changes)));
                redirect(af_url('afsettings', $srv > 0 ? ['srv' => $srv] : []) . '#af-history');
            }
        }
    }
    af_page_settings($form);
}

// ---------------- the decision about a pair ----------------

// The verdict of a pair and, while AntiFake 2.2.0 takes decisions from the website, its buttons: a POST with CSRF (no
// password), the numbers of the game in the form; a request waiting shows "waiting for the game server" and the page
// refreshes itself; a decision answered but not yet copied into the index shows the one asked.
function af_verdict_cell(int $v, ?string $by, int $a, int $b, string $back, ?string $decided = null): string
{
    $req = $a > 0 && $b > 0 && af_feature('verdicts') ? (af_verdict_requests()[min($a, $b) . ':' . max($a, $b)] ?? null) : null;
    [$shown, $badge] = af_verdict_shown($v, $decided, $req);
    $note = match ($badge) {
        'wait' => ' <span class="badge info" title="' . h(t('af_verdict_wait_tip')) . '">' . site_icon('pending') . h(t('af_verdict_waiting')) . '</span><span hidden data-refresh-wait="15"></span>',
        'asked' => ' <span class="dim small">' . h(t('af_verdict_from_request')) . '</span>',
        'refused' => ' <span class="badge bad" title="' . h($req['said']) . '">' . h(t('af_verdict_refused_badge')) . '</span>',
        'expired' => ' <span class="badge warn" title="' . h(t('af_said_expired')) . '">' . h(t('af_req_state_expired')) . '</span>',
        default => '',
    };
    // no decision: the buttons alone say it
    $out = ($shown > 0 ? '<span class="badge ' . ($shown === 1 ? 'bad' : 'info') . '">' . h(t('af_verdict_' . $shown)) . '</span>' . ($by && $shown === $v ? ' <span class="dim small">' . h($by) . '</span>' : '') : '')
        . $note;
    if (!af_feature('verdicts') || $a <= 0 || $b <= 0) {
        $out .= '<span class="af-verdict-buttons">';
        foreach ([1, 2, 3] as $k) $out .= '<button type="button" class="small" disabled title="' . h(t('af_verdict_off')) . '">' . h(t('af_verdict_' . $k)) . '</button>';
        return $out . '</span>';
    }
    if ($req !== null && $req['open']) return $out;
    $out .= '<form method="post" action="' . h(af_url('afmulti')) . '" class="inline af-verdict-buttons">' . csrf_field() . '<input type="hidden" name="do" value="verdict">'
        . '<input type="hidden" name="back" value="' . h($back) . '"><input type="hidden" name="va" value="' . af_no($a) . '"><input type="hidden" name="vb" value="' . af_no($b) . '">';
    foreach (['same' => 1, 'family' => 2, 'ignore' => 3] as $word => $k) {
        if ($k !== $shown) $out .= '<button class="small" name="verdict" value="' . $word . '" title="' . h(t('af_verdict_tip')) . '">' . h(t('af_verdict_btn_' . $k)) . '</button>';
    }
    if ($shown > 0) $out .= '<button class="small ghost" name="verdict" value="clear" title="' . h(t('af_verdict_clear_tip')) . '">' . h(t('af_verdict_clear')) . '</button>';
    return $out . '</form>';
}

function af_verdict_post(string $back): void
{
    $url = af_back_url($back);
    $a = post_str('va', 10);
    $b = post_str('vb', 10);
    $word = post_str('verdict', 8);
    if (!af_feature('verdicts')) {
        flash('bad', t('af_verdict_off'));
        redirect($url);
    }
    if (!ctype_digit($a) || !ctype_digit($b) || !isset(AF_VERDICT_WORDS[$word])) {
        flash('bad', t('adm_bad_action'));
        redirect($url);
    }
    if (!af_rate_ok('verdict', AF_VERDICT_PER_HOUR, 3600)) {
        flash('bad', t('af_verdict_limit', AF_VERDICT_PER_HOUR));
        redirect($url);
    }
    $ida = af_id((int) $a);
    $idb = af_id((int) $b);
    if (af_req_verdict($ida, $idb, $word) === null) {
        flash('warn', t('af_verdict_not_sent'));
        redirect($url);
    }
    af_audit('verdict', min($ida, $idb), '', '', '#' . af_no(min($ida, $idb)) . ' #' . af_no(max($ida, $idb)) . ': ' . $word);
    flash('ok', t('af_verdict_sent'));
    redirect($url);
}

// ---------------- groups of accounts ----------------

function af_multi_groups(): void
{
    echo af_lead('af_multi_lead_groups');
    $res = af_groups(get_int('page', 1));
    echo '<section class="card"><h2>' . site_icon('af_multi') . h(t('af_tab_groups')) . '</h2>';
    if (!$res['rows']) {
        echo af_empty('af_none_groups', af_rules()['report']) . '</section>';
        return;
    }
    echo '<div class="scroll"><table class="list stack-sm af-table af-groups"><thead><tr><th>' . h(t('af_col_group')) . '</th><th>' . h(t('af_col_accounts')) . '</th><th class="r">'
        . h(t('af_col_pairs')) . '</th><th>' . h(t('af_col_score')) . '</th></tr></thead><tbody>';
    foreach ($res['rows'] as $g) {
        $accs = [];
        foreach ($g['accounts'] as $id => $name) $accs[] = af_acc((int) $id, (string) $name);
        echo '<tr><td class="cell-main">' . h(t('af_group_n', count($g['accounts']))) . '</td><td>' . implode(', ', $accs) . '</td><td class="r">' . (int) $g['pairs'] . '</td><td>'
            . af_score((int) $g['score']) . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($res['page'], $res['pages'], ['p' => 'admin', 'a' => 'afmulti', 'tab' => 'groups']);
    if ($res['cut']) echo '<p class="note warn">' . h(t('af_groups_cut', AF_GROUP_PAIRS)) . '</p>';
    echo '<p class="dim small">' . h(t('af_groups_note')) . '</p>' . af_index_line() . '</section>';
}

// ---------------- the words of the background service (System -> Index) ----------------

// A result of a job of afx_jobs in the words of the page; the service's own words stay beside it as a detail
function af_job_text(string $result): string
{
    $rules = ['/^done: applied$/D' => 'af_job_applied', '/^superseded by #(\d+)$/D' => 'af_job_superseded', '/^done: (\d+) accounts$/D' => 'af_job_accounts',
        '/^done: (\d+) differences$/D' => 'af_job_differences', '/^done: (\d+) differences, (\d+) changed meanwhile$/D' => 'af_job_differences_left',
        '/^done: (\d+) pairs$/D' => 'af_job_pairs', '/^refused: unknown job$/D' => 'af_job_unknown',
        '/^refused: /' => 'af_job_refused', '/^failed: database error (\d+)/' => 'af_job_db', '/^failed: /' => 'af_job_failed'];
    foreach ($rules as $re => $key) {
        if (preg_match($re, $result, $m)) {
            $said = t($key, ...array_map('intval', array_slice($m, 1)));
            return h($said) . (in_array($key, ['af_job_refused', 'af_job_failed'], true) ? ' <span class="dim small af-words">' . h(t('af_hold_words')) . ' <q lang="en">' . h($result) . '</q></span>' : '');
        }
    }
    return h(t('af_job_other')) . ' <span class="dim small af-words">' . h(t('af_hold_words')) . ' <q lang="en">' . h($result) . '</q></span>';
}

// a note of an account in states 2-4 (unreadable, written with a warning, a write that failed)
function af_note_text(string $note): string
{
    foreach (['unreadable record: ' => 'af_note_unreadable', 'warning: ' => 'af_note_warning', 'write failed: ' => 'af_note_write_failed'] as $start => $key) {
        if (str_starts_with($note, $start)) return h(t($key)) . ' <span class="af-words"><q lang="en">' . h(substr($note, strlen($start))) . '</q></span>';
    }
    return $note === '' ? '' : '<q lang="en">' . h($note) . '</q>';
}

// pause_shorten says what the clean-up removes: "visits 120 before 2026-06-18, days 300 before 2025-11-11" in words
function af_shorten_text(string $note): string
{
    if (!preg_match('/^visits (\d+) before (\d{4}-\d\d-\d\d), days (\d+) before (\d{4}-\d\d-\d\d)$/D', $note, $m)) return $note;
    return t('af_archive_shorten_what', (int) $m[1], $m[2], (int) $m[3], $m[4]);
}
