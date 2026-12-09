<?php
// 7.5.0: who sent the maps of the approved packages (lib/uploads.php uploads_credit_sync), read once from the reviews
// of the rotation folders; the website does it again every hour by itself. Run it as the user of the website (the
// owner of data_dir and of the folders of the rotations), never as root, for example:
//   sudo -u www-data php tools/upload-credits.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "Run this as the user of the website, not as root.\n");
    exit(2);
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';
require dirname(__DIR__) . '/lib/bootstrap.php';
if (!uploads_ready() || !social_ready('credits')) {
    echo "The tables of the community are not there yet (tools/community.sql).\n";
    exit(1);
}
echo 'Maps credited: ', uploads_credit_sync(), "\n";
