<?php
declare(strict_types=1);

// 7.8.0: the notifications of what happens to a member's things: a rating of its map, run, list or play, its map or
// list among the favourites, its map put on a public list, its package removed, its maps in and out of the rotation,
// and the new maps of a server for the members who asked for them. The notification of a rating or a favourite never names
// who gave it (whether that person's profile shows it is that person's choice); a repeated one counts on the unread
// notification (lib/requests.php notify_count).
// A member's own action never notifies the member. The types and the choices: lib/notify_prefs.php.

// the most names a notification of the rotation lists (the rest is a number)
const NOTIFY_ROT_NAMES = 12;

// the count at the start of a notification's detail ("3|...": 3), 0 for a new one
function notify_bump(string $old): int
{
    return $old === '' ? 1 : max(1, (int) strtok($old, '|')) + 1;
}

// What was counted is taken back (a heart, a rating of $made): the unread notification that counted it counts one less.
// One that counted a single thing goes, unless it is of another time: then it tells of another member
function notify_uncount(array $owners, string $kind, int $sid, string $target, int $made): void
{
    if (!notifications_ready()) return;
    foreach ($owners as $owner) {
        $r = row('SELECT id, created, detail FROM zs_web_notifications WHERE owner=UNHEX(?) AND seen=0 AND kind=? AND server_id=? AND target=? ORDER BY id DESC LIMIT 1',
            [$owner, $kind, $sid, mb_substr($target, 0, 200)]);
        if ($r === null) continue;
        [$n, $rest] = array_pad(explode('|', (string) $r['detail'], 2), 2, '');
        if ((int) $n > 1) q('UPDATE zs_web_notifications SET detail=? WHERE id=? AND seen=0', [((int) $n - 1) . '|' . $rest, (int) $r['id']]);
        // the row and its notification are written one after the other, a moment apart
        elseif ($made >= (int) $r['created'] - 5) q('DELETE FROM zs_web_notifications WHERE id=? AND seen=0', [(int) $r['id']]);
    }
}

// a part of a detail without the separator
function notify_part(string $s, int $max = 120): string
{
    return mb_substr(str_replace('|', '/', $s), 0, $max);
}

// a score of 1..10 as stars of five: "4", "3.5" (with the decimal comma in Polish)
function notify_stars(int $score): string
{
    $v = max(1, min(10, $score)) / 2;
    return floor($v) == $v ? (string) (int) $v : (lang() === 'pl' ? str_replace('.', ',', (string) $v) : (string) $v);
}

// the senders of maps of a server (zs_web_upload_maps): [lower name => owner hex]
function notify_map_senders(int $sid, array $targets): array
{
    if (!$targets || !function_exists('uploads_ready') || !uploads_ready() || !social_ready('credits')) return [];
    $out = [];
    foreach (array_chunk(array_values(array_unique(array_map('strval', $targets))), 200) as $chunk) {
        foreach (rows('SELECT target, HEX(owner) AS o FROM zs_web_upload_maps WHERE server_id=? AND target IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
            array_merge([$sid], $chunk)) as $r) {
            $out[mb_strtolower((string) $r['target'], 'UTF-8')] = (string) $r['o'];
        }
    }
    return $out;
}

// the owners of what a rating is about, but not the member who rated
function notify_rated_owners(string $rater, int $sid, string $kind, string $target): array
{
    $owners = [];
    if ($kind === 'map') {
        $owners = array_values(notify_map_senders($sid, [mb_strtolower($target, 'UTF-8')]));
    } elseif ($kind === 'run' && preg_match('/^([1-9][0-9]{0,9})@/', $target, $m) && has_table('zs_climb_runs')) {
        $pids = array_map('intval', array_column(rows('SELECT account_id FROM zs_climb_runs WHERE server_id=? AND run_id=?', [$sid, (int) $m[1]]), 'account_id'));
        if (has_table('zs_climb_run_members')) {
            $pids = array_merge($pids, array_map('intval', array_column(rows('SELECT account_id FROM zs_climb_run_members WHERE server_id=? AND run_id=?',
                [$sid, (int) $m[1]]), 'account_id')));
        }
        foreach (array_unique(array_filter($pids)) as $pid) {
            $o = community_profile_owner($sid, $pid);
            if ($o !== null) $owners[] = $o;
        }
    } elseif ($kind === 'list' && ctype_digit($target)) {
        $o = val('SELECT HEX(owner) FROM zs_web_lists WHERE id=?', [(int) $target]);
        if (is_string($o) && $o !== '') $owners[] = $o;
    } elseif ($kind === 'player' && ctype_digit($target)) {
        $o = community_profile_owner($sid, (int) $target);
        if ($o !== null) $owners[] = $o;
    }
    return array_values(array_unique(array_filter($owners, static fn(string $o): bool => strcasecmp($o, $rater) !== 0)));
}

// A rating that counts now (a new one, or a held one the moderation approved): its subject's owners hear of it, without
// the name of who rated. Inside the rating's transaction.
function rating_tell(string $rater, int $sid, string $kind, string $target, int $score, string $label): void
{
    if (!notifications_ready() || !in_array($kind, ['map', 'run', 'list', 'player'], true)) return;
    $owners = notify_rated_owners($rater, $sid, $kind, $target);
    if (!$owners) return;
    // a map by its name in lower case (as its ratings are kept), so one unread notification gathers them
    if ($kind === 'map') $target = mb_strtolower($target, 'UTF-8');
    notify_count($owners, 'rate_' . $kind, $sid, $target, static fn(string $old): string => notify_bump($old) . '|' . $score . '|' . notify_part($label));
}

// a counted rating taken back
function rating_untell(string $rater, int $sid, string $kind, string $target, int $made): void
{
    if ($kind === 'map') $target = mb_strtolower($target, 'UTF-8');
    notify_uncount(notify_rated_owners($rater, $sid, $kind, $target), 'rate_' . $kind, $sid, $target, $made);
}

// The held ratings of a member the moderation approves at once ([server_id, kind, target, score, name, map] rows; the
// first 200)
function ratings_tell_approved(string $rater, array $rows): void
{
    foreach (array_slice($rows, 0, 200) as $r) {
        $kind = (string) $r['kind'];
        rating_tell($rater, (int) $r['server_id'], $kind, (string) $r['target'], (int) $r['score'],
            $kind === 'run' ? (string) $r['map'] : (string) $r['name']);
    }
}

// A map put among a member's favourites: its sender hears of it (not who)
function fav_map_tell(string $who, int $sid, string $target, string $name): void
{
    if (!notifications_ready()) return;
    $o = notify_map_senders($sid, [$target])[$target] ?? null;
    if ($o === null || strcasecmp($o, $who) === 0) return;
    notify_count([$o], 'fav_map', $sid, $target, static fn(string $old): string => notify_bump($old) . '|' . notify_part($name));
}

function fav_map_untell(string $who, int $sid, string $target, int $made): void
{
    $o = notify_map_senders($sid, [$target])[$target] ?? null;
    if ($o !== null && strcasecmp($o, $who) !== 0) notify_uncount([$o], 'fav_map', $sid, $target, $made);
}

// Another member's public list among a member's favourites: its owner hears of it (not who)
function fav_list_tell(string $who, array $l): void
{
    if (!notifications_ready() || strcasecmp((string) $l['owner_hex'], $who) === 0) return;
    $title = (string) $l['title'];
    notify_count([(string) $l['owner_hex']], 'fav_list', (int) $l['server_id'], (string) (int) $l['id'],
        static fn(string $old): string => notify_bump($old) . '|' . notify_part($title));
}

// Maps put on a public list: their senders hear of it, one notification a list (the list and its maps are public)
function list_maps_tell(string $who, int $sid, int $listId, string $title, array $names): void
{
    if (!notifications_ready() || !$names) return;
    $lower = [];
    foreach (array_slice($names, 0, 500) as $name) $lower[mb_strtolower((string) $name, 'UTF-8')] = (string) $name;
    $by = [];
    foreach (notify_map_senders($sid, array_keys($lower)) as $target => $o) {
        if (strcasecmp($o, $who) !== 0) $by[strtoupper($o)][] = $lower[$target] ?? $target;
    }
    foreach ($by as $o => $maps) {
        $last = (string) end($maps);
        $n = count($maps);
        notify_count([$o], 'list_add', $sid, (string) $listId, static fn(string $old): string
            => ($old === '' ? $n : max(1, (int) strtok($old, '|')) + $n) . '|' . notify_part($title) . '|' . notify_part($last));
    }
}

// A package that was not accepted (upload_refusal: 'invalid' by the check of the game host with its reason, 'duplicate'
// of installed maps, 'duplicate_pending' of a package sent earlier): its sender hears of it once (zs_web_uploads.told)
function upload_removed_tell(int $sid, string $ref, string $why, string $error = ''): void
{
    if (!notifications_ready() || !function_exists('uploads_ready') || !uploads_ready() || !has_column('zs_web_uploads', 'told')) return;
    community_atomic(static function () use ($sid, $ref, $why, $error): void {
        $o = val('SELECT HEX(owner) FROM zs_web_uploads WHERE id=? AND server_id=? AND told=0 FOR UPDATE', [$ref, $sid]);
        if (!is_string($o) || $o === '') return;
        q('UPDATE zs_web_uploads SET told=1 WHERE id=?', [$ref]);
        notify([$o], 'up_removed', $sid, $ref, $why . '|' . notify_part($error, 240));
    });
}

// ---------------- the rotation ----------------

// After a page went out (a GET), at most once a minute: the look at the rotations (rotation_watch)
function rotation_watch_later(): void
{
    static $asked = false;
    if ($asked || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !notifications_ready()) return;
    $asked = true;
    if (function_exists('apcu_enabled') && apcu_enabled()) {
        if (!apcu_add('zitrostats.rotwatch.' . hash('sha256', ZS_ROOT), 1, 60)) return;
    } else {
        $stamp = site_state_path('rotation-watch.stamp');
        $at = @filemtime($stamp);
        if (($at !== false && $at > time() - 60) || !@touch($stamp)) return;
    }
    register_shutdown_function(static function (): void {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        ignore_user_abort(true);
        foreach (array_keys(registered_servers()) as $sid) {
            try {
                rotation_watch((int) $sid);
            } catch (Throwable $e) {
                error_log('ZitroStats website: the rotation of server ' . $sid . ': ' . $e->getMessage());
            }
        }
    });
}

// The rotation of a server as the website saw it last (site state rotation-seen-<sid>.json: the revision of the
// catalog, the time of its file and the names) against the catalog of now (tools/map_rotation.py). A new revision: the
// senders of the maps that came and went hear of it (rot_added, rot_removed), the members who asked for the new maps of
// the server too (rot_new). The first look only remembers; an empty or unreadable catalog is no rotation without maps.
function rotation_watch(int $sid): void
{
    if (!notifications_ready() || !function_exists('rotation_dir')) return;
    $dir = rotation_dir($sid);
    if ($dir === null) return;
    $file = 'rotation-seen-' . $sid . '.json';
    $seen = read_json_file(site_state_path($file), [], 4);
    $mtime = (int) @filemtime($dir . '/catalog.json');
    if ($mtime <= 0 || (int) ($seen['mtime'] ?? 0) === $mtime) return;
    $lock = 'zs-rot-watch-' . substr(hash('sha256', cfg('db')['name'] . '/' . $sid), 0, 40);
    if ((int) val('SELECT GET_LOCK(?,0)', [$lock]) !== 1) return;
    try {
        $seen = read_json_file(site_state_path($file), [], 4);
        $catalog = read_json_file($dir . '/catalog.json', [], 32);
        $rev = (string) ($catalog['revision'] ?? '');
        $rows = $catalog['rows'] ?? null;
        if (!preg_match('/^[a-f0-9]{64}$/D', $rev) || !is_array($rows) || !$rows) return;
        $now = [];
        foreach ($rows as $r) {
            if (is_array($r) && is_string($r['name'] ?? null) && $r['name'] !== '') $now[mb_strtolower($r['name'], 'UTF-8')] = $r['name'];
        }
        if (!$now) return;
        if (($seen['revision'] ?? '') !== $rev && is_array($seen['names'] ?? null)) {
            $old = [];
            foreach ($seen['names'] as $name) if (is_string($name)) $old[mb_strtolower($name, 'UTF-8')] = $name;
            $added = array_diff_key($now, $old);
            $removed = array_diff_key($old, $now);
            if ($added || $removed) rotation_tell($sid, $added, $removed);
        }
        write_site_file($file, json_encode(['revision'=>$rev, 'mtime'=>$mtime, 'names'=>array_values($now)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    } finally {
        val('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

// The names of a notification of the rotation: the new ones first, then the ones of the unread notification, each once,
// at most NOTIFY_ROT_NAMES; the count before them is of all of them
function notify_rot_detail(string $old, array $names): string
{
    [$n, $list] = array_pad(explode('|', $old, 2), 2, '');
    $had = $list === '' ? [] : explode("\t", $list);
    $all = array_values(array_unique(array_merge(array_values($names), $had)));
    $count = max(count($all), (int) $n + count(array_diff($names, $had)));
    $shown = [];
    $len = 0;
    foreach (array_slice($all, 0, NOTIFY_ROT_NAMES) as $name) {
        $name = notify_part(str_replace("\t", ' ', $name), 60);
        if ($len + mb_strlen($name) + 1 > 340) break;
        $shown[] = $name;
        $len += mb_strlen($name) + 1;
    }
    return $count . '|' . implode("\t", $shown);
}

// [lower => name] that came into and went out of the rotation of $sid: told to their senders and (the new ones) to the
// members who asked for the new maps of the server
function rotation_tell(int $sid, array $added, array $removed): void
{
    community_atomic(static function () use ($sid, $added, $removed): void {
        foreach (['rot_added' => $added, 'rot_removed' => $removed] as $kind => $maps) {
            if (!$maps) continue;
            $by = [];
            foreach (notify_map_senders($sid, array_keys($maps)) as $target => $o) $by[strtoupper($o)][] = $maps[$target] ?? $target;
            foreach ($by as $o => $names) {
                notify_count([$o], $kind, $sid, '', static fn(string $old): string => notify_rot_detail($old, $names));
            }
        }
        if ($added) {
            $fans = notify_opted_in('rot_new');
            if ($fans) notify_count($fans, 'rot_new', $sid, '', static fn(string $old): string => notify_rot_detail($old, array_values($added)));
        }
    });
}

// ---------------- in words ----------------

// The words of the kinds of this file for the list of notifications: [icon, text, link], null for another kind
function notify_events_view(array $n): ?array
{
    $kind = (string) $n['kind'];
    $sid = (int) $n['server_id'];
    $server = registered_servers()[$sid]['name'] ?? ('#' . $sid);
    $target = (string) $n['target'];
    $parts = explode('|', (string) $n['detail']);
    $count = max(1, (int) ($parts[0] ?? 1));
    switch ($kind) {
        case 'rate_map': case 'rate_run': case 'rate_list': case 'rate_player':
            $label = (string) ($parts[2] ?? '');
            $stars = notify_stars((int) ($parts[1] ?? 0));
            $link = match ($kind) {
                'rate_map' => url(['s'=>$sid, 'p'=>'map', 'map'=>$label !== '' ? $label : $target]),
                'rate_run' => preg_match('/^([1-9][0-9]{0,9})@/', $target, $m) ? url(['s'=>$sid, 'p'=>'run', 'run'=>(int) $m[1]]) : '',
                'rate_list' => ctype_digit($target) ? url(['s'=>$sid, 'p'=>'list', 'id'=>(int) $target]) : '',
                default => ctype_digit($target) ? url(['s'=>$sid, 'p'=>'player', 'id'=>(int) $target]) : '',
            };
            return ['star', t('nt_' . $kind . ($count > 1 ? '_n' : ''), $label, $server, $stars, fmt_num($count)), $link];
        case 'fav_map':
            $name = (string) ($parts[1] ?? $target);
            return ['heart', t('nt_fav_map' . ($count > 1 ? '_n' : ''), $name, $server, fmt_num($count)), url(['s'=>$sid, 'p'=>'map', 'map'=>$name])];
        case 'fav_list':
            return ['heart', t('nt_fav_list' . ($count > 1 ? '_n' : ''), (string) ($parts[1] ?? ''), $server, fmt_num($count)),
                ctype_digit($target) ? url(['s'=>$sid, 'p'=>'list', 'id'=>(int) $target]) : ''];
        case 'list_add':
            return ['lists', t('nt_list_add' . ($count > 1 ? '_n' : ''), (string) ($parts[1] ?? ''), $server, (string) ($parts[2] ?? ''), fmt_num($count)),
                ctype_digit($target) ? url(['s'=>$sid, 'p'=>'list', 'id'=>(int) $target]) : ''];
        case 'up_removed':
            $why = (string) ($parts[0] ?? '');
            // the reason of the check in the reader's language (lib/rotation.php)
            $reason = (string) ($parts[1] ?? '');
            if ($why === 'invalid' && function_exists('map_check_error_text')) $reason = map_check_error_text($reason);
            $text = ['duplicate' => 'nt_up_removed_dup', 'duplicate_pending' => 'nt_up_removed_twin'][$why] ?? 'nt_up_removed_bad';
            return ['delete', t($text, $server, $reason), url(['p'=>'account', 'tab'=>'uploads'])];
        case 'rot_added': case 'rot_removed': case 'rot_new':
            $names = ($parts[1] ?? '') === '' ? [] : explode("\t", (string) $parts[1]);
            $list = implode(', ', $names) . ($count > count($names) ? ' …' : '');
            $link = $count === 1 && $names ? url(['s'=>$sid, 'p'=>'map', 'map'=>$names[0]]) : url(['s'=>$sid, 'p'=>'maplist']);
            return [$kind === 'rot_removed' ? 'collapse' : 'add', t('nt_' . $kind . ($count > 1 ? '_n' : ''), $list, $server, fmt_num($count)), $link];
    }
    return null;
}
