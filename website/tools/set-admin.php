<?php
// Sets the password of an admin of the panel (or adds the admin), in admins.php next to config.php:
//   php tools/set-admin.php            asks for the name and the password (twice)
//   php tools/set-admin.php --remove N  takes admin N out
// The password is not shown while it is typed and only its hash is written.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$cfgFile = getenv('ZS_WEB_CONFIG') ?: $root . '/config.php';
$file = dirname($cfgFile) . '/admins.php';

function line(string $prompt): string
{
    echo $prompt;
    return trim((string) fgets(STDIN));
}

require_once __DIR__.'/cli-password.php';

if (($argv[1] ?? '') === '--remove') {
    $name = (string) ($argv[2] ?? '');
    $hash=null;
} else {
    $name = line('Admin name: ');
    if ($name === '' || strlen($name) > 64 || preg_match('/[\x00-\x1f]/', $name)) {
        fwrite(STDERR, "A name of 1 to 64 characters.\n");
        exit(1);
    }
    $hash=new_admin_hash();
}

// Serialize changes from separate CLI invocations and publish a complete file to PHP readers.
umask(0027);
$lock=fopen(dirname($file).'/.zs-admin.lock','c');
if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Cannot lock the admin file.');
$tmp=null;
try {
    $admins=is_file($file) ? (array)(require $file) : [];
    if ($hash===null) {
        if (!isset($admins[$name])) throw new RuntimeException('No such admin in the admin file.');
        unset($admins[$name]);
    } else {
        $admins[$name]=$hash;
    }
    $php="<?php\nreturn ".var_export($admins,true).";\n";
    $tmp=tempnam(dirname($file),'.zs-admin-');
    if ($tmp===false || realpath(dirname($tmp))!==realpath(dirname($file)) || file_put_contents($tmp,$php)!==strlen($php))
        throw new RuntimeException('Could not prepare the admin file.');
    if (PHP_OS_FAMILY!=='Windows') {
        $template = is_file($file) ? $file : $cfgFile;
        if (is_file($template)) {
            if (fileowner($tmp)!==fileowner($template) && !chown($tmp,fileowner($template)))
                throw new RuntimeException('Could not preserve the admin file owner.');
            if (filegroup($tmp)!==filegroup($template) && !chgrp($tmp,filegroup($template)))
                throw new RuntimeException('Could not preserve the admin file group.');
        }
    }
    $mode=is_file($file) ? fileperms($file)&0660 : 0640;
    if (!chmod($tmp,$mode) || !rename($tmp,$file)) throw new RuntimeException('Could not replace the admin file.');
} finally {
    if ($tmp && is_file($tmp)) unlink($tmp);
    fclose($lock);
}
echo "Saved: " . count($admins) . " admin(s) in $file\n";
