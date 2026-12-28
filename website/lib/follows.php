<?php
// 7.5.0: following players (tools/community.sql: zs_web_follows, zs_web_follow_marks and the columns follow_checked,
// follow_me, beaten_on of zs_web_members). A signed-in member follows a game profile (a server and its id) and picks
// what to hear of it: on a climb server a record of a map, a first finish of a map and a personal best (a run
// approved and its replay processed by the game), on the other servers a better band of the ranking (top 100, 50,
// 25, 10) and a new achievement, on both a package of maps approved. Nobody sees whom a member follows, and no page
// counts the followers. A member whose own climb time on a map another player went past hears that too (beaten_on).
// What happened is looked for after a page of the member went out (follows_scan_later), at most every
// FOLLOW_SCAN_SECONDS and from where the last look ended (zs_web_follow_marks: the highest run seen on a server).
// All that one followed player did comes in one notification; a run that waits for a decision or for its replay is
// looked at again later.
declare(strict_types=1);

const FOLLOW_MAX = 100;
const FOLLOW_SCAN_SECONDS = 120;
const FOLLOW_EVENTS = ['climb' => ['record', 'first', 'pb', 'upload'], 'other' => ['rank', 'achievement', 'upload']];
// the part of the public profile (PROFILE_PARTS) whose hiding stops an event
const FOLLOW_PART = ['record' => 'climb', 'first' => 'climb', 'pb' => 'climb', 'upload' => 'uploads', 'rank' => 'stats', 'achievement' => 'achievements'];
const FOLLOW_BANDS = [10, 25, 50, 100];
// one look reads at most this many runs of the followed players, and runs up to this far after the mark
const FOLLOW_RUNS_PER_SCAN = 500;
const FOLLOW_WINDOW = 50000;
// the runs that wait (for a decision, or for their tape) are looked at again for so long, so many at most (the newest,
// as many as the stored state holds); an approved run whose tape left no mark is taken as it is so long after it was
// first seen
const FOLLOW_WAIT_MAX = 50;
const FOLLOW_WAIT_DAYS = 14;
const FOLLOW_TAPE_SECONDS = 3600;
// the runs or maps a notification names one by one
const FOLLOW_ITEMS_MAX = 8;
// more beaten times than this found in one look at a server come in one notification
const FOLLOW_BEATEN_SINGLE = 3;
// the type of notifications of an event (lib/notify_prefs.php)
const FOLLOW_TYPE = ['record' => 'fw_climb', 'first' => 'fw_climb', 'pb' => 'fw_climb', 'upload' => 'fw_upload', 'rank' => 'fw_rank', 'achievement' => 'fw_ach'];

function follows_on(): bool
{
    static $on;
    return $on ??= community_ready() && notifications_ready() && social_ready('follows') && (bool) community_set('follow');
}

function follow_climb(int $sid): bool
{
    return (registered_servers()[$sid]['mode'] ?? '') === 'climb';
}

// the events a follow of a profile of $sid can choose (what the database of the site has)
function follow_events(int $sid): array
{
    $climb = follow_climb($sid);
    $events = FOLLOW_EVENTS[$climb ? 'climb' : 'other'];
    $gone = [];
    if ($climb && !has_table('zs_climb_runs')) array_push($gone, 'record', 'first', 'pb');
    if (!$climb && !has_column('zs_players', 'rank_pos')) $gone[] = 'rank';
    if (!$climb && !has_column('zs_players', 'data')) $gone[] = 'achievement';
    if (!uploads_ready() || !social_ready('credits')) $gone[] = 'upload';
    return array_values(array_diff($events, $gone));
}

function follow_what_list(string $what, int $sid): array
{
    return array_values(array_intersect(follow_events($sid), explode(',', $what)));
}

function follow_row(string $owner, int $sid, int $pid): ?array
{
    return row('SELECT what, state, name FROM zs_web_follows WHERE owner=UNHEX(?) AND server_id=? AND profile_id=?', [$owner, $sid, $pid]);
}

function follow_player_name(int $sid, int $pid): ?string
{
    if ($pid < 1) return null;
    $name = has_table('zs_players') ? val('SELECT name FROM zs_players WHERE server_id=? AND profile_id=?', [$sid, $pid]) : null;
    if ($name === null && $sid === server_id()) $name = names_for([$pid])[$pid] ?? null;
    return $name === null ? null : (string) $name;
}

// May the profile be followed: its member did not turn following off (a profile nobody signs in with may be)
function follow_allowed(int $sid, int $pid): bool
{
    $owner = community_profile_owner($sid, $pid);
    return $owner === null || member_switch($owner, 'follow_me', true);
}

// ---------------- the state of a follow ----------------

// from: the highest run of the server when the follow began (the runs before it are not told); band: the best band of
// the ranking seen; ach: the achievements seen (short hashes; null: not read yet); up: the approval of the last package
// seen; wait: [run => first seen] of the runs that wait for a decision or for their replay
function follow_state(string $json): array
{
    $s = json_decode($json, true);
    if (!is_array($s)) $s = [];
    $wait = [];
    foreach ((array) ($s['wait'] ?? []) as $w) {
        if (is_array($w) && count($w) === 2) $wait[(int) $w[0]] = (int) $w[1];
    }
    return ['from'=>(int) ($s['from'] ?? 0), 'band'=>(int) ($s['band'] ?? 0), 'up'=>(int) ($s['up'] ?? 0), 'wait'=>$wait,
        'ach'=>is_array($s['ach'] ?? null) ? array_values(array_filter($s['ach'], 'is_string')) : null, 'runs'=>!empty($s['runs'])];
}

function follow_state_text(array $s): string
{
    $out = ['from'=>$s['from'], 'band'=>$s['band'], 'up'=>$s['up']];
    // 7.7.0 (audit WWW-36): from was read from the runs of the server (follow_state_start): a start of 0 (no runs yet)
    // is a start, not an unknown one
    if (!empty($s['runs'])) $out['runs'] = 1;
    if ($s['ach'] !== null) $out['ach'] = array_slice($s['ach'], -80);
    // the newest runs that wait, as many as the column holds (2000 characters)
    $wait = $s['wait'];
    ksort($wait);
    $wait = array_slice($wait, -FOLLOW_WAIT_MAX, null, true);
    while (true) {
        $list = [];
        foreach ($wait as $run => $at) $list[] = [(int) $run, (int) $at];
        if ($list) $out['wait'] = $list;
        else unset($out['wait']);
        $text = json_encode($out, JSON_THROW_ON_ERROR);
        if (strlen($text) <= 2000 || !$wait) return $text;
        unset($wait[array_key_first($wait)]);
    }
}

// the state of a new follow: what the player did before it is not told
function follow_state_start(int $sid, int $pid): array
{
    $s = ['from'=>0, 'band'=>0, 'up'=>time(), 'wait'=>[], 'ach'=>null];
    if (follow_climb($sid)) {
        if (has_table('zs_climb_runs')) {
            $s['from'] = (int) val('SELECT COALESCE(MAX(run_id), 0) FROM zs_climb_runs WHERE server_id=?', [$sid]);
            $s['runs'] = true;
        }
        return $s;
    }
    $p = follow_stats($sid, [$pid])[$pid] ?? null;
    $s['band'] = $p['band'] ?? 0;
    $s['ach'] = $p['ach'] ?? [];
    return $s;
}

// The place in the ranking and the achievements of profiles of a server that is not a climb one:
// [profile => [rank, band (0: not in the top 100), ach (hashes), names (hash => name)]]
function follow_stats(int $sid, array $pids): array
{
    $pids = array_values(array_unique(array_filter(array_map('intval', $pids), static fn(int $p): bool => $p > 0)));
    if (!$pids || !has_table('zs_players')) return [];
    $rank = has_column('zs_players', 'rank_pos');
    $data = has_column('zs_players', 'data');
    if (!$rank && !$data) return [];
    $out = [];
    foreach (array_chunk($pids, 500) as $chunk) {
        foreach (rows('SELECT profile_id' . ($rank ? ', rank_pos' : '') . ($data ? ", JSON_EXTRACT(IF(JSON_VALID(data), data, '{}'), '$.achievements') AS ach" : '')
            . ' FROM zs_players WHERE server_id=? AND profile_id IN (' . implode(',', $chunk) . ')', [$sid]) as $r) {
            $names = [];
            $list = json_decode((string) ($r['ach'] ?? ''), true);
            foreach (is_array($list) ? $list : [] as $a) {
                if (is_string($a) && $a !== '') $names['a' . substr(hash('crc32b', $a), 0, 7)] = $a;
            }
            $pos = (int) ($r['rank_pos'] ?? 0);
            $band = 0;
            foreach (FOLLOW_BANDS as $b) {
                if ($pos > 0 && $pos <= $b) { $band = $b; break; }
            }
            $out[(int) $r['profile_id']] = ['rank'=>$pos, 'band'=>$band, 'ach'=>array_keys($names), 'names'=>$names];
        }
    }
    return $out;
}

// ---------------- who the followed players are ----------------

// The accounts and names of profiles of a server, read for many at once (as community_profile_owner reads one):
// [profile => [owner hex or null, name]]
function follow_owners(int $sid, array $pids): array
{
    $pids = array_values(array_unique(array_filter(array_map('intval', $pids), static fn(int $p): bool => $p > 0)));
    if (!$pids || !has_table('zs_players')) return [];
    $steam = has_column('zs_players', 'site_steam');
    $out = $rest = [];
    foreach (array_chunk($pids, 500) as $chunk) {
        foreach (rows('SELECT profile_id, name' . ($steam ? ', site_steam' : '') . ' FROM zs_players WHERE server_id=? AND profile_id IN (' . implode(',', $chunk) . ')', [$sid]) as $r) {
            $pid = (int) $r['profile_id'];
            $key = trim((string) ($r['site_steam'] ?? ''));
            $owner = null;
            if (!in_array($key, ['', '0', 'S0'], true)) {
                $id = community_steam_id64($key);
                if ($id !== null) $owner = community_owner('steam:' . $id);
            } else {
                $rest[] = $pid;
            }
            $out[$pid] = [$owner, (string) $r['name']];
        }
    }
    foreach (array_chunk($rest, 500) as $chunk) {
        $in = implode(',', $chunk);
        if (has_table('zs_web_login_directory')) {
            foreach (rows("SELECT profile_id, account_id, vote_key, account_stamp FROM zs_web_login_directory WHERE server_id=? AND profile_id IN ($in)", [$sid]) as $d) {
                $identity = (int) $d['account_id'] > 0 ? ((string) $d['vote_key'] !== '' ? (string) $d['vote_key'] : null)
                    : 'game:' . $sid . ':' . (int) $d['profile_id'] . ':' . $d['account_stamp'];
                if ($identity !== null) $out[(int) $d['profile_id']][0] = community_owner($identity);
            }
        } elseif (has_table('zs_player_credentials')) {
            foreach (rows("SELECT profile_id, account_stamp FROM zs_player_credentials WHERE server_id=? AND profile_id IN ($in)", [$sid]) as $d) {
                if ((string) $d['account_stamp'] !== '') $out[(int) $d['profile_id']][0] = community_owner('game:' . $sid . ':' . (int) $d['profile_id'] . ':' . $d['account_stamp']);
            }
        }
    }
    // 7.5.1: an account of the game linked to an account of the website is that account's (lib/profile_links.php)
    $targets = profile_link_targets(array_column($out, 0));
    if ($targets) foreach ($out as $pid => $o) if ($o[0] !== null && isset($targets[$o[0]])) $out[$pid][0] = $targets[$o[0]];
    return $out;
}

// What the members of $owners allow: [owner => ['follow' => may be followed, 'hidden' => [part => true]]]
function follow_privacy(array $owners): array
{
    $owners = array_values(array_unique(array_map('strtolower', array_filter($owners, 'is_string'))));
    $out = [];
    foreach ($owners as $o) $out[$o] = ['follow'=>true, 'hidden'=>[]];
    foreach (array_chunk($owners, 200) as $chunk) {
        $slots = implode(',', array_fill(0, count($chunk), 'UNHEX(?)'));
        foreach (rows("SELECT LOWER(HEX(owner)) AS o, follow_me FROM zs_web_members WHERE owner IN ($slots)", $chunk) as $r) {
            $out[(string) $r['o']]['follow'] = (int) $r['follow_me'] === 1;
        }
        if (!has_table('zs_web_member_privacy')) continue;
        foreach (rows("SELECT LOWER(HEX(owner)) AS o, hidden FROM zs_web_member_privacy WHERE owner IN ($slots)", $chunk) as $r) {
            foreach (explode(',', (string) $r['hidden']) as $part) {
                if (in_array($part, PROFILE_PARTS, true)) $out[(string) $r['o']]['hidden'][$part] = true;
            }
        }
    }
    return $out;
}

function follow_members_current(int $sid): bool
{
    static $memo = [];
    return $memo[$sid] ??= has_table('zs_climb_run_members') && has_column('zs_server', 'run_members_at')
        && (int) val('SELECT run_members_at = updated_at FROM zs_server WHERE server_id = ?', [$sid]) === 1;
}

// ---------------- following and stopping ----------------

function follow_save(array $viewer, int $sid, int $pid, array $what): array
{
    if (!follows_on() || all_servers_view()) throw new CommunityRefusal(503, t('community_off'));
    $name = follow_player_name($sid, $pid);
    if ($name === null) throw new CommunityRefusal(404, t('no_player'));
    if (rating_kind_own($viewer, 'player', $sid, (string) $pid)) throw new CommunityRefusal(409, t('fw_own'));
    $what = array_values(array_intersect(follow_events($sid), $what));
    if (!$what) throw new CommunityRefusal(422, t('fw_none_chosen'));
    $network = community_network();
    $new = community_atomic(static function () use ($viewer, $sid, $pid, $what, $name, $network): bool {
        community_lock_member($viewer);
        $old = row('SELECT 1 FROM zs_web_follows WHERE owner=UNHEX(?) AND server_id=? AND profile_id=? FOR UPDATE', [$viewer['owner'], $sid, $pid]);
        if ($old !== null) {
            q('UPDATE zs_web_follows SET what=?, name=? WHERE owner=UNHEX(?) AND server_id=? AND profile_id=?',
                [implode(',', $what), mb_substr($name, 0, 64), $viewer['owner'], $sid, $pid]);
            return false;
        }
        if (!follow_allowed($sid, $pid)) throw new CommunityRefusal(403, t('fw_refused'));
        // the limits of the favourites (a follow is as quick to make)
        community_limits($viewer['owner'], $network, 'fav');
        if ((int) val('SELECT COUNT(*) FROM zs_web_follows WHERE owner=UNHEX(?)', [$viewer['owner']]) >= FOLLOW_MAX) {
            throw new CommunityRefusal(422, t('fw_full', fmt_num(FOLLOW_MAX)));
        }
        q('INSERT INTO zs_web_follows (owner, server_id, profile_id, name, what, state, created) VALUES (UNHEX(?), ?, ?, ?, ?, ?, ?)',
            [$viewer['owner'], $sid, $pid, mb_substr($name, 0, 64), implode(',', $what), follow_state_text(follow_state_start($sid, $pid)), time()]);
        community_event($viewer['owner'], $network, 'fav');
        return true;
    });
    return ['message'=>t($new ? 'fw_started' : 'fw_saved', $name), 'following'=>true];
}

function follow_remove(array $viewer, int $sid, int $pid): array
{
    if (!social_ready('follows')) throw new CommunityRefusal(503, t('community_off'));
    $name = (string) (val('SELECT name FROM zs_web_follows WHERE owner=UNHEX(?) AND server_id=? AND profile_id=?', [$viewer['owner'], $sid, $pid]) ?? '');
    q('DELETE FROM zs_web_follows WHERE owner=UNHEX(?) AND server_id=? AND profile_id=?', [$viewer['owner'], $sid, $pid]);
    if ($name === '') $name = follow_player_name($sid, $pid) ?? '#' . $pid;
    return ['message'=>t('fw_stopped', $name), 'following'=>false];
}

// ---------------- what the pages show ----------------

// What follow_button has to know of the profiles of a list, read at once: [profile => [the viewer's own, followed by the
// viewer, may be followed]]; [] for a guest.
function follow_known(int $sid, array $pids): array
{
    $viewer = follows_on() && !all_servers_view() ? community_viewer() : null;
    $pids = array_values(array_unique(array_filter(array_map('intval', $pids), static fn(int $p): bool => $p > 0)));
    if ($viewer === null || !$pids) return [];
    $me = strtolower((string) $viewer['owner']);
    $mine = community_profile_ids($viewer['profiles'], $sid);
    $followed = array_flip(array_map('intval', array_column(rows('SELECT profile_id FROM zs_web_follows WHERE owner=UNHEX(?) AND server_id=?
        AND profile_id IN (' . implode(',', $pids) . ')', [$me, $sid]), 'profile_id')));
    $owners = array_map(static fn(array $o): string => strtolower((string) $o[0]), follow_owners($sid, $pids));
    $allow = follow_privacy(array_filter($owners));
    $out = [];
    foreach ($pids as $pid) {
        $owner = $owners[$pid] ?? '';
        $out[$pid] = [in_array($pid, $mine, true) || $owner === $me, isset($followed[$pid]), $allow[$owner]['follow'] ?? true];
    }
    return $out;
}

// The button beside the name of a player: "Follow" (or "Following") opens the choice of what to hear of the player;
// a guest gets the way to the sign-in when the admin lets guests see the hearts so. None on the member's own profile.
// $icon (the cards of the list of the players): the icon alone, its word kept for screen readers. $known: what
// follow_known read for the whole list.
function follow_button(int $sid, int $pid, string $name, bool $icon = false, ?array $known = null): string
{
    if (!follows_on() || all_servers_view()) return '';
    $class = 'btn small follow-btn' . ($icon ? ' icon-only' : '');
    $viewer = community_viewer();
    if ($viewer === null) {
        if (!community_set('fav_guest_login')) return '';
        return '<a class="' . $class . '" href="' . h(player_signin_url()) . '" title="' . h(t('fw_signin')) . '">' . site_icon('follow')
            . '<span>' . h(t('fw_follow')) . '</span></a>';
    }
    [$own, $on, $open] = ($known ?? follow_known($sid, [$pid]))[$pid] ?? [true, false, false];
    if ($own || (!$on && !$open)) return '';
    $dialog = ['s'=>$sid, 'p'=>'player', 'id'=>$pid, 'op'=>'follow'];
    return '<a class="' . $class . ($on ? ' on' : '') . '" data-follow data-pid="' . $pid . '" data-lists="' . h(url($dialog)) . '" data-on="'
        . h(t('fw_following')) . '" data-off="' . h(t('fw_follow')) . '" href="' . h(url($dialog + ['back'=>community_here()]))
        . '" aria-haspopup="dialog" title="' . h(t('fw_title', $name)) . '">' . site_icon($on ? 'following' : 'follow') . '<span>'
        . h(t($on ? 'fw_following' : 'fw_follow')) . '</span></a>';
}

// Of $events the ones the member's settings of notifications stop, named, with the way to them ('' when none is)
function follow_off_note(?array $member, array $events): string
{
    $off = array_filter($events, static fn(string $e): bool => !notify_receives($member, FOLLOW_TYPE[$e]));
    if (!$off) return '';
    return '<p class="note warn small fw-note">' . site_icon('warning') . ' ' . h(t('fw_types_off', implode(', ', array_map(static fn(string $e): string => t('fw_ev_' . $e), $off))))
        . ' <a href="' . h(url(['p'=>'account', 'tab'=>'notify'])) . '#notify-prefs">' . h(t('ntp_settings_link')) . '</a></p>';
}

// Whether the member hears of its own beaten times: the switch of the tab "Followed" and the one among the
// notifications are one state, on only while both columns say so
function follow_beaten_on(?array $member): bool
{
    return (int) ($member['beaten_on'] ?? 1) === 1 && notify_receives($member, 'my_beaten');
}

// Both columns at once (in a transaction, $member locked). Switched on again, the look goes on from now: what happened
// while it was off is told no more. Where the member follows somebody the mark stays: their events wait behind it too.
function follow_beaten_set(array $member, bool $on): void
{
    $was = follow_beaten_on($member);
    q('UPDATE zs_web_members SET beaten_on=? WHERE id=?', [$on ? 1 : 0, (int) $member['id']]);
    if (notify_prefs_ready()) notify_prefs_store((int) $member['id'], ['my_beaten'=>$on ? 1 : 0] + notify_prefs_of($member));
    if (!$on || $was || !has_table('zs_climb_runs')) return;
    $followed = array_column(rows('SELECT DISTINCT server_id FROM zs_web_follows WHERE owner=UNHEX(?)', [$member['owner_hex']]), 'server_id');
    foreach (array_keys(registered_servers()) as $sid) {
        if (!follow_climb((int) $sid) || in_array((int) $sid, array_map('intval', $followed), true)) continue;
        $max = (int) val('SELECT COALESCE(MAX(run_id), 0) FROM zs_climb_runs WHERE server_id=?', [(int) $sid]);
        follow_mark_save((string) $member['owner_hex'], (int) $sid, [$max, $max, '']);
    }
}

// where the look at the runs of a server goes on: [last run, highest run, waiting]
function follow_mark_save(string $owner, int $sid, array $mark): void
{
    q('INSERT INTO zs_web_follow_marks (owner, server_id, last_run, max_seen, waiting) VALUES (UNHEX(?), ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE last_run=VALUES(last_run), max_seen=VALUES(max_seen), waiting=VALUES(waiting)', array_merge([$owner, $sid], $mark));
}

// The inside of the dialog of the button (and of its page without JavaScript): what to hear of the player, and the
// way to stop. The forms go to p=community; the dialog gets this drawn again in their answers ($back: the way back of
// the page without JavaScript).
function follow_dialog_html(array $viewer, int $sid, int $pid, string $back): string
{
    $f = follow_row((string) $viewer['owner'], $sid, $pid);
    $events = follow_events($sid);
    $chosen = $f !== null ? follow_what_list((string) $f['what'], $sid) : $events;
    $action = h(url(['s'=>$sid, 'p'=>'community']));
    $base = csrf_field() . '<input type="hidden" name="profile" value="' . $pid . '"><input type="hidden" name="pick" value="1">'
        . '<input type="hidden" name="back" value="' . h($back) . '">';
    $html = '<div class="ml-pick fw-pick">';
    if ($f !== null && !follow_allowed($sid, $pid)) $html .= '<p class="note warn small fw-note">' . site_icon('warning') . ' ' . h(t('fw_paused')) . '</p>';
    $html .= follow_off_note($viewer['member'] ?? null, $events);
    $html .= '<form method="post" class="fw-form" data-ml action="' . $action . '">' . $base . '<input type="hidden" name="op" value="follow">'
        . '<fieldset class="privacy-parts"><legend>' . h(t('fw_what')) . '</legend><div class="privacy-part-grid">';
    foreach ($events as $e) {
        $html .= '<label class="check"><input type="checkbox" name="what[]" value="' . h($e) . '"' . (in_array($e, $chosen, true) ? ' checked' : '') . '> <span><strong>'
            . h(t('fw_ev_' . $e)) . '</strong><small>' . h(t('fw_ev_' . $e . '_help')) . '</small></span></label>';
    }
    $servers = registered_servers();
    // "Stop following" stands beside "Save": a button of the form of its own below (form=...)
    $stop = 'fw-stop-' . $sid . '-' . $pid;
    $html .= '</div></fieldset><p class="dim small fw-note">' . (count($servers) > 1 ? h(t('fw_on_server', (string) ($servers[$sid]['name'] ?? '#' . $sid))) . ' ' : '')
        . h(t('fw_private_note')) . '</p><div class="fw-actions"><button type="submit" class="primary">' . site_icon($f !== null ? 'save' : 'follow')
        . h(t($f !== null ? 'fw_save' : 'fw_start')) . '</button>'
        . ($f !== null ? '<button type="submit" class="fw-unfollow" form="' . $stop . '">' . site_icon('unfollow') . h(t('fw_stop')) . '</button>' : '') . '</div></form>';
    if ($f !== null) {
        $html .= '<form method="post" class="fw-stop" id="' . $stop . '" data-ml action="' . $action . '">' . $base
            . '<input type="hidden" name="op" value="unfollow"></form>';
    }
    return $html . '</div>';
}

// p=player&op=follow: the inside of the dialog (JSON) or its page without JavaScript
function follow_page(int $sid, int $pid, string $name): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    $viewer = community_viewer();
    [$code, $error] = [0, ''];
    if (!follows_on() || all_servers_view()) [$code, $error] = [404, t('community_off')];
    elseif ($viewer === null) [$code, $error] = [401, t('fw_signin')];
    elseif (rating_kind_own($viewer, 'player', $sid, (string) $pid)) [$code, $error] = [409, t('fw_own')];
    elseif (follow_row((string) $viewer['owner'], $sid, $pid) === null && !follow_allowed($sid, $pid)) [$code, $error] = [403, t('fw_refused')];
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        if ($error !== '') {
            http_response_code($code);
            echo json_encode(['error'=>$error, 'signin'=>$code === 401 ? player_signin_url() : ''], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            return;
        }
        echo json_encode(['title'=>t('fw_title', $name), 'html'=>follow_dialog_html($viewer, $sid, $pid, '')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }
    if ($code === 401) redirect(player_signin_url());
    page_head(t('fw_title', $name), 'players');
    echo '<p class="crumbs"><a href="' . h(community_back(get_str('back', 600))) . '">' . site_icon('prev') . h(t('fw_back')) . '</a></p>';
    if ($error !== '') {
        http_response_code($code);
        echo '<section class="card"><p class="dim">' . h($error) . '</p></section>';
        page_foot();
        return;
    }
    // the forms come back here (this page keeps the way back of the profile)
    echo '<h1>' . site_icon('follow') . h(t('fw_title', $name)) . '</h1><section class="card ml-pick-page">' . follow_dialog_html($viewer, $sid, $pid, community_here()) . '</section>';
    page_foot();
}

// The tab "Followed" of the account: the switch of the beaten times, then the followed players with what the member
// hears of each (saved at once), a player who turned following off, when a player was seen (unless hidden)
function follows_account_tab(array $viewer): void
{
    $owner = (string) $viewer['owner'];
    $servers = registered_servers();
    $here = h(community_here());
    echo '<h1>' . site_icon('following') . h(t('fw_tab')) . '</h1>';
    $climb = false;
    foreach ((array) $viewer['profiles'] as $p) {
        if (follow_climb((int) ($p['server_id'] ?? 0))) $climb = true;
    }
    if ($climb && has_table('zs_climb_times')) {
        $on = follow_beaten_on($viewer['member'] ?? null);
        echo '<section class="card"><form method="post" class="fw-beaten-form" data-ml data-fw-auto action="' . h(url(['p'=>'community'])) . '">' . csrf_field()
            . '<input type="hidden" name="op" value="beaten"><input type="hidden" name="back" value="' . $here . '">'
            . '<label class="check"><input type="checkbox" name="on" value="1"' . ($on ? ' checked' : '') . '> <span><strong>' . h(t('fw_beaten_label')) . '</strong><small>'
            . h(t('fw_beaten_help')) . '</small></span></label><button type="submit" class="btn small fw-save">' . site_icon('save') . h(t('fw_save')) . '</button></form></section>';
    }
    $rows = rows('SELECT server_id, profile_id, name, what FROM zs_web_follows WHERE owner=UNHEX(?) ORDER BY name, server_id, profile_id', [$owner]);
    echo '<section class="card account-list fw-list"><p class="dim small">' . h(t('fw_tab_help')) . ' <span class="nowrap">'
        . h(t('fw_limit', fmt_num(count($rows)), fmt_num(FOLLOW_MAX))) . '</span></p>';
    if (!$rows) {
        echo '<div class="fw-empty">' . site_icon('follow') . '<p>' . h(t('fw_empty')) . '</p><a class="btn small" href="' . h(url(['p'=>'players'])) . '">'
            . site_icon('players') . h(t('fw_find')) . '</a></div></section>';
        return;
    }
    $events = [];
    foreach ($rows as $r) $events = array_merge($events, follow_what_list((string) $r['what'], (int) $r['server_id']));
    echo follow_off_note($viewer['member'] ?? null, array_values(array_unique($events)));
    // the names, the consent and the last visit of the followed players, read per server at once
    $info = [];
    $by = [];
    foreach ($rows as $r) $by[(int) $r['server_id']][] = (int) $r['profile_id'];
    foreach ($by as $sid => $pids) {
        $who = follow_owners($sid, $pids);
        $privacy = follow_privacy(array_values(array_filter(array_column($who, 0))));
        $seen = has_column('zs_players', 'last_seen') ? array_column(rows('SELECT profile_id, last_seen FROM zs_players WHERE server_id=? AND profile_id IN ('
            . implode(',', $pids) . ')', [$sid]), 'last_seen', 'profile_id') : [];
        foreach ($pids as $pid) {
            [$o, $current] = $who[$pid] ?? [null, null];
            $p = $o !== null ? ($privacy[strtolower($o)] ?? null) : null;
            $info[$sid][$pid] = ['name'=>$current, 'paused'=>$p !== null && !$p['follow'], 'seen'=>$p !== null && isset($p['hidden']['activity']) ? null : ($seen[$pid] ?? null)];
        }
    }
    echo '<ul class="fw-rows">';
    foreach ($rows as $r) {
        $sid = (int) $r['server_id'];
        $pid = (int) $r['profile_id'];
        $i = $info[$sid][$pid] ?? ['name'=>null, 'paused'=>false, 'seen'=>null];
        $name = (string) ($i['name'] ?? '') !== '' ? (string) $i['name'] : (string) $r['name'];
        $chosen = follow_what_list((string) $r['what'], $sid);
        $action = h(url(['s'=>$sid, 'p'=>'community']));
        $base = csrf_field() . '<input type="hidden" name="profile" value="' . $pid . '"><input type="hidden" name="back" value="' . $here . '">'
            . '<input type="hidden" name="anchor" value="fw-' . $sid . '-' . $pid . '">';
        $meta = [];
        if (count($servers) > 1) $meta[] = (string) ($servers[$sid]['name'] ?? '#' . $sid);
        if ($i['seen'] !== null) $meta[] = t('fw_last_seen', fmt_date($i['seen'], false));
        echo '<li class="fw-row" id="fw-' . $sid . '-' . $pid . '"><div class="fw-who"><a class="fw-name" href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>$pid])) . '">'
            . h($name) . '</a>' . ($meta ? '<span class="dim small fw-meta">' . implode(' · ', array_map(static fn(string $m): string => '<span class="nowrap">'
                . h($m) . '</span>', $meta)) . '</span>' : '')
            . ($i['paused'] ? '<span class="badge warn" title="' . h(t('fw_paused')) . '">' . h(t('fw_paused_badge')) . '</span>' : '') . '</div>'
            . '<form method="post" class="fw-what" data-ml data-fw-auto action="' . $action . '" role="group" aria-label="' . h(t('fw_what_of', $name)) . '">' . $base
            . '<input type="hidden" name="op" value="follow">';
        foreach (follow_events($sid) as $e) {
            echo '<label class="fw-chip"><input type="checkbox" name="what[]" value="' . h($e) . '"' . (in_array($e, $chosen, true) ? ' checked' : '') . '><span>'
                . h(t('fw_ev_' . $e)) . '</span></label>';
        }
        echo '<button type="submit" class="btn small fw-save">' . site_icon('save') . h(t('fw_save')) . '</button></form>'
            . '<form method="post" class="fw-stop" action="' . $action . '">' . $base . '<input type="hidden" name="op" value="unfollow">'
            . '<button type="submit" class="btn small icon-only fw-unfollow" title="' . h(t('fw_stop')) . '" aria-label="' . h(t('fw_stop') . ': ' . $name) . '">'
            . site_icon('unfollow') . '</button></form></li>';
    }
    echo '</ul></section>';
}

// ---------------- the look for what happened ----------------

// After a page of a signed-in member went out (a GET of a page): the look for what the followed players did and for
// the member's own beaten times, at most every FOLLOW_SCAN_SECONDS
function follows_scan_later(): void
{
    static $asked = false;
    if ($asked || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !follows_on()) return;
    $viewer = community_viewer();
    if ($viewer === null) return;
    $member = $viewer['member'];
    if ($member !== null && (int) ($member['follow_checked'] ?? 0) > time() - FOLLOW_SCAN_SECONDS) return;
    $asked = true;
    register_shutdown_function(static function () use ($viewer): void {
        // the visitor's session and page go first: the look takes the time after them
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        ignore_user_abort(true);
        try {
            follows_scan($viewer);
        } catch (Throwable $e) {
            error_log('ZitroStats website: follows: ' . $e->getMessage());
        }
    });
}

function follows_scan(array $viewer): void
{
    if (!follows_on()) return;
    $owner = (string) $viewer['owner'];
    $servers = registered_servers();
    $member = $viewer['member'];
    // the member's own profiles of the climb servers ("your time was beaten")
    $mine = [];
    if (follow_beaten_on($member) && has_table('zs_climb_times') && has_table('zs_climb_runs')) {
        foreach ((array) $viewer['profiles'] as $p) {
            $sid = (int) ($p['server_id'] ?? 0);
            if (isset($servers[$sid]) && follow_climb($sid)) $mine[$sid][] = (int) $p['profile_id'];
        }
    }
    $follows = rows('SELECT server_id, profile_id, name, what, state FROM zs_web_follows WHERE owner=UNHEX(?)', [$owner]);
    if (!$follows && !$mine) return;
    if ($member === null) $member = community_atomic(static fn(): array => community_lock_member($viewer));
    $now = time();
    // one look at a time for a member, however many of the member's pages went out together
    if (!q('UPDATE zs_web_members SET follow_checked=? WHERE id=? AND follow_checked<=?', [$now, (int) $member['id'], $now - FOLLOW_SCAN_SECONDS])->rowCount()) return;
    $by = [];
    foreach ($follows as $f) {
        $sid = (int) $f['server_id'];
        if (!isset($servers[$sid])) continue;
        $by[$sid][(int) $f['profile_id']] = ['name'=>(string) $f['name'], 'events'=>follow_what_list((string) $f['what'], $sid), 'state'=>(string) $f['state'],
            'st'=>follow_state((string) $f['state']), 'owner'=>null, 'allowed'=>[]];
    }
    $notes = $states = $marks = [];
    foreach (array_unique(array_merge(array_keys($by), array_keys($mine))) as $sid) {
        $followed = $by[$sid] ?? [];
        if ($followed) {
            // who allows what: following at all, and the parts of the profile shown
            $who = follow_owners($sid, array_keys($followed));
            $privacy = follow_privacy(array_values(array_filter(array_column($who, 0))));
            foreach ($followed as $pid => &$f) {
                [$o, $current] = $who[$pid] ?? [null, null];
                if ((string) $current !== '') $f['name'] = mb_substr((string) $current, 0, 64);
                $f['owner'] = $o;
                $p = $o !== null ? ($privacy[strtolower($o)] ?? null) : null;
                $f['allowed'] = $p !== null && !$p['follow'] ? [] : array_values(array_filter($f['events'],
                    static fn(string $e): bool => $p === null || !isset($p['hidden'][FOLLOW_PART[$e]])));
            }
            unset($f);
        }
        if (follow_climb($sid)) {
            if (has_table('zs_climb_runs')) {
                $mark = follow_scan_runs($owner, $sid, $followed, $mine[$sid] ?? [], $notes);
                if ($mark !== null) $marks[$sid] = $mark;
            }
        } else {
            follow_scan_stats($sid, $followed, $notes);
        }
        if ($followed) follow_scan_uploads($sid, $followed, $notes);
        foreach ($followed as $pid => $f) {
            $state = follow_state_text($f['st']);
            if ($state !== $f['state'] || $f['name'] !== $by[$sid][$pid]['name']) $states[] = [$sid, $pid, $state, $f['name']];
        }
    }
    if (!$notes && !$states && !$marks) return;
    community_atomic(static function () use ($owner, $notes, $states, $marks): void {
        foreach ($states as [$sid, $pid, $state, $name]) {
            q('UPDATE zs_web_follows SET state=?, name=? WHERE owner=UNHEX(?) AND server_id=? AND profile_id=?', [$state, $name, $owner, $sid, $pid]);
        }
        foreach ($marks as $sid => $mark) follow_mark_save($owner, $sid, $mark);
        foreach ($notes as [$kind, $sid, $target, $detail]) notify([$owner], $kind, $sid, $target, $detail);
    });
}

// Is a run decided for good: approved, and its tape looked at by the game (which may still send it to a check): its
// replay, or a mark the tape leaves - no replay, the route classified, the longest step measured (these stay when the
// replay of a best goes for a better run). An approved run without any is taken as it is FOLLOW_TAPE_SECONDS after
// it was first seen (a game that keeps no tapes: the tape comes seconds after the finish).
function follow_run_final(array $r, int $since, int $now): bool
{
    if ((string) $r['status'] !== 'approved') return false;
    return (int) $r['replay'] === 1 || ((int) $r['flag_bits'] & (CRF_NO_REPLAY | CRF_CLASSIFIED)) !== 0 || (float) $r['max_step_px'] > 0
        || $now - $since >= FOLLOW_TAPE_SECONDS;
}

// Can a waiting run of a followed player ($pid) still give an event the follower chose: a record, the player's best
// (a first finish is one), or a coop run of a squad the player was in (its first finish)
function follow_run_may_tell(array $r, int $pid, array $allowed): bool
{
    $bits = (int) $r['flag_bits'];
    if (($bits & CRF_WR) !== 0 && in_array('record', $allowed, true)) return true;
    if ((int) $r['account_id'] !== $pid) return in_array('first', $allowed, true);
    return ($bits & CRF_PB) !== 0 && (in_array('first', $allowed, true) || in_array('pb', $allowed, true));
}

// the runs of others past the member's own times that still wait: run:profile:first seen, separated by commas
function follow_wait_list(string $text): array
{
    $out = [];
    foreach (explode(',', $text) as $item) {
        if (preg_match('/^([0-9]{1,10}):([0-9]{1,10}):([0-9]{1,10})$/D', $item, $m)) $out[(int) $m[1]] = [(int) $m[2], (int) $m[3]];
    }
    return $out;
}

function follow_wait_text(array $wait): string
{
    // the newest, as many as the column holds (1000 characters)
    ksort($wait);
    $items = [];
    foreach (array_slice($wait, -FOLLOW_WAIT_MAX, null, true) as $run => [$pid, $since]) $items[] = $run . ':' . $pid . ':' . $since;
    while ($items && strlen(implode(',', $items)) > 1000) array_shift($items);
    return implode(',', $items);
}

// The runs of a climb server after the member's mark: the events of the followed players ($followed: [profile =>
// follow], their states change here) and the member's own times other players went past ($mine: the member's
// profiles of the server). Adds the notifications to $notes; the new mark [last run, highest run, waiting] or null.
function follow_scan_runs(string $owner, int $sid, array &$followed, array $mine, array &$notes): ?array
{
    $mark = row('SELECT last_run, max_seen, waiting FROM zs_web_follow_marks WHERE owner=UNHEX(?) AND server_id=?', [$owner, $sid]);
    $max = (int) val('SELECT COALESCE(MAX(run_id), 0) FROM zs_climb_runs WHERE server_id=?', [$sid]);
    $dropped = $mark !== null && $max < (int) $mark['max_seen'];
    if ($dropped) {
        // the newest runs of the server were deleted (a map reset, a reset of the server; the game gives their ids
        // again to new runs): the look goes on from the highest run left, the waiting runs still there stay (a
        // waited run counts only with its player, below)
        foreach ($followed as &$f) {
            $f['st']['from'] = min($f['st']['from'], $max);
            $f['st']['wait'] = array_filter($f['st']['wait'], static fn(int $run): bool => $run <= $max, ARRAY_FILTER_USE_KEY);
        }
        unset($f);
        $kept = array_filter(follow_wait_list((string) $mark['waiting']), static fn(int $run): bool => $run <= $max, ARRAY_FILTER_USE_KEY);
        $mark = ['last_run'=>min((int) $mark['last_run'], $max), 'max_seen'=>$max, 'waiting'=>follow_wait_text($kept)];
    }
    $fresh = $mark === null;
    if ($fresh) {
        // the first look at the server: from the start of the follows of it (none: from now on). 7.7.0 (audit WWW-36):
        // a follow begun before the server's first run starts at 0; a 0 not read from the runs (a follow of before
        // 7.7.0, a server without the table of runs then) still means from now on
        $last = $max;
        foreach ($followed as $f) {
            if ($f['st']['from'] > 0 || !empty($f['st']['runs'])) $last = min($last, $f['st']['from']);
        }
        $mark = ['last_run'=>$last, 'max_seen'=>$max, 'waiting'=>''];
    }
    $from = (int) $mark['last_run'];
    $upto = min($max, $from + FOLLOW_WINDOW);
    $now = time();
    $cols = 'r.run_id, r.account_id, r.player_name, r.map_name, r.climb_mode, r.ticks, r.ms, r.status, r.flag_bits, r.replay, r.max_step_px, r.run_date';
    $members = follow_members_current($sid);

    // the runs of others faster than the member's best approved time on their map, from slower than it (or from no
    // time): approved ones are told, waiting ones are looked at again (with the member's time of then). A best time
    // made by a later run was beaten by nobody (while a faster one waits for its decision, the run of the approved time
    // is not known)
    $found = [];
    $markWait = follow_wait_list((string) $mark['waiting']);
    $minePids = implode(',', array_map('intval', $mine));
    if ($mine) {
        $sql = "SELECT $cols, t.account_id AS mine, t.approved_ticks FROM zs_climb_runs r
            JOIN zs_climb_times t ON t.server_id=r.server_id AND t.map_name=r.map_name AND t.climb_mode=r.climb_mode AND t.account_id IN ($minePids)
            WHERE r.server_id=? AND %s AND r.account_id NOT IN ($minePids) AND r.status IN ('approved','pending') AND r.ticks>0
            AND t.approved_ticks>0 AND r.ticks<t.approved_ticks AND (r.prev_ticks=0 OR r.prev_ticks>=t.approved_ticks)
            AND (t.best_ticks<>t.approved_ticks OR t.best_run=0 OR t.best_run<r.run_id)";
        if ($upto > $from) {
            $found = rows(sprintf($sql, 'r.run_id>? AND r.run_id<=?') . ' ORDER BY r.run_id LIMIT 200', [$sid, $from, $upto]);
            if (count($found) === 200) $upto = max($from, (int) end($found)['run_id'] - 1);
        }
        if ($markWait) $found = array_merge($found, rows(sprintf($sql, 'r.run_id IN (' . implode(',', array_keys($markWait)) . ')'), [$sid]));
    }

    // the runs of the followed players: as the runner, and as one of the squad of a coop run (its record and first
    // finish only); without the list of the squads (an older game) the runner alone
    $want = [];
    foreach ($followed as $pid => $f) {
        if (array_intersect($f['allowed'], ['record', 'first', 'pb'])) $want[] = (int) $pid;
    }
    $runs = $pairs = [];
    if ($want && $upto > $from) {
        $in = implode(',', $want);
        $a = rows("SELECT $cols FROM zs_climb_runs r WHERE r.server_id=? AND r.run_id>? AND r.run_id<=? AND r.account_id IN ($in) ORDER BY r.run_id LIMIT "
            . FOLLOW_RUNS_PER_SCAN, [$sid, $from, $upto]);
        if (count($a) === FOLLOW_RUNS_PER_SCAN) $upto = (int) end($a)['run_id'];
        $b = [];
        if ($members) {
            $b = rows("SELECT m.account_id AS member, $cols FROM zs_climb_run_members m JOIN zs_climb_runs r ON r.server_id=m.server_id AND r.run_id=m.run_id
                WHERE m.server_id=? AND m.run_id>? AND m.run_id<=? AND m.account_id IN ($in) AND r.account_id<>m.account_id ORDER BY m.run_id LIMIT "
                . FOLLOW_RUNS_PER_SCAN, [$sid, $from, $upto]);
            if (count($b) === FOLLOW_RUNS_PER_SCAN) $upto = max($from, (int) end($b)['run_id'] - 1);
        }
        foreach ($a as $r) {
            if ((int) $r['run_id'] > $upto) continue;
            $runs[(int) $r['run_id']] = $r;
            $pairs[] = [(int) $r['run_id'], (int) $r['account_id']];
        }
        foreach ($b as $r) {
            if ((int) $r['run_id'] > $upto) continue;
            $runs[(int) $r['run_id']] = $r;
            $pairs[] = [(int) $r['run_id'], (int) $r['member']];
        }
    }
    // and their runs that waited
    $waitRuns = [];
    foreach ($followed as $pid => $f) {
        foreach (array_keys($f['st']['wait']) as $run) $waitRuns[(int) $run][] = (int) $pid;
    }
    if ($waitRuns) {
        // an id the game gave again to another run (after the newest runs were deleted) is not the waited run: a
        // waited run counts only with its player, the runner or one of the squad
        $loaded = rows("SELECT $cols FROM zs_climb_runs r WHERE r.server_id=? AND r.run_id IN (" . implode(',', array_keys($waitRuns)) . ')', [$sid]);
        $others = $squads = [];
        foreach ($loaded as $r) {
            foreach ($waitRuns[(int) $r['run_id']] as $pid) {
                if ((int) $r['account_id'] !== $pid) $others[(int) $r['run_id']] = true;
            }
        }
        if ($others && $members) {
            foreach (rows('SELECT run_id, account_id FROM zs_climb_run_members WHERE server_id=? AND run_id IN (' . implode(',', array_keys($others)) . ')', [$sid]) as $m) {
                $squads[(int) $m['run_id']][(int) $m['account_id']] = true;
            }
        }
        foreach ($loaded as $r) {
            $run = (int) $r['run_id'];
            $runs[$run] = $r;
            foreach ($waitRuns[$run] as $pid) {
                if ((int) $r['account_id'] === $pid || isset($squads[$run][$pid])) $pairs[] = [$run, $pid];
            }
        }
    }

    // the member's own times
    $newMarkWait = [];
    if ($found) {
        // a coop run of the member's own squad is no other player's
        $coop = [];
        $coopRuns = [];
        foreach ($found as $r) {
            if ((string) $r['climb_mode'] === 'coop') $coopRuns[(int) $r['run_id']] = true;
        }
        if ($coopRuns && $members) {
            foreach (rows('SELECT run_id FROM zs_climb_run_members WHERE server_id=? AND run_id IN (' . implode(',', array_keys($coopRuns)) . ") AND account_id IN ($minePids)", [$sid]) as $r) {
                $coop[(int) $r['run_id']] = true;
            }
        } elseif ($coopRuns) {
            $coop = $coopRuns;
        }
        $best = [];
        foreach ($found as $r) {
            $run = (int) $r['run_id'];
            $waited = isset($markWait[$run]);
            if (isset($coop[$run]) || (!$waited && ($run <= $from || $run > $upto))) continue;
            $since = $waited ? $markWait[$run][1] : $now;
            if (follow_run_final($r, $since, $now)) {
                // one notification a map: the fastest run past the member's time
                $key = mb_strtolower((string) $r['map_name'], 'UTF-8') . "\0" . $r['climb_mode'];
                if (!isset($best[$key]) || (int) $r['ticks'] < (int) $best[$key]['ticks']) $best[$key] = $r;
            } elseif ($now - $since < FOLLOW_WAIT_DAYS * 86400) {
                $newMarkWait[$run] = [(int) $r['mine'], $since];
            }
        }
        if (count($best) > FOLLOW_BEATEN_SINGLE) {
            // the newest first
            usort($best, static fn(array $a, array $b): int => (int) $b['run_id'] <=> (int) $a['run_id']);
            $notes[] = follow_note_list('my_beaten', $sid, (int) $best[0]['mine'], '', 'b', array_map(static fn(array $r): array => [(int) $r['run_id'],
                (string) $r['map_name'], (int) $r['ms'], mb_substr((string) $r['player_name'], 0, 24)], $best));
        } else {
            foreach ($best as $r) {
                $notes[] = ['my_beaten', $sid, (string) $r['map_name'], json_encode(['r'=>(int) $r['run_id'], 'ms'=>(int) $r['ms'],
                    'by'=>mb_substr((string) $r['player_name'], 0, 64), 'my'=>ticks_ms((int) $r['approved_ticks'])], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)];
            }
        }
    }

    // the followed players: what is decided for good gives its event, what waits is looked at again
    $cands = $newWaits = [];
    foreach ($pairs as [$run, $pid]) {
        if (!isset($followed[$pid], $runs[$run])) continue;
        $st = $followed[$pid]['st'];
        $waited = isset($st['wait'][$run]);
        if (!$waited && $run <= $st['from']) continue;
        $r = $runs[$run];
        $since = $waited ? $st['wait'][$run] : $now;
        if (follow_run_final($r, $since, $now)) {
            $cands[$pid][$run] = $r;
        } elseif (in_array((string) $r['status'], ['approved', 'pending'], true) && $now - $since < FOLLOW_WAIT_DAYS * 86400
            && follow_run_may_tell($r, $pid, $followed[$pid]['allowed'])) {
            $newWaits[$pid][$run] = $since;
        }
    }
    // the first finish: no approved run of the player on the map and mode before this one
    $firsts = [];
    if ($cands) {
        $pids = implode(',', array_keys($cands));
        $maps = [];
        foreach ($cands as $list) {
            foreach ($list as $r) $maps[mb_strtolower((string) $r['map_name'], 'UTF-8')] = (string) $r['map_name'];
        }
        foreach (array_chunk(array_values($maps), 300) as $chunk) {
            $slots = implode(',', array_fill(0, count($chunk), '?'));
            $sql = $members
                ? "SELECT m.account_id AS pid, r.map_name, r.climb_mode, MIN(r.run_id) AS first FROM zs_climb_run_members m
                    JOIN zs_climb_runs r ON r.server_id=m.server_id AND r.run_id=m.run_id WHERE m.server_id=? AND m.account_id IN ($pids)
                    AND r.status='approved' AND r.map_name IN ($slots) GROUP BY m.account_id, r.map_name, r.climb_mode"
                : "SELECT account_id AS pid, map_name, climb_mode, MIN(run_id) AS first FROM zs_climb_runs WHERE server_id=? AND account_id IN ($pids)
                    AND status='approved' AND map_name IN ($slots) GROUP BY account_id, map_name, climb_mode";
            foreach (rows($sql, array_merge([$sid], $chunk)) as $r) {
                $firsts[(int) $r['pid'] . "\0" . mb_strtolower((string) $r['map_name'], 'UTF-8') . "\0" . $r['climb_mode']] = (int) $r['first'];
            }
        }
    }
    foreach ($cands as $pid => $list) {
        ksort($list);
        $items = [];
        foreach ($list as $run => $r) {
            // one event a run, the strongest the follower chose: a record, a first finish, a personal best
            $kinds = [];
            if ((int) $r['flag_bits'] & CRF_WR) $kinds[] = 'record';
            if (($firsts[$pid . "\0" . mb_strtolower((string) $r['map_name'], 'UTF-8') . "\0" . $r['climb_mode']] ?? 0) === $run) $kinds[] = 'first';
            if ((int) $r['account_id'] === $pid && ((int) $r['flag_bits'] & CRF_PB)) $kinds[] = 'pb';
            foreach ($kinds as $k) {
                if (!in_array($k, $followed[$pid]['allowed'], true)) continue;
                $items[] = [$run, (string) $r['map_name'], $k, (int) $r['ms'], substr((string) $r['run_date'], 0, 16)];
                break;
            }
        }
        if ($items) $notes[] = follow_note_runs($sid, $pid, $followed[$pid]['name'], $items);
    }
    foreach ($followed as $pid => &$f) $f['st']['wait'] = $newWaits[$pid] ?? [];
    unset($f);
    $waiting = follow_wait_text($newMarkWait);
    if (!$fresh && !$dropped && $upto === (int) $mark['last_run'] && $max === (int) $mark['max_seen'] && $waiting === (string) $mark['waiting']) return null;
    return [max($from, $upto), $max, $waiting];
}

// The ranking and the achievements of the followed players of a server that is not a climb one
function follow_scan_stats(int $sid, array &$followed, array &$notes): void
{
    if (!$followed) return;
    $stats = follow_stats($sid, array_keys($followed));
    foreach ($followed as $pid => &$f) {
        $p = $stats[$pid] ?? null;
        if ($p === null) continue;
        // a better band than ever before (a place going up and down around #10 is told once)
        if ($p['band'] > 0 && ($f['st']['band'] === 0 || $p['band'] < $f['st']['band'])) {
            if (in_array('rank', $f['allowed'], true)) {
                $notes[] = ['fw_rank', $sid, $f['name'], json_encode(['p'=>$pid, 'b'=>$p['band'], 'r'=>$p['rank']], JSON_THROW_ON_ERROR)];
            }
            $f['st']['band'] = $p['band'];
        }
        if ($f['st']['ach'] === null) {
            $f['st']['ach'] = $p['ach'];
            continue;
        }
        $new = array_values(array_diff($p['ach'], $f['st']['ach']));
        if ($new && in_array('achievement', $f['allowed'], true)) {
            $names = array_map(static fn(string $hash): string => $p['names'][$hash], $new);
            $notes[] = follow_note_list('fw_ach', $sid, $pid, $f['name'], 'a', $names);
        }
        $f['st']['ach'] = array_values(array_unique(array_merge($f['st']['ach'], $p['ach'])));
    }
    unset($f);
}

// The packages of the followed players approved on the server (lib/uploads.php, zs_web_upload_maps): told once for a
// member followed through several profiles
function follow_scan_uploads(int $sid, array &$followed, array &$notes): void
{
    if (!social_ready('credits')) return;
    $owners = [];
    $since = PHP_INT_MAX;
    foreach ($followed as $pid => &$f) {
        if ($f['st']['up'] === 0) $f['st']['up'] = time();
        if ($f['owner'] === null) continue;
        $owners[strtolower($f['owner'])][] = $pid;
        $since = min($since, $f['st']['up']);
    }
    unset($f);
    if (!$owners) return;
    $rows = rows('SELECT LOWER(HEX(owner)) AS o, name, kind, approved FROM zs_web_upload_maps WHERE server_id=? AND owner IN ('
        . implode(',', array_fill(0, count($owners), 'UNHEX(?)')) . ') AND approved>? ORDER BY approved, name LIMIT 2000', array_merge([$sid], array_keys($owners), [$since]));
    if (!$rows) return;
    foreach ($owners as $o => $pids) {
        $told = false;
        foreach ($pids as $pid) {
            $up = $followed[$pid]['st']['up'];
            $maps = [];
            foreach ($rows as $r) {
                if ((string) $r['o'] !== $o || (int) $r['approved'] <= $up) continue;
                $maps[] = [(string) $r['name'], (string) $r['kind'] === 'updated' ? 'u' : 'a'];
                $followed[$pid]['st']['up'] = max($followed[$pid]['st']['up'], (int) $r['approved']);
            }
            if ($maps && !$told && in_array('upload', $followed[$pid]['allowed'], true)) {
                $notes[] = follow_note_list('fw_upload', $sid, $pid, $followed[$pid]['name'], 'm', $maps);
                $told = true;
            }
        }
    }
}

// ---------------- the notifications ----------------

function follow_json(array $detail): string
{
    return json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

// the runs of one followed player: the counts of the kinds and the newest runs, as many as the column takes
function follow_note_runs(int $sid, int $pid, string $name, array $items): array
{
    $c = [0, 0, 0];
    foreach ($items as $i) $c[(int) array_search($i[2], ['record', 'first', 'pb'], true)]++;
    $detail = ['p'=>$pid, 'c'=>$c, 'r'=>[]];
    foreach (array_reverse($items) as [$run, $map, $kind, $ms, $at]) {
        if (count($detail['r']) >= FOLLOW_ITEMS_MAX) break;
        $try = $detail;
        $try['r'][] = [$run, $map, $kind[0], $ms, $at];
        if (mb_strlen(follow_json($try), 'UTF-8') > 400) break;
        $detail = $try;
    }
    return ['fw_climb', $sid, $name, follow_json($detail)];
}

// the maps of a package or the achievements of one followed player, or the beaten times of the member's own profile $pid
// ($key: m, a or b), as many as the column takes
function follow_note_list(string $kind, int $sid, int $pid, string $name, string $key, array $list): array
{
    $detail = ['p'=>$pid, 'n'=>count($list), $key=>[]];
    foreach ($list as $item) {
        if (count($detail[$key]) >= FOLLOW_ITEMS_MAX) break;
        $try = $detail;
        $try[$key][] = $item;
        if (mb_strlen(follow_json($try), 'UTF-8') > 400) break;
        $detail = $try;
    }
    return [$kind, $sid, $name, follow_json($detail)];
}

function follow_plural(string $key, int $n): string
{
    if ($n === 1) return t($key . '_one');
    $last = $n % 10;
    $tens = $n % 100;
    $few = lang() === 'pl' && $last >= 2 && $last <= 4 && ($tens < 12 || $tens > 14);
    return t($key . ($few ? '_few' : '_many'), fmt_num($n));
}

function follow_kind_icon(string $kind): string
{
    return ['record'=>'trophy', 'first'=>'finish', 'pb'=>'medal'][$kind] ?? 'following';
}

// A notification of a followed player (or of the member's beaten time) in words: [icon, text, link, the runs or
// maps one by one ([name, words, link]), how many more there were]
function follow_notify_view(array $n, string $server): array
{
    $sid = (int) $n['server_id'];
    $name = (string) $n['target'];
    $d = json_decode((string) $n['detail'], true);
    if (!is_array($d)) $d = [];
    $pid = (int) ($d['p'] ?? 0);
    $profile = $pid > 0 && $sid > 0 ? url(['s'=>$sid, 'p'=>'player', 'id'=>$pid]) : '';
    $runUrl = static fn(int $run): string => $run > 0 && $sid > 0 ? url(['s'=>$sid, 'p'=>'run', 'run'=>$run]) : '';
    $mapUrl = static fn(string $map): string => $map !== '' && $sid > 0 ? url(['s'=>$sid, 'p'=>'map', 'map'=>$map]) : '';
    switch ((string) $n['kind']) {
        case 'fw_climb':
            $c = array_map('intval', array_pad(array_slice(array_values((array) ($d['c'] ?? [])), 0, 3), 3, 0));
            $runs = [];
            foreach ((array) ($d['r'] ?? []) as $r) {
                if (!is_array($r) || count($r) < 4) continue;
                $runs[] = [(int) $r[0], (string) $r[1], ['r'=>'record', 'f'=>'first', 'p'=>'pb'][(string) $r[2]] ?? 'pb', (int) $r[3], (string) ($r[4] ?? '')];
            }
            $total = array_sum($c);
            if ($total <= 1 && count($runs) === 1) {
                [$run, $map, $kind, $ms] = $runs[0];
                return [follow_kind_icon($kind), t('nt_fw_one_' . $kind, $name, $map, fmt_ms($ms), $server), $runUrl($run)];
            }
            $parts = [];
            foreach (['record', 'first', 'pb'] as $i => $kind) {
                if ($c[$i] > 0) $parts[] = follow_plural('fw_n_' . $kind, $c[$i]);
            }
            $items = [];
            foreach ($runs as [$run, $map, $kind, $ms, $at]) $items[] = [$map, t('fw_kind_' . $kind) . ' · ' . fmt_ms($ms) . ($at !== '' ? ' · ' . $at : ''), $runUrl($run)];
            return [follow_kind_icon($c[0] ? 'record' : ($c[1] ? 'first' : 'pb')), t('nt_fw_many', $name, implode(', ', $parts), $server), $profile, $items,
                max(0, $total - count($items))];
        case 'fw_upload':
            $maps = [];
            foreach ((array) ($d['m'] ?? []) as $m) {
                if (is_array($m) && is_string($m[0] ?? null)) $maps[] = [$m[0], ($m[1] ?? '') === 'u'];
            }
            $total = max((int) ($d['n'] ?? 0), count($maps));
            if ($total === 1 && count($maps) === 1) return ['upload', t('nt_fw_upload_one', $name, $maps[0][0], $server), $mapUrl($maps[0][0])];
            $items = array_map(static fn(array $m): array => [$m[0], t($m[1] ? 'fw_up_updated' : 'fw_up_added'), $mapUrl($m[0])], $maps);
            return ['upload', t('nt_fw_upload_many', $name, fmt_num($total), $server), $profile, $items, max(0, $total - count($items))];
        case 'fw_rank':
            return ['crown', t('nt_fw_rank', $name, fmt_num((int) ($d['r'] ?? 0)), (string) (int) ($d['b'] ?? 0), $server), $profile];
        case 'fw_ach':
            $names = array_values(array_filter((array) ($d['a'] ?? []), 'is_string'));
            $total = max((int) ($d['n'] ?? 0), count($names));
            if ($total === 1 && count($names) === 1) return ['award', t('nt_fw_ach_one', $name, $names[0], $server), $profile];
            return ['award', t('nt_fw_ach_many', $name, fmt_num($total), implode(', ', $names) . ($total > count($names) ? ' …' : ''), $server), $profile];
        case 'my_beaten':
            if (isset($d['b'])) {
                $items = [];
                foreach ((array) $d['b'] as $b) {
                    if (is_array($b) && count($b) >= 4) $items[] = [(string) $b[1], (string) $b[3] . ' · ' . fmt_ms((int) $b[2]), $runUrl((int) $b[0])];
                }
                $total = max((int) ($d['n'] ?? 0), count($items));
                return ['timer', t('nt_beaten_many', follow_plural('fw_n_beaten', $total), $server), $profile, $items, $total - count($items)];
            }
            return ['timer', t('nt_my_beaten', $name, fmt_ms((int) ($d['my'] ?? 0)), (string) ($d['by'] ?? '?'), fmt_ms((int) ($d['ms'] ?? 0)), $server),
                $runUrl((int) ($d['r'] ?? 0))];
    }
    return ['flag', (string) $n['kind'], ''];
}
