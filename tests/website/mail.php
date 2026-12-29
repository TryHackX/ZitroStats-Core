<?php
// php tests/website/mail.php: 7.7.0. The e-mails of the website and of the game (website/lib/mail.php) without a
// database, a mail server or a web server: the hidden addresses, the settings that are taken, the kinds of the
// notifications, the e-mails written in both languages (the codes of the game, the security notices, the
// notifications with their one-click way out), the message as it goes to the mail server, and a login without TLS
// to another machine that is refused before any connection.
declare(strict_types=1);

require __DIR__ . '/common.inc';
$GLOBALS['ZS_CFG'] = ['title' => 'Test <Stats>', 'language' => 'en', 'public_base_url' => ''];
$GLOBALS['tables'] = ['zs_web_mail' => true, 'zs_web_mail_prefs' => true, 'zs_mail_contacts' => true];
$GLOBALS['prefs'] = null;   // the row of zs_web_mail_prefs mail_prefs reads
$GLOBALS['files'] = [];
$GLOBALS['owners'] = [];     // community_profile_owner: 'sid:pid' => owner
$GLOBALS['contacts'] = [];   // zs_mail_contacts: 'sid:pid' => address

function cfg(string $key, $default = null) { return $GLOBALS['ZS_CFG'][$key] ?? $default; }
function read_json_file(string $path, array $default = [], int $depth = 64): array
{
    return isset($GLOBALS['files'][$path]) ? json_decode($GLOBALS['files'][$path], true) : $default;
}
function site_state_path(string $f): string { return $f; }
function write_site_file(string $name, string $data): void { $GLOBALS['files'][$name] = $data; }
function has_table(string $t): bool { return $GLOBALS['tables'][$t] ?? false; }
function row(string $sql, array $args = []): ?array
{
    if (str_contains($sql, 'FROM zs_web_mail_prefs')) return $GLOBALS['prefs'];
    throw new RuntimeException('unexpected query: ' . $sql);
}
function rows(string $sql, array $args = []): array { throw new RuntimeException('unexpected query: ' . $sql); }
function val(string $sql, array $args = [])
{
    if (str_contains($sql, 'FROM zs_mail_contacts')) return $GLOBALS['contacts'][$args[0] . ':' . $args[1]] ?? false;
    throw new RuntimeException('unexpected query: ' . $sql);
}
function community_profile_owner(int $sid, int $pid): ?string { return $GLOBALS['owners'][$sid . ':' . $pid] ?? null; }
function profile_links_forget(): void {}
function q(string $sql, array $args = []) { throw new RuntimeException('unexpected query: ' . $sql); }
function site_theme(): string { return 'blue'; }
function registered_servers(): array { return [3 => ['name' => 'Climb <EU>']]; }
function rating_key(): string { return str_repeat('k', 32); }
function all_servers_view(): bool { return false; }
function server_scope_param(): string { return ''; }
function notify_view(array $n): array { return ['bell', 'notified ' . $n['kind'], '/index.php?p=notifications']; }
// 7.8.0: the exchange of a server (lib/rotation.php), which the button of the verification e-mail needs
$GLOBALS['exchange'] = [];
function rotation_dir(int $sid): ?string { return $GLOBALS['exchange'][$sid] ?? null; }

require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/mail.php';

// ---- the hidden addresses and the addresses the headers can carry
check(mail_mask('john.doe@gmail.com') === 'j***e@g***.com', 'a long address is hidden to its first and last letter');
check(mail_mask('ab@x.pl') === 'a***@x***.pl', 'a short local part shows one letter');
check(mail_mask('') === '' && mail_mask('nothing') === '***', 'no address, or no @: nothing of it shows');
check(mail_address_ok('player.one+tag@example.co.uk'), 'an ordinary address is taken');
foreach (["a b@example.com", "a@example.com\r\nBcc: x@y.z", '"q"@example.com', 'a@localhost', 'a@[127.0.0.1]', str_repeat('a', 250) . '@example.com'] as $bad) {
    check(!mail_address_ok($bad), 'refused for the headers: ' . json_encode($bad));
}

// ---- the settings: only what is valid is taken
$c = mail_clean(['enabled' => 'no', 'transport' => 'sendmail', 'from_address' => "x@y.z\r\nBcc: a@b.c", 'from_name' => "Zitro\nStats",
    'site_url' => 'javascript:alert(1)', 'smtp_host' => 'smtp.example.com; rm', 'smtp_port' => '70000', 'smtp_secure' => 'starttls',
    'cats' => ['pm', 'bogus', 'beaten'], 'member_day' => '0', 'gap_minutes' => '30', 'keep_days' => '9999']);
check($c['enabled'] === false && $c['transport'] === 'mail' && $c['from_address'] === '', 'a refused transport and sender keep their defaults');
check($c['from_name'] === 'Zitro Stats', 'a line break in the sender name becomes a space');
check($c['site_url'] === '' && $c['smtp_host'] === '' && $c['smtp_port'] === 587 && $c['smtp_secure'] === 'tls', 'a bad address of the site or server is not taken');
check($c['cats'] === ['pm', 'beaten'], 'only known kinds of notifications');
check($c['member_day'] === 20 && $c['gap_minutes'] === 30 && $c['keep_days'] === 30, 'the numbers out of range keep their defaults');
check(mail_clean(['site_url' => 'https://stats.example.com/zs'])['site_url'] === 'https://stats.example.com/zs/', 'the address of the site ends with a slash');

// ---- the sender: the one set, else noreply@ the public address of the site
check(mail_from() === '', 'no address of the site, no sender: nothing is sent (Admin -> Mail says why)');
// the review of 7.7.0: a visitor names the Host of its request; the links and the sender never come from it
$_SERVER['HTTP_HOST'] = 'evil.example';
$_SERVER['HTTPS'] = 'on';
check(mail_site_url() === '' && mail_from() === '', 'the Host of a request gives neither the links nor the sender');
$GLOBALS['ZS_CFG']['public_base_url'] = 'https://www.stats.example.com/zs';
mail_settings(true);
check(mail_site_url() === 'https://www.stats.example.com/zs/' && mail_from() === 'noreply@stats.example.com', 'the public address of config.php gives the links and the sender');
mail_save(['from_address' => 'mail@example.com', 'from_name' => 'Zażółć Stats', 'lang' => 'pl']);
check(mail_from() === 'mail@example.com' && mail_lang() === 'pl', 'Admin -> Mail overrides config.php');
check(!str_contains($GLOBALS['files']['mail.json'], 'smtp_pass'), 'the SMTP password is never written to the data folder');
// a value that is none of its kind: refused with its words, the good one saved before stays
foreach (['from_address' => 'mail@', 'reply_to' => 'nobody', 'site_url' => 'https://example.com/index.php?p=home', 'smtp_host' => 'mail.example.com:587'] as $k => $typed) {
    try {
        mail_save([$k => $typed] + ['from_address' => 'other@example.com']);
        $why = '';
    } catch (InvalidArgumentException $e) {
        $why = $e->getMessage();
    }
    check(str_contains($why, $typed) && mail_from() === 'mail@example.com', "$k refused: $why");
}

// ---- the kinds of the notifications
foreach (['pm' => 'pm', 'fr_request' => 'friends', 'cmt_reply' => 'comments', 'req_done' => 'requests', 'run_no' => 'runs', 'fw_record' => 'follows',
          'my_beaten' => 'beaten', 'mod_rate' => 'moderation', 'crep_done' => 'moderation', 'warn' => 'moderation', 'chat_line' => null, 'xyz' => null,
          // 7.8.0: the reactions to a member's things, its maps in and out of the rotation; the new maps of a server never
          'rate_map' => 'reactions', 'rate_player' => 'reactions', 'fav_list' => 'reactions', 'list_add' => 'reactions', 'list_hide' => 'moderation',
          'rot_added' => 'requests', 'rot_removed' => 'requests', 'up_removed' => 'requests', 'rot_new' => null] as $kind => $cat) {
    check(mail_category($kind) === $cat, "the notification $kind is " . ($cat ?? 'never sent by e-mail'));
}

// ---- the code of /setemail, in Polish (the site's language set above) and in English
$now = time();
$verify = ['id' => 1, 'created' => $now, 'server_id' => 3, 'source' => 'game', 'kind' => 'verify', 'owner_hex' => null, 'recipient' => 'p@example.com',
    'lang' => '', 'data' => json_encode(['account' => 42, 'server' => 'Climb <EU>', 'code' => 'AbC123xyZ789', 'minutes' => 15])];
$m = mail_render($verify);
check(count($m) === 4 && str_contains($m[0], 'Climb <EU>') && str_contains($m[0], 'kod weryfikacji'), 'the Polish subject names the server');
check(str_contains($m[1], 'AbC123xyZ789') && str_contains($m[1], '/verifyemail AbC123xyZ789') && str_contains($m[1], '#42'), 'the text has the code, the command and the account');
check(str_contains($m[2], 'Climb &lt;EU&gt;') && !str_contains($m[2], 'Climb <EU>') && str_contains($m[2], 'Test &lt;Stats&gt;'), 'the HTML escapes the names');
check(str_contains($m[2], '#3b82f6'), 'the header has the colour of the theme of the site');
$m = mail_render(['lang' => 'en'] + $verify);
check(str_contains($m[0], 'verification code') && str_contains($m[1], 'valid for 15 minutes'), 'the same e-mail in English');
check(mail_render(['created' => $now - 16 * 60] + $verify) === ['skip' => mail_in_lang('pl', static fn() => t('mail_skip_expired'))], 'a code that expired while it waited is not sent');
$bad = $verify;
$bad['data'] = json_encode(['account' => 42, 'code' => "x\n<b>", 'minutes' => 15]);
check(isset(mail_render($bad)['skip']), 'a code of other characters is not sent');
$reset = ['kind' => 'reset', 'lang' => 'en', 'data' => json_encode(['account' => 7, 'server' => '', 'code' => 'ZZ99ZZ99ZZ99', 'minutes' => 30])] + $verify;
$m = mail_render($reset);
check(str_contains($m[0], 'Climb <EU>') && str_contains($m[1], '/resetpass ZZ99ZZ99ZZ99 <new password> <new password>'), 'the reset code: the server from the registry, the command');
check(!str_contains($m[1], 'op=verify') && !str_contains(mail_render(['lang' => 'en'] + $verify)[1], 'op=verify'), 'without the exchange of the server: no button');
// 7.8.0: a server whose exchange reaches its game: the address is confirmed with a button too, the command stays
$GLOBALS['exchange'][3] = '/srv/exchange';
$m = mail_render(['lang' => 'en'] + $verify);
check(str_contains($m[1], 'Confirm the address: https://www.stats.example.com/zs/index.php?p=mail&op=verify&s=3&a=42&c=AbC123xyZ789'),
    'the button of the e-mail: the page of the site with the server, the account and the code');
check(str_contains($m[2], 'href="https://www.stats.example.com/zs/index.php?p=mail&amp;op=verify&amp;s=3&amp;a=42&amp;c=AbC123xyZ789"'), 'the button in the HTML');
check(str_contains($m[1], '/verifyemail AbC123xyZ789') && str_contains($m[1], 'the button or the code'), 'the command of the game stays beside the button');
// 7.28.0: the e-mail of /forgotpass leads to the page that sets the new password; the command of the game stays
$n = mail_render($reset);
check(str_contains($n[1], 'Set a new password: https://www.stats.example.com/zs/index.php?p=mail&op=reset&s=3&a=7&c=ZZ99ZZ99ZZ99') && !str_contains($n[1], 'op=verify'),
    'the button of a reset: the page for the new password');
check(str_contains($n[2], 'href="https://www.stats.example.com/zs/index.php?p=mail&amp;op=reset&amp;s=3&amp;a=7&amp;c=ZZ99ZZ99ZZ99"') && str_contains($n[1], '/resetpass ZZ99ZZ99ZZ99 '),
    'in the HTML too, the command beside it');
// 7.28.0: the owner of an account without Steam is asked before it goes into a Steam profile (lib/profile_links.php profile_move)
$link = 'https://www.stats.example.com/zs/index.php?p=mail&op=move&s=3&f=42&i=77&e=1&k=1&t=abc';
$move = ['kind' => 'move', 'lang' => 'en', 'source' => 'web', 'data' => json_encode(['account' => 42, 'name' => 'Old <b>', 'into' => 77, 'into_name' => 'Steam & Co', 'server' => 'Climb <EU>',
    'minutes' => 60, 'link' => $link])] + $verify;
$n = mail_render($move);
check($n[0] === 'Climb <EU>: account #42 is to move to Steam' && str_contains($n[1], 'Confirm the move: ' . $link) && str_contains($n[1], '#42 (Old <b>)')
    && str_contains($n[1], 'Steam & Co (#77)') && str_contains($n[1], '60 minutes') && str_contains($n[1], 'If it was not you'), 'the question about a move: what goes where, the button, what to do if it was somebody else');
check(str_contains($n[2], h($link)) && !str_contains($n[2], '<b>'), 'its HTML: the button, the names as text');
check(isset(mail_render(['created' => $now - 61 * 60] + $move)['skip']), 'a question that waited longer than its link works is not sent');
check(isset(mail_render(['data' => json_encode(['link' => 'https://evil.example/index.php?p=mail&op=move'])] + $move)['skip']), 'a link to another site is not sent');
$why = 'security of your game account';
check(str_contains($m[1], 'somebody gave this address in the game on Climb <EU>') && !str_contains($m[1], $why), 'the code goes to an address anybody may have typed: the footer says that');
check(str_contains(mail_render($reset)[1], $why), 'a reset is about the reader\'s own account');
$GLOBALS['exchange'] = [];

// a rating of a player's play reaches the player without its score, on the website and by e-mail (both use this text)
foreach (['pl', 'en'] as $lang) {
    $words = mail_in_lang($lang, static fn(): string => t('nt_rate_player', '', 'Climb', '4.5', 3) . t('nt_rate_player_n', '', 'Climb', '4.5', 3));
    check(!str_contains($words, '4.5') && substr_count($words, 'Climb') === 2 && str_contains($words, '3'), "the text of a rating in $lang: the server and the number, no score");
}

// ---- the security notices
$notice = ['kind' => 'pass_reset', 'lang' => 'en', 'data' => json_encode(['account' => 9, 'server' => 'RSCS', 'net' => '3.3.3.*', 'new' => ''])] + $verify;
$m = mail_render($notice);
check(str_contains($m[0], 'security notice for account #9') && str_contains($m[1], 'From the network: 3.3.3.*'), 'a notice names the account and the network');
check(str_contains($m[1], '/forgotpass p@example.com'), 'a notice about the password tells how to get the account back');
$notice['data'] = json_encode(['account' => 9, 'server' => 'RSCS', 'net' => '<img src=x>', 'new' => '']);
check(!str_contains(mail_render($notice)[1], 'img'), 'a network of other characters is left out');
$notice['kind'] = 'mail_changed';
$notice['data'] = json_encode(['account' => 9, 'server' => 'RSCS', 'net' => '', 'new' => 'n***w@e***.com']);
$m = mail_render($notice);
check(str_contains($m[1], 'n***w@e***.com') && str_contains($m[1], 'tell an admin'), 'the old address hears of the new one, hidden');

// ---- a notification: only while the member keeps its kind on; the one-click way out
$owner = str_repeat('AB', 32);
$n = ['kind' => 'n:pm', 'lang' => 'en', 'owner_hex' => $owner, 'data' => json_encode(['text' => 'A new private message from <Bob>.', 'link' => 'https://www.stats.example.com/zs/index.php?p=messages'])] + $verify;
$GLOBALS['prefs'] = ['cats' => 'pm,beaten', 'server_id' => 3, 'profile_id' => 42, 'paused' => 0, 'lang' => 'en'];
$GLOBALS['owners']['3:42'] = $owner;
$GLOBALS['contacts']['3:42'] = 'p@example.com';
$m = mail_render($n);
check(count($m) === 4 && str_contains($m[2], 'A new private message from &lt;Bob&gt;.'), 'the notification, escaped');
$token = mail_unsub_token($owner, 'pm');
check(strlen($token) === 40 && ctype_xdigit($token) && $token !== mail_unsub_token($owner, 'beaten') && $token !== mail_unsub_token(str_repeat('CD', 32), 'pm'),
    'the way out is signed per member and kind');
check(mail_unsub_token(strtolower($owner), 'pm') === $token, 'the signature does not depend on the case of the owner');
check(($m[3]['List-Unsubscribe-Post'] ?? '') === 'List-Unsubscribe=One-Click' && str_contains($m[3]['List-Unsubscribe'] ?? '', 't=' . $token), 'one-click unsubscribe headers');
check(str_contains($m[1], 'Stop these e-mails: https://www.stats.example.com/zs/index.php?p=mail&op=unsub'), 'the text has the way out too');
$GLOBALS['prefs']['paused'] = 1;
check(mail_render($n) === ['skip' => t('mail_skip_optout')], 'a paused member gets nothing (the reason in the language of the e-mail)');
$GLOBALS['prefs'] = ['cats' => 'beaten', 'server_id' => 3, 'profile_id' => 42, 'paused' => 0, 'lang' => 'en'];
check(isset(mail_render($n)['skip']), 'a member that switched the kind off gets nothing');
$GLOBALS['prefs'] = ['cats' => 'pm', 'server_id' => 3, 'profile_id' => 42, 'paused' => 0, 'lang' => 'en'];
mail_save(['from_address' => 'mail@example.com', 'cats' => ['beaten']]);
check(isset(mail_render($n)['skip']), 'a kind the admin switched off is not sent');
mail_save(['from_address' => 'mail@example.com', 'from_name' => 'Zażółć Stats']);
// checked again when sent: the account left the member, or the game changed its address
check(count(mail_render($n)) === 4, 'the notification goes while the address is the member\'s');
$GLOBALS['owners']['3:42'] = str_repeat('CD', 32);
check(mail_render($n) === ['skip' => t('mail_skip_address')], 'not sent once the game account is no longer the member\'s');
$GLOBALS['owners']['3:42'] = $owner;
$GLOBALS['contacts']['3:42'] = 'new@example.com';
check(mail_render($n) === ['skip' => t('mail_skip_address')], 'not sent to an address the game changed meanwhile');
$GLOBALS['contacts']['3:42'] = 'P@Example.com';
check(count(mail_render($n)) === 4, 'the case of the address does not matter');
// without the address of the site a notification has no way out: not sent
$GLOBALS['ZS_CFG']['public_base_url'] = '';
mail_settings(true);
check(mail_render($n) === ['skip' => t('mail_skip_site')], 'no address of the website: no notification e-mail');
$GLOBALS['ZS_CFG']['public_base_url'] = 'https://www.stats.example.com/zs';
mail_settings(true);

// ---- the reasons of failures hide the addresses (a mail server's answer names them)
check(mail_reason('SMTP RCPT: 550 5.1.1 <jan.kowalski@example.com>: Recipient address rejected') === 'SMTP RCPT: 550 5.1.1 <j***i@e***.com>: Recipient address rejected',
    'an address in a reason is hidden');
check(mb_strlen(mail_reason(str_repeat('x', 400))) === 250, 'a reason is cut to the column');

// ---- the sender name: plain words as they are, special characters quoted, other letters encoded
check(mail_header_phrase('ZitroStats') === 'ZitroStats' && mail_header_phrase('Climb EU') === 'Climb EU', 'plain words stay as they are');
check(mail_header_phrase('Climb, EU') === '"Climb, EU"' && mail_header_phrase('Soldat.pl: Climb') === '"Soldat.pl: Climb"', 'a comma, a dot or a colon: a quoted string');
check(mail_header_phrase('Say "hi" \\ bye') === '"Say \\"hi\\" \\\\ bye"', 'quotes and backslashes inside are escaped');
check(str_starts_with(mail_header_phrase('Zażółć, Stats'), '=?UTF-8?'), 'other letters are encoded');

// ---- the message as the mail server gets it
[$subject, $text, $html, $extra] = mail_render(['lang' => 'pl'] + $verify);
[$headers, $body, $subj] = mail_message($subject, $text, $html, $extra + ['X-Test' => "a\r\nBcc: evil@example.com"]);
check($subj === $subject && !preg_match('/[\r\n]/', $headers['X-Test']), 'a subject of plain letters stays as it is; no line breaks in a header');
$pl = mail_header_text('Climb: kod resetu hasła');
check(str_contains($pl, '=?UTF-8?B?') && !preg_match('/[^\x20-\x7E]/', $pl) && mb_decode_mimeheader($pl) === 'Climb: kod resetu hasła',
    'a subject with Polish letters is encoded (RFC 2047) and decodes back');
check(str_starts_with($headers['From'], '=?UTF-8?') && str_ends_with($headers['From'], ' <mail@example.com>'), 'the sender name is encoded, the address is plain');
check(str_ends_with($headers['Message-ID'], '@example.com>') && $headers['Auto-Submitted'] === 'auto-generated', 'a Message-ID of the sender domain, marked as automatic');
check(!preg_match("/(?<!\r)\n/", $body) && substr_count($body, '--' . explode('"', $headers['Content-Type'])[1]) === 3, 'every line ends in CRLF; two parts and the end');
$plain = quoted_printable_decode(explode("\r\n\r\n", explode('--zs-', $body)[1], 2)[1]);
check(str_contains($plain, 'AbC123xyZ789') && str_contains($plain, 'Wpisz w grze:'), 'the plain part decodes to the text with the code');
check(!preg_match('/^[^\r\n]{77,}/m', $body), 'no line of the body is longer than quoted-printable allows');

// ---- a login without TLS goes only to this machine (refused before connecting)
$s = mail_clean(['transport' => 'smtp', 'smtp_host' => 'smtp.example.com', 'smtp_port' => 25, 'smtp_secure' => 'none', 'smtp_user' => 'me']);
check(str_contains(mail_smtp('mail@example.com', 'p@example.com', "Subject: x\r\n\r\nx", $s), 'without TLS'), 'a password is never sent in clear text to another machine');
check(mail_smtp('mail@example.com', 'p@example.com', 'x', mail_clean(['transport' => 'smtp'])) === 'no SMTP server (Admin -> Mail)', 'no SMTP server set');

echo 'mail: ' . $GLOBALS['checks'] . " checks passed\n";
