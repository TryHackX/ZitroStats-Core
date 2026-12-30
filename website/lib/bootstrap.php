<?php
// Loads the configuration, starts the session, sends the security headers and pulls in the rest.
declare(strict_types=1);

define('ZS_WEB_VERSION', '7.32.2');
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
    // not array_merge: it gives a name of digits only another key
    $GLOBALS['ZS_CFG']['admins'] = array_replace((array) ($GLOBALS['ZS_CFG']['admins'] ?? []), (array) (require $adminsFile));
}

// A JSON file the site keeps (a list, a setting) read for display: a damaged or unreadable one is logged
// and read as its default, so it costs its own feature and not every page, nor the admin login that
// repairs it. A write that reads first (a registry) keeps json_decode's exception, so a damaged file
// is never overwritten with a near-empty one.
function read_json_file(string $path, array $default = [], int $depth = 64): array
{
    if (!is_file($path)) return $default;
    try {
        $data = file_get_contents($path);
        $value = $data === false ? null : json_decode($data, true, $depth, JSON_THROW_ON_ERROR);
        if (is_array($value)) return $value;
    } catch (Throwable $e) {
        // logged below
    }
    error_log('ZitroStats website: ' . basename($path) . ' is damaged or unreadable, its defaults are used');
    return $default;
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
require __DIR__ . '/json_answers.php';
require __DIR__ . '/lang.php';
require __DIR__ . '/list_search.php';
require __DIR__ . '/charts.php';
require __DIR__ . '/site_settings.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/player_auth.php';
require __DIR__ . '/captcha.php';
require __DIR__ . '/run_community.php';
require __DIR__ . '/map_reports.php';
require __DIR__ . '/map_reset.php';
require __DIR__ . '/server_ops.php';
require __DIR__ . '/game_settings.php';
require __DIR__ . '/climb_points.php';
require __DIR__ . '/run_review.php';
require __DIR__ . '/assets.php';
require __DIR__ . '/music.php';
require __DIR__ . '/thumb.php';
require __DIR__ . '/pms.php';
require __DIR__ . '/zipstream.php';
require __DIR__ . '/allmaps.php';
require __DIR__ . '/community.php';
require __DIR__ . '/rights.php';
require __DIR__ . '/favorites.php';
require __DIR__ . '/ratings_members.php';
require __DIR__ . '/community_lists.php';
require __DIR__ . '/requests.php';
require __DIR__ . '/notify.php';
require __DIR__ . '/lists.php';
require __DIR__ . '/list_names.php';
require __DIR__ . '/social.php';
require __DIR__ . '/tiers.php';
require_once __DIR__ . '/map_ratings.php';
require __DIR__ . '/stats.php';
require_once __DIR__ . '/player_names.php';
require __DIR__ . '/climb_history.php';
require __DIR__ . '/run_parts.php';
require __DIR__ . '/map_parts.php';
require __DIR__ . '/layout.php';
require __DIR__ . '/rotation.php';
require __DIR__ . '/map_files.php';
require __DIR__ . '/uploads.php';
require __DIR__ . '/follows.php';
require __DIR__ . '/profile_links.php';
require __DIR__ . '/server_live.php';
require __DIR__ . '/webchat.php';
require __DIR__ . '/webcmd_words.php';
require __DIR__ . '/webcmd.php';
require __DIR__ . '/webcmd_offer.php';
// comments, messages, friends, blocks and reports of contents
require __DIR__ . '/richtext.php';
require __DIR__ . '/people.php';
require __DIR__ . '/comments.php';
require __DIR__ . '/messages.php';
require __DIR__ . '/content_reports.php';
require __DIR__ . '/social_merge.php';
// the profiles of the game of each member, for the game's message notices; the sounds of the notifications
require __DIR__ . '/member_profiles.php';
require __DIR__ . '/sounds.php';
// the e-mails of the website and of the game (zs_web_mail, tools/mail-worker.php)
require __DIR__ . '/mail.php';
require __DIR__ . '/player_password.php';
// the types of notifications a member receives and hears; what happens to a member's things
require __DIR__ . '/notify_prefs.php';
require __DIR__ . '/notify_events.php';
// the fight log (zs_fights of the library)
require __DIR__ . '/fightlog.php';
// the teleports and launch pads of the climb maps (tools/tele.sql)
require __DIR__ . '/tele.php';
// the window of what can be changed about a map
require __DIR__ . '/map_change.php';
require __DIR__ . '/menu.php';

// no inline script anywhere: the pages pass their data in data- attributes
// (a map's report, the package form of All maps)
$challengeRole=['account'=>'player','login'=>'admin','run'=>'report','map'=>'report','maplist'=>'upload','allmaps'=>'upload'][is_string($_GET['p'] ?? null)?$_GET['p']:''] ?? '';
$challenge=$challengeRole!=='' ? captcha_for($challengeRole) : null;
// a function, sent again below for the pages of the panel whose password asked again has a captcha
function send_csp(string $origins): void
{
    header("Content-Security-Policy: default-src 'self'; script-src 'self'$origins; style-src 'self'$origins; img-src 'self' data:$origins; "
        . "connect-src 'self'$origins; frame-src 'self'$origins; frame-ancestors 'none'; base-uri 'none'; form-action 'self'"
        . (($_GET['p'] ?? '') === 'account' ? ' https://steamcommunity.com' : ''));
}
send_csp($challenge ? ' '.CAPTCHA_PROVIDERS[$challenge['provider']][5] : '');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');
header('Cross-Origin-Opener-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');

// the session of this visitor, started when a page needs it (the code of a form, a sign-in, the code of a
// report); false once it cannot start any more (the page went out)
function session_need(): bool
{
    if (session_status() === PHP_SESSION_ACTIVE) return true;
    if (headers_sent()) return false;
    session_start();
    header('Cache-Control: private, no-store');
    return session_status() === PHP_SESSION_ACTIVE;
}

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
// Browsers that once reached the site over HTTPS keep using it (only sent over HTTPS, as the standard asks).
if ($secure) header('Strict-Transport-Security: max-age=15552000');
if (defined('ZS_FONT_REQUEST') && ZS_FONT_REQUEST) {
    serve_icon_font();
    exit;
}
$api = get_str('p',20) === 'api' ? get_str('f',10) : '';
$publicAsset = $api === 'asset' && get_str('kind',10) !== 'demo';
if ($publicAsset || in_array($api,['geo','replay','demo','thumb','heat','motion','mapframe','music','sound'],true)) {
    // These responses depend only on public game data. Never attach a session cookie to shared media.
    lang_init(false);
    return;
}
// A player stays signed in for a day (player_set_session), so the file of a session must not go after PHP's 24 minutes;
// how long an admin stays is up to is_admin.
ini_set('session.gc_maxlifetime','86400');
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
// the caching headers are the site's own (a page of a guest may stay in the browser a minute, see page_head)
session_cache_limiter('');
// A visitor without a session cookie gets no session until a page needs one (session_need: the code of a form,
// a sign-in, the code of a report): robots leave no session files behind and pages of guests may be cached.
// The counter of watched runs (runview) is a POST that needs none.
if (isset($_COOKIE[session_name()]) || (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && $api !== 'runview')
    || in_array(get_str('p', 20), ['login', 'logout', 'admin', 'account'], true)) {
    session_start();
    header('Cache-Control: private, no-store');
}
// the pages of the panel that ask the password again (admin_reauth_fields) allow the provider of its captcha,
// only while one is asked (the admin login asks one, a wrong password of this session, an account with many)
if (get_str('p', 20) === 'admin' && in_array(get_str('a', 12), ['data', 'gamesettings', 'security', 'mail', 'submissions', 'lost', 'af', 'afsettings', 'afsystem'], true)
    && ($reauthChallenge = admin_reauth_captcha()) !== null) {
    send_csp(' ' . CAPTCHA_PROVIDERS[$reauthChallenge['provider']][5]);
}

lang_init();
