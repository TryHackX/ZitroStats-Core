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

// a password typed without an echo: PowerShell on Windows, stty elsewhere
function secret(string $prompt): string
{
    if (DIRECTORY_SEPARATOR === '\\') {
        // the prompt goes in single quotes of PowerShell, the whole command in the double ones of Windows
        $ps = 'powershell -NoProfile -Command "$s = Read-Host -AsSecureString -Prompt \'' . str_replace(['\'', '"'], '', $prompt)
            . '\'; [Runtime.InteropServices.Marshal]::PtrToStringBSTR([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s))"';
        $out = shell_exec($ps);
        return rtrim((string) $out, "\r\n");
    }
    echo $prompt;
    shell_exec('stty -echo');
    $s = (string) fgets(STDIN);
    shell_exec('stty echo');
    echo "\n";
    return rtrim($s, "\r\n");
}

$admins = is_file($file) ? (array) (require $file) : [];

if (($argv[1] ?? '') === '--remove') {
    $name = (string) ($argv[2] ?? '');
    if (!isset($admins[$name])) {
        fwrite(STDERR, "No admin \"$name\" in $file.\n");
        exit(1);
    }
    unset($admins[$name]);
} else {
    $name = line('Admin name: ');
    if ($name === '' || strlen($name) > 64 || preg_match('/[\x00-\x1f]/', $name)) {
        fwrite(STDERR, "A name of 1 to 64 characters.\n");
        exit(1);
    }
    $a = secret('Password, at least 10 characters');
    $b = secret('Again');
    if ($a !== $b) {
        fwrite(STDERR, "The two passwords differ.\n");
        exit(1);
    }
    if (strlen($a) < 10) {
        fwrite(STDERR, "Use at least 10 characters.\n");
        exit(1);
    }
    $admins[$name] = password_hash($a, PASSWORD_DEFAULT);
}

$php = "<?php\n// The admins of the panel: name => password hash (tools/set-admin.php writes this file).\nreturn "
    . var_export($admins, true) . ";\n";
if (file_put_contents($file, $php, LOCK_EX) === false) {
    fwrite(STDERR, "Could not write $file.\n");
    exit(1);
}
echo "Saved: " . count($admins) . " admin(s) in $file\n";
