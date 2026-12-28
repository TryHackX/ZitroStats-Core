<?php
// The difficulty of climb maps from the players' votes: a vote, the tile of a map's page, the list "Difficulty" of the
// moderation and the decision that goes to the game (zs_web_tier_votes, zs_web_tier_reviews).
declare(strict_types=1);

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
    // every map with enough votes is looked at, a part at a time in a fixed order (the 500 with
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
// Maps sets the median with it too. The review keeps the median and the votes it was decided at. $shown:
// the median the page showed the deciding person (the form sends it); a median changed since is not decided,
// the page is drawn again with it (null: the form sent none)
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
        // the row loses its job and the voters hear of it in one transaction: a stop or a failed
        // write between them leaves the job, and a later pass tells them all
        community_atomic(static function () use ($sid, $r): void {
            if (q('UPDATE zs_web_tier_reviews SET job=NULL WHERE server_id=? AND target=? AND job=?', [$sid, $r['target'], $r['job']])->rowCount() !== 1) return;
            $owners = array_column(rows('SELECT HEX(owner) AS h FROM zs_web_tier_votes WHERE server_id=? AND target=?', [$sid, $r['target']]), 'h');
            notify($owners, 'tier_set', $sid, (string) $r['name'], (string) (int) $r['median']);
        });
    }
}
