<?php
declare(strict_types=1);

// 7.6.0: comments under maps and runs, as on Reddit: replies under replies (to the depth the admin allows), votes,
// mentions and their notifications, editing and deleting in a window of time, the moderation. The words are kept as
// written and drawn when read (lib/richtext.php). A page of comments is read in three steps: the roots of the page,
// the outline of their threads (ids, parents, states and authors from KEY by_root), then the words of the comments
// shown. A comment its author deleted loses its words; one the moderation removed keeps them for a restore. Either
// shows as a tombstone only while a reply under it is shown.

const CMT_CHILDREN = 5;
const CMT_OUTLINE_MAX = 3000;     // the replies of one thread its outline holds (each thread of a page its own share)
const CMT_OUTLINE_PAGE = 30000;   // and of all the threads of a page together
const CMT_THREAD_MAX = 500;
const CMT_THREAD_NOTIFY = 50;
const CMT_BITS = ['reply' => 1, 'mention' => 2, 'mine' => 4, 'thread' => 8];
const CMT_SORTS = ['best', 'new', 'old'];

function comments_on(string $kind): bool
{
    return talk_ready() && (bool) community_set($kind === 'run' ? 'cmt_runs' : 'cmt_maps');
}

function comments_readable(): bool
{
    return (bool) community_set('cmt_guests_read') || community_viewer() !== null;
}

// Admins moderate comments always, moderators while the admin lets them
function comments_moderator(): bool
{
    if (!talk_ready()) return false;
    $role = community_role();
    return $role === 'admin' || ($role === 'moderator' && (bool) community_set('cmt_mod'));
}

// 7.15.1: the comments with links to other sites wait for a look of the moderation (they show at once). The state is
// kept whatever the setting (tools/community.sql link_check); the setting decides whether the moderation is asked.
function comments_links_on(): bool
{
    return (bool) community_set('cmt_link_check') && has_column('zs_web_comments', 'link_check');
}

// The link_check of a text: 0 no link off the site, 2 seen (written or changed by the moderation, or an author's edit
// that adds no address to what the moderation saw), else 1
function comments_link_state(string $body, string $format, bool $seen, string $oldBody = '', string $oldFormat = '', int $old = 0): int
{
    $urls = rt_external_urls($body, $format);
    if (!$urls) return 0;
    if ($seen || ($old === 2 && !array_diff($urls, rt_external_urls($oldBody, $oldFormat)))) return 2;
    return 1;
}

// The comments the moderation looks after, as a condition: those of every server of the website, or of server $only. A
// server taken out of the configuration has no page its comments could stand on.
function comments_servers_sql(int $only = 0): string
{
    return 'server_id IN (' . ($only ?: implode(',', array_map('intval', array_keys(registered_servers())))) . ')';
}

// May the moderation act on the comments of member $authorId? A moderator never on its own ones nor on another
// moderator's (an admin does that)
function comments_mod_over(int $authorId, array $ctx): bool
{
    if (!$ctx['mod']) return false;
    if (is_admin()) return true;
    if ($authorId === $ctx['me']) return false;
    return (people_cards([$authorId])[$authorId]['role'] ?? '') !== 'moderator';
}

// May the signed-in moderation bring comment $c back? What an admin removed, only an admin restores
function comments_can_restore(array $c): bool
{
    return $c['state'] === 'deleted' && ($c['deleted_by'] === 'mod' || ($c['deleted_by'] === 'admin' && is_admin()));
}

// What the reader is: its member id (0 before its first action), the moderation, who it blocks and who blocks it (one
// query each, not one a comment)
function comments_ctx(?array $member = null): array
{
    static $memo = null;
    if ($member === null && $memo !== null) return $memo;
    $m = $member ?? people_me();
    $me = (int) ($m['id'] ?? 0);
    $ctx = ['me'=>$me, 'member'=>$m, 'mod'=>comments_moderator(), 'signed'=>community_viewer() !== null,
        'blocked'=>$me > 0 ? array_flip(people_block_ids($me)) : [], 'blockers'=>$me > 0 ? array_flip(people_blocker_ids($me)) : [],
        'muted'=>$m !== null && (int) ($m['comment_until'] ?? 0) > time()];
    if ($member === null) $memo = $ctx;
    return $ctx;
}

// ---------------- places ----------------

function comments_place_map(int $sid, string $map): array
{
    return ['kind'=>'map', 'sid'=>$sid, 'target'=>mb_strtolower($map, 'UTF-8'), 'name'=>$map, 'url'=>['s'=>$sid, 'p'=>'map', 'map'=>$map]];
}

function comments_place_run(int $sid, array $r): array
{
    return ['kind'=>'run', 'sid'=>$sid, 'target'=>$r['run_id'] . '@' . $r['run_date'], 'name'=>'#' . (int) $r['run_id'], 'map'=>(string) $r['map_name'],
        'run'=>(int) $r['run_id'], 'pid'=>(int) $r['account_id'], 'url'=>['s'=>$sid, 'p'=>'run', 'run'=>(int) $r['run_id']]];
}

// The place a form or a link names, checked: a map this server knows, a run that is there
function comments_place_from(string $kind, string $target): ?array
{
    $sid = server_id();
    if ($kind === 'map') {
        $name = community_map_name($sid, $target);
        return $name === null ? null : comments_place_map($sid, $name);
    }
    if ($kind === 'run' && climb_ready() && preg_match('/^([1-9][0-9]{0,9})@(.{1,40})$/D', $target, $m)) {
        $r = row('SELECT run_id, run_date, map_name, account_id FROM zs_climb_runs WHERE server_id=? AND run_id=?', [$sid, (int) $m[1]]);
        return $r !== null && $r['run_id'] . '@' . $r['run_date'] === $target ? comments_place_run($sid, $r) : null;
    }
    return null;
}

// The place of a stored comment
function comments_place_of(array $c): ?array
{
    $kind = (string) $c['kind'];
    $sid = (int) $c['server_id'];
    if (!isset(registered_servers()[$sid])) return null;
    if ($kind === 'map') {
        $name = (string) (registered_map_names($sid, [(string) $c['target']])[(string) $c['target']] ?? $c['target']);
        return comments_place_map($sid, $name);
    }
    if (!climb_ready() || !preg_match('/^([1-9][0-9]{0,9})@/', (string) $c['target'], $m)) return null;
    $r = row('SELECT run_id, run_date, map_name, account_id FROM zs_climb_runs WHERE server_id=? AND run_id=?', [$sid, (int) $m[1]]);
    return $r !== null && $r['run_id'] . '@' . $r['run_date'] === (string) $c['target'] ? comments_place_run($sid, $r) : null;
}

function comments_place_url(array $place, array $more = [], string $anchor = 'comments'): string
{
    return url($place['url'] + $more) . ($anchor !== '' ? '#' . $anchor : '');
}

// The key of a notification's place: map:<name> or run:<id>@<date>
function comments_notify_target(array $place): string
{
    return $place['kind'] === 'map' ? 'map:' . $place['name'] : 'run:' . $place['target'];
}

// ---------------- reading ----------------

function comments_count(array $place): int
{
    return (int) val("SELECT COUNT(*) FROM zs_web_comments WHERE server_id=? AND kind=? AND target=? AND state='visible'",
        [$place['sid'], $place['kind'], $place['target']]);
}

// The roots of a page in the order asked for: [ids, is there more]. The reader sees the visible ones, its own waiting
// ones (the moderation all of them, and the removed ones) and the deleted ones with a reply shown under them.
// $after: the last thread the page shows (the button "more"): the next ones by the order of the list from it, so no
// thread comes twice and none is passed over, also on a page entered further on (cp)
function comments_roots(array $place, string $sort, int $offset, int $limit, array $exclude, array $ctx, int $after = 0): array
{
    $order = ['best'=>'c.score DESC, c.id DESC', 'new'=>'c.id DESC', 'old'=>'c.id ASC'][$sort] ?? 'c.score DESC, c.id DESC';
    $args = [$place['sid'], $place['kind'], $place['target']];
    $seen = "c.state='visible' OR (c.state='deleted' AND EXISTS (SELECT 1 FROM zs_web_comments d WHERE d.root_id=c.id AND d.state='visible'))";
    if ($ctx['mod']) {
        $seen .= " OR c.state='pending' OR (c.state='deleted' AND c.deleted_by IN ('mod','admin'))";
    } elseif ($ctx['me'] > 0) {
        $seen .= " OR (c.state='pending' AND c.author_id=?)";
        $args[] = $ctx['me'];
    }
    $skip = $exclude ? ' AND c.id NOT IN (' . implode(',', array_map('intval', array_slice($exclude, 0, 500))) . ')' : '';
    $from = [];
    if ($after > 0) {
        $score = $sort === 'old' || $sort === 'new' ? null : val('SELECT score FROM zs_web_comments WHERE id=?', [$after]);
        if ($sort === 'old') {
            $skip = ' AND c.id > ?';
            $from = [$after];
        } elseif ($sort === 'new') {
            $skip = ' AND c.id < ?';
            $from = [$after];
        } elseif ($score !== null) {
            $skip = ' AND (c.score < ? OR (c.score = ? AND c.id < ?))';
            $from = [(int) $score, (int) $score, $after];
        }
        if ($from) $offset = 0;
    }
    $ids = array_map('intval', array_column(rows("SELECT c.id FROM zs_web_comments c WHERE c.server_id=? AND c.kind=? AND c.target=? AND c.root_id IS NULL
        AND ($seen)$skip ORDER BY $order LIMIT ? OFFSET ?", array_merge($args, $from, [$limit + 1, $offset])), 'id'));
    return [array_slice($ids, 0, $limit), count($ids) > $limit];
}

// The outline of threads: [id => [id, parent, root, state, by (deleted_by), author, kids]], the children in their
// order (oldest first), only the ones the reader is shown
function comments_outline(array $roots, array $ctx): array
{
    if (!$roots) return [];
    $roots = array_values(array_unique(array_map('intval', $roots)));
    $cols = 'id, parent_id, root_id, state, deleted_by, author_id';
    // each thread its own share: a busy one does not hide the replies of the others (a thread opened alone has more)
    $share = min(CMT_OUTLINE_MAX, max(300, intdiv(CMT_OUTLINE_PAGE, count($roots))));
    $sql = "SELECT $cols FROM zs_web_comments WHERE id IN (" . implode(',', $roots) . ')';
    foreach ($roots as $root) $sql .= " UNION ALL (SELECT $cols FROM zs_web_comments WHERE root_id=$root ORDER BY id LIMIT $share)";
    $rows = rows($sql);
    $nodes = [];
    foreach ($rows as $r) {
        $nodes[(int) $r['id']] = ['id'=>(int) $r['id'], 'parent'=>(int) $r['parent_id'], 'root'=>(int) $r['root_id'], 'state'=>(string) $r['state'],
            'by'=>(string) ($r['deleted_by'] ?? ''), 'author'=>(int) $r['author_id'], 'kids'=>[]];
    }
    ksort($nodes);
    foreach ($nodes as $id => $n) {
        if ($n['parent'] > 0 && isset($nodes[$n['parent']])) $nodes[$n['parent']]['kids'][] = $id;
    }
    // shown: visible; waiting to its author and the moderation; removed by the moderation to the moderation; any
    // deleted one while something under it is shown (children before parents: ids grow down a thread)
    $shown = [];
    foreach (array_reverse(array_keys($nodes)) as $id) {
        $n = $nodes[$id];
        $kidShown = false;
        foreach ($n['kids'] as $k) {
            if (isset($shown[$k])) {
                $kidShown = true;
                break;
            }
        }
        if ($n['state'] === 'visible' || $kidShown || ($n['state'] === 'pending' && ($ctx['mod'] || ($ctx['me'] > 0 && $n['author'] === $ctx['me'])))
            || ($n['state'] === 'deleted' && $ctx['mod'] && in_array($n['by'], ['mod', 'admin'], true))) {
            $shown[$id] = true;
        }
    }
    $out = [];
    foreach ($nodes as $id => $n) {
        if (!isset($shown[$id])) continue;
        $n['kids'] = array_values(array_filter($n['kids'], static fn(int $k): bool => isset($shown[$k])));
        $out[$id] = $n;
    }
    return $out;
}

// The ids drawn under $id: its first $per children, each with theirs (all of them for a linked thread)
function comments_pick(array $tree, int $id, int $per, array &$picked): void
{
    $picked[$id] = true;
    foreach (array_slice($tree[$id]['kids'] ?? [], 0, $per) as $k) comments_pick($tree, $k, $per, $picked);
}

// The rows of the comments drawn, the reader's votes on them, the names of their authors and of their mentions
function comments_load(array $ids, array $ctx): array
{
    if (!$ids) return [[], []];
    $in = implode(',', array_map('intval', $ids));
    $rows = [];
    foreach (rows("SELECT * FROM zs_web_comments WHERE id IN ($in)") as $r) $rows[(int) $r['id']] = $r;
    $votes = [];
    if ($ctx['me'] > 0) {
        foreach (rows("SELECT comment_id, vote FROM zs_web_comment_votes WHERE member_id=? AND comment_id IN ($in)", [$ctx['me']]) as $v) $votes[(int) $v['comment_id']] = (int) $v['vote'];
    }
    people_cards(array_column($rows, 'author_id'));
    rt_prefetch(array_column($rows, 'body'));
    return [$rows, $votes];
}

// ---------------- drawing ----------------

// The comments section of a place (a map page, a run page)
function comments_section(array $place): string
{
    if (!comments_on($place['kind'])) return '';
    $ctx = comments_ctx();
    $total = comments_count($place);
    $head = '<h2 id="comments-title">' . site_icon('comments') . h(t('cmt_title')) . ($total > 0 ? '<span class="tab-count">' . fmt_num($total) . '</span>' : '') . '</h2>';
    $data = ' data-cmt-kind="' . h($place['kind']) . '" data-cmt-target="' . h($place['target']) . '" data-cmt-sid="' . (int) $place['sid'] . '"';
    if (!comments_readable()) {
        return '<section class="card cmt-section" id="comments" aria-labelledby="comments-title"' . $data . '>' . $head
            . '<p class="cmt-signin">' . site_icon('signin') . '<a href="' . h(player_signin_url()) . '">' . h(t('cmt_signin_read')) . '</a></p></section>';
    }
    $sort = get_str('csort', 4);
    if (!in_array($sort, CMT_SORTS, true)) $sort = (string) community_set('cmt_sort');
    $per = (int) community_set('cmt_per_page');
    $focus = get_int('c');
    $out = '<section class="card cmt-section" id="comments" aria-labelledby="comments-title"' . $data . ' data-cmt-sort="' . $sort . '">';
    $out .= '<div class="cmt-top">' . $head;
    if ($total > 1 && $focus <= 0) {
        $out .= '<nav class="chips cmt-sorts" aria-label="' . h(t('cmt_sort')) . '">';
        foreach (CMT_SORTS as $s) {
            $out .= '<a class="chip' . ($s === $sort ? ' on' : '') . '"' . ($s === $sort ? ' aria-current="true"' : '') . ' href="'
                . h(comments_place_url($place, comments_keep_query(['csort'=>$s === (string) community_set('cmt_sort') ? null : $s, 'cp'=>null]))) . '">'
                . h(t('opt_cmt_sort_' . $s)) . '</a>';
        }
        $out .= '</nav>';
    }
    $out .= '</div>';
    $out .= comments_form_root($place, $ctx);
    if ($focus > 0) {
        $out .= comments_focus_html($place, $focus, $ctx);
    } else {
        $page = max(1, get_int('cp'));
        [$roots, $more] = comments_roots($place, $sort, ($page - 1) * $per, $per, [], $ctx);
        $out .= '<div class="cmt-list" data-cmt-list>' . comments_roots_html($place, $roots, $ctx) . '</div>';
        if (!$roots && $page === 1) $out .= '<p class="cmt-empty">' . site_icon('comment') . h(t('cmt_none')) . '</p>';
        if ($more || $page > 1) {
            $out .= '<div class="cmt-pages">';
            if ($page > 1) $out .= '<a class="btn small" href="' . h(comments_place_url($place, comments_keep_query(['cp'=>$page > 2 ? $page - 1 : null]))) . '">'
                . site_icon('prev') . h(t('cmt_newer_page')) . '</a>';
            if ($more) $out .= '<a class="btn small" data-cmt-more-roots href="' . h(comments_place_url($place, comments_keep_query(['cp'=>$page + 1]))) . '">'
                . site_icon('more') . h(t('cmt_more_roots')) . '</a>';
            $out .= '</div>';
        }
    }
    return $out . '</section>';
}

// The query of this page with some parameters changed (null drops one); the forms of a comment never stay in it
function comments_keep_query(array $change): array
{
    $keep = [];
    foreach (['csort', 'cp'] as $k) {
        $v = get_str($k, 8);
        if ($v !== '') $keep[$k] = $v;
    }
    foreach ($change as $k => $v) {
        if ($v === null) unset($keep[$k]);
        else $keep[$k] = $v;
    }
    return $keep;
}

// Roots with their threads (the first replies of every comment)
function comments_roots_html(array $place, array $roots, array $ctx, int $per = CMT_CHILDREN, int $focus = 0): string
{
    if (!$roots) return '';
    $tree = comments_outline($roots, $ctx);
    $picked = [];
    foreach ($roots as $r) {
        if (isset($tree[$r])) comments_pick($tree, $r, $per, $picked);
    }
    [$rows, $votes] = comments_load(array_keys($picked), $ctx);
    $out = '';
    foreach ($roots as $r) {
        if (isset($tree[$r], $rows[$r])) $out .= comments_node($place, $tree, $rows, $votes, $r, $ctx, $per, $picked, $focus);
    }
    return $out;
}

// A linked comment: its whole thread unfolded, the comment marked
function comments_focus_html(array $place, int $focus, array $ctx): string
{
    $c = row('SELECT id, root_id, server_id, kind, target FROM zs_web_comments WHERE id=?', [$focus]);
    $all = '<p class="cmt-focus-bar">' . site_icon('comments') . '<a href="' . h(comments_place_url($place, comments_keep_query([]))) . '">'
        . h(t('cmt_show_all')) . '</a></p>';
    if ($c === null || (int) $c['server_id'] !== $place['sid'] || $c['kind'] !== $place['kind'] || (string) $c['target'] !== $place['target']) {
        return $all . '<p class="cmt-empty">' . h(t('cmt_gone')) . '</p>';
    }
    $root = (int) ($c['root_id'] ?? 0) ?: (int) $c['id'];
    $html = comments_roots_html($place, [$root], $ctx, CMT_THREAD_MAX, $focus);
    return $all . ($html !== '' ? '<div class="cmt-list" data-cmt-list>' . $html . '</div>' : '<p class="cmt-empty">' . h(t('cmt_gone')) . '</p>');
}

// One comment with what is drawn under it
function comments_node(array $place, array $tree, array $rows, array $votes, int $id, array $ctx, int $per, array $picked, int $focus = 0): string
{
    $n = $tree[$id];
    $c = $rows[$id];
    $kids = '';
    $shownKids = 0;
    foreach ($n['kids'] as $k) {
        if (!isset($picked[$k], $rows[$k])) continue;
        $kids .= comments_node($place, $tree, $rows, $votes, $k, $ctx, $per, $picked, $focus);
        $shownKids++;
    }
    $rest = count($n['kids']) - $shownKids;
    if ($rest > 0) {
        $last = 0;
        foreach ($n['kids'] as $k) {
            if (isset($picked[$k])) $last = $k;
        }
        $kids .= '<a class="cmt-more" data-cmt-more="' . $id . '" data-cmt-after="' . $last . '" href="' . h(comments_place_url($place, comments_keep_query(['c'=>$id]), 'c' . $id))
            . '">' . site_icon('expand') . h(t('cmt_more_replies', $rest)) . '</a>';
    }
    return comments_article($place, $c, $votes[$id] ?? 0, $ctx, $kids, count($n['kids']), $focus === $id);
}

// The HTML of one comment; $kids: what is drawn under it, $replies: how many replies it has (for the fold)
function comments_article(array $place, array $c, int $myVote, array $ctx, string $kids = '', int $replies = 0, bool $focus = false): string
{
    $id = (int) $c['id'];
    $authorId = (int) $c['author_id'];
    $state = (string) $c['state'];
    $mine = $ctx['me'] > 0 && $authorId === $ctx['me'];
    $byMod = $state === 'deleted' && in_array((string) $c['deleted_by'], ['mod', 'admin'], true);
    $classes = 'cmt' . ($state !== 'visible' ? ' cmt-' . $state : '') . ($focus ? ' cmt-focus' : '') . ($mine ? ' cmt-mine' : '');
    $out = '<article class="' . $classes . '" id="c' . $id . '" data-cmt="' . $id . '" data-depth="' . (int) $c['depth'] . '"' . ($focus ? ' aria-current="true"' : '') . '>';
    $out .= '<div class="cmt-rail">' . ($replies > 0 ? '<button type="button" class="cmt-fold" data-n="' . $replies . '" aria-expanded="true" aria-controls="ck' . $id . '" aria-label="'
        . h(t('cmt_fold', $replies)) . '" data-tip="' . h(t('cmt_fold', $replies)) . '" hidden></button>' : '') . '</div>';
    $out .= '<div class="cmt-main">';
    if ($state === 'deleted' && !($byMod && $ctx['mod'])) {
        $out .= '<div class="cmt-head cmt-tomb">' . site_icon('delete') . '<span>' . h(t($byMod ? 'cmt_removed_mod' : 'cmt_removed_author')) . '</span></div>';
    } else {
        $card = people_card($authorId);
        $out .= '<header class="cmt-head">' . people_name_html($card) . (($card['role'] ?? '') === 'moderator' ? '<span class="badge info cmt-role">' . h(t('cmt_mod_badge')) . '</span>' : '')
            . '<span class="cmt-dot" aria-hidden="true">·</span><a class="cmt-when" href="' . h(comments_place_url($place, ['c'=>$id], 'c' . $id)) . '">' . soc_time((int) $c['created']) . '</a>';
        if ((int) $c['edited'] > 0) {
            $out .= '<span class="cmt-edited" title="' . h(community_date((int) $c['edited'])) . '">' . h(t(in_array($c['edited_by'], ['mod', 'admin'], true) ? 'cmt_edited_mod' : 'cmt_edited')) . '</span>';
        }
        if ($state === 'pending') $out .= '<span class="badge warn">' . h(t('cmt_pending')) . '</span>';
        if ($byMod) $out .= '<span class="badge bad">' . h(t('cmt_removed_mod')) . '</span>' . ((string) $c['delete_reason'] !== '' ? '<span class="cmt-why">' . h(t('blocked_reason', (string) $c['delete_reason'])) . '</span>' : '');
        $out .= '</header>';
        $body = rt_render((string) $c['body'], (string) $c['format'], (bool) $c['plain_links']);
        if (isset($ctx['blocked'][$authorId])) {
            $out .= '<details class="cmt-blocked"><summary>' . site_icon('block') . h(t('cmt_hidden_blocked')) . '</summary>' . $body . '</details>';
        } else {
            $out .= '<div class="cmt-body">' . $body . '</div>';
        }
        $out .= comments_actions($place, $c, $myVote, $ctx);
    }
    if (get_int('creply') === $id && comments_can_reply($c, $ctx) === null) $out .= comments_form_reply($place, $c, $ctx);
    if (get_int('cedit') === $id && comments_can_edit($c, $ctx) === null) $out .= comments_form_edit($place, $c, $ctx);
    $out .= '</div><div class="cmt-kids" id="ck' . $id . '">' . $kids . '</div></article>';
    return $out;
}

// The bar under a comment: votes, reply, share, edit, delete, report, moderation
function comments_actions(array $place, array $c, int $myVote, array $ctx): string
{
    $id = (int) $c['id'];
    $authorId = (int) $c['author_id'];
    $visible = $c['state'] === 'visible';
    $mine = $ctx['me'] > 0 && $authorId === $ctx['me'];
    $back = comments_back($place, $id);
    $form = static fn(string $op, string $inner, string $class = '', string $confirm = ''): string => '<form method="post" class="cmt-op' . ($class !== '' ? ' ' . $class : '') . '" action="'
        . h(url(['p'=>'talk'])) . '"' . ($confirm !== '' ? ' data-soc-confirm="' . h($confirm) . '"' : '') . '>' . csrf_field() . '<input type="hidden" name="op" value="' . $op . '">'
        . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="back" value="' . h($back) . '">' . $inner . '</form>';
    $out = '<div class="cmt-bar">';
    if ($visible && (bool) community_set('cmt_votes')) {
        $score = (int) $c['score'];
        $can = $ctx['signed'] && !$mine;
        $btn = static function (int $v, string $icon, string $words) use ($myVote, $can): string {
            $on = $myVote === $v;
            return '<button type="submit" name="vote" value="' . ($on ? 0 : $v) . '" class="cmt-vote cmt-vote-' . ($v > 0 ? 'up' : 'down') . ($on ? ' on' : '') . '" aria-pressed="'
                . ($on ? 'true' : 'false') . '" aria-label="' . h(t($words)) . '" data-tip="' . h(t($words)) . '"' . ($can ? '' : ' disabled') . '>' . site_icon($icon) . '</button>';
        };
        $out .= $form('cmt_vote', $btn(1, 'vote_up', 'cmt_vote_up') . '<span class="cmt-score' . ($score > 0 ? ' up' : ($score < 0 ? ' down' : '')) . '" title="'
            . h(t('cmt_votes_detail', (int) $c['ups'], (int) $c['downs'])) . '">' . h(fmt_num($score)) . '</span>' . $btn(-1, 'vote_down', 'cmt_vote_down'), 'cmt-votes');
    }
    if (comments_can_reply($c, $ctx) === null) {
        $out .= '<a class="cmt-act" data-cmt-reply="' . $id . '" href="' . h(comments_place_url($place, comments_keep_query(['creply'=>$id, 'c'=>get_int('c') ?: null]), 'c' . $id))
            . '">' . site_icon('reply') . '<span>' . h(t('cmt_reply')) . '</span></a>';
    }
    if ($visible) {
        $link = comments_place_url($place, ['c'=>$id], 'c' . $id);
        $out .= '<a class="cmt-act" data-cmt-share="' . h($link) . '" href="' . h($link) . '">' . site_icon('share') . '<span>' . h(t('cmt_share')) . '</span></a>';
    }
    $editable = comments_can_edit($c, $ctx) === null;
    if ($editable && ($mine || comments_mod_over($authorId, $ctx))) {
        $out .= '<a class="cmt-act" data-cmt-edit="' . $id . '"' . (!$mine ? ' data-cmt-as-mod="1"' : '') . ' href="'
            . h(comments_place_url($place, comments_keep_query(['cedit'=>$id, 'c'=>get_int('c') ?: null]), 'c' . $id)) . '">' . site_icon('edit') . '<span>'
            . h(t($mine ? 'cmt_edit' : 'cmt_edit_mod')) . '</span></a>';
    }
    if ($mine && comments_can_delete($c, $ctx) === null) {
        $out .= $form('cmt_delete', '<button type="submit" class="cmt-act">' . site_icon('delete') . '<span>' . h(t('cmt_delete')) . '</span></button>', '', t('cmt_delete_confirm'));
    }
    if (!$mine && $visible && $ctx['signed'] && function_exists('reports_on') && reports_on('comment')) {
        $out .= reports_button('comment', $id);
    }
    if (comments_mod_over($authorId, $ctx)) {
        $mod = '';
        if ($c['state'] === 'pending') {
            $mod .= $form('cmt_approve', '<button type="submit">' . site_icon('check') . h(t('cmt_approve')) . '</button>');
        }
        if ($c['state'] !== 'deleted') {
            $mod .= $form('cmt_remove', '<label><span>' . h(t('cmt_remove_reason')) . '</span><input name="reason" maxlength="255" required></label>'
                . '<button type="submit" class="bad">' . site_icon('delete') . h(t('cmt_remove')) . '</button>', 'cmt-remove-form');
        } elseif (comments_can_restore($c)) {
            $mod .= $form('cmt_restore', '<button type="submit">' . site_icon('restore') . h(t('cmt_restore')) . '</button>');
        }
        $mod .= '<a class="btn small" href="' . h(url(['s'=>server_id(), 'p'=>'moderate', 't'=>'member', 'm'=>$authorId])) . '">'
            . site_icon('moderate') . h(t('cmt_mod_account')) . '</a>';
        if ($mod !== '') {
            $out .= '<details class="cmt-mod"><summary class="cmt-act">' . site_icon('moderate') . '<span>' . h(t('cmt_moderate')) . '</span></summary><div class="cmt-mod-in">'
                . $mod . '</div></details>';
        }
    }
    return $out . '</div>';
}

// Where a form of a comment comes back to without JavaScript: the page of the place at the comment
function comments_back(array $place, int $id = 0): string
{
    $q = $place['url'] + comments_keep_query([]);
    if (get_int('c') > 0) $q['c'] = get_int('c');
    return http_build_query($q) . ($id > 0 ? '#c' . $id : '#comments');
}

// The editor of a new comment at the top of the section, or why there is none
function comments_form_root(array $place, array $ctx): string
{
    if (!$ctx['signed']) {
        return '<p class="cmt-signin">' . site_icon('signin') . '<a href="' . h(player_signin_url()) . '">' . h(t('cmt_signin_write')) . '</a></p>';
    }
    if (!player_private_transport()) return '<p class="note">' . h(t('soc_https')) . '</p>';
    if ($ctx['muted']) return '<p class="note bad">' . h(comments_muted_text($ctx['member'])) . '</p>';
    return comments_form($place, 'cmt_post', 0, '', '', $ctx, 'cmt-new', t('cmt_send'));
}

function comments_form_reply(array $place, array $c, array $ctx): string
{
    return '<div class="cmt-inline">' . comments_form($place, 'cmt_post', (int) $c['id'], '', '', $ctx, 'cmt-reply-' . (int) $c['id'], t('cmt_send_reply'), true) . '</div>';
}

function comments_form_edit(array $place, array $c, array $ctx): string
{
    $asMod = $ctx['me'] !== (int) $c['author_id'];
    return '<div class="cmt-inline">' . comments_form($place, 'cmt_edit', (int) $c['id'], rt_source_for_edit((string) $c['body'], (string) $c['format']), (string) $c['format'],
        $ctx, 'cmt-edit-' . (int) $c['id'], t('cmt_save'), true, $asMod) . '</div>';
}

function comments_form(array $place, string $op, int $id, string $value, string $format, array $ctx, string $fid, string $send, bool $cancel = false, bool $reason = false): string
{
    $back = comments_back($place, $id);
    $out = '<form method="post" class="cmt-form" action="' . h(url(['p'=>'talk'])) . '" data-cmt-form="' . $op . '"' . ($fid === 'cmt-new' ? ' data-cmt-root' : '') . '>' . csrf_field()
        . '<input type="hidden" name="op" value="' . $op . '"><input type="hidden" name="kind" value="' . h($place['kind']) . '">'
        . '<input type="hidden" name="target" value="' . h($place['target']) . '"><input type="hidden" name="back" value="' . h($back) . '">'
        . ($op === 'cmt_post' && $id > 0 ? '<input type="hidden" name="parent" value="' . $id . '">' : '')
        . ($op === 'cmt_edit' ? '<input type="hidden" name="id" value="' . $id . '">' : '');
    $out .= rt_editor(['id'=>$fid, 'value'=>$value, 'format'=>$format, 'place'=>'comment', 'rows'=>$op === 'cmt_post' && $id === 0 ? 3 : 4,
        'autofocus'=>$id > 0, 'placeholder'=>t($op === 'cmt_edit' ? 'rt_placeholder_comment' : ($id > 0 ? 'cmt_reply_ph' : 'rt_placeholder_comment'))]);
    if ($reason) $out .= '<label class="cmt-reason"><span>' . h(t('cmt_edit_reason')) . '</span><input name="reason" maxlength="255"></label>';
    $out .= '<div class="cmt-form-bar"><button type="submit" class="primary">' . site_icon('send') . h($send) . '</button>';
    if ($cancel) $out .= '<a class="btn" data-cmt-cancel href="' . h(base_path() . 'index.php?' . $back) . '">' . h(t('confirm_cancel')) . '</a>';
    if (people_is_new((array) $ctx['member']) && !$ctx['mod']) $out .= '<span class="cmt-new-note">' . h(t('cmt_new_links', (int) community_set('cmt_new_days'))) . '</span>';
    return $out . '</div></form>';
}

function comments_muted_text(?array $m): string
{
    $until = (int) ($m['comment_until'] ?? 0);
    $reason = trim((string) ($m['comment_reason'] ?? ''));
    return ($until >= COMMUNITY_FOREVER ? t('blocked_forever_comment') : t('blocked_until_comment', community_date($until)))
        . ($reason !== '' ? ' ' . t('blocked_reason', $reason) : '');
}

// ---------------- rules ----------------

// Why the reader may not reply to $c now (null: it may)
function comments_can_reply(array $c, array $ctx): ?string
{
    if (!$ctx['signed']) return t('cmt_signin_write');
    if ($c['state'] !== 'visible') return t('cmt_no_reply_state');
    if ((int) $c['depth'] >= (int) community_set('cmt_depth')) return t('cmt_no_reply_depth');
    if ($ctx['muted']) return comments_muted_text($ctx['member']);
    if ($ctx['me'] > 0 && isset($ctx['blockers'][(int) $c['author_id']])) return t('cmt_no_reply_blocked');
    return null;
}

function comments_can_edit(array $c, array $ctx): ?string
{
    if ($c['state'] === 'deleted') return t('cmt_gone');
    // an edit is written by a member: an admin of the panel without a game account signed in only approves and removes
    if ($ctx['signed'] && comments_mod_over((int) $c['author_id'], $ctx)) return null;
    if ($ctx['me'] <= 0 || (int) $c['author_id'] !== $ctx['me']) return t('failed');
    if ($ctx['muted']) return comments_muted_text($ctx['member']);
    $min = (int) community_set('cmt_edit_min');
    if ($min === 0 || (int) $c['created'] < time() - $min * 60) return t('cmt_edit_late');
    // pre-moderation: what the moderation approved is not changed past it (a moderator's own comments need no review)
    if ($c['state'] === 'visible' && (bool) community_set('cmt_premod') && !$ctx['mod']) return t('cmt_edit_reviewed');
    return null;
}

function comments_can_delete(array $c, array $ctx): ?string
{
    if ($c['state'] === 'deleted') return t('cmt_gone');
    if ($ctx['me'] <= 0 || (int) $c['author_id'] !== $ctx['me']) return t('failed');
    $min = (int) community_set('cmt_delete_min');
    if ($min > 0 && (int) $c['created'] < time() - $min * 60) return t('cmt_delete_late');
    return null;
}

// ---------------- writing ----------------

// A new comment or reply; [id, state]
function comments_post(array $viewer, array $place, int $parentId, string $body, string $format): array
{
    if (!comments_on($place['kind'])) throw new CommunityRefusal(403, t('cmt_off'));
    $format = rt_format_in($format);
    $mod = comments_moderator();
    return community_atomic(static function () use ($viewer, $place, $parentId, $body, $format, $mod): array {
        $me = social_lock_me($viewer);
        community_blocked($me, 'comment');
        $ctx = comments_ctx($me);
        $parent = null;
        if ($parentId > 0) {
            $parent = row('SELECT * FROM zs_web_comments WHERE id=? FOR UPDATE', [$parentId]);
            if ($parent === null || (int) $parent['server_id'] !== $place['sid'] || $parent['kind'] !== $place['kind'] || (string) $parent['target'] !== $place['target']) {
                throw new CommunityRefusal(404, t('cmt_gone'));
            }
            if (($why = comments_can_reply($parent, $ctx)) !== null) throw new CommunityRefusal(403, $why);
        }
        $body = rt_mentions_canonical($body, $format);
        if (($problem = rt_problem($body, $format, 'comment')) !== null) throw new CommunityRefusal(422, $problem);
        social_ladder($me, 'comment', 2, [15, 30, 60, 120], 300);
        social_window($me, ['comment', 'cedit'], 3600, (int) community_set('cmt_hour'));
        social_net_window('comment', 3600, max(60, 4 * (int) community_set('cmt_hour')));
        if (mb_strlen($body) >= 8 && val('SELECT 1 FROM zs_web_comments WHERE author_id=? AND created>? AND body=? LIMIT 1', [(int) $me['id'], time() - 600, $body])) {
            throw new CommunityRefusal(429, t('cmt_duplicate'));
        }
        $state = (bool) community_set('cmt_premod') && !$mod ? 'pending' : 'visible';
        $plain = people_is_new($me) && !$mod ? 1 : 0;
        $root = $parent === null ? null : ((int) ($parent['root_id'] ?? 0) ?: (int) $parent['id']);
        $link = has_column('zs_web_comments', 'link_check');
        q('INSERT INTO zs_web_comments (server_id, kind, target, parent_id, root_id, depth, author_id, body, format, plain_links, state, created' . ($link ? ', link_check' : '') . ')
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?' . ($link ? ', ?' : '') . ')', array_merge([$place['sid'], $place['kind'], $place['target'], $parent === null ? null : (int) $parent['id'], $root,
            $parent === null ? 0 : (int) $parent['depth'] + 1, (int) $me['id'], $body, $format, $plain, $state, time()], $link ? [comments_link_state($body, $format, $mod)] : []));
        $id = (int) db()->lastInsertId();
        social_event($me, 'comment');
        $c = row('SELECT * FROM zs_web_comments WHERE id=?', [$id]);
        if ($state === 'visible') comments_tell($c, $place);
        return ['id'=>$id, 'state'=>$state, 'member'=>$me];
    });
}

// An edit by its author (in its window) or by the moderation (any time, the author told; $reason optional)
function comments_edit(array $viewer, int $id, string $body, string $format, string $reason): array
{
    return community_atomic(static function () use ($viewer, $id, $body, $format, $reason): array {
        $me = social_lock_me($viewer);
        $ctx = comments_ctx($me);
        $c = row('SELECT * FROM zs_web_comments WHERE id=? FOR UPDATE', [$id]);
        if ($c === null) throw new CommunityRefusal(404, t('cmt_gone'));
        if (!comments_on((string) $c['kind'])) throw new CommunityRefusal(403, t('cmt_off'));
        if (($why = comments_can_edit($c, $ctx)) !== null) throw new CommunityRefusal(403, $why);
        $asMod = (int) $c['author_id'] !== (int) $me['id'];
        $format = in_array($format, ['bbcode', 'markdown'], true) && ($format === $c['format'] || in_array($format, rt_formats(), true)) ? $format : (string) $c['format'];
        $body = rt_mentions_canonical($body, $format);
        if (($problem = rt_problem($body, $format, 'comment')) !== null) throw new CommunityRefusal(422, $problem);
        $place = comments_place_of($c);
        if ($body === (string) $c['body'] && $format === (string) $c['format']) return ['id'=>$id, 'changed'=>false, 'place'=>$place, 'member'=>$me];
        if (!$asMod) {
            if ((int) $c['edited'] > time() - 5) throw new CommunityRefusal(429, t('soc_wait', community_wait(5)), 5);
            social_window($me, ['comment', 'cedit'], 3600, (int) community_set('cmt_hour'));
        }
        $before = rt_mention_ids((string) $c['body'], (string) $c['format']);
        $by = $asMod ? (is_admin() ? 'admin' : 'mod') : 'author';
        // 7.15.1: an edit adding an address off the site waits for a look again (one by the moderation counts as seen)
        $link = has_column('zs_web_comments', 'link_check') ? ', link_check=' . comments_link_state($body, $format, comments_moderator(),
            (string) $c['body'], (string) $c['format'], (int) $c['link_check']) : '';
        q('UPDATE zs_web_comments SET body=?, format=?, edited=?, edited_by=?' . $link . ' WHERE id=?', [$body, $format, time(), $by, $id]);
        social_event($me, 'cedit');
        $was = rt_excerpt((string) $c['body'], (string) $c['format'], 200);
        $c = row('SELECT * FROM zs_web_comments WHERE id=?', [$id]);
        if ($place !== null && $c['state'] === 'visible') comments_tell($c, $place, $before, true);
        if ($asMod) {
            $author = people_card((int) $c['author_id']);
            $reason = mb_substr(trim($reason), 0, 255);
            if ($place !== null) notify([$author['owner_hex']], 'cmt_edited', $place['sid'], comments_notify_target($place), $id . '|' . $reason);
            // the words of the author are gone from the comment: the log keeps the beginning of them
            community_log(community_actor(), 'cmt_edit', community_member_by_id((int) $c['author_id']), (int) $c['server_id'], 'comment', (string) $id,
                ($reason !== '' ? mb_substr($reason, 0, 150) . ' · ' : '') . t('cmt_edit_was', $was));
        }
        return ['id'=>$id, 'changed'=>true, 'place'=>$place, 'member'=>$me];
    });
}

// The author deletes its comment (its words go; the row too while nothing under it is kept)
function comments_delete(array $viewer, int $id): array
{
    return community_atomic(static function () use ($viewer, $id): array {
        $me = social_lock_me($viewer);
        $ctx = comments_ctx($me);
        $c = row('SELECT * FROM zs_web_comments WHERE id=? FOR UPDATE', [$id]);
        if ($c === null) throw new CommunityRefusal(404, t('cmt_gone'));
        if (!comments_on((string) $c['kind'])) throw new CommunityRefusal(403, t('cmt_off'));
        if (($why = comments_can_delete($c, $ctx)) !== null) throw new CommunityRefusal(403, $why);
        q("UPDATE zs_web_comments SET state='deleted', deleted=?, deleted_by='author', body='', delete_reason='' WHERE id=?", [time(), $id]);
        q('DELETE FROM zs_web_comment_votes WHERE comment_id=?', [$id]);
        q('UPDATE zs_web_comments SET score=0, ups=0, downs=0 WHERE id=?', [$id]);
        $gone = comments_prune((int) ($c['root_id'] ?? 0) ?: $id);
        return ['id'=>$id, 'gone'=>in_array($id, $gone, true), 'place'=>comments_place_of($c)];
    });
}

// The comments of a thread its authors deleted, with nothing kept under them, leave the database (a comment the
// moderation removed stays: it can be restored). Returns the ids that went. The thread is read locked: as it is now,
// with a reply another request just wrote (the transaction's own snapshot may be older), and none added meanwhile.
function comments_prune(int $root): array
{
    $rows = rows('SELECT id, parent_id, state, deleted_by FROM zs_web_comments WHERE id=? OR root_id=? FOR UPDATE', [$root, $root]);
    $kids = [];
    $node = [];
    foreach ($rows as $r) {
        $node[(int) $r['id']] = $r;
        if ($r['parent_id'] !== null) $kids[(int) $r['parent_id']][] = (int) $r['id'];
    }
    $keep = [];
    krsort($node);
    foreach ($node as $id => $r) {
        $k = $r['state'] !== 'deleted' || in_array((string) $r['deleted_by'], ['mod', 'admin'], true);
        foreach ($kids[$id] ?? [] as $kid) $k = $k || isset($keep[$kid]);
        if ($k) $keep[$id] = true;
    }
    $gone = array_values(array_diff(array_keys($node), array_keys($keep)));
    if ($gone) {
        $in = implode(',', array_map('intval', $gone));
        q("DELETE FROM zs_web_comment_votes WHERE comment_id IN ($in)");
        q("DELETE FROM zs_web_comments WHERE id IN ($in)");
    }
    return $gone;
}

// +1, -1 or 0 (taken back) on another member's visible comment: [score, vote]
function comments_vote(array $viewer, int $id, int $vote): array
{
    if (!(bool) community_set('cmt_votes')) throw new CommunityRefusal(403, t('cmt_votes_off'));
    $vote = max(-1, min(1, $vote));
    return community_atomic(static function () use ($viewer, $id, $vote): array {
        $me = social_lock_me($viewer);
        $c = row('SELECT id, kind, author_id, state, score FROM zs_web_comments WHERE id=? FOR UPDATE', [$id]);
        if ($c === null || $c['state'] !== 'visible') throw new CommunityRefusal(404, t('cmt_gone'));
        if (!comments_on((string) $c['kind'])) throw new CommunityRefusal(403, t('cmt_off'));
        if ((int) $c['author_id'] === (int) $me['id']) throw new CommunityRefusal(403, t('cmt_vote_own'));
        $old = (int) (val('SELECT vote FROM zs_web_comment_votes WHERE comment_id=? AND member_id=? FOR UPDATE', [$id, (int) $me['id']]) ?? 0);
        if ($old === $vote) return ['score'=>(int) $c['score'], 'vote'=>$vote];
        social_window($me, 'vote', 600, 60);
        if ($vote === 0) {
            q('DELETE FROM zs_web_comment_votes WHERE comment_id=? AND member_id=?', [$id, (int) $me['id']]);
        } else {
            q('INSERT INTO zs_web_comment_votes (comment_id, member_id, vote, created) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE vote=VALUES(vote), created=VALUES(created)',
                [$id, (int) $me['id'], $vote, time()]);
        }
        $up = ($vote === 1 ? 1 : 0) - ($old === 1 ? 1 : 0);
        $down = ($vote === -1 ? 1 : 0) - ($old === -1 ? 1 : 0);
        q('UPDATE zs_web_comments SET ups=GREATEST(0, CAST(ups AS SIGNED)+?), downs=GREATEST(0, CAST(downs AS SIGNED)+?), score=score+? WHERE id=?', [$up, $down, $vote - $old, $id]);
        social_event($me, 'vote');
        $r = row('SELECT score, ups, downs FROM zs_web_comments WHERE id=?', [$id]);
        return ['score'=>(int) $r['score'], 'ups'=>(int) $r['ups'], 'downs'=>(int) $r['downs'], 'vote'=>$vote];
    });
}

// The moderation: approve a waiting comment, remove one (its words kept, the author told the reason), restore one,
// mark the links of one as seen (7.15.1)
function comments_moderate(string $op, int $id, string $reason): array
{
    $ctx = comments_ctx();
    if (!$ctx['mod']) throw new CommunityRefusal(403, t('mod_denied'));
    $actor = community_actor();
    return community_atomic(static function () use ($op, $id, $reason, $ctx, $actor): array {
        $c = row('SELECT * FROM zs_web_comments WHERE id=? FOR UPDATE', [$id]);
        if ($c === null) throw new CommunityRefusal(404, t('cmt_gone'));
        if (!comments_mod_over((int) $c['author_id'], $ctx)) throw new CommunityRefusal(403, t('mod_denied'));
        $place = comments_place_of($c);
        $author = people_card((int) $c['author_id']);
        $subject = community_member_by_id((int) $c['author_id']);
        $by = is_admin() ? 'admin' : 'mod';
        // 7.15.1: approving or removing a comment is a look at its links too
        $seen = has_column('zs_web_comments', 'link_check') ? ', link_check=IF(link_check=1, 2, link_check)' : '';
        if ($op === 'cmt_linkok') {
            if ($seen === '' || (int) $c['link_check'] !== 1) return ['message'=>t('cmt_link_seen_already'), 'place'=>$place];
            q('UPDATE zs_web_comments SET link_check=2 WHERE id=?', [$id]);
            community_log($actor, 'cmt_linkok', $subject, (int) $c['server_id'], 'comment', (string) $id);
            return ['message'=>t('cmt_link_seen_now'), 'place'=>$place];
        }
        if ($op === 'cmt_approve') {
            if ($c['state'] !== 'pending') return ['message'=>t('cmt_approved_already'), 'place'=>$place];
            q("UPDATE zs_web_comments SET state='visible'$seen WHERE id=?", [$id]);
            $c['state'] = 'visible';
            if ($place !== null) {
                notify([$author['owner_hex']], 'cmt_approved', $place['sid'], comments_notify_target($place), (string) $id);
                comments_tell($c, $place);
            }
            community_log($actor, 'cmt_approve', $subject, (int) $c['server_id'], 'comment', (string) $id);
            return ['message'=>t('cmt_approved_now'), 'place'=>$place];
        }
        if ($op === 'cmt_remove') {
            $reason = mb_substr(trim($reason), 0, 255);
            if ($reason === '') throw new CommunityRefusal(422, t('cmt_reason_needed'));
            if ($c['state'] === 'deleted') return ['message'=>t('cmt_gone'), 'place'=>$place];
            q("UPDATE zs_web_comments SET state='deleted', deleted=?, deleted_by=?, delete_reason=?$seen WHERE id=?", [time(), $by, $reason, $id]);
            if ($place !== null) notify([$author['owner_hex']], 'cmt_removed', $place['sid'], comments_notify_target($place), $id . '|' . $reason);
            community_log($actor, 'cmt_remove', $subject, (int) $c['server_id'], 'comment', (string) $id, $reason);
            return ['message'=>t('cmt_removed_now'), 'place'=>$place];
        }
        if ($op === 'cmt_restore') {
            if ($c['state'] !== 'deleted' || !in_array((string) $c['deleted_by'], ['mod', 'admin'], true)) return ['message'=>t('cmt_restore_none'), 'place'=>$place];
            if (!comments_can_restore($c)) throw new CommunityRefusal(403, t('cmt_admin_removed'));
            q("UPDATE zs_web_comments SET state='visible', deleted=0, deleted_by=NULL, delete_reason='' WHERE id=?", [$id]);
            // a removal without a reason told the author nothing; the others heard of the comment when it was written
            if ($place !== null && (string) $c['delete_reason'] !== '') notify([$author['owner_hex']], 'cmt_restored', $place['sid'], comments_notify_target($place), (string) $id);
            community_log($actor, 'cmt_restore', $subject, (int) $c['server_id'], 'comment', (string) $id);
            return ['message'=>t('cmt_restored_now'), 'place'=>$place];
        }
        throw new CommunityRefusal(400, t('failed'));
    });
}

// Every comment of the member: a tombstone where somebody else's reply is under it, gone from the database elsewhere
function comments_purge_mine(array $viewer): int
{
    return community_atomic(static function () use ($viewer): int {
        $me = social_lock_me($viewer);
        $rows = rows("SELECT id, root_id FROM zs_web_comments WHERE author_id=? AND NOT (state='deleted' AND deleted_by='author')", [(int) $me['id']]);
        if (!$rows) return 0;
        foreach (array_chunk(array_map('intval', array_column($rows, 'id')), 500) as $chunk) {
            $in = implode(',', $chunk);
            q("UPDATE zs_web_comments SET state='deleted', deleted=?, deleted_by='author', body='', delete_reason='', score=0, ups=0, downs=0 WHERE id IN ($in)", [time()]);
            q("DELETE FROM zs_web_comment_votes WHERE comment_id IN ($in)");
        }
        $roots = [];
        foreach ($rows as $r) $roots[(int) ($r['root_id'] ?? 0) ?: (int) $r['id']] = true;
        foreach (array_keys($roots) as $root) comments_prune($root);
        return count($rows);
    });
}

// ---------------- notifications ----------------

// Who hears of a visible comment, each once and for the strongest reason: the author of the comment it answers, the
// members it mentions (on an edit only the new ones), the players of the run or the sender of the map, the members who
// commented there before (one unread such notification a place). Never the author, never across a block, as the
// bits of each member allow.
function comments_tell(array $c, array $place, array $before = [], bool $edit = false): void
{
    if (!notifications_ready()) return;
    $authorId = (int) $c['author_id'];
    $author = people_card($authorId);
    $self = strtolower((string) $author['owner_hex']);
    $blocked = array_flip(people_block_ids($authorId, true));
    $who = [];
    $add = static function (string $owner, int $member, string $kind) use (&$who, $blocked, $authorId, $self): void {
        $owner = strtolower($owner);
        if (!preg_match('/^[0-9a-f]{64}$/D', $owner) || $owner === $self || isset($who[$owner]) || $member === $authorId || ($member > 0 && isset($blocked[$member]))) return;
        $who[$owner] = [$kind, $member];
    };
    if (!$edit && (int) ($c['parent_id'] ?? 0) > 0) {
        $p = row('SELECT author_id FROM zs_web_comments WHERE id=?', [(int) $c['parent_id']]);
        if ($p !== null) {
            $pc = people_card((int) $p['author_id']);
            $add((string) $pc['owner_hex'], (int) $p['author_id'], 'cmt_reply');
        }
    }
    $mentions = array_values(array_diff(rt_mention_ids((string) $c['body'], (string) $c['format']), $before));
    foreach (people_cards($mentions) as $mid => $mc) $add((string) $mc['owner_hex'], (int) $mid, 'cmt_mention');
    if (!$edit) {
        $owners = [];
        if ($place['kind'] === 'run') {
            $pids = [(int) ($place['pid'] ?? 0)];
            if (has_table('zs_climb_run_members')) {
                $pids = array_merge($pids, array_map('intval', array_column(rows('SELECT account_id FROM zs_climb_run_members WHERE server_id=? AND run_id=?',
                    [$place['sid'], (int) $place['run']]), 'account_id')));
            }
            foreach (array_unique(array_filter($pids)) as $pid) {
                $o = community_profile_owner($place['sid'], $pid);
                if ($o !== null) $owners[] = $o;
            }
        } elseif (function_exists('uploads_ready') && uploads_ready() && social_ready('credits')) {
            $o = val('SELECT HEX(owner) FROM zs_web_upload_maps WHERE server_id=? AND target=?', [$place['sid'], $place['target']]);
            if (is_string($o) && $o !== '') $owners[] = $o;
        }
        if ($owners) {
            $ids = [];
            foreach (rows('SELECT id, LOWER(HEX(owner)) AS o FROM zs_web_members WHERE owner IN (' . implode(',', array_fill(0, count($owners), 'UNHEX(?)')) . ')', $owners) as $r) {
                $ids[(string) $r['o']] = (int) $r['id'];
            }
            foreach ($owners as $o) $add($o, $ids[strtolower($o)] ?? 0, $place['kind'] === 'run' ? 'cmt_run' : 'cmt_map');
        }
        $earlier = rows("SELECT author_id, MAX(id) AS last FROM zs_web_comments WHERE server_id=? AND kind=? AND target=? AND state='visible' AND author_id<>?
            GROUP BY author_id ORDER BY last DESC LIMIT " . CMT_THREAD_NOTIFY, [$place['sid'], $place['kind'], $place['target'], $authorId]);
        if ($earlier) {
            $cards = people_cards(array_column($earlier, 'author_id'));
            $owners = [];
            foreach ($cards as $mc) {
                if ($mc['owner_hex'] !== '') $owners[] = $mc['owner_hex'];
            }
            $waiting = [];
            if ($owners) {
                foreach (rows("SELECT LOWER(HEX(owner)) AS o FROM zs_web_notifications WHERE seen=0 AND kind='cmt_thread' AND server_id=? AND target=? AND owner IN ("
                    . implode(',', array_fill(0, count($owners), 'UNHEX(?)')) . ')', array_merge([$place['sid'], comments_notify_target($place)], $owners)) as $r) {
                    $waiting[(string) $r['o']] = true;
                }
            }
            foreach ($cards as $mid => $mc) {
                if (!isset($waiting[$mc['owner_hex']])) $add((string) $mc['owner_hex'], (int) $mid, 'cmt_thread');
            }
        }
    }
    if (!$who) return;
    // the bits of the members (NULL: everything)
    $members = array_filter(array_column($who, 1));
    $bits = [];
    if ($members) {
        foreach (rows('SELECT id, cmt_notify FROM zs_web_members WHERE id IN (' . implode(',', array_map('intval', $members)) . ')') as $r) {
            if ($r['cmt_notify'] !== null) $bits[(int) $r['id']] = (int) $r['cmt_notify'];
        }
    }
    $need = ['cmt_reply'=>CMT_BITS['reply'], 'cmt_mention'=>CMT_BITS['mention'], 'cmt_run'=>CMT_BITS['mine'], 'cmt_map'=>CMT_BITS['mine'], 'cmt_thread'=>CMT_BITS['thread']];
    $groups = [];
    foreach ($who as $owner => [$kind, $member]) {
        if ($member > 0 && isset($bits[$member]) && !($bits[$member] & $need[$kind])) continue;
        $groups[$kind][] = $owner;
    }
    foreach ($groups as $kind => $owners) notify($owners, $kind, $place['sid'], comments_notify_target($place), (int) $c['id'] . '|' . $authorId);
}

// The words of a comment for its notification (read for the whole page at once: comments_quotes)
function comments_quotes(array $ids): array
{
    static $memo = [];
    $need = array_values(array_filter(array_unique(array_map('intval', $ids)), static fn(int $i): bool => $i > 0 && !array_key_exists($i, $memo)));
    if ($need && talk_ready()) {
        foreach ($need as $i) $memo[$i] = '';
        foreach (rows('SELECT id, body, format, state FROM zs_web_comments WHERE id IN (' . implode(',', $need) . ')') as $r) {
            $memo[(int) $r['id']] = $r['state'] === 'deleted' ? '' : rt_excerpt((string) $r['body'], (string) $r['format'], 100);
        }
    }
    $out = [];
    foreach ($ids as $i) $out[(int) $i] = $memo[(int) $i] ?? '';
    return $out;
}

// A notification of a comment in words: [icon, text, link]
function comments_notify_view(array $n): ?array
{
    $kind = (string) $n['kind'];
    $sid = (int) $n['server_id'];
    $target = (string) $n['target'];
    [$cid, $rest] = array_pad(explode('|', trim((string) $n['detail']), 2), 2, '');
    $cid = (int) $cid;
    if (str_starts_with($target, 'map:')) {
        $name = substr($target, 4);
        $label = $name;
        $where = t('cmt_under_map', $name);
        $base = ['s'=>$sid, 'p'=>'map', 'map'=>$name];
    } elseif (str_starts_with($target, 'run:')) {
        $run = (int) strtok(substr($target, 4), '@');
        $label = '#' . $run;
        $where = t('cmt_under_run', $label);
        $base = ['s'=>$sid, 'p'=>'run', 'run'=>$run];
    } else {
        return null;
    }
    $link = isset(registered_servers()[$sid]) ? url($base + ($cid > 0 && $kind !== 'cmt_removed' ? ['c'=>$cid] : [])) . ($cid > 0 && $kind !== 'cmt_removed' ? '#c' . $cid : '#comments') : '';
    if (in_array($kind, ['cmt_reply', 'cmt_mention', 'cmt_run', 'cmt_map', 'cmt_thread'], true)) {
        $who = people_card((int) $rest)['name'];
        $quote = comments_quotes([$cid])[$cid] ?? '';
        $text = t('nt_' . $kind, $who, in_array($kind, ['cmt_run', 'cmt_map'], true) ? $label : $where) . ($quote !== '' ? ' ' . t('cmt_quote', $quote) : '');
        return [['cmt_reply'=>'reply', 'cmt_mention'=>'comment', 'cmt_thread'=>'comments'][$kind] ?? 'comment', $text, $link];
    }
    if ($kind === 'cmt_edited' || $kind === 'cmt_removed') {
        return [$kind === 'cmt_edited' ? 'edit' : 'delete', t('nt_' . $kind, $where) . ($rest !== '' ? ' ' . t('blocked_reason', $rest) : ''), $link];
    }
    if ($kind === 'cmt_approved' || $kind === 'cmt_restored') return [$kind === 'cmt_approved' ? 'check' : 'restore', t('nt_' . $kind, $where), $link];
    return null;
}

// ---------------- clean-up ----------------

// Votes of comments that are gone; once a day the comments of runs that are no longer there (a reset of a map's
// statistics removes its runs)
function comments_gc(): void
{
    q('DELETE v FROM zs_web_comment_votes v LEFT JOIN zs_web_comments c ON c.id=v.comment_id WHERE c.id IS NULL');
    $stamp = site_state_path('comments-gc.stamp');
    $at = @filemtime($stamp);
    if (($at !== false && $at > time() - 86400) || !@touch($stamp) || !climb_ready()) return;
    for ($i = 0; $i < 20; $i++) {
        $ids = array_map('intval', array_column(rows("SELECT c.id FROM zs_web_comments c LEFT JOIN zs_climb_runs r ON r.server_id=c.server_id
            AND r.run_id=CAST(SUBSTRING_INDEX(c.target, '@', 1) AS UNSIGNED) AND CONCAT(r.run_id, '@', r.run_date)=c.target
            WHERE c.kind='run' AND r.run_id IS NULL LIMIT 500"), 'id'));
        if (!$ids) break;
        $in = implode(',', $ids);
        q("DELETE FROM zs_web_comment_votes WHERE comment_id IN ($in)");
        q("DELETE FROM zs_web_comments WHERE id IN ($in)");
    }
}
