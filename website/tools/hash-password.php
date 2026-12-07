<?php
// Makes the password hash of an admin for config.php:
//   php tools/hash-password.php
// asks for the password twice (it is not shown and not kept anywhere) and prints the line to paste.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__.'/cli-password.php';
if (!isset($argv[1])) fwrite(STDERR,'Admin name: ');
$name=trim($argv[1] ?? (string)fgets(STDIN));
if ($name === '' || strlen($name) > 64 || preg_match('/[\'"\\\\\x00-\x1f]/', $name)) {
    fwrite(STDERR, "A name of 1 to 64 characters, without quotes or backslashes.\n");
    exit(1);
}
$hash=new_admin_hash();
echo "\nPut this line into 'admins' of config.php:\n\n";
echo '        '.var_export($name,true).' => '.var_export($hash,true).",\n\n";
