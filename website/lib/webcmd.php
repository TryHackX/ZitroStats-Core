<?php
declare(strict_types=1);

// The commands of the game typed in the chat of the website: !top, /stats Major. The game server runs them as its console
// does and the website shows the answer in the colours and columns of the game (assets/chat.js: in the chat when it is wide
// enough, else in a window). As in the game "!" is for everybody - the line and its answer stand in the chat of the website
// for WEBCMD_SHOWN - and "/" only for the one who typed it, like every command of an admin.
//
// The way: a file in <rotation_dirs>/commands, tools/map_rotation.py (Commands) hands it to the script of the game that has
// the command and brings the answer back; webcmd-zs.json and webcmd-af.json beside it are the lists of the commands the
// scripts have ([MySQL] WebCommands of ZitroStats: 0 none, 1 those of the players, 2 also those of the admins). Passwords
// never go this way: the browser and this file refuse the commands of the account.

// where a list comes from: ZitroStats, AntiFake; a name both have goes to the first
const WEBCMD_SCRIPTS = ['zs', 'af'];
// the kinds of the commands: a player's, its answer may be shown to everybody; a player's for the one who asks; an admin's;
// one of Soldat's own for an admin; only in the game; an admin's that only the panel or the console has
const WEBCMD_KINDS = ['p', 'q', 'a', 's', 'g', 'x'];
// the commands of the accounts, by every name of theirs: what follows them may be a password
const WEBCMD_SECRET = ['register', 'login', 'logout', 'changepass', 'setemail', 'verifyemail', 'forgotpass', 'resetpass', 'removemypass',
    'account', 'stolen', 'zs_setpass', 'yes'];
const WEBCMD_TEXT = 200;
// how long a line of a public command stays in the chat, and its answer in the database (seconds)
const WEBCMD_SHOWN = 3600;
const WEBCMD_KEEP = 86400;
// the pause between two commands of a person (seconds), the commands of a person and those for everybody in a minute, and the
// commands of the whole server in a minute
const WEBCMD_LIMITS = ['gap' => 1, 'minute' => 40, 'public' => 5, 'server' => 120];
// the first request waits this long for the answer (seconds): most of them come within half a second
const WEBCMD_FIRST = 0.6;
const WEBCMD_LINES = 160;
// what a command shows of the account it names (PROFILE_PARTS): by its name, else by its topic
const WEBCMD_SHOWS = ['stats' => ['stats', 'climb'], 'otherstats' => ['stats'], 'spree' => ['stats'], 'rambo' => ['weapons'], 'climb' => ['climb'],
    'pb' => ['climb'], 'mytimes' => ['climb'], 'session' => ['activity'], 'status' => ['activity'], 'achievements' => ['achievements'], 'achlist' => ['achievements'],
    'wep' => ['weapons'], 'allweapons' => ['weapons'], 'allweaponsby' => ['weapons']];
const WEBCMD_TOPIC_SHOWS = ['rival' => ['weapons', 'maps']];

// The commands of $sid as its scripts list them: ['zs' => ['level' => 1|2, 'commands' => [['n' => names, 'u' => usage, 'w' => what it
// does, 't' => topic, 'k' => kind, 's' => the set of words of its m, flag or sort], ...], 'sets' => [name => words], 'paging' => a request may
// name a page], ...]; [] while the game offers none
function webcmd_lists(int $sid): array
{
    static $memo = [];
    if (isset($memo[$sid])) return $memo[$sid];
    $out = [];
    $dir = rotation_dir($sid);
    foreach ($dir === null ? [] : WEBCMD_SCRIPTS as $script) {
        $raw = is_file($dir . '/webcmd-' . $script . '.json') ? @file_get_contents($dir . '/webcmd-' . $script . '.json', false, null, 0, 524288) : false;
        $list = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($list) || ($list['script'] ?? '') !== $script || !is_array($list['commands'] ?? null)) continue;
        $rows = [];
        foreach ($list['commands'] as $c) {
            if (!is_array($c) || !is_array($c['n'] ?? null) || !in_array($c['k'] ?? '', WEBCMD_KINDS, true)) continue;
            $names = array_values(array_filter($c['n'], static fn($n): bool => is_string($n) && preg_match('/^[a-z0-9_-]{1,40}$/D', $n) === 1));
            if (!$names || !is_string($c['u'] ?? null) || !is_string($c['w'] ?? null)) continue;
            $rows[] = ['n' => $names, 'u' => mb_substr($c['u'], 0, 120), 'w' => mb_substr($c['w'], 0, 200), 't' => is_string($c['t'] ?? null) ? $c['t'] : '', 'k' => $c['k'],
                's' => is_string($c['s'] ?? null) ? $c['s'] : ''];
        }
        $sets = [];
        foreach (is_array($list['sets'] ?? null) ? $list['sets'] : [] as $name => $words) {
            if (is_array($words)) $sets[$name] = array_values(array_filter(array_slice($words, 0, 400), static fn($w): bool => is_string($w) && preg_match('/^[\x21-\x7e]{1,40}$/D', $w) === 1));
        }
        if ($rows) $out[$script] = ['level' => ($list['level'] ?? 1) === 2 ? 2 : 1, 'commands' => $rows, 'sets' => $sets, 'paging' => ($list['paging'] ?? false) === true];
    }
    return $memo[$sid] = $out;
}

// commands can be typed in the chat of $sid: the chat of the website is on, and the game of this server takes them
function webcmd_ready(int $sid): bool
{
    return webchat_ready($sid) && webcmd_lists($sid) !== [];
}

// The commands of the admins the visitor may run where the game takes them: null = every one (an admin of the panel), else those of
// the role of a moderator or of an admin by SteamID (lib/staff.php)
function webcmd_allowed(): ?array
{
    if (is_admin()) return null;
    $role = staff_role();
    return $role === null ? [] : staff_names($role);
}

// the visitor may run commands of the admins there
function webcmd_admins(int $sid): bool
{
    foreach (webcmd_lists($sid) as $list) if ($list['level'] === 2) return webcmd_allowed() !== [];
    return false;
}

// a command of the admins ($row of webcmd_lists) the visitor may run
function webcmd_may(array $row): bool
{
    $names = webcmd_allowed();
    return $names === null || in_array($row['n'][0], $names, true);
}

// "!top 2" as ['!', 'top', '2']; null for a text that is no command. The website's chat takes no text that looks like one
// (webchat_post), so a password typed after /login never becomes a line of the chat
function webcmd_parse(string $text): ?array
{
    return preg_match('~^\s*([!/])[!/\s]*([\pL\pN_#-]+)\s*(.*)$~us', $text, $m) ? [$m[1], strtolower($m[2]), trim($m[3])] : null;
}

// [the script, its row] of the command $name, null when no script here has it. An admin's command goes before a player's of
// the same name when it was typed as one (/bal evens the teams out, !bal shows them), and an admin may run those of the players
function webcmd_find(int $sid, string $name, bool $admin): ?array
{
    $other = null;
    foreach (webcmd_lists($sid) as $script => $list) {
        foreach ($list['commands'] as $row) {
            if (!in_array($name, $row['n'], true)) continue;
            if (in_array($row['k'], ['a', 's', 'x'], true) === $admin) return [$script, $row];
            $other ??= [$script, $row];
        }
    }
    return $other;
}

// Who asks: the key the game knows them by (their page of a list), the name for its log, their accounts on this server, the
// owner of their lines in the chat. An admin of the panel needs no account of the game; a moderator acts with their own
// ("Name (mod)"). null for a guest
function webcmd_person(int $sid, bool $admin): ?array
{
    $user = player_current();
    $mine = [];
    foreach ($user['profiles'] ?? [] as $p) if ((int) ($p['server_id'] ?? 0) === $sid) $mine[] = (int) $p['profile_id'];
    if ($user !== null && (!$admin || !is_admin())) {
        $owner = community_owner($user['key']);
        return ['key' => substr($owner, 0, 32), 'name' => webchat_name($sid) . ($admin ? (staff_role() === 'admin' ? ' (admin)' : ' (mod)') : ''), 'mine' => $mine, 'owner' => $owner];
    }
    if (!is_admin()) return null;
    return ['key' => substr(community_owner("command\0" . admin_name()), 0, 32), 'name' => webchat_clean(admin_name(), 40), 'mine' => $mine, 'owner' => null];
}

// The seconds the person $key has to wait before the next command, 0 = it may go (and is counted). $page: the next page of a
// list, which needs no pause
function webcmd_wait(int $sid, string $key, bool $public, bool $page = false): int
{
    $name = 'webcmd-' . $sid . '.json';
    $lock = fopen(site_state_path($name) . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) return 2;
    try {
        $now = microtime(true);
        $all = array_values(array_filter(read_json_file(site_state_path($name), [], 3), static fn($c): bool => is_array($c) && is_numeric($c[0] ?? null)
            && $c[0] > $now - 60 && $c[0] <= $now && is_string($c[1] ?? null)));
        $mine = array_values(array_filter($all, static fn(array $c): bool => $c[1] === $key));
        $shown = array_values(array_filter($mine, static fn(array $c): bool => ($c[2] ?? 0) === 1));
        $free = static fn(array $list, int $most): int => count($list) < $most ? 0 : max(1, (int) ceil(60 - ($now - $list[count($list) - $most][0])));
        $last = $mine ? end($mine)[0] : 0;
        $wait = max(!$page && $now - $last < WEBCMD_LIMITS['gap'] ? 1 : 0, $free($mine, WEBCMD_LIMITS['minute']), $public ? $free($shown, WEBCMD_LIMITS['public']) : 0,
            $free($all, WEBCMD_LIMITS['server']));
        if ($wait > 0) return $wait;
        $all[] = [round($now, 3), $key, $public ? 1 : 0];
        write_site_file($name, json_encode($all, JSON_THROW_ON_ERROR));
        return 0;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// POST p=webcmd: text, as (player|admin), page (of the list it shows), line (instead of the text: the public command of that line of
// the chat, for its reader alone). [the HTTP code, the answer for the script: message, or answer, or job (ask again)]
function webcmd_post(int $sid): array
{
    if (!webcmd_ready($sid)) return [404, ['message' => t('cmd_off')]];
    if (!csrf_ok()) return [403, ['message' => t('failed')]];
    $admin = post_str('as', 8) === 'admin';
    if ($admin && !webcmd_admins($sid)) return [403, ['message' => t('cmd_admin')]];
    $who = webcmd_person($sid, $admin);
    if ($who === null) return [401, ['message' => t('webchat_signin')]];
    if (!$admin && ($muted = webchat_muted()) !== null) return [403, ['message' => webchat_mute_text($muted)]];
    $text = webchat_clean(post_str('text', 2000), WEBCMD_TEXT);
    $page = max(0, min(99999, (int) post_str('page', 6)));
    // another page of what somebody showed to everybody: "!rivals" is still about them
    $about = $who['mine'][0] ?? 0;
    if (($line = (int) post_str('line', 12)) > 0) {
        $asked = webcmd_shared_command($sid, $line);
        if ($asked === null) return [404, ['message' => t('cmd_gone')]];
        [$text, $about] = $asked;
        $admin = false;
    }
    $parts = webcmd_parse($text);
    if ($parts === null) return [422, ['message' => t('cmd_empty')]];
    [$sign, $name, $rest] = $parts;
    if (in_array($name, WEBCMD_SECRET, true)) return [422, ['message' => t('cmd_secret')]];
    $found = webcmd_find($sid, $name, $admin);
    if ($found === null) return [404, ['message' => t('cmd_unknown', $sign . $name), 'state' => 'unknown']];
    [$script, $row] = $found;
    if ($row['k'] === 'g') return [422, ['message' => t('cmd_game', $sign . $name)]];
    $theirs = in_array($row['k'], ['a', 's', 'x'], true);
    if ($theirs && !($admin && webcmd_may($row))) return [403, ['message' => t('cmd_admin')]];
    // a moderator is an admin of the game for these commands alone
    $admin = $admin && ($theirs || is_admin());
    if ($row['k'] === 'x') return [422, ['message' => t('cmd_panel')]];
    if (!client_rate_ok('webcmd', 60, 60)) return [429, ['message' => t('rate_limited')]];
    // "!" is for everybody: a line of the chat, so it needs the member the moderation can mute
    $public = $sign === '!' && !$admin && $row['k'] === 'p' && $who['owner'] !== null && webcmd_public_ready();
    if ($public && ($viewer = community_viewer()) !== null) {
        $member = community_atomic(static fn() => community_lock_member($viewer));
        if ((int) ($member['chat_until'] ?? 0) > time()) return [403, ['message' => webchat_mute_text($member)]];
    }
    $wait = webcmd_wait($sid, $who['key'], $public, $row['t'] === 'page' || $page > 0);
    if ($wait > 0) return [429, ['message' => t('webchat_wait', $wait)]];
    $text = $sign . $name . ($rest === '' ? '' : ' ' . $rest);
    $id = bin2hex(random_bytes(16));
    $dir = rotation_dir($sid);
    if ($dir === null || !is_dir($dir . '/commands')) return [503, ['message' => t('cmd_none')]];
    rotation_write($dir . '/commands/' . $id . '.json', ['to' => $script, 'text' => $text, 'name' => $who['name'], 'key' => $who['key'], 'viewer' => $about, 'page' => $page,
        'admin' => $admin, 'mod' => $admin && staff_role() !== 'admin', 'ctx' => ['by' => $who['key'], 'to' => $script, 'text' => $text, 'public' => $public, 'admin' => $admin, 'name' => $row['n'][0], 'topic' => $row['t']]]);
    if ($theirs && !is_admin()) community_log(community_actor(), 'command', null, $sid, '', '', $text);
    // the other requests of this visitor do not wait for this one
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $until = microtime(true) + WEBCMD_FIRST;
    do {
        usleep(50000);
        if (($answer = webcmd_take($sid, $id, $who)) !== null) return [200, ['answer' => $answer]];
    } while (microtime(true) < $until);
    return [200, ['job' => $id]];
}

// GET p=webcmd&job=: the answer when it has come, else ['wait' => true]
function webcmd_poll(int $sid, string $id, bool $admin): array
{
    $who = webcmd_person($sid, $admin);
    if ($who === null || !preg_match('/^[a-f0-9]{32}$/D', $id)) return [403, ['message' => t('failed')]];
    $answer = webcmd_take($sid, $id, $who);
    return [200, $answer === null ? ['wait' => true] : ['answer' => $answer]];
}

// the answer the worker brought back for $who, taken away; null while there is none for them
function webcmd_take(int $sid, string $id, array $who): ?array
{
    $dir = rotation_dir($sid);
    $path = $dir . '/commands/' . $id . '.out';
    clearstatcache(true, $path);
    if ($dir === null || !is_file($path)) return null;
    $got = json_decode((string) file_get_contents($path, false, null, 0, 1048576), true);
    $ctx = is_array($got) && is_array($got['ctx'] ?? null) ? $got['ctx'] : [];
    // somebody else's answer stays where it is
    if (!hash_equals($who['key'], (string) ($ctx['by'] ?? ''))) return null;
    @unlink($path);
    return webcmd_answer($sid, $got, $ctx, $who);
}

// What the browser gets of an answer of the game: state (ok, or what kept the game from it, with the words for it), the
// command, the script that answered (each has its own pages), its page, the lines; line: the id of the line of the chat
// everybody can open it from
function webcmd_answer(int $sid, array $got, array $ctx, array $who): array
{
    $text = (string) ($ctx['text'] ?? '');
    $admin = ($ctx['admin'] ?? false) === true;
    $words = ['off' => t('cmd_off'), 'admin' => t('cmd_admin'), 'game' => t('cmd_game', strtok($text, ' ')), 'account' => t('cmd_secret'), 'panel' => t('cmd_panel'),
        'unknown' => t('cmd_unknown', (string) strtok($text, ' ')), 'none' => t('cmd_none'), 'timeout' => t('cmd_timeout')];
    $state = is_string($got['state'] ?? null) ? $got['state'] : 'failed';
    $out = ['state' => $state, 'text' => $text, 'admin' => $admin, 'to' => ($ctx['to'] ?? '') === 'af' ? 'af' : 'zs', 't' => time()];
    if ($state !== 'ok') return ['message' => $words[$state] ?? t('cmd_failed')] + $out;
    $lines = webcmd_lines($got['lines'] ?? null);
    $named = array_values(array_filter(is_array($got['who'] ?? null) ? $got['who'] : [], 'is_int'));
    // what a player hides on the website is not shown here either, but to them and to the moderation
    if (!$admin && !community_can_moderate() && webcmd_hidden($sid, array_diff($named, $who['mine']), (string) ($ctx['name'] ?? ''), (string) ($ctx['topic'] ?? '')))
        return ['state' => 'hidden', 'message' => t('cmd_hidden')] + $out;
    $out += ['page' => is_int($got['page'] ?? null) ? $got['page'] : 0, 'pages' => is_int($got['pages'] ?? null) ? $got['pages'] : 0, 'cut' => ($got['cut'] ?? false) === true,
        'lines' => $lines];
    if (($ctx['public'] ?? false) === true && $lines && $who['owner'] !== null) {
        $line = webcmd_publish($sid, $who, $text, $out);
        if ($line !== null) $out['line'] = $line;
    }
    return $out;
}

// [[colour as six hex digits, text], ...] of an answer, checked
function webcmd_lines($lines): array
{
    $out = [];
    foreach (is_array($lines) ? array_slice($lines, 0, WEBCMD_LINES) : [] as $l) {
        if (!is_array($l) || !is_string($l[1] ?? null)) continue;
        $out[] = [is_string($l[0] ?? null) && preg_match('/^[0-9a-f]{6}$/D', $l[0]) ? $l[0] : 'ffffff', rtrim(mb_substr((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $l[1]), 0, 260))];
    }
    return $out;
}

// one of the accounts $ids hides on the website what the command shows of them
function webcmd_hidden(int $sid, array $ids, string $name, string $topic): bool
{
    $shows = WEBCMD_SHOWS[$name] ?? WEBCMD_TOPIC_SHOWS[$topic] ?? [];
    if (!$ids || !$shows) return false;
    foreach (community_hidden_batch($sid, $ids) as $parts) foreach ($shows as $part) if (isset($parts[$part])) return true;
    return false;
}

// the lines of the public commands have their place in the database (tools/community.sql: zs_web_chat_lines.answer)
function webcmd_public_ready(): bool
{
    static $on = null;
    return $on ??= webchat_web_ready() && has_column('zs_web_chat_lines', 'answer');
}

// a public command goes into the chat of the website with its answer; the id of its line
function webcmd_publish(int $sid, array $who, string $text, array $answer): ?int
{
    if (!webcmd_public_ready()) return null;
    try {
        q('INSERT INTO zs_web_chat_lines (server_id, owner, name, text, at, game, answer) VALUES (?, UNHEX(?), ?, ?, ?, 0, ?)', [$sid, $who['owner'], mb_substr($who['name'], 0, 64),
            $text, time(), json_encode(array_intersect_key($answer, ['page' => 1, 'pages' => 1, 'cut' => 1, 'lines' => 1]) + ['viewer' => $who['mine'][0] ?? 0],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        $id = (int) db()->lastInsertId();
        webchat_recent_forget($sid);
        return $id > 0 ? $id : null;
    } catch (Throwable $e) {
        error_log('ZitroStats website: public command: ' . $e->getMessage());
        return null;
    }
}

// the line of a public command in the chat with its answer ('data'); null once it is gone
function webcmd_shared_line(int $sid, int $line): ?array
{
    if ($line < 1 || !webchat_settings()['on'] || !webcmd_public_ready()) return null;
    $r = row('SELECT name, text, at, answer FROM zs_web_chat_lines WHERE id=? AND server_id=? AND game=0 AND answer IS NOT NULL AND at>=?', [$line, $sid, time() - WEBCMD_SHOWN]);
    $data = $r ? json_decode((string) $r['answer'], true) : null;
    return is_array($data) ? ['data' => $data] + $r : null;
}

// the answer of a public command by the id of its line in the chat, for everybody who reads the chat; null once it is gone
function webcmd_shared(int $sid, int $line): ?array
{
    $r = webcmd_shared_line($sid, $line);
    if ($r === null) return null;
    $a = $r['data'];
    // only ZitroStats answers for everybody
    return ['state' => 'ok', 'text' => (string) $r['text'], 'name' => (string) $r['name'], 'admin' => false, 'to' => 'zs', 't' => (int) $r['at'], 'line' => $line,
        'page' => (int) ($a['page'] ?? 0), 'pages' => (int) ($a['pages'] ?? 0), 'cut' => ($a['cut'] ?? false) === true, 'lines' => webcmd_lines($a['lines'] ?? null)];
}

// the public command of a line of the chat as its reader asks it for themselves, and the account of the one it is about
function webcmd_shared_command(int $sid, int $line): ?array
{
    $r = webcmd_shared_line($sid, $line);
    return $r === null ? null : ['/' . substr((string) $r['text'], 1), (int) ($r['data']['viewer'] ?? 0)];
}

// the lines of the public commands go a day later (lib/webchat.php webchat_gc)
function webcmd_gc(): void
{
    if (webcmd_public_ready()) q('DELETE FROM zs_web_chat_lines WHERE answer IS NOT NULL AND at<? LIMIT 5000', [time() - WEBCMD_KEEP]);
}

// The commands for the hints over the field (assets/chat.js), in the language of the page and, for a visitor, without those
// of the admins: 'commands' [['n' => names, 'u' => '<metric> [page]', 'w' => what it does, 'k' => kind, 'a' => its arguments
// (webcmd_slots), 'af' => 1 for one of AntiFake], ...] and 'sets', the sets of words the arguments name
function webcmd_offer(int $sid): array
{
    $admins = webcmd_admins($sid);
    $sets = webcmd_sets($sid);
    $out = $seen = $used = [];
    foreach (webcmd_lists($sid) as $script => $list) {
        foreach ($list['commands'] as $c) {
            $admin = in_array($c['k'], ['a', 's', 'x'], true);
            if (($admin && (!$admins || $list['level'] < 2 || !webcmd_may($c))) || isset($seen[$c['n'][0] . ($admin ? '/' : '!')])) continue;
            $seen[$c['n'][0] . ($admin ? '/' : '!')] = true;
            $row = ['n' => $c['n'], 'u' => webcmd_usage($c['u']), 'w' => webcmd_words($c['w']), 'k' => $c['k']] + ($script === 'af' ? ['af' => 1] : []);
            // what cannot be typed here needs no words
            if (!in_array($c['k'], ['g', 'x'], true) && ($slots = webcmd_slots($c, $script))) $row['a'] = $slots;
            foreach ($row['a'] ?? [] as $slot) foreach ($slot['s'] ?? [] as $name) $used[$name] = true;
            if ($script === 'af') $sets['af.command'][] = $c['n'][0];
            $out[] = $row;
        }
    }
    if (isset($sets['af.command'])) $sets['af.command'] = array_values(array_unique($sets['af.command']));
    return ['commands' => $out, 'sets' => array_intersect_key($sets, $used)];
}

// the arguments of a usage of the game with their names written out: "!topby m* [pg]" gives "<metric> [page]". AntiFake
// writes its own out already
function webcmd_usage(string $usage): string
{
    $at = strpos($usage, ' ');
    if ($at === false) return '';
    $whole = trim(substr($usage, $at));
    if (isset(webcmd_af_arguments()[$whole])) return lang() === 'pl' ? webcmd_af_arguments()[$whole] : $whole;
    $names = webcmd_arguments();
    $one = static fn(string $word): string => $names[$word] ?? $word;
    $out = [];
    foreach (preg_split('/\s+(?![^\[]*\])/', $whole) ?: [] as $arg) {
        if (preg_match('/^\[(.*)\]$/D', $arg, $m)) {
            $out[] = '[' . (isset($names[$m[1]]) ? $names[$m[1]] : preg_replace_callback('/[^|\s]+/', static fn(array $w): string => $one($w[0]), $m[1])) . ']';
        } else {
            $word = rtrim($arg, '*');
            $out[] = '<' . $one($word) . '>';
        }
    }
    return implode(' ', $out);
}

// The address of the hints: another one after a change of the list, so the browser keeps the one it has
function webcmd_offer_url(int $sid): string
{
    $dir = rotation_dir($sid);
    $at = 0;
    foreach (WEBCMD_SCRIPTS as $script) if ($dir !== null && is_file($dir . '/webcmd-' . $script . '.json')) $at = max($at, (int) filemtime($dir . '/webcmd-' . $script . '.json'));
    $who = webcmd_admins($sid) ? implode(',', webcmd_allowed() ?? ['*']) : '';
    return url(['s' => $sid, 'p' => 'webcmd', 'list' => $who === '' ? 1 : 2, 'lang' => null, 'v' => substr(sha1(ZS_WEB_VERSION . $at . lang() . $who), 0, 10)]);
}

// What the field of the chat needs for the commands (assets/chat.js), as attributes of its form; '' where there are none
function webcmd_attributes(int $sid): string
{
    if (!webcmd_ready($sid)) return '';
    $who = webcmd_person($sid, player_current() === null);
    if ($who === null) return '';
    return ' data-cmds="' . h(url(['s' => $sid, 'p' => 'webcmd'])) . '" data-cmd-sid="' . $sid . '" data-cmd-list="' . h(webcmd_offer_url($sid)) . '" data-cmd-who="' . h($who['key']) . '"'
        . ' data-cmd-secret="' . h(implode(' ', WEBCMD_SECRET)) . '" data-cmd-server="' . h((string) (registered_servers()[$sid]['name'] ?? '')) . '"'
        . ' data-cmd-pages="' . h(implode(' ', array_keys(array_filter(webcmd_lists($sid), static fn(array $list): bool => $list['paging'])))) . '"'
        . (webcmd_admins($sid) ? ' data-cmd-admin="' . (staff_role() === 'admin' ? '1' : 'mod') . '"' : '') . (player_current() === null || !webcmd_public_ready() ? ' data-cmd-private="1"' : '');
}

// what assets/chat.js says
function webcmd_texts(): array
{
    $words = ['ask' => []];
    foreach (['everybody', 'only_you', 'as', 'as_player', 'as_admin', 'as_hint', 'send', 'asking', 'ready', 'timeout', 'failed', 'secret', 'game', 'panel', 'empty', 'list', 'none_like',
        'keys', 'keys_words', 'popular', 'others', 'in_game', 'in_panel', 'answer', 'open', 'whole', 'close', 'copy', 'copied', 'forget', 'page', 'page_word', 'page_of', 'page_number',
        'first', 'prev', 'next', 'last', 'seen_all', 'seen_you', 'next_command', 'placeholder', 'run_too', 'cut', 'gone', 'ask_title'] as $k) $words[$k] = t('cmd_' . $k);
    foreach (['map', 'nextmap', 'restart', 'kick', 'ban', 'mix', 'bal', 'randomizemaplist'] as $k) $words['ask'][$k] = t('cmd_ask_' . $k);
    return $words;
}

// the button before the field that opens the list of the commands
function webcmd_button(int $sid): string
{
    return webcmd_ready($sid) ? '<button type="button" class="cmd-start" aria-label="' . h(t('cmd_list')) . '" title="' . h(t('cmd_list')) . '" hidden>' . site_icon('command') . '</button>' : '';
}

// The field of an admin of the panel without an account of the game: only for commands
function webcmd_form(int $sid, string $attributes): string
{
    $id = 'webchat-text-' . $sid;
    return '<form class="webchat-form only-commands" method="post" action="' . h(url(['s' => $sid, 'p' => 'webcmd'])) . '"' . $attributes . '>' . csrf_field()
        . '<label class="sr-only" for="' . $id . '">' . h(t('cmd_next_command')) . '</label><div class="webchat-row">' . webcmd_button($sid) . '<input id="' . $id . '" name="text" maxlength="'
        . WEBCMD_TEXT . '" required autocomplete="off" enterkeyhint="send" placeholder="' . h(t('cmd_placeholder')) . '"><button class="primary" type="submit" aria-label="' . h(t('cmd_send'))
        . '" title="' . h(t('cmd_send')) . '">' . site_icon('send') . '</button></div><small class="webchat-status" role="status"></small></form>';
}

// the lines of an answer for a browser without the script (pages/webcmd.php)
function webcmd_lines_html(array $lines): string
{
    $html = '';
    foreach ($lines as [$colour, $text]) $html .= '<li data-c="' . h($colour) . '">' . ($text === '' ? '&nbsp;' : h($text)) . '</li>';
    return '<ol class="cmd-lines">' . $html . '</ol>';
}
