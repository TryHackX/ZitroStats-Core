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

// the players may ask for maps (a kind of request is on): their requests have a page of their own
function requests_offered(): bool
{
    if (!requests_ready()) return false;
    $s = community_settings();
    return $s['req_rotation'] || $s['req_coop'];
}

function request_can_decide(string $kind): bool
{
    return $kind === 'rotation' ? rotation_can_add() : coop_can_decide();
}

// the actor of an action of the rotation or of a request: [type, owner hex or null, name]
function request_actor(): array
{
    if (is_admin()) return ['admin', null, admin_name()];
    return community_actor();
}

// $sid has a rotation the website changes (its folder and its catalog)
function rotation_ready(int $sid): bool
{
    return rotation_dir($sid) !== null && (bool) rotation_catalog($sid);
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

// the open requests this visitor may decide (the badge of the moderation's menu entry and tab)
function requests_open_count(): int
{
    static $n;
    if ($n !== null) return $n;
    if (!requests_ready()) return $n = 0;
    $kinds = array_values(array_filter(REQUEST_KINDS, 'request_can_decide'));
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
    if (!in_array($kind, REQUEST_KINDS, true)) throw new CommunityRefusal(400, t('failed'));
    $s = community_settings();
    if (!$s[$kind === 'rotation' ? 'req_rotation' : 'req_coop']) throw new CommunityRefusal(403, t('req_off'));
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
        $message = !$added ? t('req_already') : t($votes > 1 ? 'req_supported' : ($kind === 'rotation' ? 'req_sent_rotation' : 'req_sent_coop'), $name);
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
    return '<span class="badge info request-badge" title="' . h(t('req_wait_hint')) . '">' . site_icon($kind === 'coop' ? 'teams' : 'pending') . ' '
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
            community_log($actor, 'request_no', null, $sid, $kind, (string) $r['target'], $name . ($reason !== '' ? ' · ' . $reason : ''));
            return t('req_rejected_one', $name);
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
    $id = $request > 0 ? substr(hash('sha256', ZS_ROOT . '|request|' . $sid . '|' . $request), 0, 32) : null;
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
            // an approved request whose result never came (the game host gone, its job lost) fails at last, unless
            // the map got what was asked for anyway
            foreach (rows("SELECT id, kind, name FROM zs_web_requests WHERE server_id=? AND state='approved' AND result=''
                AND decided_at<=? LIMIT 200", [$sid, $now - REQUEST_RESULT_DAYS * 86400]) as $r) {
                $kind = (string) $r['kind'];
                $name = (string) $r['name'];
                $done = $kind === 'rotation' ? rotation_ready($sid) && rotation_has($sid, $name) : (climb_map_kind($sid, $name)['kind'] ?? '') === 'coop';
                if ($done) q("UPDATE zs_web_requests SET result='ok' WHERE id=?", [(int) $r['id']]);
                else request_failed((int) $r['id'], $sid, $kind, $name, 'No result from the game server in ' . REQUEST_RESULT_DAYS . ' days');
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
    }
}

// The note of the admin's tabs (Map rotation, Maps): the open requests of $kind for $sid, a link to decide them.
function requests_admin_note(int $sid, string $kind): string
{
    if (!requests_ready()) return '';
    $n = (int) val("SELECT COUNT(*) FROM zs_web_requests WHERE server_id=? AND kind=? AND state='open'", [$sid, $kind]);
    if (!$n) return '';
    return '<div class="note info request-note">' . site_icon($kind === 'coop' ? 'teams' : 'upload') . ' ' . h(t('req_admin_note_' . $kind, $n))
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
    if ($in || !community_ready()) return '';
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

function request_form(int $sid, string $kind, string $name, int $votes, string $server, string $class = ''): string
{
    $label = $votes > 0 ? t('req_support', $votes) : t($kind === 'rotation' ? 'req_rotation_btn' : 'req_coop_btn');
    $question = $votes > 0 ? t('req_support_question', $name) : t($kind === 'rotation' ? 'req_rotation_question' : 'req_coop_question', $name, $server);
    return '<form method="post" class="rotation-action request-form' . ($class !== '' ? ' ' . $class : '') . '" data-request data-map="' . h($name) . '"'
        . ' data-title="' . h(t($kind === 'rotation' ? 'req_rotation_title' : 'req_coop_title')) . '" data-question="' . h($question) . '"'
        . ' data-ok="' . h($votes > 0 ? t('req_support_ok') : t('req_send')) . '" action="' . h(url(['s'=>$sid, 'p'=>'community'])) . '">' . csrf_field()
        . '<input type="hidden" name="op" value="request"><input type="hidden" name="kind" value="' . $kind . '">'
        . '<input type="hidden" name="map" value="' . h($name) . '"><input type="hidden" name="back" value="' . h(community_here()) . '">'
        . '<button class="btn small" type="submit">' . site_icon($kind === 'rotation' ? 'upload' : 'teams') . ' ' . h($label) . '</button></form>';
}

// ---------------- notifications ----------------

// one notification for each of $owners (hex); inside the caller's transaction or alone
function notify(array $owners, string $kind, int $sid, string $target, string $detail = ''): void
{
    if (!notifications_ready() || !$owners) return;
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
    switch ((string) $n['kind']) {
        case 'req_ok_rotation': return ['check', t('nt_rot_ok', $map, $server), $link];
        case 'req_no_rotation': return ['reject', t('nt_rot_no', $map, $server) . $reason, $link];
        case 'req_failed_rotation': return ['ban', t('nt_rot_failed', $map, $server), $link];
        case 'req_ok_coop': return ['teams', t('nt_coop_ok', $map, $server), $link];
        case 'req_no_coop': return ['reject', t('nt_coop_no', $map, $server) . $reason, $link];
        case 'req_failed_coop': return ['ban', t('nt_coop_failed', $map, $server), $link];
        // what the moderation did to the player's ratings: one rating by its name, several by their number
        case 'mod_hide': case 'mod_restore': case 'mod_approve':
            $many = (int) $detail > 1 || $map === '';
            $word = substr((string) $n['kind'], 4);
            return [$word === 'hide' ? 'ban' : 'check', $many ? t('nt_' . $word . '_n', max(1, (int) $detail)) : t('nt_' . $word, $map), url(['p'=>'account'])];
        case 'block_rate': case 'block_fav':
            [$until, $why] = array_pad(explode('|', $detail, 2), 2, '');
            $when = (int) $until >= COMMUNITY_FOREVER ? t('nt_forever') : community_date((int) $until);
            return ['ban', t($n['kind'] === 'block_rate' ? 'nt_block_rate' : 'nt_block_fav', $when) . ($why !== '' ? ' ' . t('blocked_reason', $why) : ''), url(['p'=>'account'])];
        case 'unblock_rate': return ['unlock', t('nt_unblock_rate'), ''];
        case 'unblock_fav': return ['unlock', t('nt_unblock_fav'), ''];
    }
    return ['flag', (string) $n['kind'], $link];
}
