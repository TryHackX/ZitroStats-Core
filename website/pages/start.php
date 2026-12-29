<?php
// "Start here" (?p=start) for somebody who knows nothing yet: where to get the game, how to join the climb server, what
// climbing is, and the easy maps of a public list the admin chose (Admin -> Community), else the way to the list of maps
// from the easiest. One address to give away: it shows
// the server of that list, else the first climb server, whatever server the visitor came from.
declare(strict_types=1);

const START_MAPS = 12;

function page_start(): void
{
    $list = start_list();
    $sid = $list !== null ? (int) $list['server_id'] : start_server();
    if ($sid === null) {
        page_error(404, t('not_found'));
        return;
    }
    if (all_servers_view() || server_id() !== $sid) redirect(url(['s'=>$sid, 'p'=>'start']));
    page_head(t('start_title'), 'start', t('start_lead'), ['p'=>'start']);
    echo '<h1>' . site_icon('flag') . h(t('start_title')) . '</h1><p class="sub">' . h(t('start_lead')) . '</p>';
    $address = server_address($sid);
    $steps = [
        [t('start_get'), '<p>' . h(t('start_get_text')) . '</p><p><a class="btn" href="https://store.steampowered.com/app/638490/Soldat/">' . site_icon('download') . h(t('start_get_link')) . '</a></p>'],
        [t('start_join'), ($address === '' ? '<p>' . h(t('start_join_list', server_name())) . '</p>'
            : '<p class="server-join">' . join_address_html($address) . '</p><p>' . h(t('start_join_text')) . '</p>')
            . '<p>' . h(t('start_join_twice')) . '</p><p class="dim">' . h(t('start_join_map')) . '</p>'],
        [t('start_climb'), '<p>' . h(t('start_climb_text')) . '</p><p>' . h(t('start_reset')) . '</p>'],
    ];
    echo '<ol class="start-steps">';
    foreach ($steps as $i => [$title, $text]) echo '<li class="card"><h2><span class="start-n" aria-hidden="true">' . ($i + 1) . '</span>' . h($title) . '</h2>' . $text . '</li>';
    echo '</ol><section class="card"><h2>' . site_icon('climbers') . h(t('start_modes')) . '</h2><ul class="start-modes">';
    foreach (MODES as $mode) echo '<li><span class="mode">' . h(mode_name($mode)) . '</span> ' . h(t('start_mode_' . $mode)) . '</li>';
    echo '</ul></section>';
    if (has_table('zs_web_account_reports')) echo '<p>' . site_icon('unlock') . ' <a href="' . h(url(['p' => 'stolen'])) . '">' . h(t('lost_link')) . '</a></p>';
    if ($list !== null) start_maps($sid, $list);
    elseif (climb_ready()) echo '<p><a class="btn" href="' . h(url(['p'=>'maps', 't'=>'climb', 'kind'=>'normal', 'sort'=>'easy'])) . '">' . site_icon('maps') . h(t('easy_maps')) . '</a></p>';
    page_foot();
}

// the first maps of the list, in its order, and the way to all of them
function start_maps(int $sid, array $list): void
{
    $names = array_column(array_slice(list_items((int) $list['id']), 0, START_MAPS), 'name');
    if (!$names) return;
    $maps = [];
    foreach (climb_ready() ? rows('SELECT map_name, kind, tier_used, runs, finishes, pure_wr_ticks, pure_wr_id FROM zs_climb_maps WHERE server_id=? AND map_name IN ('
        . implode(',', array_fill(0, count($names), '?')) . ')', array_merge([$sid], $names)) : [] as $m) $maps[mb_strtolower((string) $m['map_name'], 'UTF-8')] = $m;
    // a map nobody climbed yet has no row
    $cards = array_map(static fn(string $n): array => $maps[mb_strtolower($n, 'UTF-8')] ?? ['map_name'=>$n, 'tier_used'=>0, 'runs'=>0, 'pure_wr_ticks'=>0, 'pure_wr_id'=>0], $names);
    $zip = community_set('list_zip') && allmaps_downloads_allowed($sid);
    echo '<section class="card"><h2>' . site_icon('maps') . h(t('start_maps')) . '</h2><p>' . h(t('start_maps_text')) . '</p>' . map_cards($cards)
        . '<p class="start-list">' . ($zip ? '<a class="btn small" rel="nofollow" href="' . h(list_url($list, ['download'=>'zip'])) . '">' . site_icon('zip') . h(t('start_zip')) . '</a> <span class="dim">'
        . h(t('start_zip_text')) . '</span> ' : '') . '<a href="' . h(list_url($list)) . '">' . h(t('start_list')) . ' &rarr;</a></p></section>';
}
