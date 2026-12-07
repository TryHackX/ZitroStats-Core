<?php
// CLI helper for install.py. Passwords arrive through a private stdin pipe.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
try {
    $setup=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    $root=dirname(__DIR__);
    if (file_exists("$root/config.php") || file_exists("$root/admins.php")) throw new RuntimeException('existing');
    $config=array_replace(require "$root/config.sample.php",$setup['config']);
    $db=$config['db'];
    if (preg_match('/[;\x00-\x1F]/',(string)$db['host'].(string)$db['name'])) throw new RuntimeException('invalid database field');
    new DateTimeZone($config['timezone']);
    if (!extension_loaded('mbstring') || !extension_loaded('iconv')) throw new RuntimeException('character encoding');
    if (!empty($config['public_base_url']) && (!ini_get('allow_url_fopen') || !in_array('https',stream_get_wrappers(),true))) throw new RuntimeException('HTTPS transport');
    $pdo=new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4",$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    foreach (['zs_players','zs_web_login_limits','zs_web_login_events','zs_web_ratings'] as $table) $pdo->query("SELECT 1 FROM $table LIMIT 0");
    $pdo->query('SELECT server_id,profile_id,account_stamp,salt,iterations,codepage FROM zs_player_credentials LIMIT 0');
    $pass=$setup['password'] ?? null;
    if (!is_string($pass) || strlen($pass)<10 || strlen($pass)>72 || str_contains($pass,"\0"))
        throw new RuntimeException('Use 10 to 72 UTF-8 bytes for the panel password.');
    $admins=[$setup['admin']=>password_hash($pass,PASSWORD_DEFAULT)];
    umask(0027);
    foreach (['config'=>$config,'admins'=>$admins] as $file=>$values) {
        if (file_put_contents("$root/$file.php","<?php\nreturn ".var_export($values,true).";\n")===false) throw new RuntimeException('write');
    }
} catch (Throwable $e) {
    fwrite(STDERR,"Website setup failed. Check PHP extensions (pdo_mysql, mbstring, iconv), HTTPS streams for Steam, timezone, database credentials, mirror tables, web grants and directory permissions.\n");
    exit(1);
}
