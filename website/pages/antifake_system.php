<?php
// AntiFake Extended in the admin panel: System - the link, the index, what the players see, the privacy of the panel, the
// journal, and their forms. Loaded by pages/antifake.php, which has the frame and the shared pieces.
declare(strict_types=1);

function af_system_post(string $do): void
{
    $back = af_url('afsystem', ['tab' => post_str('tab', 10)]);
    if (!in_array($do, ['map', 'switches', 'privacy', 'resend', 'job'], true)) {
        flash('bad', t('adm_bad_action'));
        redirect($back);
    }
    if (($why = admin_reauth(true)) !== '') {
        flash('bad', $why);
        redirect($back);
    }
    $site = af_site_settings();
    if ($do === 'job') {
        $kind = post_str('kind', 10);
        // the known gaps accepted up to the newest one the admin saw (af_gaps_ack_form)
        $payload = null;
        if ($kind === 'gaps_ack') {
            $upto = post_str('upto', 19);
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $upto)) {
                flash('bad', t('adm_bad_action'));
                redirect($back);
            }
            $payload = json_encode(['upto' => $upto], JSON_THROW_ON_ERROR);
        }
        if (af_job_add($kind, $payload)) {
            af_audit(in_array($kind, ['rebuild', 'gaps_ack', 'gaps_unack'], true) ? $kind : 'verify', null);
            flash('ok', t('af_job_added'));
        } else {
            flash('warn', t('af_job_waiting'));
        }
        redirect($back);
    }
    if ($do === 'map') {
        $map = [];
        foreach (array_keys(cfg('servers', [])) as $zs) {
            $v = $_POST['map'][$zs] ?? '0';
            if (is_string($v) && preg_match('/^\d{1,4}$/D', $v)) $map[] = [(int) $zs, (int) $v];
        }
        $site['map'] = $map;
        $detail = af_map_note(af_map_clean($map));
    } elseif ($do === 'switches') {
        $was = $site;
        $site['pub_visitors'] = post_str('pub_visitors', 1) === '1';
        $site['pub_unknown_ok'] = post_str('pub_unknown_ok', 1) === '1';
        $site['visitors_rows'] = (int) post_str('visitors_rows', 4);
        $site['visitors_span'] = post_str('visitors_span', 2);
        // a confirmation when a switch goes on, not at every save while it is on
        if ($site['pub_visitors'] && empty($was['pub_visitors']) && post_str('confirm', 1) !== '1') {
            flash('bad', t('af_confirm_needed'));
            redirect($back);
        }
        if ($site['pub_unknown_ok'] && empty($was['pub_unknown_ok']) && post_str('confirm_unknown', 1) !== '1') {
            flash('bad', t('af_confirm_needed'));
            redirect($back);
        }
        $site['own_view'] = post_str('own_view', 1) === '1';
        if ($site['own_view'] && empty($was['own_view']) && post_str('confirm_own', 1) !== '1') {
            flash('bad', t('af_confirm_needed'));
            redirect($back);
        }
        $detail = 'pub_visitors=' . ($site['pub_visitors'] ? 1 : 0) . ' pub_unknown_ok=' . ($site['pub_unknown_ok'] ? 1 : 0) . ' rows=' . $site['visitors_rows']
            . ' own_view=' . ($site['own_view'] ? 1 : 0);
    } elseif ($do === 'privacy') {
        $site['mask_default'] = post_str('mask_default', 1) === '1';
        foreach (['reveal_minutes', 'audit_days', 'privacy_address_days', 'privacy_visit_days'] as $k) $site[$k] = (int) post_str($k, 5);
        $site['privacy_contact'] = post_str('privacy_contact', 200);
        $detail = 'mask=' . ($site['mask_default'] ? 1 : 0) . ' reveal=' . $site['reveal_minutes'] . ' audit=' . $site['audit_days'];
    } else {
        $detail = 'resend';
    }
    $result = af_site_save($site);
    af_audit($do === 'map' ? 'map' : 'site', null, '', '', $detail);
    flash($result === 'sent' ? 'ok' : 'warn', t('af_site_' . $result));
    redirect($back);
}

function af_page_system(): void
{
    $tab = af_tab('afsystem');
    af_shell('afsystem', t('af_menu_afsystem'), AF_ICON['afsystem'], af_back_key('afsystem', $tab));
    af_tabs('afsystem', $tab);
    $st = af_state();
    if ($tab === 'link') af_system_link($st);
    elseif ($tab === 'index') af_system_index($st);
    elseif ($tab === 'players') af_system_players($st);
    elseif ($tab === 'privacy') af_system_privacy();
    else af_system_log();
    page_foot();
}

function af_system_link(array $st): void
{
    echo af_lead('af_link_lead');
    af_warnings($st, true);
    $cfg = af_cfg();
    $db = (array) ($cfg['db'] ?? []);
    echo '<div class="admin-pair"><section class="card"><h2>' . site_icon('database') . h(t('af_link_db')) . '</h2><dl class="af-dl">'
        . '<dt>' . h(t('af_link_name')) . '</dt><dd><code>' . h((string) ($db['name'] ?? '')) . '</code></dd>'
        . '<dt>' . h(t('af_link_user')) . '</dt><dd><code>' . h((string) ($db['user'] ?? '')) . '</code></dd>'
        . '<dt>' . h(t('af_link_format')) . '</dt><dd>' . h((string) ($st['x']['src_format']['value'] ?? '—')) . '</dd>'
        . '<dt>' . h(t('af_link_clock')) . '</dt><dd>' . h($st['db_now'] !== '' ? $st['db_now'] : '—') . ' · ' . h(t('af_link_offset', (int) ($st['a']['clock_offset']['value'] ?? 0))) . '</dd></dl></section>';
    // the servers and the mapping
    echo '<section class="card"><h2>' . site_icon('server') . h(t('af_link_map')) . '</h2>' . af_lead('af_link_map_lead');
    $map = $st['map'];
    $options = ['0' => t('af_map_none')];
    foreach ($st['servers'] as $s) $options[(string) $s['id']] = ($s['name'] !== '' ? $s['name'] : '#' . $s['id']) . ' (' . $s['id'] . ')';
    echo '<form class="form site-settings" method="post" action="' . h(af_url('afsystem')) . '">' . csrf_field() . '<input type="hidden" name="tab" value="link">';
    foreach (cfg('servers', []) as $zs => $name) {
        echo af_select('map[' . (int) $zs . ']', (string) $name, $options, (string) ($map[(int) $zs] ?? 0));
    }
    echo admin_reauth_guard(true, 'map') . '<button class="primary" name="do" value="map">' . site_icon('save') . h(t('af_save')) . '</button></form></section></div>';
    // the tables the account of the panel may use, by what it may do with them; a line with no right at all (USAGE) says nothing
    $groups = ['af_link_both' => [], 'af_link_read' => [], 'af_link_write' => []];
    foreach (af_table_rights() ?? [] as $table => $r) {
        if ($r['read'] || $r['write']) $groups[!$r['write'] ? 'af_link_read' : ($r['read'] ? 'af_link_both' : 'af_link_write')][] = $table;
    }
    if (!array_filter($groups)) return;
    echo '<section class="card"><h2>' . site_icon('lock') . h(t('af_link_rights')) . '</h2><dl class="af-dl af-rights">';
    foreach ($groups as $label => $tables) {
        if (!$tables) continue;
        sort($tables);
        echo '<dt>' . h(t($label)) . '</dt><dd><ul class="af-values">';
        foreach ($tables as $table) echo '<li><code>' . h($table) . '</code></li>';
        echo '</ul></dd>';
    }
    echo '</dl></section>';
}

function af_system_index(array $st): void
{
    echo af_lead('af_index_lead');
    $x = $st['x'];
    $v = static fn(string $k): int => (int) ($x[$k]['value'] ?? 0);
    echo stat_tiles([t('af_idx_seq') => fmt_num($v('seq')), t('af_tile_accounts') => fmt_num($v('accounts')), t('af_idx_bad') => fmt_num($v('bad')), t('af_idx_failed') => fmt_num($v('failed')),
        t('af_idx_technical') => fmt_num($v('technical')), t('af_idx_links_ms') => fmt_num($v('links_ms')) . ' ms']);
    echo '<div class="admin-pair"><section class="card"><h2>' . site_icon('database') . h(t('af_idx_state')) . '</h2><dl class="af-dl">'
        . '<dt>' . h(t('af_idx_beat')) . '</dt><dd>' . ($st['beat_age'] === null ? '—' : h(soc_ago(time() - (int) $st['beat_age']))) . '</dd>'
        . '<dt>' . h(t('af_idx_links_at')) . '</dt><dd>' . ($v('links_at') ? h(soc_ago($v('links_at'))) : '—') . '</dd>'
        . '<dt>' . h(t('af_idx_full_at')) . '</dt><dd>' . ($v('full_at') ? h(soc_ago($v('full_at'))) : '—') . '</dd></dl>';
    foreach ([2 => 'af_idx_bad', 3 => 'af_idx_failed', 4 => 'af_idx_technical'] as $state => $label) {
        $rows = af_accounts_in_state($state);
        if (!$rows) continue;
        echo '<h3>' . h(t($label)) . '</h3><ul class="af-values">';
        foreach ($rows as $r) echo '<li><a href="' . h(af_url('afaccount', ['n' => af_no((int) $r['id'])])) . '">#' . af_no((int) $r['id']) . '</a> <span class="dim small">' . af_note_text((string) ($r['note'] ?? '')) . '</span></li>';
        echo '</ul>';
        if ($state === 4) echo '<p class="dim small">' . h(t('af_idx_technical_note')) . '</p>';
    }
    echo '<form class="form" method="post" action="' . h(af_url('afsystem')) . '">' . csrf_field() . '<input type="hidden" name="tab" value="index"><input type="hidden" name="do" value="job">'
        . '<p class="dim small">' . h(t('af_idx_jobs_note')) . '</p>' . admin_reauth_guard()
        . '<div class="af-actions"><button name="kind" value="verify">' . site_icon('check') . h(t('af_idx_verify')) . '</button>'
        . '<button class="ghost" name="kind" value="rebuild">' . site_icon('reset') . h(t('af_idx_rebuild')) . '</button></div></form>';
    $jobs = af_jobs_recent();
    if ($jobs) {
        echo '<h3>' . h(t('af_idx_jobs')) . '</h3><div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>#</th><th>' . h(t('af_col_kind')) . '</th><th>' . h(t('af_col_who'))
            . '</th><th>' . h(t('af_col_when')) . '</th><th>' . h(t('af_col_result')) . '</th></tr></thead><tbody>';
        foreach ($jobs as $j) {
            $jk = (string) $j['kind'];
            echo '<tr><td>' . (int) $j['id'] . '</td><td class="cell-main">' . h(in_array($jk, ['site', 'rebuild', 'verify', 'links', 'gaps_ack', 'gaps_unack'], true) ? t('af_job_kind_' . $jk) : $jk) . '</td><td>'
                . h((string) $j['admin']) . '</td><td>' . h(substr((string) $j['created_at'], 0, 16))
                . '</td><td>' . ($j['done_at'] === null ? '<span class="badge info">' . h(t('af_job_open')) . '</span>' : af_job_text((string) $j['result'])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
    // the archive of visits
    $arch = af_archive_status();
    echo '<section class="card" id="af-archive"><h2>' . site_icon('box') . h(t('af_archive')) . '</h2>' . af_lead('af_archive_lead');
    if (!$arch['ok']) echo af_empty('af_archive_missing');
    else {
        $a = $arch['state'];
        $av = static fn(string $k): int => (int) ($a[$k]['value'] ?? 0);
        echo '<dl class="af-dl"><dt>' . h(t('af_archive_state')) . '</dt><dd>' . h(!$arch['on'] ? t('af_archive_off') : ($arch['pauses'] ? t('af_archive_paused') : t('af_archive_running'))) . '</dd>'
            . '<dt>' . h(t('af_archive_since_l')) . '</dt><dd>' . h((string) ($a['since']['note'] ?? '—')) . ' · ' . h(t('af_archive_full_l', (string) ($a['full_from']['note'] ?? '—'))) . '</dd>'
            . '<dt>' . h(t('af_col_visits')) . '</dt><dd>' . fmt_num($av('visits')) . ' (' . h(t('af_archive_live', fmt_num($av('live')))) . ')</dd>'
            . '<dt>' . h(t('af_archive_days_rows')) . '</dt><dd>' . fmt_num($av('days')) . '</dd>'
            . '<dt>' . h(t('af_archive_oldest')) . '</dt><dd>' . h((string) ($a['oldest']['note'] ?? '—')) . '</dd>'
            . '<dt>' . h(t('af_archive_periods')) . '</dt><dd>' . h(t('af_ret_archive', $av('keep_visits'), $av('keep_days'))) . '</dd>'
            . '<dt>' . h(t('af_archive_cleaned')) . '</dt><dd>' . ($av('cleaned_at') ? h(soc_ago($av('cleaned_at'))) : '—') . '</dd>'
            . '<dt>' . h(t('af_link_offset_l')) . '</dt><dd>' . h(t('af_link_offset', $av('clock_offset'))) . '</dd>'
            . '<dt>' . h(t('af_archive_counts')) . '</dt><dd>' . h(t('af_archive_counts_v', $av('cut_accounts'), $av('holes'), $av('held'), $av('stretched'), $av('bad_visits'), $av('future_visits'))) . '</dd></dl>';
        // the known gaps an admin accepted (the warning is gone until a new one is found), and the way back
        $ack = $av('cut_accounts') > 0 ? af_gaps_ack_state($a) : null;
        if ($ack !== null) {
            echo '<div class="af-gaps-ok"><p class="small">' . site_icon('check') . h(t('af_gaps_ack_done', $ack['at'] > 0 ? gmdate('Y-m-d', $ack['at']) : '—',
                $ack['admin'] !== '' ? $ack['admin'] : '—', (string) ($a['full_from']['note'] ?? '—'))) . '</p>'
                . '<form class="af-gaps-form" method="post" action="' . h(af_url('afsystem')) . '" data-confirm="' . h(t('af_gaps_unack_confirm')) . '" data-title="'
                . h(t('af_gaps_unack_button')) . '" data-safe>' . csrf_field() . '<input type="hidden" name="tab" value="index"><input type="hidden" name="do" value="job">'
                . '<input type="hidden" name="kind" value="gaps_unack">' . admin_reauth_guard()
                . '<button type="submit" class="btn small">' . site_icon('undo') . h(t('af_gaps_unack_button')) . '</button></form></div>';
        }
        foreach ($arch['pauses'] as $p => $note) {
            // the hold after a shorter period says what the clean-up removes, in the page's language
            echo '<p class="note warn">' . h(t('af_archive_' . $p)) . ($p === 'pause_shorten' ? ' ' . h(af_shorten_text($note)) : ($note !== '' ? ' <span class="dim small">(' . h($note) . ')</span>' : ''))
                . '</p>';
        }
        if ($arch['gone']) echo '<p class="note warn">' . h(af_gone_text($arch['gone'])) . '</p>';
        // the command of the unit's comment and of INSTALL.md: sudo resets the environment, so the file is
        // named in it; the panel knows its own folder, not the worker's file
        if ($arch['pauses'] || $arch['gone']) echo '<p class="small">' . h(t('af_archive_accept_hint', 'sudo -u soldataf env ZS_AF_WORKER_CONFIG=/etc/zitrostats/af-worker.json php '
            . ZS_ROOT . '/tools/antifake-worker.php --archive-accept')) . '</p>';
        echo '<p class="dim small">' . h(t('af_archive_rebuild_note')) . '</p>';
    }
    echo '</section></div>';
}

// the removed accounts that wait in the archive (af_archive_gone), by their numbers in the game
function af_gone_text(array $gone): string
{
    $nos = implode(', ', array_map(static fn(int $id): string => '#' . af_no($id), array_slice($gone, 0, AF_GONE_MAX)));
    return t('af_archive_gone', count($gone) > AF_GONE_MAX ? t('af_archive_gone_more', $nos) : $nos);
}

function af_system_players(array $st): void
{
    echo af_lead('af_players_sys_lead');
    $site = af_site_settings();
    if (in_array(['site_pending'], $st['warnings'], true)) {
        echo '<form class="note warn" method="post" action="' . h(af_url('afsystem')) . '">' . csrf_field() . '<input type="hidden" name="tab" value="players"><p>' . h(t('af_warn_site_pending')) . '</p>'
            . admin_reauth_guard(true, 'resend') . '<button name="do" value="resend">' . site_icon('send') . h(t('af_resend')) . '</button></form>';
    }
    $scope = af_scope('PlayerLastVisitors');
    $game = $scope === -1 ? t('af_game_unknown') : t('af_game_scope_' . $scope);
    echo '<section class="card"><form class="form af-two" method="post" action="' . h(af_url('afsystem')) . '">'
        . csrf_field() . '<input type="hidden" name="tab" value="players"><div class="af-cols"><div><h2>' . site_icon('community') . h(t('af_pub_title')) . '</h2>'
        . '<label class="check switch"><input type="checkbox" name="pub_visitors" value="1"' . ($site['pub_visitors'] ? ' checked' : '') . '> ' . h(t('af_pub_visitors')) . '</label>'
        . '<p class="dim small">' . h(t('af_pub_game', $game)) . '</p>'
        . '<label class="check"><input type="checkbox" name="confirm" value="1"> ' . h(t('af_pub_confirm')) . '</label>'
        . '<label class="check"><input type="checkbox" name="pub_unknown_ok" value="1"' . ($site['pub_unknown_ok'] ? ' checked' : '') . '> ' . h(t('af_pub_unknown')) . '</label>'
        . '<label class="check"><input type="checkbox" name="confirm_unknown" value="1"> ' . h(t('af_pub_unknown_confirm')) . '</label>'
        . '<label>' . h(t('af_pub_rows')) . ' <input type="number" name="visitors_rows" min="10" max="500" value="' . (int) $site['visitors_rows'] . '"></label>'
        . af_select('visitors_span', t('af_pub_span'), ['1' => t('af_span_24h'), '7' => t('af_span_days', 7), '30' => t('af_span_days', 30), '0' => t('af_span_all')], (string) $site['visitors_span'])
        . '<p class="dim small">' . h(t('af_pub_note')) . '</p>'
        // "My AntiFake data", off by default
        . '</div><div><h2>' . site_icon('af_overview') . h(t('af_own_title')) . '</h2><label class="check switch"><input type="checkbox" name="own_view" value="1"' . ($site['own_view'] ? ' checked' : '') . '> ' . h(t('af_own_switch')) . '</label>'
        . '<label class="check"><input type="checkbox" name="confirm_own" value="1"> ' . h(t('af_own_confirm')) . '</label><p class="dim small">' . h(t('af_own_switch_note')) . '</p></div></div>'
        . admin_reauth_guard(true, 'switches') . '<button class="primary" name="do" value="switches">' . site_icon('save') . h(t('af_save')) . '</button></form></section>';
}

function af_system_privacy(): void
{
    echo af_lead('af_privacy_sys_lead');
    $site = af_site_settings();
    $a = af_archive_status()['state'];
    echo '<section class="card"><form class="form af-two" method="post" action="' . h(af_url('afsystem')) . '">'
        . csrf_field() . '<input type="hidden" name="tab" value="privacy"><div class="af-cols"><div><h2>' . site_icon('hidden') . h(t('af_privacy_panel')) . '</h2>'
        . '<label class="check switch"><input type="checkbox" name="mask_default" value="1"' . ($site['mask_default'] ? ' checked' : '') . '> ' . h(t('af_mask_default')) . '</label>'
        . '<label>' . h(t('af_reveal_minutes')) . ' <input type="number" name="reveal_minutes" min="5" max="120" value="' . (int) $site['reveal_minutes'] . '"></label>'
        . '<label>' . h(t('af_audit_days')) . ' <input type="number" name="audit_days" min="90" max="730" value="' . (int) $site['audit_days'] . '"></label>'
        . '</div><div><h2>' . site_icon('lock') . h(t('af_privacy_page')) . '</h2>'
        . '<label>' . h(t('af_privacy_contact')) . ' <input type="text" name="privacy_contact" maxlength="200" value="' . h((string) $site['privacy_contact']) . '"></label>'
        . '<label>' . h(t('af_privacy_address_days')) . ' <input type="number" name="privacy_address_days" min="0" max="3650" value="' . (int) $site['privacy_address_days'] . '"></label>'
        . '<label>' . h(t('af_privacy_visit_days')) . ' <input type="number" name="privacy_visit_days" min="0" max="3650" value="' . (int) $site['privacy_visit_days'] . '"></label>'
        . '<p class="dim small">' . h(t('af_privacy_archive_ro', (int) ($a['keep_visits']['value'] ?? 0), (int) ($a['keep_days']['value'] ?? 0))) . '</p></div></div>'
        . admin_reauth_guard(true, 'privacy') . '<button class="primary" name="do" value="privacy">' . site_icon('save') . h(t('af_save')) . '</button></form></section>';
}

// the detail of a journal entry in words of the page's language where the panel wrote keys: the switches of the
// panel ("pub_visitors=1 pub_unknown_ok=0 rows=100 own_view=1"), its privacy ("mask=1 reveal=10 audit=90"), a resend,
// and the worker's "ask 12" of My AntiFake data. The stored text stays in the tooltip; any other detail is shown as it is.
function af_log_detail(string $action, string $detail): string
{
    $words = [];
    $onoff = static fn(string $v): string => t($v === '1' ? 'af_logd_on' : 'af_logd_off');
    if ($action === 'own_view' && preg_match('/^ask (\d{1,12})$/D', $detail, $m)) {
        $words[] = t('af_logd_ask', $m[1]);
    } elseif ($action === 'site' && $detail === 'resend') {
        $words[] = t('af_logd_resend');
    } elseif ($action === 'site' && preg_match('/^[a-z_]+=\d{1,6}(?: [a-z_]+=\d{1,6})*$/D', $detail)) {
        preg_match_all('/([a-z_]+)=(\d{1,6})/', $detail, $all, PREG_SET_ORDER);
        $names = ['pub_visitors' => ['af_logd_visitors', true], 'pub_unknown_ok' => ['af_logd_unknown', true], 'rows' => ['af_pub_rows', false],
            'own_view' => ['af_own_title', true], 'mask' => ['af_logd_mask', true], 'reveal' => ['af_reveal_minutes', false], 'audit' => ['af_audit_days', false]];
        foreach ($all as [, $key, $value]) {
            if (!isset($names[$key])) return h($detail);
            [$label, $switch] = $names[$key];
            $words[] = t($label) . ': ' . ($switch ? $onoff($value) : $value);
        }
    }
    return $words ? '<span title="' . h($detail) . '">' . h(implode(' · ', $words)) . '</span>' : h($detail);
}

function af_system_log(): void
{
    echo af_lead('af_log_lead');
    // the value looked for: its token (the full address, computer or Steam account never goes into an address)
    $token = get_str('v', 16);
    $saved = $token !== '' ? af_search_get($token) : null;
    $value = $saved !== null && $saved['in'] === 'log' ? (string) $saved['q'] : '';
    $f = ['who' => get_str('who', 64), 'action' => get_str('action', 24), 'days' => (string) get_int('days'), 'value' => $value];
    if ($token !== '' && $saved === null) echo '<p class="note warn">' . h(t('af_search_expired')) . '</p>';
    $res = af_audit_rows($f, get_int('page', 1));
    $actions = ['' => t('af_any')];
    foreach (['search', 'account_full', 'players_full', 'reveal_on', 'reveal_off', 'places_full', 'visits_full', 'keys_full', 'verdict', 'settings', 'shared', 'retire', 'map', 'site', 'rebuild', 'verify',
        'own_view', 'archive_remove', 'archive_pause', 'archive_accept', 'gaps_ack', 'gaps_unack'] as $k) $actions[$k] = t('af_act_' . $k);
    $who = ['' => t('af_any')];
    foreach ($res['actors'] as $n) $who[(string) $n] = (string) $n;
    echo '<form class="toolbar af-filters" method="post" action="' . h(af_url('afsystem')) . '">' . csrf_field() . '<input type="hidden" name="do" value="logsearch">'
        . af_select('who', t('af_col_who'), $who, $f['who']) . af_select('action', t('af_col_action'), $actions, $f['action'])
        . af_select('days', t('af_f_period'), ['0' => t('af_span_all'), '1' => t('af_span_24h'), '7' => t('af_span_days', 7), '30' => t('af_span_days', 30)], $f['days'])
        . '<label class="af-field">' . h(t('af_log_value')) . ' <input type="search" name="value" maxlength="64" value="' . h($f['value']) . '" autocomplete="off"></label>'
        . '<button type="submit">' . site_icon('filters') . h(t('af_filter')) . '</button></form>';
    echo '<section class="card"><h2>' . site_icon('af_system') . h(t('af_log_found', fmt_num($res['total']))) . '</h2>';
    if (!$res['rows']) echo af_empty('af_log_empty');
    else {
        echo '<div class="scroll"><table class="list stack-sm af-table"><thead><tr><th>' . h(t('af_col_when')) . '</th><th>' . h(t('af_col_who')) . '</th><th>' . h(t('af_col_action')) . '</th><th>'
            . h(t('af_col_target')) . '</th><th>' . h(t('af_col_detail')) . '</th></tr></thead><tbody>';
        foreach ($res['rows'] as $r) {
            $target = ($r['account_id'] !== null ? af_num((int) $r['account_id']) . ' ' : '') . ((string) $r['target_show'] !== '' ? '<code>' . h((string) $r['target_show']) . '</code>' : '');
            echo '<tr><td class="cell-main nowrap">' . h(date('Y-m-d H:i', (int) $r['at_time'])) . '</td><td>' . h((string) $r['actor_name']) . ((string) $r['actor_type'] !== 'admin' ? ' <span class="dim small">('
                . h((string) $r['actor_type']) . ')</span>' : '') . '</td><td>' . h(t('af_act_' . (string) $r['action'])) . '</td><td>' . ($target !== '' ? $target : '<span class="dim">—</span>') . '</td><td>'
                . af_log_detail((string) $r['action'], (string) $r['detail']) . '</td></tr>';
        }
        $keep = array_filter(['who' => $f['who'], 'action' => $f['action'], 'days' => $f['days'], 'v' => $saved !== null ? $token : ''], static fn(string $v): bool => $v !== '' && $v !== '0');
        echo '</tbody></table></div>' . pager($res['page'], $res['pages'], ['p' => 'admin', 'a' => 'afsystem', 'tab' => 'log'] + $keep);
    }
    echo '<p class="dim small">' . h(t('af_log_note', (int) af_site_set('audit_days'))) . '</p></section>';
}
