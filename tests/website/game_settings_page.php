<?php
// php tests/website/game_settings_page.php: Panel -> Game settings. The two settings of settings.ini that decide which runs
// wait for an admin say so when a rule of the website decides instead, "Restore the default" comes back ticked and is what the
// save asks for, and a number tells its range. With --form: the page itself, for game_settings_form.py.
declare(strict_types=1);
require __DIR__ . '/common.inc';
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
foreach (['util', 'lang', 'server_ops', 'game_settings', 'run_review'] as $lib) require ZS_ROOT . "/lib/$lib.php";
$GLOBALS['ZS_LANG'] = 'en';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$key = static fn(string $section, string $key, string $type, string $value, string $def, array $more = []): array =>
    ['section' => $section, 'key' => $key, 'type' => $type, 'value' => $value, 'def' => $def, 'set' => true] + $more;
$GLOBALS['keys'] = [
    $key('Climb', 'Review', 'choice', 'wr', 'off', ['choices' => ['off', 'wr', 'top3', 'all']]),
    $key('Climb', 'ReviewImprovePercent', 'int', '5', '0', ['min' => 0, 'max' => 100]),
    $key('Climb', 'TimeLimitMinutes', 'int', '30', '20', ['min' => 0, 'max' => 600]),
];
$GLOBALS['rule'] = ['mode' => 'legacy', 'ticks' => 0, 'editable' => 1];
function cfg(string $key, $default = null) { return $key === 'servers' ? [1 => 'Climb'] : $default; }
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb']]; }
function all_servers_view(): bool { return false; }
function server_scope_param(): string { return '1'; }
function site_icon(string $k): string { return ''; }
function has_table(string $t): bool { return $t === 'zs_server'; }
function has_column(string $t, string $c): bool { return $GLOBALS['rule'] !== null || !str_starts_with($c, 'climb_'); }
function row(string $sql, array $args = []): ?array { return $GLOBALS['rule']; }
function rows(string $sql, array $args = []): array { return []; }
function val(string $sql, array $args = []) { return str_contains($sql, 'SELECT settings') ? json_encode(['hash' => 'x', 'active' => 1, 'climb' => 1, 'keys' => $GLOBALS['keys']]) : null; }
function csrf_field(): string { return ''; }
function csrf_ok(): bool { return true; }
function admin_tabs(string $tab): void {}
function page_head(string $title, string $page = ''): void {}
function page_foot(): void {}

$page = static function (array $post = []): string {
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    $_POST = $post;
    ob_start();
    admin_game_settings();
    return (string) ob_get_clean();
};
// the fields that say they change nothing now
$idle = static function (?array $rule) use ($page): array {
    $GLOBALS['rule'] = $rule;
    $out = [];
    foreach (array_slice(explode('<div class="gs-key', $page()), 1) as $field) {
        preg_match('/name="k\[([^\]]+)\]"/', $field, $name);
        if (preg_match('~class="small gs-idle">.*?>([^<]+)</a>~', $field, $says)) $out[$name[1]] = html_entity_decode($says[1]);
    }
    return $out;
};
if (in_array('--form', $argv, true)) {
    echo $page();
    return;
}

same([], $idle(['mode' => 'legacy', 'ticks' => 0, 'editable' => 1]), 'the rule of settings.ini: both settings work');
same([], $idle(null), 'a library that does not send its rule: nothing is claimed');
$says = 'The rule "Use Top 1 · 3 s protection" is in force now, so this field changes nothing.';
same(['Climb.Review' => $says, 'Climb.ReviewImprovePercent' => $says], $idle(['mode' => 'top1', 'ticks' => 180, 'editable' => 1]), 'a rule of the website: only its two settings wait');

$html = $page();
check(str_contains($html, 'default: 20 · range: 0 – 600'), 'the range of a number has its word');
$html = $page(['op' => 'review', 'hash' => 'x', 'k' => ['Climb.TimeLimitMinutes' => '45'], 'd' => ['Climb.TimeLimitMinutes' => '1']]);
check(str_contains($html, 'name="d[Climb.TimeLimitMinutes]" value="1" checked'), 'the tick comes back with the changes to check');
check(str_contains($html, '<del>30</del> → <ins>20 (default)</ins>') && !str_contains($html, '<ins>45'), 'and the default is what the save asks for');
echo "game settings: the rule that waits, the range and the default OK\n";
