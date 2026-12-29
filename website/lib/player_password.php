<?php
declare(strict_types=1);

// A new password for an account of the game, set on the website: after the button of a reset e-mail (pages/mail.php,
// p=mail&op=reset) or on the account's page with the password of now. The website hashes it as the game does (PBKDF2,
// SHA-256) and hands the hash to the game through the exchange of the map rotation (tools/map_rotation.py newpass); the
// game checks the code or the old hash and saves it (TIdentityManager.WebNewPassword). The password itself is stored nowhere.

// the lengths a server has unless its settings.ini says otherwise: the game answers with its own when they differ
const PLAYER_PASSWORD_LENGTH = [6, 20];

// too easy to guess, as in the game (COMMON_PASSWORDS of zs_identity.pas)
const PLAYER_EASY_PASSWORDS = ['123456', '1234567', '12345678', '123456789', 'password', 'qwerty', 'qwerty123', 'soldat', 'soldat1',
    '111111', 'abc123', 'haslo', 'haslo123', 'zaq12wsx', 'polska'];

// what is wrong with a new password, in words; '' = nothing the website knows of (TIdentityManager.ValidPassword)
function player_new_password_bad(string $pass, string $again, string $name): string
{
    if ($pass !== $again) return t('np_differ');
    if ($pass !== '' && preg_match('/^[\x21-\x7E]+$/D', $pass) !== 1) return t('np_chars');
    if (strlen($pass) < 4 || strlen($pass) > 20) return t('np_length', ...PLAYER_PASSWORD_LENGTH);
    if (strcasecmp($pass, $name) === 0) return t('np_name');
    if (strlen(count_chars($pass, 3)) === 1 || in_array(strtolower($pass), PLAYER_EASY_PASSWORDS, true)) return t('np_easy');
    return '';
}

// The job for the game: account $pid gets password $pass. $proof: ['code' => the code of the e-mail] or ['old' => the hash of
// the password of now]. $rounds: those of the password of now; the new one takes no fewer than most accounts have.
function player_new_password_job(int $pid, array $proof, string $pass, int $rounds): array
{
    $salt = random_bytes(16);
    $rounds = max(10000, min(2000000, max($rounds, player_typical_iterations())));
    return ['action' => 'newpass', 'account' => $pid] + $proof + ['hash' => hash_pbkdf2('sha256', $pass, $salt, $rounds, 64),
        'salt' => bin2hex($salt), 'iter' => $rounds, 'len' => strlen($pass), 'at' => time()];
}

// the two fields of a new password
function player_new_password_fields(): string
{
    [$min, $max] = PLAYER_PASSWORD_LENGTH;
    $html = '';
    foreach (['pass_new' => 'np_new', 'pass_again' => 'np_again'] as $field => $label) {
        $html .= '<label>' . h(t($label)) . '<input type="password" name="' . $field . '" required minlength="4" maxlength="' . $max
            . '" autocomplete="new-password"' . ($field === 'pass_new' ? ' aria-describedby="np-rules"' : '') . '></label>';
    }
    return $html . '<p class="dim small" id="np-rules">' . h(t('np_rules', $min, $max)) . '</p>';
}

// a password field of the request, as it was typed
function player_password_field(string $name): string
{
    $v = $_POST[$name] ?? null;
    return is_string($v) && strlen($v) <= 256 ? $v : '';
}

// The card of the account's page for whoever signed in with a password of the game: a new one, with the one of now
function player_password_card(string $actionUrl, string $csrf, bool $open): string
{
    $a = $_SESSION['player'] ?? null;
    if (!is_array($a) || ($a['type'] ?? '') !== 'game') return '';
    $html = '<details class="card account-link-card" id="game-password"' . ($open ? ' open' : '') . '><summary>' . site_icon('unlock') . '<strong>'
        . h(t('acc_pass_title')) . '</strong></summary><p class="dim">' . h(t('acc_pass_help')) . '</p>';
    if (rotation_dir((int) $a['sid']) === null) return $html . '<p class="note info">' . site_icon('question') . '<span>'
        . h(t('np_no_exchange', t('acc_pass_command'))) . '</span></p></details>';
    return $html . '<form method="post" class="form account-link-form" action="' . $actionUrl . '">' . $csrf . '<input type="hidden" name="action" value="newpass">'
        . '<div class="account-link-fields"><label>' . h(t('acc_pass_now')) . '<input type="password" name="pass_now" required maxlength="128" autocomplete="current-password"></label>'
        . player_new_password_fields() . '</div><div class="account-link-go"><button class="primary" type="submit">' . site_icon('save') . h(t('np_button')) . '</button></div></form></details>';
}

// The form of that card: the password of now is checked as at a sign-in, the new one goes to the game, and the page that
// waits for its answer opens (pages/mail.php). A refusal comes back as a text.
function player_password_change(): string
{
    $a = $_SESSION['player'] ?? null;
    if (player_current() === null || !is_array($a) || ($a['type'] ?? '') !== 'game') {
        http_response_code(403);
        return t('form_expired');
    }
    $sid = (int) $a['sid'];
    $pid = (int) $a['id'];
    $dir = rotation_dir($sid);
    if ($dir === null) return t('np_no_exchange', t('acc_pass_command'));
    $pass = player_password_field('pass_new');
    $bad = player_new_password_bad($pass, player_password_field('pass_again'), (string) (player_password_candidate($sid, '#' . $pid)['name'] ?? ''));
    if ($bad !== '') {
        http_response_code(422);
        return $bad;
    }
    if (!client_rate_ok('newpass', 10, 600)) {
        http_response_code(429);
        return t('rate_limited');
    }
    $c = null;
    $until = null;
    $now = player_password_field('pass_now');
    $status = player_password_check($sid, '#' . $pid, $now, $c, $until);
    if ($status !== 'ok' || !is_array($c)) {
        http_response_code(match ($status) { 'locked', 'wait' => 429, 'busy' => 503, default => 422 });
        return match ($status) { 'locked' => login_blocked_text($until), 'wait' => t('login_wait'), 'busy' => t('auth_unavailable'), default => t('acc_pass_wrong') };
    }
    $old = hash_pbkdf2('sha256', (string) player_password_bytes($now, (int) $c['codepage']), hex2bin((string) $c['salt']), (int) $c['iterations'], 64);
    $id = rotation_queue($dir, player_new_password_job($pid, ['old' => $old], $pass, (int) $c['iterations']));
    mail_job_note($id, 'pass', $sid, $pid);
    redirect(url(['p' => 'mail', 'op' => 'reset', 's' => $sid, 'a' => $pid, 'job' => $id]));
}
