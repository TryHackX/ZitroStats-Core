<?php
// php tests/website/header_css.php: 7.7.0 (audit WWW-38, WWW-39, U-01). The header of every page (lib/layout.php), read
// from assets/style.css and assets/noscript.css (a browser measured the same in the audit; this keeps the rules):
// - WWW-38: the account's links leave the bar at the same width where the menu's button and its panel (with the
//   account's links) come; they left at 66rem and the button came at 62rem, and between the two neither showed them;
// - WWW-39: the link "Skip to content" is above the header when it has the focus (it was under it);
// - U-01: without JavaScript nothing of the header runs past a narrow screen: the form of the servers (its button is
//   in <noscript>) takes a row of its own, and the groups of the menu wrap their links.
declare(strict_types=1);

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
// the rules of a stylesheet: [media query or '', selector, declarations]
function css_rules(string $css): array
{
    $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
    $out = [];
    $media = [];
    $at = 0;
    $len = strlen($css);
    $buf = '';
    for (; $at < $len; $at++) {
        $c = $css[$at];
        if ($c === '{') {
            $head = trim($buf);
            $buf = '';
            if (str_starts_with($head, '@')) { $media[] = $head; continue; }
            $end = strpos($css, '}', $at);
            $out[] = [implode(' ', $media), $head, trim(substr($css, $at + 1, $end - $at - 1))];
            $at = $end;
            continue;
        }
        if ($c === '}') { array_pop($media); $buf = ''; continue; }
        $buf .= $c;
    }
    return $out;
}
function css_find(array $rules, string $selector, string $declaration): array
{
    $found = [];
    foreach ($rules as [$media, $sel, $decl]) {
        $sels = array_map('trim', explode(',', $sel));
        if (in_array($selector, $sels, true) && preg_match('/(^|;)\s*' . $declaration . '\s*(;|$)/', $decl)) $found[] = $media;
    }
    return $found;
}
$style = css_rules((string) file_get_contents(__DIR__ . '/../../website/assets/style.css'));
$noscript = css_rules((string) file_get_contents(__DIR__ . '/../../website/assets/noscript.css'));
$norm = static fn(string $m): string => str_replace(' ', '', $m);

// WWW-38
$hide = array_map($norm, css_find($style, '.user-nav', 'display:\s*none'));
$panel = array_map($norm, css_find($style, '.nav-group.nav-user', 'display:\s*flex'));
$button = array_map($norm, css_find($style, '.has-toggle .menu-toggle', 'display:\s*grid'));
check(count($hide) === 1 && $hide === $panel && $hide === $button, 'the account\'s links leave the bar where the menu\'s button and panel take them (' . ($hide[0] ?? '?') . ')');
$app = (string) file_get_contents(__DIR__ . '/../../website/assets/app.js');
preg_match('/matchMedia\(\'\(min-width: ([0-9.]+)rem\)\'\)/', $app, $m);
preg_match('/max-width:([0-9.]+)rem/', $hide[0] ?? '', $h);
check(isset($m[1], $h[1]) && abs((float) $m[1] - (float) $h[1] - 0.01) < 0.001, 'the script closes the panel past the same width');

// WWW-39
$z = static function (array $rules, string $selector): ?int {
    foreach ($rules as [$media, $sel, $decl]) {
        if ($media === '' && trim($sel) === $selector && preg_match('/z-index:\s*(\d+)/', $decl, $m)) return (int) $m[1];
    }
    return null;
};
check(($z($style, '.skip-link') ?? 0) > ($z($style, '.top') ?? PHP_INT_MAX), 'the skip link is above the header');

// U-01
check(css_find($noscript, '.top-tools', 'display:\s*contents') !== [] && css_find($noscript, '.srv', 'flex:\s*1 1 100%') !== []
    && css_find($noscript, '.srv select', 'min-width:\s*0') !== [], 'without JavaScript the form of the servers takes a row of its own on a narrow screen');
$wrap = array_map($norm, css_find($noscript, '.nav-group', 'flex-wrap:\s*wrap'));
check($wrap !== [] && $wrap[0] === ($hide[0] ?? ''), 'without JavaScript the groups of the menu wrap where the menu shows under the bar');
$layout = (string) file_get_contents(__DIR__ . '/../../website/lib/layout.php');
check(str_contains($layout, '<noscript><button>') && str_contains($layout, "<noscript><link rel=\"stylesheet\" href=\"'.h(asset('noscript.css'))"), 'the button and the stylesheet are those of <noscript>');
echo "Header CSS OK\n";
