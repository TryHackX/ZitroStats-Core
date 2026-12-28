<?php
// php tests/website/readme_names.php: the files and the addresses (?p=...) that website/README.md names are in the code.
declare(strict_types=1);
require __DIR__ . '/common.inc';

$root = dirname(__DIR__, 2);
$site = $root . '/website';
$readme = aft_source($site . '/README.md');
// made by the installer or by the website itself
const MADE = ['config.php', 'admins.php', 'antifake.php', 'rating-key.php'];

preg_match_all("~'([a-z]+)'\\s*=>\\s*'([a-z-]+\\.php)'~", aft_source($site . '/index.php'), $m);
$routes = array_combine($m[1], $m[2]);
preg_match_all('~\?p=([a-z]+)([^`\s)]*)~', $readme, $m, PREG_SET_ORDER);
check(count($m) > 12, 'the addresses are found');
foreach ($m as [$address, $page, $more]) {
    check(isset($routes[$page]), "$address: no page \"$page\"");
    preg_match_all('~&(\w+)=([a-z]+)(?=&|$)~', $more, $values, PREG_SET_ORDER);
    foreach ($values as [, $key, $value]) check(str_contains(aft_source($site . '/pages/' . $routes[$page]), "'$value'"), "$address: the page knows no $key=$value");
}

$files = 0;
preg_match_all('~`([^`\n]+)`~', $readme, $m);
foreach (array_unique($m[1]) as $text) {
    // "php tools/set-admin.php", "lib/antifake*.php"; not an ending alone (".php") and no place of the server's folders
    if (!preg_match('~(?:^| )((?:[\w.*-]+/)*[\w*-][\w.*-]*\.(?:php|js|css|py|pas|sql|service|timer|md|ini))(?: |$)~', $text, $found) || in_array($found[1], MADE, true)) continue;
    if (str_contains($found[1], 'settings') || $found[1] === 'server.ini' || str_starts_with($found[1], 'php.')) continue;
    $places = array_map(static fn(string $folder): string => $folder . '/' . $found[1], [$root, $site, "$site/lib", "$site/pages", "$site/assets", "$site/tools"]);
    check(array_filter($places, 'glob') !== [], "website/README.md names a file that does not exist: $found[1]");
    $files++;
}
check($files > 40, "the files are found ($files)");
echo "The names in website/README.md OK\n";
