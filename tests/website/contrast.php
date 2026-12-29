<?php
// php tests/website/contrast.php: letters are readable on their ground in every colour of the site, light and dark. The rules
// are read out of assets/style.css and social.css, so a colour changed there is measured here. 4.5 is what WCAG AA asks of
// words; the small numbers in the coloured cells of the heat tables get 4.0.
declare(strict_types=1);
require __DIR__ . '/common.inc';

// every rule in its order: [dark only?, selector, declarations]; the other media queries do not change colours
$rules = [];
foreach (['style.css', 'social.css', 'panel.css'] as $file) {
    $css = preg_replace('~/\*.*?\*/~s', '', aft_source(dirname(__DIR__, 2) . '/website/assets/' . $file));
    $within = [];
    foreach (preg_split('/([{}])/', $css, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
        if ($part === '{' || $part === '}') {
            if ($part === '{') $within[] = $head;
            else array_pop($within);
            continue;
        }
        $semi = strrpos($part, ';');
        $head = trim(preg_replace('/\s+/', ' ', $semi === false ? $part : substr($part, $semi + 1)));
        $open = end($within);
        if ($open === false || $open[0] === '@') continue;
        $set = [];
        foreach (explode(';', $part) as $one) {
            if (preg_match('/^\s*(--[\w-]+|color|background)\s*:\s*(.+?)\s*$/s', $one, $m)) $set[$m[1]] = $m[2];
        }
        if ($set) $rules[] = [str_contains(implode(' ', $within), 'prefers-color-scheme: dark'), preg_split('/,\s*(?![^(]*\))/', $open), $set];
    }
}
// what the rules with this selector say, the later over the earlier
$says = static function (string $selector, bool $dark) use ($rules): array {
    $out = [];
    foreach ($rules as [$only, $selectors, $set]) {
        if (in_array($selector, $selectors, true) && (!$only || $dark)) $out = $set + $out;
    }
    return $out;
};

// a colour as [r, g, b, alpha]
$colour = static function (string $text, array $vars) use (&$colour): array {
    $text = trim($text);
    if (preg_match('/^var\((--[\w-]+)(?:,.*)?\)$/', $text, $m)) return $colour($vars[$m[1]], $vars);
    if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $text, $m)) {
        $hex = strlen($m[1]) === 3 ? preg_replace('/./', '$0$0', $m[1]) : $m[1];
        return [...array_map('hexdec', str_split($hex, 2)), 1.0];
    }
    if (preg_match('/^rgba?\(([\d., ]+)\)$/', $text, $m)) return array_map('floatval', explode(',', $m[1])) + [3 => 1.0];
    if ($text === 'transparent') return [0, 0, 0, 0.0];
    if ($text === 'white') return [255, 255, 255, 1.0];
    if (preg_match('/^color-mix\(in srgb, (.+) ([\d.]+)%, (.+)\)$/', $text, $m)) {
        [$a, $b, $p] = [$colour($m[1], $vars), $colour($m[3], $vars), $m[2] / 100];
        $alpha = $a[3] * $p + $b[3] * (1 - $p);
        return [...array_map(static fn(int $i): float => $alpha > 0 ? ($a[$i] * $a[3] * $p + $b[$i] * $b[3] * (1 - $p)) / $alpha : 0, [0, 1, 2]), $alpha];
    }
    throw new RuntimeException('a colour this test does not know: ' . $text);
};
$over = static fn(array $top, array $ground): array => [...array_map(static fn(int $i): float => $top[$i] * $top[3] + $ground[$i] * (1 - $top[3]), [0, 1, 2]), 1.0];
$light = static function (array $c): float {
    [$r, $g, $b] = array_map(static fn($v): float => $v / 255 <= .04045 ? $v / 255 / 12.92 : (($v / 255 + .055) / 1.055) ** 2.4, array_slice($c, 0, 3));
    return .2126 * $r + .7152 * $g + .0722 * $b;
};
$contrast = static fn(array $a, array $b): float => (max($light($a), $light($b)) + .05) / (min($light($a), $light($b)) + .05);
same('21.00', number_format($contrast([255, 255, 255, 1], [0, 0, 0, 1]), 2), 'black on white');

$weak = [];
$least = 99.0;
foreach (['auto', 'blue', 'teal', 'violet'] as $theme) {
    foreach ([false, true] as $dark) {
        $vars = $says(':root[data-theme="' . $theme . '"]', $dark) + $says(':root', $dark);
        $look = "$theme " . ($dark ? 'dark' : 'light');
        // letters on a ground that lies on another ground
        $read = static function (string $what, string $ink, string $ground, string $under = 'var(--card)', float $enough = 4.5)
            use (&$weak, &$least, $vars, $colour, $over, $contrast, $look): void {
            $back = $over($colour($ground, $vars), $colour($under, $vars));
            $c = $contrast($over($colour($ink, $vars), $back), $back);
            $least = min($least, $c);
            if ($c < $enough) $weak[] = sprintf('%s: %s %.2f', $look, $what, $c);
        };
        foreach (['button.primary', 'button.ok', 'button.bad', '.nav-count', '.ml-actions .btn.bad:focus-visible', '.chip.on', '.tab.on .tab-count',
            '.admin-side-link.on .tab-count', '.account-link.on .tab-count', '.live-chat-unread', '.snd-play.on', '.rp-keys .k.on', '.start-n'] as $one) {
            $set = $says($one, $dark);
            check(isset($set['color'], $set['background']), "$one has its letters and its ground");
            $read($one, $set['color'], $set['background']);
        }
        $chip = $says('.chip.on .tab-count', $dark);
        $read('.chip.on .tab-count', $chip['color'], $chip['background'], $says('.chip.on', $dark)['background']);
        // the labels on the pictures of maps, whatever the picture
        $label = $says('.allmap-badges > :is(.badge, .tele-mark)', $dark)['background'];
        same(1.0, $colour($label, $vars)[3], 'a label on a picture lets nothing through');
        foreach (['.badge.ok', '.badge.warn', '.badge.info', '.tele-mark'] as $one) $read("$one on a picture", $says($one, $dark)['color'], $label);
        foreach (['.badge.ok', '.badge.bad', '.badge.warn', '.badge.info', '.badge.wr'] as $one) $read($one, $says($one, $dark)['color'], $says($one, $dark)['background']);
        foreach (['td.pos.p1', 'td.pos.p2', 'td.pos.p3'] as $one) $read($one, $says($one, $dark)['color'], 'var(--card)');
        $read('::placeholder', $says('::placeholder', $dark)['color'], 'var(--bg)');
        foreach (['--ink', '--dim', '--link', '--accent-text', '--ok', '--bad', '--warn', '--info'] as $word) $read($word, "var($word)", 'var(--card)');
        // the cells of the heat tables: the letters of the last rule that names the step
        for ($step = 0; $step < 10; $step++) {
            $ink = '';
            foreach ($rules as [$only, $selectors, $set]) {
                if (!isset($set['color']) || $only && !$dark) continue;
                foreach ($selectors as $one) {
                    if (preg_match('/^table\.heatgrid td(?::is\((.*)\))?$/', $one, $m) && (!isset($m[1]) || in_array('.h' . $step, explode(', ', $m[1]), true))) $ink = $set['color'];
                }
            }
            $read("step $step of a heat table", $ink, $says('.h' . $step, $dark)['background'], 'var(--card)', 4.0);
        }
    }
}
same([], $weak, 'letters too weak on their ground');
// the colour of the site is chosen in the panel: no rule has the orange of its own
foreach ($rules as [, $selectors, $set]) {
    if (str_starts_with($selectors[0], ':root')) continue;
    foreach ($set as $value) check(!preg_match('/232, ?93, ?4|#ff9a52|#e85d04/i', $value), implode(', ', $selectors) . ' takes the colour of the site');
}
printf("contrast: every pair of letters and ground in 4 colours, light and dark; the weakest %.2f\n", $least);
