<?php
// The names a player played under before. The game keeps up to 30 names of an account in its record (zs_players.data, "names"): the
// lists and the search find the player by them too, and an old line of the chat leads to the right profile.
declare(strict_types=1);

// The accounts of $sids that played under another name than now with $find in it ($exact: that very name): [server => [account =>
// that name]]. A member who hides the names of his profile is not found by them (but for himself and the admins).
function accounts_by_old_name(array $sids, string $find, bool $exact = false): array
{
    $sids = array_values(array_unique(array_map('intval', $sids)));
    if (!$sids || mb_strlen($find, 'UTF-8') < 2 || !has_table('zs_players') || !has_column('zs_players', 'data')) return [];
    sort($sids, SORT_NUMERIC);
    static $memo = [];
    $key = implode(',', $sids) . ($exact ? '=' : '~') . $find;
    if (isset($memo[$key])) return $memo[$key];
    // the text as the game writes it into the record (JsonStr: <, > and & as \u003c); what the pattern lets through is read exactly below
    $text = substr((string) json_encode($find, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP), 1, -1);
    $found = cached_for('old-names.' . sha1($key), 120, static function () use ($sids, $find, $exact, $text): array {
        $out = [];
        foreach (rows("SELECT server_id, profile_id, name, JSON_EXTRACT(data, '$.names') AS names FROM zs_players WHERE server_id IN (" . implode(',', $sids)
            . ') AND data LIKE ? AND JSON_VALID(data) LIMIT 400', ['%"names": [%' . addcslashes($text, '%_\\') . '%']) as $r) {
            foreach (player_other_names((string) $r['names'], (string) $r['name']) as $name) {
                if ($exact ? $name !== $find : mb_stripos($name, $find, 0, 'UTF-8') === false) continue;
                $out[(int) $r['server_id']][(int) $r['profile_id']] = $name;
                break;
            }
        }
        return $out;
    });
    foreach ($found as $sid => $list) {
        foreach (array_keys($list) as $id) if (isset(community_profile_hidden((int) $sid, (int) $id)[0]['names'])) unset($found[$sid][$id]);
    }
    return $memo[$key] = array_filter($found);
}

// the names of the record $json ([{"name": ...}, ...], the most played first) but for the one of now
function player_other_names(string $json, string $now): array
{
    $list = json_decode($json, true);
    $out = [];
    foreach (is_array($list) ? $list : [] as $x) {
        $name = is_array($x) && is_string($x['name'] ?? null) ? trim($x['name']) : '';
        if ($name !== '' && mb_strtolower($name, 'UTF-8') !== mb_strtolower($now, 'UTF-8')) $out[] = $name;
    }
    return $out;
}

// "(before: Name)" beside a player whom the text $find of a search names only by an earlier name, '' for the others
function old_name_note(array $found, int $sid, int $id): string
{
    return isset($found[$sid][$id]) ? ' <small class="dim">(' . h(t('name_before', $found[$sid][$id])) . ')</small>' : '';
}

// "Also played as: ..." of the accounts $ids of a server, at most three names each: [account => the words]
function also_played_as(int $sid, array $ids): array
{
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids || !has_column('zs_players', 'data')) return [];
    $out = [];
    foreach (rows("SELECT profile_id, name, JSON_EXTRACT(IF(JSON_VALID(data), data, '{}'), '$.names') AS names FROM zs_players WHERE server_id = ? AND profile_id IN ("
        . implode(',', $ids) . ')', [$sid]) as $r) {
        $names = player_other_names((string) $r['names'], (string) $r['name']);
        if (!$names || isset(community_profile_hidden($sid, (int) $r['profile_id'])[0]['names'])) continue;
        $out[(int) $r['profile_id']] = t('names_also', implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? '…' : ''));
    }
    return $out;
}
