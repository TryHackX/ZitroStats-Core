<?php
declare(strict_types=1);

// The chat of the website (7.3.0): a signed-in player writes to the game's chat from the live map of the page
// "Server". Off until the admin switches it on (?p=admin&a=settings). A line goes through the exchange of the
// map rotation (rotation_dirs, tools/map_rotation.py writes it beside the library) to the game, which says it
// to everybody as "[WWW] Name: text" and shows it in the live chat with a badge ([MySQL] WebLiveChat).
// The name is the player's own on this server, taken from their sign-in, never typed. A flood guard keeps a
// pause between two lines of a player, a number of lines a minute for a player and for the whole server, and
// refuses the same line twice in a row.

const WEBCHAT_MAX = 120;
// 7.5.3: the mutes the moderation can set (seconds, 0 = until further notice: admins only; a moderator up to the days of
// the setting "mod_max_days"), the flood guard's own (a player who keeps writing into its refusals), and how long the
// lines stay for the moderation
const WEBCHAT_MUTES = ['30m' => 1800, '1h' => 3600, '6h' => 21600, '1d' => 86400, '3d' => 259200, '7d' => 604800, '30d' => 2592000, 'forever' => 0];
const WEBCHAT_FLOOD_MUTE = 600;
const WEBCHAT_FLOOD_STRIKES = 6;
const WEBCHAT_KEEP_DAYS = 14;
// [default, smallest, largest]: the pause between two lines of a player (seconds), the lines of a player in a
// minute, the lines of the whole server in a minute
const WEBCHAT_LIMITS = ['gap' => [5, 2, 120], 'minute' => [4, 1, 20], 'server_minute' => [20, 1, 120]];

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

// 7.5.3: the moderation of the chat (the columns chat_* of zs_web_members and the table of the lines, tools/community.sql)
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

// a line said in the game, kept for the moderation (two weeks; the old ones go now and then)
function webchat_log(int $sid, string $owner, string $name, string $text): void
{
    try {
        q('INSERT INTO zs_web_chat_lines (server_id, owner, name, text, at) VALUES (?, UNHEX(?), ?, ?, ?)',
            [$sid, $owner, mb_substr($name, 0, 64), mb_substr($text, 0, 255), time()]);
        if (random_int(1, 50) === 1) q('DELETE FROM zs_web_chat_lines WHERE at<? LIMIT 2000', [time() - WEBCHAT_KEEP_DAYS * 86400]);
    } catch (Throwable $e) {
        error_log('ZitroStats website: chat lines: ' . $e->getMessage());
    }
}

// 7.7.0 (audit WWW-07): the first time a line is too old for the moderation (WEBCHAT_KEEP_DAYS) ...
function webchat_keep_from(): int
{
    return time() - WEBCHAT_KEEP_DAYS * 86400;
}

// ... and the lines older than that go also while nobody writes from the website or the chat is off (lib/community.php
// community_gc, once an hour)
function webchat_gc(): void
{
    if (!has_table('zs_web_chat_lines')) return;
    for ($i = 0; $i < 10 && q('DELETE FROM zs_web_chat_lines WHERE at<? LIMIT 5000', [webchat_keep_from()])->rowCount() === 5000; $i++);
}

// The writing under the chat of the live map: a form for a signed-in player, the way to sign in for a guest, the mute
// of a muted member.
function webchat_form(int $sid): string
{
    if (!webchat_ready($sid)) return '';
    $name = webchat_name($sid);
    if ($name === null) {
        return '<p class="webchat-signin">' . site_icon('signin') . '<a href="' . h(player_signin_url()) . '">' . h(t('webchat_signin')) . '</a></p>';
    }
    if (($muted = webchat_muted()) !== null) {
        return '<p class="webchat-muted" role="status">' . site_icon('ban') . '<span>' . h(webchat_mute_text($muted)) . '</span></p>';
    }
    return '<form class="webchat-form" method="post" action="' . h(url(['s' => $sid, 'p' => 'webchat'])) . '" data-webchat'
        . ' data-error="' . h(t('failed')) . '">' . csrf_field()
        . '<label class="sr-only" for="webchat-text-' . $sid . '">' . h(t('webchat_label')) . '</label>'
        . '<div class="webchat-row"><input id="webchat-text-' . $sid . '" name="text" maxlength="' . WEBCHAT_MAX . '" required autocomplete="off"'
        . ' enterkeyhint="send" placeholder="' . h(t('webchat_placeholder', $name)) . '">'
        . '<button class="primary" type="submit" aria-label="' . h(t('webchat_send')) . '" title="' . h(t('webchat_send')) . '">'
        . site_icon('send') . '</button></div><small class="webchat-status" role="status"></small></form>';
}

// The flood guard of $sid for the player $key: null when the line may go (and then it is counted), else the
// seconds to wait, -1 for the same line again, -2 for a player who kept writing into the refusals (7.5.3: muted for
// a while by webchat_post). One file a server under a lock; a minute of history is kept.
function webchat_admit(int $sid, string $key, string $text): ?int
{
    $limits = webchat_settings();
    $path = site_state_path('webchat-' . $sid . '.json');
    $lock = fopen($path . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) return 5;
    try {
        $now = time();
        $state = read_json_file($path, [], 4);
        $lines = array_values(array_filter(is_array($state['lines'] ?? null) ? $state['lines'] : [],
            static fn($l): bool => is_array($l) && is_int($l['t'] ?? null) && $l['t'] > $now - 60 && is_string($l['k'] ?? null)));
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
        elseif (count($lines) >= $limits['server_minute']) {
            $wait = max(1, 60 - ($now - $lines[count($lines) - $limits['server_minute']]['t']));
            $own = false;
        } elseif ($previous !== null && ($previous['h'] ?? '') === $said && $now - (int) ($previous['t'] ?? 0) < 120) $wait = -1;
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
        $lines[] = ['k' => $who, 't' => $now];
        $kept[$who] = ['h' => $said, 't' => $now];
        write_site_file('webchat-' . $sid . '.json', json_encode(['lines' => $lines, 'said' => $kept, 'strikes' => $strikes], JSON_THROW_ON_ERROR));
        return null;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// POST p=webchat: one line for the game, as JSON (assets/app.js) or a form without the script (back to the page)
function webchat_post(int $sid): array
{
    if (!webchat_ready($sid)) return [404, t('webchat_off')];
    if (!csrf_ok()) return [403, t('failed')];
    $user = player_current();
    $name = webchat_name($sid);
    if ($user === null || $name === null) return [401, t('webchat_signin')];
    // 7.5.3: a muted member writes nothing; the member's row is made with the first line, so the moderation can mute it
    $member = null;
    if (webchat_moderated() && ($viewer = community_viewer()) !== null) {
        $member = community_atomic(static fn() => community_lock_member($viewer));
        if ((int) ($member['chat_until'] ?? 0) > time()) return [403, webchat_mute_text($member)];
    }
    $text = webchat_clean(post_str('text', 2000), WEBCHAT_MAX);
    // a line of the game that starts with / or ! is a command: from the website it is only text
    $text = ltrim($text, '/!^ ');
    if (mb_strlen($text) < 1) return [422, t('webchat_empty')];
    if (!client_rate_ok('webchat', 30, 60)) return [429, t('rate_limited')];
    $wait = webchat_admit($sid, $user['key'], $text);
    if ($wait === -2) {
        if ($member !== null) {
            webchat_flood_mute($member);
            return [429, t('chat_flood_muted', intdiv(WEBCHAT_FLOOD_MUTE, 60))];
        }
        $wait = 60;
    }
    if ($wait === -1) return [429, t('webchat_repeat')];
    if ($wait !== null) return [429, t('webchat_wait', $wait)];
    rotation_queue(rotation_dir($sid), ['action' => 'say', 'name' => $name, 'text' => $text, 'at' => time()]);
    if ($member !== null) webchat_log($sid, (string) $member['owner_hex'], $name, $text);
    // 7.7.0 (audit WWW-08): the line is handed to the exchange of the game host, nothing more is known here (its worker
    // drops a line the game did not take within a minute, or when many wait): said as that, no promise of the game
    return [200, t('webchat_queued')];
}
