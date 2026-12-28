<?php
// php tests/website/bootstrap_config.php: what lib/bootstrap.php makes of the configuration: the admins of admins.php join
// those of config.php (a name may be all digits), and the file of a session lives as long as a player's sign-in.
declare(strict_types=1);
require __DIR__ . '/common.inc';
$dir = sys_get_temp_dir() . '/zs-bootstrap-' . bin2hex(random_bytes(4));
mkdir($dir);
register_shutdown_function(static function () use ($dir): void { array_map('unlink', glob($dir . '/*')); rmdir($dir); });
file_put_contents($dir . '/config.php', '<?php return ' . var_export(['servers' => [1 => 'A'], 'data_dir' => $dir, 'admins' => ['Alice' => 'a', '4711' => 'old', 'Carol' => 'c']], true) . ';');
file_put_contents($dir . '/admins.php', '<?php return ' . var_export(['4711' => 'new', 'Bob' => 'b'], true) . ';');
putenv('ZS_WEB_CONFIG=' . $dir . '/config.php');
$_SERVER += ['SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '203.0.113.5'];
ob_start();
require dirname(__DIR__, 2) . '/website/lib/bootstrap.php';
ob_end_clean();
ini_set('display_errors', '1');
same(['Alice' => 'a', '4711' => 'new', 'Carol' => 'c', 'Bob' => 'b'], cfg('admins'), 'admins.php joins and wins');
check((int) ini_get('session.gc_maxlifetime') >= 86400, 'a session file outlives the day of a sign-in');
echo "The configuration OK\n";
