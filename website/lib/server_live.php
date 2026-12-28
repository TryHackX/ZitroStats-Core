<?php
declare(strict_types=1);

// The chat lines of a live sample ([MySQL] WebLiveChat of the game server), checked field by field:
// [['n'=>int,'t'=>int,'name'=>string,'text'=>string,'spec'=>bool,'web'=>bool]], oldest first; null = the
// server publishes no chat (an older library or WebLiveChat = 0). web: a line of the website's chat (7.3.0).
function live_chat_lines($sample): ?array
{
    if (!is_array($sample) || !is_array($sample['chat'] ?? null)) return null;
    $out = [];
    foreach (array_slice($sample['chat'], -50) as $line) {
        if (!is_array($line) || !is_int($line['n'] ?? null) || !is_string($line['name'] ?? null) || !is_string($line['text'] ?? null)) continue;
        // 7.8.0: a message of the website is up to three lines of the game
        $text = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', mb_substr($line['text'], 0, 600)) ?? '');
        if ($text === '') continue;
        $one = ['n' => $line['n'], 't' => is_int($line['t'] ?? null) ? $line['t'] : 0,
            'name' => mb_substr($line['name'], 0, 32), 'text' => $text, 'spec' => ($line['spec'] ?? 0) === 1, 'web' => ($line['web'] ?? 0) === 1];
        // 7.8.0 (audit WWW-08): the job of the website the game said it for, so the writer's page sees it arrive
        if (is_string($line['wid'] ?? null) && preg_match('/^[0-9a-f]{8}$/D', $line['wid'])) $one['wid'] = $line['wid'];
        $out[] = $one;
    }
    return $out;
}

// 7.8.0: the chat of the game with the messages written only for the website (lib/webchat.php webchat_recent), in the
// order of their time, the newest 50. A line of the game has its number (n), a message of the website its id (id)
// and "site".
function live_chat_merge(array $chat, array $web): array
{
    if (!$web) return $chat;
    foreach ($web as $w) {
        $chat[] = ['id' => $w['id'], 't' => $w['at'], 'name' => mb_substr($w['name'], 0, 32), 'text' => $w['text'], 'spec' => false, 'web' => true, 'site' => true];
    }
    usort($chat, static fn(array $a, array $b): int => [$a['t'], isset($a['id']) ? 1 : 0, $a['n'] ?? $a['id']] <=> [$b['t'], isset($b['id']) ? 1 : 0, $b['n'] ?? $b['id']]);
    return array_slice($chat, -50);
}

// The chat as a list for the server card (escaped here; the live map builds the same list in JS).
function live_chat_html(array $lines): string
{
    if (!$lines) return '<p class="dim live-chat-empty">' . h(t('live_chat_empty')) . '</p>';
    $html = '<ol class="live-chat-lines">';
    foreach ($lines as $l) {
        $site = !empty($l['site']);
        $html .= '<li' . (!empty($l['web']) ? ' class="from-web' . ($site ? ' web-only' : '') . '"' : '') . (isset($l['wid']) ? ' data-wid="' . h($l['wid']) . '"' : '')
            . '><span class="who">' . (!empty($l['web']) ? '<span class="badge info chat-web">' . h(t('webchat_badge')) . '</span> ' : '')
            . h($l['name']) . ($l['spec'] ? ' <small class="dim">(' . h(t('live_chat_spec')) . ')</small>' : '')
            . ($site ? ' <small class="dim">(' . h(t('webchat_site_mark')) . ')</small>' : '')
            . '</span> <span class="what">' . h($l['text']) . '</span></li>';
    }
    return $html . '</ol>';
}

// the server sends the positions of its players (the live map): its last sample says so ([MySQL] WebLiveMotion)
// and is still fresh. A server that stopped sending shows the card of server_live_card() instead, as a
// server without the live map does, not a live map that waits for ever.
function server_live_motion(int $sid): bool
{
    if (!has_table('zs_server_live')) return false;
    $data = val('SELECT data FROM zs_server_live WHERE server_id = ? AND TIMESTAMPDIFF(SECOND, sampled_at, UTC_TIMESTAMP()) BETWEEN 0 AND ttl_seconds', [$sid]);
    $sample = is_string($data) ? json_decode($data, true) : null;
    return is_array($sample) && ($sample['motion'] ?? 0) === 1;
}

// an address or a command a player takes into the game, with the button that copies it ($name: its name for a screen reader)
function copy_text_html(string $text, string $name): string
{
    return '<span><strong class="mono">' . h($text) . '</strong></span> <button type="button" class="small" data-copy-text="' . h($text) . '" data-copied="' . h(t('join_copied', $text))
        . '" aria-label="' . h($name) . '">' . site_icon('copy') . h(t('join_copy')) . '</button>';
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
    return '<p class="server-join"><span>' . h(t('join_game')) . '</span> ' . copy_text_html($address, t('join_copy_address')) . ' <span class="dim">' . h(t('join_needs')) . '</span>'
        . start_link($sid) . '</p>';
}

// "Play this map: join <address> [Copy] and type !map <name> [Copy]" for the pages of a map and of a run; '' without the
// address of the server, or when its game says that the vote of maps is off
function play_map_html(int $sid, string $map): string
{
    $address = server_address($sid);
    if ($address === '') return '';
    foreach (game_settings_ready() ? game_settings_of($sid)['keys'] ?? [] : [] as $k) {
        if (game_setting_name($k) === 'MapVote.Enabled' && $k['value'] === '0') return '';
    }
    return '<p class="server-join play-map"><span>' . h(t('play_map')) . '</span> ' . copy_text_html($address, t('join_copy_address')) . ' <span>' . h(t('play_map_type')) . '</span> '
        . copy_text_html('!map ' . $map, t('join_copy_command')) . ' <span class="dim">' . h(t('play_map_vote'))
        . (rotation_ready($sid) && !rotation_has($sid, $map) ? ' ' . h(t('play_map_missing')) : '') . '</span>' . start_link($sid) . '</p>';
}

// who plays now; for a server that never sent anything only how to join it
function server_now_html(int $sid): string
{
    $card = server_live_card($sid);
    $join = $card === '' ? server_join_html($sid) : '';
    return $join === '' ? $card : '<section class="card">' . $join . '</section>';
}

// UTC timestamps and expiry are evaluated on the same database clock used by the mirror.
function server_live_card(int $sid): string
{
    if (!has_table('zs_server_live')) return '';
    $row = row('SELECT sampled_at, data, ttl_seconds - TIMESTAMPDIFF(SECOND, sampled_at, UTC_TIMESTAMP()) AS remaining '
        . 'FROM zs_server_live WHERE server_id = ?', [$sid]);
    if (!$row || !$row['sampled_at']) return '';
    $sample = json_decode((string) $row['data'], true);
    $valid = is_array($sample) && is_string($sample['map'] ?? null) && is_array($sample['players'] ?? null);
    $remaining = $valid ? max(0, min(120, (int) $row['remaining'])) : 0;
    $at = (string) $row['sampled_at'];
    // The sample key changes with a new chat line too, so an open page refreshes the card for it.
    $lastChat = ($valid && is_array($sample['chat'] ?? null) && $sample['chat']) ? $sample['chat'][array_key_last($sample['chat'])] : null;
    $chatKey = is_array($lastChat) ? (int) ($lastChat['n'] ?? 0) : 0;
    // and with a new message written only for the website
    $web = $valid && is_array($sample['chat'] ?? null) ? webchat_recent($sid) : [];
    if ($web) $chatKey .= '.' . $web[array_key_last($web)]['id'];
    $html = '<section class="card server-live" data-live-url="' . h(url(['p'=>'api', 'f'=>'live', 's'=>$sid])) .
        '" data-remaining="' . $remaining . '" data-sample="' . h($at . '#' . $chatKey) . '"><header><h2>' . h(t('live_title')) . ' · ' . h(registered_servers()[$sid]['name']) .
        '</h2><small class="dim">' . h(t('live_updated')) . ' <time datetime="' . h(str_replace(' ', 'T', $at) . 'Z') . '">' .
        h($at) . ' UTC</time></small></header>' . server_join_html($sid);
    $html .= '<p class="dim" data-live-stale' . ($remaining > 0 ? ' hidden' : '') . '>' . h(t('live_stale')) . '</p>';
    if ($remaining > 0) {
        $html .= '<div data-live-current><div class="live-map-row">';
        if ($sample['map'] !== '') $html .= '<p><span class="dim">' . h(t('the_map')) . '</span> <strong>' . map_link($sample['map'], $sid) . '</strong></p>';
        if (($sample['motion'] ?? 0) === 1 && (registered_servers()[$sid]['mode'] ?? '') === 'climb') {
            $html .= '<a class="btn live-map-action" href="'.h(url(['p'=>'live','s'=>$sid])).'">'.site_icon('maps').h(t('live_map')).'</a>';
        }
        $html .= '</div>';
        $members = '';
        foreach (array_slice($sample['players'], 0, 32) as $player) {
            if (!is_array($player) || !is_string($player['name'] ?? null) || $player['name'] === '') continue;
            $id = max(0, (int) ($player['id'] ?? 0));
            $status = $player['status'] ?? '';
            if ($status === 'spectating') $label = t('live_spectating');
            elseif (in_array($status, MODES, true)) $label = mode_name($status);
            else $label = t('live_playing');
            $members .= '<li>' . ($id ? '<a href="'.h(url(['p'=>'player','s'=>$sid,'id'=>$id])).'">'.h($player['name']).'</a>' : h($player['name'])) .
                ' <span class="dim">' . h($label) . '</span></li>';
        }
        $html .= $members === '' ? '<p class="dim">' . h(t('live_empty')) . '</p>' : '<ul>' . $members . '</ul>';
        $chat = live_chat_lines($sample);
        if ($chat !== null) {
            $chat = live_chat_merge($chat, $web);
            $html .= '<details class="live-chat"' . ($chat ? ' open' : '') . '><summary>' . h(t('live_chat'))
                . ($chat ? ' <span class="count">' . count($chat) . '</span>' : '') . '</summary>' . live_chat_html(array_slice($chat, -10))
                . webchat_form($sid) . '</details>';
        }
        $html .= '</div>';
    }
    return $html . '</section>';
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
        data-remaining="'.($known ? $ttl : 0).'" data-sample="'.sha1($known.'|'.$content).'"><strong>'.h(t('presence')).'</strong> · '
        .($known ? '<span data-live-current>'.$content.'</span>' : '').'<span class="dim" data-live-stale'.($known ? ' hidden' : '').'>'.h(t('presence_unknown')).'</span></div>';
}
