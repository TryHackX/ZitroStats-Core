<?php
// ?p=stolen - an account of the game somebody else took over, or that its owner cannot open: how to get it back, the code
// the game gave (/stolen), which account it is where the game does not know it, then what only the owner can know
// (lib/account_reports.php). No sign-in: whoever lost the account has none. The code opens the report in this browser for
// two hours; the page shows what was decided too.
declare(strict_types=1);

require_once __DIR__ . '/../lib/account_reports.php';

function page_stolen(): void
{
    if (!lost_ready()) {
        page_error(404, t('not_found'));
        return;
    }
    $error = '';
    $sent = [];
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = post_str('action', 8);
        if (!csrf_ok()) $error = t('form_expired');
        elseif ($action === 'code') $error = lost_open();
        elseif ($action === 'close') {
            unset($_SESSION['lost']);
            redirect(url(['p' => 'stolen']));
        } elseif ($action === 'pick') $error = lost_pick();
        elseif ($action === 'tell') [$error, $sent] = lost_tell();
    }
    $r = lost_current();
    page_head(t('lost_title'), 'stolen', t('lost_lead'));
    echo '<h1>' . site_icon('unlock') . h(t('lost_title')) . '</h1><p class="dim data-lead">' . h(t('lost_lead')) . '</p>';
    if ($error !== '') echo '<p class="note bad" role="alert">' . h($error) . '</p>';
    if ($r === null) lost_page_code();
    else lost_page_report($r, $sent);
    page_foot();
}

// the code typed: the report it opens, or why it opens none
function lost_open(): string
{
    if (!client_rate_ok('lost-code', 10, 600)) return t('lost_slow');
    $code = lost_code(post_str('code', 40));
    $r = $code === '' ? null : lost_by_code($code);
    if ($r === null) return t('lost_code_bad');
    session_need();
    $_SESSION['lost'] = ['id' => (int) $r['id'], 'code' => hash('sha256', $code), 'until' => time() + LOST_SESSION];
    redirect(url(['p' => 'stolen']));
}

// the report this browser opened; a new code of the same report (/stolen again) ends the old one's way in
function lost_current(): ?array
{
    $open = $_SESSION['lost'] ?? null;
    if (!is_array($open) || ($open['until'] ?? 0) < time()) return null;
    $r = lost_by_id((int) $open['id']);
    if ($r === null || !hash_equals(bin2hex((string) $r['code_hash']), (string) $open['code'])) {
        unset($_SESSION['lost']);
        return null;
    }
    return lost_sync([$r])[0];
}

// the account the player chose in this browser and has not sent yet, 0 = none
function lost_picked(array $r): int
{
    return $r['state'] === 'open' ? (int) ($_SESSION['lost']['pick'] ?? 0) : 0;
}

// "This is mine": the choice goes to the game with the details; where they were sent before, at once
function lost_pick(): string
{
    $r = lost_current();
    if ($r === null) return t('lost_code_again');
    if (!client_rate_ok('lost-pick', 20, 600)) return t('lost_slow');
    $pid = (int) post_str('id', 10);
    $a = lost_account((int) $r['server_id'], $pid);
    if ($a === null || $a['steam'] || $pid === lost_own($r)) return t('lost_pick_bad');
    unset($_SESSION['lost']['pick']);
    if ($r['details'] === null) $_SESSION['lost']['pick'] = $pid;
    elseif (!lost_details_save($r, lost_details($r), time(), $pid)) return t('lost_decided');
    else flash('ok', t('lost_pick_saved'));
    redirect(url(['p' => 'stolen']));
}

// the details sent: [why they were not taken, the fields to show again]
function lost_tell(): array
{
    $r = lost_current();
    if ($r === null) return [t('lost_code_again'), []];
    [$d, $why] = lost_details_post(time());
    $pick = lost_picked($r);
    if (!client_rate_ok('lost-tell', 10, 600)) return [t('lost_slow'), $d];
    if ((int) $r['profile_id'] <= 0 && $pick <= 0) $why = 'lost_need_account';
    if ($why !== '') return [t($why), $d];
    if (post_str('mine', 1) === '1' && lost_own_older($r) !== null) $d['mine'] = 1;
    // a robot fills in the field nobody sees
    if (trim(post_str('hp_extra', 40)) === '' && !lost_details_save($r, $d, time(), $pick)) return [t('lost_decided'), $d];
    unset($_SESSION['lost']['pick']);
    flash('ok', t('lost_told'));
    redirect(url(['p' => 'stolen']));
}

// before a code: the three steps, the field of the code, and the shorter way of an account with an e-mail
function lost_page_code(): void
{
    $steps = [
        [t('lost_step1'), '<p>' . h(t('lost_step1_text')) . '</p><p class="dim small">' . h(t('lost_step1_more')) . '</p>'],
        [t('lost_step2'), '<p>' . h(t('lost_step2_text')) . '</p><form method="post" class="form lost-code" action="' . h(url(['p' => 'stolen'])) . '">' . csrf_field()
            . '<input type="hidden" name="action" value="code"><label>' . h(t('lost_code')) . '<input required name="code" minlength="12" maxlength="20" autocomplete="off"'
            . ' autocapitalize="characters" spellcheck="false" placeholder="ABCDEFGH2345"></label><button class="primary">' . site_icon('unlock') . h(t('lost_code_open')) . '</button></form>'],
        [t('lost_step3'), '<p>' . h(t('lost_step3_text')) . '</p><p class="dim small">' . h(t('lost_step3_more')) . '</p>'],
    ];
    echo '<ol class="start-steps">';
    foreach ($steps as $i => [$title, $text]) echo '<li class="card"><h2><span class="start-n" aria-hidden="true">' . ($i + 1) . '</span>' . h($title) . '</h2>' . $text . '</li>';
    echo '</ol><section class="card"><h2>' . site_icon('help') . h(t('lost_other_h')) . '</h2><ul class="lost-other"><li>' . h(t('lost_other_mail')) . '</li><li>'
        . h(t('lost_other_pass')) . '</li><li>' . h(t('lost_other_steam')) . '</li></ul></section>';
}

function lost_page_report(array $r, array $sent): void
{
    // nobody said more for a week: the game has forgotten its code
    $state = lost_silent_over($r, time()) ? 'closed' : (string) $r['state'];
    $told = (int) $r['details_at'] > 0;
    $sid = (int) $r['server_id'];
    $server = registered_servers()[$sid]['name'] ?? '';
    $pick = lost_picked($r);
    $pid = $pick > 0 ? $pick : (int) $r['profile_id'];
    $name = $pick > 0 ? (string) (lost_account($sid, $pick)['name'] ?? '') : (string) $r['account_name'];
    [$choice, $refused] = $pick > 0 ? ['ok', ''] : lost_choice($r);
    // names are free: the page of the profile tells which account it is about
    echo '<section class="card lost-state"><h2>' . site_icon('account') . ($pid > 0 ? '<a href="' . h(url(['s' => $sid, 'p' => 'player', 'id' => $pid])) . '">' . h($name) . '</a>' : h(t('lost_no_account')))
        . '</h2><p class="report-meta"><span>' . site_icon('server') . ' ' . h($server) . '</span><span>'
        . site_icon('clock') . ' ' . h(t('lost_reported', community_date((int) $r['created']))) . '</span></p>';
    $ends = community_date((int) $r['created'] + LOST_SILENT_DAYS * 86400);
    [$class, $text] = match ($state) {
        'open' => $choice === 'no' ? ['bad', t('lost_state_refused', $refused)] : ($told ? ['info', t('lost_state_waits', community_date((int) $r['details_at']))]
            : ['warn', t($pid > 0 ? 'lost_state_tell' : 'lost_state_pick', $ends)]),
        'giving' => ['info', t('lost_state_giving')],
        'returned' => ['ok', t(lost_account($sid, lost_own($r))['steam'] ?? false ? 'lost_state_returned_steam' : 'lost_state_returned')],
        'rejected' => ['bad', t('lost_state_rejected') . ((string) $r['answer'] !== '' ? ' ' . t('lost_state_answer', (string) $r['answer']) : '')],
        default => ['bad', t('lost_state_closed')],
    };
    echo '<p class="note ' . $class . '" role="status"' . ($state === 'giving' ? ' data-refresh-wait="15"' : '') . '>' . h($text) . '</p>';
    $choose = $state === 'open' && ($pid <= 0 || $choice === 'no' || get_int('pick') === 1);
    echo '<form method="post" class="lost-ways" action="' . h(url(['p' => 'stolen'])) . '">' . csrf_field()
        . ($state === 'open' && !$choose ? '<a class="btn small" href="' . h(url(['p' => 'stolen', 'pick' => 1])) . '">' . site_icon('account') . h(t('lost_pick_other')) . '</a>' : '')
        . '<button class="small" name="action" value="close">' . site_icon('undo') . h(t('lost_code_other')) . '</button></form></section>';
    if ($choose) lost_page_pick($r, $server);
    elseif ($state === 'open') lost_form($r, $sent ?: lost_details($r), $told);
}

// Which account is it? The search starts with the name typed after /stolen, or with the one the player had then
function lost_page_pick(array $r, string $server): void
{
    $typed = trim(get_str('q', 64));
    $find = $typed !== '' ? $typed : trim((string) ((int) $r['profile_id'] <= 0 && (string) $r['account_name'] !== '' ? $r['account_name'] : $r['nick']));
    $slow = !client_rate_ok('lost-find', 60, 600);
    $found = $slow ? [] : lost_candidates($r, $find);
    [$off, $pages, $page, $per] = paging(count($found), get_int('page', 1), LOST_FOUND);
    echo '<section class="card lost-pick" id="pick"><h2>' . site_icon('search') . h(t('lost_pick')) . '</h2><p class="dim">' . h(t('lost_pick_text')) . '</p>'
        . list_search('stolen', $find, t('lost_pick_name'), ['pick' => 1], 'pick', clear: $typed !== '');
    if (!$found) echo '<p class="note">' . h($slow ? t('lost_slow') : t('lost_pick_none', $server)) . '</p>';
    else {
        echo '<form method="post" action="' . h(url(['p' => 'stolen'])) . '">' . csrf_field() . '<input type="hidden" name="action" value="pick"><ul class="lost-found">';
        foreach (array_slice($found, $off, $per) as $a) {
            $facts = t('lost_pick_facts', fmt_date($a['seen'], false), fmt_hours($a['time'])) . ($a['kills'] > 0 ? ', ' . t('lost_pick_kills', fmt_num($a['kills'])) : '');
            echo '<li><span><a href="' . h(url(['s' => (int) $r['server_id'], 'p' => 'player', 'id' => $a['id']])) . '" target="_blank" rel="noopener"><strong>' . h($a['name']) . '</strong></a>'
                . ($a['was'] !== '' ? ' <span class="dim">' . h(t('lost_pick_was', $a['was'])) . '</span>' : '') . '<small>' . h($facts) . '</small></span>'
                . '<button class="small" name="id" value="' . $a['id'] . '" aria-label="' . h(t('lost_pick_mine') . ': ' . $a['name'] . ', ' . $facts) . '">' . site_icon('check') . h(t('lost_pick_mine')) . '</button></li>';
        }
        echo '</ul></form>' . pager($page, $pages, ['p' => 'stolen', 'pick' => 1, 'q' => $find], 'pick');
    }
    echo '<p class="dim small">' . h(t('lost_pick_steam')) . '</p></section>';
}

function lost_form(array $r, array $d, bool $told): void
{
    $field = static fn(string $k, string $kind = 'text'): string => '<label>' . h(t('lost_f_' . $k)) . '<input type="' . $kind . '" name="' . $k . '" maxlength="' . LOST_FIELDS[$k] . '" value="'
        . h((string) ($d[$k] ?? '')) . '" autocomplete="off"><small>' . h(t('lost_f_' . $k . '_hint')) . '</small></label>';
    echo '<form method="post" class="card report-form lost-form" action="' . h(url(['p' => 'stolen'])) . '">' . csrf_field() . '<input type="hidden" name="action" value="tell">'
        . '<h2>' . h(t($told ? 'lost_form_change' : 'lost_form')) . '</h2><p class="dim">' . h(t('lost_form_help')) . '</p>'
        . '<fieldset class="report-kinds"><legend>' . h(t('lost_why')) . '</legend>';
    foreach (LOST_WHY as $why) {
        echo '<label class="report-kind"><input type="radio" name="why" value="' . $why . '" required' . (($d['why'] ?? '') === $why ? ' checked' : '') . '><span><strong>' . h(t('lost_why_' . $why))
            . '</strong><small>' . h(t('lost_why_' . $why . '_hint')) . '</small></span></label>';
    }
    $year = (int) ($d['year'] ?? 0);
    $month = (int) ($d['month'] ?? 0);
    echo '</fieldset><div class="lost-fields"><div class="lost-since"><span id="lost-since">' . h(t('lost_f_since')) . '</span><span class="lost-pair"><select name="year" aria-labelledby="lost-since">'
        . '<option value="0">' . h(t('lost_f_since_none')) . '</option>';
    for ($y = (int) date('Y'); $y >= LOST_FIRST_YEAR; $y--) echo '<option' . ($y === $year ? ' selected' : '') . '>' . $y . '</option>';
    echo '</select><select name="month" aria-labelledby="lost-since"><option value="0">' . h(t('lost_f_month')) . '</option>';
    for ($m = 1; $m <= 12; $m++) echo '<option value="' . $m . '"' . ($m === $month ? ' selected' : '') . '>' . h(t('af_mon_full_' . $m)) . '</option>';
    echo '</select></span><small>' . h(t('lost_f_since_hint')) . '</small></div>'
        . '<label>' . h(t('lost_f_last')) . '<input type="date" name="last" max="' . date('Y-m-d') . '" value="' . h((string) ($d['last'] ?? '')) . '"><small>' . h(t('lost_f_last_hint')) . '</small></label>'
        . $field('place') . $field('isp') . $field('ips') . $field('nicks') . $field('friends') . $field('contact') . '</div>'
        . (($own = lost_own_older($r)) !== null ? '<label class="check lost-mine"><input type="checkbox" name="mine" value="1"' . ((int) ($d['mine'] ?? 0) === 1 ? ' checked' : '') . '><span>'
            . h(t('lost_mine_too', $own['name'], fmt_hours($own['time']))) . '</span></label>' : '')
        . '<p class="lost-net small">' . site_icon('server') . ' ' . h(t('lost_net', lost_net_text((string) $r['net']), lost_net_text(lost_net(client_network())))) . '</p>'
        . '<label class="report-reason"><span>' . h(t('lost_f_story')) . '</span><textarea required name="story" minlength="' . LOST_STORY_MIN . '" maxlength="' . LOST_STORY_MAX . '" rows="5" placeholder="'
        . h(t('lost_f_story_hint')) . '">' . h((string) ($d['story'] ?? '')) . '</textarea></label>'
        // a person does not see this field and leaves it empty
        . '<div class="hp-field" aria-hidden="true"><label>Leave empty <input type="text" name="hp_extra" tabindex="-1" autocomplete="off"></label></div>'
        . '<div class="report-foot"><small class="dim">' . site_icon('lock') . ' ' . h(t('lost_private')) . '</small><button class="primary">' . site_icon($told ? 'save' : 'flag') . h(t($told ? 'lost_send_change' : 'lost_send'))
        . '</button></div></form>';
}
