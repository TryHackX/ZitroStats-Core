<?php
// Called by test_mysql when passed a PHP executable as its sixth argument.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || $argc !== 7) {
    echo "skipped: test_mysql runs it with a database\n";
    exit(2);
}
[, $phase,$host,$port,$database,$user,$id]=$argv;
if (!in_array($host,['127.0.0.1','localhost','::1'],true) || !preg_match('/^zs_test_playerauth_[a-z0-9_]+$/D',$database)) {
    throw new RuntimeException('The native authentication fixture requires a disposable local zs_test_playerauth_* database');
}
function cfg(string $key,$default=null) {
    global $host,$port,$database,$user;
    if ($key==='db') return ['host'=>$host,'port'=>$port,'name'=>$database,'user'=>$user,'pass'=>getenv('ZS_TEST_PLAYER_DB_PASSWORD') ?: ''];
    return $default;
}
function registered_servers(): array {return [7777=>['name'=>'Test']];}
function login_policy(): array {return ['window'=>300,'tries'=>5,'penalties'=>[60]];}
// the lock files of the parallel password checks (lib/login_security.php login_slot) go to the test's folder
function site_state_path(string $file): string {return getcwd().DIRECTORY_SEPARATOR.$file;}
// 7.5.1: no account of the website links game accounts here (lib/profile_links.php is not part of this check)
function profile_links_ready(): bool {return false;}
// lib/bootstrap.php: the session is started here by the fixture itself
function session_need(): bool {return session_status() === PHP_SESSION_ACTIVE || session_start();}
$web=__DIR__.'/../../website';
define('ZS_ROOT', realpath($web));
require $web.'/lib/db.php';
require $web.'/lib/auth.php';
require $web.'/lib/player_auth.php';
$_SERVER['REMOTE_ADDR']='127.0.0.1';
session_save_path((string)getcwd());
$previous='test-player-session';
if ($phase==='registered') {
    foreach (['security','player-auth'] as $schema) {
        foreach (explode(';',(string)file_get_contents($web.'/tools/'.$schema.'.sql')) as $statement) {
            if (trim($statement)!=='') db()->exec($statement);
        }
    }
    session_start();
    if (player_password_login(7777,'#'.$id,'GameTest!987')!=='ok' || player_rating_identity()===null)
        throw new RuntimeException('Game password failed on website');
    file_put_contents($previous,session_id());
} elseif ($phase==='removed') {
    session_id((string)file_get_contents($previous));
    session_start();
    if (empty($_SESSION['player']) || player_rating_identity()!==null || player_password_login(7777,'#'.$id,'GameTest!987')!=='bad')
        throw new RuntimeException('Registration removal did not revoke the web session and password');
    unlink($previous);
    session_destroy();
} else exit(2);
