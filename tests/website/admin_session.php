<?php
// php tests/website/admin_session.php: the rules of an admin session (lib/auth.php) and the
// constant-time refusal of an unknown admin (lib/login_security.php), without a database.
declare(strict_types=1);

require __DIR__ . '/common.inc';
$GLOBALS['ZS_CFG'] = ['admins' => ['Alice' => password_hash('correct horse', PASSWORD_BCRYPT, ['cost' => 10])]];
function cfg(string $k, $d = null) { return $GLOBALS['ZS_CFG'][$k] ?? $d; }
function val(string $sql, array $args = []) { return null; }        // no address is banned
function t(string $k): string { return $k; }
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../website/lib/auth.php';                    // also loads login_security.php

ob_start();         // a sign-out renews the session, which it cannot after the first line printed
session_start();
register_shutdown_function('session_destroy');
$now = time();
$fresh = ['admin' => 'Alice', 'admin_since' => $now, 'admin_seen' => $now, 'admin_tag' => admin_hash_tag('Alice')];

$_SESSION = $fresh;
check(is_admin(), 'a fresh admin session counts');

$_SESSION = $fresh; $_SESSION['admin_seen'] = $now - ADMIN_IDLE - 1;
check(!is_admin() && !isset($_SESSION['admin']), 'an idle session ends');

$_SESSION = $fresh; $_SESSION['admin_since'] = $now - ADMIN_LIFETIME - 1;
check(!is_admin(), 'a session ends after its lifetime even when active');

$_SESSION = $fresh; unset($_SESSION['admin_tag']);
check(!is_admin(), 'a session from before the update (no tag) needs a new login');

// the full view of the AntiFake panel and its searches belong to one sign-in
require __DIR__ . '/../../website/lib/antifake.php';
$masks = ['mask_default' => true];
$GLOBALS['ZS_CFG']['admins']['Bob'] = $GLOBALS['ZS_CFG']['admins']['Alice'];
$_SESSION = $fresh;
af_reveal_on(30);
$_SESSION['af_search'] = ['0123456789abcdef' => ['q' => 'S1', 'in' => 'steam', 't' => $now]];
check(af_reveal_active($masks), 'the full view is on for the admin who switched it on');
$kept = $_SESSION;
admin_logout();
check(!isset($_SESSION['af_search']), 'a sign-out takes the searches along');
foreach (['Bob' => 0, 'Alice' => 5] as $name => $later) {
    // the session as it was, only the sign-in is another one
    $_SESSION = ['admin' => $name, 'admin_since' => $now + $later, 'admin_tag' => admin_hash_tag($name)] + $kept;
    check(is_admin() && !af_reveal_active($masks), "signed in again as $name: masked");
}
$_SESSION = $kept;
check(af_reveal_active($masks), 'and the first sign-in still has it');

$_SESSION = $fresh;
$GLOBALS['ZS_CFG']['admins']['Alice'] = password_hash('new password', PASSWORD_BCRYPT, ['cost' => 10]);
check(!is_admin(), 'a new password ends the sessions of the old one');

$_SESSION = ['admin' => 'Mallory', 'admin_since' => $now, 'admin_seen' => $now, 'admin_tag' => 'x'];
check(!is_admin(), 'a name that is no admin never counts');

$admins = ['Alice' => password_hash('pw', PASSWORD_BCRYPT, ['cost' => 11])];
check(admin_password_matches($admins,'Alice','pw'), 'configured admin credentials match');
check(!admin_password_matches($admins,'Alice','different'), 'a different password is refused');
check(!admin_password_matches($admins,'Bob','pw'), 'the password alone cannot authenticate an unknown name');
check(!admin_password_matches([],'Alice','pw'), 'an empty admin registry refuses login');

echo "Admin session OK\n";
