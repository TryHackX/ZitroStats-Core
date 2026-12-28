<?php
declare(strict_types=1);

const LOGIN_PENALTIES = [900, 3600, 86400, 604800, 2592000, 7776000, 15552000];
// the failed sign-ins (their addresses) and the ended limits stay so long; cleaned now and then, not to the day
const LOGIN_KEEP_SECONDS = 180 * 86400;

function login_address(string $text): string
{
    $ip = @inet_pton(trim($text));
    if ($ip === false) throw new InvalidArgumentException(t('invalid_ip'));
    if (strlen($ip) === 16 && substr($ip,0,12) === str_repeat("\0",10)."\xff\xff") $ip = substr($ip,12);
    return inet_ntop($ip);
}

// the address a limit counts: an IPv4 address, or the /64 network of an IPv6 one (a home or a server
// has the whole /64 and could take a new address for every try)
function login_limit_key(string $ip): string
{
    $bin = @inet_pton($ip);
    if ($bin === false || strlen($bin) !== 16) return $ip;
    return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8));
}

// 7.7.0: a penalty or a ban of this address now, looked up under the key it is kept with (login_limit_key: the /64
// of an IPv6 address), so a session of the panel ends at its next page once its network is banned
function login_address_blocked(string $remote): bool
{
    return (bool) val('SELECT 1 FROM zs_web_login_limits WHERE ip=INET6_ATON(?) AND (permanent=1 OR until_at>UNIX_TIMESTAMP())',
        [login_limit_key(login_address($remote))]);
}

// An account with many wrong passwords is slowed, never locked: after LOGIN_ACCOUNT_FREE wrong passwords within
// LOGIN_ACCOUNT_WINDOW seconds each next try of it waits 2, 4, 8 ... at most 300 s after the last one, and a
// captcha is asked when a provider is set up (captcha_force). Addresses change freely, the name does not, so a
// crowd of addresses cannot guess one password faster, while its owner still gets in. Kept in APCu (shared by
// the PHP workers); without APCu only the limit per address is left.
const LOGIN_ACCOUNT_FREE = 5;
const LOGIN_ACCOUNT_WINDOW = 3600;

function login_account_key(string $kind, string $name): string
{
    return 'zitrostats.login.' . hash('sha256', ZS_ROOT . '|' . $kind . '|' . mb_strtolower(trim($name)));
}

function login_account_state(string $key): array
{
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return ['fails' => 0, 'last' => 0];
    $r = apcu_fetch($key);
    if (!is_array($r) || time() - (int) ($r['last'] ?? 0) >= LOGIN_ACCOUNT_WINDOW) return ['fails' => 0, 'last' => 0];
    return ['fails' => (int) $r['fails'], 'last' => (int) $r['last']];
}

// the seconds before the next try of this account (0: now)
function login_account_wait(string $key): int
{
    $r = login_account_state($key);
    if ($r['fails'] < LOGIN_ACCOUNT_FREE) return 0;
    $delay = min(300, 2 ** min(9, $r['fails'] - LOGIN_ACCOUNT_FREE + 1));
    return max(0, $r['last'] + $delay - time());
}

function login_account_strained(string $key): bool
{
    return login_account_state($key)['fails'] >= LOGIN_ACCOUNT_FREE;
}

function login_account_result(string $key, bool $ok): void
{
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return;
    if ($ok) {
        apcu_delete($key);
        return;
    }
    $r = login_account_state($key);
    apcu_store($key, ['fails' => $r['fails'] + 1, 'last' => time()], LOGIN_ACCOUNT_WINDOW);
}

// one of LOGIN_PARALLEL password checks at a time: each costs much CPU on purpose, and a crowd of tries
// from many addresses would otherwise hold every PHP worker. false: all are busy; null: no lock files
// can be made (the data directory is not writable), so the check goes on without this limit.
const LOGIN_PARALLEL = 4;
function login_slot()
{
    $opened = false;
    for ($i = 0; $i < LOGIN_PARALLEL; $i++) {
        $h = @fopen(site_state_path('login-slot-' . $i . '.lock'), 'c');
        if (!$h) continue;
        $opened = true;
        if (flock($h, LOCK_EX | LOCK_NB)) return $h;
        fclose($h);
    }
    return $opened ? false : null;
}

// The captcha of a sign-in shows before the password is typed again: from the wrong password that made it necessary
// (login_account_strained) until the count of wrong ones is over. Only what the form shows; whether an answer is needed
// is decided when the form comes.
function login_captcha_mark(string $role, string $account): void
{
    if (login_account_strained($account)) $_SESSION['captcha_due'][$role] = time();
}

function login_captcha_draw(string $role): void
{
    if (time() - (int) ($_SESSION['captcha_due'][$role] ?? 0) < LOGIN_ACCOUNT_WINDOW) captcha_force($role);
}

function login_event(string $ip, string $event, string $actor = ''): void
{
    q('INSERT INTO zs_web_login_events (at_time,ip,event,actor) VALUES (UNIX_TIMESTAMP(),INET6_ATON(?),?,?)',[$ip,$event,$actor]);
}

function admin_password_matches(array $admins, string $name, string $password): bool
{
    // Unknown names still pay for one verification using the site's configured hash cost.
    $known = is_string($admins[$name] ?? null);
    $hash = $known ? $admins[$name] : reset($admins);
    return is_string($hash) && password_verify($password,$hash) && $known;
}

// $actor: the name the history shows (the admin whose password the panel asked again)
function login_attempt(string $ip, string $name, string $pass, string $actor = '', ?int &$blockedUntil = null): string
{
    return limited_login($ip, static fn(): bool => admin_password_matches(cfg('admins',[]),$name,$pass), $actor,
        login_account_key('admin', $name), true, $blockedUntil);
}

// the words for 'locked': how long still, or for good (0)
function login_blocked_text(?int $blockedUntil): string
{
    return $blockedUntil ? t('auth_blocked_wait', community_wait(max(1, $blockedUntil - time()))) : t('auth_blocked');
}

// 'ok', 'bad', 'locked' (this address, until $blockedUntil; 0: for good), 'wait' (this account) or 'busy'; Retry-After is
// sent with a wait that ends. $clear: a right password clears the limit of the address (an admin's always; by default
// only a try without $actor, so not a player's)
function limited_login(string $ip, callable $verify, string $actor = '', string $account = '', ?bool $clear = null, ?int &$blockedUntil = null): string
{
    $blockedUntil = null;
    if ($account !== '' && ($wait = login_account_wait($account)) > 0) {
        header('Retry-After: ' . $wait);
        return 'wait';
    }
    $policy = login_policy();
    $key = login_limit_key($ip);
    $slot = login_slot();
    if ($slot === false) return 'busy';
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q('INSERT INTO zs_web_login_limits (ip) VALUES (INET6_ATON(?)) ON DUPLICATE KEY UPDATE ip=VALUES(ip)',[$key]);
        $r = row('SELECT *,UNIX_TIMESTAMP() AS clock FROM zs_web_login_limits WHERE ip=INET6_ATON(?) FOR UPDATE',[$key]);
        $now = (int)$r['clock'];
        if ($r['permanent'] || $r['until_at'] > $now) {
            if ($now-(int)$r['blocked_log_at'] >= 300) {
                login_event($ip,'blocked',$actor);
                q('UPDATE zs_web_login_limits SET blocked_log_at=? WHERE ip=INET6_ATON(?)',[$now,$key]);
            }
            $result = 'locked';
            $blockedUntil = $r['permanent'] ? 0 : (int)$r['until_at'];
        } else {
            if ($verify()) {
                if ($clear ?? $actor === '') q('DELETE FROM zs_web_login_limits WHERE ip=INET6_ATON(?)',[$key]);
                if ($account !== '') login_account_result($account, true);
                $result = 'ok';
            } else {
                if ($account !== '') login_account_result($account, false);
                $start = (int)$r['window_start'];
                if ($start+$policy['window'] <= $now) { $start=$now; $r['failures']=0; }
                $fails = 1+(int)$r['failures'];
                $strikes = (int)$r['strikes']; $until=0;
                if ($fails >= $policy['tries']) {
                    $steps = $policy['penalties'];
                    $until = $now+$steps[min($strikes,count($steps)-1)];
                    $strikes = min($strikes+1,count($steps)); $fails=0; $start=0;
                }
                q('UPDATE zs_web_login_limits SET failures=?,window_start=?,strikes=?,until_at=?,last_at=? WHERE ip=INET6_ATON(?)',
                    [$fails,$start,$strikes,$until,$now,$key]);
                login_event($ip,$until ? 'penalty' : 'failed',$actor);
                $result = $until ? 'locked' : 'bad';
                if ($until) $blockedUntil = $until;
            }
        }
        $pdo->commit();
        if ($blockedUntil) header('Retry-After: ' . ($blockedUntil - $now));
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    finally { if ($slot) { flock($slot, LOCK_UN); fclose($slot); } }
    if (random_int(1,64) === 1) {
        q('DELETE FROM zs_web_login_events WHERE at_time < UNIX_TIMESTAMP()-'.LOGIN_KEEP_SECONDS.' LIMIT 512');
        q('DELETE FROM zs_web_login_limits WHERE permanent=0 AND GREATEST(last_at,until_at)<UNIX_TIMESTAMP()-'.LOGIN_KEEP_SECONDS.' LIMIT 512');
    }
    return $result;
}

function login_moderate(string $ip, string $action, string $admin): void
{
    $ip = login_limit_key($ip);
    $pdo = db(); $pdo->beginTransaction();
    try {
        if ($action === 'ban') {
            q('INSERT INTO zs_web_login_limits (ip,permanent,last_at) VALUES (INET6_ATON(?),1,UNIX_TIMESTAMP())
                ON DUPLICATE KEY UPDATE permanent=1,last_at=UNIX_TIMESTAMP()',[$ip]);
        } elseif ($action === 'clear') {
            q('DELETE FROM zs_web_login_limits WHERE ip=INET6_ATON(?)',[$ip]);
        } else throw new InvalidArgumentException(t('failed'));
        login_event($ip,$action,$admin);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
