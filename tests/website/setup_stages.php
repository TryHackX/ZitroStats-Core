<?php
// php tests/website/setup_stages.php: the setup of a new website (tools/setup.php) names the stage it failed at and gives
// one hint - never a password or the text of an exception. No database: the stages behind the connection are in
// tests/installer_database.py.
declare(strict_types=1);
require __DIR__ . '/common.inc';
$web = dirname(__DIR__, 2) . '/website';
$site = sys_get_temp_dir() . '/zs-setup-' . bin2hex(random_bytes(4));
mkdir("$site/tools", 0700, true);
copy("$web/tools/setup.php", "$site/tools/setup.php");
copy("$web/config.sample.php", "$site/config.sample.php");

// a run of a PHP with these options: its exit code and what it says
function run(array $php, string $input = ''): array
{
    $p = proc_open([PHP_BINARY, ...$php], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($p), $said];
}

function fails_at(string $stage, array $config, array $php = []): string
{
    global $site;
    $config += ['timezone' => 'UTC', 'public_base_url' => '',
        'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'soldat_stats', 'user' => 'zitroweb', 'pass' => 'database secret']];
    [$code, $said] = run([...$php, "$site/tools/setup.php"],
        json_encode(['config' => $config, 'admin' => 'admin', 'password' => 'panel secret']));
    same(1, $code, "$stage: the setup fails");
    check(strpos($said, "Website setup failed at: $stage. ") !== false, "$stage is named: $said");
    check(!preg_match('/secret|SQLSTATE|setup\.php|Stack trace/', $said), "$stage: no password, no exception: $said");
    return $said;
}

try {
    // a port nobody listens on
    $free = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($free, false), ':'), 1);
    fclose($free);
    fails_at('database connection', ['db' => ['host' => '127.0.0.1', 'port' => $port, 'name' => 'soldat_stats', 'user' => 'zitroweb', 'pass' => 'database secret']]);
    fails_at('timezone', ['timezone' => 'Europe/Nowhere']);
    fails_at('HTTPS streams', ['public_base_url' => 'https://stats.example'], ['-d', 'allow_url_fopen=0']);

    // without php.ini a PHP has only what is built into it
    $bare = array_map('strtolower', json_decode(run(['-n', '-r', 'echo json_encode(get_loaded_extensions());'])[1], true));
    $load = ['-n', '-d', 'extension_dir=' . ini_get('extension_dir')];
    if (!in_array('pdo_mysql', $bare, true)) {
        $said = fails_at('PHP extensions', [], $load);
        check(strpos($said, 'pdo_mysql') !== false && strpos($said, 'php.ini') !== false, 'what is missing and where to turn it on: ' . $said);
        same(!in_array('mbstring', $bare, true), strpos($said, 'mbstring') !== false, 'mbstring, when it is missing too');
        if (!in_array('mbstring', $bare, true)) {
            $said = fails_at('PHP extensions', [], [...$load, '-d', 'extension=mbstring']);
            check(strpos($said, 'pdo_mysql') !== false && strpos($said, 'mbstring') === false, 'only pdo_mysql is missing: ' . $said);
        }
    }
    echo "setup stages: OK\n";
} finally {
    foreach (['tools/setup.php', 'config.sample.php', 'config.php', 'admins.php'] as $file) @unlink("$site/$file");
    rmdir("$site/tools");
    rmdir($site);
}
