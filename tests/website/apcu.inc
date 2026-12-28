<?php
// Shared by the tests of what the website keeps in APCu: a stand-in in memory that also tells for how long a value was
// kept ($GLOBALS['apcu_ttl']) and can be switched off ($GLOBALS['apcu_on']). Not a test itself; a PHP with the real APCu
// skips the tests that need it.
declare(strict_types=1);
if (extension_loaded('apcu')) {
    fwrite(STDERR, "skipped: this PHP has APCu, the test brings its own\n");
    exit(2);
}
$GLOBALS['apcu'] = $GLOBALS['apcu_ttl'] = [];
$GLOBALS['apcu_on'] = true;
function apcu_enabled(): bool { return $GLOBALS['apcu_on']; }
function apcu_fetch(string $key) { return $GLOBALS['apcu'][$key] ?? false; }
function apcu_store(string $key, $value, int $ttl = 0): bool
{
    $GLOBALS['apcu'][$key] = $value;
    $GLOBALS['apcu_ttl'][$key] = $ttl;
    return true;
}
