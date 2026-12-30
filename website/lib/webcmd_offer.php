<?php
declare(strict_types=1);

// What the field of the chat offers behind the name of a command of the game (assets/chat.js): the words each argument takes,
// by the usage and the sets of words the scripts of the game list (webcmd_lists), and the players and the maps, looked up while
// they are typed.

// what stands for a number in the usages of the game, and what stands for a text of one's own: nothing to offer there
const WEBCMD_NUMBERS = ['pg', 'n', 's', 'nr', 'run', '#run', 'id', '#id', 'season', '#season', 'sec', 'd', 'd2', 'page', 'min %'];
const WEBCMD_FREE = ['t', 'why', 'mail', 'code', 'f', 'name', 'value', 'country or ISO code', 'city, region, country or its code'];
// the players or maps offered at once
const WEBCMD_FOUND = 8;

// The arguments of a command ($row of webcmd_lists) in their order. g: its place in webcmd_usage(); r: it cannot be left out;
// w: words it takes; s: sets of words (webcmd_sets); f: what to look up - player, online (on the server now), account (an account of
// AntiFake by its number), map (webcmd_suggest); n: a number may stand there; x: any text; m: how many of its words may follow
// each other
function webcmd_slots(array $row, string $script): array
{
    $at = strpos($row['u'], ' ');
    if ($at === false) return [];
    $out = [];
    preg_match_all('/<[^>]*>|\[[^\]]*\]|\S+/', substr($row['u'], $at), $m);
    foreach ($m[0] as $g => $arg) {
        $inner = trim($arg, '<>[]*');
        // "[map on|off]" of ZitroStats are two arguments; AntiFake writes "country or ISO code"
        foreach ($script === 'zs' ? explode(' ', $inner) : [$inner] as $part) {
            $slot = ['g' => $g] + ($arg[0] === '[' ? [] : ['r' => 1]);
            foreach (explode('|', $part) as $word) $slot = webcmd_slot_word($slot, $word, $row, $script);
            $out[] = $slot;
        }
    }
    return $out;
}

// one of the things that may stand there ("pg", "p" and "m" of "[pg|p|m]") added to the argument
function webcmd_slot_word(array $slot, string $word, array $row, string $script): array
{
    $set = static function (string $name) use (&$slot): array {
        if (!in_array($name, $slot['s'] ?? [], true)) $slot['s'][] = $name;
        return $slot;
    };
    if ($script === 'af') {
        if (in_array($word, ['n', 's', 'h', 'i'], true)) return $set('site.which');
        if ($word === 'range' || $word === 'command') return $set('af.' . $word);
        if ($word === 'sort') return $set('af.' . (($row['s'] ?? '') !== '' ? $row['s'] : 'sort'));
        if ($word === 'name/#id') return ['f' => 'player'] + $slot;
        if (in_array($word, ['id', '#a', '#b'], true)) return ['f' => 'account'] + $slot;
    } else {
        if ($word === 'p' || $word === 'p2') return ['f' => $row['k'] === 's' || $row['n'][0] === 'move' ? 'online' : 'player'] + $slot;
        if ($word === 'map') return ['f' => 'map'] + $slot;
        if ($word === 'w') return $set('zs.w');
        if ($word === 't' && $row['n'][0] === 'zitro') return $set('zs.topic');
        if (in_array($word, ['team', 'kind', 'time'], true)) return $set('site.' . $word);
        if ($word === 'm' || $word === 'flag') {
            if (($row['s'] ?? '') === '') return $slot;
            $slot['m'] = $word === 'm' ? 5 : 2;
            return $set('zs.' . $row['s']);
        }
    }
    if (in_array($word, WEBCMD_NUMBERS, true)) return ['n' => 1] + $slot;
    if (in_array($word, WEBCMD_FREE, true)) return ['x' => 1] + $slot;
    if (preg_match('/^(\d)-(\d)$/D', $word, $m)) $slot['w'] = array_map('strval', range((int) $m[1], (int) $m[2]));
    elseif (preg_match('/^[a-z0-9_]+( [a-z]+)?$/D', $word)) $slot['w'][] = $word;
    return $slot;
}

// the sets of words the arguments name: those of the scripts of the game and what the website knows itself; a word, or [the word,
// what it stands for]
function webcmd_sets(int $sid): array
{
    $sets = ['site.team' => ['alpha', 'bravo', 'charlie', 'delta', 'spec'], 'site.kind' => ['normal', 'nade', 'coop', 'broken'], 'site.time' => ['30m', '2h', '12h', '1d', '7d', '30d'],
        'site.which' => [['n', t('cmd_which_n')], ['s', t('cmd_which_s')], ['h', t('cmd_which_h')], ['i', t('cmd_which_i')]]];
    foreach (webcmd_lists($sid) as $script => $list) foreach ($list['sets'] as $name => $words) $sets[$script . '.' . $name] = $words;
    return $sets;
}

// The players or the maps whose names hold what is typed, those on the server first: [['v' => what goes into the field, 'w' => the name, 'd' =>
// what tells it apart], ...]. $what: f of webcmd_slots(); $script: whose command, $admin: an admin's
function webcmd_suggest(int $sid, string $what, string $typed, string $script, bool $admin): array
{
    $typed = trim(webchat_clean($typed, 64), "\" \t");
    if ($what === 'map') return webcmd_suggest_maps($sid, $typed);
    if ($script === 'af' && $admin && (is_admin() || array_intersect(['searchall', 'privacy', 'visits', 'multi'], webcmd_allowed() ?? [])) && ($found = webcmd_suggest_accounts($typed, $what === 'account')) !== null) return $found;
    if ($what === 'account') return [];
    $id = preg_match('/^#(\d{1,9})$/D', $typed, $m) ? (int) $m[1] : 0;
    $list = [];
    foreach (server_live_players($sid) as $p) {
        if ($p['id'] > 0 && ($typed === '' || $id === $p['id'] || mb_stripos($p['name'], $typed) !== false)) $list[$p['id']] = [$p['name'], t('cmd_here')];
    }
    if ($what !== 'online') {
        [$where, $order, $args] = $id > 0 ? [' AND profile_id=?', '', [$id]] : ($typed === '' ? ['', '', []]
            : [' AND name LIKE ?', '(name=?) DESC, (name LIKE ?) DESC, ', [like($typed), $typed, addcslashes($typed, '%_\\') . '%']]);
        foreach (rows("SELECT profile_id, name, last_seen FROM zs_players WHERE server_id=?$where ORDER BY {$order}last_seen DESC, profile_id LIMIT " . WEBCMD_FOUND, array_merge([$sid], $args)) as $r) {
            $list[(int) $r['profile_id']] ??= [(string) $r['name'], substr((string) $r['last_seen'], 0, 10)];
        }
    }
    $list = array_slice($list, 0, WEBCMD_FOUND, true);
    if (!$list) return [];
    // a name several accounts have, or one with a space or that is a word of a command, goes in as the number of the account; the
    // numbers of AntiFake are others, which a player does not see
    $same = array_column(rows('SELECT LOWER(name) AS n, COUNT(*) AS c FROM zs_players WHERE server_id=? AND name IN (' . implode(',', array_fill(0, count($list), '?')) . ') GROUP BY LOWER(name)',
        array_merge([$sid], array_column($list, 0))), 'c', 'n');
    $words = array_merge([], ...array_values(array_map(static fn(array $set): array => array_map(static fn($w): string => is_array($w) ? $w[0] : $w, $set), webcmd_sets($sid))));
    $out = [];
    foreach ($list as $pid => [$name, $note]) {
        $plain = webcmd_plain_name($name) && !in_array(mb_strtolower($name), $words, true);
        $value = $script === 'af' ? ($plain ? $name : '"' . str_replace('"', '', $name) . '"') : ($plain && $id === 0 && (int) ($same[mb_strtolower($name)] ?? 1) < 2 ? $name : '#' . $pid);
        $out[] = ['v' => $value, 'w' => $name, 'd' => ($script === 'af' ? '' : '#' . $pid . ' · ') . $note];
    }
    return $out;
}

// a name one can type behind a command as it is
function webcmd_plain_name(string $name): bool
{
    return preg_match('~^(?![#!/]|\d+$)[^\s"\';,|]{2,}$~Du', $name) === 1;
}

// the accounts of AntiFake with their own numbers, for an admin; null when the website does not read them
function webcmd_suggest_accounts(string $typed, bool $number): ?array
{
    if ((string) cfg('antifake_file', '') === '') return null;
    require_once __DIR__ . '/antifake_query.php';
    $id = preg_match('/^#(\d{1,9})$/D', $typed, $m) ? (int) $m[1] + 1 : 0;
    [$where, $order, $args] = $id > 0 ? [' AND a.id=?', '', [$id]] : ($typed === '' ? ['', '', []]
        : [" AND a.name LIKE ? ESCAPE '!'", "(a.name=?) DESC, (a.name LIKE ? ESCAPE '!') DESC, ", ['%' . afq_like($typed) . '%', $typed, afq_like($typed) . '%']]);
    try {
        $rows = afq_rows('SELECT a.id, a.name, a.last_played, (SELECT COUNT(*) FROM afx_accounts b WHERE b.state=0 AND b.name=a.name) AS same FROM afx_accounts a WHERE a.state=0' . $where
            . ' ORDER BY ' . $order . 'a.last_played DESC, a.id LIMIT ' . WEBCMD_FOUND, $args);
    } catch (Throwable $e) {
        return null;
    }
    return array_map(static fn(array $r): array => ['v' => !$number && $id === 0 && (int) $r['same'] < 2 && webcmd_plain_name((string) $r['name']) ? (string) $r['name'] : '#' . af_no((int) $r['id']),
        'w' => (string) $r['name'], 'd' => '#' . af_no((int) $r['id']) . ' · ' . substr((string) $r['last_played'], 0, 10)], $rows);
}

// The maps: the one being played and the next one, those of the rotation, then every map the server has
function webcmd_suggest_maps(int $sid, string $typed): array
{
    $live = server_live_maps($sid);
    $first = $rest = $seen = [];
    foreach (array_merge(array_values($live), array_column(rotation_index($sid)['maps'], 0), $typed === '' ? [] : allmaps_index($sid)['names']) as $name) {
        $name = (string) $name;
        $at = $typed === '' ? 0 : stripos($name, $typed);
        if ($at === false || isset($seen[strtolower($name)]) || preg_match('/\s/', $name)) continue;
        $seen[strtolower($name)] = true;
        if ($at === 0) $first[] = $name;
        elseif (count($rest) < WEBCMD_FOUND) $rest[] = $name;
        if (count($first) >= WEBCMD_FOUND) break;
    }
    return array_map(static fn(string $name): array => ['v' => $name, 'w' => $name, 'd' => $name === ($live['map'] ?? '') ? t('cmd_map_now') : ($name === ($live['next'] ?? '') ? t('cmd_map_next') : '')],
        array_slice(array_merge($first, $rest), 0, WEBCMD_FOUND));
}
