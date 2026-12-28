<?php
// php tests/website/merge_accounts.php: a merge of two accounts (Admin -> Server data) goes to the game only for the two
// accounts the admin saw by name; every refusal leads back to the card with its numbers.
declare(strict_types=1);
require __DIR__ . '/common.inc';
final class Redirected extends RuntimeException {}
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
$GLOBALS['players'] = [
    12 => ['profile_id' => 12, 'name' => 'Old "<b>', 'points' => 1200, 'playtime_sec' => 7200, 'last_seen' => '2026-12-01 10:00:00', 'site_steam' => ''],
    21 => ['profile_id' => 21, 'name' => 'Stranger', 'points' => 900, 'playtime_sec' => 60, 'last_seen' => '2026-12-02 10:00:00', 'site_steam' => ''],
    34 => ['profile_id' => 34, 'name' => 'New', 'points' => 1000, 'playtime_sec' => 3600, 'last_seen' => '2026-12-20 10:00:00', 'site_steam' => 'S5'],
];
$GLOBALS['sent'] = $GLOBALS['said'] = [];
$GLOBALS['password'] = 'right';
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }
function url(array $p = []): string { return '/?' . http_build_query($p); }
function redirect(string $to): void { throw new Redirected($to); }
function get_str(string $k, int $max = 64): string { return mb_substr(trim((string) ($_GET[$k] ?? '')), 0, $max); }
function post_str(string $k, int $max = 64): string { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $max); }
function t(string $k, ...$a): string { return $k . ($a ? ':' . implode('|', $a) : ''); }
function flash(string $kind, string $text): void { $GLOBALS['said'][] = [$kind, $text]; }
function site_icon(string $k): string { return ''; }
function fmt_num($n, int $dec = 0): string { return number_format((float) $n, $dec); }
function fmt_hours($s): string { return round($s / 3600, 1) . ' h'; }
function fmt_date($d, bool $time = true): string { return substr((string) $d, 0, 10); }
function csrf_field(): string { return ''; }
function csrf_ok(): bool { return true; }
function cfg(string $k, $d = null) { return $d; }
function server_id(): int { return 1; }
function all_servers_view(): bool { return false; }
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb'], 2 => ['name' => 'RSCS', 'mode' => 'rscs']]; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return true; }
function map_reset_ready(): bool { return true; }
function community_ready(): bool { return false; }
function captcha_provider_ready(): bool { return false; }
function admin_name(): string { return 'Admin'; }
function login_attempt(string $ip, string $name, string $pass, string $actor = '', ?int &$until = null): string { return $GLOBALS['password'] === $pass ? 'ok' : 'bad'; }
function login_address(string $ip): string { return $ip; }
function rows(string $sql, array $args = []): array { return []; }
function val(string $sql, array $args = []) { return 0; }
function row(string $sql, array $args = []): ?array { return str_contains($sql, 'FROM zs_players') ? $GLOBALS['players'][$args[1]] ?? null : null; }
function q(string $sql, array $args = []): void { $GLOBALS['sent'][] = $args; }
require ZS_ROOT . '/lib/profile_links.php';
require ZS_ROOT . '/lib/server_ops.php';
$_SERVER += ['REMOTE_ADDR' => '203.0.113.5'];

// the card for two numbers, and what its button sends
$card = static function (string $from, string $into): string {
    $_GET = ['from' => $from, 'into' => $into];
    return data_merge_card(1, 'Climb', false);
};
$fields = static function (string $html): array {
    preg_match_all('/<input type="hidden" name="(\w+)" value="([^"]*)"/', substr($html, (int) strpos($html, '<form method="post"')), $m);
    return array_combine($m[1], $m[2]);
};
$send = static function (array $post): string {
    $GLOBALS['said'] = $GLOBALS['sent'] = [];
    $_SESSION = [];
    [$_SERVER['REQUEST_METHOD'], $_POST] = ['POST', $post + ['op' => 'merge', 'tab' => 'resets', 'pass' => 'right']];
    try {
        admin_server_op();
    } catch (Redirected $e) {
        return $e->getMessage();
    }
    return '';
};
$to = static fn(int $a, int $b): string => "/?p=admin&a=data&tab=resets&from=$a&into=$b#merge";

check(!str_contains($card('', ''), '<form method="post"'), 'no button before two numbers were given');
$html = $card('#12', '34');
check(str_contains($html, 'Old &quot;&lt;b&gt;') && str_contains($html, '>New<') && str_contains($html, '1,200') && str_contains($html, '2026-12-20'), 'both accounts are shown');
check(str_contains($html, h(t('rs_merge_q', 'Old "<b>', 12, 'New', 34, 'Climb'))), 'the question names both');
$right = $fields($html);
same($to(12, 34), $send(['from' => '12', 'into' => '34']), 'without the card: back to it');
same([[], 'rs_merge_changed'], [$GLOBALS['sent'], $GLOBALS['said'][0][1]], 'and nothing is sent');
$send(['from' => '21', 'into' => '34'] + $right);
same([], $GLOBALS['sent'], 'another number than the one shown');
$send(['from' => '34', 'into' => '12'] + $right);
same([], $GLOBALS['sent'], 'the numbers the other way round');
$GLOBALS['players'][34]['name'] = 'Renamed';
$send($right);
same([[], 'rs_merge_changed'], [$GLOBALS['sent'], $GLOBALS['said'][0][1]], 'an account that has another name by now');
$GLOBALS['players'][34]['name'] = 'New';
$GLOBALS['password'] = 'another';
same($to(12, 34), $send($right), 'a wrong password keeps the numbers');
same([], $GLOBALS['sent'], 'and sends nothing');
$GLOBALS['password'] = 'right';
same('/?p=admin&a=data&tab=resets#ops', $send($right), 'the merge');
same([[1, 'merge', null, 'Admin', '12>34']], $GLOBALS['sent'], 'is one operation');
foreach ([['34', '12', 'rs_merge_steam:34|12'], ['12', '12', 'rs_merge_same'], ['12', '99', 'rs_merge_none:99']] as [$from, $into, $why]) {
    $html = $card($from, $into);
    check(str_contains($html, h($why)) && !str_contains($html, '<form method="post"'), "no button: $why");
    $send(['from' => $from, 'into' => $into] + $right);
    same([[], $why], [$GLOBALS['sent'], $GLOBALS['said'][0][1]], "refused: $why");
}
echo "A merge of accounts OK\n";
