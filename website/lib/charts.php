<?php
// The small charts of the pages, made on the server (SVG): a bar, the activity of the days, the shade of a value in a table.
declare(strict_types=1);

// a bar of a little chart, as wide as $n of $max (an SVG: the page allows no inline style)
function bar_svg(int $n, int $max): string
{
    $w = $max > 0 ? max(0.0, min(100.0, 100 * $n / $max)) : 0.0;
    return '<svg class="bar" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true"><rect width="100" height="10" rx="2" '
        . 'class="bar-bg"/><rect width="' . number_format($w, 2, '.', '') . '" height="10" rx="2" class="bar-fg"/></svg>';
}

// Each observation keeps its own value, including a measured zero. NULL means no sample.
function activity_chart(array $values, array $labels, string $title, int $decimals): string
{
    $values = array_values($values);
    if (!$values) return '';
    // hours and their parts fill the chart also on a quiet server; whole numbers begin at one
    $peak = max($decimals > 0 ? 0.1 : 1, max(array_map('floatval', $values)));
    $step = (int) ceil(count($values) / 6);
    $out = '<ol class="activity-bars" aria-label="' . h($title) . '">';
    foreach ($values as $i => $value) {
        $label = (string) ($labels[$i] ?? $i);
        $measured = is_numeric($value);
        $shown = $measured ? rtrim(rtrim(fmt_num($value, $decimals), '0'), '.') : '—';
        $interval = substr($label, -1) === '%' ? (int) $label . '–' . ((int) $label + 10) . '%' : $label;
        $detail = $interval . ' · ' . ($measured ? $shown : t('no_sample'));
        $height = $measured ? round(100 * max(0, (float) $value) / $peak, 2) : 0;
        $out .= '<li title="' . h($detail) . '"><span class="sr-only">' . h($detail) . '</span>'
            . (count($values) <= 10 ? '<span class="activity-value" aria-hidden="true">' . h($shown) . '</span>' : '')
            . '<span class="activity-plot"><svg viewBox="0 0 10 100" preserveAspectRatio="none" aria-hidden="true"><rect x="0" y="' . (100 - $height)
            . '" width="10" height="' . $height . '"></rect></svg></span><span class="activity-axis" aria-hidden="true">'
            . ($i % $step === 0 ? h($label) : '') . '</span></li>';
    }
    return $out . '</ol>';
}

// the cells of a table of heat: the class of a value (h0 none ... h9 the most)
function heat_class(float $v, float $max): string
{
    if ($v <= 0 || $max <= 0) {
        return 'h0';
    }
    return 'h' . max(1, min(9, (int) ceil(9 * sqrt($v / $max))));
}
