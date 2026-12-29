<?php
// ?p=stolen - an account of the game somebody else took over, or that its owner cannot open: how to get it back, the code
// the game gave (/stolen), then what only the owner can know (lib/account_reports.php). No sign-in: whoever lost the account has
// none. The code opens the report in this browser for two hours; the page shows what was decided too.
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
        } elseif ($action === 'tell') [$error, $sent] = lost_tell();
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

// the details sent: [why they were not taken, the fields to show again]
function lost_tell(): array
{
    $r = lost_current();
    if ($r === null) return [t('lost_code_again'), []];
    [$d, $why] = lost_details_post(time());
    if (!client_rate_ok('lost-tell', 10, 600)) return [t('lost_slow'), $d];
    if ($why !== '') return [t($why), $d];
    // a robot fills in the field nobody sees
    if (trim(post_str('hp_extra', 40)) === '' && !lost_details_save((int) $r['id'], $d, time())) return [t('lost_decided'), $d];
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
    $state = (string) $r['state'];
    $told = (int) $r['details_at'] > 0;
    $server = registered_servers()[(int) $r['server_id']]['name'] ?? '';
    echo '<section class="card lost-state"><h2>' . site_icon('account') . h((string) $r['account_name']) . '</h2><p class="report-meta"><span>' . site_icon('server') . ' ' . h($server) . '</span><span>'
        . site_icon('clock') . ' ' . h(t('lost_reported', community_date((int) $r['created']))) . '</span></p>';
    [$class, $text] = match ($state) {
        'open' => $told ? ['info', t('lost_state_waits', community_date((int) $r['details_at']))] : ['warn', t('lost_state_tell')],
        'giving' => ['info', t('lost_state_giving')],
        'returned' => ['ok', t('lost_state_returned')],
        'rejected' => ['bad', t('lost_state_rejected') . ((string) $r['answer'] !== '' ? ' ' . t('lost_state_answer', (string) $r['answer']) : '')],
        default => ['bad', t('lost_state_closed')],
    };
    echo '<p class="note ' . $class . '" role="status"' . ($state === 'giving' ? ' data-refresh-wait="15"' : '') . '>' . h($text) . '</p>';
    echo '<form method="post" action="' . h(url(['p' => 'stolen'])) . '">' . csrf_field() . '<button class="small" name="action" value="close">' . site_icon('undo') . h(t('lost_code_other')) . '</button></form></section>';
    if ($state === 'open') lost_form($r, $sent ?: lost_details($r), $told);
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
        . '<p class="lost-net small">' . site_icon('server') . ' ' . h(t('lost_net', lost_net_text((string) $r['net']), lost_net_text(lost_net(client_network())))) . '</p>'
        . '<label class="report-reason"><span>' . h(t('lost_f_story')) . '</span><textarea required name="story" minlength="' . LOST_STORY_MIN . '" maxlength="' . LOST_STORY_MAX . '" rows="5" placeholder="'
        . h(t('lost_f_story_hint')) . '">' . h((string) ($d['story'] ?? '')) . '</textarea></label>'
        // a person does not see this field and leaves it empty
        . '<div class="hp-field" aria-hidden="true"><label>Leave empty <input type="text" name="hp_extra" tabindex="-1" autocomplete="off"></label></div>'
        . '<div class="report-foot"><small class="dim">' . site_icon('lock') . ' ' . h(t('lost_private')) . '</small><button class="primary">' . site_icon($told ? 'save' : 'flag') . h(t($told ? 'lost_send_change' : 'lost_send'))
        . '</button></div></form>';
}
