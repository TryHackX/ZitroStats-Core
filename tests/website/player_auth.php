<?php
// Run from the project: php tests/website/player_auth.php (pdo_sqlite, mbstring, iconv).
declare(strict_types=1);
require __DIR__ . '/common.inc';
define('ZS_ROOT',dirname(__DIR__,2).'/website');
require ZS_ROOT.'/lib/player_auth.php';
require ZS_ROOT.'/lib/login_security.php';

function get_str(string $k,int $max=64): string { return mb_substr(trim((string)($_GET[$k] ?? '')),0,$max); }
function url(array $p): string { return '?'.http_build_query($p); }
function server_scope_param(): string { return (string)($_GET['s'] ?? 1); }
function session_need(): void {}
function registered_servers(): array { return [1=>['name'=>'A'],2=>['name'=>'B']]; }
// no linked accounts of the game here (lib/profile_links.php has its own checks)
function profile_links_ready(): bool { return false; }
function has_table(string $name): bool { global $pdo; return (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE name=".$pdo->quote($name))->fetchColumn(); }
function rows(string $sql,array $args): array
{
    global $pdo;
    $st=$pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE zs_players (server_id INTEGER,profile_id INTEGER,name TEXT,site_steam TEXT);
    CREATE TABLE zs_player_credentials (server_id INTEGER,profile_id INTEGER,account_stamp TEXT,salt TEXT,iterations INTEGER,codepage INTEGER);');
$pdo->exec("INSERT INTO zs_players VALUES (1,3,'Twin','S123'),(2,9,'Different','76561197960265851'),
    (99,1,'Unregistered','S123'),(1,6,'Twin',NULL),(1,8,'Twin',NULL),(2,10,'P','S77');
    INSERT INTO zs_player_credentials VALUES (1,3,'stamp','salt',10000,1250),(1,6,'first','salt1',10000,1250),(1,8,'second','salt2',10000,1250);");
check(player_game_steam_key('76561197960265729')==='S1' && player_game_steam_key('76561202255233023')==='S4294967295','Steam account bounds');
check(player_game_steam_key(PLAYER_STEAM_BASE)===null && player_game_steam_key('76561202255233024')===null,'outside Steam account bounds');
$id='76561197960265851';
$profiles=player_steam_profiles($id);
check(array_column($profiles,'name')===['Twin','Different'],'only registered servers, canonical and 64-bit IDs');
check(player_password_candidate(1,'Twin')===null && player_password_candidate(1,'#3')===null,'ambiguous name and Steam ownership block password');
check(player_password_candidate(1,'#8')['account_stamp']==='second' && player_password_candidate(2,'#8')===null,'game ID scoped by server');
check(player_name_shared(1,'Twin') && player_name_shared(0,'Twin') && !player_name_shared(1,'#8') && !player_name_shared(1,'Nobody') && !player_name_shared(2,'Twin') && !player_name_shared(9,'Twin'),
    'a name several accounts without Steam have: the sign-in asks for the number');
check(!player_name_shared(1,'P') && !player_name_shared(2,'Different'),'... not one that plays with Steam, nor the only one of its name');
check(player_password_bytes('Żółć',1250)===hex2bin('aff3b3e6') && player_password_bytes('Ż',1252)===null,'game password codepage');
$return='https://example.com/stats/index.php?s=1&p=account&steam=return&state=fake';
$claim='https://steamcommunity.com/openid/id/'.$id;
$nonce=gmdate('Y-m-d\TH:i:s\Z').'fixture';
$signed='signed,op_endpoint,claimed_id,identity,return_to,response_nonce,assoc_handle';
$fields=['openid.ns'=>PLAYER_OPENID_NS,'openid.mode'=>'id_res','openid.return_to'=>$return,
    'openid.op_endpoint'=>PLAYER_STEAM_PROVIDER,'openid.identity'=>$claim,'openid.claimed_id'=>$claim,
    'openid.signed'=>$signed,'openid.assoc_handle'=>'fixture','openid.sig'=>'dummy','openid.response_nonce'=>$nonce];
$query=http_build_query($fields);
$flow=['expires'=>time()+30,'return'=>$return,'state'=>'fake','dest'=>['back'=>'run','run'=>2]];
$accept=static function ($f) use ($fields) { return $f===$fields; };
$_SESSION=['steam_auth'=>$flow];
$ok=player_steam_return('fake',$query,$accept);
check($ok===['id'=>$id,'dest'=>$flow['dest']] && player_steam_return('fake',$query,$accept)===null,'verified callback consumed once');
$_SESSION['steam_auth']=$flow;
check(player_steam_return('wrong state',$query,$accept)===null,'wrong browser state');
$_SESSION['steam_auth']=$flow;
check(player_steam_return('fake',$query,static function () { return false; })===null,'provider rejection');
foreach (['openid.signed'=>'identity','openid.return_to'=>'https://example.com/',
    'openid.identity'=>'https://steamcommunity.com/openid/id/76561197960265729','openid.response_nonce'=>'2000-01-01T00:00:00Zold',
    'openid.op_endpoint'=>'https://example.com/test'] as $field=>$value)
    check(player_steam_assertion([$field=>$value]+$fields,$return,time())===null,'invalid '.$field);
check(player_openid_fields($query.'&openid.identity=x')===null,'duplicate OpenID field');
$_SERVER['REMOTE_ADDR']='127.0.0.1';
$_SERVER['HTTP_HOST']='public.example';
unset($_SERVER['HTTPS']);
$_SERVER['HTTP_X_FORWARDED_PROTO']='https';
check(!player_private_transport(),'untrusted forwarding header');
$_SERVER['HTTP_HOST']='127.0.0.1:8100';
check(player_private_transport(),'local development host');
$pdo->exec("INSERT INTO zs_players VALUES (1,21,'Shared',NULL),(2,41,'Shared',NULL);
    CREATE TABLE zs_web_login_directory (server_id INTEGER,profile_id INTEGER,account_stamp TEXT,salt TEXT,
    iterations INTEGER,codepage INTEGER,account_id INTEGER,vote_key TEXT);
    INSERT INTO zs_web_login_directory VALUES (1,21,'one','salt',10000,1250,123,'existing-owner'),
    (2,41,'two','salt',10000,1250,123,'existing-owner');");
check((int)player_password_candidate(0,'Shared')['account_id']===123,'same login resolves across linked servers');
// every spelling of an account counts its wrong passwords together; names without an account each for itself
$shared=player_login_key(0,'Shared');
foreach ([[0,'#1:21'],[0,'#2:41'],[1,'#21'],[2,'Shared'],[2,'#41']] as [$sid,$login])
    check(player_login_key($sid,$login)===$shared,"one count for $sid $login");
check(player_login_key(0,'Nobody')===login_account_key('player','0|Nobody') && player_login_key(0,'Nobody')!==player_login_key(0,'Nobody2'),'an unknown name counts as typed');
$pdo->exec("UPDATE zs_web_login_directory SET account_id=0");
check(player_login_key(1,'Shared')===player_login_key(0,'#1:21') && player_login_key(1,'Shared')!==player_login_key(2,'Shared'),'without a shared account each profile has its count');
$pdo->exec("UPDATE zs_web_login_directory SET account_id=123");
$_SESSION['player']=['type'=>'game','sid'=>2,'id'=>41,'stamp'=>'two','salt'=>'salt','expires'=>time()+60];
check(count(player_current()['profiles'])===2 && player_rating_identity()==='existing-owner','both profiles and original vote identity');
$pdo->exec("UPDATE zs_web_login_directory SET account_id=124 WHERE server_id=2");
check(player_password_candidate(0,'Shared')===null,'identical names with distinct registrations require a qualified login');
// a sign-in leads back to the page the visitor came from, also over Steam; a sign-out only to one that is open to all
$pages=[['home',[]],['server',[]],['players',[]],['player',['id'=>'7']],['lists',[]],['list',['id'=>'7']],['maps',[]],['maplist',[]],['allmaps',[]],
    ['map',['map'=>'ctf_Ash & co']],['preview',['map'=>'ctf_Ash']],['run',['run'=>'12']],['messages',[]],['notifications',[]],['requests',[]],['moderate',[]],['account',['tab'=>'privacy']]];
foreach ($pages as [$p,$with]) {
    $_GET=['s'=>'2','p'=>$p]+$with+['x'=>'1'];
    parse_str(substr(player_signin_url(),1),$_GET);
    check($_GET['p']==='account' && !isset($_GET['x']),"$p: the sign-in page");
    $back='?'.http_build_query(['s'=>'2','p'=>$p]+$with);
    check(player_return_url(player_destination())===$back,"$p: back to the page");
    player_steam_begin('https://example.com');
    check(player_return_url($_SESSION['steam_auth']['dest'])===$back,"$p: the same way over Steam");
    $signed=in_array($p,['messages','notifications','requests','moderate','account'],true);
    check(player_signout_url()===($signed ? '?s=2&p=account' : $back),"$p: a sign-out");
}
$_GET=['s'=>'all'];
check(player_signin_url()==='?s=all&p=account&back=home','the start page of all servers');
$_GET=['s'=>'1','p'=>'maptools','map'=>'ctf_Ash'];
check(player_return_url(player_destination())==='?s=1&p=map&map=ctf_Ash','the window over a map leads to the map');
foreach ([['p'=>'player','id'=>'-1'],['p'=>'player','id'=>'x'],['p'=>'run','run'=>'0'],['p'=>'list'],['p'=>'map'],['p'=>'account'],['p'=>'account','tab'=>'strange'],
    ['p'=>'account','back'=>'admin'],['p'=>'account','back'=>'https://example.com'],['p'=>'account','back'=>'player','id'=>'7x'],['p'=>'community']] as $bad) {
    $_GET=['s'=>'1']+$bad;
    check(player_return_url(player_destination())==='?s=1&p=account','no such target: '.json_encode($bad));
}
echo "Player authentication checks passed.\n";
