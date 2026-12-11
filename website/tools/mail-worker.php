<?php
// 7.7.0: the mail worker - sends the e-mails of the queue zs_web_mail (lib/mail.php): the codes and notices of the game
// servers ([Mail] Method = website) and the notifications of the website. Run it as the user of the website (it reads
// config.php and writes data_dir), never as root:
//   php tools/mail-worker.php --loop            a service (tools/zitrostats-mail.service): a pass every 3 seconds,
//                                                ends after --max-seconds (default 3600) for systemd to start it anew
//   php tools/mail-worker.php --once            one pass (a scheduled task every minute: Windows, shared hosting)
//   php tools/mail-worker.php --test <address>  queues a test e-mail and sends it
// One worker sends at a time (a lock of the database): a second one waits for the first or ends at once (--once).
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "Run the mail worker as the user of the website, not as root.\n");
    exit(2);
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';
require dirname(__DIR__) . '/lib/bootstrap.php';

$opts = getopt('', ['once', 'loop', 'test:', 'max-seconds:', 'quiet']);
$quiet = isset($opts['quiet']);
$say = static function (string $line) use ($quiet): void {
    if (!$quiet) echo '[', date('Y-m-d H:i:s'), '] ', $line, "\n";
};
if (!mail_ready()) {
    fwrite(STDERR, "The table zs_web_mail is missing: run tools/mail.sql as the owner of the database (install.py web does it).\n");
    exit(1);
}
if (isset($opts['test'])) {
    $to = trim((string) $opts['test']);
    if (!mail_address_ok($to)) {
        fwrite(STDERR, "Not a valid e-mail address.\n");
        exit(2);
    }
    mail_enqueue('test', $to, ['by' => 'tools/mail-worker.php'], null, mail_lang());
    $say('test e-mail queued for ' . mail_mask($to));
    $opts['once'] = false;
}
$loop = isset($opts['loop']) && !isset($opts['once']);
$max = max(60, (int) ($opts['max-seconds'] ?? 3600));
$started = time();
$lastBeat = 0;
$total = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'retry' => 0];

// the lock: a service waits for another worker (an admin's button), a single pass gives way to it
while (!mail_worker_lock()) {
    if (!$loop) {
        $say('another mail worker is sending; nothing to do');
        exit(0);
    }
    sleep(5);
    if (time() - $started > $max) exit(0);
}
$say('mail worker started (' . mail_settings()['transport'] . ', ' . ($loop ? 'loop' : 'one pass') . ')');
try {
    do {
        try {
            $n = mail_worker_pass(20);
        } catch (Throwable $e) {
            // the database went away: systemd starts the worker again (Restart=always)
            fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] ' . $e->getMessage() . "\n");
            exit(1);
        }
        foreach ($n as $k => $v) $total[$k] += $v;
        if ($n['sent'] + $n['failed'] + $n['skipped'] + $n['retry'] > 0) {
            $say(sprintf('sent %d, failed %d, not sent %d, to try again %d', $n['sent'], $n['failed'], $n['skipped'], $n['retry']));
        }
        if (time() - $lastBeat >= 30 || !$loop) {
            mail_worker_beat($total);
            $lastBeat = time();
        }
        if (!$loop) break;
        // what is left of a full pass goes at once, else a short wait
        if ($n['sent'] + $n['failed'] + $n['skipped'] + $n['retry'] < 20) sleep(3);
    } while (time() - $started < $max);
} finally {
    mail_worker_unlock();
}
exit($total['failed'] > 0 && !$loop ? 3 : 0);
