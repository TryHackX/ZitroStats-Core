<?php
// The requests of the players (7.2.0): a map for the rotation of a server, a map of Climb marked as coop. A
// player asks and others support the same request; a moderator or an admin decides, and every player of the
// request hears of the decision in his notifications. Moderators (when the admin lets them) and admins add a
// map to the rotation at once, without a request. The notifications also tell a player what the moderation
// did to his ratings and his account. Tables: tools/community.sql (7.2.0); without them the site works as 7.1.0.
declare(strict_types=1);

const REQUEST_KINDS = ['rotation', 'coop'];
// a map whose request was rejected cannot be asked for again for this many days (moderators and admins can)
const REQUEST_COOLDOWN_DAYS = 7;
// decided requests and their supporters, notifications: how long they are kept (community_gc)
const REQUEST_KEEP_DAYS = 365;
const NOTIFY_KEEP_SEEN_DAYS = 90;
const NOTIFY_KEEP_DAYS = 365;
const NOTIFY_PER_PAGE = 30;
// the result of an approved request is looked for this long (a job of the rotation, a decision of Climb)
const REQUEST_RESULT_DAYS = 14;

function requests_ready(): bool
{
    static $ready;
    if ($ready === null) {
        try {
            $ready = community_ready() && has_table('zs_web_requests') && has_table('zs_web_request_votes');
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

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

// ---------------- who may do what ----------------

// an admin, or a moderator when the admin lets moderators change the rotation
function rotation_can_add(): bool
{
    if (is_admin()) return true;
    return community_ready() && community_set('mod_rotation') && community_role() === 'moderator';
}

function coop_can_decide(): bool
{
    if (is_admin()) return true;
    return community_ready() && community_set('mod_coop') && community_role() === 'moderator';
}

// the players may ask for maps (a kind of request is on): their requests have a page of their own. 7.7.0 (audit
// WWW-34): asking to take a map out of the rotation counts too, when the database takes it (request_kinds)
function requests_offered(): bool
{
    if (!requests_ready()) return false;
    $s = community_settings();
    return $s['req_rotation'] || $s['req_coop'] || ($s['req_unrotate'] && in_array('unrotate', request_kinds(), true));
}

// 7.5.0: the kinds of requests the database takes ('unrotate': to take a map out of the rotation, tools/community.sql)
function request_kinds(): array
{
    $kinds = social_ready('unrotate') ? ['rotation', 'unrotate', 'coop'] : REQUEST_KINDS;
    // 7.13.0: the teleports of a map (lib/tele.php): made by the editor, decided by an admin there
    return function_exists('tele_requests_ready') && tele_requests_ready() ? array_merge($kinds, ['tele', 'telefix']) : $kinds;
}

function request_can_decide(string $kind): bool
{
    // 7.5.0: taking a map out of the rotation is an admin's decision (moderators see that)
    if ($kind === 'unrotate' || $kind === 'tele' || $kind === 'telefix') return is_admin();
    return $kind === 'rotation' ? rotation_can_add() : coop_can_decide();
}

// the actor of an action of the rotation or of a request: [type, owner hex or null, name]
function request_actor(): array
{
    if (is_admin()) return ['admin', null, admin_name()];
    return community_actor();
}

// $sid has a rotation the website changes (its folder and its catalog with its list of maps). A catalog without the
// list or with an empty one (a file of another version, one cut short) decides nothing - as the watcher of the rotation
// takes it (lib/notify_events.php): a request to take a map out is never closed as done by an empty set
function rotation_ready(int $sid): bool
{
    if (rotation_dir($sid) === null) return false;
    $rows = rotation_catalog($sid)['rows'] ?? null;
    return is_array($rows) && $rows !== [];
}

// the rotation of $sid has $map (the letter case aside)
function rotation_has(int $sid, string $map): bool
{
    static $sets = [];
    if (!isset($sets[$sid])) {
        $sets[$sid] = [];
        foreach (rotation_catalog($sid)['rows'] ?? [] as $row) {
            if (is_array($row) && is_string($row['name'] ?? null)) $sets[$sid][mb_strtolower($row['name'], 'UTF-8')] = true;
        }
    }
    return isset($sets[$sid][mb_strtolower($map, 'UTF-8')]);
}

// Climb runs on $sid and its decisions reach the game (the kind of a map is one of them)
function coop_requests_on(int $sid): bool
{
    $mode = registered_servers()[$sid]['mode'] ?? 'mixed';
    return in_array($mode, ['climb', 'mixed'], true) && climb_ready() && has_table('zs_climb_decisions')
        && has_column('zs_climb_decisions', 'map_name');
}

// the kind of a map of Climb on $sid (normal, nade, coop, broken) and its name as the statistics have it
function climb_map_kind(int $sid, string $map): ?array
{
    if (!climb_ready()) return null;
    $r = row('SELECT map_name, kind FROM zs_climb_maps WHERE server_id=? AND map_name=?', [$sid, $map]);
    return $r === null ? null : ['name'=>(string) $r['map_name'], 'kind'=>(string) $r['kind']];
}

// one decision for the game (zs_climb_decisions, as the admin's tab "Maps" sends them): its id
function climb_decision_add(int $sid, string $action, string $map, string $value, string $who): int
{
    q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, 0, ?, NULL, ?, ?, ?)',
        [$sid, $action, mb_substr($who, 0, 64), $map, $value]);
    return (int) db()->lastInsertId();
}

// ---------------- the requests ----------------

// The open requests of $kind for these maps of $sid: [lower-case name => ['id', 'votes', 'mine']].
function requests_open_for(int $sid, string $kind, array $names): array
{
    if (!requests_ready() || !$names) return [];
    $viewer = community_viewer();
    $owner = $viewer['owner'] ?? str_repeat('0', 64);
    $targets = array_values(array_unique(array_map(static fn($n) => mb_strtolower((string) $n, 'UTF-8'), $names)));
    $out = [];
    foreach (array_chunk($targets, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (rows("SELECT r.id, r.target, COUNT(*) AS votes, MAX(v.owner=UNHEX(?)) AS mine FROM zs_web_requests r
            JOIN zs_web_request_votes v ON v.request_id=r.id WHERE r.server_id=? AND r.kind=? AND r.state='open' AND r.target IN ($in)
            GROUP BY r.id, r.target", array_merge([$owner, $sid, $kind], $chunk)) as $r) {
            $out[(string) $r['target']] = ['id'=>(int) $r['id'], 'votes'=>(int) $r['votes'], 'mine'=>(int) $r['mine'] === 1];
        }
    }
    return $out;
}

// the open requests and the maps of the players' difficulty this visitor may decide (the badge of the moderation's
// menu entry and tab)
function requests_open_count(): int
{
    static $n;
    if ($n !== null) return $n;
    $n = requests_maps_open_count();
    try {
        if (tier_view_on()) $n += tier_reviews_count();
    } catch (Throwable $e) {
        error_log('ZitroStats website: the difficulty votes: ' . $e->getMessage());
    }
    return $n;
}

// the open requests of the kinds the viewer decides
function requests_maps_open_count(): int
{
    static $n;
    if ($n !== null) return $n;
    if (!requests_ready()) return $n = 0;
    $kinds = array_values(array_filter(request_kinds(), 'request_can_decide'));
    if (!$kinds) return $n = 0;
    try {
        return $n = (int) val("SELECT COUNT(*) FROM zs_web_requests WHERE state='open' AND kind IN ('" . implode("','", $kinds) . "')");
    } catch (Throwable $e) {
        return $n = 0;
    }
}

// The map of a request as the server knows it, or a refusal: for the rotation a map file of the server's
// folders that the rotation does not have yet, for coop a map of Climb that is not coop yet.
function request_map(int $sid, string $kind, string $map): string
{
    // 7.5.0: a map of the rotation, by the name the rotation has
    if ($kind === 'unrotate') {
        if (!rotation_ready($sid)) throw new CommunityRefusal(404, t('req_no_rotation'));
        foreach (rotation_catalog($sid)['rows'] ?? [] as $row) {
            if (is_array($row) && is_string($row['name'] ?? null) && mb_strtolower($row['name'], 'UTF-8') === mb_strtolower($map, 'UTF-8')) return $row['name'];
        }
        throw new CommunityRefusal(409, t('req_not_in_rotation'));
    }
    if ($kind === 'rotation') {
        if (!rotation_ready($sid)) throw new CommunityRefusal(404, t('req_no_rotation'));
        $file = asset_name_ok($map . '.pms') ? asset_find('pms', $map . '.pms', $sid) : null;
        $name = $file === null ? '' : pathinfo($file, PATHINFO_FILENAME);
        // a file nobody played yet is asked for from the tab All maps: only by those who see the tab
        if ($name === '' || (!allmaps_visible($sid) && !registered_map_names($sid, [$name]))) throw new CommunityRefusal(404, t('fav_no_map'));
        if (rotation_has($sid, $name)) throw new CommunityRefusal(409, t('req_in_rotation'));
        return $name;
    }
    if (!coop_requests_on($sid)) throw new CommunityRefusal(404, t('req_no_coop'));
    $climb = climb_map_kind($sid, $map);
    if ($climb === null) throw new CommunityRefusal(404, t('fav_no_map'));
    if ($climb['kind'] === 'coop') throw new CommunityRefusal(409, t('req_is_coop'));
    return $climb['name'];
}

// A player asks for $map (or supports the open request of another player): the request's state for the page.
function request_make(int $sid, string $kind, string $map): array
{
    $viewer = community_viewer();
    if ($viewer === null) throw new CommunityRefusal(401, t('req_signin'));
    if (!requests_ready()) throw new CommunityRefusal(503, t('community_off'));
    // 7.13.0: a request of teleports comes with its proposal from the editor (tele_propose)
    if (!in_array($kind, request_kinds(), true) || $kind === 'tele' || $kind === 'telefix') throw new CommunityRefusal(400, t('failed'));
    $s = community_settings();
    if (!$s[['rotation'=>'req_rotation', 'unrotate'=>'req_unrotate', 'coop'=>'req_coop'][$kind]]) throw new CommunityRefusal(403, t('req_off'));
    $name = request_map($sid, $kind, $map);
    $target = mb_strtolower($name, 'UTF-8');
    return community_atomic(static function () use ($viewer, $s, $sid, $kind, $name, $target) {
        $now = time();
        $m = community_lock_member($viewer);
        community_blocked($m, 'rate');
        if ($s['min_minutes'] > 0 && community_minutes($viewer['profiles'], $sid) < $s['min_minutes']) {
            throw new CommunityRefusal(403, t('req_need_time', $s['min_minutes']));
        }
        // the open request of the map is locked first: a decision on it waits for this one, or this one sees it
        // decided (locking reads see what the others committed)
        val('SELECT id FROM zs_web_requests WHERE server_id=? AND open_key=? FOR UPDATE', [$sid, $kind . ':' . $target]);
        $rejected = row("SELECT decided_at, reason FROM zs_web_requests WHERE server_id=? AND kind=? AND target=? AND state='rejected'
            AND decided_at>? ORDER BY decided_at DESC LIMIT 1 FOR UPDATE", [$sid, $kind, $target, $now - REQUEST_COOLDOWN_DAYS * 86400]);
        if ($rejected !== null) {
            $reason = trim((string) $rejected['reason']);
            throw new CommunityRefusal(409, t('req_cooldown', community_date((int) $rejected['decided_at'] + REQUEST_COOLDOWN_DAYS * 86400, false))
                . ($reason !== '' ? ' ' . t('blocked_reason', $reason) : ''));
        }
        $day = (int) val('SELECT COUNT(*) FROM zs_web_request_votes WHERE owner=UNHEX(?) AND created>?', [$viewer['owner'], $now - 86400]);
        if ($day >= $s['req_day']) throw new CommunityRefusal(429, t('req_day_limit', $s['req_day']), 3600);
        $open = (int) val("SELECT COUNT(*) FROM zs_web_request_votes v JOIN zs_web_requests r ON r.id=v.request_id
            WHERE v.owner=UNHEX(?) AND r.state='open'", [$viewer['owner']]);
        if ($open >= $s['req_open']) throw new CommunityRefusal(429, t('req_open_limit', $s['req_open']));
        // one open request a map and kind (open_key): a second player's request is a vote for the first
        q("INSERT INTO zs_web_requests (server_id, kind, target, name, state, created, open_key) VALUES (?, ?, ?, ?, 'open', ?, ?)
            ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)", [$sid, $kind, $target, mb_substr($name, 0, 120), $now, $kind . ':' . $target]);
        $id = (int) db()->lastInsertId();
        $added = q('INSERT IGNORE INTO zs_web_request_votes (request_id, owner, created) VALUES (?, UNHEX(?), ?)', [$id, $viewer['owner'], $now])->rowCount();
        $votes = (int) val('SELECT COUNT(*) FROM zs_web_request_votes WHERE request_id=?', [$id]);
        $message = !$added ? t('req_already') : t($votes > 1 ? ($kind === 'unrotate' ? 'req_supported_unrotate' : 'req_supported') : 'req_sent_' . $kind, $name);
        return ['id'=>$id, 'votes'=>$votes, 'message'=>$message, 'badge'=>request_badge($kind, $votes)];
    });
}

function request_badge_text(int $votes, bool $mine): string
{
    return $mine ? ($votes > 1 ? t('req_badge_mine_n', $votes) : t('req_badge_mine')) : t('req_badge_n', $votes);
}

// what stands in place of the button once the player asked (or supported the request of others)
function request_badge(string $kind, int $votes): string
{
    return '<span class="badge info request-badge" title="' . h(t($kind === 'unrotate' ? 'req_wait_hint_admin' : 'req_wait_hint')) . '">' . site_icon($kind === 'coop' ? 'teams' : 'pending') . ' '
        . h($kind === 'coop' ? t('req_coop_waiting', $votes) : request_badge_text($votes, true)) . '</span>';
}

// the players of a request (owners in hex)
function request_voters(int $id): array
{
    return array_column(rows('SELECT HEX(owner) AS o FROM zs_web_request_votes WHERE request_id=?', [$id]), 'o');
}

// Closes the open requests of $kind for $map on $sid as approved (the map got what was asked for): their players
// are told. $actor null: the system saw it done. Inside the caller's transaction or alone.
function requests_close_for(int $sid, string $kind, string $map, ?array $actor, string $job = '', string $result = ''): int
{
    if (!requests_ready()) return 0;
    $target = mb_strtolower($map, 'UTF-8');
    $done = 0;
    foreach (rows("SELECT id, name FROM zs_web_requests WHERE server_id=? AND kind=? AND target=? AND state='open'", [$sid, $kind, $target]) as $r) {
        $n = q("UPDATE zs_web_requests SET state='approved', open_key=NULL, decided_at=?, decided_by=?, decided_type=?, job=?, result=?
            WHERE id=? AND state='open'", [time(), mb_substr($actor[2] ?? '', 0, 64), $actor === null ? 'system' : ($actor[0] === 'admin' ? 'admin' : 'mod'),
            $job, $result, (int) $r['id']])->rowCount();
        if (!$n) continue;
        ++$done;
        notify(request_voters((int) $r['id']), 'req_ok_' . $kind, $sid, (string) $r['name']);
        if ($actor !== null) community_log($actor, 'request_ok', null, $sid, $kind, $target, (string) $r['name']);
    }
    return $done;
}

// A moderator or an admin decides a request. The message for the page.
function request_decide(int $id, bool $approve, string $reason, array $actor): string
{
    $reason = mb_substr(trim(preg_replace('/[[:cntrl:]]+/u', ' ', $reason) ?? ''), 0, 200);
    return community_atomic(static function () use ($id, $approve, $reason, $actor) {
        $r = row('SELECT * FROM zs_web_requests WHERE id=? FOR UPDATE', [$id]);
        if ($r === null || $r['state'] !== 'open') throw new CommunityRefusal(409, t('req_gone'));
        $kind = (string) $r['kind'];
        $sid = (int) $r['server_id'];
        if (!request_can_decide($kind)) throw new CommunityRefusal(403, t('req_admin_only'));
        $name = (string) $r['name'];
        $voters = request_voters($id);
        $type = $actor[0] === 'admin' ? 'admin' : 'mod';
        if (!$approve) {
            q("UPDATE zs_web_requests SET state='rejected', open_key=NULL, decided_at=?, decided_by=?, decided_type=?, reason=? WHERE id=?",
                [time(), mb_substr($actor[2], 0, 64), $type, $reason, $id]);
            notify($voters, 'req_no_' . $kind, $sid, $name, $reason);
            // 7.13.0: the proposals of the request are rejected with it (lib/tele.php)
            if ($kind === 'tele' || $kind === 'telefix') tele_request_closed($id, 'rejected', $reason);
            community_log($actor, 'request_no', null, $sid, $kind, (string) $r['target'], $name . ($reason !== '' ? ' · ' . $reason : ''));
            return t('req_rejected_one', $name);
        }
        // 7.13.0: teleports are approved by publishing them in the editor of the map
        if ($kind === 'tele' || $kind === 'telefix') throw new CommunityRefusal(409, t('tl_approve_in_editor'));
        if ($kind === 'unrotate') {
            if (!rotation_has($sid, $name)) {
                requests_close_for($sid, 'unrotate', $name, $actor, '', 'ok');
                return t('req_was_done', $name);
            }
            try {
                $job = rotation_remove_map($sid, $name, $actor, $id, count($voters));
            } catch (DomainException $e) {
                throw new CommunityRefusal(409, $e->getMessage());
            }
            // approved now; its players hear of it once the game host removed the map (requests_sync)
            q("UPDATE zs_web_requests SET state='approved', open_key=NULL, decided_at=?, decided_by=?, decided_type=?, job=?, result='' WHERE id=?",
                [time(), mb_substr($actor[2], 0, 64), $type, $job, $id]);
            community_log($actor, 'request_ok', null, $sid, $kind, (string) $r['target'], $name);
            return t('req_approved_unrotate', $name, ROTATION_UNDO_SECONDS);
        }
        if ($kind === 'rotation') {
            if (rotation_has($sid, $name)) {
                requests_close_for($sid, 'rotation', $name, $actor, '', 'ok');
                return t('req_was_done', $name);
            }
            try {
                rotation_add_map($sid, $name, $actor, $id, count($voters));
            } catch (DomainException $e) {
                throw new CommunityRefusal(409, $e->getMessage());
            }
            return t('req_approved_rotation', $name);
        }
        $climb = climb_map_kind($sid, $name);
        if ($climb === null) throw new CommunityRefusal(404, t('fav_no_map'));
        if ($climb['kind'] === 'coop') {
            requests_close_for($sid, 'coop', $climb['name'], $actor, '', 'ok');
            return t('req_was_done', $name);
        }
        $decision = climb_decision_add($sid, 'kind', $climb['name'], 'coop', $actor[2] . ($type === 'mod' ? ' (mod)' : ''));
        requests_close_for($sid, 'coop', $climb['name'], $actor, 'd' . $decision);
        return t('req_approved_coop', $name);
    });
}

// Adds $name to the rotation of $sid at once (an admin, a moderator when mod_rotation, an approved request): the
// job for the game host (tools/map_rotation.py), the log, and the open requests for the map closed as approved.
// The game host appends the name to the list as it is then, so adds made one after another (from a page that
// showed an older list, or before the game loaded the preceding one) all get in. The job's id.
function rotation_add_map(int $sid, string $name, array $actor, int $request = 0, int $votes = 0): string
{
    $dir = rotation_dir($sid);
    $catalog = rotation_catalog($sid);
    if (!$dir || !$catalog) throw new DomainException(rot_label('This server has no rotation the website changes.', 'Ten serwer nie ma rotacji zmienianej przez stronę.'));
    if ($name === '' || mb_strlen($name) > 120) throw new DomainException(t('adm_bad_action'));
    if (rotation_has($sid, $name)) throw new DomainException(t('req_in_rotation'));
    $job = ['action'=>'add', 'revision'=>(string) $catalog['revision'], 'name'=>$name];
    // an approved request has one job: the decision's transaction may run again (a deadlock), the job is queued
    // and logged once
    $id = $request > 0 ? request_job_id($sid, $request) : null;
    if ($id === null || !rotation_job_known($dir, $id)) {
        $id = rotation_queue($dir, $job, $id);
        $entry = rotation_log_entry($dir, $catalog, $job);
        if ($actor[0] !== 'admin') $entry['who'] = $actor[2] . ' (mod)';
        if ($request > 0) $entry += ['request'=>$request, 'votes'=>$votes];
        rotation_log($sid, $entry);
    }
    // the job is out: an add of its own (no decision's transaction around it) is not failed by what follows
    $alone = !db()->inTransaction();
    try {
        // the moderation's log shows who added what without a request (an approved one logs request_ok)
        if ($request === 0 && community_ready()) community_log($actor, 'rotation_add', null, $sid, 'rotation', mb_strtolower($name, 'UTF-8'), $name);
        requests_close_for($sid, 'rotation', $name, $actor, $id);
    } catch (Throwable $e) {
        if (!$alone) throw $e;
        error_log('ZitroStats website: after the rotation add of ' . $name . ': ' . $e->getMessage());
    }
    return $id;
}

// 7.5.0: takes $name out of the rotation of $sid for an approved request: the removal of Admin -> Maplist (it waits
// ROTATION_UNDO_SECONDS in the game host's inbox; "Restore" there cancels it) and its log. One job a request: the
// decision's transaction may run again. The job's id.
function rotation_remove_map(int $sid, string $name, array $actor, int $request, int $votes): string
{
    $dir = rotation_dir($sid);
    $catalog = rotation_catalog($sid);
    if (!$dir || !$catalog) throw new DomainException(rot_label('This server has no rotation the website changes.', 'Ten serwer nie ma rotacji zmienianej przez stronę.'));
    $id = request_job_id($sid, $request);
    if (!rotation_job_known($dir, $id)) {
        $job = ['action'=>'remove', 'revision'=>(string) $catalog['revision'], 'name'=>$name, 'not_before'=>time() + ROTATION_UNDO_SECONDS];
        $id = rotation_queue($dir, $job, $id);
        $entry = rotation_log_entry($dir, $catalog, $job) + ['request'=>$request, 'votes'=>$votes];
        if ($actor[0] !== 'admin') $entry['who'] = $actor[2] . ' (mod)';
        rotation_log($sid, $entry);
    }
    return $id;
}

// 7.5.0: the job of approved request $request: the same for each run of its decision's transaction, and with the
// request's creation in it, since the game host keeps the results of old jobs while a database restored from a
// backup numbers its requests again (an old result would pass for the new job)
function request_job_id(int $sid, int $request): string
{
    $created = (int) val('SELECT created FROM zs_web_requests WHERE id=?', [$request]);
    return substr(hash('sha256', ZS_ROOT . '|request|' . $sid . '|' . $request . '|' . $created), 0, 32);
}

// a job of the website the game host has: waiting, at work or done
function rotation_job_known(string $dir, string $id): bool
{
    foreach (['/inbox/' . $id . '.json', '/inbox/' . $id . '.work', '/jobs/' . $id . '.json'] as $file) {
        if (is_file($dir . $file)) return true;
    }
    return false;
}

// The requests that got done another way (the list edited by hand, a package, the kind changed in the panel)
// are closed as approved; an approved request whose job failed is marked failed. Its players are told both.
function requests_sync(?int $only = null): void
{
    if (!requests_ready()) return;
    $now = time();
    foreach (array_keys(registered_servers()) as $sid) {
        $sid = (int) $sid;
        if ($only !== null && $sid !== $only) continue;
        try {
            // 7.8.0: the senders of the maps that came into or went out of the rotation (lib/notify_events.php)
            if (function_exists('rotation_watch')) rotation_watch($sid);
            if (rotation_ready($sid)) {
                foreach (rows("SELECT name FROM zs_web_requests WHERE server_id=? AND kind='rotation' AND state='open'", [$sid]) as $r) {
                    if (rotation_has($sid, (string) $r['name'])) requests_close_for($sid, 'rotation', (string) $r['name'], null, '', 'ok');
                }
                $dir = rotation_dir($sid);
                foreach (rows("SELECT id, name, job FROM zs_web_requests WHERE server_id=? AND kind='rotation' AND state='approved' AND result=''
                    AND job<>'' AND decided_at>?", [$sid, $now - REQUEST_RESULT_DAYS * 86400]) as $r) {
                    if (!preg_match('/^[a-f0-9]{32}$/D', (string) $r['job'])) continue;
                    $res = read_json_file($dir . '/jobs/' . $r['job'] . '.json', [], 4);
                    // a job that failed while the map got in anyway (a second job, an edit by hand) is no failure
                    if (($res['status'] ?? '') === 'ok' || (($res['status'] ?? '') === 'error' && rotation_has($sid, (string) $r['name']))) {
                        q("UPDATE zs_web_requests SET result='ok' WHERE id=?", [(int) $r['id']]);
                    } elseif (($res['status'] ?? '') === 'error') {
                        request_failed((int) $r['id'], $sid, 'rotation', (string) $r['name'], (string) ($res['message'] ?? ''));
                    }
                }
                // 7.5.0: the requests to take a map out: done another way (the map left the rotation), done by their removal
                // (the players hear of it only now), failed, or cancelled by "Restore" of Admin -> Maplist (open again)
                if (social_ready('unrotate')) {
                    foreach (rows("SELECT name FROM zs_web_requests WHERE server_id=? AND kind='unrotate' AND state='open'", [$sid]) as $r) {
                        if (!rotation_has($sid, (string) $r['name'])) requests_close_for($sid, 'unrotate', (string) $r['name'], null, '', 'ok');
                    }
                    foreach (rows("SELECT id, name, target, job FROM zs_web_requests WHERE server_id=? AND kind='unrotate' AND state='approved' AND result=''
                        AND job<>'' AND decided_at>?", [$sid, $now - REQUEST_RESULT_DAYS * 86400]) as $r) {
                        if (!preg_match('/^[a-f0-9]{32}$/D', (string) $r['job'])) continue;
                        $res = read_json_file($dir . '/jobs/' . $r['job'] . '.json', [], 4);
                        $status = (string) ($res['status'] ?? '');
                        if ($status === 'ok' || !rotation_has($sid, (string) $r['name'])) {
                            if (q("UPDATE zs_web_requests SET result='ok' WHERE id=? AND result=''", [(int) $r['id']])->rowCount()) {
                                notify(request_voters((int) $r['id']), 'req_ok_unrotate', $sid, (string) $r['name']);
                            }
                        } elseif ($status === 'error') {
                            request_failed((int) $r['id'], $sid, 'unrotate', (string) $r['name'], (string) ($res['message'] ?? ''));
                        } elseif (!rotation_job_known($dir, (string) $r['job'])) {
                            try {
                                q("UPDATE zs_web_requests SET state='open', open_key=CONCAT(kind, ':', target), decided_at=0, decided_by='', decided_type=NULL,
                                    job='', result='' WHERE id=? AND state='approved'", [(int) $r['id']]);
                            } catch (PDOException $e) {
                                if ((string) $e->getCode() !== '23000') throw $e;
                                // a player asked again while the removal waited: its players support that request now
                                $other = (int) val('SELECT id FROM zs_web_requests WHERE server_id=? AND open_key=?', [$sid, 'unrotate:' . $r['target']]);
                                if ($other > 0) {
                                    q('INSERT IGNORE INTO zs_web_request_votes (request_id, owner, created) SELECT ?, owner, created FROM zs_web_request_votes WHERE request_id=?',
                                        [$other, (int) $r['id']]);
                                    q('DELETE FROM zs_web_request_votes WHERE request_id=?', [(int) $r['id']]);
                                    q("DELETE FROM zs_web_requests WHERE id=? AND state='approved'", [(int) $r['id']]);
                                }
                            }
                        }
                    }
                }
            }
            if (has_table('zs_climb_maps') && has_table('zs_climb_decisions')) {
                // the engine's tables and these may have been made with other default collations
                foreach (rows("SELECT r.name FROM zs_web_requests r JOIN zs_climb_maps m ON m.server_id=r.server_id
                    AND m.map_name=r.name COLLATE utf8mb4_general_ci WHERE r.server_id=? AND r.kind='coop' AND r.state='open' AND m.kind='coop'", [$sid]) as $r) {
                    requests_close_for($sid, 'coop', (string) $r['name'], null, '', 'ok');
                }
                foreach (rows("SELECT r.id, r.name, d.result FROM zs_web_requests r JOIN zs_climb_decisions d ON d.id=CAST(SUBSTRING(r.job,2) AS UNSIGNED)
                    WHERE r.server_id=? AND r.kind='coop' AND r.state='approved' AND r.result='' AND r.job LIKE 'd%' AND r.decided_at>?
                    AND d.applied_at IS NOT NULL", [$sid, $now - REQUEST_RESULT_DAYS * 86400]) as $r) {
                    $result = (string) $r['result'];
                    if (str_starts_with($result, 'ok')) q("UPDATE zs_web_requests SET result='ok' WHERE id=?", [(int) $r['id']]);
                    else request_failed((int) $r['id'], $sid, 'coop', (string) $r['name'], $result);
                }
            }
            // 7.5.0: the runners hear of the decisions the game applied to their runs (lib/run_review.php)
            if (has_table('zs_climb_decisions')) run_notices_sync($sid);
            // 7.5.0: a difficulty set from the players' votes: its voters hear of it once the game applied it
            if (social_ready('tiers') && has_table('zs_climb_decisions')) tier_reviews_sync($sid);
            // an approved request whose result never came (the game host gone, its job lost) fails at last, unless
            // the map got what was asked for anyway
            foreach (rows("SELECT id, kind, name FROM zs_web_requests WHERE server_id=? AND state='approved' AND result=''
                AND decided_at<=? LIMIT 200", [$sid, $now - REQUEST_RESULT_DAYS * 86400]) as $r) {
                $kind = (string) $r['kind'];
                $name = (string) $r['name'];
                $done = match ($kind) {
                    'rotation' => rotation_ready($sid) && rotation_has($sid, $name),
                    'unrotate' => rotation_ready($sid) && !rotation_has($sid, $name),
                    default => (climb_map_kind($sid, $name)['kind'] ?? '') === 'coop',
                };
                if ($done) {
                    q("UPDATE zs_web_requests SET result='ok' WHERE id=?", [(int) $r['id']]);
                    // the players of a removal hear of it once it is done (the others heard at the approval)
                    if ($kind === 'unrotate') notify(request_voters((int) $r['id']), 'req_ok_unrotate', $sid, $name);
                } else {
                    request_failed((int) $r['id'], $sid, $kind, $name, 'No result from the game server in ' . REQUEST_RESULT_DAYS . ' days');
                }
            }
        } catch (Throwable $e) {
            error_log('ZitroStats website: requests of server ' . $sid . ': ' . $e->getMessage());
        }
    }
}

function request_failed(int $id, int $sid, string $kind, string $name, string $why): void
{
    $why = mb_substr(trim($why), 0, 240);
    if (q("UPDATE zs_web_requests SET state='failed', result=? WHERE id=? AND state='approved'", [$why === '' ? '?' : $why, $id])->rowCount()) {
        // the players hear that it failed; the reason (words of the game host) is for the moderation
        notify(request_voters($id), 'req_failed_' . $kind, $sid, $name);
    }
}

// the clean-up of community_gc: decided requests and old notifications
function requests_gc(): void
{
    $now = time();
    if (requests_ready()) {
        for ($i = 0; $i < 10; $i++) {
            $old = array_column(rows("SELECT id FROM zs_web_requests WHERE state<>'open' AND decided_at<? LIMIT 1000", [$now - REQUEST_KEEP_DAYS * 86400]), 'id');
            if (!$old) break;
            $in = implode(',', array_map('intval', $old));
            q("DELETE FROM zs_web_request_votes WHERE request_id IN ($in)");
            q("DELETE FROM zs_web_requests WHERE id IN ($in)");
        }
        requests_sync();
    }
    if (community_ready() && has_table('zs_web_notifications')) {
        for ($i = 0; $i < 10 && q('DELETE FROM zs_web_notifications WHERE (seen>0 AND seen<?) OR created<? LIMIT 5000',
            [$now - NOTIFY_KEEP_SEEN_DAYS * 86400, $now - NOTIFY_KEEP_DAYS * 86400])->rowCount() === 5000; $i++);
        // 7.12.2: the marks of 7.12.1's "Remove from the list" (rows of kind req_hide, written since 2026-12-15) go at the
        // first clean-up after the upgrade: "My requests" keeps every request as history; until then the page of
        // notifications leaves them out (pages/notifications.php NOTIFY_SKIP)
        q("DELETE FROM zs_web_notifications WHERE kind='req_hide' LIMIT 5000");
    }
}

// 7.12.2: a request of his that waits for the game host or for a decision made another way is looked at now (the pages
// of notifications and of "My requests")
function requests_look_mine(string $owner): void
{
    if (requests_ready() && val("SELECT 1 FROM zs_web_requests r JOIN zs_web_request_votes v ON v.request_id=r.id AND v.owner=UNHEX(?)
        WHERE r.state='open' OR (r.state='approved' AND r.result='') LIMIT 1", [$owner]) !== null) {
        requests_sync();
    }
}

// 7.12.2: whether the member's account sent or supports a request (the menu of the account keeps "My requests" after
// the players may no longer ask for maps, while he has one)
function requests_mine_any(string $owner): bool
{
    return requests_ready() && val('SELECT 1 FROM zs_web_request_votes WHERE owner=UNHEX(?) LIMIT 1', [$owner]) !== null;
}

// The note of the admin's tabs (Map rotation, Maps): the open requests of $kind for $sid, a link to decide them.
function requests_admin_note(int $sid, string $kind): string
{
    if (!requests_ready()) return '';
    $n = (int) val("SELECT COUNT(*) FROM zs_web_requests WHERE server_id=? AND kind=? AND state='open'", [$sid, $kind]);
    if (!$n) return '';
    return '<div class="note info request-note">' . site_icon(['coop'=>'teams', 'unrotate'=>'delete'][$kind] ?? 'upload') . ' ' . h(t('req_admin_note_' . $kind, $n))
        . ' <a href="' . h(url(['s'=>$sid, 'p'=>'moderate', 't'=>'requests', 'kind'=>$kind, 'fs'=>$sid])) . '">' . h(t('req_admin_open')) . '</a></div>';
}

// ---------------- the buttons ----------------

// The rotation's button of a map for this visitor ('' for none): an admin adds or removes it, a moderator (when
// mod_rotation) adds it, a player asks for it or supports the request of others. $in: the map is in the
// rotation (null: look); $request: requests_open_for()'s entry of the map (false: look).
function map_rotation_action(int $sid, string $name, ?bool $in = null, $request = false, string $class = ''): string
{
    if (all_servers_view() || !rotation_ready($sid)) return '';
    $in ??= rotation_has($sid, $name);
    if (is_admin()) return rotation_button($sid, $name, (string) rotation_catalog($sid)['revision'], $in);
    // 7.5.0: a map of the rotation: a player may ask to take it out (the map's own page, not the rows of a list)
    if ($in) return $request === false ? map_unrotate_action($sid, $name, $class) : '';
    if (!community_ready()) return '';
    $server = registered_servers()[$sid]['name'] ?? '';
    if (rotation_can_add()) {
        return rotation_texts() . '<form method="post" class="rotation-action' . ($class !== '' ? ' ' . $class : '') . '" data-rotation-add data-map="' . h($name) . '"'
            . ' data-title="' . h(t('rot_add_title')) . '" data-question="' . h(t('rot_add_question', $name, $server)) . '" data-ok="' . h(t('rot_add')) . '"'
            . ' action="' . h(url(['s'=>$sid, 'p'=>'community'])) . '">' . csrf_field()
            . '<input type="hidden" name="op" value="rotation_add">'
            . '<input type="hidden" name="name" value="' . h($name) . '"><input type="hidden" name="back" value="' . h(community_here()) . '">'
            . '<button class="btn small" name="action" value="add">' . site_icon('add') . ' ' . h(t('rot_add')) . '</button></form>';
    }
    if (!requests_ready() || !community_set('req_rotation') || community_viewer() === null) return '';
    if ($request === false) $request = requests_open_for($sid, 'rotation', [$name])[mb_strtolower($name, 'UTF-8')] ?? null;
    if (is_array($request) && $request['mine']) return request_badge('rotation', $request['votes']);
    return request_form($sid, 'rotation', $name, is_array($request) ? (int) $request['votes'] : 0, $server, $class);
}

// "Mark as coop" for a player on a map of Climb that is not coop ('' otherwise)
function map_coop_action(int $sid, string $name, string $kind, $request = false, string $class = ''): string
{
    if (all_servers_view() || $kind === 'coop' || !requests_ready() || !community_set('req_coop') || !coop_requests_on($sid)) return '';
    if (community_viewer() === null) return '';
    if ($request === false) $request = requests_open_for($sid, 'coop', [$name])[mb_strtolower($name, 'UTF-8')] ?? null;
    if (is_array($request) && $request['mine']) return request_badge('coop', $request['votes']);
    return request_form($sid, 'coop', $name, is_array($request) ? (int) $request['votes'] : 0, registered_servers()[$sid]['name'] ?? '', $class);
}

// 7.5.0: "Ask to take it out of the rotation" for a player on a map of the rotation ('' otherwise): a request of
// the kind unrotate that others support and an admin decides; the badge once asked
function map_unrotate_action(int $sid, string $name, string $class = ''): string
{
    if (!community_ready() || !requests_ready() || !social_ready('unrotate') || !community_set('req_unrotate') || community_viewer() === null) return '';
    $request = requests_open_for($sid, 'unrotate', [$name])[mb_strtolower($name, 'UTF-8')] ?? null;
    if (is_array($request) && $request['mine']) return request_badge('unrotate', $request['votes']);
    return request_form($sid, 'unrotate', $name, is_array($request) ? (int) $request['votes'] : 0, registered_servers()[$sid]['name'] ?? '', $class);
}

// the badge of a request's kind in the tables (Moderation, the player's requests)
function request_kind_badge(string $kind): string
{
    return '<span class="badge ' . (['coop'=>'warn', 'unrotate'=>'bad'][$kind] ?? 'info') . '">' . site_icon(['coop'=>'teams', 'unrotate'=>'delete', 'tele'=>'tele', 'telefix'=>'tele'][$kind] ?? 'upload')
        . ' ' . h(t('req_kind_' . $kind)) . '</span>';
}

function request_form(int $sid, string $kind, string $name, int $votes, string $server, string $class = ''): string
{
    $label = $votes > 0 ? t('req_support', $votes) : t('req_' . $kind . '_btn');
    $question = $votes > 0 ? t($kind === 'unrotate' ? 'req_support_question_unrotate' : 'req_support_question', $name) : t('req_' . $kind . '_question', $name, $server);
    return '<form method="post" class="rotation-action request-form' . ($class !== '' ? ' ' . $class : '') . '" data-request data-map="' . h($name) . '"'
        . ' data-title="' . h(t('req_' . $kind . '_title')) . '" data-question="' . h($question) . '"'
        . ' data-ok="' . h($votes > 0 ? t('req_support_ok') : t('req_send')) . '" action="' . h(url(['s'=>$sid, 'p'=>'community'])) . '">' . csrf_field()
        . '<input type="hidden" name="op" value="request"><input type="hidden" name="kind" value="' . $kind . '">'
        . '<input type="hidden" name="map" value="' . h($name) . '"><input type="hidden" name="back" value="' . h(community_here()) . '">'
        . '<button class="btn small" type="submit">' . site_icon(['coop'=>'teams', 'unrotate'=>'delete'][$kind] ?? 'upload') . ' ' . h($label) . '</button></form>';
}

// ---------------- notifications ----------------

// one notification for each of $owners (hex); inside the caller's transaction or alone. 7.8.0: only to the owners who
// receive its type (lib/notify_prefs.php: Account -> Privacy -> Notifications)
function notify(array $owners, string $kind, int $sid, string $target, string $detail = ''): void
{
    if (!notifications_ready() || !$owners) return;
    $owners = notify_filter($owners, $kind);
    if ($owners) notify_insert($owners, $kind, $sid, $target, $detail);
}

// 7.8.0: a notification of a kind that comes often (a rating, a favourite, a map put on a list, a map of the rotation):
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
    // 7.7.0: by e-mail too, to the members who chose the kind (lib/mail.php; never fails the action)
    if (function_exists('mail_notify')) mail_notify($owners, $kind, $sid, $target, $detail);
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
    // 7.12.2: a decision of a request leads to "My requests" (pages/my-requests.php), where the request stays as history
    $req = url(['p' => 'requests']);
    switch ((string) $n['kind']) {
        case 'req_ok_rotation': return ['check', t('nt_rot_ok', $map, $server), $req];
        case 'req_no_rotation': return ['reject', t('nt_rot_no', $map, $server) . $reason, $req];
        case 'req_failed_rotation': return ['ban', t('nt_rot_failed', $map, $server), $req];
        case 'req_ok_coop': return ['teams', t('nt_coop_ok', $map, $server), $req];
        case 'req_no_coop': return ['reject', t('nt_coop_no', $map, $server) . $reason, $req];
        case 'req_failed_coop': return ['ban', t('nt_coop_failed', $map, $server), $req];
        // 7.5.0: a map out of the rotation (approved: told once the game host removed it)
        case 'req_ok_unrotate': return ['check', t('nt_unrot_ok', $map, $server), $req];
        case 'req_no_unrotate': return ['reject', t('nt_unrot_no', $map, $server) . $reason, $req];
        case 'req_failed_unrotate': return ['ban', t('nt_unrot_failed', $map, $server), $req];
        // 7.13.0: teleports (approved: a version published in the editor; detail: the reason of a rejection)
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
        // 7.5.0: a list of maps the moderation hid or restored (target: its title, detail: "id|reason")
        case 'list_hide': case 'list_show':
            [$lid, $why] = array_pad(explode('|', $detail, 2), 2, '');
            $where = ctype_digit($lid) && $sid > 0 ? url(['s'=>$sid, 'p'=>'list', 'id'=>(int) $lid]) : '';
            return [$n['kind'] === 'list_hide' ? 'hidden' : 'check', t('nt_' . $n['kind'], $map) . ($n['kind'] === 'list_hide' && $why !== '' ? ' ' . t('blocked_reason', $why) : ''), $where];
        // 7.5.0: the difficulty of a map set from the players' votes (lib/social.php tier_reviews_sync; detail: the level)
        case 'tier_set': return ['difficulty', t('nt_tier_set', $map, tier_name((int) $detail), $server), $link !== '' ? $link . '#tier-vote' : ''];
        // 7.5.0: a decision about the player's run the game applied (lib/run_review.php run_notices_sync; detail: run|ms|who|reason)
        case 'run_ok': case 'run_no':
            [$runId, $ms, $who, $why] = array_pad(explode('|', $detail, 4), 4, '');
            $mod = str_starts_with($who, 'mod:') ? (int) substr($who, 4) : 0;
            $by = $mod > 0 ? t('run_nt_by_mod', (member_names([$mod])[$mod] ?? '') ?: '#' . $mod) : t('run_nt_by_admin');
            return [$n['kind'] === 'run_ok' ? 'check' : 'reject', t('nt_' . $n['kind'], fmt_ms((int) $ms), $map, $server, $by)
                . ($n['kind'] === 'run_no' && $why !== '' ? ' ' . t('blocked_reason', $why) : ''),
                ctype_digit($runId) && $sid > 0 ? url(['s'=>$sid, 'p'=>'run', 'run'=>(int) $runId]) : ''];
        // 7.5.0: what a followed player did, and a time of the member's own another player beat (lib/follows.php)
        case 'fw_climb': case 'fw_upload': case 'fw_rank': case 'fw_ach': case 'my_beaten':
            return follow_notify_view($n, $server);
        // 7.5.0: an admin decided a package the member sent (lib/uploads.php uploads_tell; target: the package,
        // detail: its maps in the rotation, as files only and rejected)
        case 'up_done': return ['upload', t('nt_up_done', $server, upload_done_text($detail)), url(['p'=>'account', 'tab'=>'uploads'])];
        case 'unblock_rate': return ['unlock', t('nt_unblock_rate'), ''];
        case 'unblock_fav': return ['unlock', t('nt_unblock_fav'), ''];
        // 7.5.3: the chat of the website (lib/webchat.php; detail "until|reason", @flood: the flood guard's own)
        case 'block_chat':
            [$until, $why] = array_pad(explode('|', $detail, 2), 2, '');
            if ($why === '@flood') $why = t('chat_flood_why');
            return ['ban', t('nt_block_chat', (int) $until >= COMMUNITY_FOREVER ? t('nt_forever') : community_date((int) $until))
                . ($why !== '' ? ' ' . t('blocked_reason', $why) : ''), ''];
        case 'unblock_chat': return ['unlock', t('nt_unblock_chat'), ''];
    }
    // 7.6.0: comments, friends, reports of contents, warnings and mutes (lib/people.php social_notify_view)
    if (function_exists('social_notify_view') && ($view = social_notify_view($n)) !== null) return $view;
    // 7.8.0: ratings, favourites, lists, packages and the rotation (lib/notify_events.php)
    if (function_exists('notify_events_view') && ($view = notify_events_view($n)) !== null) return $view;
    return ['flag', (string) $n['kind'], $link];
}

// 7.5.0: the colour of a notification: good news green, a refusal or a block red, a failure of the game host amber;
// everything else (what the followed players did, a vote decided, a package installed) neutral
function notify_tone(string $kind): string
{
    // 7.8.0: a rating, a favourite or a map put on a list is good news; a map out of the rotation a warning; a package
    // removed bad news
    if (str_starts_with($kind, 'req_ok') || str_starts_with($kind, 'unblock') || str_starts_with($kind, 'rate_') || str_starts_with($kind, 'fav_')
        || in_array($kind, ['mod_restore', 'mod_approve', 'list_show', 'run_ok', 'cmt_approved', 'fr_accepted', 'crep_removed', 'crep_handled', 'list_add',
        'rot_added'], true)) return 'ok';
    if (str_starts_with($kind, 'req_failed') || in_array($kind, ['cmt_edited', 'rot_removed'], true)) return 'warn';
    if (str_starts_with($kind, 'req_no') || str_starts_with($kind, 'block_') || in_array($kind, ['mod_hide', 'list_hide', 'run_no', 'cmt_removed', 'warn', 'pm_removed',
        'up_removed'], true)) return 'bad';
    return 'info';
}
