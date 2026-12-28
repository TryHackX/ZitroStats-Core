<?php
// php tests/website/guest_without_session.php: a guest reads the page of a map and watches a run without a session. A play
// is counted only from a page of this website, one guest for a whole network, at most 60 a minute; the vote on a map's
// difficulty has no code of a form while a guest cannot press it.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/util.php';
final class Answer extends RuntimeException {}
define('ZS_ROOT', __DIR__);
$GLOBALS['visitors'] = [];
$key = tempnam(sys_get_temp_dir(), 'zs');
file_put_contents($key, "<?php\nreturn '" . str_repeat('ab', 32) . "';\n");
$GLOBALS['keyfile'] = $key;
register_shutdown_function(static fn() => @unlink($key));
function api_out(int $code, $data, string $etag = ''): void { throw new Answer((string) $code); }
function csrf_ok(): bool { return false; }
function csrf_field(): string { return '<input name="csrf">'; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return true; }
function cfg(string $key, $default = null) { return $default; }
function all_servers_view(): bool { return false; }
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb']]; }
function player_rating_identity(): ?string { return null; }
function community_ready(): bool { return true; }
function coop_requests_on(int $sid): bool { return true; }
function community_set(string $key) { return true; }
function community_viewer(): ?array { return $GLOBALS['viewer'] ?? null; }
function community_profile_ids(array $profiles, int $sid): array { return [3]; }
function community_here(): string { return ''; }
function player_signin_url(): string { return '/signin'; }
function t(string $k, ...$a): string { return $k; }
function lang(): string { return 'en'; }
function rows(string $sql, array $args = []): array { return []; }
// the viewer has finished the map and has not voted
function val(string $sql, array $args = []) { return str_contains($sql, 'zs_climb_times') ? 1 : 0; }
function site_state_path(string $file): string { return $GLOBALS['keyfile']; }
final class Statement { public function rowCount(): int { return 1; } }
final class Connection
{
    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack(): void {}
}
function db(): Connection { return new Connection(); }
function q(string $sql, array $args = []): Statement
{
    if (str_contains($sql, 'INTO zs_web_run_plays')) $GLOBALS['visitors'][] = $args[0];
    return new Statement();
}
require __DIR__ . '/../../website/lib/run_community.php';
require __DIR__ . '/../../website/lib/social.php';
require __DIR__ . '/../../website/lib/tiers.php';

$play = static function (array $headers): string {
    $_SERVER = $headers + ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'stats.example:8080', 'REMOTE_ADDR' => '192.0.2.1'];
    $_POST = ['run' => '5', 'date' => '2026-12-01 10:00:00', 'csrf' => 'of a page opened before'];
    try {
        record_web_play();
    } catch (Answer $a) {
        return $a->getMessage();
    }
    return 'no answer';
};
$own = ['HTTP_SEC_FETCH_SITE' => 'same-origin'];
same('200', $play($own), 'a page of the website');
same('403', $play(['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://stats.example:8080']), 'another website');
same('403', $play(['HTTP_SEC_FETCH_SITE' => 'same-site']), 'another address of the domain');
same('200', $play(['HTTP_ORIGIN' => 'https://Stats.example:8080']), 'an older browser: the address in Origin');
same('403', $play(['HTTP_ORIGIN' => 'https://other.example']), 'an older browser on another website');
same('403', $play([]), 'a program that says neither');
same('403', $play(['HTTP_HOST' => '']), 'nor its host');
same('403', $play($own + ['REQUEST_METHOD' => 'GET']), 'only a POST counts');

$GLOBALS['visitors'] = [];
foreach (['2001:db8:1:2::1', '2001:db8:1:2:ffff::9', '2001:db8:1:3::1', '192.0.2.7'] as $address) $play($own + ['REMOTE_ADDR' => $address]);
[$one, $two, $next, $old] = $GLOBALS['visitors'];
same($one, $two, 'two addresses of one home are one guest');
check(count(array_unique([$one, $next, $old])) === 3, 'other networks are other guests');

// the limit (APCu, or this stand-in where PHP has none)
if (!extension_loaded('apcu')) {
    $GLOBALS['apcu'] = [];
    function apcu_enabled(): bool { return true; }
    function apcu_add(string $key, $value, int $ttl = 0): bool { $GLOBALS['apcu'][$key] ??= $value; return true; }
    function apcu_inc(string $key) { return ++$GLOBALS['apcu'][$key]; }
    // not over the end of a minute: the count starts again there
    if (60 - time() % 60 < 3) sleep(4);
    $answers = [];
    for ($i = 0; $i < 62; ++$i) $answers[] = $play($own);
    same(['200' => 60, '429' => 2], array_count_values($answers), 'at most 60 a minute from one network');
}

$map = ['map_name' => 'ctf_X', 'tier' => 0, 'tier_used' => 1, 'tier_suggested' => 0];
$tile = tier_tile(1, $map);
check(str_contains($tile, '<fieldset class="tier-opts" disabled>') && !str_contains($tile, 'csrf'), 'a guest: the poll is shown, without the code of a form');
$GLOBALS['viewer'] = ['owner' => 'aa', 'profiles' => []];
$tile = tier_tile(1, $map);
check(str_contains($tile, '<fieldset class="tier-opts">') && str_contains($tile, 'csrf'), 'a player who may vote has it');
echo "A guest without a session OK\n";
