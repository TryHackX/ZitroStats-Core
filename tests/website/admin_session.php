<?php
// php tests/website/admin_session.php: the rules of an admin session (lib/auth.php) and the
// constant-time refusal of an unknown admin (lib/login_security.php), without a database.
declare(strict_types=1);

$GLOBALS['ZS_CFG'] = ['admins' => ['Alice' => password_hash('correct horse', PASSWORD_BCRYPT, ['cost' => 10])]];
function cfg(string $k, $d = null) { return $GLOBALS['ZS_CFG'][$k] ?? $d; }
function val(string $sql, array $args = []) { return null; }        // no address is banned
function t(string $k): string { return $k; }
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../website/lib/auth.php';                    // also loads login_security.php

$fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? '[ OK ] ' : '[FAIL] ') . $name . "\n"; if (!$ok) $fail++; }

ob_start();         // a sign-out renews the session, which it cannot after the first line printed
session_start();
register_shutdown_function('session_destroy');
$now = time();
$fresh = ['admin' => 'Alice', 'admin_since' => $now, 'admin_seen' => $now, 'admin_tag' => admin_hash_tag('Alice')];

$_SESSION = $fresh;
check('a fresh admin session counts', is_admin());

$_SESSION = $fresh; $_SESSION['admin_seen'] = $now - ADMIN_IDLE - 1;
check('an idle session ends', !is_admin() && !isset($_SESSION['admin']));

$_SESSION = $fresh; $_SESSION['admin_since'] = $now - ADMIN_LIFETIME - 1;
check('a session ends after its lifetime even when active', !is_admin());

$_SESSION = $fresh; unset($_SESSION['admin_tag']);
check('a session from before the update (no tag) needs a new login', !is_admin());

// the full view of the AntiFake panel and its searches belong to one sign-in
require __DIR__ . '/../../website/lib/antifake.php';
$masks = ['mask_default' => true];
$GLOBALS['ZS_CFG']['admins']['Bob'] = $GLOBALS['ZS_CFG']['admins']['Alice'];
$_SESSION = $fresh;
af_reveal_on(30);
$_SESSION['af_search'] = ['0123456789abcdef' => ['q' => 'S1', 'in' => 'steam', 't' => $now]];
check('the full view is on for the admin who switched it on', af_reveal_active($masks));
$kept = $_SESSION;
admin_logout();
check('a sign-out takes the searches along', !isset($_SESSION['af_search']));
foreach (['Bob' => 0, 'Alice' => 5] as $name => $later) {
    // the session as it was, only the sign-in is another one
    $_SESSION = ['admin' => $name, 'admin_since' => $now + $later, 'admin_tag' => admin_hash_tag($name)] + $kept;
    check("signed in again as $name: masked", is_admin() && !af_reveal_active($masks));
}
$_SESSION = $kept;
check('and the first sign-in still has it', af_reveal_active($masks));

$_SESSION = $fresh;
$GLOBALS['ZS_CFG']['admins']['Alice'] = password_hash('new password', PASSWORD_BCRYPT, ['cost' => 10]);
check('a new password ends the sessions of the old one', !is_admin());

$_SESSION = ['admin' => 'Mallory', 'admin_since' => $now, 'admin_seen' => $now, 'admin_tag' => 'x'];
check('a name that is no admin never counts', !is_admin());

$admins = ['Alice' => password_hash('pw', PASSWORD_BCRYPT, ['cost' => 11])];
check('configured admin credentials match', admin_password_matches($admins,'Alice','pw'));
check('a different password is refused', !admin_password_matches($admins,'Alice','different'));
check('the password alone cannot authenticate an unknown name', !admin_password_matches($admins,'Bob','pw'));
check('an empty admin registry refuses login', !admin_password_matches([],'Alice','pw'));

exit($fail ? 1 : 0);
