<?php
// The requests of the players: a map for the rotation of a server or out of it, the kind of a map of Climb (coop, nade,
// normal). A player asks (in the window of a map, lib/map_change.php) and others support the same request; a moderator or an
// admin decides, and every player of the request hears of the decision in his notifications (lib/notify.php). Moderators (when
// the admin lets them) and admins do it at once, without a request. Tables: tools/community.sql; without them the site has
// none of this.
declare(strict_types=1);

const REQUEST_KINDS = ['rotation', 'coop'];
// the requests about the kind of a map of Climb: what it shall be. They share the switches of Admin -> Community and their words
const REQUEST_MARKS = ['coop', 'nade', 'normal'];
// the kinds a map of Climb has in the game (/climb_type)
const CLIMB_KINDS = ['normal', 'nade', 'coop', 'broken'];
// a map whose request was rejected cannot be asked for again for this many days (moderators and admins can)
const REQUEST_COOLDOWN_DAYS = 7;
// decided requests and their supporters: how long they are kept (community_gc)
const REQUEST_KEEP_DAYS = 365;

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

// ---------------- who may do what ----------------

// an admin, or a moderator when the admin lets moderators change the rotation
function rotation_can_add(): bool
{
    if (is_admin()) return true;
    return community_ready() && community_set('mod_rotation') && community_role() === 'moderator';
}

// the kind of a map of Climb
function coop_can_decide(): bool
{
    if (is_admin()) return true;
    return community_ready() && community_set('mod_coop') && community_role() === 'moderator';
}

// the players may ask for maps (a kind of request is on): their requests have a page of their own.
// Asking to take a map out of the rotation counts too, when the database takes it (request_kinds)
function requests_offered(): bool
{
    if (!requests_ready()) return false;
    $s = community_settings();
    return $s['req_rotation'] || $s['req_coop'] || ($s['req_unrotate'] && in_array('unrotate', request_kinds(), true));
}

// the kinds of requests the database takes ('unrotate': to take a map out of the rotation, tools/community.sql; 'nade' and
// 'normal' came with 7.29.0, tools/tele.sql)
function request_kinds(): array
{
    $kinds = social_ready('unrotate') ? ['rotation', 'unrotate', 'coop'] : REQUEST_KINDS;
    if (social_ready('marks')) array_push($kinds, 'nade', 'normal');
    // the teleports of a map (lib/tele.php): made by the editor, decided by an admin there
    return tele_requests_ready() ? array_merge($kinds, ['tele', 'telefix']) : $kinds;
}

// the request asks for a kind of map (coop, nade, normal)
function request_is_mark(string $kind): bool
{
    return in_array($kind, REQUEST_MARKS, true);
}

// the words $what of a request of $kind about $name (sent, supported, approved, confirm): those about the kind of a map share them
function request_text(string $what, string $kind, string $name, ...$more): string
{
    return request_is_mark($kind) ? t('req_' . $what . '_mark', $name, climb_kind_word($kind), ...$more) : t('req_' . $what . '_' . $kind, $name, ...$more);
}

function request_can_decide(string $kind): bool
{
    // taking a map out of the rotation is an admin's decision (moderators see that)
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
    return rotation_index($sid)['maps'] !== [];
}

// the rotation of $sid has $map (the letter case aside)
function rotation_has(int $sid, string $map): bool
{
    return rotation_map_name($sid, $map) !== null;
}

// Climb runs on $sid and its decisions reach the game (the kind of a map is one of them)
function coop_requests_on(int $sid): bool
{
    $mode = registered_servers()[$sid]['mode'] ?? 'mixed';
    return in_array($mode, ['climb', 'mixed'], true) && climb_ready() && has_table('zs_climb_decisions')
        && has_column('zs_climb_decisions', 'map_name');
}

// the maps of $sid have a kind the website may change: its decisions reach the game and the game takes them ([Climb] ReviewSource)
function climb_marks_on(int $sid): bool
{
    static $memo = [];
    return $memo[$sid] ??= coop_requests_on($sid) && climb_web_edits($sid);
}

// the kind of a map of Climb on $sid (normal, nade, coop, broken) and its name as the statistics have it
function climb_map_kind(int $sid, string $map): ?array
{
    if (!climb_ready()) return null;
    $r = row('SELECT map_name, kind FROM zs_climb_maps WHERE server_id=? AND map_name=?', [$sid, $map]);
    return $r === null ? null : ['name'=>(string) $r['map_name'], 'kind'=>(string) $r['kind']];
}

// The kind of any map of $sid, also of one nobody played yet (the game has it as normal), and its name for a decision. Null: the
// server does not have the map, or its name is longer than the decisions hold.
function climb_map_mark(int $sid, string $map): ?array
{
    $climb = climb_map_kind($sid, $map);
    if ($climb !== null) return $climb;
    $name = community_map_name($sid, $map);
    return $name === null || mb_strlen($name) > 64 ? null : ['name'=>$name, 'kind'=>'normal'];
}

// the kinds of these maps of $sid that are not normal: [lower-case name => kind]
function climb_map_kinds(int $sid, array $names): array
{
    if (!$names || !coop_requests_on($sid)) return [];
    $out = [];
    foreach (array_chunk(array_values(array_unique($names)), 500) as $chunk) {
        foreach (rows("SELECT map_name, kind FROM zs_climb_maps WHERE server_id=? AND kind<>'normal' AND map_name IN ("
            . implode(',', array_fill(0, count($chunk), '?')) . ')', array_merge([$sid], $chunk)) as $r) {
            $out[mb_strtolower((string) $r['map_name'], 'UTF-8')] = (string) $r['kind'];
        }
    }
    return $out;
}

function climb_kind_word(string $kind): string
{
    return in_array($kind, CLIMB_KINDS, true) ? t('climb_kind_' . $kind) : $kind;
}

// the label of a map's kind with what it means; '' for null, and for a normal one unless $normal
function climb_kind_label(?string $kind, bool $normal = false, string $class = 'mode'): string
{
    if ($kind === null || !in_array($kind, CLIMB_KINDS, true) || ($kind === 'normal' && !$normal)) return '';
    return '<span class="' . $class . '" title="' . h(t('mc_' . $kind . '_text')) . '">' . ($kind === 'normal' ? '' : site_icon(request_icon($kind)) . ' ') . h(climb_kind_word($kind)) . '</span>';
}

// Gives $name (as climb_map_mark has it) the kind $kind at once: an admin, a moderator (mod_coop), an approved request. The
// players who asked for just that hear of it. The number of the decision for the game.
function climb_mark_set(int $sid, string $name, string $kind, array $actor): int
{
    $decision = climb_decision_add($sid, 'kind', $name, $kind, $actor[2] . ($actor[0] === 'admin' ? '' : ' (mod)'));
    if (request_is_mark($kind)) requests_close_for($sid, $kind, $name, $actor, 'd' . $decision);
    return $decision;
}

// one decision for the game (zs_climb_decisions, as the admin's tab "Maps" sends them): its id
function climb_decision_add(int $sid, string $action, string $map, string $value, string $who): int
{
    q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, 0, ?, NULL, ?, ?, ?)',
        [$sid, $action, mb_substr($who, 0, 64), $map, $value]);
    return (int) db()->lastInsertId();
}

// ---------------- the requests ----------------

// The open requests for these maps of $sid: [lower-case name => [kind => ['id', 'votes', 'mine']]].
function requests_open_for(int $sid, array $names): array
{
    if (!requests_ready() || !$names) return [];
    $viewer = community_viewer();
    $owner = $viewer['owner'] ?? str_repeat('0', 64);
    $targets = array_values(array_unique(array_map(static fn($n) => mb_strtolower((string) $n, 'UTF-8'), $names)));
    $kinds = "'" . implode("','", request_kinds()) . "'";
    $out = [];
    foreach (array_chunk($targets, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (rows("SELECT r.id, r.kind, r.target, COUNT(*) AS votes, MAX(v.owner=UNHEX(?)) AS mine FROM zs_web_requests r
            JOIN zs_web_request_votes v ON v.request_id=r.id WHERE r.server_id=? AND r.kind IN ($kinds) AND r.state='open' AND r.target IN ($in)
            GROUP BY r.id, r.kind, r.target", array_merge([$owner, $sid], $chunk)) as $r) {
            $out[(string) $r['target']][(string) $r['kind']] = ['id'=>(int) $r['id'], 'votes'=>(int) $r['votes'], 'mine'=>(int) $r['mine'] === 1];
        }
    }
    return $out;
}

// how many requests of players a map has open ($asked: its entry of requests_open_for)
function requests_votes(array $asked): int
{
    return array_sum(array_column($asked, 'votes'));
}

// the badge of a map with open requests: how many, what they are about under the pointer, and whether one of them is the viewer's
function requests_badge(array $asked): string
{
    $n = requests_votes($asked);
    if (!$n) return '';
    $what = [];
    foreach ($asked as $kind => $r) $what[] = t('req_kind_' . $kind) . ': ' . fmt_num($r['votes']);
    $mine = in_array(true, array_column($asked, 'mine'), true);
    return '<span class="badge ' . ($mine ? 'info' : 'warn') . '" title="' . h(implode(' · ', $what)) . '">' . h(request_badge_text($n, $mine)) . '</span>';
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
// folders that the rotation does not have yet, for a kind of map one that is not of it yet (played or not).
function request_map(int $sid, string $kind, string $map): string
{
    // a map of the rotation, by the name the rotation has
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
    if (!climb_marks_on($sid)) throw new CommunityRefusal(404, t('req_no_marks'));
    $climb = climb_map_mark($sid, $map);
    if ($climb === null) throw new CommunityRefusal(404, t('fav_no_map'));
    if ($climb['kind'] === $kind) throw new CommunityRefusal(409, t('req_is_mark', climb_kind_word($kind)));
    return $climb['name'];
}

// A player asks for $map (or supports the open request of another player): the request's state for the page.
function request_make(int $sid, string $kind, string $map): array
{
    $viewer = community_viewer();
    if ($viewer === null) throw new CommunityRefusal(401, t('req_signin'));
    if (!requests_ready()) throw new CommunityRefusal(503, t('community_off'));
    // a request of teleports comes with its proposal from the editor (tele_propose)
    if (!in_array($kind, request_kinds(), true) || $kind === 'tele' || $kind === 'telefix') throw new CommunityRefusal(400, t('failed'));
    $s = community_settings();
    if (!$s[request_is_mark($kind) ? 'req_coop' : 'req_' . $kind]) throw new CommunityRefusal(403, t('req_off'));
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
        return ['id'=>$id, 'votes'=>$votes, 'message'=>$added ? request_text($votes > 1 ? 'supported' : 'sent', $kind, $name) : t('req_already')];
    });
}

function request_badge_text(int $votes, bool $mine): string
{
    return $mine ? ($votes > 1 ? t('req_badge_mine_n', $votes) : t('req_badge_mine')) : t('req_badge_n', $votes);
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
            // the proposals of the request are rejected with it (lib/tele.php)
            if ($kind === 'tele' || $kind === 'telefix') tele_request_closed($id, 'rejected');
            community_log($actor, 'request_no', null, $sid, $kind, (string) $r['target'], $name . ($reason !== '' ? ' · ' . $reason : ''));
            return t('req_rejected_one', $name);
        }
        // teleports are approved by publishing them in the editor of the map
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
        $climb = climb_map_mark($sid, $name);
        if ($climb === null) throw new CommunityRefusal(404, t('fav_no_map'));
        if ($climb['kind'] === $kind) {
            requests_close_for($sid, $kind, $climb['name'], $actor, '', 'ok');
            return t('req_was_done', $name);
        }
        climb_mark_set($sid, $climb['name'], $kind, $actor);
        return request_text('approved', $kind, $name);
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
        $entry = rotation_log_entry($dir, $catalog, $job) + ['job'=>$id];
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

// takes $name out of the rotation of $sid (an admin, an approved request): the removal of Admin -> Maplist (it waits
// ROTATION_UNDO_SECONDS in the game host's inbox; "Restore" cancels it) and its log. One job a request: the
// decision's transaction may run again. The job's id.
function rotation_remove_map(int $sid, string $name, array $actor, int $request = 0, int $votes = 0): string
{
    $dir = rotation_dir($sid);
    $catalog = rotation_catalog($sid);
    if (!$dir || !$catalog) throw new DomainException(rot_label('This server has no rotation the website changes.', 'Ten serwer nie ma rotacji zmienianej przez stronę.'));
    $id = $request > 0 ? request_job_id($sid, $request) : null;
    if ($id === null || !rotation_job_known($dir, $id)) {
        $job = ['action'=>'remove', 'revision'=>(string) $catalog['revision'], 'name'=>$name, 'not_before'=>time() + ROTATION_UNDO_SECONDS];
        $id = rotation_queue($dir, $job, $id);
        $entry = rotation_log_entry($dir, $catalog, $job) + ['job'=>$id];
        if ($request > 0) $entry += ['request'=>$request, 'votes'=>$votes];
        if ($actor[0] !== 'admin') $entry['who'] = $actor[2] . ' (mod)';
        rotation_log($sid, $entry);
    }
    return $id;
}

// the job of approved request $request: the same for each run of its decision's transaction, and with the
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
function requests_sync(): void
{
    if (!requests_ready()) return;
    $now = time();
    foreach (array_keys(registered_servers()) as $sid) {
        $sid = (int) $sid;
        try {
            // the senders of the maps that came into or went out of the rotation (lib/notify_events.php)
            rotation_watch($sid);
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
                // the requests to take a map out: done another way (the map left the rotation), done by their removal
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
                $marks = "'" . implode("','", array_intersect(REQUEST_MARKS, request_kinds())) . "'";
                // a map without a row of Climb is a normal one. The engine's tables and these may have been made with other
                // default collations
                foreach (rows("SELECT r.name, r.kind, m.kind AS now FROM zs_web_requests r LEFT JOIN zs_climb_maps m ON m.server_id=r.server_id
                    AND m.map_name=r.name COLLATE utf8mb4_general_ci WHERE r.server_id=? AND r.kind IN ($marks) AND r.state='open'", [$sid]) as $r) {
                    if ((string) ($r['now'] ?? 'normal') === (string) $r['kind']) requests_close_for($sid, (string) $r['kind'], (string) $r['name'], null, '', 'ok');
                }
                foreach (rows("SELECT r.id, r.name, r.kind, d.result FROM zs_web_requests r JOIN zs_climb_decisions d ON d.id=CAST(SUBSTRING(r.job,2) AS UNSIGNED)
                    WHERE r.server_id=? AND r.kind IN ($marks) AND r.state='approved' AND r.result='' AND r.job LIKE 'd%' AND r.decided_at>?
                    AND d.applied_at IS NOT NULL", [$sid, $now - REQUEST_RESULT_DAYS * 86400]) as $r) {
                    $result = (string) $r['result'];
                    if (str_starts_with($result, 'ok')) q("UPDATE zs_web_requests SET result='ok' WHERE id=?", [(int) $r['id']]);
                    else request_failed((int) $r['id'], $sid, (string) $r['kind'], (string) $r['name'], $result);
                }
            }
            // the runners hear of the decisions the game applied to their runs (lib/run_review.php)
            if (has_table('zs_climb_decisions')) run_notices_sync($sid);
            // a difficulty set from the players' votes: its voters hear of it once the game applied it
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
                    default => request_is_mark($kind) && (climb_map_kind($sid, $name)['kind'] ?? 'normal') === $kind,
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
        // a proposal of teleports whose request is gone or decided waits for nobody
        if (tele_ready()) q("UPDATE zs_web_tele_sets SET state='superseded' WHERE state='proposed'
            AND NOT EXISTS (SELECT 1 FROM zs_web_requests r WHERE r.id=zs_web_tele_sets.request_id AND r.state='open')");
        requests_sync();
    }
    if (community_ready() && has_table('zs_web_notifications')) {
        for ($i = 0; $i < 10 && q('DELETE FROM zs_web_notifications WHERE (seen>0 AND seen<?) OR created<? LIMIT 5000',
            [$now - NOTIFY_KEEP_SEEN_DAYS * 86400, $now - NOTIFY_KEEP_DAYS * 86400])->rowCount() === 5000; $i++);
        // rows of kind req_hide are the marks of an older release, no notifications: gone at the first clean-up
        q("DELETE FROM zs_web_notifications WHERE kind='req_hide' LIMIT 5000");
    }
}

// a request of his that waits for the game host or for a decision made another way is looked at now (the pages
// of notifications and of "My requests")
function requests_look_mine(string $owner): void
{
    if (requests_ready() && val("SELECT 1 FROM zs_web_requests r JOIN zs_web_request_votes v ON v.request_id=r.id AND v.owner=UNHEX(?)
        WHERE r.state='open' OR (r.state='approved' AND r.result='') LIMIT 1", [$owner]) !== null) {
        requests_sync();
    }
}

// whether the member's account sent or supports a request (the menu of the account keeps "My requests" after
// the players may no longer ask for maps, while he has one)
function requests_mine_any(string $owner): bool
{
    return requests_ready() && val('SELECT 1 FROM zs_web_request_votes WHERE owner=UNHEX(?) LIMIT 1', [$owner]) !== null;
}

// The note of the admin's tabs (Map rotation, Maps): the open requests of $kind for $sid ('marks': those about the kind of a
// map), a link to decide them.
function requests_admin_note(int $sid, string $kind): string
{
    if (!requests_ready()) return '';
    $kinds = $kind === 'marks' ? array_values(array_intersect(REQUEST_MARKS, request_kinds())) : [$kind];
    $n = (int) val("SELECT COUNT(*) FROM zs_web_requests WHERE server_id=? AND kind IN (" . implode(',', array_fill(0, count($kinds), '?')) . ") AND state='open'",
        array_merge([$sid], $kinds));
    if (!$n) return '';
    return '<div class="note info request-note">' . site_icon($kind === 'marks' ? 'maps' : request_icon($kind)) . ' ' . h(t('req_admin_note_' . $kind, $n))
        . ' <a href="' . h(url(['s'=>$sid, 'p'=>'moderate', 't'=>'requests', 'kind'=>$kind, 'fs'=>$sid])) . '">' . h(t('req_admin_open')) . '</a></div>';
}

// the icon of a request's kind, and of the kind of a map it asks for (site_icon)
function request_icon(string $kind): string
{
    return ['rotation'=>'add', 'unrotate'=>'delete', 'coop'=>'teams', 'nade'=>'nade', 'normal'=>'climbers', 'broken'=>'ban', 'tele'=>'tele', 'telefix'=>'tele'][$kind] ?? 'maps';
}

// the badge of a request's kind in the tables (Moderation, the player's requests)
function request_kind_badge(string $kind): string
{
    return '<span class="badge ' . ($kind === 'unrotate' ? 'bad' : (request_is_mark($kind) ? 'warn' : 'info')) . '">' . site_icon(request_icon($kind))
        . ' ' . h(t('req_kind_' . $kind)) . '</span>';
}
