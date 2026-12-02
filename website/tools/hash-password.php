<?php
// Makes the password hash of an admin for config.php:
//   php tools/hash-password.php
// asks for the password twice (it is not shown and not kept anywhere) and prints the line to paste.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function ask(string $prompt): string
{
    echo $prompt;
    $hide = DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec');
    if ($hide) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($hide) {
        shell_exec('stty echo');
        echo "\n";
    }
    return rtrim((string) $line, "\r\n");
}

$name = $argv[1] ?? ask('Admin name: ');
$name = trim($name);
if ($name === '' || strlen($name) > 64 || preg_match('/[\'"\\\\\x00-\x1f]/', $name)) {
    fwrite(STDERR, "A name of 1 to 64 characters, without quotes or backslashes.\n");
    exit(1);
}
$a = ask('Password: ');
$b = ask('Again: ');
if ($a !== $b) {
    fwrite(STDERR, "The two passwords differ.\n");
    exit(1);
}
if (strlen($a) < 10) {
    fwrite(STDERR, "Use at least 10 characters.\n");
    exit(1);
}
echo "\nPut this line into 'admins' of config.php:\n\n";
echo "        '" . $name . "' => '" . password_hash($a, PASSWORD_DEFAULT) . "',\n\n";
