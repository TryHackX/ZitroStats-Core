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

session_start();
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

$_SESSION = $fresh;
$GLOBALS['ZS_CFG']['admins']['Alice'] = password_hash('new password', PASSWORD_BCRYPT, ['cost' => 10]);
check('a new password ends the sessions of the old one', !is_admin());

$_SESSION = ['admin' => 'Mallory', 'admin_since' => $now, 'admin_seen' => $now, 'admin_tag' => 'x'];
check('a name that is no admin never counts', !is_admin());

// the refusal of an unknown name costs the same as a wrong password of a known one
$GLOBALS['ZS_CFG']['admins'] = ['Alice' => password_hash('pw', PASSWORD_BCRYPT, ['cost' => 11])];
$dummy = login_dummy_hash(cfg('admins'));
$info = password_get_info($dummy);
check('the dummy hash has the cost of the real ones', ($info['options']['cost'] ?? 0) === 11);

exit($fail ? 1 : 0);
