<?php
declare(strict_types=1);

const PLAYER_STEAM_PROVIDER = 'https://steamcommunity.com/openid/login';
const PLAYER_OPENID_NS = 'http://specs.openid.net/auth/2.0';
const PLAYER_STEAM_BASE = '76561197960265728';

function player_private_transport(): bool
{
    if (in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')),['on','1'],true)) return true;
    // Permit a local development site. A TLS-terminating proxy must set HTTPS
    // in the trusted web server configuration, never from a public request header.
    return in_array($_SERVER['REMOTE_ADDR'] ?? '',['127.0.0.1','::1'],true) &&
        preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?$/Di',$_SERVER['HTTP_HOST'] ?? '') === 1;
}

// The pages a sign-in leads back to, each with the parameter it needs. Nothing else of an address is taken over.
const PLAYER_BACK = ['home'=>'','server'=>'','players'=>'','player'=>'id','lists'=>'','list'=>'id','maps'=>'','maplist'=>'','allmaps'=>'',
    'map'=>'map','preview'=>'map','run'=>'run','messages'=>'','notifications'=>'','requests'=>'','moderate'=>'','account'=>'tab'];
// those only for somebody signed in: a sign-out leads to the account instead
const PLAYER_BACK_SIGNED = ['messages','notifications','requests','moderate','account'];
// the tabs of the account by name: for a guest account_tab_list has none of them yet
const PLAYER_BACK_TABS = ['favorites','ratings','lists','uploads','follows','friends','sounds','privacy','notify','afdata','standing'];

// where the visitor is, or was before the sign-in page: ['back'=>page] with its parameter, [] for the account itself
function player_destination(): array
{
    $page = get_str('p',20) ?: 'home';
    // maptools, mapchange: the windows over a map; a link of an e-mail opens a tab of the account
    $target = $page === 'account' ? (get_str('back',20) ?: 'account') : ($page === 'maptools' || $page === 'mapchange' ? 'map' : $page);
    $param = PLAYER_BACK[$target] ?? null;
    if ($param === null) return [];
    if ($param === '') return ['back'=>$target];
    $value = get_str($param,$param === 'map' ? 64 : 12);
    if ($param === 'map') return $value !== '' ? ['back'=>$target,'map'=>$value] : [];
    if ($param === 'tab') return in_array($value,PLAYER_BACK_TABS,true) ? ['back'=>$target,'tab'=>$value] : [];
    return ctype_digit($value) && (int)$value > 0 ? ['back'=>$target,$param=>(int)$value] : [];
}

function player_signin_url(): string
{
    return url(['s'=>server_scope_param(),'p'=>'account'] + player_destination());
}

function player_return_url(array $dest): string
{
    $page = $dest['back'] ?? 'account';
    unset($dest['back']);
    return url(['s'=>server_scope_param(),'p'=>$page] + $dest);
}

function player_signout_url(): string
{
    $dest = player_destination();
    return player_return_url(in_array($dest['back'] ?? '',PLAYER_BACK_SIGNED,true) ? [] : $dest);
}

// The game canonicalises a personal SteamID64 as S + unsigned 32-bit account ID.
// Subtract in decimal so that a 32-bit PHP install can verify the same identifier.
function player_game_steam_key(string $id): ?string
{
    if (!preg_match('/^[0-9]{17}$/D',$id) || strcmp($id,PLAYER_STEAM_BASE) <= 0 ||
        strcmp($id,'76561202255233023') > 0) return null;
    $digits = '';
    $borrow = 0;
    for ($i = 16; $i >= 0; --$i) {
        $n = (int)$id[$i] - (int)PLAYER_STEAM_BASE[$i] - $borrow;
        $borrow = $n < 0 ? 1 : 0;
        $digits = ($n + 10 * $borrow) . $digits;
    }
    return 'S'.ltrim($digits,'0');
}

function player_steam_profiles(string $id): array
{
    $key = player_game_steam_key($id);
    if ($key === null) return [];
    $servers = registered_servers();
    $profiles = rows('SELECT server_id,profile_id,name FROM zs_players WHERE site_steam IN (?,?) ORDER BY server_id,profile_id',[$key,$id]);
    return array_values(array_filter($profiles,static function ($p) use ($servers) {
        return isset($servers[(int)$p['server_id']]);
    }));
}

function player_password_candidate(int $sid, string $login): ?array
{
    if ($sid === 0 && preg_match('/^#([1-9][0-9]{0,4}):([1-9][0-9]{0,9})$/D',$login,$m)) {
        $sid=(int)$m[1]; $login='#'.$m[2];
    }
    $ids=$sid ? [$sid] : array_keys(registered_servers());
    if (!$ids || ($sid && !isset(registered_servers()[$sid])) || $login === '' || strlen($login)>256) return null;
    $byId = preg_match('/^#([1-9][0-9]{0,9})$/D',$login,$m);
    $shared = has_table('zs_web_login_directory');
    $table = $shared ? 'zs_web_login_directory' : 'zs_player_credentials';
    $extra = $shared ? 'c.account_id,c.vote_key' : "0 AS account_id,'' AS vote_key";
    $sql = 'SELECT c.server_id,c.profile_id,c.account_stamp,c.salt,c.iterations,c.codepage,p.name,'.$extra.'
        FROM '.$table.' c JOIN zs_players p ON p.server_id=c.server_id AND p.profile_id=c.profile_id
        WHERE c.server_id IN ('.implode(',',array_map('intval',$ids)).') AND (p.site_steam IS NULL OR p.site_steam IN (\'\',\'0\',\'S0\')) AND ';
    $records = rows($sql.($byId ? 'c.profile_id=?' : 'p.name=?').' ORDER BY c.server_id,c.profile_id LIMIT 65',[$byId ? (int)$m[1] : $login]);
    if (count($records)===1) return $records[0];
    if (!$records || count($records)>=65 || !(int)$records[0]['account_id']) return null;
    foreach ($records as $r) if ((int)$r['account_id']!==(int)$records[0]['account_id']) return null;
    return $records[0];
}

// Several accounts without Steam of one server have this name, which the list of players shows to everybody: with a password on
// more than one of them the name signs nobody in (player_password_candidate), the number does.
function player_name_shared(int $sid, string $login): bool
{
    $ids = $sid ? [$sid] : array_keys(registered_servers());
    if (!$ids || $login === '' || $login[0] === '#' || strlen($login) > 256) return false;
    return (bool) rows('SELECT 1 FROM zs_players WHERE server_id IN ('.implode(',',array_map('intval',$ids)).') AND name=?
        AND (site_steam IS NULL OR site_steam IN (\'\',\'0\',\'S0\')) GROUP BY server_id HAVING COUNT(*)>1 LIMIT 1',[$login]);
}

// The PBKDF2 rounds most player passwords use (the game's setting), cached for an hour.
function player_typical_iterations(): int
{
    static $rounds = null;
    if ($rounds !== null) return $rounds;
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    if ($apcu) {
        $key = schema_cache_key('password_rounds');
        if (is_int($cached = apcu_fetch($key))) return $rounds = $cached;
    }
    $rounds = 100000;
    try {
        $table = has_table('zs_web_login_directory') ? 'zs_web_login_directory' : 'zs_player_credentials';
        $v = (int) val("SELECT iterations FROM $table GROUP BY iterations ORDER BY COUNT(*) DESC LIMIT 1");
        if ($v >= 1 && $v <= 2000000) $rounds = $v;
    } catch (Throwable $e) {
        // Keep the default: the login still works, only the timing hint is weaker.
    }
    if ($apcu) apcu_store($key, $rounds, 3600);
    return $rounds;
}

function player_password_bytes(string $pass, int $codepage): ?string
{
    if ($pass === '' || strlen($pass) > 256 || !mb_check_encoding($pass,'UTF-8')) return null;
    if ($codepage === 65001) return $pass;
    $encoding = [1250=>'Windows-1250',1252=>'Windows-1252'][$codepage] ?? 'ISO-8859-1';
    $bytes = @iconv('UTF-8',$encoding,$pass);
    return $bytes !== false && @iconv($encoding,'UTF-8',$bytes) === $pass ? $bytes : null;
}

// The count of wrong passwords of an account (login_account_key). Several spellings lead to one account ("#15", "#1:15",
// other accents of the name): they share its count. A name without an account counts as it was typed.
function player_login_key(int $sid, string $login): string
{
    $c = player_password_candidate($sid,$login);
    return login_account_key('player',$c === null ? $sid.'|'.$login
        : ((int)$c['account_id'] > 0 ? 'account:'.$c['account_id'] : 'profile:'.$c['server_id'].':'.$c['profile_id']));
}

// The check of a password of the game, without a session (also for the link of a profile, lib/profile_links.php):
// 'ok' with the profile in $candidate, else the answer of limited_login ('bad', 'locked' until $blockedUntil, 'wait', 'busy').
function player_password_check(int $sid, string $login, string $pass, ?array &$candidate, ?int &$blockedUntil = null): string
{
    $candidate = null;
    $found = null;
    $status = limited_login(login_address($_SERVER['REMOTE_ADDR'] ?? ''),function () use ($sid,$login,$pass,&$found) {
        $candidate = player_password_candidate($sid,$login);
        $found = $candidate;
        $salt = $candidate['salt'] ?? str_repeat('0',32);
        // An unknown account costs as many rounds as the accounts of the game use, so the time of
        // the answer does not tell whether a player name has a password.
        $rounds = (int)($candidate['iterations'] ?? player_typical_iterations());
        $bytes = player_password_bytes($pass,(int)($candidate['codepage'] ?? 65001));
        if ($rounds < 1 || $rounds > 2000000 || !preg_match('/^[a-f0-9]{32}$/Di',$salt)) return false;
        $proof = hash_pbkdf2('sha256',$bytes ?? '',hex2bin($salt),$rounds,64);
        if (!$candidate || $bytes === null) return false;
        $check = q('CALL zs_web_check_player(?,?,?,?)',[(int)$candidate['server_id'],(int)$candidate['profile_id'],$candidate['account_stamp'],$proof]);
        $ok = (bool)$check->fetchColumn();
        $check->closeCursor();
        return $ok;
    },'player',player_login_key($sid,$login),null,$blockedUntil);
    if ($status === 'ok') $candidate = $found;
    return $status;
}

function player_password_login(int $sid, string $login, string $pass, ?int &$blockedUntil = null): string
{
    $candidate = null;
    $status = player_password_check($sid,$login,$pass,$candidate,$blockedUntil);
    if ($status === 'ok') {
        // an account of the game linked to an account of the website signs in with that account only
        // (lib/profile_links.php); its identity is the one player_current gives it
        $key = (string)($candidate['vote_key'] ?? '') !== '' ? (string)$candidate['vote_key']
            : 'game:'.(int)$candidate['server_id'].':'.(int)$candidate['profile_id'].':'.$candidate['account_stamp'];
        if (profile_links_ready() && profile_link_target(community_owner($key)) !== null) return 'linked';
        player_set_session(['type'=>'game','sid'=>(int)$candidate['server_id'],'id'=>(int)$candidate['profile_id'],
            'stamp'=>$candidate['account_stamp'],'salt'=>$candidate['salt']]);
    }
    return $status;
}

function player_set_session(?array $account): void
{
    session_need();
    session_regenerate_id(true);
    unset($_SESSION['player'],$_SESSION['steam_auth'],$_SESSION['captcha_due']['player']);
    if ($account !== null) $_SESSION['player'] = $account + ['expires'=>time()+86400];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function player_current(): ?array
{
    $a = $_SESSION['player'] ?? null;
    if (!is_array($a) || ($a['expires'] ?? 0) < time()) return null;
    static $memo = [];
    $key = json_encode($a);
    if (array_key_exists($key,$memo)) return $memo[$key];
    $result = null;
    if ($a['type'] === 'steam') {
        $profiles = player_steam_profiles($a['steam']);
        if ($profiles) $result = ['key'=>'steam:'.$a['steam'],'profiles'=>$profiles];
    } elseif ($a['type'] === 'game') {
        $p = player_password_candidate((int)$a['sid'],'#'.$a['id']);
        if ($p && hash_equals($p['account_stamp'],$a['stamp']) && hash_equals($p['salt'],$a['salt'])) {
            $profiles=[$p];
            if ((int)$p['account_id']>0) {
                $servers=registered_servers();
                $profiles=rows('SELECT d.server_id,d.profile_id,p.name FROM zs_web_login_directory d
                    JOIN zs_players p ON p.server_id=d.server_id AND p.profile_id=d.profile_id
                    WHERE d.account_id=? AND (p.site_steam IS NULL OR p.site_steam IN (\'\',\'0\',\'S0\')) ORDER BY d.server_id,d.profile_id',[(int)$p['account_id']]);
                $profiles=array_values(array_filter($profiles,static fn($r)=>isset($servers[(int)$r['server_id']])));
            }
            $result = ['key'=>$p['vote_key'] ?: 'game:'.$a['sid'].':'.$a['id'].':'.$a['stamp'],'profiles'=>$profiles];
        }
    }
    // an account of the game linked to an account of the website signs in with that account only; the
    // accounts of the game linked to this one come with their profiles, marked as such (lib/profile_links.php)
    if ($result !== null && profile_links_ready()) {
        $self = community_owner($result['key']);
        if ($a['type'] === 'game' && profile_link_target($self) !== null) {
            $result = null;
        } else {
            $have = [];
            foreach ($result['profiles'] as $p) $have[(int)$p['server_id'].':'.(int)$p['profile_id']] = true;
            foreach (profile_links_of($self) as $link) {
                foreach ($link['profiles'] as $p) {
                    if (isset($have[$p['server_id'].':'.$p['profile_id']])) continue;
                    $have[$p['server_id'].':'.$p['profile_id']] = true;
                    $result['profiles'][] = $p + ['linked'=>true, 'link_size'=>count($link['profiles'])];
                }
            }
        }
    }
    return $memo[$key] = $result;
}

function player_rating_identity(): ?string
{
    return player_current()['key'] ?? null;
}

function player_steam_base_url(): ?string
{
    $url = rtrim((string)cfg('public_base_url',''),'/');
    $parts = parse_url($url);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
        !filter_var($url,FILTER_VALIDATE_URL)) return null;
    return $url;
}

function player_steam_begin(string $base): string
{
    $state = bin2hex(random_bytes(32));
    $return = $base.'/index.php?'.http_build_query(['s'=>server_scope_param(),'p'=>'account','steam'=>'return','state'=>$state]);
    session_need();
    $_SESSION['steam_auth'] = ['expires'=>time()+600,'return'=>$return,'state'=>$state,'dest'=>player_destination()];
    $select = PLAYER_OPENID_NS.'/identifier_select';
    return PLAYER_STEAM_PROVIDER.'?'.http_build_query(['openid.ns'=>PLAYER_OPENID_NS,'openid.mode'=>'checkid_setup',
        'openid.return_to'=>$return,'openid.realm'=>$base.'/','openid.claimed_id'=>$select,'openid.identity'=>$select],'','&',PHP_QUERY_RFC3986);
}

// PHP converts dots in query parameter names to underscores. Parse the OpenID
// fields directly and reject duplicate parameters before forwarding the assertion.
function player_openid_fields(string $query): ?array
{
    if (strlen($query) > 16384) return null;
    $fields = [];
    foreach (explode('&',$query) as $pair) {
        [$key,$value] = array_pad(explode('=',$pair,2),2,'');
        $key = urldecode($key);
        if (substr($key,0,7) !== 'openid.') continue;
        if (isset($fields[$key]) || !preg_match('/^openid\.[a-z_.0-9]+$/D',$key)) return null;
        $fields[$key] = urldecode($value);
    }
    return $fields;
}

function player_steam_assertion(array $f, string $return, int $clock): ?string
{
    $claim = $f['openid.claimed_id'] ?? '';
    if (($f['openid.ns'] ?? '') !== PLAYER_OPENID_NS || ($f['openid.mode'] ?? '') !== 'id_res' ||
        ($f['openid.op_endpoint'] ?? '') !== PLAYER_STEAM_PROVIDER || ($f['openid.return_to'] ?? '') !== $return ||
        ($f['openid.identity'] ?? '') !== $claim || empty($f['openid.sig']) || empty($f['openid.assoc_handle']) ||
        !preg_match('~^https?://steamcommunity\.com/openid/id/([0-9]{17})$~D',$claim,$m) ||
        player_game_steam_key($m[1]) === null) return null;
    $required = ['op_endpoint','claimed_id','identity','return_to','response_nonce','assoc_handle'];
    if (array_diff($required,explode(',',$f['openid.signed'] ?? ''))) return null;
    $nonce = $f['openid.response_nonce'] ?? '';
    if (!preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ).+$/D',$nonce,$n)) return null;
    $time = strtotime($n[1]);
    if ($time === false || gmdate('Y-m-d\TH:i:s\Z',$time) !== $n[1] || abs($clock-$time)>600) return null;
    return $m[1];
}

function player_steam_return(string $state, string $query, callable $provider): ?array
{
    $flow = $_SESSION['steam_auth'] ?? [];
    unset($_SESSION['steam_auth']);
    if (!$flow || $flow['expires'] < time() || !hash_equals($flow['state'],$state)) return null;
    $fields = player_openid_fields($query);
    if ($fields === null) return null;
    $id = player_steam_assertion($fields,$flow['return'],time());
    if ($id === null || !$provider($fields)) return null;
    return ['id'=>$id,'dest'=>$flow['dest']];
}

function player_steam_provider_confirms(array $fields): bool
{
    $fields['openid.mode'] = 'check_authentication';
    $ctx = stream_context_create(['http'=>['method'=>'POST','timeout'=>5,'follow_location'=>0,'max_redirects'=>0,
        'header'=>"Content-Type: application/x-www-form-urlencoded\r\nConnection: close\r\n",
        'content'=>http_build_query($fields,'','&',PHP_QUERY_RFC3986)],
        'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    $stream = @fopen(PLAYER_STEAM_PROVIDER,'rb',false,$ctx);
    if (!$stream) throw new RuntimeException('Steam verification unavailable');
    try {
        $meta = stream_get_meta_data($stream);
        $body = stream_get_contents($stream,8193);
        if (!preg_match('~^HTTP/\S+ 200(?: |$)~',$meta['wrapper_data'][0] ?? '') || $body === false || strlen($body)>8192)
            throw new RuntimeException('Steam verification unavailable');
        return in_array('is_valid:true',preg_split('/\r?\n/',$body),true);
    } finally {
        fclose($stream);
    }
}
