<?php
declare(strict_types=1);

// The chat of the website: a signed-in player writes to the game's chat from the live map of the page
// "Server". Off until the admin switches it on (?p=admin&a=settings). A line goes through the exchange of the
// map rotation (rotation_dirs, tools/map_rotation.py writes it beside the library) to the game, which says it
// to everybody as "[WWW] Name: text" and shows it in the live chat with a badge ([MySQL] WebLiveChat).
// The name is the player's own on this server, taken from their sign-in, never typed. A flood guard keeps a
// pause between two lines of a player, a number of lines a minute for a player and for the whole server, and
// refuses the same line twice in a row.
// a message is up to WEBCHAT_GAME_LINES lines in the game: wrapped at its words (webchat_wrap, the same in
// assets/app.js, which shows the lines while the player writes) into lines as wide as the admin sets ('width': the
// whole line with "[WWW] Name: "). The writer can switch "also to the game" off: the message then shows only in the
// live chat of the website (kept in zs_web_chat_lines, game = 0), at most WEBCHAT_WEB_MAX letters. The game names the
// job of a message it said in the live chat ("wid"), so the page sees its message arrive.

// what the field takes at all; a message only for the website; the lines of a message in the game
const WEBCHAT_MAX = 500;
const WEBCHAT_WEB_MAX = 400;
const WEBCHAT_GAME_LINES = 3;
// the messages only for the website the live chat shows with the game's: the newest, of the last day
const WEBCHAT_WEB_SHOWN = 20;
const WEBCHAT_WEB_HOURS = 24;
// the mutes the moderation can set (seconds, 0 = until further notice: admins only; a moderator up to the days of
// the setting "mod_max_days"), the flood guard's own (a player who keeps writing into its refusals), and how long the
// lines stay for the moderation
const WEBCHAT_MUTES = ['30m' => 1800, '1h' => 3600, '6h' => 21600, '1d' => 86400, '3d' => 259200, '7d' => 604800, '30d' => 2592000, 'forever' => 0];
const WEBCHAT_FLOOD_MUTE = 600;
const WEBCHAT_FLOOD_STRIKES = 6;
const WEBCHAT_KEEP_DAYS = 14;
// [default, smallest, largest]: the pause between two lines of a player (seconds), the lines of a player in a
// minute, the lines of the whole server in a minute (the lines the game says: a message of three counts three),
// the width of a line in the game (letters, with "[WWW] Name: ")
const WEBCHAT_LIMITS = ['gap' => [5, 2, 120], 'minute' => [4, 1, 20], 'server_minute' => [20, 1, 120], 'width' => [160, 60, 250]];

function webchat_settings(): array
{
    static $memo = null;
    if ($memo !== null) return $memo;
    $saved = read_json_file(site_state_path('webchat.json'), [], 4);
    $out = ['on' => ($saved['on'] ?? false) === true];
    foreach (WEBCHAT_LIMITS as $key => [$default, $low, $high]) {
        $value = $saved[$key] ?? $default;
        $out[$key] = is_int($value) ? max($low, min($high, $value)) : $default;
    }
    return $memo = $out;
}

function webchat_save_settings(bool $on, array $values): void
{
    $out = ['on' => $on];
    foreach (WEBCHAT_LIMITS as $key => [$default, $low, $high]) {
        $out[$key] = max($low, min($high, (int) ($values[$key] ?? $default)));
    }
    write_site_file('webchat.json', json_encode($out, JSON_THROW_ON_ERROR));
}

// the chat can take lines for $sid: switched on, and the server has the exchange its game host reads
function webchat_ready(int $sid): bool
{
    return webchat_settings()['on'] && !all_servers_view() && rotation_dir($sid) !== null;
}

// the name the game shows for the signed-in player: their profile on this server, else their first one
function webchat_name(int $sid): ?string
{
    $user = player_current();
    if ($user === null) return null;
    $name = null;
    foreach ($user['profiles'] as $p) {
        if ((int) ($p['server_id'] ?? 0) === $sid && trim((string) ($p['name'] ?? '')) !== '') { $name = (string) $p['name']; break; }
        if ($name === null && trim((string) ($p['name'] ?? '')) !== '') $name = (string) $p['name'];
    }
    return $name === null ? null : webchat_clean($name, 24);
}

// one line of text: no control characters, single spaces, at most $max letters
function webchat_clean(string $text, int $max): string
{
    $text = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $text);
    $text = trim((string) preg_replace('/\s+/u', ' ', $text));
    return mb_substr($text, 0, $max);
}

// the lines of $text (cleaned: single spaces) in the game, each at most $room letters: the words stay whole on
// the line where they fit, a word longer than a whole line is cut into pieces of a line. assets/app.js (webchatWrap)
// wraps the same way.
function webchat_wrap(string $text, int $room): array
{
    $room = max(1, $room);
    $lines = [];
    $line = '';
    foreach (explode(' ', $text) as $word) {
        while (mb_strlen($word) > $room) {
            if ($line !== '') {
                $lines[] = $line;
                $line = '';
            }
            $lines[] = mb_substr($word, 0, $room);
            $word = mb_substr($word, $room);
        }
        if ($word === '') continue;
        if ($line === '') $line = $word;
        elseif (mb_strlen($line) + 1 + mb_strlen($word) <= $room) $line .= ' ' . $word;
        else {
            $lines[] = $line;
            $line = $word;
        }
    }
    if ($line !== '') $lines[] = $line;
    return $lines;
}

// the room for the text on a line of the game, after "[WWW] Name: " (never less than 10 letters)
function webchat_line_room(string $name): int
{
    return max(10, webchat_settings()['width'] - mb_strlen('[WWW] ' . $name . ': '));
}

// the messages only for the website: the moderation's table of the lines (webchat_moderated) with its column
// "game" (tools/community.sql)
function webchat_web_ready(): bool
{
    static $on = null;
    if ($on !== null) return $on;
    try {
        $on = webchat_moderated() && has_column('zs_web_chat_lines', 'game');
    } catch (Throwable $e) {
        error_log('ZitroStats website: chat lines of the website: ' . $e->getMessage());
        $on = false;
    }
    return $on;
}

// the messages only for the website that the live chat shows with the game's (pages/api.php, the card of the
// server, lib/server_live.php live_chat_merge): the newest WEBCHAT_WEB_SHOWN of the last WEBCHAT_WEB_HOURS hours, the
// oldest first; [] while there are none. Every open live map asks four times a second, mostly without the database
// (its sample comes from APCu): what a server has, or that it has none, is kept in APCu for a few seconds before any
// check of the tables, and a new message forgets it (webchat_recent_forget).
function webchat_recent(int $sid): array
{
    if (!webchat_settings()['on']) return [];
    try {
        $apcu = function_exists('apcu_enabled') && apcu_enabled();
        $key = $apcu ? webchat_recent_key($sid) : '';
        if ($apcu) {
            $hit = apcu_fetch($key, $found);
            if ($found && is_array($hit)) return $hit;
        }
        $lines = [];
        if (webchat_web_ready()) {
            // the public commands of the last hour with them (lib/webcmd.php): "cmd", their answer opens by the id
            $commands = webcmd_public_ready();
            $rows = rows('SELECT id, at, name, text' . ($commands ? ', answer IS NOT NULL AS cmd' : '') . ' FROM zs_web_chat_lines WHERE server_id=? AND game=0 AND at>=?'
                . ($commands ? ' AND (answer IS NULL OR at>=' . (time() - WEBCMD_SHOWN) . ')' : '') . ' ORDER BY id DESC LIMIT ' . WEBCHAT_WEB_SHOWN, [$sid, time() - WEBCHAT_WEB_HOURS * 3600]);
            foreach (array_reverse($rows) as $r) {
                $lines[] = ['id' => (int) $r['id'], 'at' => (int) $r['at'], 'name' => (string) $r['name'], 'text' => (string) $r['text']] + ((int) ($r['cmd'] ?? 0) === 1 ? ['cmd' => true] : []);
            }
        }
        if ($apcu) apcu_store($key, $lines, 5);
        return $lines;
    } catch (Throwable $e) {
        error_log('ZitroStats website: chat lines of the website: ' . $e->getMessage());
        return [];
    }
}

function webchat_recent_key(int $sid): string
{
    $db = cfg('db', []);
    return 'zitrostats.webchat.' . hash('sha256', serialize([ZS_ROOT, $db['host'] ?? '', $db['port'] ?? 3306, $db['name'] ?? '', $sid]));
}

function webchat_recent_forget(int $sid): void
{
    if (function_exists('apcu_enabled') && apcu_enabled()) apcu_delete(webchat_recent_key($sid));
}

// the moderation of the chat (the columns chat_* of zs_web_members and the table of the lines, tools/community.sql)
function webchat_moderated(): bool
{
    static $on = null;
    if ($on !== null) return $on;
    try {
        $on = community_ready() && has_column('zs_web_members', 'chat_until') && has_table('zs_web_chat_lines');
    } catch (Throwable $e) {
        error_log('ZitroStats website: chat moderation: ' . $e->getMessage());
        $on = false;
    }
    return $on;
}

// the member's mute in words: until when, and why (the flood guard's own has no reason typed)
function webchat_mute_text(array $m): string
{
    $until = (int) ($m['chat_until'] ?? 0);
    $why = (string) ($m['chat_reason'] ?? '');
    if ($why === '' && ($m['chat_by'] ?? '') === 'system') $why = t('chat_flood_why');
    return t('chat_muted_until', $until >= COMMUNITY_FOREVER ? t('nt_forever') : community_date($until)) . ($why !== '' ? ' ' . t('blocked_reason', $why) : '');
}

// the signed-in member's row while a mute holds it, else null
function webchat_muted(): ?array
{
    if (!webchat_moderated()) return null;
    $viewer = community_viewer();
    $m = $viewer['member'] ?? null;
    return is_array($m) && (int) ($m['chat_until'] ?? 0) > time() ? $m : null;
}

// Mutes the member $subject for $seconds (0: until further notice, admins only) or lifts the mute ($seconds < 0), as
// community_block does with the ratings: a moderator only while the admin lets moderators block, never longer than
// their days, never over an admin's mute. The member hears it.
function webchat_mute(array $actor, array $subject, int $seconds, string $reason): void
{
    $s = community_settings();
    $until = (int) ($subject['chat_until'] ?? 0);
    $active = $until > time();
    if ($actor[0] === 'mod') {
        if (!$s['mod_block']) throw new CommunityRefusal(403, t('mod_no_blocks'));
        if ($active && ($subject['chat_by'] ?? '') === 'admin') throw new CommunityRefusal(403, t('mod_admin_block'));
        if ($seconds === 0 || $seconds > (int) $s['mod_max_days'] * 86400) throw new CommunityRefusal(403, t('mod_block_days', $s['mod_max_days']));
    }
    if ($seconds < 0) {
        q("UPDATE zs_web_members SET chat_until=0, chat_by=NULL, chat_reason='' WHERE id=?", [(int) $subject['id']]);
        community_log($actor, 'unblock_chat', $subject);
        if ($active) notify([(string) $subject['owner_hex']], 'unblock_chat', 0, '');
        return;
    }
    $new = $seconds === 0 ? COMMUNITY_FOREVER : time() + $seconds;
    $reason = mb_substr(trim((string) preg_replace('/[[:cntrl:]]+/u', ' ', $reason)), 0, 200);
    q('UPDATE zs_web_members SET chat_until=?, chat_by=?, chat_reason=? WHERE id=?', [$new, $actor[0] === 'admin' ? 'admin' : 'mod', $reason, (int) $subject['id']]);
    community_log($actor, 'block_chat', $subject, server_id(), '', '', webchat_mute_label($seconds) . ($reason !== '' ? ' · ' . $reason : ''));
    notify([(string) $subject['owner_hex']], 'block_chat', 0, '', $new . '|' . $reason);
}

// "30 min", "24 h", "3 days", "a week", "a month", "for ever"
function webchat_mute_label(int $seconds): string
{
    if ($seconds === 0) return t('block_forever');
    if ($seconds < 3600) return t('chat_n_min', intdiv($seconds, 60));
    if ($seconds <= 86400) return t('chat_n_hours', intdiv($seconds, 3600));
    if ($seconds === 604800) return t('chat_week');
    if ($seconds === 2592000) return t('chat_month');
    return t('chat_n_days', intdiv($seconds, 86400));
}

// The flood guard's mute of a member who kept writing into its refusals: a few minutes, never over a longer mute
function webchat_flood_mute(array $member): void
{
    $until = time() + WEBCHAT_FLOOD_MUTE;
    if (q("UPDATE zs_web_members SET chat_until=?, chat_by='system', chat_reason='' WHERE id=? AND chat_until<?", [$until, (int) $member['id'], $until])->rowCount() < 1) return;
    community_log(['system', null, 'system'], 'block_chat', $member, server_id(), '', '', webchat_mute_label(WEBCHAT_FLOOD_MUTE) . ' · flood');
    notify([(string) $member['owner_hex']], 'block_chat', 0, '', $until . '|@flood');
}

// a line said in the game, kept for the moderation until webchat_gc takes it; also a message only for the website
// ($game false), which the live chat shows from here. Its id, null when it could not be kept
function webchat_log(int $sid, string $owner, string $name, string $text, bool $game = true): ?int
{
    try {
        $web = webchat_web_ready();
        q('INSERT INTO zs_web_chat_lines (server_id, owner, name, text, at' . ($web ? ', game' : '') . ') VALUES (?, UNHEX(?), ?, ?, ?' . ($web ? ', ?' : '') . ')',
            array_merge([$sid, $owner, mb_substr($name, 0, 64), mb_substr($text, 0, $web ? WEBCHAT_MAX : 255), time()], $web ? [$game ? 1 : 0] : []));
        $id = (int) db()->lastInsertId();
    } catch (Throwable $e) {
        error_log('ZitroStats website: chat lines: ' . $e->getMessage());
        return null;
    }
    return $id > 0 ? $id : null;
}

// the first time a line is too old for the moderation (WEBCHAT_KEEP_DAYS) ...
function webchat_keep_from(): int
{
    return time() - WEBCHAT_KEEP_DAYS * 86400;
}

// ... and the lines older than that go also while nobody writes from the website or the chat is off (lib/community.php
// community_gc, once an hour)
function webchat_gc(): void
{
    if (!has_table('zs_web_chat_lines')) return;
    webcmd_gc();
    for ($i = 0; $i < 10 && q('DELETE FROM zs_web_chat_lines WHERE at<? LIMIT 5000', [webchat_keep_from()])->rowCount() === 5000; $i++);
}

// The writing under the chat of the live map: a form for a signed-in player, the way to sign in for a guest, the mute
// of a muted member.
function webchat_form(int $sid): string
{
    if (!webchat_ready($sid)) return '';
    $name = webchat_name($sid);
    if ($name === null && ($commands = webcmd_attributes($sid)) !== '') return webcmd_form($sid, $commands);
    if ($name === null) {
        return '<p class="webchat-signin">' . site_icon('signin') . '<a href="' . h(player_signin_url()) . '">' . h(t('webchat_signin')) . '</a></p>';
    }
    if (($muted = webchat_muted()) !== null) {
        return '<p class="webchat-muted" role="status">' . site_icon('ban') . '<span>' . h(webchat_mute_text($muted)) . '</span></p>';
    }
    // the width of the lines of the game and the words of the script (assets/app.js: the lines while writing,
    // the switch "also to the game", the message the game said); the switch only where a message can stay on the
    // website (a hidden "web" before it: a switch left off sends no value)
    $id = 'webchat-text-' . $sid;
    $data = ['error' => t('failed'), 'name' => $name, 'width' => (string) webchat_settings()['width'], 'lines' => (string) WEBCHAT_GAME_LINES,
        'web-max' => (string) WEBCHAT_WEB_MAX, 'ph-game' => t('webchat_placeholder', $name), 'ph-web' => t('webchat_placeholder_web', $name),
        'send-game' => t('webchat_send'), 'send-web' => t('webchat_send_web'), 'count-game' => t('webchat_count_game'), 'count-web' => t('webchat_count_web'),
        'too-long' => t('webchat_too_long', WEBCHAT_GAME_LINES), 'too-long-web' => t('webchat_too_long_web', WEBCHAT_WEB_MAX),
        'delivered' => t('webchat_delivered'), 'undelivered' => t('webchat_undelivered')];
    $attrs = '';
    foreach ($data as $k => $v) $attrs .= ' data-' . $k . '="' . h($v) . '"';
    return '<form class="webchat-form" method="post" action="' . h(url(['s' => $sid, 'p' => 'webchat'])) . '" data-webchat' . $attrs . webcmd_attributes($sid) . '>' . csrf_field()
        . '<label class="sr-only" for="' . $id . '">' . h(t('webchat_label')) . '</label>'
        . '<div class="webchat-row">' . webcmd_button($sid) . '<input id="' . $id . '" name="text" maxlength="' . WEBCHAT_MAX . '" required autocomplete="off"'
        . ' enterkeyhint="send" placeholder="' . h(t('webchat_placeholder', $name)) . '" aria-describedby="' . $id . '-count">'
        . '<button class="primary" type="submit" aria-label="' . h(t('webchat_send')) . '" title="' . h(t('webchat_send')) . '">'
        . site_icon('send') . '</button></div>'
        . '<div class="webchat-opts">' . (webchat_web_ready() ? '<input type="hidden" name="to" value="web"><label class="webchat-to-game">'
            . '<input type="checkbox" name="to" value="game" checked> ' . h(t('webchat_to_game')) . '</label>' : '')
        . '<small class="webchat-count" id="' . $id . '-count"></small></div>'
        . '<ol class="webchat-preview" hidden aria-hidden="true"></ol>'
        . '<small class="webchat-status" role="status"></small></form>';
}

// The flood guard of $sid for the player $key: null when the line may go (and then it is counted), else the
// seconds to wait, -1 for the same line again, -2 for a player who kept writing into the refusals (muted for
// a while by webchat_post). One file a server under a lock; a minute of history is kept. $weight, the lines
// the message takes in the game, counts against the lines of the whole server ('server_minute'); the pause and the
// messages of a player count messages.
function webchat_admit(int $sid, string $key, string $text, int $weight = 1, bool $toGame = true): ?int
{
    $limits = webchat_settings();
    $weight = max(1, min($weight, $limits['server_minute']));
    $path = site_state_path('webchat-' . $sid . '.json');
    $lock = fopen($path . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) return 5;
    try {
        $now = time();
        $state = read_json_file($path, [], 4);
        $lines = array_values(array_filter(is_array($state['lines'] ?? null) ? $state['lines'] : [],
            static fn($l): bool => is_array($l) && is_int($l['t'] ?? null) && $l['t'] > $now - 60 && is_string($l['k'] ?? null)));
        $total = 0;
        foreach ($lines as $l) $total += max(1, (int) ($l['n'] ?? 1));
        $who = hash('sha256', $key);
        $mine = array_values(array_filter($lines, static fn(array $l): bool => $l['k'] === $who));
        $last = $mine ? end($mine) : null;
        $said = hash('sha256', mb_strtolower($text, 'UTF-8'));
        $previous = is_array($state['said'][$who] ?? null) ? $state['said'][$who] : null;
        $kept = [];
        foreach ((is_array($state['said'] ?? null) ? $state['said'] : []) as $k => $s) {
            if (is_array($s) && (int) ($s['t'] ?? 0) > $now - 120) $kept[$k] = $s;
        }
        // the refusals of the last minute a player earned himself (the whole server's limit is nobody's fault)
        $strikes = [];
        foreach ((is_array($state['strikes'] ?? null) ? $state['strikes'] : []) as $k => $times) {
            $times = array_values(array_filter(is_array($times) ? $times : [], static fn($t): bool => is_int($t) && $t > $now - 60));
            if ($times) $strikes[$k] = $times;
        }
        $wait = null;
        $own = true;
        if ($last !== null && $now - $last['t'] < $limits['gap']) $wait = $limits['gap'] - ($now - $last['t']);
        elseif (count($mine) >= $limits['minute']) $wait = max(1, 60 - ($now - $mine[count($mine) - $limits['minute']]['t']));
        elseif ($total + $weight > $limits['server_minute']) {
            // until enough of the oldest lines of the minute are gone to make room for this message
            $free = $total + $weight - $limits['server_minute'];
            $at = $now;
            foreach ($lines as $l) {
                $free -= max(1, (int) ($l['n'] ?? 1));
                $at = $l['t'];
                if ($free <= 0) break;
            }
            $wait = max(1, 60 - ($now - $at));
            $own = false;
        // the same words again are a repeat - except once more for the game when they went only to the website
        } elseif ($previous !== null && ($previous['h'] ?? '') === $said && $now - (int) ($previous['t'] ?? 0) < 120
            && !($toGame && ($previous['g'] ?? 1) === 0)) $wait = -1;
        if ($wait !== null) {
            if ($own) {
                $strikes[$who][] = $now;
                if (count($strikes[$who]) >= WEBCHAT_FLOOD_STRIKES) {
                    unset($strikes[$who]);
                    $wait = -2;
                }
            }
            write_site_file('webchat-' . $sid . '.json', json_encode(['lines' => $lines, 'said' => $kept, 'strikes' => $strikes], JSON_THROW_ON_ERROR));
            return $wait;
        }
        $lines[] = ['k' => $who, 't' => $now, 'n' => $weight];
        $kept[$who] = ['h' => $said, 't' => $now, 'g' => $toGame ? 1 : 0];
        write_site_file('webchat-' . $sid . '.json', json_encode(['lines' => $lines, 'said' => $kept, 'strikes' => $strikes], JSON_THROW_ON_ERROR));
        return null;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// POST p=webchat: one message for the game (or only for the website), as JSON (assets/app.js) or a form without
// the script (back to the page). [the HTTP code, the words, what the script needs more: the start of the job's id
// (wid) the game names in the live chat, or the id of a message of the website]
function webchat_post(int $sid): array
{
    if (!webchat_ready($sid)) return [404, t('webchat_off')];
    if (!csrf_ok()) return [403, t('failed')];
    $user = player_current();
    $name = webchat_name($sid);
    if ($user === null || $name === null) return [401, t('webchat_signin')];
    // a muted member writes nothing; the member's row is made with the first line, so the moderation can mute it
    $member = null;
    if (webchat_moderated() && ($viewer = community_viewer()) !== null) {
        $member = community_atomic(static fn() => community_lock_member($viewer));
        if ((int) ($member['chat_until'] ?? 0) > time()) return [403, webchat_mute_text($member)];
    }
    // "also to the game" switched off (the form sends "web"): kept in the member's lines, shown on the website
    $toGame = post_str('to', 8) !== 'web';
    if (!$toGame && ($member === null || !webchat_web_ready())) return [422, t('webchat_web_off')];
    $text = webchat_clean(post_str('text', 4000), WEBCHAT_MAX);
    // a command never becomes a line of the chat: what follows /login is a password (assets/chat.js sends the commands to
    // p=webcmd)
    if (webcmd_parse($text) !== null) return [422, t(webcmd_ready($sid) ? 'cmd_failed' : 'cmd_as_text')];
    $text = ltrim($text, '/!^ ');
    if (mb_strlen($text) < 1) return [422, t('webchat_empty')];
    // the lines of the game, checked here as the script showed them (a message of more lines is refused whole)
    $lines = [];
    if ($toGame) {
        $lines = webchat_wrap($text, webchat_line_room($name));
        if (count($lines) > WEBCHAT_GAME_LINES) return [422, t('webchat_too_long', WEBCHAT_GAME_LINES)];
    } elseif (mb_strlen($text) > WEBCHAT_WEB_MAX) {
        return [422, t('webchat_too_long_web', WEBCHAT_WEB_MAX)];
    }
    if (!client_rate_ok('webchat', 30, 60)) return [429, t('rate_limited')];
    $wait = webchat_admit($sid, $user['key'], $text, $toGame ? count($lines) : 1, $toGame);
    if ($wait === -2) {
        if ($member !== null) {
            webchat_flood_mute($member);
            return [429, t('chat_flood_muted', intdiv(WEBCHAT_FLOOD_MUTE, 60))];
        }
        $wait = 60;
    }
    if ($wait === -1) return [429, t('webchat_repeat')];
    if ($wait !== null) return [429, t('webchat_wait', $wait)];
    if (!$toGame) {
        $id = webchat_log($sid, (string) $member['owner_hex'], $name, $text, false);
        if ($id === null) return [500, t('failed')];
        webchat_recent_forget($sid);
        return [200, t('webchat_posted_web'), ['id' => $id]];
    }
    $job = rotation_queue(rotation_dir($sid), ['action' => 'say', 'name' => $name, 'lines' => $lines, 'at' => time()]);
    if ($member !== null) webchat_log($sid, (string) $member['owner_hex'], $name, $text);
    // the line is handed to the exchange of the game host (its worker drops a line the game did not
    // take within a minute, or when many wait). The game names the job in the live chat; the script waits for it
    // there and says when the game said the message, or that it did not
    return [200, t('webchat_queued'), ['wid' => substr($job, 0, 8)]];
}
