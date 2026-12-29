<?php
// Admin → Server data (p=admin&a=data). The statistics of a server reset (a player, every player, the
// server, the accounts nobody plays, every map), its seasons put in order and its backups written and restored.
// Each operation is a row of zs_climb_decisions (run_id 0) the library of the game server takes at its next pass
// of the copy ([MySQL] MirrorIntervalSeconds, the row becomes 'running' first): it answers "ok: ..." when it
// accepts the operation and writes a backup, then "done: ..." or "failed: ..." once it ran - or "refused: ..."
// at once. A row the game took but never answered (it stopped meanwhile) gets "unknown: ..." at its next start
// and is not applied again. The backups come from the library (zs_server.backups), the seasons from the record of
// the server (zs_server.data). The admin confirms what cannot be undone by a click with the password of the panel
// again, and what works on the whole server with its name as well.
declare(strict_types=1);

// the operations of this page; with the reset of one map (lib/map_reset.php, from the map's page) the rows of the list
const SERVER_OPS = ['mapsreset', 'playerreset', 'playersreset', 'serverreset', 'removeolder', 'backupnow', 'restore',
    'seasonfix', 'seasondel', 'seasonend', 'merge'];
// a decision about a lost account (lib/account_reports.php): the game answers at once, it holds no other operation back
const SERVER_OP_ACCOUNTS = ['accountback', 'accountkeep'];
const SERVER_OP_ACTIONS = ['mapreset', 'mapsreset', 'playerreset', 'playersreset', 'serverreset', 'removeolder', 'backupnow',
    'restore', 'seasonfix', 'seasondel', 'seasonend', 'merge', ...SERVER_OP_ACCOUNTS];
// the ones that work on the whole server: its name typed
const SERVER_OP_NAMED = ['mapsreset', 'playersreset', 'serverreset', 'removeolder', 'restore', 'seasonfix', 'seasonend'];
// the ones confirmed with the password of the panel again
const SERVER_OP_PASSWORD = ['mapsreset', 'playersreset', 'serverreset', 'removeolder', 'restore', 'seasonfix', 'seasondel', 'seasonend', 'merge'];
const SERVER_OP_LATE = 600;     // no answer after 10 minutes: the server is off or runs an older library
const SERVER_OP_STUCK = 900;    // taken or accepted, and no end after 15 minutes: the game stopped meanwhile
const SERVER_OP_EXPIRE = 3600;  // a row not taken within an hour expires: the library refuses it then, it holds nothing back
const SERVER_OP_DAYS = [30, 60, 90, 180, 365, 730];
const DATA_TABS = ['resets' => 'wipe', 'seasons' => 'seasons', 'backups' => 'box'];

function server_ops_ready(): bool
{
    return map_reset_ready();
}

function server_backups_ready(): bool
{
    return has_table('zs_server') && has_column('zs_server', 'backups');
}

// seconds since a date of the database (none: a very long time)
function server_op_age($at): int
{
    $t = ($at === null || $at === '') ? false : strtotime((string) $at);
    return $t === false ? PHP_INT_MAX : time() - $t;
}

// the ages of a row by the clock of the database, for the queries of the rows (age_sent, age_done): PHP may count
// its time in another time zone than the dates of the database
function server_op_ages_sql(string $alias = ''): string
{
    $p = $alias === '' ? '' : $alias . '.';
    return "TIMESTAMPDIFF(SECOND, {$p}created_at, NOW()) AS age_sent, TIMESTAMPDIFF(SECOND, {$p}applied_at, NOW()) AS age_done";
}

// seconds since the row was sent ('created_at') or answered ('applied_at'); a row read without the ages counts by
// the clock of PHP
function server_op_since(array $d, string $col): int
{
    $age = $d[$col === 'applied_at' ? 'age_done' : 'age_sent'] ?? null;
    return $age !== null && $age !== '' ? (int) $age : server_op_age($d[$col] ?? null);
}

// The state of an operation in the words of the page: class (ok, info, warn, bad), state (a badge), text, detail
// (what the server said), open (the server has not finished it: a new operation waits, the page refreshes itself),
// short (the words beside the badge: the time when the badge says it all, else the text).
function admin_op_answer(array $d): array
{
    $answer = fn(string $class, string $state, string $text, string $detail, bool $open, string $short = '') =>
        ['class' => $class, 'state' => $state, 'text' => $text, 'detail' => $detail, 'open' => $open, 'short' => $short !== '' ? $short : $text];
    $res = (string) ($d['result'] ?? '');
    if ($d['applied_at'] === null) {
        $age = server_op_since($d, 'created_at');
        $sent = fmt_date($d['created_at']);
        if ($res === 'running') {
            return $age > SERVER_OP_STUCK ? $answer('warn', 'unknown', t('op_stuck', $sent), '', false)
                : $answer('info', 'waiting', t('op_running', $sent), '', true);
        }
        // not taken within the hour: the library refuses it when it comes back, nothing waits for it
        if ($age > SERVER_OP_EXPIRE) return $answer('warn', 'expired', t('op_expired', $sent), '', false);
        return $answer('info', 'waiting', t($age > SERVER_OP_LATE ? 'op_late' : 'op_waiting', $sent), '', true);
    }
    $at = fmt_date($d['applied_at']);
    $kind = strtolower(trim((string) strstr($res, ':', true)));
    $detail = trim((string) preg_replace('/^[a-z]+:\s*/i', '', $res));
    switch ($kind) {
        case 'ok':
            // the library says "ok" when it takes the operation, then "done" or "failed"; one of 7.4.0 only "ok" (the resets
            // of maps): an "ok" of another operation that never ended means the game stopped meanwhile.
            // Only "done" says that it ran; a reset of maps without it is unknown too (in its own words: the
            // game may have stopped, or its library is older)
            if (server_op_since($d, 'applied_at') <= SERVER_OP_STUCK) return $answer('info', 'waiting', t('op_accepted', $at), $detail, true);
            return $answer('warn', 'unknown', t(in_array($d['action'] ?? '', ['mapreset', 'mapsreset'], true) ? 'op_accepted_old' : 'op_stuck', $at), $detail, false);
        case 'done':
            return $answer('ok', 'done', t('op_done', $at), $detail, false, $at);
        case 'failed':
            return $answer('bad', 'failed', t('op_failed', $at), $detail, false, $at);
        case 'unknown':
            return $answer('warn', 'unknown', t('op_unknown', $at), '', false);
    }
    if ($kind === 'refused' && str_starts_with($detail, 'expired')) {
        return $answer('warn', 'expired', t('op_expired', fmt_date($d['created_at'])), '', false);
    }
    return $answer('bad', 'refused', t('op_refused', $at), server_op_why($kind === 'refused' ? $detail : $res), false, $at);
}

// the badge of a state and the words beside it (admin_op_answer)
function admin_op_badge(array $a): string
{
    return '<span class="badge ' . h($a['class']) . '">' . h(t('op_state_' . $a['state'])) . '</span> <span class="small">' . h($a['short']) . '</span>';
}

// a refusal of the library in the words of the page (the library answers in English)
function server_op_why(string $detail): string
{
    return match (true) {
        str_contains($detail, 'read-only') => t('op_why_readonly'),
        str_contains($detail, 'another operation'), str_contains($detail, 'save is in progress') => t('op_why_busy'),
        str_contains($detail, 'mysql-shared') => t('op_why_shared'),
        str_starts_with($detail, 'no account') => t('op_why_noaccount'),
        str_starts_with($detail, 'no backup') => t('op_why_nobackup'),
        str_contains($detail, 'another store format') => t('op_why_format'),
        str_contains($detail, 'nothing to change') => t('op_why_nothing'),
        str_contains($detail, '[Seasons] Enabled = 0') => t('op_why_seasons_off'),
        str_contains($detail, 'no season is running') => t('op_why_noseason'),
        str_contains($detail, 'not the archive the website showed'), str_starts_with($detail, 'no archived season'),
            str_contains($detail, 'is not the running season') => t('op_why_season_gone'),
        str_contains($detail, 'no statistics of map') => t('op_why_nomap'),
        str_contains($detail, '[Climb]'), str_contains($detail, 'the action is') => t('op_why_old'),
        str_contains($detail, 'is playing now') => t('op_why_playing'),
        str_contains($detail, 'is a Steam account') => t('op_why_steam'),
        str_contains($detail, 'belongs to Steam') => t('op_why_lost_steam'),
        str_contains($detail, 'does not know this report') => t('op_why_lost_gone'),
        str_contains($detail, 'this very account') => t('op_why_lost_own'),
        str_contains($detail, 'other reports about this account') => t('op_why_lost_many'),
        str_contains($detail, 'the shared accounts') => t('op_why_lost_shared'),
        (bool) preg_match('/^the password of #\d+ is new, it can move from (\d{4}-\d\d-\d\d \d\d:\d\d)$/D', $detail, $m) => t('op_why_move_new', $m[1]),
        str_starts_with($detail, 'somebody reported #') => t('acc_move_reported'),
        str_contains($detail, 'has no confirmed e-mail address') => t('acc_move_no_mail'),
        str_contains($detail, 'no such account') => t('op_why_noaccount'),
        default => $detail,
    };
}

function server_op_rows(int $sid, int $limit = 20): array
{
    $marks = implode(',', array_fill(0, count(SERVER_OP_ACTIONS), '?'));
    return rows('SELECT id, action, value, reason, map_name, admin, created_at, applied_at, result, ' . server_op_ages_sql() . ' FROM zs_climb_decisions WHERE server_id = ? '
        . 'AND run_id = 0 AND action IN (' . $marks . ') ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)), array_merge([$sid], SERVER_OP_ACTIONS));
}

// the newest operation of the server that has not finished (null: none): one at a time, as the library takes them
function server_op_open(int $sid): ?array
{
    static $seen = [];
    if (!array_key_exists($sid, $seen)) {
        $seen[$sid] = null;
        foreach (server_op_rows($sid, 10) as $d) {
            if (!in_array($d['action'], SERVER_OP_ACCOUNTS, true) && admin_op_answer($d)['open']) {
                $seen[$sid] = $d;
                break;
            }
        }
    }
    return $seen[$sid];
}

// what an operation of the list was about
function server_op_target(array $d): string
{
    return match ((string) $d['action']) {
        'mapreset' => (string) $d['map_name'],
        'playerreset' => t('op_target_player', (string) $d['value']),
        'removeolder' => t('op_target_days', (string) $d['value']),
        'restore' => (string) $d['reason'],
        'seasondel' => t('op_target_season', (string) $d['value']),
        'seasonend' => (string) $d['value'] !== '' ? t('op_target_season', (string) $d['value']) : '',
        'merge' => t('op_target_merge', ...array_map('intval', array_pad(explode('>', (string) $d['value'], 2), 2, '0'))),
        'accountback', 'accountkeep' => t('op_target_player', (string) (int) $d['value']),
        default => '',
    };
}

// A12: the password of the panel once more before what cannot be undone by a click, with the limits of the login
// (lib/login_security.php: too many wrong ones lock the address). '' = right, else why not.
// the captcha too when one is asked (admin_reauth_captcha), and ADMIN_REAUTH_TRIES wrong passwords in a row
// end the admin's session: someone at a computer left signed in cannot go on guessing (a new session needs the
// password at the login). $saved: the words of a setting saved here, else of an operation sent to the server.
const ADMIN_REAUTH_TRIES = 3;

function admin_reauth(bool $saved = false): string
{
    $pass = $_POST['pass'] ?? '';
    if (!is_string($pass) || $pass === '') return t($saved ? 'reauth_needed_save' : 'reauth_needed');
    // a missing or failed captcha tried no password: it does not count
    if (admin_reauth_captcha() !== null && !captcha_valid('admin')) return t('captcha_failed');
    $name = admin_name();
    $fails = (int) ($_SESSION['reauth_fails'] ?? 0);
    try {
        $ip = login_address($_SERVER['REMOTE_ADDR'] ?? '');
        $result = login_attempt($ip, $name, $pass, $name, $blockedUntil);
    } catch (Throwable $e) {
        error_log('ZitroStats website: password check: ' . get_class($e));
        return t('auth_unavailable');
    }
    if ($result === 'ok') {
        unset($_SESSION['reauth_fails']);
        return '';
    }
    if ($result === 'bad' || $result === 'locked') {
        // a wrong password ('locked': the one that locked the address)
        $fails++;
        if ($fails >= ADMIN_REAUTH_TRIES) admin_reauth_out($ip, $name);
        $_SESSION['reauth_fails'] = $fails;
    }
    return match ($result) {
        'wait' => t('login_wait'),
        'locked' => login_blocked_text($blockedUntil),
        'busy' => t('auth_unavailable'),
        default => t($saved ? 'reauth_bad_save' : 'reauth_bad') . ' ' . t('reauth_left', max(1, ADMIN_REAUTH_TRIES - $fails)),
    };
}

// the end of the admin's session after ADMIN_REAUTH_TRIES wrong passwords in a row, written to the list of the
// logins (Admin -> Security); the rest of the session stays, as when it expires (is_admin)
function admin_reauth_out(string $ip, string $name): void
{
    try {
        login_event($ip, 'reauth_out', $name);
    } catch (Throwable $e) {
        error_log('ZitroStats website: login event: ' . get_class($e));
    }
    unset($_SESSION['admin'], $_SESSION['admin_since'], $_SESSION['admin_seen'], $_SESSION['admin_tag'], $_SESSION['reauth_fails'], $_SESSION['af_search']);
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    flash('bad', t('reauth_out', ADMIN_REAUTH_TRIES));
    redirect(url(['p' => 'login']));
}

// the captcha of the password asked again: when the admin login asks one, after a wrong password of this
// session and while the account has many wrong passwords (login_account_strained); only with a provider set up.
// Its options (captcha_for), else null. bootstrap.php allows the provider on the pages of the panel that ask it.
function admin_reauth_captcha(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE || !captcha_provider_ready()) return null;
    $name = admin_name();
    if ($name === '' || (empty(captcha_options()['admin']) && (int) ($_SESSION['reauth_fails'] ?? 0) === 0
        && !login_account_strained(login_account_key('admin', $name)))) return null;
    captcha_force('admin');
    return captcha_for('admin');
}

// the fields of the password asked again, with the captcha when one is asked (app.js loads its provider);
// $required: the browser asks for the password before it sends the form
function admin_reauth_fields(bool $required = true): string
{
    return '<label>' . h(t('op_password')) . '<input type="password" name="pass"' . ($required ? ' required' : '') . ' maxlength="200"'
        . ' autocomplete="current-password" title="' . h(t('op_password_help')) . '"></label>' . (admin_reauth_captcha() !== null ? captcha_widget('admin', true) : '');
}

// the password asked again (and the captcha when one is asked) as a guard of its form: panel.js asks it in the
// window of the form's button and puts it back in the form before the form goes; without JavaScript it stays in the
// form (assets/noscript.css). $for: only the button of this value asks it (the other buttons of the form do not).
function admin_reauth_guard(bool $required = true, string $for = ''): string
{
    $text = t(admin_reauth_captcha() !== null ? 'guard_text_captcha' : 'guard_text');
    return '<div class="op-guard" data-guard data-guard-text="' . h($text) . '"' . ($for !== '' ? ' data-guard-for="' . h($for) . '"' : '') . '>'
        . admin_reauth_fields($required) . '</div>';
}

function server_op_name_ok(string $server, string $typed): bool
{
    $typed = trim($typed);
    return $typed !== '' && mb_strtolower($typed, 'UTF-8') === mb_strtolower(trim($server), 'UTF-8');
}

// the fields that confirm an operation: the name of the server, the password (and the captcha when one is asked)
function server_op_guard(string $op, string $server): string
{
    $html = '';
    if (in_array($op, SERVER_OP_NAMED, true)) {
        $html .= '<label>' . h(t('op_confirm_name', $server)) . '<input name="confirm_name" required maxlength="80" autocomplete="off" spellcheck="false"></label>';
    }
    if (in_array($op, SERVER_OP_PASSWORD, true)) $html .= admin_reauth_fields();
    return $html === '' ? '' : '<div class="op-guard" data-guard>' . $html . '</div>';
}

// a form of one operation: it asks in the dialog of the page before it goes (app.js, form[data-confirm])
function server_op_form(string $op, string $tab, string $server, string $label, string $question, string $fields = '', bool $danger = true,
    bool $disabled = false, string $icon = 'wipe'): string
{
    return '<form method="post" class="op-form" action="' . h(url(['p' => 'admin', 'a' => 'serverop'])) . '" data-title="' . h(t('op_name_' . $op)) . '"'
        . ' data-confirm="' . h($question) . '"' . ($danger ? '' : ' data-safe') . '>' . csrf_field() . '<input type="hidden" name="op" value="' . h($op) . '">'
        . '<input type="hidden" name="tab" value="' . h($tab) . '">' . $fields . server_op_guard($op, $server)
        . '<div class="op-submit"><button class="' . ($danger ? 'bad' : 'primary') . '" type="submit"' . ($disabled ? ' disabled' : '') . '>' . site_icon($icon)
        . ' ' . h($label) . '</button></div></form>';
}

function server_backups(int $sid): array
{
    static $memo = [];
    if (!array_key_exists($sid, $memo)) {
        $j = null;
        if (server_backups_ready()) {
            $raw = val('SELECT backups FROM zs_server WHERE server_id = ?', [$sid]);
            $j = is_string($raw) ? json_decode($raw, true) : null;
        }
        $memo[$sid] = is_array($j) ? $j : [];
    }
    return $memo[$sid];
}

function server_backup_find(int $sid, string $name): ?array
{
    foreach ((array) (server_backups($sid)['list'] ?? []) as $b) {
        if (is_array($b) && ($b['name'] ?? null) === $name) return $b;
    }
    return null;
}

// the archives of the seasons as the server sent them, oldest first, and the running season
function server_op_seasons(): array
{
    $data = server_json();
    $arch = array_values(array_filter((array) ($data['seasons'] ?? []), fn($s) => is_array($s) && (int) ($s['id'] ?? 0) > 0));
    usort($arch, fn($a, $b) => strcmp((string) ($a['start'] ?? ''), (string) ($b['start'] ?? '')));
    $cur = is_array($data['season'] ?? null) && (int) ($data['season']['id'] ?? 0) > 0 ? $data['season'] : [];
    return [$arch, $cur];
}

function server_op_season_empty(array $s): bool
{
    return !((array) ($s['top'] ?? [])) && !((array) ($s['climb'] ?? []));
}

// what "number from 1" would do: [the empty archives, the new numbers "old → new"]
function server_op_season_plan(array $arch, array $cur): array
{
    $empty = [];
    $moves = [];
    $n = 0;
    foreach ($arch as $s) {
        if (server_op_season_empty($s)) {
            $empty[] = (int) $s['id'];
            continue;
        }
        $n++;
        if ((int) $s['id'] !== $n) $moves[] = (int) $s['id'] . ' → ' . $n;
    }
    if ($cur && (int) $cur['id'] !== $n + 1) $moves[] = (int) $cur['id'] . ' (' . t('ss_running') . ') → ' . ($n + 1);
    return [$empty, $moves];
}

// the seasons whose badges putting the seasons in order takes from the accounts: the empty archives it removes and the
// numbers below the running season without an archive
function server_op_season_gone(array $arch, array $cur, array $empty): array
{
    $have = array_map(fn($s) => (int) $s['id'], $arch);
    $top = $cur ? (int) $cur['id'] - 1 : ($have ? max($have) : 0);
    $gone = $empty;
    for ($i = 1; $i <= $top; $i++) {
        if (!in_array($i, $have, true)) $gone[] = $i;
    }
    $gone = array_values(array_unique($gone));
    sort($gone);
    return $gone;
}

// about how many accounts the removal would take for each choice (the library also keeps the protected ones and the
// players online): one query; [] when it cannot be read
function server_op_inactive_counts(int $sid): array
{
    if (!has_table('zs_players') || !has_column('zs_players', 'last_seen')) return [];
    $sums = implode(', ', array_map(fn($d) => 'SUM(p.last_seen < NOW() - INTERVAL ' . (int) $d . ' DAY)', SERVER_OP_DAYS));
    $sql = 'SELECT ' . $sums . ' FROM zs_players p WHERE p.server_id = ? AND p.last_seen IS NOT NULL';
    if (has_table('zs_player_credentials')) {
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM zs_player_credentials c WHERE c.server_id = p.server_id AND c.profile_id = p.profile_id)';
    }
    try {
        $r = q($sql, [$sid])->fetch(PDO::FETCH_NUM);
    } catch (Throwable $e) {
        error_log('ZitroStats website: inactive accounts: ' . $e->getMessage());
        return [];
    }
    $out = [];
    foreach (SERVER_OP_DAYS as $k => $d) $out[$d] = (int) ($r[$k] ?? 0);
    return $out;
}

function server_op_bytes($n): string
{
    $n = (float) $n;
    foreach (['B', 'KB', 'MB', 'GB'] as $i => $unit) {
        if ($n < 1024 || $unit === 'GB') return $i === 0 ? fmt_num($n) . ' B' : fmt_num($n, $n < 10 ? 1 : 0) . ' ' . $unit;
        $n /= 1024;
    }
    return '';
}

// POST p=admin&a=serverop: op=<one of SERVER_OPS> with its fields
function admin_server_op(): void
{
    $sid = server_id();
    $op = post_str('op', 16);
    $tab = post_str('tab', 10);
    if (!isset(DATA_TABS[$tab])) $tab = 'resets';
    $done = $back = url(['p' => 'admin', 'a' => 'data', 'tab' => $tab]) . '#ops';
    if ($op === 'playerreset' && post_str('from', 8) === 'player') {
        $done = $back = url(['p' => 'player', 'id' => (int) post_str('value', 12)]);
    }
    // a merge that is refused keeps its two numbers
    if ($op === 'merge') $back = url(['p' => 'admin', 'a' => 'data', 'tab' => $tab, 'from' => account_number(post_str('from', 12)), 'into' => account_number(post_str('into', 12))]) . '#merge';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        page_error(405, t('adm_bad_action'));
        return;
    }
    if (!csrf_ok()) {
        flash('bad', t('form_expired'));
        redirect($back);
    }
    if (all_servers_view() || !isset(registered_servers()[$sid]) || !server_ops_ready() || !in_array($op, SERVER_OPS, true)) {
        flash('bad', t('adm_bad_action'));
        redirect($back);
    }
    $server = (string) registered_servers()[$sid]['name'];
    if (in_array($op, SERVER_OP_NAMED, true) && !server_op_name_ok($server, post_str('confirm_name', 80))) {
        flash('bad', t('op_name_wrong', $server));
        redirect($back);
    }
    if (in_array($op, SERVER_OP_PASSWORD, true) && ($why = admin_reauth()) !== '') {
        flash('bad', $why);
        redirect($back);
    }
    if (($open = server_op_open($sid)) !== null) {
        flash('info', t('op_busy', t('op_name_' . $open['action'])));
        redirect($back);
    }
    $value = null;
    $reason = null;
    switch ($op) {
        case 'playerreset':
            $id = (int) post_str('value', 12);
            if ($id <= 0 || !is_string(val('SELECT name FROM zs_players WHERE server_id = ? AND profile_id = ?', [$sid, $id]))) {
                flash('bad', t('op_why_noaccount'));
                redirect($back);
            }
            $value = (string) $id;
            break;
        case 'removeolder':
            $days = (int) post_str('value', 5);
            if (!in_array($days, SERVER_OP_DAYS, true)) {
                flash('bad', t('op_bad_input'));
                redirect($back);
            }
            $value = (string) $days;
            break;
        case 'restore':
            $file = post_str('file', 120);
            $known = server_backup_find($sid, $file);
            if ($known === null || empty($known['ok']) || (server_backups($sid)['engine'] ?? '') === 'mysql-shared') {
                flash('bad', t('op_why_nobackup'));
                redirect($back);
            }
            $reason = $file;
            break;
        case 'seasondel':
            // "<number>|<start>": the archive as the page showed it (the library refuses another one)
            [$id, $start] = array_pad(explode('|', post_str('value', 40), 2), 2, '');
            $id = (int) $id;
            [$arch] = server_op_seasons();
            $found = array_filter($arch, fn($s) => (int) $s['id'] === $id && (string) ($s['start'] ?? '') === $start);
            if (!$found) {
                flash('bad', t('op_why_season_gone'));
                redirect($back);
            }
            $value = (string) $id;
            $reason = $start;
            break;
        case 'seasonfix':
            [$arch, $cur] = server_op_seasons();
            [$empty, $moves] = server_op_season_plan($arch, $cur);
            if (!$empty && !$moves) {
                flash('info', t('ss_fix_none'));
                redirect($back);
            }
            break;
        case 'merge':
            $from = account_number(post_str('from', 12));
            $into = account_number(post_str('into', 12));
            [, , $why, $seen] = server_merge_pair($sid, $from, $into);
            // the card showed other accounts, or one has another name by now
            if ($why === '' && !hash_equals($seen, post_str('seen', 64))) $why = t('rs_merge_changed');
            if ($why !== '') {
                flash('bad', $why);
                redirect($back);
            }
            $value = $from . '>' . $into;
            // what the owner of #from kept on the website goes to the owner of #into once the game merged them, when #from
            // was the only profile of its sign-in (profile_merge_followups)
            $identity = community_ready() ? profile_identity($sid, $from) : null;
            if ($identity !== null && profile_identity_sole($sid, $from)) $reason = ':' . community_owner($identity);
            break;
        case 'seasonend':
            // the season the page showed: the library refuses to end another one
            [, $cur] = server_op_seasons();
            if (!$cur) {
                flash('bad', t('op_why_noseason'));
                redirect($back);
            }
            if ((int) post_str('value', 12) !== (int) $cur['id']) {
                flash('bad', t('op_why_season_gone'));
                redirect($back);
            }
            $value = (string) (int) $cur['id'];
            break;
    }
    try {
        q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, 0, ?, ?, ?, NULL, ?)',
            [$sid, $op, $reason, admin_name(), $value]);
        flash('ok', t('op_sent', t('op_name_' . $op), $server));
        $back = $done;
    } catch (Throwable $e) {
        error_log('ZitroStats website: server operation: ' . $e->getMessage());
        flash('bad', t('failed'));
    }
    redirect($back);
}

// "#12" or "12" as typed into a field for the number of an account
function account_number(string $text): int
{
    return (int) ltrim($text, '#');
}

// The accounts of a merge: [#from, #into (null: there is none), why they cannot be merged or '', the mark of the two
// numbers and names]. The form carries the mark, so only what the admin saw is merged.
function server_merge_pair(int $sid, int $from, int $into): array
{
    $steam = has_column('zs_players', 'site_steam') ? ', site_steam' : '';
    $find = static fn(int $id): ?array => $id > 0 ? row('SELECT profile_id, name, points, playtime_sec, last_seen' . $steam
        . ' FROM zs_players WHERE server_id = ? AND profile_id = ?', [$sid, $id]) : null;
    $a = $find($from);
    $b = $find($into);
    $why = match (true) {
        $a === null || $b === null => t('rs_merge_none', $a === null ? $from : $into),
        $from === $into => t('rs_merge_same'),
        profile_is_steam($a) && !profile_is_steam($b) => t('rs_merge_steam', $from, $into),
        default => '',
    };
    return [$a, $b, $why, hash('sha256', implode("\0", [$sid, $from, $a['name'] ?? '', $into, $b['name'] ?? '']))];
}

// Two accounts in one (/zs_merge, with the backup before it): two numbers show both accounts, and only there is the button.
function data_merge_card(int $sid, string $server, bool $busy): string
{
    $from = account_number(get_str('from', 12));
    $into = account_number(get_str('into', 12));
    $field = static fn(string $name, int $value): string => '<label>' . h(t('rs_merge_' . $name)) . '<input name="' . $name . '" required maxlength="10" inputmode="numeric"'
        . ' pattern="#?[0-9]{1,9}" autocomplete="off" placeholder="#" value="' . ($value > 0 ? $value : '') . '"></label>';
    $html = '<section class="card data-card" id="merge"><h2>' . site_icon('link') . h(t('rs_merge_title')) . '</h2><p class="dim">' . h(t('rs_merge_help')) . '</p>'
        . '<form method="get" class="op-form" action="' . h(url()) . '#merge"><input type="hidden" name="p" value="admin"><input type="hidden" name="a" value="data">'
        . '<input type="hidden" name="tab" value="resets"><input type="hidden" name="s" value="' . $sid . '">'
        . '<div class="limit-grid">' . $field('from', $from) . $field('into', $into) . '</div><div class="op-submit"><button type="submit">' . site_icon('search')
        . ' ' . h(t('rs_merge_show')) . '</button></div></form>';
    if ($from <= 0 && $into <= 0) return $html . '</section>';
    [$a, $b, $why, $seen] = server_merge_pair($sid, $from, $into);
    $html .= '<ul class="data-players">';
    foreach ([[$a, 'bad', 'rs_merge_goes'], [$b, 'ok', 'rs_merge_stays']] as [$p, $class, $fate]) {
        if ($p === null) continue;
        $id = (int) $p['profile_id'];
        $html .= '<li><div class="data-player"><a href="' . h(url(['p' => 'player', 'id' => $id])) . '">' . h($p['name']) . '</a> <span class="dim">#' . $id . '</span>'
            . (profile_is_steam($p) ? ' <span class="badge">Steam</span>' : '') . ' <span class="badge ' . $class . '">' . h(t($fate)) . '</span>'
            . '<span class="small dim">' . h(t('points')) . ' ' . h(fmt_num($p['points'])) . ' · ' . h(fmt_hours($p['playtime_sec'])) . ' · '
            . h(fmt_date($p['last_seen'], false)) . '</span></div></li>';
    }
    $html .= '</ul>';
    if ($why !== '') return $html . '<p class="note warn">' . h($why) . '</p></section>';
    $fields = '<input type="hidden" name="from" value="' . $from . '"><input type="hidden" name="into" value="' . $into . '"><input type="hidden" name="seen" value="' . $seen . '">';
    return $html . server_op_form('merge', 'resets', $server, t('rs_merge_btn'), t('rs_merge_q', (string) $a['name'], $from, (string) $b['name'], $into, $server), $fields, true, $busy, 'link')
        . '</section>';
}

// Admin → Server data
function admin_data(): void
{
    $tab = get_str('tab', 10);
    if (!isset(DATA_TABS[$tab])) $tab = 'resets';
    page_head(t('data_title'), 'admin');
    admin_tabs('data');
    echo '<h1>' . site_icon('database') . h(t('data_title')) . ' <span class="dim">' . h(server_name()) . '</span></h1>';
    if (!server_ops_ready()) {
        echo '<p class="note warn">' . h(t('data_no_tables')) . '</p>';
        page_foot();
        return;
    }
    $sid = server_id();
    profile_merge_followups();
    echo '<p class="dim data-lead">' . h(t('data_lead')) . '</p><nav class="tabs data-tabs" aria-label="' . h(t('data_title')) . '">';
    foreach (DATA_TABS as $key => $icon) {
        echo '<a class="tab' . ($key === $tab ? ' on' : '') . '"' . ($key === $tab ? ' aria-current="page"' : '') . ' href="'
            . h(url(['p' => 'admin', 'a' => 'data', 'tab' => $key])) . '">' . site_icon($icon) . h(t('data_tab_' . $key)) . '</a>';
    }
    echo '</nav>';
    $open = server_op_open($sid);
    if ($open !== null) {
        $a = admin_op_answer($open);
        echo '<p class="note info data-open" role="status" data-refresh-wait="15">' . site_icon('pending') . ' <strong>' . h(t('op_name_' . $open['action']))
            . '</strong> ' . h($a['text']) . ' <span class="dim small">' . h(t('op_refresh_note')) . '</span></p>';
    }
    $server = (string) registered_servers()[$sid]['name'];
    if ($tab === 'seasons') data_seasons($sid, $server, $open !== null);
    elseif ($tab === 'backups') data_backups($sid, $server, $open !== null);
    else data_resets($sid, $server, $open !== null);
    data_ops_list($sid);
    // the state of the fight log of the server (lib/fightlog.php) and what became of the teleports and launch pads (lib/tele.php)
    echo fl_admin_line($sid) . tele_admin_card($sid);
    page_foot();
}

function data_resets(int $sid, string $server, bool $busy): void
{
    $q = trim(get_str('q', 64));
    echo '<div class="data-grid">';
    // one player: a search, then the button of the player found
    echo '<section class="card data-card" id="player-reset"><h2>' . site_icon('account') . h(t('rs_player_title')) . '</h2><p class="dim">' . h(t('rs_player_help')) . '</p>'
        . '<form method="get" class="toolbar data-search" action="' . h(url()) . '"><input type="hidden" name="p" value="admin"><input type="hidden" name="a" value="data">'
        . '<input type="hidden" name="tab" value="resets">' . (count(cfg('servers', [])) > 1 ? '<input type="hidden" name="s" value="' . $sid . '">' : '')
        . '<label class="sr-only" for="player-q">' . h(t('rs_player_search')) . '</label><input id="player-q" name="q" maxlength="64" value="' . h($q) . '" placeholder="'
        . h(t('rs_player_search')) . '"><button type="submit">' . site_icon('search') . h(t('list_search_btn')) . '</button></form>';
    if ($q !== '') {
        $num = ltrim($q, '#');
        $found = ctype_digit($num) ? rows('SELECT profile_id, name, points, playtime_sec, last_seen FROM zs_players WHERE server_id = ? AND profile_id = ?', [$sid, (int) $num])
            : rows('SELECT profile_id, name, points, playtime_sec, last_seen FROM zs_players WHERE server_id = ? AND name LIKE ? ORDER BY points DESC LIMIT 11',
                [$sid, like($q)]);
        if (!$found) echo '<p class="dim">' . h(t('rs_player_none')) . '</p>';
        else {
            echo '<ul class="data-players">';
            foreach (array_slice($found, 0, 10) as $p) {
                $id = (int) $p['profile_id'];
                $fields = '<input type="hidden" name="value" value="' . $id . '">';
                echo '<li><div class="data-player"><a href="' . h(url(['p' => 'player', 'id' => $id])) . '">' . h($p['name']) . '</a> <span class="dim">#' . $id . '</span>'
                    . '<span class="small dim">' . h(t('points')) . ' ' . h(fmt_num($p['points'])) . ' · ' . h(fmt_hours($p['playtime_sec'])) . ' · '
                    . h(fmt_date($p['last_seen'], false)) . '</span></div>'
                    . server_op_form('playerreset', 'resets', $server, t('rs_player_btn'), t('rs_player_q', (string) $p['name'], $id, $server), $fields, true, $busy)
                    . '</li>';
            }
            echo '</ul>';
            if (count($found) > 10) echo '<p class="small dim">' . h(t('rs_player_more', 10)) . '</p>';
        }
    } else {
        // before a search, the accounts of the server and the players seen last (a click searches one; the
        // button of the reset is only in the result, with its question)
        $sum = row('SELECT COUNT(*) n, COALESCE(SUM(last_seen >= ?), 0) recent FROM zs_players WHERE server_id = ?',
            [date('Y-m-d H:i:s', time() - 30 * 86400), $sid]) ?? [];
        echo stat_tiles([t('accounts') => fmt_num($sum['n'] ?? 0), t('rs_active_30') => fmt_num($sum['recent'] ?? 0)]);
        $recent = rows('SELECT profile_id, name, last_seen FROM zs_players WHERE server_id = ? ORDER BY last_seen DESC, profile_id DESC LIMIT 5', [$sid]);
        if ($recent) {
            echo '<h3>' . site_icon('clock') . h(t('rs_player_recent')) . '</h3><ul class="data-recent">';
            foreach ($recent as $p) {
                $id = (int) $p['profile_id'];
                echo '<li><a href="' . h(url(['p' => 'admin', 'a' => 'data', 'tab' => 'resets', 'q' => '#' . $id]) . '#player-reset') . '">' . h($p['name'])
                    . '</a> <span class="dim small">#' . $id . ' · ' . h(fmt_date($p['last_seen'], false)) . '</span></li>';
            }
            echo '</ul>';
        }
    }
    echo '</section>';
    // every map
    echo '<section class="card data-card" id="maps-reset"><h2>' . site_icon('maps') . h(t('rs_maps_title')) . '</h2><p class="dim">' . h(t('rs_maps_help')) . '</p>';
    // what the reset of every map clears, as the cards of the players and of the server show theirs
    $m = has_table('zs_maps') ? row('SELECT COUNT(*) n, COALESCE(SUM(plays), 0) plays, COALESCE(SUM(playtime_sec), 0) secs FROM zs_maps WHERE server_id = ?', [$sid]) : null;
    echo stat_tiles([t('maps') => fmt_num($m['n'] ?? 0), t('plays') => fmt_num($m['plays'] ?? 0), t('st_playtime_sec') => fmt_hours($m['secs'] ?? 0)]);
    // the maps played most, as the card of one player lists the players seen last (a click opens the map, where the
    // button of the reset of one map is)
    $most = has_table('zs_maps') ? rows('SELECT name, plays, playtime_sec FROM zs_maps WHERE server_id = ? AND plays > 0 ORDER BY plays DESC, playtime_sec DESC, name LIMIT 5', [$sid]) : [];
    if ($most) {
        echo '<h3>' . site_icon('chart') . h(t('most_played')) . '</h3><ul class="data-recent">';
        foreach ($most as $mp) {
            echo '<li><a href="' . h(url(['p' => 'map', 'map' => (string) $mp['name']])) . '">' . h((string) $mp['name']) . '</a> <span class="dim small">'
                . h(count_label((int) $mp['plays'], 'match', 'matches', 'mecz', 'mecze', 'meczów')) . ' · ' . h(fmt_hours((int) $mp['playtime_sec'])) . '</span></li>';
        }
        echo '</ul>';
    }
    $last = map_reset_last($sid);
    if ($last !== null) {
        $a = admin_op_answer($last);
        echo '<p class="small"><span class="badge ' . $a['class'] . '">' . h(t('op_state_' . $a['state'])) . '</span> ' . h($a['text']) . '</p>';
    }
    echo server_op_form('mapsreset', 'resets', $server, t('rs_maps_btn'), t('rs_q_all', t('op_name_mapsreset'), $server), '', true, $busy) . '</section>';
    // every player
    echo '<section class="card data-card" id="players-reset"><h2>' . site_icon('players') . h(t('rs_players_title')) . '</h2><p class="dim">' . h(t('rs_players_help')) . '</p>'
        . data_reset_figures($sid, 'playersreset')
        . server_op_form('playersreset', 'resets', $server, t('rs_players_btn'), t('rs_q_all', t('op_name_playersreset'), $server), '', true, $busy) . '</section>';
    // the server
    echo '<section class="card data-card" id="server-reset"><h2>' . site_icon('server') . h(t('rs_server_title')) . '</h2><p class="dim">' . h(t('rs_server_help')) . '</p>'
        . data_reset_figures($sid, 'serverreset')
        . server_op_form('serverreset', 'resets', $server, t('rs_server_btn'), t('rs_q_all', t('op_name_serverreset'), $server), '', true, $busy) . '</section>';
    // the accounts nobody plays
    $counts = server_op_inactive_counts($sid);
    $select = '<label>' . h(t('rs_inactive_days')) . '<select name="value" required>';
    foreach (SERVER_OP_DAYS as $d) {
        $select .= '<option value="' . $d . '"' . ($d === 180 ? ' selected' : '') . '>'
            . h(isset($counts[$d]) ? t('rs_inactive_opt', $d, fmt_num($counts[$d])) : t('rs_inactive_plain', $d)) . '</option>';
    }
    $select .= '</select></label>' . ($counts ? '<p class="small dim op-note">' . h(t('rs_inactive_note')) . '</p>' : '');
    echo '<section class="card data-card"><h2>' . site_icon('clean') . h(t('rs_inactive_title')) . '</h2><p class="dim">' . h(t('rs_inactive_help')) . '</p>'
        . server_op_form('removeolder', 'resets', $server, t('rs_inactive_btn'), t('rs_q_all', t('op_name_removeolder'), $server), $select, true, $busy)
        . '</section>';
    echo data_merge_card($sid, $server, $busy) . '</div>';
}

// what a reset of every player or of the server's statistics clears, as tiles in its card, then the last such
// operation with the server's answer (as the card of the maps). The players: their accounts (which stay), kills and
// play time; the server: its own records (the weapons' figures are sums of the accounts, cleared with the players).
function data_reset_figures(int $sid, string $action): string
{
    $tiles = [];
    if ($action === 'playersreset') {
        $sum = row('SELECT COUNT(*) n, COALESCE(SUM(kills), 0) kills, COALESCE(SUM(playtime_sec), 0) secs FROM zs_players WHERE server_id = ?', [$sid]) ?? [];
        $tiles[t('accounts')] = fmt_num($sum['n'] ?? 0);
        $tiles[t('st_kills')] = fmt_num($sum['kills'] ?? 0);
        $tiles[t('st_playtime_sec')] = fmt_hours($sum['secs'] ?? 0);
    } else {
        $srv = has_table('zs_server') ? row('SELECT peak_online, total_matches' . (has_column('zs_server', 'data') ? ', data' : '')
            . ' FROM zs_server WHERE server_id = ?', [$sid]) : null;
        $j = is_string($srv['data'] ?? null) ? json_decode($srv['data'], true) : null;
        $days = is_array($j) && is_array($j['daily'] ?? null) ? array_values(array_filter($j['daily'], 'is_array')) : [];
        // the days are stamps of their midnight (2026-11-28T00:00:00), the oldest first: shown as the page Server does
        $first = ($days[0]['day'] ?? '') !== '' ? stat_fmt('first_seen', $days[0]['day']) : '-';
        $tiles[t('matches')] = fmt_num($srv['total_matches'] ?? 0);
        $tiles[t('peak_online')] = fmt_num($srv['peak_online'] ?? 0);
        $tiles[t('rs_srv_days')] = $first !== '-' ? ['value'=>fmt_num(count($days)), 'detail'=>t('rs_srv_since', $first)] : fmt_num(count($days));
    }
    $html = stat_tiles($tiles);
    $last = row('SELECT id, action, value, reason, map_name, admin, created_at, applied_at, result, ' . server_op_ages_sql()
        . ' FROM zs_climb_decisions WHERE server_id = ? AND run_id = 0 AND action = ? ORDER BY id DESC LIMIT 1', [$sid, $action]);
    if ($last !== null) {
        $a = admin_op_answer($last);
        $html .= '<p class="small"><span class="badge ' . $a['class'] . '">' . h(t('op_state_' . $a['state'])) . '</span> ' . h($a['text']) . '</p>';
    }
    return $html;
}

function data_seasons(int $sid, string $server, bool $busy): void
{
    [$arch, $cur] = server_op_seasons();
    $shared = (server_backups($sid)['engine'] ?? '') === 'mysql-shared';
    echo '<section class="card data-card" id="seasons"><h2>' . site_icon('seasons') . h(t('data_tab_seasons')) . '</h2><p class="dim">' . h(t('ss_help')) . '</p>';
    if ($shared) echo '<p class="note warn">' . h(t('ss_shared')) . '</p>';
    if (!$arch && !$cur) {
        echo '<p>' . h(t('ss_off')) . '</p></section>';
        return;
    }
    echo '<div class="scroll"><table class="list data-seasons"><thead><tr><th scope="col">' . h(t('ss_col_season')) . '</th><th scope="col">' . h(t('ss_col_time'))
        . '</th><th scope="col">' . h(t('ss_col_players')) . '</th></tr></thead><tbody>';
    $options = '';
    foreach ($arch as $s) {
        $id = (int) $s['id'];
        $top = count((array) ($s['top'] ?? []));
        $climb = count((array) ($s['climb'] ?? []));
        $empty = server_op_season_empty($s);
        $from = fmt_date($s['start'] ?? null, false);
        $to = fmt_date($s['end'] ?? null, false);
        echo '<tr><td><a href="' . h(url(['p' => 'seasons', 'season' => $id])) . '">' . h(t('season_n', $id)) . '</a>'
            . ($empty ? ' <span class="badge warn">' . h(t('ss_empty')) . '</span>' : '') . '</td><td>' . h($from) . ' – ' . h($to) . '</td><td>'
            . h(fmt_num($top)) . ($climb ? ' · ' . h(t('climb')) . ' ' . h(fmt_num($climb)) : '') . '</td></tr>';
        $options .= '<option value="' . h($id . '|' . (string) ($s['start'] ?? '')) . '" data-confirm="' . h(t('ss_del_q', $id, $from, $to)) . '">'
            . h(t('season_n', $id)) . ' · ' . h($from) . ' – ' . h($to) . ($empty ? ' · ' . h(t('ss_empty')) : '') . '</option>';
    }
    if ($cur) {
        echo '<tr class="data-current"><td><a href="' . h(url(['p' => 'seasons', 'season' => (int) $cur['id']])) . '">' . h(t('season_n', (int) $cur['id'])) . '</a>'
            . ' <span class="badge ok">' . h(t('ss_running')) . '</span></td><td>' . h(fmt_date($cur['start'] ?? null, false)) . ' – ' . h(fmt_date($cur['end'] ?? null, false))
            . '</td><td>–</td></tr>';
    }
    echo '</tbody></table></div>';
    if (!$shared && $options !== '') {
        // one archive away: the list names each one in the question of the dialog (panel.js select[data-confirm-from])
        echo '<h3>' . site_icon('delete') . h(t('ss_del_title')) . '</h3>' . server_op_form('seasondel', 'seasons', $server, t('ss_del_btn'), t('ss_del_title'),
            '<label>' . h(t('ss_col_season')) . '<select name="value" required data-confirm-from>' . $options . '</select></label>', true, $busy, 'delete');
    }
    if (!$shared) {
        [$empty, $moves] = server_op_season_plan($arch, $cur);
        echo '<h3>' . site_icon('filters') . h(t('ss_fix_title')) . '</h3>';
        if (!$empty && !$moves) {
            echo '<p class="dim">' . h(t('ss_fix_none')) . '</p>';
        } else {
            $plan = [];
            if ($empty) $plan[] = t('ss_fix_remove', implode(', ', $empty));
            if ($moves) $plan[] = t('ss_fix_map', implode(', ', $moves));
            $gone = server_op_season_gone($arch, $cur, $empty);
            if ($gone) $plan[] = t('ss_fix_badges', implode(', ', array_slice($gone, 0, 12)) . (count($gone) > 12 ? ', …' : ''));
            echo '<ul class="data-plan">';
            foreach ($plan as $line) echo '<li>' . h($line) . '</li>';
            echo '</ul>' . server_op_form('seasonfix', 'seasons', $server, t('ss_fix_btn'), t('ss_fix_q', $server, implode('; ', $plan)), '', true, $busy, 'filters');
        }
        if ($cur) {
            $next = (int) $cur['id'] + 1;
            echo '<h3>' . site_icon('calendar') . h(t('ss_end_title')) . '</h3><p class="dim">' . h(t('ss_end_help', (int) $cur['id'], $next)) . '</p>'
                . server_op_form('seasonend', 'seasons', $server, t('ss_end_btn', (int) $cur['id']), t('ss_end_q', (int) $cur['id'], $server, $next),
                    '<input type="hidden" name="value" value="' . (int) $cur['id'] . '">', true, $busy, 'calendar');
        }
    }
    echo '</section>';
}

function data_backups(int $sid, string $server, bool $busy): void
{
    $b = server_backups($sid);
    $list = array_values(array_filter((array) ($b['list'] ?? []), 'is_array'));
    $shared = ($b['engine'] ?? '') === 'mysql-shared';
    echo '<section class="card data-card" id="backups"><h2>' . site_icon('box') . h(t('data_tab_backups')) . '</h2>';
    if (!$b) {
        echo '<p class="dim">' . h(t('bk_none')) . '</p>';
    } else {
        $days = (int) ($b['days'] ?? 0);
        echo '<p class="dim">' . h($days > 0 ? t('bk_help_days', $days, (int) ($b['keep_newest'] ?? 5), (int) ($b['auto_days'] ?? 0), (int) ($b['auto_keep'] ?? 0))
            : t('bk_help_never', (int) ($b['auto_days'] ?? 0), (int) ($b['auto_keep'] ?? 0))) . '</p><p class="small dim">'
            . h(t('bk_engine', (string) ($b['engine'] ?? '?'))) . ' · ' . h(t('bk_count', (int) ($b['count'] ?? count($list)))) . '</p>';
    }
    echo server_op_form('backupnow', 'backups', $server, t('bk_now_btn'), t('bk_now_q', $server), '', false, $busy, 'save');
    if ($shared) echo '<p class="note warn">' . h(t('bk_shared')) . '</p>';
    if ($list) {
        $pick = get_str('restore', 120);
        echo '<div class="scroll"><table class="list stack-sm data-backups"><thead><tr><th scope="col">' . h(t('bk_col_date')) . '</th><th scope="col">' . h(t('bk_col_kind'))
            . '</th><th scope="col">' . h(t('bk_col_size')) . '</th><th scope="col">' . h(t('bk_col_expires')) . '</th><th scope="col"><span class="sr-only">'
            . h(t('col_actions')) . '</span></th></tr></thead><tbody>';
        $restorable = [];
        foreach ($list as $item) {
            $name = (string) ($item['name'] ?? '');
            $kind = (string) ($item['kind'] ?? 'other');
            if (!in_array($kind, ['auto', 'before', 'manual', 'other'], true)) $kind = 'other';
            $op = (string) ($item['op'] ?? '');
            $what = $kind === 'before' && $op !== '' ? t('bk_op_' . $op) : '';
            if (str_starts_with($what, 'bk_op_')) $what = $op;
            if ($item['expires'] === null) $exp = t($kind === 'auto' ? 'bk_keeps_auto' : 'bk_keeps');
            else {
                $left = (int) ceil((strtotime((string) $item['expires']) - time()) / 86400);
                $exp = $left <= 0 ? t('bk_expires_today') : t('bk_expires_in', $left);
            }
            $ok = !empty($item['ok']) && !$shared;
            if ($ok) $restorable[] = $item;
            echo '<tr' . ($name === $pick ? ' class="data-picked"' : '') . '><td class="cell-main nowrap">' . h(fmt_date(str_replace('T', ' ', (string) ($item['time'] ?? '')))) . '</td><td class="cell-wide"><span class="badge '
                . ($kind === 'before' ? 'warn' : ($kind === 'manual' ? 'info' : 'ok')) . '">' . h(t('bk_kind_' . $kind)) . '</span>'
                . ($what !== '' ? ' ' . h($what) : '') . ((int) ($item['trash'] ?? 0) > 0 ? ' <span class="small dim">' . h(t('bk_trash', (int) $item['trash'])) . '</span>' : '')
                . '</td><td>' . h(server_op_bytes($item['bytes'] ?? 0)) . '</td><td>' . h($exp) . '</td><td class="row-actions">'
                . ($ok ? '<a class="btn small" href="' . h(url(['p' => 'admin', 'a' => 'data', 'tab' => 'backups', 'restore' => $name]) . '#restore') . '">' . site_icon('history')
                    . h(t('bk_restore_btn')) . '</a>' : (empty($item['ok']) ? '<span class="small dim">' . h(t('bk_not_restorable')) . '</span>' : ''))
                . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($restorable) {
            // a backup from before the running season brings the seasons back as they were then: the option and its question say so
            [, $cur] = server_op_seasons();
            $since = $cur ? strtotime(str_replace('T', ' ', (string) ($cur['start'] ?? ''))) : false;
            $select = '<label>' . h(t('bk_col_date')) . '<select name="file" required data-confirm-from>';
            foreach ($restorable as $item) {
                $name = (string) $item['name'];
                $kind = (string) ($item['kind'] ?? 'other');
                $made = strtotime(str_replace('T', ' ', (string) ($item['time'] ?? '')));
                $older = $since !== false && $made !== false && $made < $since;
                $select .= '<option value="' . h($name) . '"' . ($name === $pick ? ' selected' : '') . ' data-confirm="' . h(t('bk_restore_q', $name, $server)
                    . ($older ? ' ' . t('bk_before_season_q', (int) $cur['id']) : '')) . '">'
                    . h(fmt_date(str_replace('T', ' ', (string) ($item['time'] ?? '')))) . ' · ' . h(t('bk_kind_' . (in_array($kind, ['auto', 'before', 'manual'], true) ? $kind : 'other')))
                    . ($older ? ' · ' . h(t('bk_before_season', (int) $cur['id'])) : '') . ' · ' . h($name) . '</option>';
            }
            $select .= '</select></label>';
            echo '<h3 id="restore">' . site_icon('history') . h(t('op_name_restore')) . '</h3>'
                . server_op_form('restore', 'backups', $server, t('bk_restore_btn'), t('bk_restore_q', $pick !== '' ? $pick : t('bk_col_date'), $server), $select, true, $busy, 'history');
        }
    }
    echo '</section>';
}

function data_ops_list(int $sid): void
{
    $rows = server_op_rows($sid, 20);
    echo '<section class="card data-ops" id="ops"><h2>' . site_icon('history') . h(t('op_list_title')) . '</h2>';
    if (!$rows) {
        echo '<p class="dim">' . h(t('op_list_empty')) . '</p></section>';
        return;
    }
    // a phone shows a card an operation (table.stack-sm: app.js gives every cell the words of its column)
    echo '<div class="scroll"><table class="list stack-sm op-list"><thead><tr><th scope="col">' . h(t('op_col_op')) . '</th><th scope="col">' . h(t('op_col_admin'))
        . '</th><th scope="col">' . h(t('op_col_state')) . '</th></tr></thead><tbody>';
    foreach ($rows as $d) {
        $a = admin_op_answer($d);
        $target = server_op_target($d);
        echo '<tr><td class="cell-main"><strong>' . h(t('op_name_' . $d['action'])) . '</strong>' . ($target !== '' ? '<span class="small dim op-target">' . h($target) . '</span>' : '')
            . '</td><td>' . h(preg_replace('/^web:/', '', (string) $d['admin'])) . '</td><td class="cell-wide">' . admin_op_badge($a)
            . ($a['detail'] !== '' ? '<span class="small dim op-said">' . h(t('op_server_said', $a['detail'])) . '</span>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}

// the admin's button on a player's page, or the state of the reset that runs; and what the server answered lately
function player_reset_action(int $sid, int $id, string $name): string
{
    if (!is_admin() || all_servers_view() || !server_ops_ready() || !isset(registered_servers()[$sid])) return '';
    $last = row("SELECT id, action, value, reason, map_name, admin, created_at, applied_at, result, " . server_op_ages_sql() . " FROM zs_climb_decisions WHERE server_id = ? AND run_id = 0 "
        . "AND action = 'playerreset' AND value = ? ORDER BY id DESC LIMIT 1", [$sid, (string) $id]);
    $html = '';
    if ($last !== null) {
        $a = admin_op_answer($last);
        if ($a['open']) {
            return '<div class="player-admin"><span class="badge info map-reset-badge" title="' . h($a['text']) . '">' . site_icon('pending') . ' '
                . h(t('op_name_playerreset')) . ': ' . h(t('op_state_waiting')) . '</span></div>';
        }
        // a reset the server never took (expired) counts from when it was sent
        if (server_op_since($last, $last['applied_at'] === null ? 'created_at' : 'applied_at') < ($a['class'] === 'ok' ? 86400 : 7 * 86400)) {
            $html = '<p class="note ' . ($a['class'] === 'ok' ? 'ok' : 'warn') . ' map-reset-note" role="status">' . site_icon($a['class'] === 'ok' ? 'check' : 'warning') . ' '
                . h(t('op_name_playerreset')) . ': ' . h($a['text']) . ($a['detail'] !== '' && $a['class'] !== 'ok' ? ' (' . h($a['detail']) . ')' : '') . '</p>';
        }
    }
    $server = (string) registered_servers()[$sid]['name'];
    $busy = server_op_open($sid) !== null;
    return $html . '<div class="player-admin">' . server_op_form('playerreset', 'resets', $server, t('pr_reset_btn'), t('rs_player_q', $name, $id, $server),
        '<input type="hidden" name="value" value="' . $id . '"><input type="hidden" name="from" value="player">', true, $busy) . '</div>';
}
