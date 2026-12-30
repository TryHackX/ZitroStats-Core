<?php
declare(strict_types=1);

const LIVE_CHAT_DAYS = 7;    // a line of the public chat is shown for so many days (the page Privacy says so)
const LIVE_TEAMS = [1 => 'alpha', 2 => 'bravo', 3 => 'charlie', 4 => 'delta'];
const LIVE_SPECTATORS = 5;   // the number of the spectators among the teams of the game
const LIVE_LAST_PLAYERS = 3; // the players an empty server names

// What a sample of a game server says (zs_server_live.data), checked field by field; null = no sample. A field the game did
// not send, or not as it should be, is null ('' for a name), and what needs it is left out of the card.
function live_sample($data, int $sid): ?array
{
    $s = is_string($data) ? json_decode($data, true) : null;
    if (!is_array($s) || !is_string($s['map'] ?? null) || !is_array($s['players'] ?? null)) return null;
    $number = static fn($v, int $least, int $most): ?int => is_int($v) && $v >= $least && $v <= $most ? $v : null;
    $players = [];
    foreach (array_slice($s['players'], 0, 32) as $p) {
        if (!is_array($p) || !is_string($p['name'] ?? null) || $p['name'] === '') continue;
        $players[] = ['id' => $number($p['id'] ?? null, 1, PHP_INT_MAX) ?? 0, 'name' => mb_substr($p['name'], 0, 64), 'status' => is_string($p['status'] ?? null) ? $p['status'] : '',
            'team' => $number($p['team'] ?? null, 1, LIVE_SPECTATORS), 'kills' => $number($p['kills'] ?? null, 0, 99999), 'deaths' => $number($p['deaths'] ?? null, 0, 99999)];
    }
    $score = is_array($s['score'] ?? null) && count($s['score']) === count(LIVE_TEAMS) ? array_map(static fn($v): ?int => $number($v, -99999, 99999), array_values($s['score'])) : [null];
    $next = $s['next'] ?? null;
    return ['map' => $s['map'], 'motion' => ($s['motion'] ?? 0) === 1, 'players' => $players, 'max' => $number($s['max'] ?? null, 1, 255),
        'mode' => $number($s['mode'] ?? null, 0, count(SERVER_MODE_GROUPS['game']) - 1), 'ends' => $number($s['ends'] ?? null, 1, PHP_INT_MAX),
        'next' => is_string($next) && $next !== '' && mb_strlen($next) <= 120 ? $next : '',
        'score' => in_array(null, $score, true) ? null : $score, 'chat' => live_chat_lines($s, $sid)];
}

// The lines of the game's chat the moderation took off the website (pages/moderate.php): ["number.time" => when it did]. The
// numbers may start again, so the time is a part of the name. The game knows nothing of it: the line stays in its chat and in
// its samples, and every way out of the website leaves it out (live_chat_lines)
function live_chat_hidden(int $sid): array
{
    return array_filter(read_json_file(site_state_path('chat-hidden-' . $sid . '.json'), [], 2), 'is_int');
}

function live_chat_hide(int $sid, int $n, int $t): void
{
    $lock = fopen(site_state_path('chat-hidden-' . $sid . '.json') . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock the hidden lines of the chat');
    try {
        // a line too old to be shown needs no mark any more
        $oldest = time() - LIVE_CHAT_DAYS * 86400;
        $hidden = array_filter(live_chat_hidden($sid), static fn(string $line): bool => (int) substr((string) strrchr($line, '.'), 1) >= $oldest, ARRAY_FILTER_USE_KEY);
        write_site_file('chat-hidden-' . $sid . '.json', json_encode($hidden + [$n . '.' . $t => time()], JSON_THROW_ON_ERROR));
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// The chat lines of a live sample ([MySQL] WebLiveChat of the game server), checked field by field:
// [['n'=>int,'t'=>int,'name'=>string,'text'=>string,'spec'=>bool,'web'=>bool,'pid'=>the account that wrote it, when the
// game names it]], oldest first; null = the server publishes no chat (an older library or WebLiveChat = 0). web: a line of
// the website's chat. The game keeps its
// lines over a restart, so they need not belong to the map being played. Without those the moderation took away.
function live_chat_lines($sample, int $sid): ?array
{
    if (!is_array($sample) || !is_array($sample['chat'] ?? null)) return null;
    $out = [];
    $hidden = live_chat_hidden($sid);
    foreach (array_slice($sample['chat'], -50) as $line) {
        if (!is_array($line) || !is_int($line['n'] ?? null) || !is_string($line['name'] ?? null) || !is_string($line['text'] ?? null)) continue;
        // a message of the website is up to three lines of the game
        $text = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', mb_substr($line['text'], 0, 600)) ?? '');
        $at = is_int($line['t'] ?? null) ? $line['t'] : 0;
        if ($text === '' || ($at > 0 && $at < time() - LIVE_CHAT_DAYS * 86400) || isset($hidden[$line['n'] . '.' . $at])) continue;
        $one = ['n' => $line['n'], 't' => $at,
            'name' => mb_substr($line['name'], 0, 32), 'text' => $text, 'spec' => ($line['spec'] ?? 0) === 1, 'web' => ($line['web'] ?? 0) === 1];
        // the job of the website the game said it for, so the writer's page sees it arrive
        if (is_string($line['wid'] ?? null) && preg_match('/^[0-9a-f]{8}$/D', $line['wid'])) $one['wid'] = $line['wid'];
        if (is_int($line['pid'] ?? null) && $line['pid'] > 0) $one['pid'] = $line['pid'];
        $out[] = $one;
    }
    return $out;
}

// the chat of the game with the messages written only for the website (lib/webchat.php webchat_recent), in the
// order of their time, the newest 50. A line of the game has its number (n), a message of the website its id (id)
// and "site".
function live_chat_merge(array $chat, array $web): array
{
    if (!$web) return $chat;
    foreach ($web as $w) {
        $chat[] = ['id' => $w['id'], 't' => $w['at'], 'name' => mb_substr($w['name'], 0, 32), 'text' => $w['text'], 'spec' => false, 'web' => true, 'site' => true]
            + (empty($w['cmd']) ? [] : ['cmd' => true]);
    }
    usort($chat, static fn(array $a, array $b): int => [$a['t'], isset($a['id']) ? 1 : 0, $a['n'] ?? $a['id']] <=> [$b['t'], isset($b['id']) ? 1 : 0, $b['n'] ?? $b['id']]);
    return array_slice($chat, -50);
}

// The lines with the account of the one who wrote each ('pid'), for the link to the profile. The game names it since 7.26.0;
// an older line, and one written on the website, belongs to the only account of the server with that name, or that had it
// before - to nobody when two accounts have it.
function live_chat_people(int $sid, array $lines): array
{
    $names = [];
    foreach ($lines as $l) if (!isset($l['pid'])) $names[$l['name']] = true;
    if (!$names) return $lines;
    $names = array_map('strval', array_keys($names));
    sort($names, SORT_STRING);
    $ids = cached_for('chat-people.' . $sid . '.' . sha1(implode("\n", $names)), 300, static function () use ($sid, $names): array {
        $ids = [];
        if (!has_table('zs_players')) return $ids;
        foreach (rows('SELECT name, MIN(profile_id) AS id, COUNT(*) AS n FROM zs_players WHERE server_id = ? AND name IN (' . implode(',', array_fill(0, count($names), '?'))
            . ') GROUP BY name', [$sid, ...$names]) as $r) {
            if ((int) $r['n'] === 1) $ids[(string) $r['name']] = (int) $r['id'];
            else $ids[(string) $r['name']] = 0;
        }
        // somebody who has changed the name since: the only account that played under it
        foreach (array_slice(array_diff($names, array_map('strval', array_keys($ids))), 0, 10) as $name) {
            $had = accounts_by_old_name([$sid], $name, true)[$sid] ?? [];
            if (count($had) === 1) $ids[$name] = (int) array_key_first($had);
        }
        return array_filter($ids);
    });
    foreach ($lines as $k => $l) if (!isset($l['pid']) && isset($ids[$l['name']])) $lines[$k]['pid'] = $ids[$l['name']];
    return $lines;
}

// the day over the lines of the chat written on it, as the live map writes it (assets/live-map.js): "Tuesday, December 29, 2026"
function live_chat_day(int $t): string
{
    return t('long_day', explode('|', t('long_day_names'))[(int) date('w', $t)] ?? '', (int) date('j', $t), explode('|', t('long_day_months'))[(int) date('n', $t) - 1] ?? '', (int) date('Y', $t));
}

// The hour of a sample or of a line of the chat, with the day ($day: its format) when it was not today
function live_time(int $t, string $clock = 'H:i', string $day = 'Y-m-d '): string
{
    return '<time datetime="' . gmdate('Y-m-d\TH:i:s\Z', $t) . '" title="' . date('Y-m-d H:i:s', $t) . '">' . date((date('Y-m-d', $t) === date('Y-m-d') ? '' : $day) . $clock, $t) . '</time>';
}

// The chat as a list for the server card (escaped here; the live map builds the same list in JS). data-key: the line, so a
// refresh of the card adds only the new ones (assets/app.js liveChat). $remove: the words of the button that takes a line off
// the website, for those who may (live_chat_form). A name leads to the profile (live_chat_people), and the day stands over
// the first line written on it
function live_chat_html(array $lines, string $remove = '', ?int $sid = null): string
{
    $html = $day = '';
    foreach ($lines as $l) {
        $site = !empty($l['site']);
        $key = isset($l['id']) ? 'w' . (int) $l['id'] : 'g' . (int) $l['n'];
        if ($l['t'] > 0 && date('Y-m-d', $l['t']) !== $day) {
            $day = date('Y-m-d', $l['t']);
            $html .= '<li class="chat-day" data-key="d' . $day . '">' . h(live_chat_day($l['t'])) . '</li>';
        }
        // a command of the game typed for everybody: its answer opens from the line (lib/webcmd.php, assets/chat.js)
        $command = $site && !empty($l['cmd']);
        $html .= '<li data-key="' . $key . '"' . ($command ? ' data-cmd="' . (int) $l['id'] . '"' : '')
            . (!empty($l['web']) ? ' class="from-web' . ($site ? ' web-only' : '') . ($command ? ' cmd-line' : '') . '"' : '') . (isset($l['wid']) ? ' data-wid="' . h($l['wid']) . '"' : '') . '>'
            . ($l['t'] > 0 ? live_time($l['t'], 'H:i:s', '') . ' ' : '') . '<span class="who">' . (!empty($l['web']) ? '<span class="badge info chat-web">' . h(t('webchat_badge')) . '</span> ' : '')
            . (isset($l['pid']) ? '<a href="' . h(url(['p' => 'player', 's' => $sid, 'id' => $l['pid']])) . '">' . h($l['name']) . '</a>' : h($l['name']))
            . ($l['spec'] ? ' <small class="dim">(' . h(t('live_chat_spec')) . ')</small>' : '')
            . ($site && !$command ? ' <small class="dim">(' . h(t('webchat_site_mark')) . ')</small>' : '')
            . '</span> <span class="what">' . ($command ? '<code class="cmd-text">' . h($l['text']) . '</code> <a class="cmd-open" href="'
                . h(url(['p' => 'webcmd', 's' => $sid, 'line' => (int) $l['id']])) . '">' . site_icon('command') . h(t('cmd_answer')) . '</a>' : h($l['text'])) . '</span>' . ($remove === '' ? '' : ' <button type="submit" class="chat-hide" name="line" value="' . $key . (isset($l['id']) ? '' : '.' . $l['t'])
                . '" title="' . h($remove) . '" aria-label="' . h($remove . ': ' . $l['name']) . '">' . site_icon('reject') . '</button>') . '</li>';
    }
    return '<ol class="live-chat-lines">' . ($html !== '' ? $html : '<li class="live-chat-empty dim" data-key="empty">' . h(t('live_chat_empty')) . '</li>') . '</ol>';
}

// The panel of a chat, the same beside the live map and in the card of a server: its head with the button that leaves only the
// chat and the one that folds it, the lines in a box that begins at its end, the field under them. $around: what "only the
// chat" hides, in words. live_chat_handle() before it gives its width (both: assets/chat.js); the element around them has
// data-chat-layout
function live_chat_panel(int $sid, string $lines, string $form, string $around, string $heading = 'h2', bool $shown = true): string
{
    page_script('chat.js', 'webcmd_texts');
    $tool = static fn(string $class, string $state, string $words, string $icon, string $more = ''): string => '<button type="button" class="' . $class . '" ' . $state
        . ' aria-label="' . h($words) . '" title="' . h($words) . '">' . site_icon($icon) . $more . '</button>';
    return '<aside class="live-chat-panel" data-live-chat data-sid="' . $sid . '" data-server="' . h((string) (registered_servers()[$sid]['name'] ?? '')) . '" data-zone="' . h(date_default_timezone_get())
        . '" data-hide="' . h(t('live_chat_hide')) . '" data-show="' . h(t('live_chat_show')) . '" data-cmd-url="' . h(url(['p' => 'webcmd', 's' => $sid])) . '" data-cmd-answer="' . h(t('cmd_answer'))
        . '" aria-label="' . h(t('live_chat')) . '"' . ($shown ? '' : ' hidden') . '><div class="live-chat-head"><' . $heading . '>' . site_icon('chat') . h(t('live_chat')) . '</' . $heading . '>'
        . $tool('live-chat-only', 'aria-pressed="false"', $around, 'chat_only') . $tool('live-chat-fold', 'aria-expanded="true"', t('live_chat_hide'), 'chat_hide', '<span class="live-chat-unread" hidden></span>')
        . '</div><div class="live-chat-scroll" role="log" tabindex="0" aria-label="' . h(t('live_chat')) . '">' . $lines . '</div>' . $form . '</aside>';
}

// the handle between the chat and what stands beside it
function live_chat_handle(): string
{
    return '<div class="live-chat-resizer" role="separator" aria-orientation="vertical" tabindex="0" aria-label="' . h(t('live_chat_width')) . '" title="' . h(t('live_chat_width')) . '"></div>';
}

// The form around the lines of the live chat for those who may take one off the website: its buttons stand at the lines (here
// and in assets/live-map.js); nothing around them for everybody else
function live_chat_form(int $sid, string $list): string
{
    if (!mod_may('mod_chat')) return $list;
    return '<form class="chat-hide-form" method="post" action="' . h(url(['s'=>$sid, 'p'=>'moderate'])) . '" data-question="' . h(t('chat_remove_q')) . '" data-remove="' . h(t('chat_remove'))
        . '" data-removed="' . h(t('chat_removed')) . '" data-error="' . h(t('failed')) . '">' . csrf_field() . '<input type="hidden" name="op" value="chat_hide"><input type="hidden" name="back" value="' . h(community_here()) . '">' . $list . '</form>';
}

// one of the servers sends its public chat ([MySQL] WebLiveChat): its last sample has it
function server_chat_published(): bool
{
    if (!has_table('zs_server_live')) return false;
    foreach (rows('SELECT server_id, data FROM zs_server_live WHERE server_id IN (' . implode(',', array_map('intval', array_keys(registered_servers()))) . ')') as $r) {
        if (live_chat_lines(json_decode((string) $r['data'], true), (int) $r['server_id']) !== null) return true;
    }
    return false;
}

// the map being played and the one after it ('map', 'next'), those the last fresh sample of the server names
function server_live_maps(int $sid): array
{
    if (!has_table('zs_server_live')) return [];
    $data = val('SELECT data FROM zs_server_live WHERE server_id = ? AND ttl_seconds >= TIMESTAMPDIFF(SECOND, sampled_at, UTC_TIMESTAMP())', [$sid]);
    $live = $data === null || $data === false ? null : live_sample($data, $sid);
    return $live === null ? [] : array_filter(['map' => (string) $live['map'], 'next' => (string) $live['next']], static fn(string $m): bool => $m !== '');
}

// the players the last fresh sample of the server names (live_sample)
function server_live_players(int $sid): array
{
    if (!has_table('zs_server_live')) return [];
    $data = val('SELECT data FROM zs_server_live WHERE server_id = ? AND ttl_seconds >= TIMESTAMPDIFF(SECOND, sampled_at, UTC_TIMESTAMP())', [$sid]);
    return $data === null || $data === false ? [] : (live_sample($data, $sid)['players'] ?? []);
}

// the server sends the positions of its players (the live map): its last sample says so ([MySQL] WebLiveMotion)
// and is still fresh. A server that stopped sending shows the card of server_live_card() instead, as a
// server without the live map does, not a live map that waits for ever.
// the map a server plays by its last sample, '' without a fresh one
function server_live_map(int $sid): string
{
    if (!has_table('zs_server_live')) return '';
    // only the name of the map, not the whole sample
    return (string) val("SELECT IF(JSON_VALID(data),JSON_UNQUOTE(JSON_EXTRACT(data,'$.map')),NULL) FROM zs_server_live "
        . 'WHERE server_id=? AND TIMESTAMPDIFF(SECOND,sampled_at,UTC_TIMESTAMP()) BETWEEN 0 AND ttl_seconds', [$sid]);
}

function server_live_motion(int $sid): bool
{
    if (!has_table('zs_server_live')) return false;
    $data = val('SELECT data FROM zs_server_live WHERE server_id = ? AND TIMESTAMPDIFF(SECOND, sampled_at, UTC_TIMESTAMP()) BETWEEN 0 AND ttl_seconds', [$sid]);
    $sample = is_string($data) ? json_decode($data, true) : null;
    return is_array($sample) && ($sample['motion'] ?? 0) === 1;
}

// an address or a command a player takes into the game, with the button that copies it ($name: its name for a screen reader;
// $link: the text is a link to there)
function copy_text_html(string $text, string $name, string $link = ''): string
{
    $shown = '<strong class="mono">' . h($text) . '</strong>';
    if ($link !== '') $shown = '<a href="' . h($link) . '" title="' . h(t('join_open')) . '">' . $shown . '</a>';
    return '<span>' . $shown . '</span> <button type="button" class="small" data-copy-text="' . h($text) . '" data-copied="' . h(t('join_copied', $text))
        . '" aria-label="' . h($name) . '">' . site_icon('copy') . h(t('join_copy')) . '</button>';
}

// the address of a game server as a link that starts the game and joins (the game registers soldat:// links in
// Windows), with the button that copies it for everyone else
function join_address_html(string $address): string
{
    return copy_text_html($address, t('join_copy_address'), 'soldat://' . $address);
}

// the way to "Start here" (pages/start.php) beside the address of a climb server
function start_link(int $sid): string
{
    return in_array(registered_servers()[$sid]['mode'] ?? '', SERVER_MODE_GROUPS['climb'], true)
        ? ' <a href="' . h(url(['s' => $sid, 'p' => 'start'])) . '">' . h(t('start_first')) . '</a>' : '';
}

// "Join the game: <address> [Copy]" for a server whose address the admin gave (Admin -> Servers), else ''
function server_join_html(int $sid): string
{
    $address = server_address($sid);
    if ($address === '') return '';
    return '<p class="server-join"><span>' . h(t('join_game')) . '</span> ' . join_address_html($address) . ' <span class="dim">' . h(t('join_needs')) . '</span>'
        . start_link($sid) . '</p>';
}

// "Play this map: join <address> [Copy] and type !map <name> [Copy]" for the pages of a map and of a run; '' without the
// address of the server, or when its game says that the vote of maps is off
function play_map_html(int $sid, string $map): string
{
    $address = server_address($sid);
    if ($address === '') return '';
    if (game_setting_value($sid, 'MapVote.Enabled') === '0') return '';
    return '<p class="server-join play-map"><span>' . h(t('play_map')) . '</span> ' . join_address_html($address) . ' <span>' . h(t('play_map_type')) . '</span> '
        . copy_text_html('!map ' . $map, t('join_copy_command')) . ' <span class="dim">' . h(t('play_map_vote'))
        . (rotation_ready($sid) && !rotation_has($sid, $map) ? ' ' . h(t('play_map_missing')) : '') . '</span>' . start_link($sid) . '</p>';
}

// who plays now; for a server that never sent anything only how to join it ($at: server_live_card)
function server_now_html(int $sid, string $at = 'home'): string
{
    $card = server_live_card($sid, $at);
    $join = $card === '' ? server_join_html($sid) : '';
    return $join === '' ? $card : '<section class="card">' . $join . '</section>';
}

// A part of a live card that a refresh changes for itself, when its key is another one (assets/app.js)
function live_part(string $name, string $key, string $html, string $tag = 'div', string $attributes = ''): string
{
    return '<' . $tag . ' data-live-part="' . $name . '" data-key="' . substr(sha1($key), 0, 12) . '"' . $attributes . '>' . $html . '</' . $tag . '>';
}

// The card "Now on the server": the facts of the server, then the map being played, the players and the chat. Without a fresh
// sample it keeps the last one and says so; the page does the same once a sample expires ([data-live-fresh] and
// [data-live-stale] change places). $at: the page it stands on - 'home', 'server', 'several' (the view of several servers)
// or 'head' (its head alone, over the live map of the page Server).
// UTC timestamps and expiry are evaluated on the same database clock used by the mirror.
function server_live_card(int $sid, string $at = 'home'): string
{
    if (!has_table('zs_server_live')) return '';
    $row = row('SELECT sampled_at, data, ttl_seconds - TIMESTAMPDIFF(SECOND, sampled_at, UTC_TIMESTAMP()) AS remaining '
        . 'FROM zs_server_live WHERE server_id = ?', [$sid]);
    if (!$row || !$row['sampled_at']) return '';
    $live = live_sample($row['data'], $sid);
    $remaining = $live === null ? 0 : max(0, min(120, (int) $row['remaining']));
    $fresh = $remaining > 0;
    [$on, $off] = [' data-live-fresh' . ($fresh ? '' : ' hidden'), ' data-live-stale' . ($fresh ? ' hidden' : '')];
    $time = (int) strtotime($row['sampled_at'] . ' UTC');
    $server = registered_servers()[$sid];
    $html = '<section class="card server-live' . ($fresh ? '' : ' is-stale') . '" data-live-url="' . h(url(['p'=>'api', 'f'=>'live', 's'=>$sid, 'at'=>$at])) . '" data-remaining="' . $remaining . '">'
        . '<header class="sl-head"><h2>' . site_icon('server') . h(t('live_title')) . ' · '
        . ($at === 'several' ? '<a href="' . h(url(['s'=>$sid])) . '">' . h($server['name']) . '</a>' : h($server['name'])) . '</h2>'
        . live_part('status', (string) $time, '<strong class="sl-on"' . $on . '>' . h(t('live_on')) . '</strong><strong class="sl-off"' . $off . '>'
            . sprintf(h(t('live_stale', '%s')), live_time($time)) . '</strong><small class="dim"' . $on . '>' . h(t('live_updated')) . ' ' . live_time($time, 'H:i:s') . '</small>', 'div', ' class="sl-status"')
        . '</header>';
    if ($live === null) return $html . server_join_html($sid) . '</section>';
    // what the climb says of the map; a server of climb and fights climbs on the maps the game counts as climb maps
    $map = in_array($server['mode'], SERVER_MODE_GROUPS['climb'], true) && climb_ready() ? row('SELECT m.tier_used, m.pure_wr_ticks, m.pure_wr_id, p.name AS holder FROM zs_climb_maps m '
        . 'LEFT JOIN zs_players p ON p.server_id = m.server_id AND p.profile_id = m.pure_wr_id WHERE m.server_id = ? AND m.map_name = ?', [$sid, $live['map']]) : null;
    $climb = $server['mode'] === 'climb' || $map !== null;
    $html .= '<p class="sl-note"' . $off . '>' . site_icon('clock') . h(t('live_stale_note')) . '</p>' . live_facts_html($sid, $live, $climb, $on) . server_join_html($sid);
    if ($at === 'head') return $html . '</section>';
    $chat = live_chat_section($sid, $live['chat']);
    return $html . '<div class="sl-body' . ($live['chat'] === null ? '' : ' has-chat') . '" data-chat-layout="card">' . live_map_html($sid, $live, $server['mode'] === 'climb', $climb && climb_ready() ? $map ?? [] : null, $at, $on) . live_players_html($sid, $live, $on, $off)
        . $chat . '</div></section>';
}

// The facts of the server, each only when the sample has it
function live_facts_html(int $sid, array $live, bool $climb, string $on): string
{
    $facts = [[t('nav_players'), count($live['players']) . ($live['max'] !== null ? '/' . $live['max'] : ''), '']];
    if ($climb) $facts[] = [t('mode'), 'Climb', ''];
    elseif ($live['mode'] !== null) $facts[] = [t('mode'), h(SERVER_MODE_NAMES[SERVER_MODE_GROUPS['game'][$live['mode']]]), ''];
    if (!$climb && $live['score'] !== null) $facts[] = [t('live_score'), live_score_html($live), ''];
    $left = $live['ends'] === null ? 0 : $live['ends'] - time();
    if ($left > 0 && $left <= 86400) {
        $clock = ($left >= 3600 ? intdiv($left, 3600) . ':' . sprintf('%02d', intdiv($left, 60) % 60) : (string) intdiv($left, 60)) . ':' . sprintf('%02d', $left % 60);
        $facts[] = [t('live_left'), '<span role="timer" data-live-left="' . $left . '">' . $clock . '</span>', $on];
    }
    if ($live['next'] !== '') $facts[] = [t('live_next'), map_link($live['next'], $sid), ''];
    $html = '';
    foreach ($facts as [$label, $value, $attributes]) $html .= '<div' . $attributes . '><dt>' . h($label) . '</dt><dd>' . $value . '</dd></div>';
    // the clock counts down by itself: the time it ends at belongs to the key, the time left does not
    return live_part('facts', json_encode([count($live['players']), $live['max'], $climb, $live['mode'], $live['score'], $left > 0 ? $live['ends'] : 0, $live['next']]), $html, 'dl', ' class="sl-facts"');
}

// "Alpha 4 : 2 Bravo"; with more teams one after another
function live_score_html(array $live): string
{
    $team = static fn(int $i): string => '<span class="teamdot ' . LIVE_TEAMS[$i] . '"></span>' . h(t('team_' . LIVE_TEAMS[$i]));
    $points = array_combine(array_keys(LIVE_TEAMS), $live['score']);
    $more = array_filter([3, 4], static fn(int $i): bool => $points[$i] !== 0 || in_array($i, array_column($live['players'], 'team'), true));
    if (!$more) return $team(1) . ' ' . $points[1] . ' : ' . $points[2] . ' ' . $team(2);
    return implode(' ', array_map(static fn(int $i): string => '<span class="nowrap">' . $team($i) . ' ' . $points[$i] . '</span>', [1, 2, ...$more]));
}

// the heart, the "+" of the lists and the small stars of the map being played (the card, the header of the live map)
function live_map_tools(int $sid, string $map): string
{
    return '<span class="live-map-tools-in">' . map_acts(community_list_heart($sid, $map, null, 'map-tools-fav', false, true, 'lv'), list_add_button($sid, $map, 'map-tools-list'))
        . rating_widget('map', $map, ['p' => 'map', 'map' => $map], 'lv', $map) . '</span>';
}

// The map being played. $watched: the server is one of those with a live map; $climb: the row of the map among the climb maps
// ([] for a new one), null where nobody climbs
function live_map_html(int $sid, array $live, bool $watched, ?array $climb, string $at, string $on): string
{
    $map = $live['map'];
    $title = '<h3>' . site_icon('maps') . h(t('map')) . '</h3>';
    if ($map === '') return '<section class="sl-map" aria-label="' . h(t('map')) . '">' . $title . live_part('map', '', '<span class="thumb md none">' . site_icon('maps') . '</span>') . '</section>';
    $page = url(['s'=>$sid, 'p'=>'map', 'map'=>$map]);
    $watch = $live['motion'] && $watched ? url(['s'=>$sid, 'p'=>'live']) : '';
    $urls = thumb_urls($map, [320, 640], $sid);
    $picture = $urls ? '<img class="thumb md" src="' . h($urls[640]) . '" srcset="' . h($urls[320]) . ' 320w, ' . h($urls[640]) . ' 640w" sizes="(min-width: 40rem) 24rem, 100vw" width="640" height="480" alt="" decoding="async">'
        : '<span class="thumb md none" title="' . h(t('allmaps_no_picture')) . '">' . site_icon('maps') . '</span>';
    // the preview of every picture of a map (lib/thumb.php); the badge on it leads to the live map
    $html = '<div class="sl-pic">' . ($urls || map_file_here($sid, $map) ? map_preview_link($map, $sid, $picture) : $picture)
        . ($watch !== '' ? '<a class="sl-live" href="' . h($watch) . '" aria-label="' . h(t('live_map')) . '" title="' . h(t('live_map')) . '"' . $on . '>' . h(t('live_badge')) . '</a>' : '') . '</div>'
        . '<p class="sl-name"><strong>' . map_link($map, $sid) . '</strong>' . ($climb !== null ? ' <span class="tier t' . (int) ($climb['tier_used'] ?? 0) . '">' . h(tier_name((int) ($climb['tier_used'] ?? 0))) . '</span>' : '') . '</p>';
    $record = '';
    if ((int) ($climb['pure_wr_ticks'] ?? 0) > 0) {
        $run = record_run_id($sid, $map, 'pure');
        $time = '<strong class="mono">' . h(fmt_ticks((int) $climb['pure_wr_ticks'])) . '</strong>';
        $record = h(t('record')) . ' ' . ($run ? '<a href="' . h(url(['s'=>$sid, 'p'=>'run', 'run'=>$run])) . '">' . $time . '</a>' : $time) . ' <span class="mode">' . h(mode_name('pure')) . '</span> <a href="'
            . h(url(['s'=>$sid, 'p'=>'player', 'id'=>(int) $climb['pure_wr_id']])) . '">' . h((string) ($climb['holder'] ?? '') !== '' ? $climb['holder'] : '#' . (int) $climb['pure_wr_id']) . '</a>';
    } elseif ($climb !== null) {
        $record = h(t('live_no_record', mode_name('pure')));
    }
    if ($record !== '') $record = '<p class="sl-record">' . site_icon('trophy') . '<span>' . $record . '</span></p>';
    // a view of several servers rates and marks nothing: the average alone. What the visitor does with the stars and the heart
    // is no news for the card, a new session (its token is in their forms) is
    if ($at === 'several') {
        $scores = has_table('zs_web_ratings') ? map_list_scores([['name' => $map]], 'name', [$sid]) : [];
        [$sum, $n] = $scores[mb_strtolower($map, 'UTF-8')][$sid] ?? [0, 0];
        $tools = has_table('zs_web_ratings') ? rating_table_stars($n, $n ? $sum / $n : null, $page) : '';
    } else {
        $known = community_map_name($sid, $map);
        $tools = $known === null ? '' : live_map_tools($sid, $known);
    }
    return '<section class="sl-map" aria-label="' . h(t('map')) . '">' . $title
        . live_part('map', $html . $record . (community_viewer() !== null ? csrf_token() : ''), $html . $tools . $record) . '</section>';
}

// The players: those who play first, the spectators last. A match of teams has them under the names of the teams
function live_players_html(int $sid, array $live, string $on, string $off): string
{
    $groups = [];
    $counted = false;
    foreach ($live['players'] as $p) {
        $watching = $p['status'] === 'spectating' || $p['team'] === LIVE_SPECTATORS;
        $score = !$watching && $p['kills'] !== null && $p['deaths'] !== null;
        $counted = $counted || $score;
        $what = $score ? $p['kills'] . ' / ' . $p['deaths']
            : ($watching ? h(t('live_spectating')) : (in_array($p['status'], MODES, true) ? '<span class="mode">' . h(mode_name($p['status'])) . '</span>' : h(t('live_playing'))));
        $groups[$watching ? LIVE_SPECTATORS : ($p['team'] ?? 0)][] = [$score ? -$p['kills'] : 0, $score ? $p['deaths'] : 0, mb_strtolower($p['name'], 'UTF-8'),
            '<li>' . ($p['id'] ? '<a href="' . h(url(['p'=>'player', 's'=>$sid, 'id'=>$p['id']])) . '">' . h($p['name']) . '</a>' : '<span>' . h($p['name']) . '</span>') . '<span class="dim">' . $what . '</span></li>'];
    }
    ksort($groups);
    $teams = (bool) array_intersect(array_keys(LIVE_TEAMS), array_keys($groups));
    $html = '';
    foreach ($groups as $team => $list) {
        if ($counted) sort($list);
        if ($teams && $team > 0) $html .= '<h4>' . (isset(LIVE_TEAMS[$team]) ? '<span class="teamdot ' . LIVE_TEAMS[$team] . '"></span>' . h(t('team_' . LIVE_TEAMS[$team])) : h(t('live_spectators'))) . '</h4>';
        $html .= '<ul>' . implode('', array_column($list, 3)) . '</ul>';
    }
    if ($html === '') {
        $html = '<p' . $on . '>' . h(t('live_empty')) . '</p><p' . $off . '>' . h(t('live_empty_stale')) . '</p>';
        $last = '';
        foreach (server_last_players($sid) as $p) $last .= '<li><a href="' . h(url(['p'=>'player', 's'=>$sid, 'id'=>$p['id']])) . '">' . h($p['name']) . '</a><span class="dim">' . soc_time($p['at']) . '</span></li>';
        if ($last !== '') $html .= '<h4>' . h(t('live_last')) . '</h4><ul>' . $last . '</ul>';
    }
    $head = site_icon('players') . h(t('nav_players')) . ' <span class="count">' . count($live['players']) . '</span>' . ($counted ? '<small class="dim">' . h(t('live_kd')) . '</small>' : '');
    return '<section class="sl-players" aria-label="' . h(t('nav_players')) . '">' . live_part('count', $head, $head, 'h3') . '<div class="sl-scroll">' . live_part('players', $html, $html) . '</div></section>';
}

// The players seen last on a server nobody plays on: those who hide the activity of their profile are left out, whoever looks
// (community_hidden_batch), so one list serves everybody
function server_last_players(int $sid): array
{
    if (!has_table('zs_players')) return [];
    return cached_for('live-last.' . $sid . '.' . profile_hide_gen(), 60, static function () use ($sid): array {
        $list = rows('SELECT profile_id, name, last_seen FROM zs_players WHERE server_id = ? AND last_seen IS NOT NULL ORDER BY last_seen DESC, profile_id LIMIT 20', [$sid]);
        $hidden = community_hidden_batch($sid, array_column($list, 'profile_id'));
        $out = [];
        foreach ($list as $p) {
            if (count($out) === LIVE_LAST_PLAYERS) break;
            if (!isset($hidden[(int) $p['profile_id']]['activity'])) $out[] = ['id' => (int) $p['profile_id'], 'name' => (string) $p['name'], 'at' => (int) strtotime((string) $p['last_seen'])];
        }
        return $out;
    });
}

// The chat with the form of the website's chat under it; '' for a server that publishes none. The lines stand in a box that
// begins at its end (style.css), so the newest is in view without a script too
function live_chat_section(int $sid, ?array $chat): string
{
    // a server that sends no chat: whoever can switch it on reads how
    if ($chat === null) return is_admin() ? '<p class="note info small sl-nochat">' . site_icon('chat') . '<span>' . h(t('live_chat_off')) . '</span></p>' : '';
    $lines = live_chat_form($sid, live_chat_html(live_chat_people($sid, live_chat_merge($chat, webchat_recent($sid))), mod_may('mod_chat') ? t('chat_remove') : '', $sid));
    $form = webchat_form($sid);
    return live_chat_handle() . live_chat_panel($sid, live_part('chat', $lines, $lines), live_part('form', $form, $form), t('live_chat_only_card'), 'h3');
}

function player_presence(int $origin, int $id, array $scope = []): string
{
    $servers = registered_servers();
    if ($scope) $servers = array_intersect_key($servers, array_flip($scope));
    if (!isset($servers[$origin]) || $id < 1 || !has_table('zs_server_live')) return '';
    $samples = rows('SELECT server_id, data, ttl_seconds - TIMESTAMPDIFF(SECOND,sampled_at,UTC_TIMESTAMP()) AS remaining
        FROM zs_server_live WHERE server_id IN ('.implode(',',array_map('intval',array_keys($servers))).')');
    $online = []; $fresh = 0; $ttl = 120;
    foreach ($samples as $r) {
        $sid = (int)$r['server_id'];
        $sample = json_decode((string)$r['data'], true);
        if ($r['remaining'] <= 0 || !is_array($sample['players'] ?? null)) continue;
        ++$fresh;
        $ttl = min($ttl, (int)$r['remaining']);
        foreach (array_slice($sample['players'],0,32) as $person) {
            $pid = (int)($person['id'] ?? 0);
            if ($pid > 0) $online[$sid][$pid] = [$person['status'] ?? '', (string)($sample['map'] ?? ''), ($sample['motion'] ?? 0) === 1];
        }
    }
    $matches = [];
    if (isset($online[$origin][$id])) $matches[$origin] = $id;
    if ($online && has_table('zs_players')) {
        $filters = []; $args = [];
        foreach ($online as $sid=>$people) {
            if ($sid === $origin) continue;
            $filters[] = '(p.server_id=? AND p.profile_id IN ('.implode(',',array_fill(0,count($people),'?')).'))';
            array_push($args,$sid,...array_keys($people));
        }
        if ($filters) {
            $key = stats_account_key();
            $args[] = $origin; $args[] = $id;
            foreach (rows('SELECT p.server_id,p.profile_id FROM zs_players p WHERE ('.implode(' OR ',$filters).')
                AND '.$key.'=(SELECT '.$key.' FROM zs_players p WHERE p.server_id=? AND p.profile_id=?)',$args) as $r) {
                $matches[(int)$r['server_id']] = (int)$r['profile_id'];
            }
        }
    }
    $items = [];
    foreach ($matches as $sid=>$pid) {
        [$status,$map,$motion] = $online[$sid][$pid];
        $label = $status === 'spectating' ? t('live_spectating') : (in_array($status,MODES,true) ? mode_name($status) : t('live_playing'));
        $item = '<a href="'.h(url(['s'=>$sid,'p'=>'server'])).'">'.h($servers[$sid]['name']).'</a> · '.h($label);
        if ($map !== '') $item .= ' · '.map_link($map,$sid);
        if ($motion && $servers[$sid]['mode'] === 'climb' && $status !== 'spectating') {
            $item .= ' · <a href="'.h(url(['p'=>'live','s'=>$sid,'id'=>$pid])).'">'.h(t('watch_player')).'</a>';
        }
        $items[] = $item;
    }
    $known = $matches || $fresh === count($servers);
    $content = $items ? implode('<br>',$items) : h(t('no_presence'));
    $poll = ['p'=>'api','f'=>'presence','s'=>$origin,'id'=>$id];
    if ($scope) $poll['scope'] = implode(',',array_keys($servers));
    return '<div class="presence" data-live-url="'.h(url($poll)).'"
        data-remaining="'.($known ? $ttl : 0).'"><strong>'.h(t('presence')).'</strong> · '
        .($known ? live_part('who',$content,$content,'span',' data-live-fresh') : '').'<span class="dim" data-live-stale'.($known ? ' hidden' : '').'>'.h(t('presence_unknown')).'</span></div>';
}
