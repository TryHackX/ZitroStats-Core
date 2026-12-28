<?php
// php tests/website/login_limits.php: a blocked address hears for how long, and the captcha of an account with many wrong
// passwords shows before the password is typed again.
declare(strict_types=1);
require __DIR__ . '/common.inc';
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
if (!extension_loaded('apcu')) {
    $GLOBALS['apcu'] = [];
    function apcu_enabled(): bool { return true; }
    function apcu_fetch(string $k) { return $GLOBALS['apcu'][$k] ?? false; }
    function apcu_store(string $k, $v, int $ttl = 0): bool { $GLOBALS['apcu'][$k] = $v; return true; }
    function apcu_delete(string $k): bool { unset($GLOBALS['apcu'][$k]); return true; }
}
function login_policy(): array { return ['tries' => 5, 'window' => 900, 'penalties' => [900, 86400]]; }
function site_state_path(string $name): string { return sys_get_temp_dir() . '/zs-login-test-' . $name; }
function community_wait(int $seconds): string { return $seconds . ' s'; }
function captcha_force(string $role): void { $GLOBALS['forced'][] = $role; }
function session_need(): void {}
// one address of the table zs_web_login_limits and the clock of the database
$GLOBALS['now'] = time();
$GLOBALS['limit'] = null;
function row(string $sql, array $args = []): ?array { return $GLOBALS['limit'] + ['clock' => $GLOBALS['now']]; }
function q(string $sql, array $args = []): void
{
    if (str_starts_with($sql, 'INSERT INTO zs_web_login_limits')) $GLOBALS['limit'] ??= ['permanent' => 0, 'until_at' => 0, 'blocked_log_at' => 0, 'window_start' => 0, 'failures' => 0, 'strikes' => 0];
    if (str_starts_with($sql, 'UPDATE zs_web_login_limits SET failures')) {
        $GLOBALS['limit'] = array_combine(['failures', 'window_start', 'strikes', 'until_at', 'last_at'], array_slice($args, 0, 5)) + $GLOBALS['limit'];
    }
    if (str_starts_with($sql, 'DELETE FROM zs_web_login_limits WHERE ip')) $GLOBALS['limit'] = null;
}
function db(): object
{
    return new class {
        public function beginTransaction(): bool { return true; }
        public function commit(): bool { return true; }
        public function inTransaction(): bool { return false; }
    };
}
$GLOBALS['ZS_LANG'] = 'en';
$words = ['auth_blocked' => 'for good', 'auth_blocked_wait' => 'for another %s'];
function t(string $k, ...$a): string { return sprintf($GLOBALS['words'][$k] ?? $k, ...$a); }
require ZS_ROOT . '/lib/login_security.php';
ob_start();

$try = static function (bool $right, string $account = '') use (&$until): string {
    $until = -1;
    return limited_login('203.0.113.5', static fn(): bool => $right, 'player', $account, null, $until);
};
for ($i = 1; $i <= 4; $i++) same(['bad', null], [$try(false), $until], "wrong password $i");
same(['locked', $GLOBALS['now'] + 900], [$try(false), $until], 'the fifth one blocks the address, and says until when');
same('for another 900 s', login_blocked_text($until), 'the words of it');
$GLOBALS['now'] += 100;
same(['locked', $GLOBALS['now'] + 800], [$try(true), $until], 'a try during the block hears its end');
$GLOBALS['now'] += 800;
same(['ok', null], [$try(true), $until], 'the end of the block');
$GLOBALS['limit']['permanent'] = 1;
same(['locked', 0, 'for good'], [$try(true), $until, login_blocked_text($until)], 'an address blocked for good');
$GLOBALS['limit'] = null;

// the captcha: not for a few wrong passwords, then on every opening of the form until the count is over
session_start();
register_shutdown_function('session_destroy');
$_SESSION = [];
$account = login_account_key('player', '0|Somebody');
$shows = static function (): bool {
    $GLOBALS['forced'] = [];
    login_captcha_draw('player');
    return $GLOBALS['forced'] === ['player'];
};
for ($i = 1; $i < LOGIN_ACCOUNT_FREE; $i++) login_account_result($account, false);
login_captcha_mark('player', $account);
check(!$shows(), 'a few wrong passwords ask nothing');
login_account_result($account, false);
login_captcha_mark('player', $account);
check($shows() && $shows(), 'the form has it before the next try');
$_SESSION['captcha_due']['player'] -= LOGIN_ACCOUNT_WINDOW;
check(!$shows(), 'an hour later the form is without it');
login_captcha_mark('admin', $account);
check(!$shows() && isset($_SESSION['captcha_due']['admin']), 'the panel and the players have it apart');
login_captcha_mark('player', $account);
require ZS_ROOT . '/lib/player_auth.php';
player_set_session(['type' => 'game']);
check(!$shows() && isset($_SESSION['captcha_due']['admin']), 'a sign-in ends it');
array_map('unlink', glob(sys_get_temp_dir() . '/zs-login-test-login-slot-*.lock'));
ob_end_clean();
echo "Limits of the sign-in OK\n";
