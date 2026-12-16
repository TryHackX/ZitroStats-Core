<?php
// php tests/website/sec_tips_setting.php: 7.9.0. The seconds of a time in a tooltip are on until an admin switches
// them off (Admin -> Settings -> Times: times.json in the website's data folder); a damaged file leaves them on. The
// body of every page carries the switch for assets/app.js, and the card of the settings saves it.
declare(strict_types=1);
ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zs-sec-tips-test.log');

$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zs-sec-tips-' . getmypid();
if (!is_dir($dir) && !mkdir($dir)) throw new RuntimeException('cannot make ' . $dir);
const ZS_ROOT = __DIR__;
function cfg(string $key, $default = null) { return $key === 'data_dir' ? $GLOBALS['dir'] : $default; }
// as lib/bootstrap.php
function read_json_file(string $path, array $default = [], int $depth = 64): array
{
    if (!is_file($path)) return $default;
    try {
        $value = json_decode((string) file_get_contents($path), true, $depth, JSON_THROW_ON_ERROR);
        if (is_array($value)) return $value;
    } catch (Throwable $e) {
    }
    return $default;
}
require __DIR__ . '/../../website/lib/site_settings.php';

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}

$file = $dir . DIRECTORY_SEPARATOR . 'times.json';
try {
    check(!is_file($file) && sec_tips_on(), 'nothing saved: the tooltips are on');
    sec_tips_save(false);
    check(!sec_tips_on() && json_decode((string) file_get_contents($file), true) === ['seconds_tip' => false], 'switched off and saved');
    sec_tips_save(true);
    check(sec_tips_on(), 'switched on again');
    file_put_contents($file, '{"seconds_tip": fal');
    check(sec_tips_on(), 'a damaged file leaves them on');
    file_put_contents($file, '{"other": 1}');
    check(sec_tips_on(), 'a file without the key leaves them on');
} finally {
    if (is_file($file)) unlink($file);
    rmdir($dir);
}

// the body of every page and the card of the settings
$layout = (string) file_get_contents(__DIR__ . '/../../website/lib/layout.php');
check(str_contains($layout, "(sec_tips_on() ? ' data-sec-tip=\"1\" data-sec-label=\"'.h(t('sec_view_toggle')).'\"' : '')"), 'the body carries the switch and the label of the button');
check(str_contains((string) file_get_contents(__DIR__ . '/../../website/assets/app.js'), "b.setAttribute('aria-pressed', String(secView));"), 'the button of the seconds tells its state');
$settings = (string) file_get_contents(__DIR__ . '/../../website/pages/settings.php');
check(str_contains($settings, "sec_tips_save(post_str('sec_tip', 1) === '1')") && str_contains($settings, 'times_settings_card($target);'),
    'the card of the settings saves it');
$app = (string) file_get_contents(__DIR__ . '/../../website/assets/app.js');
check(str_contains($app, "document.body.dataset.secTip === '1'"), 'the script waits for the switch');

// 7.12.4: the switch in the title row (lib/layout.php page_title/head_tools; app.js secSlot), the stopwatch and its words
// at every width, not red (no ghost), one state for the page's switch and a dialog's (secSet)
$button = substr($app, strpos($app, 'function secButton()'), 1000);
check(str_contains($button, "b.className = 'btn small sec-toggle';") && !str_contains($button, 'ghost') && str_contains($button, "icon.className = 'fa-solid fa-stopwatch';")
    && str_contains($button, 'b.append(icon, words);') && str_contains($button, 'words.textContent = label;'), 'the switch: a small button with the stopwatch and its words, not a red ghost');
check(str_contains($button, 'secSet(!secView)') && substr_count($app, 'secButton()') >= 3, 'every switch goes through secSet (the page and the dialog of runs)');
check(str_contains($layout, "function head_tools(string \$inner = ''): string") && str_contains($layout, '<span class="head-tools" data-head-tools>')
    && str_contains($layout, "function page_title(string \$h1, string \$tools = ''): string"), 'the title row and its slot');
$css = (string) file_get_contents(__DIR__ . '/../../website/assets/style.css');
check(str_contains($css, '.head-tools:empty, [data-head-tools]:empty { display: none; }') && !str_contains($css, '.sec-toggle { margin: -.35rem'),
    'an empty slot takes no room; the old place under the title is gone');
// the slot is written without spaces or line breaks inside (:empty), on every page with buttons beside its title
$pages = __DIR__ . '/../../website/pages/';
foreach (['public.php' => 4, 'maplist.php' => 4, 'admin.php' => 2, 'community_admin.php' => 1, 'fights.php' => 1, 'antifake.php' => 1, 'player.php' => 1, 'network.php' => 1] as $file => $min) {
    $src = (string) file_get_contents($pages . $file);
    check(substr_count($src, 'head_tools(') + substr_count($src, 'page_title(') + substr_count($src, 'data-head-tools') >= $min, "$file: the title rows have their slot");
}
check(preg_match('~<span class="head-tools" data-head-tools>\s~', $layout) === 0, 'nothing between the tags of an empty slot');
// the map list searches like the other lists (pages/public.php list_search: form.search, s and order kept)
check(str_contains((string) file_get_contents($pages . 'maplist.php'), "echo '<div class=\"toolbar\">'.list_search('maplist',\$q,t('find_map'),['order'=>\$params['order']]).'</div>';"),
    'the map list has the shared search in a toolbar, the order kept');
