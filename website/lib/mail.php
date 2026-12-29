<?php
// the e-mails of the website and of the game ([Mail] Method = website, the game's default).
//
// One outbox, zs_web_mail (tools/mail.sql): the game servers put their e-mails there (the codes of /setemail and
// /forgotpass, the notices about a changed password or address), the website the notifications its members chose to
// get by e-mail (Account -> Notifications and e-mail). The mail worker (tools/mail-worker.php, a service or a scheduled task) writes
// each one from its kind and values in the member's or the site's language (HTML and plain text) and sends it with
// PHP's mail() (the server's sendmail) or an SMTP server. A code that expired while it waited is never sent; a sent
// row keeps no code and only a hidden address (Admin -> Mail shows the log).
//
// The addresses: the verified recovery address of a game account (zs_mail_contacts, which the game writes with the
// accounts). A member gets notifications only for the kinds it switched on, at the address of a game account that is
// its own (its home account or a game account linked to it), at most member_day a day and one of a kind every
// gap_minutes; every such e-mail has a one-click way out (List-Unsubscribe).
declare(strict_types=1);

const MAIL_WAIT = 0;
const MAIL_SENDING = 1;
const MAIL_SENT = 2;
const MAIL_FAILED = 3;
const MAIL_SKIPPED = 4;
// the kinds of notifications a member can get by e-mail (Account -> Notifications and e-mail), in the order of the form
const MAIL_CATEGORIES = ['pm', 'friends', 'comments', 'moderation', 'requests', 'runs', 'follows', 'beaten', 'reactions'];
// the waits before the next try of a failed send (seconds); after the last one the e-mail failed
const MAIL_RETRY = [60, 300, 900];
// the colour of the e-mails' header by the theme of the site (assets/style.css)
const MAIL_ACCENTS = ['orange' => '#f28c28', 'blue' => '#3b82f6', 'teal' => '#14b8a6', 'violet' => '#8b5cf6'];

// ---------------- settings ----------------

function mail_defaults(): array
{
    return ['enabled' => true, 'transport' => 'mail', 'from_address' => '', 'from_name' => '', 'reply_to' => '', 'lang' => '',
        'site_url' => '', 'smtp_host' => '', 'smtp_port' => 587, 'smtp_secure' => 'tls', 'smtp_user' => '',
        'cats' => MAIL_CATEGORIES, 'member_day' => 20, 'gap_minutes' => 15, 'keep_days' => 30];
}

function mail_clean(array $in): array
{
    $out = mail_defaults();
    if (array_key_exists('enabled', $in)) {
        $b = is_bool($in['enabled']) ? $in['enabled'] : filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($b !== null) $out['enabled'] = $b;
    }
    if (in_array($in['transport'] ?? null, ['mail', 'smtp'], true)) $out['transport'] = $in['transport'];
    foreach (['from_address', 'reply_to'] as $k) {
        $v = trim((string) ($in[$k] ?? ''));
        if ($v !== '' && strlen($v) <= 190 && mail_address_ok($v)) $out[$k] = $v;
    }
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) ($in['from_name'] ?? '')));
    if ($name !== '') $out['from_name'] = mb_substr($name, 0, 60);
    if (in_array($in['lang'] ?? null, ['', 'en', 'pl'], true)) $out['lang'] = $in['lang'];
    $site = trim((string) ($in['site_url'] ?? ''));
    if ($site !== '' && strlen($site) <= 200 && preg_match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[A-Za-z0-9._~\-/]*)?$#D', $site)) {
        $out['site_url'] = rtrim($site, '/') . '/';
    }
    $host = trim((string) ($in['smtp_host'] ?? ''));
    if ($host !== '' && strlen($host) <= 253 && preg_match('/^[A-Za-z0-9.\-]+$|^\[[0-9A-Fa-f:.]+\]$/D', $host)) $out['smtp_host'] = $host;
    $port = filter_var($in['smtp_port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    if ($port) $out['smtp_port'] = $port;
    if (in_array($in['smtp_secure'] ?? null, ['tls', 'ssl', 'none'], true)) $out['smtp_secure'] = $in['smtp_secure'];
    $user = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', (string) ($in['smtp_user'] ?? '')));
    if (strlen($user) <= 190) $out['smtp_user'] = $user;
    if (isset($in['cats']) && is_array($in['cats'])) $out['cats'] = array_values(array_intersect(MAIL_CATEGORIES, $in['cats']));
    foreach (['member_day' => [1, 200], 'gap_minutes' => [0, 1440], 'keep_days' => [1, 365]] as $k => [$lo, $hi]) {
        $v = filter_var($in[$k] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $lo, 'max_range' => $hi]]);
        if ($v !== false && $v !== null) $out[$k] = $v;
    }
    return $out;
}

// config.php ('mail' => [...]) gives the starting values, Admin -> Mail (data/mail.json) what the admin changed;
// the password of the SMTP server is only ever read from config.php ('smtp_pass')
function mail_settings(bool $fresh = false): array
{
    static $s;
    if ($s === null || $fresh) {
        $over = cfg('mail', []);
        $over = is_array($over) ? $over : [];
        unset($over['smtp_pass']);
        $s = mail_clean(array_merge($over, read_json_file(site_state_path('mail.json'))));
    }
    return $s;
}

function mail_smtp_pass(): string
{
    $m = cfg('mail', []);
    return is_array($m) ? (string) ($m['smtp_pass'] ?? '') : '';
}

// A value mail_clean does not take would be saved as an empty one, over the good one there was: refused, with its words
function mail_save(array $values): void
{
    $clean = mail_clean($values);
    foreach (['from_address' => 'address', 'reply_to' => 'address', 'site_url' => 'site', 'smtp_host' => 'host'] as $k => $why) {
        $typed = trim((string) ($values[$k] ?? ''));
        if ($typed !== '' && $clean[$k] === '') throw new InvalidArgumentException(t('mail_adm_bad_' . $why, $typed));
    }
    write_site_file('mail.json', json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    mail_settings(true);
}

// an address the headers can carry as it is: no spaces, quotes, brackets or line breaks
function mail_address_ok(string $a): bool
{
    return strlen($a) <= 254 && filter_var($a, FILTER_VALIDATE_EMAIL) !== false && preg_match('/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/D', $a) === 1;
}

// the address of the site for the links of the e-mails: the one set in Admin -> Mail, else the public address of
// config.php (public_base_url, install.py --public-url); never the Host a request names (a visitor chooses that), so
// the pages and the worker agree. '' = none: no notification e-mail goes out (it could not carry its way out)
function mail_site_url(): string
{
    $set = mail_settings()['site_url'];
    return $set !== '' ? $set : mail_site_url_auto();
}

// the address of the site when Admin -> Mail sets none: the public address of config.php, else ''
function mail_site_url_auto(): string
{
    $public = trim((string) cfg('public_base_url', ''));
    if ($public !== '' && preg_match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[A-Za-z0-9._~\-/]*)?$#D', $public)) return rtrim($public, '/') . '/';
    return '';
}

// the sender: the one set, else noreply@ the domain of the site (www. left out)
function mail_from(): string
{
    $s = mail_settings();
    return $s['from_address'] !== '' ? $s['from_address'] : mail_from_default(mail_site_url());
}

// noreply@ the domain of an address of the site, '' for none (no address, an IP, a name without a dot)
function mail_from_default(string $site): string
{
    $host = preg_replace('/^www\./i', '', (string) parse_url($site, PHP_URL_HOST));
    return $host !== '' && strpos($host, '.') !== false && !filter_var($host, FILTER_VALIDATE_IP) ? 'noreply@' . strtolower($host) : '';
}

function mail_from_name(): string
{
    $name = mail_settings()['from_name'];
    return $name !== '' ? $name : (string) cfg('title', 'ZitroStats');
}

// the language of the game's e-mails: the one set, else the site's
function mail_lang(): string
{
    $l = mail_settings()['lang'];
    if ($l === '') $l = (string) cfg('language', 'en');
    return in_array($l, ['en', 'pl'], true) ? $l : 'en';
}

// j***e@g***.com: enough for the owner to recognise it, nothing for anybody else
function mail_mask(string $a): string
{
    $at = strrpos($a, '@');
    if ($at === false || $at === 0) return $a === '' ? '' : '***';
    $local = substr($a, 0, $at);
    $domain = substr($a, $at + 1);
    $dot = strrpos($domain, '.');
    $tld = $dot !== false ? substr($domain, $dot) : '';
    $name = $dot !== false ? substr($domain, 0, $dot) : $domain;
    $l = strlen($local) > 2 ? $local[0] . '***' . substr($local, -1) : $local[0] . '***';
    return $l . '@' . ($name !== '' ? $name[0] : '') . '***' . $tld;
}

// ---------------- tables ----------------

function mail_ready(): bool
{
    static $ok;
    return $ok ??= has_table('zs_web_mail');
}

function mail_prefs_ready(): bool
{
    static $ok;
    return $ok ??= has_table('zs_web_mail_prefs') && has_table('zs_mail_contacts');
}

// ---------------- the members' choices ----------------

// the member's choices, or the defaults (nothing on: e-mails only for what the member switched on)
function mail_prefs(string $ownerHex): array
{
    $none = ['cats' => [], 'server_id' => 0, 'profile_id' => 0, 'paused' => false, 'lang' => ''];
    if (!mail_prefs_ready() || !preg_match('/^[0-9A-Fa-f]{64}$/D', $ownerHex)) return $none;
    $r = row('SELECT cats, server_id, profile_id, paused, lang FROM zs_web_mail_prefs WHERE owner = UNHEX(?)', [$ownerHex]);
    if ($r === null) return $none;
    return ['cats' => array_values(array_intersect(MAIL_CATEGORIES, explode(',', (string) $r['cats']))), 'server_id' => (int) $r['server_id'],
        'profile_id' => (int) $r['profile_id'], 'paused' => (bool) $r['paused'], 'lang' => (string) $r['lang']];
}

// The game accounts of a signed-in member with a verified address: [sid:pid => [sid, pid, server name, account name, hidden address]]
function mail_member_addresses(array $viewer): array
{
    if (!mail_prefs_ready()) return [];
    $want = [];
    foreach ($viewer['profiles'] ?? [] as $p) $want[(int) $p['server_id'] . ':' . (int) $p['profile_id']] = $p;
    if (!$want) return [];
    $where = $args = [];
    foreach ($want as $p) {
        $where[] = '(server_id = ? AND profile_id = ?)';
        array_push($args, (int) $p['server_id'], (int) $p['profile_id']);
    }
    $out = [];
    foreach (array_chunk($where, 100) as $i => $part) {
        $chunkArgs = array_slice($args, $i * 200, count($part) * 2);
        foreach (rows('SELECT server_id, profile_id, email FROM zs_mail_contacts WHERE ' . implode(' OR ', $part), $chunkArgs) as $c) {
            $k = (int) $c['server_id'] . ':' . (int) $c['profile_id'];
            if (!isset($want[$k]) || !mail_address_ok((string) $c['email'])) continue;
            $out[$k] = [(int) $c['server_id'], (int) $c['profile_id'], (string) (registered_servers()[(int) $c['server_id']]['name'] ?? '#' . (int) $c['server_id']),
                (string) ($want[$k]['name'] ?? ''), mail_mask((string) $c['email'])];
        }
    }
    ksort($out, SORT_NATURAL);
    return $out;
}

// False: the account chosen in the form is no longer one with an address of the member (nothing is saved, no other
// account is put in its place)
function mail_prefs_save(array $viewer, array $cats, string $account, bool $paused): bool
{
    $sid = $pid = 0;
    $mine = mail_member_addresses($viewer);
    if (isset($mine[$account])) [$sid, $pid] = $mine[$account];
    elseif ($mine && $account !== '') return false;
    elseif ($mine) [$sid, $pid] = reset($mine);
    $cats = array_values(array_intersect(MAIL_CATEGORIES, $cats));
    q('INSERT INTO zs_web_mail_prefs (owner, cats, server_id, profile_id, paused, lang, updated) VALUES (UNHEX(?), ?, ?, ?, ?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE cats = VALUES(cats), server_id = VALUES(server_id), profile_id = VALUES(profile_id), paused = VALUES(paused),'
        . ' lang = VALUES(lang), updated = VALUES(updated)', [$viewer['owner'], implode(',', $cats), $sid, $pid, $paused ? 1 : 0, lang(), time()]);
    return true;
}

// The address the notifications of a member go to: the chosen game account's, while that account is still the
// member's own (the owner the rest of the site gives it: its Steam or password account, or the account of the website
// it is linked to - lib/community.php community_profile_owner); else ''
// $known: the address already read for many members at once (mail_notify); an account without one is not looked up
function mail_member_address(string $ownerHex, int $sid, int $pid, ?string $known = null): string
{
    if ($sid <= 0 || $pid <= 0) return '';
    if ($known !== null && !mail_address_ok($known)) return '';
    $owner = community_profile_owner($sid, $pid);
    if ($owner === null || strcasecmp($owner, $ownerHex) !== 0) return '';
    $email = $known ?? val('SELECT email FROM zs_mail_contacts WHERE server_id = ? AND profile_id = ?', [$sid, $pid]);
    return is_string($email) && mail_address_ok($email) ? $email : '';
}

// a member's link out of one kind of e-mails, valid until the site's key changes
function mail_unsub_token(string $ownerHex, string $cat): string
{
    return substr(hash_hmac('sha256', "mail-unsub\0" . strtoupper($ownerHex) . "\0" . $cat, rating_key()), 0, 40);
}

function mail_unsub_url(string $ownerHex, string $cat): string
{
    $site = mail_site_url();
    return $site === '' ? '' : $site . 'index.php?' . http_build_query(['p' => 'mail', 'op' => 'unsub', 'o' => strtoupper($ownerHex), 'c' => $cat,
        't' => mail_unsub_token($ownerHex, $cat)]);
}

// ---------------- the outbox ----------------

function mail_enqueue(string $kind, string $to, array $data, ?string $ownerHex = null, string $lang = '', int $sid = 0): bool
{
    if (!mail_ready() || !mail_address_ok($to)) return false;
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    q('INSERT INTO zs_web_mail (created, server_id, source, kind, owner, recipient, lang, data) VALUES (?, ?, \'web\', ?, '
        . ($ownerHex !== null ? 'UNHEX(?)' : 'NULL') . ', ?, ?, ?)',
        array_merge([time(), $sid, mb_substr($kind, 0, 24)], $ownerHex !== null ? [$ownerHex] : [], [$to, in_array($lang, ['en', 'pl'], true) ? $lang : '', $json]));
    return true;
}

// The category of a notification (lib/notify.php notify), null = never by e-mail
function mail_category(string $kind): ?string
{
    if ($kind === 'pm') return 'pm';
    if ($kind === 'fr_request' || $kind === 'fr_accepted') return 'friends';
    // the ratings and favourites of the member's maps, runs, lists and play are a category of their own; its maps
    // in and out of the rotation go with its packages; the new maps of a server only on the website
    if (in_array($kind, ['cmt_reply', 'cmt_mention', 'cmt_thread', 'cmt_map', 'cmt_run'], true)) return 'comments';
    if (in_array($kind, ['rate_map', 'rate_run', 'rate_list', 'rate_player', 'fav_map', 'fav_list', 'list_add'], true)) return 'reactions';
    if ($kind === 'rot_new') return null;
    if (str_starts_with($kind, 'req_') || in_array($kind, ['up_done', 'up_removed', 'rot_added', 'rot_removed', 'tier_set'], true)) return 'requests';
    if ($kind === 'run_ok' || $kind === 'run_no') return 'runs';
    if (str_starts_with($kind, 'fw_')) return 'follows';
    if ($kind === 'my_beaten') return 'beaten';
    if (str_starts_with($kind, 'mod_') || str_starts_with($kind, 'block_') || str_starts_with($kind, 'unblock_') || str_starts_with($kind, 'list_')
        || str_starts_with($kind, 'crep_') || in_array($kind, ['cmt_approved', 'cmt_edited', 'cmt_removed', 'cmt_restored', 'pm_removed', 'warn'], true)) return 'moderation';
    return null;
}

// Notifications that also go by e-mail to the members who chose their kind. Called by notify() (and for a new private
// message by lib/messages.php) with what the notification says; never fails the action that notifies.
// $view: [icon, text, link] in the member's language, made here per language (notify_view, or the caller's callable)
function mail_notify(array $owners, string $kind, int $sid, string $target, string $detail, ?callable $view = null): void
{
    $cat = mail_category($kind);
    if ($cat === null || !$owners) return;
    try {
        $s = mail_settings();
        if (!$s['enabled'] || !in_array($cat, $s['cats'], true) || !mail_ready() || !mail_prefs_ready()) return;
        // every notification e-mail carries its way out: without the address of the website none is queued
        if (mail_site_url() === '') return;
        $owners = array_values(array_unique(array_map('strtoupper', array_filter($owners, static fn($o) => is_string($o) && preg_match('/^[0-9A-Fa-f]{64}$/D', $o)))));
        if (!$owners) return;
        $now = time();
        foreach (array_chunk($owners, 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), 'UNHEX(?)'));
            $prefs = array_values(array_filter(rows("SELECT HEX(owner) AS o, cats, server_id, profile_id, lang FROM zs_web_mail_prefs WHERE paused = 0 AND owner IN ($in)", $chunk),
                static fn(array $p): bool => in_array($cat, explode(',', (string) $p['cats']), true)));
            if (!$prefs) continue;
            // the mails of the last day and the addresses of the chosen accounts of the whole chunk in two reads (not
            // two a member); who owns an account is asked only for the members left
            $in = implode(',', array_fill(0, count($prefs), 'UNHEX(?)'));
            $sent = [];
            foreach (rows("SELECT HEX(owner) AS o, kind, created FROM zs_web_mail WHERE owner IN ($in) AND source = 'web' AND created > ? AND state <> ?",
                array_merge(array_column($prefs, 'o'), [$now - 86400, MAIL_FAILED])) as $r) $sent[strtoupper((string) $r['o'])][] = $r;
            $pairs = [];
            foreach ($prefs as $p) $pairs[(int) $p['server_id'] . ':' . (int) $p['profile_id']] = [(int) $p['server_id'], (int) $p['profile_id']];
            $known = [];
            foreach (rows('SELECT server_id, profile_id, email FROM zs_mail_contacts WHERE ' . implode(' OR ', array_fill(0, count($pairs), '(server_id = ? AND profile_id = ?)')),
                array_merge(...array_values($pairs))) as $c) $known[(int) $c['server_id'] . ':' . (int) $c['profile_id']] = (string) $c['email'];
            foreach ($prefs as $p) {
                $owner = (string) $p['o'];
                // one of a kind every gap_minutes, member_day a day (the rest waits on the page of notifications)
                $recent = $sent[strtoupper($owner)] ?? [];
                if (count($recent) >= $s['member_day']) continue;
                foreach ($recent as $r) if ($r['kind'] === 'n:' . $cat && (int) $r['created'] > $now - $s['gap_minutes'] * 60) continue 2;
                $to = mail_member_address($owner, (int) $p['server_id'], (int) $p['profile_id'], $known[(int) $p['server_id'] . ':' . (int) $p['profile_id']] ?? '');
                if ($to === '') continue;
                $lang = in_array($p['lang'], ['en', 'pl'], true) ? (string) $p['lang'] : mail_lang();
                [$text, $link] = mail_in_lang($lang, static function () use ($view, $kind, $sid, $target, $detail): array {
                    $v = $view !== null ? $view() : notify_view(['kind' => $kind, 'server_id' => $sid, 'target' => $target, 'detail' => $detail]);
                    return [(string) ($v[1] ?? ''), (string) ($v[2] ?? '')];
                });
                if ($text === '') continue;
                if ($link !== '' && !preg_match('~^https?://~', $link)) $link = mail_site_url() . ltrim(substr($link, strlen(base_path())), '/');
                mail_enqueue('n:' . $cat, $to, ['text' => mb_substr($text, 0, 600), 'link' => $link], $owner, $lang, $sid);
            }
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: an e-mail of a notification was not queued: ' . $e->getMessage());
    }
}

// runs $fn with the words of $lang (t), then the page's language again
function mail_in_lang(string $lang, callable $fn)
{
    $old = $GLOBALS['ZS_LANG'] ?? null;
    $GLOBALS['ZS_LANG'] = $lang;
    try {
        return $fn();
    } finally {
        if ($old === null) unset($GLOBALS['ZS_LANG']);
        else $GLOBALS['ZS_LANG'] = $old;
    }
}

// ---------------- writing an e-mail ----------------

function mail_kind_label(string $kind): string
{
    if (str_starts_with($kind, 'n:')) return t('mail_kind_n', t('mail_cat_' . substr($kind, 2)));
    $key = 'mail_kind_' . $kind;
    $w = t($key);
    return $w === $key ? $kind : $w;
}

// A question to the game the visitor sent: the newest few of the session, for the page that waits for the answer (pages/mail.php
// mail_job_answer). $op: what was asked (verify, reset, pass = a new password from the account's page); $code: that of the
// e-mail, for the command the page names
function mail_job_note(string $id, string $op, int $sid, int $account, string $code = ''): void
{
    $mine = array_slice(is_array($_SESSION['zs_mail_verify'] ?? null) ? $_SESSION['zs_mail_verify'] : [], -4, null, true);
    $mine[$id] = ['op' => $op, 's' => $sid, 'a' => $account, 'c' => $code, 't' => time()];
    $_SESSION['zs_mail_verify'] = $mine;
}

// [subject, plain text, HTML, extra headers] of a row of the outbox, or ['skip' => why] when it is not sent
function mail_render(array $r): array
{
    $data = json_decode((string) $r['data'], true);
    $data = is_array($data) ? $data : [];
    $kind = (string) $r['kind'];
    $lang = in_array($r['lang'] ?? '', ['en', 'pl'], true) ? (string) $r['lang'] : mail_lang();
    return mail_in_lang($lang, static function () use ($r, $data, $kind, $lang): array {
        $site = mail_site_url();
        $title = (string) cfg('title', 'ZitroStats');
        $server = trim((string) ($data['server'] ?? ''));
        if ($server === '') $server = (string) (registered_servers()[(int) $r['server_id']]['name'] ?? $title);
        $account = (int) ($data['account'] ?? 0);
        $headers = [];
        $blocks = [];
        $footer = [];
        if ($kind === 'verify' || $kind === 'reset') {
            $minutes = max(1, (int) ($data['minutes'] ?? 15));
            if ((int) $r['created'] + $minutes * 60 < time()) return ['skip' => t('mail_skip_expired')];
            $code = (string) ($data['code'] ?? '');
            if (!preg_match('/^[A-Za-z0-9]{4,64}$/D', $code)) return ['skip' => t('mail_skip_bad')];
            $verify = $kind === 'verify';
            // the address is confirmed and the new password is set with a button too (pages/mail.php: a click on the page, the
            // game checks the code), where the site has its address and the server the exchange that reaches its game; the
            // code can always be typed in the game as well
            $sid = (int) $r['server_id'];
            $button = $site !== '' && $account > 0 && rotation_dir($sid) !== null
                ? $site . 'index.php?' . http_build_query(['p' => 'mail', 'op' => $kind, 's' => $sid, 'a' => $account, 'c' => $code], '', '&') : '';
            $subject = t($verify ? 'mail_verify_subject' : 'mail_reset_subject', $server);
            $blocks[] = ['h', t($verify ? 'mail_verify_title' : 'mail_reset_title')];
            if ($button !== '') {
                $blocks[] = ['p', t($verify ? 'mail_verify_intro_link' : 'mail_reset_intro_link', $account, $server)];
                $blocks[] = ['button', t($verify ? 'mail_verify_button' : 'mail_reset_button'), $button];
                $blocks[] = ['p', t('mail_code_or_type')];
            } else {
                $blocks[] = ['p', t($verify ? 'mail_verify_intro' : 'mail_reset_intro', $account, $server)];
                $blocks[] = ['code', $code];
                $blocks[] = ['p', t('mail_code_type')];
            }
            $blocks[] = ['cmd', $verify ? '/verifyemail ' . $code : t('mail_reset_command', $code)];
            $blocks[] = ['p', t('mail_code_valid', $minutes)];
            if ($verify) $blocks[] = ['p', t('mail_verify_after')];
            $blocks[] = ['muted', t($verify ? ($button !== '' ? 'mail_verify_ignore_link' : 'mail_verify_ignore') : 'mail_reset_ignore')];
            // whoever typed the address may have mistyped it: its owner need not have an account
            $footer[] = $verify ? t('mail_footer_verify', $server) : t('mail_footer_security');
        } elseif ($kind === 'move') {
            // the owner of an account without Steam is asked before it goes into a Steam profile (lib/profile_links.php)
            $minutes = max(1, (int) ($data['minutes'] ?? 60));
            if ((int) $r['created'] + $minutes * 60 < time()) return ['skip' => t('mail_skip_expired')];
            $link = (string) ($data['link'] ?? '');
            if ($site === '' || !str_starts_with($link, $site)) return ['skip' => t('mail_skip_bad')];
            $subject = t('mail_move_subject', $server, $account);
            $blocks[] = ['h', t('mail_move_title')];
            $blocks[] = ['p', t('mail_move_intro', $account, (string) ($data['name'] ?? ''), $server, (string) ($data['into_name'] ?? ''), (int) ($data['into'] ?? 0))];
            $blocks[] = ['button', t('mail_move_button'), $link];
            $blocks[] = ['p', t('mail_move_valid', $minutes)];
            $blocks[] = ['muted', t('mail_move_ignore')];
            $footer[] = t('mail_footer_security');
        } elseif (in_array($kind, ['pass_changed', 'pass_reset', 'pass_admin', 'pass_removed', 'mail_changed', 'mail_removed'], true)) {
            $subject = t('mail_notice_subject', $server, $account);
            $blocks[] = ['h', t('mail_notice_title')];
            $blocks[] = ['p', $kind === 'mail_changed' ? t('mail_' . $kind, $account, (string) ($data['new'] ?? '')) : t('mail_' . $kind, $account)];
            $facts = [t('mail_notice_server', $server), t('mail_notice_when', date('Y-m-d H:i T', (int) $r['created']))];
            $net = (string) ($data['net'] ?? '');
            if ($net !== '' && preg_match('/^[0-9A-Fa-f:.*]{1,60}$/D', $net)) $facts[] = t('mail_notice_net', $net);
            $blocks[] = ['facts', $facts];
            $blocks[] = ['p', t('mail_notice_you')];
            $blocks[] = ['p', in_array($kind, ['pass_changed', 'pass_reset', 'pass_admin'], true) ? t('mail_notice_forgot', (string) $r['recipient']) : t('mail_notice_admin')];
            $footer[] = t('mail_footer_security');
        } elseif ($kind === 'test') {
            $subject = t('mail_test_subject', $title);
            $blocks[] = ['h', t('mail_test_title')];
            $blocks[] = ['p', t('mail_test_body', $title)];
            $blocks[] = ['facts', [t('mail_test_by', (string) ($data['by'] ?? '')), t('mail_notice_when', date('Y-m-d H:i T', (int) $r['created']))]];
        } elseif (str_starts_with($kind, 'n:')) {
            $cat = substr($kind, 2);
            $owner = (string) ($r['owner_hex'] ?? '');
            // the member switched the kind off (or everything) after the notification was queued
            $p = mail_prefs($owner);
            if ($p['paused'] || !in_array($cat, $p['cats'], true) || !in_array($cat, mail_settings()['cats'], true)) return ['skip' => t('mail_skip_optout')];
            // the address is still the member's (the account may have left it, or the game changed the address); the
            // links of the accounts are read afresh: the worker lives an hour and a link may have gone meanwhile
            profile_links_forget();
            if (strcasecmp(mail_member_address($owner, $p['server_id'], $p['profile_id']), (string) $r['recipient']) !== 0) return ['skip' => t('mail_skip_address')];
            if ($site === '') return ['skip' => t('mail_skip_site')];
            $text = trim((string) ($data['text'] ?? ''));
            if ($text === '') return ['skip' => t('mail_skip_bad')];
            $subject = $title . ': ' . t('mail_cat_' . $cat);
            $blocks[] = ['h', t('mail_cat_' . $cat)];
            $blocks[] = ['p', $text];
            $link = (string) ($data['link'] ?? '');
            if ($link !== '' && preg_match('~^https?://~', $link)) $blocks[] = ['button', t('mail_n_open'), $link];
            $blocks[] = ['link', t('mail_n_all'), $site . 'index.php?p=notifications'];
            $unsub = mail_unsub_url($owner, $cat);
            $footer[] = t('mail_n_why', t('mail_cat_' . $cat));
            $footer[] = ['link', t('mail_n_unsub'), $unsub];
            $headers['List-Unsubscribe'] = '<' . $unsub . '>';
            $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
            $footer[] = ['link', t('mail_n_settings'), $site . 'index.php?p=account&tab=notify'];
        } else {
            // a plain e-mail of the game ('text': the subject and the text it wrote)
            $subject = trim((string) ($data['subject'] ?? ''));
            $body = trim((string) ($data['body'] ?? ''));
            if ($subject === '' || $body === '') return ['skip' => t('mail_skip_bad')];
            foreach (preg_split('/\R{2,}/', $body) as $para) $blocks[] = ['p', $para];
        }
        $footer[] = $site !== '' ? ['link', t('mail_footer_sent', $title), $site] : t('mail_footer_sent', $title);
        $subject = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $subject));
        return [$subject, mail_text($blocks, $footer), mail_html($subject, $blocks, $footer, $lang), $headers];
    });
}

function mail_text(array $blocks, array $footer): string
{
    $out = [];
    foreach ($blocks as $b) {
        switch ($b[0]) {
            case 'h': $out[] = $b[1] . "\n" . str_repeat('=', min(60, mb_strlen($b[1]))); break;
            case 'code': $out[] = '    ' . $b[1]; break;
            case 'cmd': $out[] = '    ' . $b[1]; break;
            case 'facts': $out[] = implode("\n", $b[1]); break;
            case 'button': case 'link': $out[] = $b[1] . ': ' . $b[2]; break;
            default: $out[] = $b[1];
        }
    }
    $foot = [];
    foreach ($footer as $f) $foot[] = is_array($f) ? $f[1] . ': ' . $f[2] : $f;
    return implode("\n\n", $out) . "\n\n-- \n" . implode("\n", $foot) . "\n";
}

function mail_html(string $subject, array $blocks, array $footer, string $lang): string
{
    $accent = MAIL_ACCENTS[site_theme()] ?? MAIL_ACCENTS['orange'];
    $font = "font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
    $body = '';
    foreach ($blocks as $b) {
        switch ($b[0]) {
            case 'h':
                $body .= '<h1 style="margin:0 0 16px;font-size:20px;line-height:1.3;color:#111827;' . $font . '">' . h($b[1]) . '</h1>';
                break;
            case 'code':
                $body .= '<div style="margin:8px 0 20px;padding:16px;background:#f3f4f6;border:1px solid #e5e7eb;border-radius:8px;text-align:center;'
                    . 'font-family:Consolas,\'Courier New\',monospace;font-size:26px;font-weight:700;letter-spacing:4px;color:#111827;">' . h($b[1]) . '</div>';
                break;
            case 'cmd':
                $body .= '<div style="margin:0 0 16px;padding:10px 12px;background:#111827;border-radius:6px;font-family:Consolas,\'Courier New\',monospace;'
                    . 'font-size:14px;color:#f9fafb;">' . h($b[1]) . '</div>';
                break;
            case 'facts':
                $body .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 16px;' . $font . 'font-size:14px;color:#374151;">';
                foreach ($b[1] as $f) $body .= '<tr><td style="padding:2px 0;">' . h($f) . '</td></tr>';
                $body .= '</table>';
                break;
            case 'button':
                $body .= '<p style="margin:20px 0;"><a href="' . h($b[2]) . '" style="display:inline-block;padding:11px 22px;background:' . $accent
                    . ';color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600;' . $font . 'font-size:15px;">' . h($b[1]) . '</a></p>';
                break;
            case 'link':
                $body .= '<p style="margin:0 0 16px;' . $font . 'font-size:14px;"><a href="' . h($b[2]) . '" style="color:' . $accent . ';">' . h($b[1]) . '</a></p>';
                break;
            case 'muted':
                $body .= '<p style="margin:0 0 16px;' . $font . 'font-size:13px;line-height:1.5;color:#6b7280;">' . h($b[1]) . '</p>';
                break;
            default:
                $body .= '<p style="margin:0 0 16px;' . $font . 'font-size:15px;line-height:1.55;color:#1f2937;">' . nl2br(h($b[1]), false) . '</p>';
        }
    }
    $foot = [];
    foreach ($footer as $f) $foot[] = is_array($f) ? '<a href="' . h($f[2]) . '" style="color:#6b7280;">' . h($f[1]) . '</a>' : h($f);
    $title = (string) cfg('title', 'ZitroStats');
    return '<!DOCTYPE html><html lang="' . h($lang) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="light"><title>' . h($subject) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f3f4f6;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 12px;"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;">'
        . '<tr><td style="padding:18px 28px;border-top:4px solid ' . $accent . ';border-bottom:1px solid #e5e7eb;' . $font . 'font-size:17px;font-weight:700;color:#111827;">'
        . h($title) . '</td></tr>'
        . '<tr><td style="padding:26px 28px 10px;">' . $body . '</td></tr>'
        . '<tr><td style="padding:14px 28px 20px;border-top:1px solid #e5e7eb;' . $font . 'font-size:12px;line-height:1.6;color:#6b7280;">' . implode('<br>', $foot) . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

// ---------------- sending ----------------

function mail_header_text(string $s): string
{
    $s = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s));
    if (!preg_match('/[^\x20-\x7E]/', $s)) return $s;
    if (function_exists('mb_encode_mimeheader')) return mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n");
    return '=?UTF-8?B?' . base64_encode($s) . '?=';
}

// a display name before <address> (RFC 5322 phrase): words of plain ASCII as they are, with one of ( ) < > [ ] : ; @
// \ , . " a quoted string ("Climb, EU"), other letters encoded
function mail_header_phrase(string $s): string
{
    $s = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s));
    if (preg_match('/[^\x20-\x7E]/', $s)) return mail_header_text($s);
    if (preg_match("/^[A-Za-z0-9!#$%&'*+\\/=?^_`{|}~\\- ]*$/D", $s)) return $s;
    return '"' . addcslashes($s, '"\\') . '"';
}

// the reason of a failure for the log: the addresses in it hidden as the recipients are (an answer of a mail server
// names them)
function mail_reason(string $why): string
{
    $why = (string) preg_replace_callback('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', static fn(array $m): string => mail_mask($m[0]), $why);
    return mb_substr($why, 0, 250);
}

// the headers and the body of a multipart/alternative e-mail (plain text and HTML), lines ending in CRLF
function mail_message(string $subject, string $text, string $html, array $extra): array
{
    $from = mail_from();
    $domain = substr($from, strrpos($from, '@') + 1);
    $boundary = 'zs-' . bin2hex(random_bytes(12));
    $headers = [
        'From' => mail_header_phrase(mail_from_name()) . ' <' . $from . '>',
        'Date' => date('r'),
        'Message-ID' => '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
        'MIME-Version' => '1.0',
        'Content-Type' => 'multipart/alternative; boundary="' . $boundary . '"',
        'Auto-Submitted' => 'auto-generated',
        'X-Auto-Response-Suppress' => 'All',
    ];
    $reply = mail_settings()['reply_to'];
    if ($reply !== '') $headers['Reply-To'] = $reply;
    foreach ($extra as $k => $v) $headers[$k] = preg_replace('/[\r\n]+/', ' ', (string) $v);
    $crlf = static fn(string $s): string => preg_replace('/\r\n|\r|\n/', "\r\n", $s);
    $body = 'This is a multi-part message in MIME format.' . "\r\n\r\n"
        . '--' . $boundary . "\r\n" . 'Content-Type: text/plain; charset=UTF-8' . "\r\n" . 'Content-Transfer-Encoding: quoted-printable' . "\r\n\r\n"
        . $crlf(quoted_printable_encode($crlf($text))) . "\r\n"
        . '--' . $boundary . "\r\n" . 'Content-Type: text/html; charset=UTF-8' . "\r\n" . 'Content-Transfer-Encoding: quoted-printable' . "\r\n\r\n"
        . $crlf(quoted_printable_encode($crlf($html))) . "\r\n"
        . '--' . $boundary . '--' . "\r\n";
    return [$headers, $body, mail_header_text($subject)];
}

// '' when the e-mail left, else why not
function mail_transport_send(string $to, array $mail): string
{
    [$subject, $text, $html, $extra] = $mail;
    if (!mail_address_ok($to)) return 'invalid recipient';
    $from = mail_from();
    if (!mail_address_ok($from)) return 'no sender address (Admin -> Mail)';
    [$headers, $body, $subj] = mail_message($subject, $text, $html, $extra);
    $s = mail_settings();
    if ($s['transport'] === 'smtp') {
        $lines = 'To: ' . $to . "\r\n" . 'Subject: ' . $subj . "\r\n";
        foreach ($headers as $k => $v) $lines .= $k . ': ' . $v . "\r\n";
        return mail_smtp($from, $to, $lines . "\r\n" . $body, $s);
    }
    $lines = [];
    foreach ($headers as $k => $v) $lines[] = $k . ': ' . $v;
    // the envelope sender of the domain too (SPF and DMARC look at it); the address was checked above
    set_error_handler(static function (int $no, string $msg) use (&$why): bool { $why = $msg; return true; });
    $why = '';
    try {
        $ok = mail($to, $subj, $body, implode("\r\n", $lines), '-f' . $from);
    } finally {
        restore_error_handler();
    }
    return $ok ? '' : ('mail() failed' . ($why !== '' ? ': ' . $why : ' (sendmail_path of PHP)'));
}

// A small SMTP client: STARTTLS (tls) or TLS from the start (ssl), AUTH PLAIN or LOGIN; a login only over TLS or to
// this machine. '' when the server took the e-mail.
function mail_smtp(string $from, string $to, string $data, array $s): string
{
    $host = $s['smtp_host'];
    if ($host === '') return 'no SMTP server (Admin -> Mail)';
    $secure = $s['smtp_secure'];
    $local = in_array(strtolower(trim($host, '[]')), ['localhost', '127.0.0.1', '::1'], true);
    if ($secure === 'none' && $s['smtp_user'] !== '' && !$local) return 'a login without TLS is only allowed to this machine';
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => trim($host, '[]')]]);
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $s['smtp_port'], $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return 'cannot connect to ' . $host . ':' . $s['smtp_port'] . ($errstr !== '' ? ' (' . $errstr . ')' : '');
    stream_set_timeout($fp, 30);
    $read = static function () use ($fp): array {
        $text = '';
        while (($line = fgets($fp, 2048)) !== false) {
            $text .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') break;
        }
        return [(int) substr($text, 0, 3), trim($text)];
    };
    $say = static function (string $cmd, array $ok, string $show = '') use ($fp, $read): string {
        fwrite($fp, $cmd . "\r\n");
        [$code, $answer] = $read();
        if (!in_array($code, $ok, true)) throw new RuntimeException(($show !== '' ? $show : strtok($cmd, ' ')) . ': ' . mb_substr($answer, 0, 200));
        return $answer;
    };
    try {
        [$code, $greet] = $read();
        if ($code !== 220) throw new RuntimeException('greeting: ' . mb_substr($greet, 0, 200));
        $me = preg_replace('/[^A-Za-z0-9.\-]/', '', (string) (gethostname() ?: 'localhost')) ?: 'localhost';
        $ehlo = $say('EHLO ' . $me, [250]);
        if ($secure === 'tls') {
            $say('STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0))) {
                throw new RuntimeException('STARTTLS: the TLS handshake failed (certificate of ' . $host . '?)');
            }
            $ehlo = $say('EHLO ' . $me, [250]);
        }
        if ($s['smtp_user'] !== '') {
            $pass = mail_smtp_pass();
            if (preg_match('/AUTH[ =][^\r\n]*PLAIN/i', $ehlo)) $say('AUTH PLAIN ' . base64_encode("\0" . $s['smtp_user'] . "\0" . $pass), [235], 'AUTH');
            else {
                $say('AUTH LOGIN', [334]);
                $say(base64_encode($s['smtp_user']), [334], 'AUTH');
                $say(base64_encode($pass), [235], 'AUTH');
            }
        }
        $say('MAIL FROM:<' . $from . '>', [250]);
        $say('RCPT TO:<' . $to . '>', [250, 251]);
        $say('DATA', [354]);
        // a line that starts with a dot gets a second one (the end of the data is a dot alone)
        fwrite($fp, preg_replace('/^\./m', '..', $data) . "\r\n.\r\n");
        [$code, $answer] = $read();
        if ($code !== 250) throw new RuntimeException('DATA: ' . mb_substr($answer, 0, 200));
        @fwrite($fp, "QUIT\r\n");
        return '';
    } catch (RuntimeException $e) {
        return 'SMTP ' . $e->getMessage();
    } finally {
        fclose($fp);
    }
}

// ---------------- the worker ----------------

// One worker at a time for the whole database (the service, a scheduled task, the button of Admin -> Mail)
function mail_worker_lock(): bool
{
    return (int) val('SELECT GET_LOCK(CONCAT(\'zs_mail:\', DATABASE()), 0)') === 1;
}

function mail_worker_unlock(): void
{
    try {
        val('SELECT RELEASE_LOCK(CONCAT(\'zs_mail:\', DATABASE()))');
    } catch (Throwable $e) {
    }
}

// what the worker did last (Admin -> Mail shows whether it runs)
function mail_worker_beat(array $counts): void
{
    try {
        write_site_file('mail-worker.json', json_encode(['at' => time(), 'pid' => getmypid(), 'sapi' => PHP_SAPI] + $counts, JSON_THROW_ON_ERROR));
    } catch (Throwable $e) {
        error_log('ZitroStats website: mail worker: ' . $e->getMessage());
    }
}

function mail_worker_seen(): array
{
    return read_json_file(site_state_path('mail-worker.json'), [], 4);
}

// Sends what waits (at most $limit): ['sent'=>, 'failed'=>, 'skipped'=>, 'retry'=>]. The caller holds the lock.
function mail_worker_pass(int $limit = 20): array
{
    $n = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'retry' => 0];
    if (!mail_ready()) return $n;
    $now = time();
    // a send cut by a crash or a restart is tried again at once (a duplicate is better than a lost code): the pass
    // holds the lock, so no other pass is sending
    q('UPDATE zs_web_mail SET state = ? WHERE state = ?', [MAIL_WAIT, MAIL_SENDING]);
    // what the admin changed in Admin -> Mail counts from the next pass of a running worker
    $s = mail_settings(true);
    // never a message that waited more than two days (after a long stop of the worker): mail_worker_gc marks those
    $rows = rows('SELECT id, created, server_id, source, kind, HEX(owner) AS owner_hex, recipient, lang, data, tries FROM zs_web_mail'
        . ' WHERE state = ? AND next_try <= ? AND created >= ? ORDER BY id LIMIT ' . max(1, min(200, $limit)), [MAIL_WAIT, $now, $now - 2 * 86400]);
    foreach ($rows as $r) {
        if (q('UPDATE zs_web_mail SET state = ?, tries = tries + 1 WHERE id = ? AND state = ?', [MAIL_SENDING, (int) $r['id'], MAIL_WAIT])->rowCount() !== 1) continue;
        $tries = (int) $r['tries'] + 1;
        try {
            if (!$s['enabled']) {
                mail_worker_done($r, MAIL_SKIPPED, t('mail_skip_off'));
                $n['skipped']++;
                continue;
            }
            $mail = mail_render($r);
            if (isset($mail['skip'])) {
                mail_worker_done($r, MAIL_SKIPPED, (string) $mail['skip']);
                $n['skipped']++;
                continue;
            }
            $why = mail_transport_send((string) $r['recipient'], $mail);
        } catch (Throwable $e) {
            $why = 'error: ' . $e->getMessage();
        }
        if ($why === '') {
            mail_worker_done($r, MAIL_SENT, '');
            $n['sent']++;
        } elseif ($tries <= count(MAIL_RETRY)) {
            q('UPDATE zs_web_mail SET state = ?, next_try = ?, error = ? WHERE id = ?', [MAIL_WAIT, time() + MAIL_RETRY[$tries - 1], mail_reason($why), (int) $r['id']]);
            $n['retry']++;
        } else {
            mail_worker_done($r, MAIL_FAILED, $why);
            $n['failed']++;
        }
    }
    mail_worker_gc();
    return $n;
}

// the end of an e-mail: its code and values go, the address stays hidden
function mail_worker_done(array $r, int $state, string $why): void
{
    q('UPDATE zs_web_mail SET state = ?, sent = ?, error = ?, data = \'\', recipient = ? WHERE id = ?',
        [$state, time(), mail_reason($why), mail_mask((string) $r['recipient']), (int) $r['id']]);
}

// once an hour: the log keeps keep_days; an e-mail that waited two days is not sent any more
function mail_worker_gc(): void
{
    $stamp = site_state_path('mail-gc.stamp');
    if (is_file($stamp) && filemtime($stamp) > time() - 3600) return;
    @touch($stamp);
    $now = time();
    q('UPDATE zs_web_mail SET state = ?, data = \'\', recipient = \'***\', error = ?, sent = ? WHERE state IN (?, ?) AND created < ?',
        [MAIL_SKIPPED, 'waited too long', $now, MAIL_WAIT, MAIL_SENDING, $now - 2 * 86400]);
    q('DELETE FROM zs_web_mail WHERE state IN (?, ?, ?) AND created < ?', [MAIL_SENT, MAIL_FAILED, MAIL_SKIPPED, $now - mail_settings()['keep_days'] * 86400]);
}
