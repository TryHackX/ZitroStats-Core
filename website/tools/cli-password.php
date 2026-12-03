<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function read_admin_secret(string $prompt): string
{
    fwrite(STDERR,$prompt.' ');
    if (!stream_isatty(STDIN)) return rtrim((string)fgets(STDIN),"\r\n");
    if (PHP_OS_FAMILY === 'Windows') {
        $command = '[Console]::OutputEncoding=[Text.UTF8Encoding]::new($false); '
            .'$s=Read-Host -AsSecureString; [Net.NetworkCredential]::new([string]::Empty,$s).Password';
        $proc = proc_open(['powershell.exe','-NoProfile','-Command',$command],[0=>STDIN,1=>['pipe','w'],2=>STDERR],$pipes);
        if (!is_resource($proc)) throw new RuntimeException('Cannot open a secure prompt');
        $value = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($proc)!==0 || $value===false) throw new RuntimeException('Password input failed');
        return rtrim($value,"\r\n");
    }
    exec('stty -echo',$ignored,$status);
    if ($status!==0) throw new RuntimeException('Cannot hide password input');
    try { return rtrim((string)fgets(STDIN),"\r\n"); }
    finally { exec('stty echo'); fwrite(STDERR,"\n"); }
}

function new_admin_hash(): string
{
    $pass=read_admin_secret('Password:');
    if ($pass!==read_admin_secret('Again:')) throw new RuntimeException('The two passwords differ.');
    if (strlen($pass)<10 || strlen($pass)>72 || str_contains($pass,"\0"))
        throw new RuntimeException('Use 10 to 72 bytes for the panel password.');
    return password_hash($pass,PASSWORD_DEFAULT);
}
