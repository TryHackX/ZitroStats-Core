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

// The writing under the chat of the live map: a form for a signed-in player, the way to sign in for a guest.
function webchat_form(int $sid): string
{
    if (!webchat_ready($sid)) return '';
    $name = webchat_name($sid);
    if ($name === null) {
        return '<p class="webchat-signin">' . site_icon('signin') . '<a href="' . h(player_signin_url()) . '">' . h(t('webchat_signin')) . '</a></p>';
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
// seconds to wait. One file a server under a lock; a minute of history is kept.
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
        if ($last !== null && $now - $last['t'] < $limits['gap']) return $limits['gap'] - ($now - $last['t']);
        if (count($mine) >= $limits['minute']) return max(1, 60 - ($now - $mine[count($mine) - $limits['minute']]['t']));
        if (count($lines) >= $limits['server_minute']) return max(1, 60 - ($now - $lines[count($lines) - $limits['server_minute']]['t']));
        $said = hash('sha256', mb_strtolower($text, 'UTF-8'));
        $previous = is_array($state['said'][$who] ?? null) ? $state['said'][$who] : null;
        if ($previous !== null && ($previous['h'] ?? '') === $said && $now - (int) ($previous['t'] ?? 0) < 120) return -1;
        $lines[] = ['k' => $who, 't' => $now];
        $kept = [];
        foreach ((is_array($state['said'] ?? null) ? $state['said'] : []) as $k => $s) {
            if (is_array($s) && (int) ($s['t'] ?? 0) > $now - 120) $kept[$k] = $s;
        }
        $kept[$who] = ['h' => $said, 't' => $now];
        write_site_file('webchat-' . $sid . '.json', json_encode(['lines' => $lines, 'said' => $kept], JSON_THROW_ON_ERROR));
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
    $text = webchat_clean(post_str('text', 2000), WEBCHAT_MAX);
    // a line of the game that starts with / or ! is a command: from the website it is only text
    $text = ltrim($text, '/!^ ');
    if (mb_strlen($text) < 1) return [422, t('webchat_empty')];
    if (!client_rate_ok('webchat', 30, 60)) return [429, t('rate_limited')];
    $wait = webchat_admit($sid, $user['key'], $text);
    if ($wait === -1) return [429, t('webchat_repeat')];
    if ($wait !== null) return [429, t('webchat_wait', $wait)];
    rotation_queue(rotation_dir($sid), ['action' => 'say', 'name' => $name, 'text' => $text, 'at' => time()]);
    return [200, t('webchat_sent')];
}
