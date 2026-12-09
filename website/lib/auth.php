<?php
// The admins of the panel: names and password hashes of config.php, a session, a token against
// forged forms and a throttle of failed logins.
declare(strict_types=1);

const LOGIN_TRIES = 5;          // failed logins of one address ...
const LOGIN_WINDOW = 900;       // ... in this many seconds lock it for the rest of them
const ADMIN_IDLE = 7200;        // an admin session ends after this many seconds without a page ...
const ADMIN_LIFETIME = 43200;   // ... and this many seconds after the login in any case

// What the session remembers of the password: a new hash (another password) ends every session of it.
function admin_hash_tag(string $name): string
{
    $hash = (string) (cfg('admins', [])[$name] ?? '');
    return hash_hmac('sha256', $name . "\0" . $hash, 'zitrostats-admin-session');
}

function is_admin(): bool
{
    $n = $_SESSION['admin'] ?? '';
    if (!is_string($n) || $n === '' || !isset(cfg('admins', [])[$n])) return false;
    $now = time();
    $since = (int) ($_SESSION['admin_since'] ?? 0);
    $seen = (int) ($_SESSION['admin_seen'] ?? 0);
    $tag = $_SESSION['admin_tag'] ?? '';
    if ($since <= 0 || $now - $since > ADMIN_LIFETIME || $now - $seen > ADMIN_IDLE
        || !is_string($tag) || !hash_equals(admin_hash_tag($n), $tag)) {
        // Expired or the password changed: forget the admin, keep the rest of the session.
        if (session_status() === PHP_SESSION_ACTIVE) unset($_SESSION['admin'], $_SESSION['admin_since'], $_SESSION['admin_seen'], $_SESSION['admin_tag']);
        return false;
    }
    // Refresh the idle clock at most once a minute (the session may already be closed for writing).
    if ($now - $seen >= 60 && session_status() === PHP_SESSION_ACTIVE) $_SESSION['admin_seen'] = $now;
    static $allowed;
    if ($allowed === null) {
        try {
            $allowed = !val('SELECT 1 FROM zs_web_login_limits WHERE ip=INET6_ATON(?) AND (permanent=1 OR until_at>UNIX_TIMESTAMP())',
                [login_address($_SERVER['REMOTE_ADDR'] ?? '')]);
        } catch (Throwable $e) { $allowed = false; }
    }
    return $allowed;
}

function admin_name(): string
{
    return is_admin() ? (string) $_SESSION['admin'] : '';
}

function require_admin(): void
{
    if (!is_admin()) {
        redirect(url(['p' => 'login']));
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        session_need();
        if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_ok(): bool
{
    $t = $_POST['csrf'] ?? '';
    return is_string($t) && !empty($_SESSION['csrf']) && hash_equals((string) $_SESSION['csrf'], $t);
}

require_once __DIR__ . '/login_security.php';

function login(string $name, string $pass): string
{
    try {
        $result = login_attempt(login_address($_SERVER['REMOTE_ADDR'] ?? ''),$name,$pass);
    } catch (Throwable $e) {
        error_log('ZitroStats: login protection unavailable ('.get_class($e).')');
        http_response_code(503);
        return t('auth_unavailable');
    }
    if ($result !== 'ok') {
        if ($result === 'busy') { http_response_code(503); return t('auth_unavailable'); }
        if ($result === 'wait') { http_response_code(429); return t('login_wait'); }
        if ($result === 'locked') http_response_code(429);
        return t($result === 'locked' ? 'auth_blocked' : 'login_bad');
    }
    session_regenerate_id(true);
    $_SESSION['admin'] = $name;
    $_SESSION['admin_since'] = $_SESSION['admin_seen'] = time();
    $_SESSION['admin_tag'] = admin_hash_tag($name);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return '';
}

function logout(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
}

// 7.5.3: the logout of the panel (its menu): the admin goes, a player signed in on the same browser stays
function admin_logout(): void
{
    unset($_SESSION['admin'], $_SESSION['admin_since'], $_SESSION['admin_seen'], $_SESSION['admin_tag'], $_SESSION['reauth_fails']);
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
