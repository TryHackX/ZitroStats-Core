<?php
declare(strict_types=1);

const RUN_ROUTE_ACTIONS = ['tp_on','tp_off','wall_on','wall_off','vel_on','vel_off','spawncheck','routecheck'];

// The first track is the run being reviewed. Other tracks may be comparisons from the same map.
function replay_approval(array $tracks): string
{
    $id=(int)($tracks[0]['run'] ?? 0);
    if (!$id || !is_admin() || !has_table('zs_climb_decisions')) return '';
    $r=row('SELECT status,player_name FROM zs_climb_runs WHERE server_id=? AND run_id=?',[server_id(),$id]);
    if (!$r || $r['status']!=='pending') return '';
    $wait=val('SELECT 1 FROM zs_climb_decisions WHERE server_id=? AND run_id=? AND applied_at IS NULL LIMIT 1',[server_id(),$id]);
    if ($wait) return '<div class="rp-review" role="status">'.h(t('adm_already_sent')).'</div>';
    return '<form class="rp-review" data-replay-review data-error="'.h(t('failed')).'" method="post" action="'
        .h(url(['p'=>'admin','a'=>'replay'])).'">'.csrf_field().'<input type="hidden" name="run" value="'.$id.'">'
        .'<button class="primary ok" type="submit">'.h(t('adm_approve').' #'.$id.' · '.$r['player_name']).'</button>'
        .'<span role="status" aria-live="polite"></span></form>';
}

// the review of a waiting run says when its replay cannot show grenades, kits, grenade boxes and flags: the
// server's demo has not reached the website yet (the server cuts it out once the map changes, then sends it), or the
// server was not recording. replay.js hides the first note once the viewer has loaded the demo.
function run_demo_note(array $r, string $refresh): string
{
    $run = (int) ($r['run_id'] ?? 0);
    if ($run < 1 || ($r['status'] ?? '') !== 'pending' || !has_table('zs_climb_demos') || !function_exists('has_demo')) return '';
    if (has_demo($run)) return '';
    if (empty($r['demo'])) {
        return '<div class="decision-pending demo-wait"><div role="status">' . site_icon('warn') . '<div><strong>'
            . h(t('demo_none_title')) . '</strong><span>' . h(t('demo_none_text')) . '</span></div></div></div>';
    }
    return '<div class="decision-pending demo-wait" data-demo-wait="' . $run . '"><div role="status">' . site_icon('warn')
        . '<div><strong>' . h(t('demo_wait_title')) . '</strong><span>' . h(t('demo_wait_text')) . '</span></div></div>'
        . '<a class="btn" href="' . h($refresh) . '">' . site_icon('reset') . h(t('demo_wait_refresh')) . '</a></div>';
}

// A single run can be open in several viewers and in the review panel at once.
// $asMod: a moderator of runs (lib: run_mod_on) approves or rejects a waiting run, never one of their own.
function queue_run_decision(int $id,string $action,string $reason,bool $onlyPending=false,bool $asMod=false): array
{
    if ($asMod) {
        if (is_admin() || !run_mod_on() || community_role()!=='moderator') return [403,t('mod_denied')];
        if (!in_array($action,['approve','reject'],true)) return [400,t('adm_bad_action')];
        $onlyPending=true;
    } elseif (!is_admin()) return [403,t('form_expired')];
    if ($id<1 || !in_array($action,array_merge(['approve','reject','delete','recheck'],RUN_ROUTE_ACTIONS),true)) return [400,t('adm_bad_action')];
    $sid=server_id();
    // [Climb] ReviewSource = game: the game would refuse every one of them
    if (!climb_web_edits($sid)) return [409,t($asMod ? 'run_mod_game_only' : 'review_game_only')];
    $lock='zs-review-'.substr(hash('sha256',cfg('db')['name'].'/'.$sid.'/'.$id),0,48);
    if ((int)val('SELECT GET_LOCK(?,2)',[$lock])!==1) return [503,t('failed')];
    try {
        $run=row('SELECT status,decided_at,account_id'.(has_column('zs_climb_runs','squad') ? ',squad' : '').' FROM zs_climb_runs WHERE server_id=? AND run_id=?',[$sid,$id]);
        if (!$run) return [404,t('no_run')];
        $status=$run['status'];
        if ($action==='recheck' && ($status!=='approved' || !empty($run['decided_at']))) return [409,t('review_changed')];
        if (($onlyPending && $status!=='pending') || ($action==='approve' && $status==='approved') || ($action==='reject' && $status==='rejected'))
            return [409,t('review_changed')];
        if (val('SELECT 1 FROM zs_climb_decisions WHERE server_id=? AND run_id=? AND applied_at IS NULL LIMIT 1',[$sid,$id]))
            return [409,t('adm_already_sent')];
        if ($asMod && run_is_own($run)) return [403,t('run_mod_own')];
        insert_decision($id,$action,$reason,null,null,$asMod ? decision_actor() : null);
        return [202,t(in_array($action,RUN_ROUTE_ACTIONS,true) ? 'sent_route_label' : 'adm_sent_'.$action,$id)];
    } finally { val('SELECT RELEASE_LOCK(?)',[$lock]); }
}

// One decision for the game (zs_climb_decisions), by $who: the login of an admin (the default) or
// "mod:#<member number>" of a moderator (short, ASCII, kept when the name changes). The game writes "web:" and $who
// as the decider of a run. The panel and the moderation both queue runs.
function insert_decision(int $run, string $action, string $reason, ?string $map, ?string $value, ?string $who = null): int
{
    $who ??= admin_name();
    if ($map !== null && has_column('zs_climb_decisions', 'map_name')) {
        q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [server_id(), $run, $action, $reason === '' ? null : $reason, $who, $map, $value]);
    } else {
        q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin) VALUES (?, ?, ?, ?, ?)',
            [server_id(), $run, $action, $reason === '' ? null : $reason, $who]);
    }
    return (int) db()->lastInsertId();
}

// Where an admin goes after a verdict about a run (approve, reject, delete): 'list' - back to the runs that wait, 'run' -
// the run stays open. One choice for the whole site, set on the page of the rule (a=rules).
const REVIEW_AFTER = ['list', 'run'];

function review_after(): string
{
    $after = read_json_file(site_state_path('reviews.json'), [], 3)['after'] ?? null;
    return in_array($after, REVIEW_AFTER, true) ? $after : 'list';
}

// ---------------- the rule of the reviews: which runs wait for an admin (its page: pages/review_policy.php) ----------------

const REVIEW_POLICY_MODES = ['manual','top1','top3','legacy'];

function review_policy_seconds(int $ticks): string
{
    return rtrim(rtrim(number_format(ticks_ms($ticks) / 1000, 3, '.', ''), '0'), '.');
}

function review_policy_summary(string $value): string
{
    [$mode,$ticks] = array_pad(explode(':',$value,2),2,'0');
    if (!in_array($mode, REVIEW_POLICY_MODES, true)) return $value;
    $label = t('review_mode_'.$mode);
    if ($mode === 'top1' || $mode === 'top3') {
        $label .= ' · '.t('review_window_summary',review_policy_seconds((int)$ticks));
    }
    return $label;
}

function review_policy_active(int $sid): ?array
{
    foreach (['climb_review_mode','climb_protection_ticks','climb_review_web'] as $column) {
        if (!has_column('zs_server',$column)) return null;
    }
    $row = row('SELECT climb_review_mode mode,climb_protection_ticks ticks,climb_review_web editable FROM zs_server WHERE server_id=?',[$sid]);
    return $row && in_array($row['mode'],REVIEW_POLICY_MODES,true) ? $row : null;
}

// ---------------- who decided a run; the moderators of runs; the runner told ----------------

// the moderators approve and reject the runs waiting for a decision (Admin -> Community: mod_runs, off by default)
function run_mod_on(): bool
{
    return community_ready() && (bool) community_set('mod_runs') && has_table('zs_climb_decisions') && has_table('zs_climb_runs');
}

// The servers whose runs the moderation decides: Climb with decisions that reach the game, unless it takes them only there
function run_mod_servers(): array
{
    return array_values(array_filter(array_map('intval', array_keys(registered_servers())), static fn(int $sid): bool => coop_requests_on($sid) && climb_web_edits($sid)));
}

// The runs that wait for a decision there (the tab Runs of the moderation and its icon)
function run_mod_count(): int
{
    $climb = run_mod_servers();
    return $climb ? (int) val("SELECT COUNT(*) FROM zs_climb_runs WHERE status='pending' AND server_id IN (" . implode(',', $climb) . ')') : 0;
}

// the accounts of a run: its runner and, of a coop run, the squad
function run_accounts(array $r): array
{
    $ids = [(int) ($r['account_id'] ?? 0)];
    $squad = json_decode((string) ($r['squad'] ?? ''), true);
    foreach (is_array($squad) ? $squad : [] as $q) {
        if (is_array($q)) $ids[] = (int) ($q['id'] ?? 0);
    }
    return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
}

// the signed-in moderator ran $r or was in its squad: no decision on it
function run_is_own(array $r): bool
{
    $viewer = community_viewer();
    $mine = $viewer === null ? [] : community_profile_ids($viewer['profiles'], server_id());
    return (bool) array_intersect(run_accounts($r), $mine);
}

// What the signed-in moderator may do with run $r: ok, own, waiting (a decision waits for the game), game (decided only
// there), done (decided); '' for anyone else (an admin decides in the admin's view of the run)
function run_mod_state(array $r): string
{
    if (is_admin() || !run_mod_on() || community_role() !== 'moderator') return '';
    if ($r['status'] !== 'pending') return 'done';
    if (!climb_web_edits(server_id())) return 'game';
    if (run_is_own($r)) return 'own';
    if (val('SELECT 1 FROM zs_climb_decisions WHERE server_id=? AND run_id=? AND applied_at IS NULL LIMIT 1', [server_id(), (int) $r['run_id']])) return 'waiting';
    return 'ok';
}

// the names of members (moderators) by their numbers: '' for a member gone or without a name
function member_names(array $ids): array
{
    static $known = [];
    $want = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0 && !array_key_exists($i, $known))));
    if ($want && community_ready()) {
        foreach (array_chunk($want, 500) as $chunk) {
            foreach (rows('SELECT id, display FROM zs_web_members WHERE id IN (' . implode(',', $chunk) . ')') as $m) $known[(int) $m['id']] = (string) $m['display'];
        }
    }
    foreach ($want as $i) $known[$i] ??= '';
    return $known;
}

// Who decided run $r (zs_climb_runs.decided_by, written by the game): [type, name]. Types: admin (the panel, "web:"
// and its login), mod ("web:mod:#<member>"; its name now), game (the name of an admin in the game), console,
// auto (nobody: the game took or refused it by itself)
function run_decider(array $r): array
{
    $by = trim((string) ($r['decided_by'] ?? ''));
    if ($by === '') return ['auto', ''];
    if (preg_match('/^web:mod:#([1-9][0-9]{0,9})$/D', $by, $m)) {
        $name = member_names([(int) $m[1]])[(int) $m[1]] ?? '';
        return ['mod', $name !== '' ? $name : '#' . $m[1]];
    }
    if (str_starts_with($by, 'web:')) return ['admin', substr($by, 4)];
    if (strcasecmp($by, 'console') === 0) return ['console', ''];
    return ['game', $by];
}

// "Approved by an admin · date" and the like; $full (an admin) adds the login, the name in the game or the console
function run_decided_text(array $r, bool $full): string
{
    $st = (string) ($r['status'] ?? '');
    if ($st === 'pending') return t('run_dec_pending');
    if ($st !== 'approved' && $st !== 'rejected') return '';
    [$type, $name] = run_decider($r);
    $ok = $st === 'approved';
    if ($type === 'auto') return t($ok ? 'run_dec_auto_ok' : 'run_dec_auto_no');
    $text = $type === 'mod' ? t($ok ? 'run_dec_ok_mod' : 'run_dec_no_mod', $name) : t($ok ? 'run_dec_ok_admin' : 'run_dec_no_admin');
    if ($full && $type !== 'mod') {
        $text .= ' (' . match ($type) { 'admin' => t('run_dec_via_panel', $name), 'game' => t('run_dec_via_game', $name), default => t('run_dec_via_console') } . ')';
    }
    $when = (string) ($r['decided_at'] ?? '');
    return $text . ($when !== '' ? ' · ' . fmt_date($when) : '');
}

// The status of run $r: approved by a moderator has words of its own. $tip: who decided it in the bubble of a list
// (the rows need decided_by; hover, focus or a tap: assets/app.js)
function run_status_badge(array $r, bool $tip = true): string
{
    $st = (string) $r['status'];
    $manual = !empty($r['decided_at']);
    $badge = $st === 'approved' && $manual && run_decider($r)[0] === 'mod' ? '<span class="badge ok">' . h(t('approved_mod')) . '</span>' : status_badge($st, $manual);
    $text = $tip && array_key_exists('decided_by', $r) ? run_decided_text($r, is_admin()) : '';
    if ($text === '') return $badge;
    return '<span class="tip-host" tabindex="0" aria-label="' . h(strip_tags($badge) . ' · ' . $text) . '">' . $badge
        . '<span class="score-tip" aria-hidden="true">' . h($text) . '</span></span>';
}

// under the title of a decided run: who decided it and when
function run_decided_line(array $r): string
{
    if (!in_array($r['status'], ['approved', 'rejected'], true)) return '';
    return '<p class="run-decided">' . site_icon($r['status'] === 'approved' ? 'check' : 'reject') . '<span>' . h(run_decided_text($r, is_admin())) . '</span></p>';
}

// why a run waits, from its flags, as both pages that decide say it ('' when no flag asks for a look)
function run_review_reasons(int $bits): string
{
    $out = '';
    foreach ([CRF_TELEPORT => 'why_teleport', CRF_TOO_FAST => 'why_toofast', CRF_NO_REPLAY => 'why_noreplay', CRF_PAUSED => 'why_paused',
        CRF_REVIEW => 'why_review'] as $bit => $key) {
        if ($bits & $bit) $out .= '<li>' . h(t($key)) . '</li>';
    }
    return $out === '' ? '' : '<ul class="decision-reasons">' . $out . '</ul>';
}

// The decision of a moderator of runs on the page of a waiting run (Moderation -> Runs lists them). The same rules
// as the admin's: one decision waiting for the game at a time, only a waiting run, never the moderator's own.
function run_mod_card(array $r): string
{
    $state = run_mod_state($r);
    if ($state === '' || $state === 'done') return '';
    $out = '<section class="card run-mod-card" id="run-decision"><h2>' . site_icon('review') . h(t('run_mod_title')) . '</h2>';
    // the replay without grenades, kits and flags (the server demo still on its way)
    $out .= run_demo_note($r, url(['p'=>'run','run'=>(int) $r['run_id'],'check'=>get_int('check') === 1 ? 0 : 1]) . '#run-decision');
    $out .= run_review_reasons(visible_run_flags((int) $r['flag_bits'], $r['status']));
    if ($state === 'own' || $state === 'game') return $out . '<p class="note small">' . h(t($state === 'own' ? 'run_mod_own' : 'run_mod_game_only')) . '</p></section>';
    if ($state === 'waiting') return $out . '<p class="note info small">' . site_icon('pending') . ' ' . h(t('run_mod_waiting')) . '</p></section>';
    // the decision before this one, when the game did not take it: the run waits again
    $last = (string) val('SELECT result FROM zs_climb_decisions WHERE server_id=? AND run_id=? ORDER BY id DESC LIMIT 1', [server_id(), (int) $r['run_id']]);
    if (str_starts_with($last, 'refused')) {
        $out .= '<p class="note warn small">' . site_icon('warn') . ' ' . h(t('run_mod_refused', preg_replace('/^refused:?\s*/', '', $last))) . '</p>';
    }
    $label = $r['map_name'] . ' · ' . $r['player_name'] . ' · ' . fmt_ms((int) $r['ms']);
    $hidden = csrf_field() . '<input type="hidden" name="run" value="' . (int) $r['run_id'] . '"><input type="hidden" name="back" value="' . h(community_here()) . '">';
    $target = h(url(['s'=>server_id(), 'p'=>'moderate']));
    return $out . '<p class="dim">' . h(t('run_mod_help')) . '</p><div class="decision-verdict-actions">'
        . '<form method="post" action="' . $target . '" data-safe data-title="' . h(t('run_mod_ok_title')) . '" data-confirm="' . h(t('run_mod_ok_confirm', $label)) . '">'
        . $hidden . '<input type="hidden" name="op" value="run_approve"><button type="submit" class="primary ok">' . site_icon('check') . h(t('adm_approve')) . '</button></form>'
        . '<form method="post" class="req-reject" action="' . $target . '" data-title="' . h(t('run_mod_no_title')) . '" data-confirm="' . h(t('run_mod_no_confirm', $label)) . '"'
        . ' data-reason="' . h(t('run_mod_reason')) . '">' . $hidden . '<input type="hidden" name="op" value="run_reject"><input type="hidden" name="reason" value="" data-max="200">'
        . '<button type="submit" class="bad">' . site_icon('reject') . h(t('adm_reject')) . '</button></form></div></section>';
}

// The runners with an account on the site hear of the decisions the game applied to their runs (approved,
// rejected; the words of the game start with "ok"), of a coop run each of the squad. A cursor over the decisions of
// $sid in the website's data, from the first look on (older decisions tell nobody); a decision the game does not take
// holds the later ones back for a day at most, then it is set aside (late) and looked at again for a month: a game
// server that was off applies it when it comes back.
function run_notices_sync(int $sid): void
{
    if (!notifications_ready() || !has_table('zs_climb_decisions') || !has_table('zs_climb_runs')) return;
    $file = 'run-notices-' . $sid . '.json';
    $lock = 'zs-run-notices-' . substr(hash('sha256', cfg('db')['name'] . '/' . $sid), 0, 40);
    if ((int) val('SELECT GET_LOCK(?,0)', [$lock]) !== 1) return;
    try {
        $was = read_json_file(site_state_path($file), ['last'=>-1]);
        $last = (int) ($was['last'] ?? -1);
        if ($last < 0) {
            write_site_file($file, json_encode(['last'=>(int) val('SELECT COALESCE(MAX(id),0) FROM zs_climb_decisions WHERE server_id=?', [$sid])]));
            return;
        }
        $to = $last;
        $late = array_values(array_filter((array) ($was['late'] ?? []), 'is_int'));
        // The cursor is a file written after the notices: a stop or a failed write between them goes over the same
        // decisions again. So it moves past a decision only once everybody has its notice (and is saved also when a
        // later one fails), and who already has the notice of a decision gets no second one.
        try {
            $rows = rows("SELECT d.id, d.run_id, d.action, d.reason, d.admin, d.result, d.applied_at, d.created_at<NOW()-INTERVAL 1 DAY AS stale,
                d.created_at<NOW()-INTERVAL 30 DAY AS given_up, r.map_name, r.ms, r.account_id" . (has_column('zs_climb_runs', 'squad') ? ', r.squad' : '') . " FROM zs_climb_decisions d
                LEFT JOIN zs_climb_runs r ON r.server_id=d.server_id AND r.run_id=d.run_id
                WHERE d.server_id=? AND (d.id>?" . ($late ? ' OR d.id IN (' . implode(',', array_fill(0, count($late), '?')) . ')' : '') . ")
                AND d.run_id>0 AND d.action IN ('approve','reject') ORDER BY d.id LIMIT 400", array_merge([$sid, $last], $late));
            // one deleted meanwhile is waited for no more
            $late = array_intersect($late, array_map('intval', array_column($rows, 'id')));
            foreach ($rows as $d) {
                $id = (int) $d['id'];
                if ($d['applied_at'] === null && !(int) $d['stale']) break;
                if ($d['applied_at'] !== null && str_starts_with((string) $d['result'], 'ok')) {
                    $who = preg_match('/^mod:#([1-9][0-9]{0,9})$/D', (string) $d['admin'], $m) ? 'mod:' . $m[1] : 'admin';
                    $kind = $d['action'] === 'approve' ? 'run_ok' : 'run_no';
                    $detail = mb_substr((int) $d['run_id'] . '|' . (int) $d['ms'] . '|' . $who . '|' . trim((string) $d['reason']), 0, 400);
                    // the accounts of the runners, signed in with Steam or with the game's own account
                    foreach (array_unique(array_filter(array_map(static fn(int $pid): ?string => community_profile_owner($sid, $pid), run_accounts($d)))) as $owner) {
                        if (!val('SELECT 1 FROM zs_web_notifications WHERE owner=UNHEX(?) AND kind=? AND server_id=? AND detail=? LIMIT 1',
                            [$owner, $kind, $sid, $detail])) {
                            notify([$owner], $kind, $sid, (string) $d['map_name'], $detail);
                        }
                    }
                }
                $late = array_diff($late, [$id]);
                if ($d['applied_at'] === null && !(int) $d['given_up']) $late[] = $id;
                $to = max($to, $id);
            }
        } finally {
            sort($late);
            $state = ['last'=>$to] + ($late ? ['late'=>array_slice($late, -200)] : []);
            if ($state != $was) write_site_file($file, json_encode($state));
        }
    } finally {
        val('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
