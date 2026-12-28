<?php
// php tests/website/captcha_csp.php: 7.7.0 (audit WWW-05). A captcha the settings do not ask for, asked because an
// account had many wrong passwords (captcha_force), sets the page's Content-Security-Policy again with the origins of
// its provider, so the browser loads the widget the form shows. Without a provider (no keys) nothing changes.
// No web server: send_csp() (lib/bootstrap.php) is recorded here.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/captcha.php';

$GLOBALS['options'] = ['provider' => 'hcaptcha', 'site' => 'site-key', 'secret' => 'secret-key', 'admin' => false, 'player' => false];
$GLOBALS['policies'] = [];
function site_state_path(string $f): string { return $f; }
function read_json_file(string $path, array $default, int $depth = 8): array { return $GLOBALS['options'] + $default; }
function report_mode(): string { return 'off'; }
function send_csp(string $origins): void { $GLOBALS['policies'][] = $origins; }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES); }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    $GLOBALS['passed'][] = $what;
}

// the policy of the page was set without a provider: no role asks for a captcha
check(captcha_for('admin') === null && captcha_for('player') === null, 'the settings ask for no captcha at login');
// many wrong passwords of an admin: the captcha is asked and the policy allows its provider
captcha_force('admin');
check(captcha_for('admin') !== null, 'the admin login asks for the captcha now');
check($GLOBALS['policies'] === [' https://hcaptcha.com https://*.hcaptcha.com'], 'the policy is set again with the provider of the widget');
// the same for a player, with another provider
$GLOBALS['options']['provider'] = 'turnstile';
captcha_force('player');
check(end($GLOBALS['policies']) === ' https://challenges.cloudflare.com', 'a player login allows the provider of its widget too');
check(str_contains(captcha_widget('player'), 'cf-turnstile'), 'the widget is of the same provider');
foreach (CAPTCHA_PROVIDERS as $name => [, , $field]) {
    $GLOBALS['options']['provider'] = $name;
    check(str_contains(captcha_widget('player'), ' data-field="' . $field . '"'), "$name: the widget names the field of the answer");
}
// no keys: no captcha can be asked, the policy stays as it was
$GLOBALS['options'] = ['provider' => 'turnstile', 'site' => '', 'secret' => '', 'admin' => false, 'player' => false];
$GLOBALS['ZS_CAPTCHA_FORCED'] = [];
$before = count($GLOBALS['policies']);
captcha_force('player');
check(captcha_for('player') === null && count($GLOBALS['policies']) === $before, 'without a provider the policy is not touched');
foreach ($GLOBALS['passed'] as $p) echo "[ OK ] $p\n";
echo "Captcha policy OK\n";
