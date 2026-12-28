<?php
// php tests/website/admin_ban_network.php: 7.7.0 (audit WWW-01). A penalty or a ban is kept under login_limit_key (an
// IPv4 address, or the /64 network of an IPv6 one); an open admin session looks it up under the same key, so it ends at
// its next page once its network is banned. No database: val() answers from a list of banned keys.
declare(strict_types=1);

require __DIR__ . '/common.inc';
$GLOBALS['ZS_CFG'] = ['admins' => ['Alice' => password_hash('pw', PASSWORD_BCRYPT, ['cost' => 4])]];
function cfg(string $k, $d = null) { return $GLOBALS['ZS_CFG'][$k] ?? $d; }
$GLOBALS['banned'] = [];
$GLOBALS['asked'] = [];
function val(string $sql, array $args = [])
{
    if (strpos($sql, 'zs_web_login_limits') === false) throw new RuntimeException('not the query of the limits');
    $GLOBALS['asked'][] = $args[0];
    return in_array($args[0], $GLOBALS['banned'], true) ? 1 : null;
}
function t(string $k): string { return $k; }
require __DIR__ . '/../../website/lib/auth.php';                    // also loads login_security.php
session_start();
register_shutdown_function('session_destroy');

$key = static fn(string $remote): string => login_limit_key(login_address($remote));

// the keys: one /64 is one key, another /64 another, IPv4 stays, IPv4 mapped into IPv6 is the IPv4 address
check($key('2001:db8:1:2::1') === '2001:db8:1:2::' && $key('2001:db8:1:2:ffff:ffff:ffff:fffe') === '2001:db8:1:2::', 'two addresses of one /64 share the key');
check($key('2001:db8:1:3::1') === '2001:db8:1:3::', 'another /64 has another key');
check($key('192.0.2.10') === '192.0.2.10', 'an IPv4 address is its own key');
check($key('::ffff:192.0.2.10') === '192.0.2.10', 'IPv4 mapped into IPv6 is the IPv4 key');

// the lookup of a session uses the key the penalty was written with
$GLOBALS['banned'] = ['2001:db8:1:2::', '192.0.2.10'];
check(login_address_blocked('2001:db8:1:2:abcd::7'), 'an address inside a banned /64 is blocked');
check(!login_address_blocked('2001:db8:1:3::7'), 'an address of another /64 is not');
check(login_address_blocked('192.0.2.10'), 'a banned IPv4 address is blocked');
check(login_address_blocked('::ffff:192.0.2.10'), 'the same address mapped into IPv6 is blocked');
check(!login_address_blocked('192.0.2.11'), 'another IPv4 address is not');
$threw = false;
try { login_address_blocked('not an address'); } catch (InvalidArgumentException $e) { $threw = true; }
check($threw, 'a broken address is refused (is_admin counts that as blocked)');

// an admin session of the panel from inside the banned /64 ends
$now = time();
$_SESSION = ['admin' => 'Alice', 'admin_since' => $now, 'admin_seen' => $now, 'admin_tag' => admin_hash_tag('Alice')];
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:abcd::7';
$GLOBALS['asked'] = [];
check(!is_admin(), 'an admin session inside a banned /64 is no admin any more');
check($GLOBALS['asked'] === ['2001:db8:1:2::'], 'the session asked for the /64 key');

echo "Admin ban of a network OK\n";
