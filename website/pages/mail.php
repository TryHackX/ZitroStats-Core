<?php
// The e-mails (lib/mail.php): a member's choices (the card of Account -> Notifications and e-mail posts here), the one-click way
// out of one kind of e-mails (the link and the List-Unsubscribe header of every notification e-mail), and
// Admin -> Mail: the state of the mail worker and of the queue, the settings, a test e-mail, the log.
declare(strict_types=1);

function page_mail(): void
{
    if (get_str('op', 10) === 'unsub') {
        mail_unsub_page();
        return;
    }
    if (get_str('op', 10) === 'verify') {
        mail_verify_page();
        return;
    }
    if (get_str('op', 10) === 'reset') {
        mail_reset_page();
        return;
    }
    if (get_str('op', 10) === 'move') {
        mail_move_page();
        return;
    }
    $back = url(['p' => 'account', 'tab' => 'notify']) . '#mail-prefs';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') redirect($back);
    $viewer = community_viewer();
    if ($viewer === null) redirect(url(['p' => 'account']));
    if (!csrf_ok()) {
        flash('bad', t('form_expired'));
        redirect($back);
    }
    if (!mail_ready() || !mail_prefs_ready()) {
        flash('bad', t('failed'));
        redirect($back);
    }
    // the kinds the site offers now come from the form; a kind the admin switched off keeps the member's choice
    $shown = mail_settings()['cats'];
    $posted = array_values(array_filter((array) ($_POST['cats'] ?? []), 'is_string'));
    $kept = array_diff(mail_prefs($viewer['owner'])['cats'], $shown);
    try {
        if (mail_prefs_save($viewer, array_merge($kept, array_intersect($posted, $shown)), post_str('account', 24), post_str('paused', 1) === '1')) {
            flash('ok', t('mail_pref_saved'));
        } else {
            flash('bad', t('mail_pref_account_gone'));
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: e-mail settings: ' . $e->getMessage());
        flash('bad', t('failed'));
    }
    redirect($back);
}

// The link of a notification e-mail: a person confirms with the button; a mail program (RFC 8058) posts
// List-Unsubscribe=One-Click with the same link, whose token is the proof
function mail_unsub_page(): void
{
    $owner = strtoupper(get_str('o', 64));
    $cat = get_str('c', 16);
    $token = get_str('t', 64);
    $valid = preg_match('/^[0-9A-F]{64}$/D', $owner) === 1 && in_array($cat, MAIL_CATEGORIES, true) && $token !== ''
        && mail_prefs_ready() && hash_equals(mail_unsub_token($owner, $cat), $token);
    $done = false;
    if ($valid && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $oneClick = ($_POST['List-Unsubscribe'] ?? '') === 'One-Click';
        if ($oneClick || csrf_ok()) {
            $p = mail_prefs($owner);
            q('UPDATE zs_web_mail_prefs SET cats = ?, updated = ? WHERE owner = UNHEX(?)', [implode(',', array_diff($p['cats'], [$cat])), time(), $owner]);
            if ($oneClick) {
                header('Content-Type: text/plain; charset=utf-8');
                header('Cache-Control: no-store');
                echo "OK\n";
                return;
            }
            $done = true;
        }
    }
    page_head(t('mail_unsub_title'));
    echo '<section class="card narrow"><h1>' . site_icon('messages') . h(t('mail_unsub_title')) . '</h1>';
    if (!$valid) {
        echo '<p class="note bad">' . h(t('mail_unsub_bad')) . '</p>';
    } elseif ($done) {
        echo '<p class="note ok">' . h(t('mail_unsub_done', t('mail_cat_' . $cat))) . '</p>'
            . '<p><a class="btn" href="' . h(url(['p' => 'account', 'tab' => 'notify']) . '#mail-prefs') . '">' . site_icon('settings') . h(t('mail_n_settings')) . '</a></p>';
    } else {
        echo '<form method="post" class="form" action="' . h(url(['p' => 'mail', 'op' => 'unsub', 'o' => $owner, 'c' => $cat, 't' => $token])) . '">' . csrf_field()
            . '<p>' . h(t('mail_unsub_q', t('mail_cat_' . $cat))) . '</p>'
            . '<button class="primary" type="submit">' . site_icon('check') . h(t('mail_unsub_btn')) . '</button></form>';
    }
    echo '</section>';
    page_foot();
}

// the button of a verification e-mail (lib/mail.php): the page names the account and the server and asks for a
// click (a program that opens the links of e-mails to look at them confirms nothing). The click hands the code to the
// game through the exchange of the map rotation (tools/map_rotation.py verifymail), which checks it as /verifyemail
// does; the page then waits for the game's answer (assets/app.js, data-verify-job; without the script a link to look
// again). The job stays in the visitor's session: only the visitor who sent it reads its answer.
function mail_verify_page(): void
{
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store');
    $sid = get_int('s');
    $account = get_int('a');
    $server = registered_servers()[$sid] ?? null;
    $job = get_str('job', 40);
    if ($job !== '') {
        mail_job_answer($sid, $account, $job);
        return;
    }
    $code = get_str('c', 64);
    $valid = $server !== null && $account > 0 && $account < 2147483647 && preg_match('/^[A-Za-z0-9]{4,64}$/D', $code) === 1;
    $dir = $valid ? rotation_dir($sid) : null;
    $refusal = null;
    if ($valid && $dir !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!csrf_ok()) $refusal = ['bad', t('form_expired')];
        elseif (!client_rate_ok('mailverify', 10, 600)) $refusal = ['bad', t('rate_limited')];
        else {
            try {
                $id = rotation_queue($dir, ['action' => 'verifymail', 'account' => $account, 'code' => $code, 'at' => time()]);
                mail_job_note($id, 'verify', $sid, $account, $code);
                redirect(url(['p' => 'mail', 'op' => 'verify', 's' => $sid, 'a' => $account, 'job' => $id]));
            } catch (Throwable $e) {
                error_log('ZitroStats website: e-mail verification: ' . $e->getMessage());
                $refusal = ['bad', t('failed')];
            }
        }
    }
    page_head(t('mv_title'));
    echo '<section class="card narrow"><h1>' . site_icon('messages') . h(t('mv_title')) . '</h1>';
    if (!$valid) {
        echo '<p class="note bad">' . h(t('mv_bad')) . '</p>';
    } elseif ($dir === null) {
        echo '<p class="note warn">' . h(t('mv_no_exchange', '/verifyemail ' . $code)) . '</p>';
    } else {
        if ($refusal !== null) echo '<p class="note ' . $refusal[0] . '" role="alert">' . h($refusal[1]) . '</p>';
        echo '<form method="post" class="form" action="' . h(url(['p' => 'mail', 'op' => 'verify', 's' => $sid, 'a' => $account, 'c' => $code])) . '">'
            . csrf_field() . '<p>' . h(t('mv_intro', $account, (string) $server['name'])) . '</p>'
            . '<button class="primary" type="submit">' . site_icon('check') . h(t('mv_button')) . '</button></form>';
    }
    echo '</section>';
    page_foot();
}

// The button of a reset e-mail (lib/mail.php): the page names the account and asks for the new password, twice. Its hash goes to
// the game with the code (lib/player_password.php), and the page waits for the answer as the one above does.
function mail_reset_page(): void
{
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    $sid = get_int('s');
    $account = get_int('a');
    $server = registered_servers()[$sid] ?? null;
    $job = get_str('job', 40);
    if ($job !== '') {
        mail_job_answer($sid, $account, $job);
        return;
    }
    $code = get_str('c', 64);
    $valid = $server !== null && $account > 0 && $account < 2147483647 && preg_match('/^[A-Za-z0-9]{4,64}$/D', $code) === 1;
    $dir = $valid ? rotation_dir($sid) : null;
    $who = $dir !== null ? player_password_candidate($sid, '#' . $account) : null;
    $refusal = '';
    if ($dir !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $pass = player_password_field('pass_new');
        if (!csrf_ok()) $refusal = t('form_expired');
        elseif (($refusal = player_new_password_bad($pass, player_password_field('pass_again'), (string) ($who['name'] ?? ''))) !== '') http_response_code(422);
        elseif (!client_rate_ok('newpass', 10, 600)) $refusal = t('rate_limited');
        else {
            try {
                $id = rotation_queue($dir, player_new_password_job($account, ['code' => $code], $pass, (int) ($who['iterations'] ?? 0)));
                mail_job_note($id, 'reset', $sid, $account, $code);
                redirect(url(['p' => 'mail', 'op' => 'reset', 's' => $sid, 'a' => $account, 'job' => $id]));
            } catch (Throwable $e) {
                error_log('ZitroStats website: a new password: ' . $e->getMessage());
                $refusal = t('failed');
            }
        }
    }
    page_head(t('np_title'));
    echo '<section class="card narrow"><h1>' . site_icon('unlock') . h(t('np_title')) . '</h1>';
    if (!$valid) {
        echo '<p class="note bad">' . h(t('mv_bad')) . '</p>';
    } elseif ($dir === null) {
        echo '<p class="note warn">' . h(t('np_no_exchange', t('mail_reset_command', $code))) . '</p>';
    } else {
        if ($refusal !== '') echo '<p class="note bad" role="alert">' . h($refusal) . '</p>';
        echo '<form method="post" class="form" action="' . h(url(['p' => 'mail', 'op' => 'reset', 's' => $sid, 'a' => $account, 'c' => $code])) . '">' . csrf_field()
            . '<p>' . h(t('np_intro', $account, (string) ($who['name'] ?? ''), (string) $server['name'])) . '</p>' . player_new_password_fields()
            . '<button class="primary" type="submit">' . site_icon('save') . h(t('np_button')) . '</button></form>';
    }
    echo '</section>';
    page_foot();
}

// The button of the e-mail about the move of an account without Steam into a Steam profile (lib/profile_links.php profile_move):
// the page says what goes where and asks for a click, then the game joins the two
function mail_move_page(): void
{
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    // the time of its end has ten digits, one more than get_int takes
    $link = ['s' => get_int('s'), 'f' => get_int('f'), 'i' => get_int('i'), 'e' => (int) get_str('e', 12), 'k' => get_int('k'), 't' => get_str('t', 64)];
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $expired = $post && !csrf_ok();
    $info = null;
    $status = profile_move_confirm($link['s'], $link['f'], $link['i'], $link['e'], $link['k'] === 1, $link['t'], $post && !$expired, $info);
    if ($status === 'bad') http_response_code(410);
    page_head(t('mm_title'));
    echo '<section class="card narrow"><h1>' . site_icon('link') . h(t('mm_title')) . '</h1>';
    if ($expired) echo '<p class="note bad" role="alert">' . h(t('form_expired')) . '</p>';
    if ($status === 'sent') {
        echo '<p class="note ok" role="status">' . h(t('mm_done', $info['from_name'], $info['from'], $info['into_name'], $info['into'])) . '</p>';
    } elseif ($status !== 'ok') {
        echo '<p class="note ' . ($status === 'op_busy' ? 'warn' : 'bad') . '" role="alert">'
            . h(t(match ($status) { 'reported' => 'acc_move_reported', 'op_busy' => 'acc_move_busy', default => 'mm_bad' })) . '</p>';
    } else {
        echo '<form method="post" class="form" action="' . h(url(['p' => 'mail', 'op' => 'move'] + $link)) . '">' . csrf_field()
            . '<p>' . h(t('mm_q', $info['from'], $info['from_name'], $info['server'], $info['into_name'], $info['into'])) . '</p>'
            . '<button class="primary" type="submit">' . site_icon('link') . h(t('mm_button')) . '</button></form>';
    }
    echo '</section>';
    page_foot();
}


// [kind of the note, text] for the word the game answered to $op; $typed: the command that does the same in the game
function mail_job_words(string $op, string $word, string $typed): array
{
    if ($op === 'verify') return match ($word) {
        'verified' => ['ok', t('mv_verified')],
        'wrong' => ['bad', t('mv_wrong')],
        'expired' => ['bad', t('mv_expired')],
        'none' => ['warn', t('mv_none')],
        'unknown' => ['bad', t('mv_unknown')],
        'locked' => ['bad', t('mv_locked', $typed)],
        'timeout' => ['warn', t('mv_timeout', $typed)],
        default => ['warn', t('mv_busy', $typed)],
    };
    if (preg_match('/^length ([0-9]{1,2}) ([0-9]{1,2})$/D', $word, $m)) return ['bad', t('np_length', (int) $m[1], (int) $m[2])];
    return match ($word) {
        'changed' => ['ok', t($op === 'pass' ? 'np_changed_here' : 'np_changed')],
        'wrong' => ['bad', t($op === 'pass' ? 'acc_pass_wrong' : 'mv_wrong')],
        'expired' => ['bad', t('np_expired')],
        'none' => ['warn', t('np_none')],
        'unknown' => ['bad', t('mv_unknown')],
        'locked' => ['bad', t('np_locked', $typed)],
        'timeout' => ['warn', t('np_timeout', $typed)],
        default => ['warn', t('np_busy', $typed)],
    };
}

// the game's answer to the job $job of this session: JSON for the script, else the page with it (or still waiting)
function mail_job_answer(int $sid, int $account, string $job): void
{
    $json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    $mine = is_array($_SESSION['zs_mail_verify'] ?? null) ? $_SESSION['zs_mail_verify'] : [];
    $entry = preg_match('/^[a-f0-9]{32}$/D', $job) === 1 && is_array($mine[$job] ?? null) ? $mine[$job] : null;
    $op = (string) ($entry['op'] ?? (get_str('op', 10) === 'reset' ? 'reset' : 'verify'));
    $code = (string) ($entry['c'] ?? '');
    $typed = $op === 'verify' ? '/verifyemail ' . $code : ($op === 'pass' ? t('acc_pass_command') : t('mail_reset_command', $code));
    $dir = $entry !== null && (int) $entry['s'] === $sid && (int) $entry['a'] === $account ? rotation_dir($sid) : null;
    $answer = null;
    if ($json && !client_rate_ok('mailverify-poll', 200, 300)) $answer = ['warn', t('rate_limited')];
    elseif ($dir === null) $answer = ['warn', t('mv_gone')];
    else {
        $state = rotation_job_state($dir, $job);
        if ($state['status'] === 'ok') {
            $answer = mail_job_words($op, (string) ($state['message'] ?? ''), $typed);
            // the sign-in here was made with the old password
            if ($op === 'pass' && ($state['message'] ?? '') === 'changed') player_set_session(null);
        } elseif ($state['status'] === 'error') {
            $answer = ['bad', t('mv_bad')];
        } elseif ($state['status'] === 'gone') {
            $answer = ['warn', t('mv_gone')];
        } elseif (time() - (int) $entry['t'] > 120) {
            // the worker of the exchange is not running: the job was never taken
            $answer = mail_job_words($op, 'timeout', $typed);
        }
        // an answer read is the end of the job for this session (the code is not kept longer)
        if ($answer !== null) {
            unset($mine[$job]);
            $_SESSION['zs_mail_verify'] = $mine;
        }
    }
    $title = t($op === 'verify' ? 'mv_title' : 'np_title');
    if ($json) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($answer === null ? ['state' => 'waiting'] : ['state' => 'done', 'kind' => $answer[0], 'text' => $answer[1]],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }
    page_head($title);
    echo '<section class="card narrow"><h1>' . site_icon($op === 'verify' ? 'messages' : 'unlock') . h($title) . '</h1>';
    if ($answer !== null) {
        echo '<p class="note ' . $answer[0] . '" role="status">' . h($answer[1]) . '</p>';
    } else {
        $here = url(['p' => 'mail', 'op' => $op === 'verify' ? 'verify' : 'reset', 's' => $sid, 'a' => $account, 'job' => $job]);
        echo '<p class="note info" role="status" data-verify-job data-url="' . h($here) . '" data-late="' . h(mail_job_words($op, 'timeout', $typed)[1]) . '">'
            . h(t($op === 'verify' ? 'mv_wait' : 'np_wait')) . '</p><noscript><p class="dim">' . h(t($op === 'verify' ? 'mv_noscript' : 'np_noscript')) . '</p><p><a class="btn" href="' . h($here) . '">'
            . site_icon('reset') . h(t('mv_check_again')) . '</a></p></noscript>';
    }
    echo '</section>';
    page_foot();
}

// The card of Account -> Notifications and e-mail: where the e-mails go and which kinds
function mail_privacy_card(array $viewer): string
{
    if (!mail_ready() || !mail_prefs_ready()) return '';
    $s = mail_settings();
    $html = '<section class="card" id="mail-prefs"><h2>' . site_icon('messages') . h(t('mail_pref_title')) . '</h2>';
    if (!$s['enabled'] || !$s['cats']) return $html . '<p class="dim">' . h(t('mail_pref_site_off')) . '</p></section>';
    $html .= '<p>' . h(t('mail_pref_intro')) . '</p>';
    $mine = mail_member_addresses($viewer);
    $p = mail_prefs($viewer['owner']);
    $chosen = $p['server_id'] . ':' . $p['profile_id'];
    // the account chosen has no address any more (its address or the account itself is gone): no e-mail leaves
    if ((int) $p['server_id'] > 0 && $p['cats'] && !$p['paused'] && !isset($mine[$chosen])) {
        $html .= '<p class="note warn">' . h(t($mine ? 'mail_pref_lost' : 'mail_pref_lost_none')) . '</p>';
    }
    if (!$mine) {
        return $html . '<p class="note info mail-note">' . site_icon('question') . '<span>' . h(t('mail_pref_none')) . '</span></p>'
            . '<p class="dim small">' . h(t('mail_pref_security')) . '</p></section>';
    }
    if (!isset($mine[$chosen])) $chosen = (string) array_key_first($mine);
    $html .= '<form method="post" class="form privacy-form" action="' . h(url(['p' => 'mail'])) . '">' . csrf_field()
        . '<div class="limit-grid"><label>' . h(t('mail_pref_to')) . '<select name="account">';
    foreach ($mine as $k => [$sid, $pid, $server, $name, $masked]) {
        $html .= '<option value="' . h((string) $k) . '"' . ((string) $k === $chosen ? ' selected' : '') . '>'
            . h(t('mail_pref_account', $server, $pid, $name, $masked)) . '</option>';
    }
    $html .= '</select></label></div><fieldset class="privacy-parts"><legend>' . h(t('mail_pref_kinds')) . '</legend><div class="privacy-part-grid">';
    foreach ($s['cats'] as $cat) {
        $html .= '<label class="check"><input type="checkbox" name="cats[]" value="' . h($cat) . '"' . (in_array($cat, $p['cats'], true) ? ' checked' : '') . '> '
            . '<span><strong>' . h(t('mail_cat_' . $cat)) . '</strong><small>' . h(t('mail_cat_' . $cat . '_help')) . '</small></span></label>';
    }
    $html .= '</div></fieldset><label class="check switch"><input type="checkbox" name="paused" value="1"' . ($p['paused'] ? ' checked' : '') . '> '
        . h(t('mail_pref_paused')) . '</label>'
        . '<p class="dim small">' . h(t('mail_pref_limits', $s['member_day'], $s['gap_minutes'])) . '</p>'
        . '<p class="dim small">' . h(t('mail_pref_security')) . '</p>'
        . '<button class="primary" type="submit">' . site_icon('save') . h(t('mail_pref_save')) . '</button></form></section>';
    return $html;
}

function mail_ago(int $seconds): string
{
    $seconds = max(0, $seconds);
    if ($seconds < 90) return $seconds . ' s';
    if ($seconds < 90 * 60) return intdiv($seconds, 60) . ' min';
    if ($seconds < 36 * 3600) return intdiv($seconds, 3600) . ' h';
    return intdiv($seconds, 86400) . ' d';
}

// ---------------- Admin -> Mail ----------------

function admin_mail(): void
{
    $target = ['p' => 'admin', 'a' => 'mail'];
    $typed = null;      // the settings of a form that was refused: they stay in its fields
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = post_str('action', 8);
        if (!csrf_ok()) {
            flash('bad', t('form_expired'));
            redirect(url($target));
        }
        try {
            if ($action === 'save') {
                $cats = array_values(array_filter((array) ($_POST['cats'] ?? []), 'is_string'));
                $typed = ['enabled' => post_str('enabled', 1) === '1', 'transport' => post_str('transport', 8), 'from_address' => post_str('from_address', 190),
                    'from_name' => post_str('from_name', 120), 'reply_to' => post_str('reply_to', 190), 'lang' => post_str('lang', 2),
                    'site_url' => post_str('site_url', 200), 'smtp_host' => post_str('smtp_host', 253), 'smtp_port' => post_str('smtp_port', 5),
                    'smtp_secure' => post_str('smtp_secure', 4), 'smtp_user' => post_str('smtp_user', 190), 'cats' => $cats,
                    'member_day' => post_str('member_day', 4), 'gap_minutes' => post_str('gap_minutes', 5), 'keep_days' => post_str('keep_days', 4)];
                // where the codes of the game go: the password again, as for the protection of the logins
                if (($why = admin_reauth(true)) !== '') throw new InvalidArgumentException($why);
                mail_save($typed);
                $typed = null;
                flash('ok', t('mail_adm_saved'));
            } elseif ($action === 'test') {
                $to = trim(post_str('to', 190));
                if (!mail_address_ok($to)) throw new InvalidArgumentException(t('mail_adm_test_bad'));
                mail_enqueue('test', $to, ['by' => admin_name()], null, lang());
                mail_admin_run();
            } elseif ($action === 'run') {
                mail_admin_run();
            } else {
                flash('bad', t('adm_bad_action'));
            }
        } catch (InvalidArgumentException $e) {
            flash('bad', $e->getMessage());
        } catch (Throwable $e) {
            error_log('ZitroStats website: Admin -> Mail: ' . $e->getMessage());
            flash('bad', t('failed'));
        }
        if ($typed === null) redirect(url($target) . ($action === 'save' ? '#mail-settings' : ''));
    }
    page_head(t('mail_admin_title'), 'admin');
    admin_tabs('mail');
    echo '<h1>' . site_icon('messages') . ' ' . h(t('mail_admin_title')) . '</h1><p class="dim">' . h(t('mail_adm_help')) . '</p>';
    if (!mail_ready()) {
        echo '<p class="note warn mail-note">' . site_icon('warn') . '<span>' . h(t('mail_adm_tables')) . '</span></p>';
        mail_admin_how();
        page_foot();
        return;
    }
    $s = mail_settings();
    // the state: the worker's last pass, the queue of the last day
    $seen = mail_worker_seen();
    $at = (int) ($seen['at'] ?? 0);
    $since = time() - $at;
    if ($at === 0) $state = ['warn', t('mail_adm_worker_never')];
    elseif ($since <= 180) $state = ['ok', t('mail_adm_worker_ok', mail_ago($since))];
    else $state = ['warn', t('mail_adm_worker_late', mail_ago($since))];
    $day = time() - 86400;
    $c = row('SELECT SUM(state = ?) AS w, SUM(state = ? AND sent > ?) AS s, SUM(state = ? AND sent > ?) AS f, SUM(state = ? AND sent > ?) AS k FROM zs_web_mail',
        [MAIL_WAIT, MAIL_SENT, $day, MAIL_FAILED, $day, MAIL_SKIPPED, $day]) ?? [];
    $tiles = [t('mail_adm_waiting') => fmt_num((int) ($c['w'] ?? 0)), t('mail_adm_sent') => fmt_num((int) ($c['s'] ?? 0)),
        t('mail_adm_failed') => fmt_num((int) ($c['f'] ?? 0)), t('mail_adm_skipped') => fmt_num((int) ($c['k'] ?? 0))];
    if (mail_prefs_ready()) {
        $tiles[t('mail_adm_members')] = fmt_num((int) val("SELECT COUNT(*) FROM zs_web_mail_prefs WHERE cats <> '' AND paused = 0"));
        $tiles[t('mail_adm_contacts')] = fmt_num((int) val('SELECT COUNT(*) FROM zs_mail_contacts'));
    }
    // what is missing for sending at all (the sender) and for the notifications (the address of the site)
    $missing = '';
    if (!mail_address_ok(mail_from())) $missing .= '<p class="note warn mail-note">' . site_icon('warn') . '<span>' . h(t('mail_adm_no_from')) . '</span></p>';
    if (mail_site_url() === '') $missing .= '<p class="note warn mail-note">' . site_icon('warn') . '<span>' . h(t('mail_adm_no_site')) . '</span></p>';
    if ($s['transport'] === 'smtp' && $s['smtp_host'] === '') $missing .= '<p class="note warn mail-note">' . site_icon('warn') . '<span>' . h(t('mail_adm_no_host')) . '</span></p>';
    echo '<section class="card"><h2>' . site_icon('clock') . ' ' . h(t('mail_adm_status')) . '</h2>'
        . '<p class="note mail-note ' . $state[0] . '">' . site_icon($state[0] === 'ok' ? 'check' : 'warn') . '<span>' . h($state[1]) . '</span></p>' . $missing
        . stat_tiles($tiles)
        . '<form method="post" class="form inline-form" action="' . h(url($target)) . '">' . csrf_field() . '<input type="hidden" name="action" value="run">'
        . '<button type="submit" class="btn">' . site_icon('send') . h(t('mail_adm_run')) . '</button></form></section>';
    mail_admin_settings($s, $target, $typed);
    // a test e-mail
    echo '<section class="card"><h2>' . site_icon('send') . ' ' . h(t('mail_adm_test')) . '</h2><p class="dim">' . h(t('mail_adm_test_help')) . '</p>'
        . '<form method="post" class="form mail-test-form" action="' . h(url($target)) . '">' . csrf_field() . '<input type="hidden" name="action" value="test">'
        . '<label>' . h(t('mail_adm_test_to')) . '<input type="email" name="to" required maxlength="190" autocomplete="email" placeholder="' . h(t('mail_adm_test_ph')) . '"></label>'
        . '<button type="submit" class="btn">' . site_icon('send') . h(t('mail_adm_test_btn')) . '</button></form></section>';
    mail_admin_log();
    mail_admin_how();
    page_foot();
}

// the waiting e-mails now (the button, a test e-mail), unless the worker sends them right now
function mail_admin_run(): void
{
    if (!mail_worker_lock()) {
        flash('info', t('mail_adm_run_busy'));
        return;
    }
    try {
        @set_time_limit(120);
        // no heartbeat: the state above tells whether the worker itself runs
        $n = mail_worker_pass(50);
        flash($n['failed'] > 0 || $n['retry'] > 0 ? 'warn' : 'ok', t('mail_adm_run_done', $n['sent'], $n['failed'], $n['skipped'], $n['retry']));
    } finally {
        mail_worker_unlock();
    }
}

// $typed: the values of a form that was refused, shown again as they were typed
function mail_admin_settings(array $s, array $target, ?array $typed): void
{
    if ($typed !== null) $s = array_intersect_key($typed, array_flip(['from_address', 'reply_to', 'site_url', 'smtp_host'])) + mail_clean($typed);
    $siteUrl = mail_site_url_auto();
    $fromDefault = mail_from_default($s['site_url'] !== '' ? $s['site_url'] : $siteUrl);
    if ($fromDefault === '') $fromDefault = '-';
    $opt = static fn(string $v, string $cur, string $label): string => '<option value="' . h($v) . '"' . ($v === $cur ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '<section class="card settings-card" id="mail-settings"><h2>' . site_icon('settings') . ' ' . h(t('mail_adm_settings')) . '</h2>'
        . '<form method="post" class="form settings-form" action="' . h(url($target)) . '"' . ($typed !== null ? ' data-unsaved' : '') . '>' . csrf_field() . '<input type="hidden" name="action" value="save">'
        . '<label class="check switch"><input type="checkbox" name="enabled" value="1"' . ($s['enabled'] ? ' checked' : '') . '> ' . h(t('mail_adm_enabled')) . '</label>'
        . '<div class="limit-grid roomy">'
        . '<label>' . h(t('mail_adm_from')) . '<input type="email" name="from_address" maxlength="190" value="' . h($s['from_address']) . '" placeholder="' . h($fromDefault) . '"><small>' . h(t('mail_adm_from_help', $fromDefault)) . '</small></label>'
        . '<label>' . h(t('mail_adm_from_name')) . '<input name="from_name" maxlength="60" value="' . h($s['from_name']) . '" placeholder="' . h((string) cfg('title', 'ZitroStats')) . '"></label>'
        . '<label>' . h(t('mail_adm_reply')) . '<input type="email" name="reply_to" maxlength="190" value="' . h($s['reply_to']) . '"></label>'
        . '<label>' . h(t('mail_adm_lang')) . '<select name="lang">' . $opt('', $s['lang'], t('mail_adm_lang_site', (string) cfg('language', 'en')))
        . $opt('pl', $s['lang'], 'Polski') . $opt('en', $s['lang'], 'English') . '</select></label>'
        . '<label>' . h(t('mail_adm_site_url')) . '<input type="url" name="site_url" maxlength="200" value="' . h($s['site_url']) . '" placeholder="' . h($siteUrl) . '"><small>' . h(t('mail_adm_site_url_help', $siteUrl !== '' ? $siteUrl : '-')) . '</small></label>'
        . '</div><fieldset class="privacy-parts"><legend>' . h(t('mail_adm_transport')) . '</legend><div class="limit-grid">'
        . '<label>' . h(t('mail_adm_transport_how')) . '<select name="transport">' . $opt('mail', $s['transport'], t('mail_adm_t_mail')) . $opt('smtp', $s['transport'], t('mail_adm_t_smtp')) . '</select></label>'
        . '<label>' . h(t('mail_adm_smtp_host')) . '<input name="smtp_host" maxlength="253" value="' . h($s['smtp_host']) . '" placeholder="127.0.0.1"></label>'
        . '<label>' . h(t('mail_adm_smtp_port')) . '<input type="number" name="smtp_port" min="1" max="65535" value="' . (int) $s['smtp_port'] . '"></label>'
        . '<label>' . h(t('mail_adm_smtp_secure')) . '<select name="smtp_secure">' . $opt('tls', $s['smtp_secure'], t('mail_adm_sec_tls'))
        . $opt('ssl', $s['smtp_secure'], t('mail_adm_sec_ssl')) . $opt('none', $s['smtp_secure'], t('mail_adm_sec_none')) . '</select></label>'
        . '<label>' . h(t('mail_adm_smtp_user')) . '<input name="smtp_user" maxlength="190" value="' . h($s['smtp_user']) . '" autocomplete="off"></label>'
        . '</div><p class="dim small">' . h(t(mail_smtp_pass() !== '' ? 'mail_adm_smtp_pass_set' : 'mail_adm_smtp_pass_none')) . '</p></fieldset>'
        . '<fieldset class="privacy-parts"><legend>' . h(t('mail_adm_cats')) . '</legend><p class="dim small">' . h(t('mail_adm_cats_help')) . '</p><div class="privacy-part-grid">';
    foreach (MAIL_CATEGORIES as $cat) {
        echo '<label class="check"><input type="checkbox" name="cats[]" value="' . h($cat) . '"' . (in_array($cat, $s['cats'], true) ? ' checked' : '') . '> '
            . '<span><strong>' . h(t('mail_cat_' . $cat)) . '</strong><small>' . h(t('mail_cat_' . $cat . '_help')) . '</small></span></label>';
    }
    echo '</div></fieldset><div class="limit-grid">'
        . '<label>' . h(t('mail_adm_member_day')) . '<input type="number" name="member_day" min="1" max="200" value="' . (int) $s['member_day'] . '"></label>'
        . '<label>' . h(t('mail_adm_gap')) . '<input type="number" name="gap_minutes" min="0" max="1440" value="' . (int) $s['gap_minutes'] . '"></label>'
        . '<label>' . h(t('mail_adm_keep')) . '<input type="number" name="keep_days" min="1" max="365" value="' . (int) $s['keep_days'] . '"></label>'
        . '</div>' . admin_reauth_guard(true, 'save')
        . '<button type="submit" class="primary" name="go" value="save">' . site_icon('save') . h(t('mail_adm_save')) . '</button></form></section>';
}

function mail_admin_log(): void
{
    $rows = rows('SELECT id, created, server_id, source, kind, recipient, state, tries, sent, error FROM zs_web_mail ORDER BY id DESC LIMIT 50');
    echo '<section class="card"><h2>' . site_icon('history') . ' ' . h(t('mail_adm_log')) . '</h2>';
    if (!$rows) {
        echo '<p class="dim">' . h(t('mail_adm_log_empty')) . '</p></section>';
        return;
    }
    $badge = [MAIL_WAIT => 'info', MAIL_SENDING => 'info', MAIL_SENT => 'ok', MAIL_FAILED => 'bad', MAIL_SKIPPED => 'warn'];
    echo '<div class="scroll"><table class="list"><thead><tr><th>' . h(t('mail_adm_col_when')) . '</th><th>' . h(t('mail_adm_col_from')) . '</th><th>'
        . h(t('mail_adm_col_kind')) . '</th><th>' . h(t('mail_adm_col_to')) . '</th><th>' . h(t('mail_adm_col_state')) . '</th><th>' . h(t('mail_adm_col_note')) . '</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $state = (int) $r['state'];
        $to = in_array($state, [MAIL_WAIT, MAIL_SENDING], true) ? mail_mask((string) $r['recipient']) : (string) $r['recipient'];
        $from = $r['source'] === 'game' ? (string) (registered_servers()[(int) $r['server_id']]['name'] ?? '#' . (int) $r['server_id']) : t('mail_adm_from_site');
        $note = trim((string) $r['error']);
        if ((int) $r['tries'] > 1) $note = trim(t('mail_adm_tries', (int) $r['tries']) . ' ' . $note);
        echo '<tr><td class="nowrap">' . h(date('Y-m-d H:i:s', (int) $r['created'])) . '</td><td>' . h($from) . '</td><td>' . h(mail_kind_label((string) $r['kind']))
            . '</td><td>' . h($to) . '</td><td><span class="badge ' . ($badge[$state] ?? 'info') . '">' . h(t('mail_state_' . $state)) . '</span></td><td class="dim small">'
            . h($note) . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}

function mail_admin_how(): void
{
    echo '<section class="card"><h2>' . site_icon('question') . ' ' . h(t('mail_adm_how')) . '</h2><ul class="dim small">'
        . '<li>' . h(t('mail_adm_how_linux')) . '</li><li>' . h(t('mail_adm_how_task')) . '</li><li>' . h(t('mail_adm_how_game')) . '</li></ul></section>';
}
