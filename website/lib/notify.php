<?php
// The notifications of the members (zs_web_notifications): writing one, the count of the unread, the words and the colour of
// each kind. What tells whom of what: lib/notify_events.php; the types a member receives: lib/notify_prefs.php.
declare(strict_types=1);

// how long they are kept, the seen ones and all (lib/requests.php requests_gc)
const NOTIFY_KEEP_SEEN_DAYS = 90;
const NOTIFY_KEEP_DAYS = 365;
const NOTIFY_PER_PAGE = 30;

function notifications_ready(): bool
{
    static $ready;
    if ($ready === null) {
        try {
            $ready = community_ready() && has_table('zs_web_notifications');
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready && community_set('notify');
}

// one notification for each of $owners (hex); inside the caller's transaction or alone. Only to the owners who
// receive its type (lib/notify_prefs.php: Account -> Notifications and e-mail)
function notify(array $owners, string $kind, int $sid, string $target, string $detail = ''): void
{
    if (!notifications_ready() || !$owners) return;
    $owners = notify_filter($owners, $kind);
    if ($owners) notify_insert($owners, $kind, $sid, $target, $detail);
}

// a notification of a kind that comes often (a rating, a favourite, a map put on a list, a map of the rotation):
// while its owner has not seen the one of the same thing yet, that one is changed and comes up as new instead of a
// second row (no second sound, no second e-mail). $detail(string $old): the detail from the unread one's ('' for a new
// one; lib/notify_events.php keeps a count at its start).
function notify_count(array $owners, string $kind, int $sid, string $target, callable $detail): void
{
    if (!notifications_ready() || !$owners) return;
    $owners = notify_filter($owners, $kind);
    if (!$owners) return;
    $target = mb_substr($target, 0, 200);
    $unread = [];
    foreach (array_chunk($owners, 200) as $chunk) {
        foreach (rows('SELECT id, LOWER(HEX(owner)) AS o, detail FROM zs_web_notifications WHERE seen=0 AND kind=? AND server_id=? AND target=? AND owner IN ('
            . implode(',', array_fill(0, count($chunk), 'UNHEX(?)')) . ') ORDER BY id', array_merge([$kind, $sid, $target], $chunk)) as $r) {
            $unread[(string) $r['o']] = $r;
        }
    }
    $fresh = [];
    foreach ($owners as $owner) {
        $r = $unread[strtolower($owner)] ?? null;
        if ($r === null) {
            $fresh[] = $owner;
            continue;
        }
        // only while it is still unread: seen meanwhile (the inbox was open), the news gets a row of its own
        if (q('UPDATE zs_web_notifications SET created=?, detail=? WHERE id=? AND seen=0',
            [time(), mb_substr((string) $detail((string) $r['detail']), 0, 400), (int) $r['id']])->rowCount() === 0
            && (int) (val('SELECT seen FROM zs_web_notifications WHERE id=?', [(int) $r['id']]) ?? 1) !== 0) {
            $fresh[] = $owner;
        }
    }
    if ($fresh) notify_insert($fresh, $kind, $sid, $target, (string) $detail(''));
}

function notify_insert(array $owners, string $kind, int $sid, string $target, string $detail): void
{
    $now = time();
    foreach (array_chunk(array_values(array_unique($owners)), 200) as $chunk) {
        $rows = $args = [];
        foreach ($chunk as $owner) {
            if (!preg_match('/^[0-9A-Fa-f]{64}$/D', (string) $owner)) continue;
            $rows[] = '(UNHEX(?), ?, 0, ?, ?, ?, ?)';
            array_push($args, $owner, $now, mb_substr($kind, 0, 24), $sid, mb_substr($target, 0, 200), mb_substr($detail, 0, 400));
        }
        if ($rows) q('INSERT INTO zs_web_notifications (owner, created, seen, kind, server_id, target, detail) VALUES ' . implode(',', $rows), $args);
    }
    // by e-mail too, to the members who chose the kind (lib/mail.php; never fails the action)
    mail_notify($owners, $kind, $sid, $target, $detail);
}

// the unread notifications of the signed-in player (the badge of the menu)
function notify_unread(): int
{
    static $n;
    if ($n !== null) return $n;
    $viewer = community_viewer();
    if ($viewer === null || !notifications_ready()) return $n = 0;
    try {
        return $n = (int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE owner=UNHEX(?) AND seen=0', [$viewer['owner']]);
    } catch (Throwable $e) {
        return $n = 0;
    }
}

// a notification in words: [icon, text, link or '']
function notify_view(array $n): array
{
    $sid = (int) $n['server_id'];
    $server = registered_servers()[$sid]['name'] ?? ('#' . $sid);
    $map = (string) $n['target'];
    $detail = trim((string) $n['detail']);
    $link = $map !== '' && $sid > 0 ? url(['s'=>$sid, 'p'=>'map', 'map'=>$map]) : '';
    $reason = $detail !== '' ? ' ' . t('blocked_reason', $detail) : '';
    // a decision of a request leads to "My requests" (pages/my-requests.php), where the request stays as history
    $req = url(['p' => 'requests']);
    switch ((string) $n['kind']) {
        case 'req_ok_rotation': return ['check', t('nt_rot_ok', $map, $server), $req];
        case 'req_no_rotation': return ['reject', t('nt_rot_no', $map, $server) . $reason, $req];
        case 'req_failed_rotation': return ['ban', t('nt_rot_failed', $map, $server), $req];
        // the kind of a map of Climb
        case 'req_ok_coop': case 'req_ok_nade': case 'req_ok_normal':
            $k = substr((string) $n['kind'], 7);
            return [['coop'=>'teams', 'nade'=>'nade'][$k] ?? 'climbers', t('nt_mark_ok', $map, t('climb_kind_' . $k), $server), $req];
        case 'req_no_coop': case 'req_no_nade': case 'req_no_normal':
            return ['reject', t('nt_mark_no', $map, t('climb_kind_' . substr((string) $n['kind'], 7)), $server) . $reason, $req];
        case 'req_failed_coop': case 'req_failed_nade': case 'req_failed_normal':
            return ['ban', t('nt_mark_failed', $map, t('climb_kind_' . substr((string) $n['kind'], 11)), $server), $req];
        // a map out of the rotation (approved: told once the game host removed it)
        case 'req_ok_unrotate': return ['check', t('nt_unrot_ok', $map, $server), $req];
        case 'req_no_unrotate': return ['reject', t('nt_unrot_no', $map, $server) . $reason, $req];
        case 'req_failed_unrotate': return ['ban', t('nt_unrot_failed', $map, $server), $req];
        // teleports (approved: a version published in the editor; detail: the reason of a rejection)
        case 'req_ok_tele': case 'req_ok_telefix': return ['tele', t('nt_tele_ok', $map, $server), $link !== '' ? $link : $req];
        case 'req_no_tele': case 'req_no_telefix': return ['reject', t('nt_tele_no', $map, $server) . $reason, $req];
        // what the moderation did to the player's ratings: one rating by its name, several by their number
        case 'mod_hide': case 'mod_restore': case 'mod_approve':
            $many = (int) $detail > 1 || $map === '';
            $word = substr((string) $n['kind'], 4);
            return [$word === 'hide' ? 'ban' : 'check', $many ? t('nt_' . $word . '_n', max(1, (int) $detail)) : t('nt_' . $word, $map), url(['p'=>'account'])];
        case 'block_rate': case 'block_fav':
            [$until, $why] = array_pad(explode('|', $detail, 2), 2, '');
            $when = (int) $until >= COMMUNITY_FOREVER ? t('nt_forever') : community_date((int) $until);
            return ['ban', t($n['kind'] === 'block_rate' ? 'nt_block_rate' : 'nt_block_fav', $when) . ($why !== '' ? ' ' . t('blocked_reason', $why) : ''), url(['p'=>'account'])];
        // a list of maps the moderation hid or restored (target: its title, detail: "id|reason")
        case 'list_hide': case 'list_show':
            [$lid, $why] = array_pad(explode('|', $detail, 2), 2, '');
            $where = ctype_digit($lid) && $sid > 0 ? url(['s'=>$sid, 'p'=>'list', 'id'=>(int) $lid]) : '';
            return [$n['kind'] === 'list_hide' ? 'hidden' : 'check', t('nt_' . $n['kind'], $map) . ($n['kind'] === 'list_hide' && $why !== '' ? ' ' . t('blocked_reason', $why) : ''), $where];
        // the difficulty of a map set from the players' votes (lib/tiers.php tier_reviews_sync; detail: the level)
        case 'tier_set': return ['difficulty', t('nt_tier_set', $map, tier_name((int) $detail), $server), $link !== '' ? $link . '#tier-vote' : ''];
        // a decision about the player's run the game applied (lib/run_review.php run_notices_sync; detail: run|ms|who|reason)
        case 'run_ok': case 'run_no':
            [$runId, $ms, $who, $why] = array_pad(explode('|', $detail, 4), 4, '');
            $mod = str_starts_with($who, 'mod:') ? (int) substr($who, 4) : 0;
            $by = $mod > 0 ? t('run_nt_by_mod', (member_names([$mod])[$mod] ?? '') ?: '#' . $mod) : t('run_nt_by_admin');
            return [$n['kind'] === 'run_ok' ? 'check' : 'reject', t('nt_' . $n['kind'], fmt_ms((int) $ms), $map, $server, $by)
                . ($n['kind'] === 'run_no' && $why !== '' ? ' ' . t('blocked_reason', $why) : ''),
                ctype_digit($runId) && $sid > 0 ? url(['s'=>$sid, 'p'=>'run', 'run'=>(int) $runId]) : ''];
        // what a followed player did, and a time of the member's own another player beat (lib/follows.php)
        case 'fw_climb': case 'fw_upload': case 'fw_rank': case 'fw_ach': case 'my_beaten':
            return follow_notify_view($n, $server);
        // an admin decided a package the member sent (lib/uploads.php uploads_tell; target: the package,
        // detail: its maps in the rotation, as files only and rejected)
        case 'up_done': return ['upload', t('nt_up_done', $server, upload_done_text($detail)), url(['p'=>'account', 'tab'=>'uploads'])];
        case 'unblock_rate': return ['unlock', t('nt_unblock_rate'), ''];
        case 'unblock_fav': return ['unlock', t('nt_unblock_fav'), ''];
        // the chat of the website (lib/webchat.php; detail "until|reason", @flood: the flood guard's own)
        case 'block_chat':
            [$until, $why] = array_pad(explode('|', $detail, 2), 2, '');
            if ($why === '@flood') $why = t('chat_flood_why');
            return ['ban', t('nt_block_chat', (int) $until >= COMMUNITY_FOREVER ? t('nt_forever') : community_date((int) $until))
                . ($why !== '' ? ' ' . t('blocked_reason', $why) : ''), ''];
        case 'unblock_chat': return ['unlock', t('nt_unblock_chat'), ''];
    }
    // comments, friends, reports of contents, warnings and mutes (lib/people.php social_notify_view)
    if (($view = social_notify_view($n)) !== null) return $view;
    // ratings, favourites, lists, packages and the rotation (lib/notify_events.php)
    if (($view = notify_events_view($n)) !== null) return $view;
    return ['flag', (string) $n['kind'], $link];
}

// the colour of a notification: good news green, a refusal or a block red, a failure of the game host amber;
// everything else (what the followed players did, a vote decided, a package installed) neutral
function notify_tone(string $kind): string
{
    // a rating, a favourite or a map put on a list is good news; a map out of the rotation a warning; a package
    // removed bad news
    if (str_starts_with($kind, 'req_ok') || str_starts_with($kind, 'unblock') || str_starts_with($kind, 'rate_') || str_starts_with($kind, 'fav_')
        || in_array($kind, ['mod_restore', 'mod_approve', 'list_show', 'run_ok', 'cmt_approved', 'cmt_restored', 'fr_accepted', 'crep_removed', 'crep_handled', 'list_add',
        'rot_added'], true)) return 'ok';
    if (str_starts_with($kind, 'req_failed') || in_array($kind, ['cmt_edited', 'rot_removed'], true)) return 'warn';
    if (str_starts_with($kind, 'req_no') || str_starts_with($kind, 'block_') || in_array($kind, ['mod_hide', 'list_hide', 'run_no', 'cmt_removed', 'warn', 'pm_removed',
        'up_removed'], true)) return 'bad';
    return 'info';
}
