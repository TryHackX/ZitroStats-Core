<?php
// php tests/website/player_password.php: 7.28.0, a new password for an account of the game set on the website
// (lib/player_password.php, pages/mail.php): the rules are those of the game, the job for the game holds the hash and never the
// password, every answer of the game has its words, the card shows to whoever signed in with a password of the game only.
declare(strict_types=1);
require __DIR__ . '/common.inc';

const ROOT = __DIR__ . '/../../website/';
$GLOBALS['ZS_CFG'] = [];
$GLOBALS['exchange'] = [1 => '/srv/exchange'];
$GLOBALS['rate'] = true;
$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
function cfg(string $k, $default = null) { return $default; }
// how the pages read their address: the functions of the website themselves
foreach (['get_str', 'get_int'] as $f) {
    preg_match('/^function ' . $f . '\(.*?^}/ms', aft_source(ROOT . 'lib/util.php'), $m);
    eval($m[0]);
}
function csrf_field(): string { return '<csrf>'; }
function csrf_ok(): bool { return true; }
function page_head(string $title): void {}
function page_foot(): void {}
function registered_servers(): array { return [1 => ['name' => 'Climb']]; }
function profile_move_confirm(int $sid, int $from, int $into, int $expires, bool $known, string $token, bool $go, ?array &$info = null): string
{
    $GLOBALS['asked'] = [$sid, $from, $into, $expires, $known, $token, $go];
    $info = ['server' => 'Climb', 'from' => $from, 'into' => $into, 'from_name' => 'Old <b>', 'into_name' => 'New'];
    return $go ? 'sent' : 'ok';
}
function rotation_dir(int $sid): ?string { return $GLOBALS['exchange'][$sid] ?? null; }
function rotation_queue(string $dir, array $job): string { $GLOBALS['queued'] = [$dir, $job]; return str_repeat('a', 32); }
function client_rate_ok(string $what, int $limit, int $seconds, string $who = ''): bool { return $GLOBALS['rate']; }
function player_typical_iterations(): int { return 100000; }
function player_password_candidate(int $sid, string $login): ?array { return $GLOBALS['account']; }
function player_password_bytes(string $pass, int $codepage): ?string { return $pass; }
function player_password_check(int $sid, string $login, string $pass, ?array &$c, ?int &$until = null): string
{
    $c = $pass === 'oldpass11' ? $GLOBALS['account'] : null;
    return $c === null ? 'bad' : 'ok';
}
function player_current(): ?array { return $_SESSION['player'] ?? null; }
function player_set_session(?array $a): void { unset($_SESSION['player']); }
function site_icon(string $k): string { return ''; }
function login_blocked_text(?int $until): string { return 'blocked'; }
function url(array $p = []): string { return 'index.php?' . http_build_query($p); }
final class Gone extends RuntimeException {}
// the website ends here; the page catches what goes wrong while it asks the game, so the address is noted too
function redirect(string $to): void { $GLOBALS['went'] = $to; throw new Gone($to); }
require ROOT . 'lib/lang.php';
if (!function_exists('h')) { function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); } }
require ROOT . 'lib/mail.php';
require ROOT . 'lib/player_password.php';
// the account's page sends its form without this one
check(!function_exists('page_mail') && function_exists('mail_job_note'), 'the account\'s page has all it needs without pages/mail.php');

// ---- the rules: those of TIdentityManager.ValidPassword, with the same list of easy ones
$pas = aft_source(__DIR__ . '/../../source_dll/zs_identity.pas');
preg_match('/COMMON_PASSWORDS: array\[0\.\.(\d+)\] of AnsiString = \(([^)]*)\)/', $pas, $m);
preg_match_all("/'([^']*)'/", $m[2], $words);
same($words[1], PLAYER_EASY_PASSWORDS, 'the easy passwords are those of the game');
same((int) $m[1] + 1, count(PLAYER_EASY_PASSWORDS), 'all of them');
foreach (['' => 'np_length', 'abc' => 'np_length', str_repeat('ab', 11) => 'np_length', 'has ło12' => 'np_chars', 'ab cd12' => 'np_chars', "abcd12\n" => 'np_chars',
          'Marynarz' => 'np_name', 'marynarz' => 'np_name', 'aaaaaaaa' => 'np_easy', 'Qwerty123' => 'np_easy', 'goodpass7' => ''] as $pass => $key) {
    $want = $key === '' ? '' : ($key === 'np_length' ? t($key, ...PLAYER_PASSWORD_LENGTH) : t($key));
    same($want, player_new_password_bad((string) $pass, (string) $pass, 'Marynarz'), json_encode($pass) . ': ' . ($key ?: 'good'));
}
same(t('np_differ'), player_new_password_bad('goodpass7', 'goodpass8', ''), 'the two fields have to be the same');
preg_match_all('/^\s*C\.(Min|Max)PasswordLength := (\d+);/m', aft_source(__DIR__ . '/../../source_dll/zs_config.pas'), $m);
same(PLAYER_PASSWORD_LENGTH, array_map('intval', $m[2]), 'the lengths are those of a new installation');

// ---- the job: a hash the game takes, no password
$job = player_new_password_job(42, ['code' => 'ABCdef123456'], 'goodpass7', 0);
same(['newpass', 42, 'ABCdef123456', 100000, 9], [$job['action'], $job['account'], $job['code'], $job['iter'], $job['len']], 'the job of a reset');
check(preg_match('/^[a-f0-9]{64}$/D', $job['hash']) === 1 && preg_match('/^[a-f0-9]{32}$/D', $job['salt']) === 1, 'hash and salt as the game writes them');
same(hash_pbkdf2('sha256', 'goodpass7', hex2bin($job['salt']), 100000, 64), $job['hash'], 'PBKDF2 of the password');
check(!str_contains(json_encode($job), 'goodpass7'), 'the password is not in the job');
check($job['salt'] !== player_new_password_job(42, ['code' => 'x'], 'goodpass7', 0)['salt'], 'a new salt each time');
same(150000, player_new_password_job(42, ['code' => 'x'], 'goodpass7', 150000)['iter'], 'never fewer rounds than the password of now has');

// ---- the words for the answers of the game
require ROOT . 'pages/mail.php';
$typed = '/resetpass X <new> <new>';
foreach (['changed' => 'ok', 'wrong' => 'bad', 'expired' => 'bad', 'none' => 'warn', 'unknown' => 'bad', 'locked' => 'bad', 'timeout' => 'warn', 'busy' => 'warn',
          'length 8 16' => 'bad', '<b>' => 'warn'] as $word => $kind) {
    foreach (['reset', 'pass'] as $op) {
        [$k, $text] = mail_job_words($op, (string) $word, $typed);
        check($k === $kind && $text !== '' && !str_contains($text, 'np_') && !str_contains($text, 'mv_') && !str_contains($text, '%'), "$op, $word: $text");
    }
}
check(str_contains(mail_job_words('reset', 'length 8 16', $typed)[1], '8') && str_contains(mail_job_words('reset', 'length 8 16', $typed)[1], '16'), 'the lengths of the server are named');
same(['ok', t('mv_verified')], mail_job_words('verify', 'verified', '/verifyemail X'), 'the address of an account, as before');
// ---- the pages behind the buttons of the e-mails read their links whole
$page = static function (array $get, array $post = []): string {
    $_GET = $get;
    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    ob_start();
    try {
        page_mail();
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
};
$link = ['p' => 'mail', 'op' => 'move', 's' => '1', 'f' => '42', 'i' => '77', 'e' => '1798589990', 'k' => '1', 't' => str_repeat('ab', 20)];
$html = $page($link);
same([1, 42, 77, 1798589990, true, str_repeat('ab', 20), false], $GLOBALS['asked'], 'the page of a move: every part of its link, and nothing moves by opening it');
check(str_contains($html, h('index.php?' . http_build_query($link))) && str_contains($html, '<csrf>') && !str_contains($html, '<b>') && str_contains($html, '#42'), 'it asks for a click on the same link');
check(str_contains($page($link, ['csrf' => 'x']), h(t('mm_done', 'Old <b>', 42, 'New', 77))) && $GLOBALS['asked'][6] === true, 'the click moves the account');
$GLOBALS['account'] = ['server_id' => 1, 'profile_id' => 42, 'account_id' => 7, 'account_stamp' => 'stamp', 'salt' => str_repeat('ab', 16), 'iterations' => 1000, 'codepage' => 65001, 'name' => 'Marynarz'];
$link = ['p' => 'mail', 'op' => 'reset', 's' => '1', 'a' => '42', 'c' => 'ABCdef123456'];
$html = $page($link);
check(str_contains($html, h(t('np_intro', 42, 'Marynarz', 'Climb'))) && substr_count($html, 'type="password"') === 2 && !isset($GLOBALS['queued']), 'the page of a reset: whose account, two fields, nothing sent yet');
check(str_contains($page($link, ['pass_new' => 'goodpass7', 'pass_again' => 'goodpass8']), h(t('np_differ'))) && !isset($GLOBALS['queued']), 'two different passwords: nothing sent');
$page($link, ['pass_new' => 'goodpass7', 'pass_again' => 'goodpass7']);
check(str_contains($GLOBALS['went'], 'job=' . str_repeat('a', 32)) && $GLOBALS['queued'][1]['code'] === 'ABCdef123456' && $GLOBALS['queued'][1]['account'] === 42, 'the code goes to the game with the new password');
foreach ([['a' => '0'], ['c' => 'a b'], ['s' => '9']] as $change) check(str_contains($page($change + $link), h(t('mv_bad'))), 'a link that is not whole: ' . json_encode($change));
$GLOBALS['exchange'] = [];
check(str_contains($page($link), '/resetpass ABCdef123456 '), 'a server without the exchange: the command with the code');
$GLOBALS['exchange'] = [1 => '/srv/exchange'];
$_GET = $_POST = [];

// what the worker lets through is what the page knows
$py = aft_source(__DIR__ . '/../../tools/map_rotation.py');
preg_match('/^NEWPASS_ANSWERS = \(([^)]*)\)/m', $py, $m);
preg_match_all("/'([a-z]+)'/", $m[1], $words);
foreach ($words[1] as $w) check($w === 'busy' || mail_job_words('reset', $w, $typed) !== mail_job_words('reset', 'busy', $typed), "the answer $w has words of its own");

// ---- the card of the account's page
$GLOBALS['account'] = ['server_id' => 1, 'profile_id' => 42, 'account_id' => 7, 'account_stamp' => 'stamp', 'salt' => str_repeat('ab', 16), 'iterations' => 1000, 'codepage' => 65001, 'name' => 'Marynarz'];
same('', player_password_card('x', '', false), 'nobody signed in: no card');
$_SESSION['player'] = ['type' => 'steam', 'steam' => '1'];
same('', player_password_card('x', '', false), 'signed in with Steam: no card');
$_SESSION['player'] = ['type' => 'game', 'sid' => 1, 'id' => 42];
$card = player_password_card('index.php?p=account', '<csrf>', false);
check(str_contains($card, 'name="pass_now"') && str_contains($card, 'name="pass_new"') && str_contains($card, 'name="pass_again"') && str_contains($card, '<csrf>')
    && str_contains($card, 'value="newpass"'), 'a password of the game: the card with its three fields');
$GLOBALS['exchange'] = [];
check(!str_contains(player_password_card('x', '', false), '<form') && str_contains(player_password_card('x', '', false), '/changepass'), 'a server without the exchange: the command of the game instead');
$GLOBALS['exchange'] = [1 => '/srv/exchange'];

// ---- its form
$send = static function (string $now, string $new, string $again): string {
    $_POST = ['pass_now' => $now, 'pass_new' => $new, 'pass_again' => $again];
    $GLOBALS['queued'] = null;
    return player_password_change();
};
same(t('np_differ'), $send('oldpass11', 'goodpass7', 'goodpass8'), 'a mistyped new password');
same(t('acc_pass_wrong'), $send('nopass11', 'goodpass7', 'goodpass7'), 'the password of now is asked for');
same(null, $GLOBALS['queued'], 'nothing went to the game');
$GLOBALS['rate'] = false;
same(t('rate_limited'), $send('oldpass11', 'goodpass7', 'goodpass7'), 'not too often');
$GLOBALS['rate'] = true;
$to = '';
try {
    $send('oldpass11', 'goodpass7', 'goodpass7');
} catch (Gone $e) {
    $to = $e->getMessage();
}
check(str_contains($to, 'op=reset') && str_contains($to, 'a=42') && str_contains($to, 'job=' . str_repeat('a', 32)), 'the page that waits for the game opens');
[$dir, $job] = $GLOBALS['queued'];
same(['/srv/exchange', 42, hash_pbkdf2('sha256', 'oldpass11', hex2bin(str_repeat('ab', 16)), 1000, 64)], [$dir, $job['account'], $job['old']], 'the hash of the password of now goes along');
check(!isset($job['code']) && !str_contains(json_encode($job), 'goodpass7') && !str_contains(json_encode($job), 'oldpass11'), 'neither password does');
same(['op' => 'pass', 's' => 1, 'a' => 42, 'c' => ''], array_diff_key($_SESSION['zs_mail_verify'][str_repeat('a', 32)], ['t' => 0]), 'the session knows what was asked');
unset($_SESSION['player']);
same(t('form_expired'), $send('oldpass11', 'goodpass7', 'goodpass7'), 'signed out meanwhile');
echo 'player_password: ' . $GLOBALS['checks'] . " checks passed\n";
