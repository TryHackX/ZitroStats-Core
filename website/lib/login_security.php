<?php
declare(strict_types=1);

const LOGIN_PENALTIES = [900, 3600, 86400, 604800, 2592000, 7776000, 15552000];

function login_address(string $text): string
{
    $ip = @inet_pton(trim($text));
    if ($ip === false) throw new InvalidArgumentException(t('invalid_ip'));
    if (strlen($ip) === 16 && substr($ip,0,12) === str_repeat("\0",10)."\xff\xff") $ip = substr($ip,12);
    return inet_ntop($ip);
}

function login_event(string $ip, string $event, string $actor = ''): void
{
    q('INSERT INTO zs_web_login_events (at_time,ip,event,actor) VALUES (UNIX_TIMESTAMP(),INET6_ATON(?),?,?)',[$ip,$event,$actor]);
}

// A hash of the same algorithm and cost as the real admins' hashes, so an unknown name takes as
// long to refuse as a wrong password (the time does not tell which admin names exist).
function login_dummy_hash(array $admins): string
{
    $sample = (string) (reset($admins) ?: '');
    $info = $sample !== '' ? password_get_info($sample) : ['algo' => null, 'options' => []];
    $algo = $info['algo'] ?: PASSWORD_DEFAULT;
    $options = $info['options'] ?: [];
    $key = 'zitrostats.dummyhash.' . hash('sha256', serialize([$algo, $options]));
    if (function_exists('apcu_enabled') && apcu_enabled()) {
        $cached = apcu_fetch($key);
        if (is_string($cached)) return $cached;
    }
    $hash = password_hash(bin2hex(random_bytes(16)), $algo, $options);
    if (function_exists('apcu_enabled') && apcu_enabled()) apcu_store($key, $hash, 86400);
    return $hash;
}

function login_attempt(string $ip, string $name, string $pass): string
{
    return limited_login($ip, function () use ($name,$pass): bool {
        $admins = cfg('admins',[]);
        $known = is_string($admins[$name] ?? null);
        $hash = $known ? $admins[$name] : login_dummy_hash($admins);
        return password_verify($pass,$hash) && $known;
    });
}

function limited_login(string $ip, callable $verify, string $actor = ''): string
{
    $policy = login_policy();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q('INSERT INTO zs_web_login_limits (ip) VALUES (INET6_ATON(?)) ON DUPLICATE KEY UPDATE ip=VALUES(ip)',[$ip]);
        $r = row('SELECT *,UNIX_TIMESTAMP() AS clock FROM zs_web_login_limits WHERE ip=INET6_ATON(?) FOR UPDATE',[$ip]);
        $now = (int)$r['clock'];
        if ($r['permanent'] || $r['until_at'] > $now) {
            if ($now-(int)$r['blocked_log_at'] >= 300) {
                login_event($ip,'blocked',$actor);
                q('UPDATE zs_web_login_limits SET blocked_log_at=? WHERE ip=INET6_ATON(?)',[$now,$ip]);
            }
            $result = 'locked';
        } else {
            if ($verify()) {
                if ($actor === '') q('DELETE FROM zs_web_login_limits WHERE ip=INET6_ATON(?)',[$ip]);
                $result = 'ok';
            } else {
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
                    [$fails,$start,$strikes,$until,$now,$ip]);
                login_event($ip,$until ? 'penalty' : 'failed',$actor);
                $result = $until ? 'locked' : 'bad';
            }
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    if (random_int(1,64) === 1) {
        q('DELETE FROM zs_web_login_events WHERE at_time < UNIX_TIMESTAMP()-15552000 LIMIT 512');
        q('DELETE FROM zs_web_login_limits WHERE permanent=0 AND GREATEST(last_at,until_at)<UNIX_TIMESTAMP()-15552000 LIMIT 512');
    }
    return $result;
}

function login_moderate(string $ip, string $action, string $admin): void
{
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
