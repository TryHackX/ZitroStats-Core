<?php
// Admin -> Lost accounts (p=admin&a=lost), on every server at once: the reports of accounts somebody took over or cannot open
// (/stolen in the game, ?p=stolen). A report stands beside what the server knows (lib/account_reports.php): the checks for and
// against, the networks the account was played from before and after its password. "Give the account back" asks the password
// of the panel again: the game makes the code of the report the password, throws out whoever plays on the account and
// forgets its e-mail and computers. Networks only, never a whole address nor the ID of a computer.
declare(strict_types=1);

require_once __DIR__ . '/../lib/account_reports.php';
require_once __DIR__ . '/../lib/countries.php';

const LOST_PER_PAGE = 10;
const LOST_NETWORKS = 12;

function admin_account_reports(): void
{
    require_admin();
    $tab = in_array(get_str('state', 10), LOST_TABS, true) ? get_str('state', 10) : 'open';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') lost_admin_post($tab);
    page_head(t('lost_admin_title'), 'admin');
    admin_tabs('lost');
    echo '<h1>' . site_icon('unlock') . h(t('lost_admin_title')) . '</h1><p class="dim data-lead">' . h(t('lost_admin_lead')) . '</p>';
    if (!lost_ready()) {
        echo '<p class="note">' . h(t('lost_admin_none_table')) . '</p>';
        page_foot();
        return;
    }
    $marks = implode(',', array_map('intval', array_keys(registered_servers())));
    lost_sync(rows("SELECT * FROM zs_web_account_reports WHERE state='giving' AND server_id IN ($marks)"));
    // a report without details waits for the player, not for an admin
    $where = ['open' => "state IN ('open','giving') AND details IS NOT NULL", 'returned' => "state='returned'", 'rejected' => "state='rejected'"];
    echo '<div class="filters">';
    foreach (LOST_TABS as $k) {
        $n = (int) val("SELECT COUNT(*) FROM zs_web_account_reports WHERE server_id IN ($marks) AND {$where[$k]}");
        echo '<a class="chip' . ($tab === $k ? ' on' : '') . '"' . ($tab === $k ? ' aria-current="page"' : '') . ' href="' . h(url(['p' => 'admin', 'a' => 'lost', 'state' => $k === 'open' ? '' : $k])) . '">'
            . h(t('lost_tab_' . $k)) . ' <span class="tab-count' . ($k === 'open' && $n > 0 ? ' warn' : '') . '">' . fmt_num($n) . '</span></a>';
        if ($k === $tab) $total = $n;
    }
    echo '</div>';
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), LOST_PER_PAGE);
    $reports = rows("SELECT * FROM zs_web_account_reports WHERE server_id IN ($marks) AND {$where[$tab]} ORDER BY " . ($tab === 'open' ? 'details_at, id' : 'decided DESC, id DESC') . " LIMIT $per OFFSET $off");
    if (!$reports) echo '<p class="dim">' . h(t($tab === 'open' ? 'lost_admin_empty' : 'none_yet')) . '</p>';
    foreach ($reports as $i => $r) lost_admin_card($r, $i === 0 || get_int('id') === (int) $r['id']);
    echo pager($page, $pages, ['p' => 'admin', 'a' => 'lost', 'state' => $tab === 'open' ? '' : $tab]);
    if ($tab === 'open') {
        $silent = rows("SELECT server_id, profile_id, account_name, nick, created FROM zs_web_account_reports WHERE server_id IN ($marks) AND state='open' AND details IS NULL AND created>=" . (time() - LOST_SILENT_DAYS * 86400) . ' ORDER BY id DESC LIMIT 20');
        if ($silent) {
            echo '<section class="card"><h2>' . site_icon('pending') . h(t('lost_silent')) . '</h2><p class="dim">' . h(t('lost_silent_text', LOST_SILENT_DAYS)) . '</p><ul class="lost-silent">';
            foreach ($silent as $r) echo '<li>' . lost_admin_name($r) . ' <span class="dim small">' . h(registered_servers()[(int) $r['server_id']]['name'] ?? '') . ' · ' . h(t('lost_by', (string) $r['nick'])) . ' · '
                . soc_time((int) $r['created']) . '</span></li>';
            echo '</ul></section>';
        }
    }
    page_foot();
}

function lost_admin_post(string $tab): void
{
    $back = url(['p' => 'admin', 'a' => 'lost', 'state' => $tab === 'open' ? '' : $tab]);
    if (!csrf_ok()) {
        flash('bad', t('form_expired'));
        redirect($back);
    }
    $r = lost_ready() ? lost_by_id((int) post_str('id', 10)) : null;
    $give = post_str('action', 8) === 'give';
    $why = '';
    if ($r === null || $r['state'] !== 'open' || !isset(registered_servers()[(int) $r['server_id']])) $why = t('lost_gone');
    elseif ($give) $why = lost_choice($r)[0] === 'ok' ? admin_reauth() : t('lost_choice_wait');
    if ($why === '' && !lost_decide($r, $give, trim(post_str('note', 300)), admin_name(), time())) $why = t('lost_gone');
    if ($why !== '') flash('bad', $why);
    else flash('ok', t($give ? 'lost_given' : 'lost_kept', (string) $r['account_name']));
    redirect($back);
}

function lost_admin_name(array $r): string
{
    if ((int) $r['profile_id'] <= 0) return '<em>' . h(t('lost_no_account') . ((string) $r['account_name'] !== '' ? ' (' . $r['account_name'] . ')' : '')) . '</em>';
    return '<a href="' . h(url(['s' => (int) $r['server_id'], 'p' => 'player', 'id' => (int) $r['profile_id']])) . '">' . h((string) $r['account_name']) . '</a>';
}

function lost_admin_card(array $r, bool $open): void
{
    $sid = (int) $r['server_id'];
    $pid = (int) $r['profile_id'];
    $now = time();
    $d = lost_details($r);
    $places = lost_places($sid, $pid);
    $antifake = lost_antifake($r, $places);
    $nets = lost_networks([...$places, ...$antifake ?? []], (string) $r['net'], bin2hex((string) $r['computer']));
    $record = has_table('zs_players') && has_column('zs_players', 'data') ? json_decode((string) val('SELECT data FROM zs_players WHERE server_id=? AND profile_id=?', [$sid, $pid]), true) : null;
    $names = array_values(array_filter(array_map(static fn($x) => is_array($x) && is_string($x['name'] ?? null) ? $x['name'] : '', (array) ($record['names'] ?? [])), 'strlen'));
    // an account the player chose on the website: nothing is known of it, and nothing to decide, until the game has looked at it
    [$choice, $refused] = lost_choice($r);
    $checks = $choice === 'ok' ? lost_checks($r, $d, $nets, $names, lost_others($r), $now) : [];
    $verdict = lost_verdict($checks);
    $sum = static fn(int $sign): int => count(array_filter($checks, static fn(array $c): bool => $c[1] * $sign > 0));
    $waits = $r['state'] === 'open';
    echo '<details class="card fold-card lost-card" id="report-' . (int) $r['id'] . '"' . ($open ? ' open' : '') . '><summary>' . site_icon('account') . '<strong>' . h((string) $r['account_name']) . '</strong><span>'
        . h(registered_servers()[$sid]['name'] ?? '') . ' · ' . h(t('lost_why_' . (in_array($d['why'] ?? '', LOST_WHY, true) ? $d['why'] : 'other'))) . ' · ' . soc_time((int) $r['created']) . '</span>'
        . '<span class="badge ' . ['yes' => 'ok', 'no' => 'bad', 'unsure' => 'warn'][$verdict] . '">' . h(t('lost_verdict_' . $verdict)) . '</span></summary><div class="lost-body">';
    if ($r['state'] === 'giving') echo '<p class="note info" role="status" data-refresh-wait="15">' . site_icon('pending') . ' ' . h(t('lost_giving', (string) $r['decided_by'])) . '</p>';
    elseif (!$waits) echo '<p class="note ' . ($r['state'] === 'returned' ? 'ok' : '') . '">' . h(t('lost_was_' . $r['state'], (string) $r['decided_by'], community_date((int) $r['decided'])))
        . ((string) $r['answer'] !== '' ? ' ' . h(t('lost_was_note', (string) $r['answer'])) : '') . '</p>';
    elseif ((string) $r['answer'] !== '') echo '<p class="note bad">' . h(t('lost_failed', (string) $r['answer'])) . '</p>';
    if ($choice === 'wait') echo '<p class="note info" role="status" data-refresh-wait="15">' . site_icon('pending') . ' ' . h(t('lost_choice_wait')) . '</p>';
    elseif ($choice === 'no') echo '<p class="note bad">' . h(t('lost_choice_no', $refused)) . '</p>';

    // the checks, the heaviest first
    if ($checks) echo '<h3>' . h(t('lost_checks')) . ' <span class="dim small">' . h(t('lost_checks_sum', $sum(1), $sum(-1))) . '</span></h3><ul class="lost-checks">';
    foreach ($checks as [$key, $weight, $text]) {
        $kind = $weight > 0 ? 'for' : ($weight < 0 ? 'against' : 'plain');
        echo '<li class="' . $kind . (abs($weight) > 1 ? ' strong' : '') . '">' . site_icon(['for' => 'check', 'against' => 'reject', 'plain' => 'info'][$kind]) . '<span><span class="sr-only">' . h(t('lost_check_' . $kind))
            . ' </span>' . h($text) . '</span></li>';
    }
    echo ($checks ? '</ul>' : '') . '<div class="lost-sides"><section><h3>' . h(t('lost_says')) . '</h3>';
    $say = ['since' => (int) ($d['year'] ?? 0) > 0 ? $d['year'] . ((int) $d['month'] > 0 ? sprintf('-%02d', (int) $d['month']) : '') : '', 'last' => $d['last'] ?? ''];
    foreach (array_keys(LOST_FIELDS) as $k) $say[$k] = $d[$k] ?? '';
    echo '<dl class="lost-facts">';
    foreach ($say as $k => $v) if ((string) $v !== '') echo '<dt>' . h(t('lost_s_' . $k)) . '</dt><dd>' . h((string) $v) . '</dd>';
    echo '</dl>' . (($d['story'] ?? '') !== '' ? '<p class="report-text">' . nl2br(h($d['story'])) . '</p>' : '') . '</section><section><h3>' . h(t('lost_knows')) . '</h3><dl class="lost-facts">';
    // "2026-12-09 (20 days ago)"; an old date says it all
    $day = static fn(int $t): string => $t <= 1 ? '–' : h(community_date($t, false)) . (($ago = soc_ago($t)) !== community_date($t, false) ? ' <span class="dim">(' . h($ago) . ')</span>' : '');
    $facts = ['account' => lost_admin_name($r) . ' <span class="dim">#' . $pid . '</span>', 'made' => $day((int) $r['registered']), 'pass' => (int) $r['pass_set'] > 0 ? $day((int) $r['pass_set']) : h(t('lost_k_pass_none')),
        'played' => $day((int) $r['last_played']), 'time' => h(fmt_hours((int) $r['played'])), 'mail' => h(t((int) $r['email'] > 0 ? 'yes' : 'no')),
        'nick' => h((string) $r['nick']), 'net' => h(lost_net_text((string) $r['net']))];
    if ($choice !== 'ok') $facts = array_intersect_key($facts, ['account' => 1, 'nick' => 1, 'net' => 1]);
    if (($own = lost_account($sid, lost_own($r))) !== null) $facts['own'] = '<a href="' . h(url(['s' => $sid, 'p' => 'player', 'id' => $own['id']])) . '">' . h($own['name']) . '</a> <span class="dim">'
        . h(fmt_hours($own['time'])) . '</span>' . ((int) ($d['mine'] ?? 0) === 1 ? ' ' . h(t('lost_k_own_too')) : '');
    foreach ($facts as $k => $v) echo '<dt>' . h(t('lost_k_' . $k)) . '</dt><dd>' . $v . '</dd>';
    echo '</dl><p class="lost-links">' . panel_antifake_button($sid, $pid) . '</p></section></div>';
    lost_admin_networks($nets, (int) $r['pass_set'], $antifake !== null);

    if ($waits) {
        $fields = csrf_field() . '<input type="hidden" name="id" value="' . (int) $r['id'] . '">';
        $action = h(url(['p' => 'admin', 'a' => 'lost']));
        echo '<div class="lost-decide">' . ($choice !== 'ok' ? '' : '<form method="post" class="op-form" action="' . $action . '" data-title="' . h(t('lost_give')) . '" data-confirm="' . h(t('lost_give_q', (string) $r['account_name'])) . '" data-safe>'
            . $fields . '<input type="hidden" name="action" value="give">' . admin_reauth_guard() . '<button class="primary">' . site_icon('unlock') . h(t('lost_give')) . '</button></form>')
            . '<form method="post" class="lost-reject" action="' . $action . '">' . $fields . '<input type="hidden" name="action" value="keep"><label>' . h(t('lost_note'))
            . '<input name="note" maxlength="300" placeholder="' . h(t('lost_note_hint')) . '"></label><button>' . site_icon('reject') . h(t('lost_keep')) . '</button></form></div>';
    }
    echo '</div></details>';
}

// The networks of the account, the newest first: since when, the joins, whose computer, where; the reporter's marked
function lost_admin_networks(array $nets, int $set, bool $antifake): void
{
    echo '<h3>' . h(t('lost_nets')) . '</h3>';
    if (!$nets) {
        echo '<p class="dim">' . h(t('lost_nets_none')) . '</p>';
        return;
    }
    $geo = array_filter(array_column($nets, 'geo')) !== [];
    // the reporter's own network stays in a long list
    $shown = array_slice($nets, 0, LOST_NETWORKS);
    foreach (array_slice($nets, LOST_NETWORKS) as $n) if ($n['mine']) $shown[] = $n;
    echo '<div class="scroll"><table class="list stack-sm lost-nets"><thead><tr><th>' . h(t('lost_n_net')) . '</th>' . ($geo ? '<th>' . h(t('lost_n_geo')) . '</th>' : '') . '<th>' . h(t('lost_n_first')) . '</th><th>' . h(t('lost_n_last'))
        . '</th><th class="r">' . h(t('lost_n_visits')) . '</th><th class="r">' . h(t('lost_n_refused')) . '</th><th>' . h(t('lost_n_pc')) . '</th></tr></thead><tbody>';
    foreach ($shown as $n) {
        $old = $set > 0 && $n['visits'] > 0 && $n['first'] < $set - LOST_NEW;
        $pcs = array_filter([$n['pc'] ? t('lost_pc_mine') : '', $n['pcs'] > 0 ? t('lost_pc_others', $n['pcs']) : ''], 'strlen');
        echo '<tr' . ($n['mine'] ? ' class="me"' : '') . '><td class="nowrap">' . h(lost_net_shown($n)) . ($n['mine'] ? ' <span class="badge you">' . h(t('lost_n_mine')) . '</span>' : '')
            . ($set > 0 && $n['visits'] > 0 ? ' <span class="badge ' . ($old ? 'ok' : 'warn') . '">' . h(t($old ? 'lost_n_before' : 'lost_n_after')) . '</span>' : '') . '</td>'
            . ($geo ? '<td>' . h(lost_geo_text($n['geo']) ?: '–') . (!empty($n['geo']['proxy']) ? ' <span class="badge warn">' . h(t('af_conn_proxy')) . '</span>' : '') . '</td>' : '')
            . '<td class="nowrap">' . h(community_date($n['first'], false)) . '</td><td class="nowrap">' . h(community_date($n['last'], false)) . '</td>'
            . '<td class="r">' . fmt_num($n['visits']) . '</td><td class="r">' . fmt_num($n['refused']) . '</td>'
            . '<td>' . h($pcs ? implode(', ', $pcs) : '–') . '</td></tr>';
    }
    echo '</tbody></table></div><p class="dim small">' . h(t($antifake ? 'lost_nets_af' : 'lost_nets_game')) . '</p>';
}
