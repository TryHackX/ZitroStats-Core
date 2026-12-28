<?php
// The ratings tied to a member's account: giving one, the watch over a burst of them, what the moderation does to them.
// zs_web_ratings keeps exactly the counted ratings (the averages and the game read only that table);
// zs_web_member_ratings keeps every rating of a member with its state: counted, held or hidden.
declare(strict_types=1);

// The signed-in player's own rating of one subject on this server: ['score', 'state'] or null.
function community_own_rating(string $kind, string $target): ?array
{
    $viewer = community_viewer();
    if ($viewer === null) return null;
    return row('SELECT score, state FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=?',
        [$viewer['owner'], server_id(), $kind, $target]);
}

// Own ratings of many subjects (not hidden ones): [sid][target] => score.
function community_own_scores(string $kind, array $targetsByServer): array
{
    $viewer = community_viewer();
    if ($viewer === null || !$targetsByServer) return [];
    $pairs = $args = [];
    foreach ($targetsByServer as $sid => $targets) {
        foreach (array_unique($targets) as $t) {
            $pairs[] = '(?,?)';
            array_push($args, (int) $sid, (string) $t);
        }
    }
    if (!$pairs) return [];
    $out = [];
    foreach (array_chunk($pairs, 400, true) as $i => $chunk) {
        $slice = array_slice($args, $i * 800, count($chunk) * 2);
        foreach (rows("SELECT server_id, target, score FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND kind=? AND state<>'hidden'
            AND (server_id, target) IN (" . implode(',', $chunk) . ')', array_merge([$viewer['owner'], $kind], $slice)) as $r) {
            $out[(int) $r['server_id']][(string) $r['target']] = (int) $r['score'];
        }
    }
    return $out;
}

// Saves ($score 1..10) or removes ($score null) the signed-in player's rating. Its state: a hidden rating stays
// hidden, a held one stays held (its score may change, but only the moderation's decision removes the hold:
// withdrawn and given again it would count), an account on hold gets held ratings. A list's and a player's ratings
// (lib/social.php) stay out of zs_web_ratings, which the game reads and whose kind is only a map or a run.
function community_rate(string $kind, string $target, ?int $score, string $name, string $map): array
{
    $viewer = community_viewer();
    if ($viewer === null) throw new CommunityRefusal(401, t('stars_signin'));
    if (!in_array($kind, RATING_KINDS, true) || (!rating_shared($kind) && !social_ready('kinds'))) throw new CommunityRefusal(400, t('failed'));
    $s = community_settings();
    $sid = server_id();
    if ($score !== null && !rating_kind_open($kind, $sid)) throw new CommunityRefusal(403, t('rate_disabled'));
    $voter = rating_account_hash($viewer['identity'], $sid, $kind, $target);
    $network = community_network();
    return community_atomic(static function () use ($viewer, $s, $sid, $kind, $target, $score, $name, $map, $voter, $network) {
        $now = time();
        $m = community_lock_member($viewer);
        $key = [$viewer['owner'], $sid, $kind, $target];
        $cur = row('SELECT score, state, created, updated, event_at FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=? FOR UPDATE', $key);
        if ($cur !== null && $cur['state'] === 'hidden') throw new CommunityRefusal(422, t('rate_hidden'));
        if ($score === null) {
            if ($cur !== null && $cur['state'] === 'held') throw new CommunityRefusal(422, t('rate_held_keep'));
            q('DELETE FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=?', $key);
            if (rating_shared($kind)) q('DELETE FROM zs_web_ratings WHERE server_id=? AND kind=? AND target=? AND voter=UNHEX(?)', [$sid, $kind, $target, $voter]);
            if ($kind === 'list') lists_rescore([(int) $target]);
            if ($cur !== null) rating_untell($viewer['owner'], $sid, $kind, $target, (int) $cur['created']);
            return ['state'=>null, 'message'=>t('stars_removed'), 'notice'=>null];
        }
        if ($cur !== null && (int) $cur['score'] === $score) {
            return ['state'=>$cur['state'], 'message'=>t($cur['state'] === 'held' ? 'rate_held' : 'stars_saved'), 'notice'=>null];
        }
        community_blocked($m, 'rate');
        rating_kind_check($viewer, $kind, $sid, $target, $map);
        // one correction within a minute of a counted change is not a new action; the minute runs from that
        // change (event_at), so corrections do not stretch it, and the next one counts again
        $quick = $cur !== null && (int) $cur['updated'] === (int) $cur['event_at'] && $now - (int) $cur['event_at'] < 60;
        if (!$quick) community_limits($viewer['owner'], $network, 'rate');
        $state = ($cur !== null && $cur['state'] === 'held') || (int) $m['hold_until'] > $now ? 'held' : 'counted';
        if ($cur === null) {
            q('INSERT INTO zs_web_member_ratings (owner, server_id, kind, target, voter, score, state, name, map, created, updated, event_at)
                VALUES (UNHEX(?), ?, ?, ?, UNHEX(?), ?, ?, ?, ?, ?, ?, ?)',
                [$viewer['owner'], $sid, $kind, $target, $voter, $score, $state, mb_substr($name, 0, 200), mb_substr($map, 0, 120), $now, $now, $now]);
        } else {
            // a quick correction keeps event_at below updated: the next change within the minute is counted
            $eventAt = $quick ? min((int) $cur['event_at'], $now - 1) : $now;
            q('UPDATE zs_web_member_ratings SET score=?, state=?, name=?, map=?, updated=?, event_at=? WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=?',
                array_merge([$score, $state, mb_substr($name, 0, 200), mb_substr($map, 0, 120), $now, $eventAt], $key));
        }
        if (!rating_shared($kind)) {
            // a list's or a player's: its average is counted from zs_web_member_ratings itself
        } elseif ($state === 'counted') {
            q('INSERT INTO zs_web_ratings (server_id, kind, target, voter, score) VALUES (?, ?, ?, UNHEX(?), ?)
                ON DUPLICATE KEY UPDATE score=VALUES(score)', [$sid, $kind, $target, $voter, $score]);
        } else {
            q('DELETE FROM zs_web_ratings WHERE server_id=? AND kind=? AND target=? AND voter=UNHEX(?)', [$sid, $kind, $target, $voter]);
        }
        if (!$quick) community_event($viewer['owner'], $network, 'rate');
        $burst = $state === 'counted' && $s['detect'] && community_detect($m, $now, $kind);
        if ($burst) $state = 'held';
        // a burst holds the member's other lists' ratings too: then every list is counted again
        if ($kind === 'list') lists_rescore($burst ? null : [(int) $target]);
        // a first rating that counts tells the owners of what it rates, never who rated (lib/notify_events.php)
        if ($cur === null && $state === 'counted') {
            rating_tell($viewer['owner'], $sid, $kind, $target, $score, $kind === 'run' ? $map : $name);
        }
        return ['state'=>$state, 'message'=>t($state === 'held' ? 'rate_held' : 'stars_saved'), 'notice'=>community_take_notice($m)];
    });
}

// Inside the rating's transaction: do the account's latest ratings look automated? One row per rated subject
// (its latest score), in a short and a long window. Ratings a moderator already looked at (changed before
// reviewed_at) are not counted again. True when the ratings were held. The ratings of maps and runs are
// looked at together, a list's and a player's each apart: a burst of one kind holds only that kind.
function community_detect(array $m, int $now, string $kind = 'map'): bool
{
    $s = community_settings();
    $owner = (string) $m['owner_hex'];
    $kinds = rating_shared($kind) ? ['map', 'run'] : [$kind];
    $in = implode(',', array_fill(0, count($kinds), '?'));
    $reviewed = (int) ($m['reviewed_at'] ?? 0);
    $hit = null;
    foreach ([[$s['detect_short_min'] * 60, $s['detect_short_count']], [$s['detect_long_hours'] * 3600, $s['detect_long_count']]] as [$span, $least]) {
        $since = max($now - $span, $reviewed);
        $groups = rows("SELECT score, COUNT(*) AS n FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND kind IN ($in) AND updated>? AND state<>'hidden'
            GROUP BY score ORDER BY n DESC, score", array_merge([$owner], $kinds, [$since]));
        $total = array_sum(array_map(static fn($g) => (int) $g['n'], $groups));
        if ($groups && $total >= $least && (int) $groups[0]['n'] * 100 >= $s['detect_share'] * $total) {
            $hit = [$span, $since, $total, (int) $groups[0]['score'], (int) $groups[0]['n']];
            break;
        }
    }
    if ($hit === null) return false;
    [$span, $since, $total, $score, $same] = $hit;
    $hold = $s['detect_action'] === 'hold';
    // flagged in this window already (the flag-only mode): no second entry for the same burst
    if (!$hold && (int) $m['flagged_at'] > $since) return false;
    if ($hold) {
        q('UPDATE zs_web_members SET flagged_at=?, hold_until=GREATEST(hold_until, ?) WHERE id=?', [$now, $now + $s['hold_hours'] * 3600, (int) $m['id']]);
        if (rating_shared($kind)) {
            q("DELETE r FROM zs_web_ratings r JOIN zs_web_member_ratings m ON m.server_id=r.server_id AND m.kind=r.kind AND m.target=r.target
                AND m.voter=r.voter WHERE m.owner=UNHEX(?) AND m.kind IN ('map','run') AND m.state='counted' AND m.updated>?", [$owner, $since]);
        }
        $held = q("UPDATE zs_web_member_ratings SET state='held' WHERE owner=UNHEX(?) AND kind IN ($in) AND state='counted' AND updated>?",
            array_merge([$owner], $kinds, [$since]))->rowCount();
    } else {
        q('UPDATE zs_web_members SET flagged_at=? WHERE id=?', [$now, (int) $m['id']]);
        $held = 0;
    }
    community_log(['system', null, ''], $hold ? 'auto_hold' : 'auto_flag', $m, 0, '', '',
        sprintf('%d/%d %s %s (%s)%s', $same, $total, t('detect_same'), rating_value($score / 2), community_wait($span),
            $hold ? '; ' . t('detect_held', $held, $s['hold_hours']) : ''));
    return $hold;
}

// May the actor touch this account? Moderators never act on themselves or on other moderators.
function community_may_moderate(array $actor, array $subject): void
{
    if ($actor[0] !== 'mod') return;
    if (hash_equals(strtolower((string) $actor[1]), strtolower((string) $subject['owner_hex']))) throw new CommunityRefusal(403, t('mod_not_self'));
    if ($subject['role'] === 'moderator') throw new CommunityRefusal(403, t('mod_not_peer'));
}

// One rating from one state to another, keeping zs_web_ratings equal to the counted ones. A hidden rating
// remembers who hid it: what an admin hid, a moderator does not restore.
function community_rating_state(array $subject, int $sid, string $kind, string $target, array $from, string $to, array $actor): bool
{
    $key = [(string) $subject['owner_hex'], $sid, $kind, $target];
    $r = row('SELECT HEX(voter) AS voter, score, state, hidden_by, name, map FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=? FOR UPDATE', $key);
    if ($r === null || !in_array($r['state'], $from, true)) return false;
    if ($r['state'] === 'hidden' && $r['hidden_by'] === 'admin' && $actor[0] !== 'admin') throw new CommunityRefusal(403, t('mod_admin_hidden'));
    $by = $to === 'hidden' ? $actor[0] : null;
    if (q('UPDATE zs_web_member_ratings SET state=?, hidden_by=? WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=? AND state=?',
        array_merge([$to, $by], $key, [$r['state']]))->rowCount() !== 1) return false;
    if (!rating_shared($kind)) {
        // a list's or a player's rating has no row in zs_web_ratings; a list's score is counted again
        if ($kind === 'list') lists_rescore([(int) $target]);
    } elseif ($to === 'counted') {
        q('INSERT INTO zs_web_ratings (server_id, kind, target, voter, score) VALUES (?, ?, ?, UNHEX(?), ?) ON DUPLICATE KEY UPDATE score=VALUES(score)',
            [$sid, $kind, $target, $r['voter'], (int) $r['score']]);
    } else {
        q('DELETE FROM zs_web_ratings WHERE server_id=? AND kind=? AND target=? AND voter=UNHEX(?)', [$sid, $kind, $target, $r['voter']]);
    }
    // a held rating the moderation approves counts for the first time: its subject's owners hear of it now
    if ($r['state'] === 'held' && $to === 'counted') {
        ratings_tell_approved((string) $subject['owner_hex'], [['server_id'=>$sid, 'kind'=>$kind, 'target'=>$target, 'score'=>$r['score'], 'name'=>$r['name'], 'map'=>$r['map']]]);
    }
    return true;
}

// The account's ratings at once: hide (counted and held, optionally only the recent ones) or approve the held ones.
function community_bulk(array $subject, string $op, array $actor, int $since = 0): int
{
    $owner = (string) $subject['owner_hex'];
    $recent = $since > 0 ? ' AND m.updated>?' : '';
    $args = $since > 0 ? [$owner, $since] : [$owner];
    // only a map's and a run's ratings are in zs_web_ratings; the lists' scores are counted again after
    if ($op === 'hide') {
        q("DELETE r FROM zs_web_ratings r JOIN zs_web_member_ratings m ON m.server_id=r.server_id AND m.kind=r.kind AND m.target=r.target
            AND m.voter=r.voter WHERE m.owner=UNHEX(?) AND m.kind IN ('map','run') AND m.state='counted'$recent", $args);
        $n = q("UPDATE zs_web_member_ratings m SET m.state='hidden', m.hidden_by=? WHERE m.owner=UNHEX(?) AND m.state IN ('counted','held')$recent",
            array_merge([$actor[0]], $args))->rowCount();
        lists_rescore();
        return $n;
    }
    if ($op === 'approve') {
        // the ratings that count now for the first time, told to their subjects' owners (lib/notify_events.php)
        $held = rows("SELECT server_id, kind, target, score, name, map FROM zs_web_member_ratings
            WHERE owner=UNHEX(?) AND state='held' ORDER BY updated DESC LIMIT 200", [$owner]);
        q("INSERT INTO zs_web_ratings (server_id, kind, target, voter, score) SELECT m.server_id, m.kind, m.target, m.voter, m.score
            FROM zs_web_member_ratings m WHERE m.owner=UNHEX(?) AND m.kind IN ('map','run') AND m.state='held' ON DUPLICATE KEY UPDATE score=VALUES(score)", [$owner]);
        $n = q("UPDATE zs_web_member_ratings SET state='counted' WHERE owner=UNHEX(?) AND state='held'", [$owner])->rowCount();
        lists_rescore();
        if ($held) ratings_tell_approved($owner, $held);
        return $n;
    }
    throw new InvalidArgumentException('bulk ' . $op);
}

// A moderator looked at the account: the burst detection starts counting anew (community_detect).
function community_reviewed(array $subject): void
{
    q('UPDATE zs_web_members SET reviewed_at=? WHERE id=?', [time(), (int) $subject['id']]);
}
