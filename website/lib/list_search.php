<?php
// The search of a list: its box, and the condition that finds the accounts with the words in a name.
declare(strict_types=1);

// a condition on the column $col: the accounts with $find in a name (their name now, or a name they ran with);
// [sql, args] - every match, in SQL, so a list of them is never cut short
require_once __DIR__ . '/player_names.php';

function account_match_sql(string $col, string $find): array
{
    $parts = [];
    $args = [];
    if (has_table('zs_players')) {
        $parts[] = "$col IN (SELECT profile_id FROM zs_players WHERE server_id = ? AND name LIKE ?)";
        array_push($args, server_id(), like($find));
        $old = accounts_by_old_name([server_id()], $find)[server_id()] ?? [];
        if ($old) $parts[] = "$col IN (" . implode(',', array_map('intval', array_keys($old))) . ')';
    }
    if (has_table('zs_climb_runs')) {
        $parts[] = "$col IN (SELECT account_id FROM zs_climb_runs WHERE server_id = ? AND player_name LIKE ?)";
        array_push($args, server_id(), like($find));
    }
    return [$parts ? '(' . implode(' OR ', $parts) . ')' : '0', $args];
}

// the search box of a list: the other settings of the list go along, the list starts again at its first page
function list_search(string $page, string $find, string $placeholder, array $keep = [], string $anchor = '', string $id = '', array $externalFields = [], bool $clear = true): string
{
    $fragment = $anchor === '' ? '' : '#' . rawurlencode($anchor);
    $out = '<form class="search"'.($id !== '' ? ' id="'.h($id).'"' : '').' method="get" action="' . h(base_path() . 'index.php' . $fragment) . '">';
    if (all_servers_view() || count(cfg('servers', [])) > 1) {
        $out .= '<input type="hidden" name="s" value="' . (server_scope_param()) . '">';
    }
    $out .= '<input type="hidden" name="p" value="' . h($page) . '">';
    foreach ($keep as $k => $val) {
        if ($val !== '' && $val !== null && !in_array($k,$externalFields,true)) {
            $out .= '<input type="hidden" name="' . h((string) $k) . '" value="' . h((string) $val) . '">';
        }
    }
    return $out . '<input type="search" name="q" value="' . h($find) . '" placeholder="' . h($placeholder) . '" aria-label="' . h($placeholder)
        . '"><button type="submit">' . h(t('find')) . '</button>' . ($find !== '' && $clear ? '<a class="clear" href="' . h(url(['p' => $page] + $keep) . $fragment)
        . '">' . h(t('clear')) . '</a>' : '') . '</form>';
}
