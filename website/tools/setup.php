<?php
// CLI helper for install.py. Passwords arrive through a private stdin pipe.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// the stage that runs and one hint for it, for the message of a failure: an exception could show a password
$stage='reading the setup'; $hint='install.py web runs this file, in a new website directory.';
$ini=php_ini_loaded_file() ?: 'php.ini (this PHP has none: copy its php.ini-production to that name)';
try {
    $setup=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    $root=dirname(__DIR__);
    if (file_exists("$root/config.php") || file_exists("$root/admins.php")) throw new RuntimeException('existing');
    $config=array_replace(require "$root/config.sample.php",$setup['config']);
    $db=$config['db'];
    $stage='PHP version'; $hint='This is PHP '.PHP_VERSION.', the website needs 8.1 or newer (--php).';
    if (PHP_VERSION_ID<80100) throw new RuntimeException('version');
    $stage='PHP extensions';
    $missing=array_filter(['pdo_mysql','mbstring','iconv'],fn($name)=>!extension_loaded($name));
    $hint='Missing: '.implode(', ',$missing).". Install them for this PHP, or turn them on in $ini.";
    if ($missing) throw new RuntimeException('extensions');
    $stage='timezone'; $hint='Give --timezone a name PHP knows, for example Europe/Warsaw or UTC.';
    new DateTimeZone($config['timezone']);
    $stage='HTTPS streams'; $hint="Turn on openssl and allow_url_fopen in $ini: the sign-in with Steam needs them.";
    if (!empty($config['public_base_url']) && (!ini_get('allow_url_fopen') || !in_array('https',stream_get_wrappers(),true))) throw new RuntimeException('HTTPS transport');
    $stage='database connection'; $hint='Check --host, --port, --database, --user, --account-host and the password of the website account.';
    if (preg_match('/[;\x00-\x1F]/',(string)$db['host'].(string)$db['name'])) throw new RuntimeException('invalid database field');
    $pdo=new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4",$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $stage='tables and grants'; $hint='Start the game with its SQL tables first, then apply the website grants ("Prepare SQL manually" in INSTALL.md).';
    foreach (['zs_players','zs_web_login_limits','zs_web_login_events','zs_web_ratings'] as $table) $pdo->query("SELECT 1 FROM $table LIMIT 0");
    $pdo->query('SELECT server_id,profile_id,account_stamp,salt,iterations,codepage FROM zs_player_credentials LIMIT 0');
    $stage='panel password'; $hint='Use 10 to 72 UTF-8 bytes.';
    $pass=$setup['password'] ?? null;
    if (!is_string($pass) || strlen($pass)<10 || strlen($pass)>72 || str_contains($pass,"\0"))
        throw new RuntimeException('password');
    $stage='writing config.php'; $hint='Check the free space and the rights of the directory the website goes to.';
    $admins=[$setup['admin']=>password_hash($pass,PASSWORD_DEFAULT)];
    umask(0027);
    foreach (['config'=>$config,'admins'=>$admins] as $file=>$values) {
        if (file_put_contents("$root/$file.php","<?php\nreturn ".var_export($values,true).";\n")===false) throw new RuntimeException('write');
    }
} catch (Throwable $e) {
    fwrite(STDERR,"Website setup failed at: $stage. $hint\n");
    exit(1);
}
