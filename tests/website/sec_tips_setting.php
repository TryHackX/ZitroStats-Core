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
