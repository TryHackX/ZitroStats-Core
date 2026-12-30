<?php
// What the features of the community share. The kinds of ratings (a map, a run, a list of maps,
// a player) and which of them the game reads; whether the database has their tables and values yet
// (tools/community.sql: a site whose database was not upgraded works without them); the checks of a rating by its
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

// Has the database what the feature $what needs (tools/community.sql)?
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
            'marks' => enum_has('zs_web_requests', 'kind', 'normal'),
            // comments, messages, friends, blocks and reports (tools/community.sql); the last values of the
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

// A member's own switch (rate_me, follow_me of zs_web_members); $default without a row or the column.
function member_switch(string $ownerHex, string $column, bool $default): bool
{
    if (!in_array($column, ['rate_me', 'follow_me'], true) || !social_ready('members')) return $default;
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
