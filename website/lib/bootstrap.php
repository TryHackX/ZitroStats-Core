<?php
// Loads the configuration, starts the session, sends the security headers and pulls in the rest.
declare(strict_types=1);

define('ZS_WEB_VERSION', '6.1.0');
define('ZS_ROOT', dirname(__DIR__));

// config.php next to index.php, or anywhere outside the web root through the environment
$cfgFile = getenv('ZS_WEB_CONFIG') ?: ZS_ROOT . '/config.php';
if (!is_file($cfgFile)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "ZitroStats website: config.php is missing.\nCopy config.sample.php to config.php and fill it in (README.md).\n";
    exit;
}
$GLOBALS['ZS_CFG'] = require $cfgFile;
// the admins tools/set-admin.php keeps next to config.php join the ones of config.php
$adminsFile = dirname($cfgFile) . '/admins.php';
if (is_file($adminsFile)) {
    $GLOBALS['ZS_CFG']['admins'] = array_merge((array) ($GLOBALS['ZS_CFG']['admins'] ?? []), (array) (require $adminsFile));
}

require __DIR__ . '/servers.php';

function cfg(string $key, $default = null)
{
    if ($key === 'servers') return array_map(static fn($row) => $row['name'], registered_servers());
    return $GLOBALS['ZS_CFG'][$key] ?? $default;
}

date_default_timezone_set((string) cfg('timezone', 'UTC'));
ini_set('display_errors', '0');

require __DIR__ . '/db.php';
require __DIR__ . '/util.php';
require __DIR__ . '/lang.php';
require __DIR__ . '/site_settings.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/player_auth.php';
require __DIR__ . '/captcha.php';
require __DIR__ . '/run_community.php';
require __DIR__ . '/run_review.php';
require __DIR__ . '/assets.php';
require __DIR__ . '/thumb.php';
require __DIR__ . '/stats.php';
require __DIR__ . '/layout.php';
require __DIR__ . '/rotation.php';
require __DIR__ . '/server_live.php';

// no inline script anywhere: the pages pass their data in data- attributes
$challengeRole=['account'=>'player','login'=>'admin','run'=>'report','maplist'=>'upload'][is_string($_GET['p'] ?? null)?$_GET['p']:''] ?? '';
$challenge=$challengeRole!=='' ? captcha_for($challengeRole) : null;
$origins=$challenge ? ' '.CAPTCHA_PROVIDERS[$challenge['provider']][5] : '';
header("Content-Security-Policy: default-src 'self'; script-src 'self'$origins; style-src 'self'$origins; img-src 'self' data:$origins; "
    . "connect-src 'self'$origins; frame-src 'self'$origins; frame-ancestors 'none'; base-uri 'none'; form-action 'self'"
    . (($_GET['p'] ?? '') === 'account' ? ' https://steamcommunity.com' : ''));
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');
header('Cross-Origin-Opener-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
// Browsers that once reached the site over HTTPS keep using it (only sent over HTTPS, as the standard asks).
if ($secure) header('Strict-Transport-Security: max-age=15552000');
if (defined('ZS_FONT_REQUEST') && ZS_FONT_REQUEST) {
    serve_icon_font();
    exit;
}
$api = get_str('p',20) === 'api' ? get_str('f',10) : '';
$publicAsset = $api === 'asset' && get_str('kind',10) !== 'demo';
if ($publicAsset || in_array($api,['geo','replay','demo','thumb','heat','motion','mapframe'],true)) {
    // These responses depend only on public game data. Never attach a session cookie to shared media.
    lang_init(false);
    return;
}
ini_set('session.use_strict_mode','1');
ini_set('session.use_only_cookies','1');
session_name('zsweb');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => base_path(),
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

lang_init();
