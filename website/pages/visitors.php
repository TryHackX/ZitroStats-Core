<?php
// 7.10.0: ?p=visitors - "Last visitors" of the game servers (PLAN.md 8.1, WWW-30): the whole list the card of the
// server page shows the top of, 30 a page, a period to choose. No address, place or identifier; the players who hide
// the activity of their profile are not on it. Off unless the panel switched it on and the game allows it; never
// indexed by search engines.
declare(strict_types=1);

require_once __DIR__ . '/../lib/antifake_public.php';

function page_visitors(): void
{
    header('X-Robots-Tag: noindex, nofollow');
    if (!afpub_visible()) {
        page_error(404, t('af_pub_off'));
        return;
    }
    if (!client_rate_ok('afpub', AFPUB_RATE, 60)) client_rate_refuse(60);
    $span = get_str('span', 2);
    if (!in_array($span, AFPUB_SPANS, true)) $span = afpub_site()['span'];
    $all = afpub_list($span);
    [$off, $pages, $page] = paging(count($all), get_int('page', 1), AFPUB_PER_PAGE);
    $title = t((afpub_state()['server_masks'] ?? 0) === 1 ? 'af_pub_title' : 'af_pub_title_old');
    page_head($title, 'visitors', t('af_pub_lead'));
    echo '<h1>' . site_icon('visitors') . h($title) . '</h1><p class="dim data-lead">' . h(t('af_pub_lead')) . '</p><nav class="filters" aria-label="' . h(t('af_pub_span')) . '">';
    foreach (AFPUB_SPANS as $s) {
        $label = $s === '0' ? t('af_span_all') : ($s === '1' ? t('af_span_24h') : t('af_span_days', (int) $s));
        echo '<a class="chip' . ($s === $span ? ' on' : '') . '"' . ($s === $span ? ' aria-current="page"' : '') . ' href="' . h(url(['p' => 'visitors', 'span' => $s])) . '">' . h($label) . '</a>';
    }
    echo '</nav><section class="card">';
    echo $all ? afpub_table(array_slice($all, $off, AFPUB_PER_PAGE), $off) : '<p class="dim">' . h(t('af_pub_empty')) . '</p>';
    echo pager($page, $pages, ['p' => 'visitors', 'span' => $span]) . '<p class="dim small">' . h(t('af_pub_note')) . ' <a href="' . h(url(['p' => 'privacy'])) . '">'
        . h(t('af_privacy_title')) . '</a></p></section>';
    page_foot();
}
