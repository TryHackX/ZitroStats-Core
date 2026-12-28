<?php
// 7.5.0 (second part): what the new community features share. The kinds of ratings (a map, a run, a list of maps,
// a player) and which of them the game reads; whether the database has the new tables and values yet
// (tools/community.sql: a site whose database was not upgraded works as before); the checks of a rating by its
// kind; the averages of the kinds the game does not read; the scores kept on the lists.
declare(strict_types=1);

// The kinds of ratings. Only a map's and a run's go to zs_web_ratings, the table the game reads (!randomrated) and
// whose kind is ENUM('map','run'): a list's and a player's live in zs_web_member_ratings alone.
const RATING_KINDS = ['map', 'run', 'list', 'player'];
// a list's average shows from 3 ratings, a player's from 5 (fewer say little and would tell who gave them)
const RATING_LEAST = ['map' => 1, 'run' => 1, 'list' => 3, 'player' => 5];

function rating_shared(string $kind): bool
{
    return $kind === 'map' || $kind === 'run';
}

// Has the database the part $what of the second part of 7.5.0 (tools/community.sql)?
function social_ready(string $what): bool
{
    static $memo = [];
    if (isset($memo[$what])) return $memo[$what];
    try {
        $ok = match ($what) {
            'kinds' => enum_has('zs_web_member_ratings', 'kind', 'player'),
            'members' => has_column('zs_web_members', 'rate_me') && has_column('zs_web_members', 'follow_me'),
            'lists' => has_column('zs_web_lists', 'score_n') && has_table('zs_web_list_hits'),
            'follows' => has_table('zs_web_follows') && has_table('zs_web_follow_marks') && has_column('zs_web_members', 'follow_checked')
                && has_column('zs_web_follow_marks', 'waiting'),
            'tiers' => has_table('zs_web_tier_votes') && has_table('zs_web_tier_reviews') && has_column('zs_web_tier_reviews', 'job'),
            'credits' => has_table('zs_web_upload_maps'),
            'unrotate' => enum_has('zs_web_requests', 'kind', 'unrotate'),
            // 7.6.0: comments, messages, friends, blocks and reports (tools/community.sql); the last values of the
            // ENUM too, so a half-applied update leaves the features off instead of failing their writes
            'talk' => has_table('zs_web_comments') && has_table('zs_web_comment_votes') && has_table('zs_web_pm_threads')
                && has_table('zs_web_pm_messages') && has_table('zs_web_pm_typing') && has_table('zs_web_friends') && has_table('zs_web_blocks')
                && has_table('zs_web_content_reports') && has_column('zs_web_members', 'joined') && has_column('zs_web_members', 'pm_until')
                && has_column('zs_web_members', 'social_pid') && enum_has('zs_web_member_events', 'action', 'report'),
            default => false,
        };
    } catch (Throwable $e) {
        error_log('ZitroStats website: schema of 7.5.0: ' . $e->getMessage());
        $ok = false;
    }
    return $memo[$what] = $ok && community_ready();
}

// May the members rate this kind (on server $sid) now: the switches of Admin -> Community and the database.
function rating_kind_open(string $kind, int $sid = 0): bool
{
    if (!community_ready()) return false;
    $s = community_settings();
    return match ($kind) {
        'map' => (bool) $s['rate_maps'],
        'run' => (bool) $s['rate_runs'],
        'list' => $s['list_rate'] && lists_ready() && social_ready('kinds') && social_ready('lists'),
        'player' => in_array($sid > 0 ? $sid : server_id(), $s['player_rate_servers'], true) && social_ready('kinds') && social_ready('members'),
        default => false,
    };
}

// What a member must meet to rate a subject, by its kind (inside the rating's transaction): a map or a run as
// before (the minutes and the map played, community_requirements); a public list of another member; a player who
// takes ratings, none of the member's own profiles, after the minutes of Admin -> Community on that server.
function rating_kind_check(array $viewer, string $kind, int $sid, string $target, string $map): void
{
    if (rating_shared($kind)) {
        community_requirements($viewer, $sid, $map);
        return;
    }
    if ($kind === 'list') {
        $l = ctype_digit($target) ? row('SELECT HEX(owner) AS owner_hex, server_id, visibility, state FROM zs_web_lists WHERE id=?', [(int) $target]) : null;
        if ($l === null || (int) $l['server_id'] !== $sid || !list_public($l)) throw new CommunityRefusal(404, t('rate_list_gone'));
        if (hash_equals(strtolower((string) $l['owner_hex']), strtolower((string) $viewer['owner']))) throw new CommunityRefusal(403, t('rate_own_list'));
        $s = community_settings();
        if ($s['min_minutes'] > 0 && community_minutes($viewer['profiles'], $sid) < $s['min_minutes']) {
            throw new CommunityRefusal(403, t('rate_need_time', $s['min_minutes']));
        }
        return;
    }
    if ($kind === 'player') {
        $pid = ctype_digit($target) ? (int) $target : 0;
        if ($pid < 1 || rating_kind_own($viewer, 'player', $sid, $target)) throw new CommunityRefusal(403, t('rate_own_player'));
        if (!player_rating_on($sid, $pid)) throw new CommunityRefusal(403, t('rate_player_off'));
        $least = (int) community_set('player_rate_minutes');
        if ($least > 0 && community_minutes($viewer['profiles'], $sid) < $least) throw new CommunityRefusal(403, t('rate_need_time', $least));
        return;
    }
    throw new CommunityRefusal(400, t('failed'));
}

// Does the player of ($sid, $pid) take ratings: its member turned them on (rate_me), and they are on for the server.
function player_rating_on(int $sid, int $pid): bool
{
    if (!rating_kind_open('player', $sid)) return false;
    $owner = community_profile_owner($sid, $pid);
    if ($owner === null) return false;
    return (int) val('SELECT rate_me FROM zs_web_members WHERE owner=UNHEX(?)', [$owner]) === 1;
}

// The page of a rated subject (the moderation, the member's list of ratings).
function rating_item_url(array $r): string
{
    $sid = (int) $r['server_id'];
    $target = (string) $r['target'];
    return match ((string) ($r['kind'] ?? 'map')) {
        'run' => url(['s'=>$sid, 'p'=>'run', 'run'=>(int) strtok($target, '@')]),
        'list' => url(['s'=>$sid, 'p'=>'list', 'id'=>(int) $target]),
        'player' => url(['s'=>$sid, 'p'=>'player', 'id'=>(int) $target]),
        default => url(['s'=>$sid, 'p'=>'map', 'map'=>(string) ($r['map'] ?? '') !== '' ? $r['map'] : $r['name']]),
    };
}

// The counted ratings of subjects of a kind the game does not read: [sid][target] => [count, mean steps].
function rating_member_sums(string $kind, array $pairs): array
{
    if (!$pairs || rating_shared($kind) || !social_ready('kinds')) return [];
    $marks = $args = [];
    foreach ($pairs as [$sid, $target]) {
        $marks[] = '(?,?)';
        array_push($args, (int) $sid, (string) $target);
    }
    $out = [];
    foreach (array_chunk($marks, 400) as $i => $chunk) {
        $slice = array_slice($args, $i * 800, count($chunk) * 2);
        foreach (rows("SELECT server_id, target, COUNT(*) AS n, AVG(score) AS mean FROM zs_web_member_ratings WHERE kind=? AND state='counted'
            AND (server_id, target) IN (" . implode(',', $chunk) . ') GROUP BY server_id, target', array_merge([$kind], $slice)) as $r) {
            $out[(int) $r['server_id']][(string) $r['target']] = [(int) $r['n'], (float) $r['mean']];
        }
    }
    // a player who turned the ratings off (or on a server where they are off) has no average, also for the raters
    return $kind === 'player' ? rating_players_open($out) : $out;
}

// The sums of players ([sid][profile] => ...) of those whose ratings are on: their member allows them (rate_me)
function rating_players_open(array $sums): array
{
    foreach ($sums as $sid => $list) {
        if (!rating_kind_open('player', (int) $sid)) {
            unset($sums[$sid]);
            continue;
        }
        $owners = follow_owners((int) $sid, array_keys($list));
        $hex = array_values(array_unique(array_filter(array_map(static fn(array $o): string => strtolower((string) $o[0]), $owners))));
        $on = [];
        if ($hex) {
            foreach (rows('SELECT LOWER(HEX(owner)) AS o FROM zs_web_members WHERE rate_me=1 AND owner IN (' . implode(',', array_fill(0, count($hex), 'UNHEX(?)')) . ')', $hex) as $r) {
                $on[(string) $r['o']] = true;
            }
        }
        foreach (array_keys($list) as $pid) {
            if (!isset($on[strtolower((string) ($owners[(int) $pid][0] ?? ''))])) unset($sums[$sid][$pid]);
        }
    }
    return $sums;
}

// The score kept on lists (zs_web_lists.score_sum, score_n: the counted ratings) counted again: the lists $ids, or
// all of them (null: the hourly clean-up, and after a change of many ratings at once). Never touches `updated`,
// which tells the game that the lists changed.
function lists_rescore(?array $ids = null): void
{
    if (!social_ready('lists') || !social_ready('kinds')) return;
    if ($ids !== null) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if (!$ids) return;
    }
    $sums = [];
    $filter = $ids === null ? '' : ' AND target IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    foreach (rows("SELECT target, SUM(score) AS total, COUNT(*) AS n FROM zs_web_member_ratings WHERE kind='list' AND state='counted'$filter GROUP BY target",
        $ids === null ? [] : array_map('strval', $ids)) as $r) {
        if (ctype_digit((string) $r['target'])) $sums[(int) $r['target']] = [(int) $r['total'], (int) $r['n']];
    }
    $lists = $ids === null ? rows('SELECT id, score_sum, score_n FROM zs_web_lists')
        : rows('SELECT id, score_sum, score_n FROM zs_web_lists WHERE id IN (' . implode(',', $ids) . ')');
    foreach ($lists as $l) {
        [$total, $n] = $sums[(int) $l['id']] ?? [0, 0];
        if ($total !== (int) $l['score_sum'] || $n !== (int) $l['score_n']) {
            q('UPDATE zs_web_lists SET score_sum=?, score_n=? WHERE id=?', [$total, $n, (int) $l['id']]);
        }
    }
}

// A member's own switch (rate_me, follow_me, beaten_on of zs_web_members); $default without a row or the column.
function member_switch(string $ownerHex, string $column, bool $default): bool
{
    if (!in_array($column, ['rate_me', 'follow_me', 'beaten_on'], true) || !social_ready('members')) return $default;
    $v = val("SELECT $column FROM zs_web_members WHERE owner=UNHEX(?)", [$ownerHex]);
    return $v === null ? $default : (int) $v === 1;
}

// Is the subject the member's own: a list of theirs, a game profile of theirs (one of the account's or one whose
// member is the account). Its page shows the average without the stars to click.
function rating_kind_own(array $viewer, string $kind, int $sid, string $target): bool
{
    if ($kind === 'list') {
        $owner = ctype_digit($target) ? val('SELECT HEX(owner) FROM zs_web_lists WHERE id=?', [(int) $target]) : null;
        return $owner !== null && hash_equals(strtolower((string) $owner), strtolower((string) $viewer['owner']));
    }
    if ($kind === 'player') {
        $pid = ctype_digit($target) ? (int) $target : 0;
        if (in_array($pid, community_profile_ids($viewer['profiles'], $sid), true)) return true;
        $owner = $pid > 0 ? community_profile_owner($sid, $pid) : null;
        return $owner !== null && hash_equals(strtolower($owner), strtolower((string) $viewer['owner']));
    }
    return false;
}

// ---------------- the difficulty of climb maps from the players' votes (7.5.0) ----------------

// a map the moderation left at a median comes back to its list after this many more votes (or another median)
const TIER_REVIEW_AGAIN = 5;

// Do the players vote on the difficulty of the climb maps of $sid: the switch of Admin -> Community, the tables and
// a server whose decisions reach the game (lib/requests.php coop_requests_on) and whose finishes are known.
function tier_votes_on(int $sid): bool
{
    return (bool) community_set('tier_votes') && social_ready('tiers') && coop_requests_on($sid) && has_column('zs_climb_times', 'approved_ticks');
}

// the list "Difficulty" of Moderation -> Requests is there (any server)
function tier_view_on(): bool
{
    return (bool) community_set('tier_votes') && social_ready('tiers') && has_table('zs_climb_decisions');
}

// May the viewer set a difficulty from the votes: the admin always; a moderator when the admin allows it (mod_tier)
// and only where the admin set none ($tier 0: the library's own, from the runs)
function tier_can_decide(int $tier = 0): bool
{
    if (is_admin()) return true;
    return community_ready() && (bool) community_set('mod_tier') && community_role() === 'moderator' && $tier === 0;
}

// the lower median of the votes [1..6 => count]; 0 without votes
function tier_median(array $counts): int
{
    $need = intdiv(array_sum($counts) + 1, 2);
    if ($need < 1) return 0;
    $sum = 0;
    foreach ($counts as $tier => $n) {
        $sum += (int) $n;
        if ($sum >= $need) return (int) $tier;
    }
    return 0;
}

// The votes of one climb map: ['counts' => [1..6 => n], 'n' => all of them, 'median' => 1-6 or 0]
function tier_votes_of(int $sid, string $map): array
{
    return tier_votes_many($sid, [$map])[mb_strtolower($map, 'UTF-8')] ?? ['counts'=>array_fill(1, 6, 0), 'n'=>0, 'median'=>0];
}

// The votes of many maps of $sid, by the map's name in small letters (maps without votes are missing)
function tier_votes_many(int $sid, array $names): array
{
    $targets = array_values(array_unique(array_map(static fn($n) => mb_strtolower((string) $n, 'UTF-8'), $names)));
    if (!$targets) return [];
    $sql = 'SELECT target, COUNT(*) n';
    for ($t = 1; $t <= 6; $t++) $sql .= ", SUM(tier=$t) c$t";
    $marks = implode(',', array_fill(0, count($targets), '?'));
    $out = [];
    foreach (rows($sql . " FROM zs_web_tier_votes WHERE server_id=? AND target IN ($marks) GROUP BY target", array_merge([$sid], $targets)) as $r) {
        $counts = [];
        for ($t = 1; $t <= 6; $t++) $counts[$t] = (int) $r['c' . $t];
        $out[(string) $r['target']] = ['counts'=>$counts, 'n'=>(int) $r['n'], 'median'=>tier_median($counts)];
    }
    return $out;
}

function tier_votes_word(int $n): string
{
    return count_word($n, 'vote', 'votes', 'głos', 'głosy', 'głosów');
}

// The viewer's vote on a map (1-6), 0 without one
function tier_own_vote(?array $viewer, int $sid, string $map): int
{
    if ($viewer === null) return 0;
    return (int) val('SELECT tier FROM zs_web_tier_votes WHERE owner=UNHEX(?) AND server_id=? AND target=?',
        [$viewer['owner'], $sid, mb_strtolower($map, 'UTF-8')]);
}

// Why the viewer may not vote on $map of $sid, a key of the words ('' = he may): signed in, with an approved run of
// one of his profiles on the map (any mode)
function tier_vote_refusal(?array $viewer, int $sid, string $map): string
{
    if ($viewer === null) return 'tier_vote_signin';
    $ids = community_profile_ids($viewer['profiles'], $sid);
    if (!$ids) return 'tier_vote_finish';
    $marks = implode(',', array_fill(0, count($ids), '?'));
    return val("SELECT 1 FROM zs_climb_times WHERE server_id=? AND map_name=? AND account_id IN ($marks) AND approved_ticks>0 LIMIT 1",
        array_merge([$sid, $map], $ids)) ? '' : 'tier_vote_finish';
}

// The viewer's vote: a level 1-6; his own level again takes the vote back. The message of the answer.
function tier_vote(array $viewer, int $sid, string $map, int $tier): string
{
    if (!tier_votes_on($sid)) throw new CommunityRefusal(403, t('tier_vote_off'));
    if ($tier < 1 || $tier > 6) throw new CommunityRefusal(422, t('failed'));
    $m = climb_map_kind($sid, $map);
    if ($m === null) throw new CommunityRefusal(404, t('fav_no_map'));
    $name = (string) $m['name'];
    $why = tier_vote_refusal($viewer, $sid, $name);
    if ($why !== '') throw new CommunityRefusal(403, t($why));
    $target = mb_strtolower($name, 'UTF-8');
    $network = community_network();
    return community_atomic(static function () use ($viewer, $sid, $target, $name, $tier, $network): string {
        $member = community_lock_member($viewer);
        $old = (int) val('SELECT tier FROM zs_web_tier_votes WHERE owner=UNHEX(?) AND server_id=? AND target=? FOR UPDATE', [$viewer['owner'], $sid, $target]);
        if ($old === $tier) {
            q('DELETE FROM zs_web_tier_votes WHERE owner=UNHEX(?) AND server_id=? AND target=?', [$viewer['owner'], $sid, $target]);
            return t('tier_vote_removed');
        }
        // an opinion like a rating: the block of the ratings; changes count as the favourites' do (30 an hour)
        community_blocked($member, 'rate');
        community_limits($viewer['owner'], $network, 'fav');
        $now = time();
        q('INSERT INTO zs_web_tier_votes (owner, server_id, target, name, tier, created, updated) VALUES (UNHEX(?), ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE tier=VALUES(tier), name=VALUES(name), updated=VALUES(updated)',
            [$viewer['owner'], $sid, $target, mb_substr($name, 0, 120), $tier, $now, $now]);
        community_event($viewer['owner'], $network, 'fav');
        return t('tier_vote_saved', tier_name($tier));
    });
}

// The tile "Difficulty" of a climb map's page, one place instead of three: the difficulty in force and where it
// comes from, what the runs suggest, the players' votes (a bar each, the median, the count always) and the viewer's
// vote. Each level is a button of one form, the own level again takes the vote back; without the right to vote the
// buttons stay, disabled, with the reason under them. $back: the page the form returns to without scripts.
function tier_tile(int $sid, array $m, string $back = ''): string
{
    $map = (string) $m['map_name'];
    $set = (int) ($m['tier'] ?? 0);
    $used = max(0, min(6, (int) $m['tier_used']));
    $data = (int) ($m['tier_suggested'] ?? 0);
    $src = $set > 0 ? 'tier_src_admin' : ($data > 0 ? 'tier_src_runs' : 'tier_src_default');
    $html = '<div class="tile tier-tile" id="tier-vote"><div class="tl">' . h(t('difficulty')) . '</div>'
        . '<div class="tier-tile-now"><span class="tier t' . $used . '">' . h(tier_name($used)) . '</span><span class="tier-tile-src">' . h(t($src))
        . ($set > 0 && $data > 0 && $data !== $set ? ' · ' . h(t('tier_tile_runs', tier_name($data))) : '') . '</span></div>';
    if (!tier_votes_on($sid)) return $html . '</div>';
    $votes = tier_votes_of($sid, $map);
    $viewer = community_viewer();
    $mine = tier_own_vote($viewer, $sid, $map);
    $why = tier_vote_refusal($viewer, $sid, $map);
    $opts = '';
    foreach ($votes['counts'] as $tier => $n) {
        $share = $votes['n'] > 0 ? 100 * $n / $votes['n'] : 0;
        $label = tier_name($tier) . ': ' . fmt_num($n) . ' ' . tier_votes_word($n) . ($tier === $votes['median'] ? ', ' . t('tier_median') : '')
            . ($tier === $mine ? ', ' . t('tier_yours') : '');
        $opts .= '<button type="submit" name="tier" value="' . $tier . '" class="tier-opt t' . $tier . ($tier === $mine ? ' mine' : '')
            . ($tier === $votes['median'] ? ' median' : '') . '" aria-pressed="' . ($tier === $mine ? 'true' : 'false') . '" aria-label="' . h($label) . '">'
            . '<span class="tier-opt-top"><span class="tier-opt-name">' . h(tier_name($tier)) . '</span><span class="tier-opt-n">' . fmt_num($n) . '</span></span>'
            . '<svg class="tier-opt-bar" viewBox="0 0 100 6" preserveAspectRatio="none" aria-hidden="true"><rect class="bg" width="100" height="6" rx="3"/>'
            . ($share > 0 ? '<rect class="fg" width="' . number_format(max(4.0, $share), 1, '.', '') . '" height="6" rx="3"/>' : '') . '</svg>'
            . ($tier === $votes['median'] ? '<span class="tier-opt-mark">' . h(t('tier_median')) . '</span>' : '') . '</button>';
    }
    $sum = h($votes['n'] > 0 ? t('tier_poll_sum', fmt_num($votes['n']) . ' ' . tier_votes_word($votes['n']), tier_name($votes['median'])) : t('tier_poll_none'));
    $foot = $why === 'tier_vote_signin' ? $sum . ' <a href="' . h(player_signin_url()) . '">' . h(t('tier_vote_signin')) . '</a>'
        : $sum . ' ' . h($why !== '' ? t($why) : ($mine > 0 ? t('tier_poll_mine', tier_name($mine)) : t('tier_poll_ask')));
    // no code of a form while the buttons are disabled: it would start a session for every guest and robot
    return $html . '<form class="tier-poll" method="post" action="' . h(url(['s'=>$sid, 'p'=>'community'])) . '" data-tier-poll>' . ($why === '' ? csrf_field() : '')
        . '<input type="hidden" name="op" value="tier"><input type="hidden" name="map" value="' . h($map) . '"><input type="hidden" name="anchor" value="tier-vote">'
        . '<input type="hidden" name="back" value="' . h($back !== '' ? $back : community_here()) . '">'
        . '<fieldset class="tier-opts"' . ($why !== '' ? ' disabled' : '') . '><legend class="sr-only">' . h(t('tier_vote_legend', $map)) . '</legend>' . $opts . '</fieldset>'
        . '<p class="tier-poll-foot">' . $foot . '</p></form></div>';
}

// Who sends a decision of the game from the website (zs_climb_decisions.admin; the game writes "web:" before it):
// the admin's login, a moderator as mod:#<id of the member> (short ASCII that a new name does not change; the name
// is found when it is shown)
function decision_actor(): string
{
    if (is_admin()) return admin_name();
    $member = community_viewer()['member'] ?? null;
    if (!is_array($member) || ($member['role'] ?? '') !== 'moderator') throw new CommunityRefusal(403, t('mod_denied'));
    return 'mod:#' . (int) $member['id'];
}

// The maps of the list "Difficulty" of the moderation: at least tier_min_votes votes, a median other than the
// difficulty in force, not left by the moderation at this median (it comes back after TIER_REVIEW_AGAIN more votes
// or another median). Each: sid, target, name, counts, n, median, tier (the admin's), used, data; most votes first.
function tier_reviews(int $fs = 0): array
{
    static $memo = [];
    if (isset($memo[$fs])) return $memo[$fs];
    if (!tier_view_on()) return $memo[$fs] = [];
    $min = max(1, (int) community_set('tier_min_votes'));
    $sql = 'SELECT server_id, target, COUNT(*) n';
    for ($t = 1; $t <= 6; $t++) $sql .= ", SUM(tier=$t) c$t";
    // 7.7.0 (audit WWW-28): every map with enough votes is looked at, a part at a time in a fixed order (the 500 with
    // the most votes alone could all be decided, or on a server without the requests, and hide the rest); the servers
    // without the requests are left out before
    $sids = [];
    foreach (rows('SELECT DISTINCT server_id FROM zs_web_tier_votes' . ($fs ? ' WHERE server_id=?' : ''), $fs ? [$fs] : []) as $s) {
        if (coop_requests_on((int) $s['server_id'])) $sids[] = (int) $s['server_id'];
    }
    if (!$sids) return $memo[$fs] = [];
    $reviews = [];
    foreach (rows('SELECT server_id, target, median, votes FROM zs_web_tier_reviews' . ($fs ? ' WHERE server_id=?' : ''), $fs ? [$fs] : []) as $r) {
        $reviews[$r['server_id'] . '|' . $r['target']] = $r;
    }
    $out = [];
    $inSids = implode(',', $sids);
    for ($from = 0, $part = 500; $from < 200 * $part; $from += $part) {
        $groups = rows($sql . " FROM zs_web_tier_votes WHERE server_id IN ($inSids) GROUP BY server_id, target HAVING n>=? ORDER BY n DESC, server_id, target LIMIT ?, ?",
            [$min, $from, $part]);
        $bySid = [];
        foreach ($groups as $g) $bySid[(int) $g['server_id']][] = $g;
        foreach ($bySid as $sid => $list) {
            $targets = array_column($list, 'target');
            $marks = implode(',', array_fill(0, count($targets), '?'));
            $maps = [];
            foreach (rows("SELECT map_name, tier, tier_used, tier_suggested FROM zs_climb_maps WHERE server_id=? AND map_name IN ($marks)", array_merge([$sid], $targets)) as $m) {
                $maps[mb_strtolower((string) $m['map_name'], 'UTF-8')] = $m;
            }
            foreach ($list as $g) {
                $m = $maps[(string) $g['target']] ?? null;
                if ($m === null) continue;
                $counts = [];
                for ($t = 1; $t <= 6; $t++) $counts[$t] = (int) $g['c' . $t];
                $median = tier_median($counts);
                $n = (int) $g['n'];
                if ($median < 1 || $median === (int) $m['tier_used']) continue;
                $r = $reviews[$sid . '|' . $g['target']] ?? null;
                if ($r !== null && (int) $r['median'] === $median && $n < (int) $r['votes'] + TIER_REVIEW_AGAIN) continue;
                $out[] = ['sid'=>$sid, 'target'=>(string) $g['target'], 'name'=>(string) $m['map_name'], 'counts'=>$counts, 'n'=>$n, 'median'=>$median,
                    'tier'=>(int) $m['tier'], 'used'=>(int) $m['tier_used'], 'data'=>(int) $m['tier_suggested']];
            }
        }
        if (count($groups) < $part) break;
    }
    usort($out, static fn($a, $b) => $b['n'] <=> $a['n'] ?: strcmp($a['name'], $b['name']));
    return $memo[$fs] = $out;
}

// how many maps of that list wait for the viewer's decision (the badges of Moderation)
function tier_reviews_count(): int
{
    if (!tier_can_decide(0)) return 0;
    return count(array_filter(tier_reviews(), static fn($r) => tier_can_decide($r['tier'])));
}

// "Set" (the median goes to the game as Admin -> Maps sends a difficulty) or "Skip" a map of the list; Admin ->
// Maps sets the median with it too. The review keeps the median and the votes it was decided at. $shown (7.7.0, audit
// WWW-27): the median the page showed the deciding person (the form sends it); a median changed since is not decided,
// the page is drawn again with it (null: a page of before, which sent none)
function tier_review_decide(int $sid, string $map, bool $set, array $actor, ?int $shown = null): string
{
    if (!tier_votes_on($sid)) throw new CommunityRefusal(404, t('tier_vote_off'));
    $m = row('SELECT map_name, tier, tier_used FROM zs_climb_maps WHERE server_id=? AND map_name=?', [$sid, $map]);
    if ($m === null) throw new CommunityRefusal(404, t('fav_no_map'));
    if (!tier_can_decide((int) $m['tier'])) throw new CommunityRefusal(403, t('mod_denied'));
    $name = (string) $m['map_name'];
    $votes = tier_votes_of($sid, $name);
    if ($votes['median'] < 1) throw new CommunityRefusal(409, t('req_gone'));
    if ($shown !== null && $shown !== (int) $votes['median']) throw new CommunityRefusal(409, t('tier_rev_changed', tier_name((int) $votes['median'])));
    // a moderator decides only a map of the list, at the median it shows (an admin sets any difficulty, as Admin ->
    // Maps does)
    if ($actor[0] !== 'admin') {
        $target = mb_strtolower($name, 'UTF-8');
        $listed = array_filter(tier_reviews($sid), static fn(array $r): bool => $r['target'] === $target && (int) $r['median'] === (int) $votes['median']);
        if (!$listed) throw new CommunityRefusal(409, t('req_gone'));
    }
    $by = ($actor[0] === 'admin' ? 'admin:' : 'mod:') . (string) $actor[2];
    return community_atomic(static function () use ($sid, $name, $votes, $set, $by): string {
        $job = null;
        if ($set) {
            // one waiting decision about the difficulty of a map at a time
            if (val("SELECT 1 FROM zs_climb_decisions WHERE server_id=? AND run_id=0 AND action='tier' AND map_name=? AND applied_at IS NULL LIMIT 1", [$sid, $name])) {
                throw new CommunityRefusal(409, t('tier_rev_waiting'));
            }
            $job = climb_decision_add($sid, 'tier', $name, (string) $votes['median'], decision_actor());
        }
        q('INSERT INTO zs_web_tier_reviews (server_id, target, name, median, votes, state, decided_at, decided_by, job) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE name=VALUES(name), median=VALUES(median), votes=VALUES(votes), state=VALUES(state), decided_at=VALUES(decided_at),
            decided_by=VALUES(decided_by), job=VALUES(job)',
            [$sid, mb_strtolower($name, 'UTF-8'), mb_substr($name, 0, 120), $votes['median'], $votes['n'], $set ? 'set' : 'dismissed', time(), mb_substr($by, 0, 64), $job]);
        return t($set ? 'tier_rev_set_done' : 'tier_rev_skip_done', $name, tier_name($votes['median']));
    });
}

// A difficulty set from the votes (job: its decision): once the game answered, the map's voters hear of it; a
// refused decision takes the map back to the moderation's list (its review goes). Once per decision: the row that
// loses its job tells.
function tier_reviews_sync(int $sid): void
{
    foreach (rows('SELECT r.target, r.name, r.median, r.job, d.result FROM zs_web_tier_reviews r JOIN zs_climb_decisions d ON d.id=r.job
        WHERE r.server_id=? AND r.job IS NOT NULL AND d.applied_at IS NOT NULL LIMIT 50', [$sid]) as $r) {
        if (!str_starts_with((string) $r['result'], 'ok')) {
            q('DELETE FROM zs_web_tier_reviews WHERE server_id=? AND target=? AND job=?', [$sid, $r['target'], $r['job']]);
            continue;
        }
        // 7.7.0 (audit WWW-29): the row loses its job and the voters hear of it in one transaction: a stop or a failed
        // write between them leaves the job, and a later pass tells them all
        community_atomic(static function () use ($sid, $r): void {
            if (q('UPDATE zs_web_tier_reviews SET job=NULL WHERE server_id=? AND target=? AND job=?', [$sid, $r['target'], $r['job']])->rowCount() !== 1) return;
            $owners = array_column(rows('SELECT HEX(owner) AS h FROM zs_web_tier_votes WHERE server_id=? AND target=?', [$sid, $r['target']]), 'h');
            notify($owners, 'tier_set', $sid, (string) $r['name'], (string) (int) $r['median']);
        });
    }
}
